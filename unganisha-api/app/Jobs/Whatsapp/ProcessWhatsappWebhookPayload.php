<?php

namespace App\Jobs\Whatsapp;

use App\Models\WhatsappAccount;
use App\Models\WhatsappContact;
use App\Models\WhatsappMessage;
use App\Models\WhatsappWebhookLog;
use App\Services\Whatsapp\WhatsappMessageLinker;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Parses one stored webhook payload off the queue (the controller already answered Meta with
 * 200 and only stored the raw body) and fans it out by changes[].field. Field shapes verified
 * against Meta's current coexistence docs on 2026-12-25 for messages/smb_message_echoes/
 * smb_app_state_sync/history; account_update's exact shape is less certain -- kept defensive.
 */
class ProcessWhatsappWebhookPayload implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public string $webhookLogId) {}

    public function handle(WhatsappMessageLinker $linker): void
    {
        $log = WhatsappWebhookLog::find($this->webhookLogId);
        if (!$log) {
            return;
        }

        try {
            foreach ($log->payload['entry'] ?? [] as $entry) {
                foreach ($entry['changes'] ?? [] as $change) {
                    $value = $change['value'] ?? [];
                    match ($change['field'] ?? null) {
                        'messages'            => $this->handleMessages($value, $linker),
                        'smb_message_echoes'  => $this->handleEchoes($value, $linker),
                        'smb_app_state_sync'  => $this->handleStateSync($value, $linker),
                        'history'             => $this->handleHistory($value, $linker),
                        'account_update'      => $this->handleAccountUpdate($value),
                        default               => null,
                    };
                }
            }
            $log->update(['processed' => true]);
        } catch (\Throwable $e) {
            report($e);
            $log->update(['error' => $e->getMessage()]);
        }
    }

    private function accountFor(array $value): ?WhatsappAccount
    {
        $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;
        if (!$phoneNumberId) {
            return null;
        }

        return WhatsappAccount::withoutGlobalScopes()->where('phone_number_id', $phoneNumberId)->first();
    }

    /** Incoming customer messages + delivery/read statuses for messages we sent. */
    private function handleMessages(array $value, WhatsappMessageLinker $linker): void
    {
        $account = $this->accountFor($value);
        if (!$account) {
            return;
        }

        $profiles = collect($value['contacts'] ?? [])->keyBy('wa_id');

        foreach ($value['messages'] ?? [] as $m) {
            $waId = $m['from'] ?? null;
            if (!$waId) {
                continue;
            }
            $referral = $m['referral'] ?? null;
            $contact = $linker->findOrCreateContact($account, $waId, $profiles[$waId]['profile']['name'] ?? null, $referral);
            $this->storeMessage($account, $contact, $m, $waId, 'in', 'customer', $referral);
        }

        foreach ($value['statuses'] ?? [] as $s) {
            if (!empty($s['id'])) {
                WhatsappMessage::withoutGlobalScopes()->where('wa_message_id', $s['id'])->update(['status' => $s['status'] ?? null]);
            }
        }
    }

    /** Messages sent from the phone app itself (coexistence) -- direction out, source biz_app. */
    private function handleEchoes(array $value, WhatsappMessageLinker $linker): void
    {
        $account = $this->accountFor($value);
        if (!$account) {
            return;
        }

        $contactsByUserId = collect($value['contacts'] ?? [])->keyBy('user_id');

        foreach ($value['message_echoes'] ?? [] as $m) {
            $waId = $m['to'] ?? ($contactsByUserId[$m['to_user_id'] ?? null]['wa_id'] ?? null);
            if (!$waId) {
                continue; // phone unavailable on this echo -- can't link to a contact
            }
            $contact = $linker->findOrCreateContact($account, $waId, null, null);
            $this->storeMessage($account, $contact, $m, $waId, 'out', 'biz_app', null);
        }
    }

    /** Contacts added/edited/removed on the phone app -- upsert into the CRM, never delete. */
    private function handleStateSync(array $value, WhatsappMessageLinker $linker): void
    {
        $account = $this->accountFor($value);
        if (!$account) {
            return;
        }

        foreach ($value['state_sync'] ?? [] as $item) {
            if (($item['type'] ?? null) !== 'contact' || ($item['action'] ?? null) === 'remove') {
                continue; // a phone-side delete doesn't delete the lead from the CRM
            }
            $c = $item['contact'] ?? [];
            $phone = $c['phone_number'] ?? null;
            if (!$phone) {
                continue;
            }
            $linker->findOrCreateContact($account, ltrim($phone, '+'), $c['full_name'] ?? $c['first_name'] ?? null, null);
        }
    }

    /** Imported past chats (up to 180 days), delivered in chunks -- is_history=1. */
    private function handleHistory(array $value, WhatsappMessageLinker $linker): void
    {
        $account = $this->accountFor($value);
        if (!$account) {
            return;
        }

        foreach ($value['history'] ?? [] as $h) {
            if (!empty($h['errors'])) {
                Log::info('WhatsApp history sync declined by business', ['account_id' => $account->id, 'errors' => $h['errors']]);
                continue;
            }

            foreach ($h['threads'] ?? [] as $thread) {
                $waId = $thread['id'] ?? ($thread['context']['wa_id'] ?? null);
                if (!$waId) {
                    continue;
                }
                $contact = $linker->findOrCreateContact($account, $waId, null, null);

                foreach ($thread['messages'] ?? [] as $m) {
                    if (($m['type'] ?? null) === 'media_placeholder') {
                        continue; // media withheld from history; asset arrives separately within 14 days
                    }
                    $direction = ($m['from'] ?? null) === $waId ? 'in' : 'out';
                    $this->storeMessage($account, $contact, $m, $waId, $direction, 'history', null, true, $m['history_context']['status'] ?? null);
                }
            }
        }
    }

    /** Lifecycle events: a disconnect/removal must stop treating this account as live. */
    private function handleAccountUpdate(array $value): void
    {
        $wabaId = $value['waba_info']['waba_id'] ?? null;
        $event = $value['event'] ?? null;
        if (!$wabaId || !$event) {
            return;
        }

        $status = match ($event) {
            'PARTNER_REMOVED', 'ACCOUNT_OFFBOARDED' => 'disconnected',
            'ACCOUNT_RECONNECTED'                   => 'connected',
            default                                  => null,
        };
        if ($status) {
            WhatsappAccount::withoutGlobalScopes()->where('waba_id', $wabaId)->update(['status' => $status]);
        }
    }

    private function storeMessage(
        WhatsappAccount $account, WhatsappContact $contact, array $m, string $waId,
        string $direction, string $source, ?array $referral, bool $isHistory = false, ?string $status = null,
    ): void {
        if (empty($m['id']) || empty($m['timestamp'])) {
            return;
        }
        $type = $m['type'] ?? 'unknown';
        $payload = $m[$type] ?? [];

        WhatsappMessage::withoutGlobalScopes()->updateOrCreate(
            ['wa_message_id' => $m['id']],
            [
                'tenant_id'           => $account->tenant_id,
                'account_id'          => $account->id,
                'contact_phone'       => $waId,
                'whatsapp_contact_id' => $contact->id,
                'direction'           => $direction,
                'source'              => $source,
                'msg_type'            => $type,
                'body'                => $payload['body'] ?? null,
                'media_id'            => $payload['id'] ?? null,
                'media_mime'          => $payload['mime_type'] ?? null,
                'caption'             => $payload['caption'] ?? null,
                'referral_json'       => $referral,
                'campaign_id'         => $contact->campaign_id,
                'status'              => $status,
                'is_history'          => $isHistory,
                'wa_timestamp'        => Carbon::createFromTimestamp((int) $m['timestamp']),
            ],
        );
    }
}
