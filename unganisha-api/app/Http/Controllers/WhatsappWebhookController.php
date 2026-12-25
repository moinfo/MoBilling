<?php

namespace App\Http\Controllers;

use App\Jobs\Whatsapp\ProcessWhatsappWebhookPayload;
use App\Models\WhatsappWebhookLog;
use Illuminate\Http\Request;

/**
 * Meta's WhatsApp webhook: public, unauthenticated -- Meta calls this directly, verified by
 * signature instead of a session. Responds fast (store-then-queue) per Meta's guidance, since
 * a single webhook (especially a history chunk) can hold thousands of messages.
 */
class WhatsappWebhookController extends Controller
{
    public function verify(Request $request)
    {
        // PHP turns "hub.mode" etc. into "hub_mode" in $_GET automatically (dots in query-string
        // keys aren't valid PHP variable-name characters) -- this is the correct way to read them.
        $token = (string) config('services.meta_whatsapp.webhook_verify_token');
        if ($request->query('hub_mode') === 'subscribe' && $token !== ''
            && hash_equals($token, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
        }

        return response('', 403);
    }

    public function receive(Request $request)
    {
        $secret = (string) config('services.meta_whatsapp.app_secret');
        $signature = (string) $request->header('X-Hub-Signature-256', '');
        $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $secret);

        if ($secret === '' || !hash_equals($expected, $signature)) {
            return response()->json(['error' => 'bad signature'], 403);
        }

        $payload = $request->json()->all();

        $log = WhatsappWebhookLog::create([
            'field'       => $payload['entry'][0]['changes'][0]['field'] ?? null,
            'payload'     => $payload,
            'received_at' => now(),
        ]);

        ProcessWhatsappWebhookPayload::dispatch($log->id);

        return response()->json(['status' => 'ok']);
    }
}
