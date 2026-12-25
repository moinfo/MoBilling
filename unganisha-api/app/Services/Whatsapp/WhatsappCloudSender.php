<?php

namespace App\Services\Whatsapp;

use App\Models\WhatsappAccount;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin wrapper around our own +255 689 011 111 Cloud API account (whatsapp_accounts),
 * shared by send_whatsapp_message (free text), the follow-up cadence and Broadcast's
 * WhatsApp-Contacts source. Deliberately separate from WhatsAppService, which is the
 * generic per-tenant/MoSMS-routed system used for OTPs, receipts, etc. on a different number.
 */
class WhatsappCloudSender
{
    public function account(): ?WhatsappAccount
    {
        return WhatsappAccount::where('phone_number_id', '1547708075328655')->first();
    }

    /** Free-form text -- only deliverable inside the 24h customer-service window. */
    public function sendText(WhatsappAccount $account, string $phoneDigits, string $text): array
    {
        return $this->post($account, [
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => $phoneDigits,
            'type'              => 'text',
            'text'              => ['body' => $text],
        ]);
    }

    /** Approved template -- deliverable any time, in or out of the 24h window. */
    public function sendTemplate(WhatsappAccount $account, string $phoneDigits, string $templateName, string $language, array $bodyParams = []): array
    {
        $components = [];
        if (!empty($bodyParams)) {
            $components[] = [
                'type'       => 'body',
                'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => (string) $p], $bodyParams),
            ];
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'to'                => $phoneDigits,
            'type'              => 'template',
            'template'          => [
                'name'     => $templateName,
                'language' => ['code' => $language],
            ],
        ];
        if (!empty($components)) {
            $payload['template']['components'] = $components;
        }

        return $this->post($account, $payload);
    }

    /** @return array{ok: bool, wa_message_id: ?string, error: ?string} */
    private function post(WhatsappAccount $account, array $payload): array
    {
        $ver = config('services.meta_whatsapp.graph_version');
        $resp = Http::withToken($account->access_token)
            ->post("https://graph.facebook.com/{$ver}/{$account->phone_number_id}/messages", $payload);

        if (!$resp->successful()) {
            $error = $resp->json('error.message') ?? 'Failed to send message.';
            Log::warning('WhatsappCloudSender send failed', ['payload' => $payload, 'error' => $error, 'meta' => $resp->json('error')]);
            return ['ok' => false, 'wa_message_id' => null, 'error' => $error];
        }

        return ['ok' => true, 'wa_message_id' => $resp->json('messages.0.id'), 'error' => null];
    }
}
