<?php

namespace App\Jobs;

use App\Models\Broadcast;
use App\Models\Client;
use App\Models\Tenant;
use App\Models\WhatsappContact;
use App\Notifications\BroadcastNotification;
use App\Services\Whatsapp\WhatsappCloudSender;
use App\Services\Whatsapp\WhatsappFollowupCadenceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Does the actual per-recipient sending for a Broadcast. Runs on a real
 * queue worker (systemd unit mobilling-queue.service, `queue:work
 * --queue=broadcasts`) rather than this app's default QUEUE_CONNECTION=sync
 * — dispatched explicitly onto the 'database' connection/'broadcasts' queue
 * (BroadcastController), so every other job in this app still runs inline
 * on 'sync' exactly as before; only broadcasts are routed to the worker.
 *
 * Previously ran inline via ->afterResponse() in the same php-fpm worker
 * that handled the request — that silently died partway through any
 * broadcast bigger than ~25 WhatsApp recipients, because
 * fastcgi_finish_request() does NOT reset PHP's own max_execution_time
 * (30s on this server's php8.2-fpm pool), and it also tied up one of only
 * 15 shared php-fpm workers on this box for the whole send. A real queue
 * worker has neither problem: CLI PHP has no execution-time cap, and it
 * never touches the web-serving php-fpm pool at all.
 *
 * Root cause the throttle below exists to fix: a 270-recipient WhatsApp
 * broadcast fired every send back-to-back with zero pacing and hit
 * MoSMS's own rate limit after the first ~60 ("429 Too Many Attempts"),
 * failing the remaining 210 outright. Not a fluke of that one send — the
 * loop had no throttling at all before this.
 *
 * Deliberately not tenant-scoped via auth() — a queue worker has no HTTP
 * auth context at all, so tenant/client lookups are explicit
 * withoutGlobalScopes() + stored ids, exactly like every other
 * background-style operation in this codebase (DocumentObserver,
 * CheckLicenses, etc.).
 */
class SendBroadcastJob implements ShouldQueue
{
    use Dispatchable, Queueable, InteractsWithQueue;

    /** Stay well under MoSMS's observed WhatsApp limit (~60 succeeded before every further send 429'd in under 15s). */
    private const WHATSAPP_THROTTLE_MICROSECONDS = 1_200_000;

    /** A 1000-recipient WhatsApp broadcast takes ~20 minutes at the throttle above — don't let the worker's own retry_after reclaim it as "stuck" and run it twice. */
    public int $timeout = 3600;

    /**
     * @param array<int, array{key: string, client_id: ?string, name: ?string, phone: ?string, email: ?string}> $recipients
     *   Not necessarily real Client rows — a source like "MoSMS contacts" has no
     *   Client record at all, so each entry carries its own name/phone/email
     *   directly rather than just an id to re-fetch.
     */
    public function __construct(public string $broadcastId, public array $recipients) {}

    public function handle(): void
    {
        $broadcast = Broadcast::withoutGlobalScopes()->find($this->broadcastId);
        if (!$broadcast) {
            return;
        }

        $tenant = Tenant::withoutGlobalScopes()->find($broadcast->tenant_id);
        if (!$tenant) {
            return;
        }

        // Real Clients get fetched fresh (their own whatsappOptedOut()/stored data
        // matters); anything else becomes an unsaved Client just to carry
        // name/phone/email/tenant through Notifiable/the channel classes, which
        // only ever read those attributes — never require a persisted row.
        $clientIds = collect($this->recipients)->pluck('client_id')->filter()->all();
        $clients = empty($clientIds) ? collect() : Client::withoutGlobalScopes()->whereIn('id', $clientIds)->get()->keyBy('id');

        $notification = new BroadcastNotification($broadcast, $tenant);
        $throttle = $broadcast->channel === 'whatsapp';
        $cloud = $broadcast->channel === 'whatsapp' ? app(WhatsappCloudSender::class) : null;
        $cloudAccount = $cloud?->account();

        $sent = $broadcast->sent_client_ids ?? [];
        $failed = $broadcast->failed_client_ids ?? [];
        // If this job is re-run from scratch (queue worker restart after retry_after elapses,
        // a stale reservation picked up again, etc.), never re-message someone already recorded
        // as sent/failed on this broadcast -- real customers would otherwise get duplicated.
        $alreadyProcessed = array_flip(array_merge(
            array_column($sent, 'key'),
            array_column($failed, 'key'),
        ));

        foreach ($this->recipients as $recipient) {
            if (isset($alreadyProcessed[$recipient['key']])) {
                continue;
            }

            // WhatsApp ad leads: our own +255 689 011 111 Cloud API account, not the
            // MoSMS-routed WhatsAppService every other recipient uses -- they only ever
            // messaged that number, so a reply from a different one would be unrecognizable.
            if (($recipient['source'] ?? null) === 'whatsapp_contacts') {
                try {
                    if (!$cloudAccount) {
                        throw new \RuntimeException('WhatsApp account not configured.');
                    }
                    $result = $this->sendToWhatsappContact($cloud, $cloudAccount, $recipient, $broadcast->whatsapp_body ?? $broadcast->body);
                    if (!$result['ok']) {
                        throw new \RuntimeException($result['error']);
                    }
                    $sent[] = $recipient;
                } catch (\Throwable $e) {
                    $failed[] = $recipient + ['reason' => $e->getMessage()];
                    Log::warning("Broadcast {$broadcast->id}: send failed for {$recipient['key']}: {$e->getMessage()}");
                }

                $broadcast->update([
                    'sent_count' => count($sent),
                    'failed_count' => count($failed),
                    'sent_client_ids' => $sent,
                    'failed_client_ids' => $failed,
                ]);

                if ($throttle) {
                    usleep(self::WHATSAPP_THROTTLE_MICROSECONDS);
                }
                continue;
            }

            $notifiable = $recipient['client_id'] ? $clients->get($recipient['client_id']) : null;
            $notifiable ??= new Client([
                'tenant_id' => $tenant->id,
                'name' => $recipient['name'],
                'phone' => $recipient['phone'],
                'email' => $recipient['email'],
            ]);

            try {
                // Not $notifiable->notify() — BroadcastNotification implements
                // ShouldQueue, so a plain ->notify() re-queues it even under
                // QUEUE_CONNECTION=sync, and Laravel then serializes $notifiable
                // as a ModelIdentifier by primary key. A "MoSMS contacts" recipient
                // is an unsaved Client (no id), so that identifier restores to an
                // EMPTY collection with no exception at all — the notification
                // silently sends to nobody, yet this loop still records it as
                // sent. sendNow() delivers inline, skipping that round-trip.
                Notification::sendNow($notifiable, $notification);
                $sent[] = $recipient;
            } catch (\Throwable $e) {
                $failed[] = $recipient + ['reason' => $e->getMessage()];
                Log::warning("Broadcast {$broadcast->id}: send failed for {$recipient['key']}: {$e->getMessage()}");
            }

            $broadcast->update([
                'sent_count' => count($sent),
                'failed_count' => count($failed),
                'sent_client_ids' => $sent,
                'failed_client_ids' => $failed,
            ]);

            if ($throttle) {
                usleep(self::WHATSAPP_THROTTLE_MICROSECONDS);
            }
        }
    }

    /**
     * Free text if the lead messaged us within the last 24h (session window); otherwise the
     * approved lead_check_in template, which ignores the composed body and only carries the
     * lead's name -- Meta rejects free text outside the window outright.
     */
    private function sendToWhatsappContact(WhatsappCloudSender $cloud, $account, array $recipient, ?string $body): array
    {
        $phone = preg_replace('/\D+/', '', $recipient['phone']);
        $contact = WhatsappContact::withoutGlobalScopes()->find($recipient['contact_id']);

        $lastInboundAt = $contact?->messages()->where('direction', 'in')->max('wa_timestamp');
        $withinWindow = $lastInboundAt && now()->diffInHours($lastInboundAt) < 24;

        $sentBody = $withinWindow && $body ? $body : null;
        $result = $sentBody
            ? $cloud->sendText($account, $phone, $sentBody)
            : $cloud->sendTemplate(
                $account, $phone,
                WhatsappFollowupCadenceService::TEMPLATE_NAME,
                WhatsappFollowupCadenceService::TEMPLATE_LANGUAGE,
                [$recipient['name'] ?: 'Mteja']
            );

        // Same as every other WhatsApp send path -- without this, a broadcast message never
        // shows up in the contact's own message thread (Messages tab / MessageThreadDrawer).
        if ($result['ok'] && $contact) {
            \App\Models\WhatsappMessage::create([
                'tenant_id'           => $contact->tenant_id,
                'account_id'          => $account->id,
                'wa_message_id'       => $result['wa_message_id'],
                'contact_phone'       => $phone,
                'whatsapp_contact_id' => $contact->id,
                'direction'           => 'out',
                'source'              => 'api',
                'msg_type'            => $sentBody ? 'text' : 'template',
                'body'                => $sentBody ?? WhatsappFollowupCadenceService::TEMPLATE_NAME,
                'is_history'          => false,
                'wa_timestamp'        => now(),
            ]);
        }

        return $result;
    }
}
