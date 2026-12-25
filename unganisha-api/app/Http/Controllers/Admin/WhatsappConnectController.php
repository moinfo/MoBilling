<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\WhatsappAccount;
use App\Models\WhatsappWebhookLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Admin-only setup for WhatsApp Business "coexistence" (Embedded Signup for an existing
 * WhatsApp Business app number) -- see docs/whatsapp-coexistence.md. The manual Meta-dashboard
 * steps (Tech Provider status, Facebook Login config, Embedded Signup configuration, webhook
 * subscription, app secret) have to be done by the owner first; this controller is the server
 * side of the page that completes the signup once those exist.
 */
class WhatsappConnectController extends Controller
{
    public function status(Request $request)
    {
        $account = WhatsappAccount::where('tenant_id', $request->user()->tenant_id)->latest()->first();
        $cfg = config('services.meta_whatsapp');

        return response()->json([
            'data' => $account ? [
                'phone_number_id'          => $account->phone_number_id,
                'display_phone'            => $account->display_phone,
                'waba_id'                  => $account->waba_id,
                'status'                   => $account->status,
                'onboarded_at'             => $account->onboarded_at,
                'contacts_sync_request_id' => $account->contacts_sync_request_id,
                'history_sync_request_id' => $account->history_sync_request_id,
            ] : null,
            // Not secret: app_id and the Embedded Signup config_id are meant to run client-side.
            'fb_app_id'       => $cfg['app_id'],
            'fb_config_id'    => $cfg['es_config_id'],
            'fb_graph_version' => $cfg['graph_version'],
            'ready'           => (bool) ($cfg['app_id'] && $cfg['es_config_id']),
        ]);
    }

    /** Logs every Embedded Signup postMessage event (FINISH/CANCEL/ERROR/...) for support. */
    public function esLog(Request $request)
    {
        WhatsappWebhookLog::create([
            'field'       => 'es_event:' . ($request->input('event') ?? 'unknown'),
            'payload'     => $request->all(),
            'received_at' => now(),
        ]);

        return response()->json(['logged' => true]);
    }

    public function esComplete(Request $request)
    {
        $data = $request->validate([
            'code'    => 'required|string',
            'session' => 'nullable|array',
        ]);

        $cfg = config('services.meta_whatsapp');
        $ver = $cfg['graph_version'];

        if (!$cfg['app_secret']) {
            return response()->json(['message' => 'META_APP_SECRET is not set yet -- finish the Meta dashboard steps first.'], 422);
        }

        // 1) Exchange the code for a business token. GET, query params (Meta's Access Token API).
        // The code lives ~5 minutes -- this must run immediately after FB.login() returns it.
        $tokenResp = Http::get("https://graph.facebook.com/{$ver}/oauth/access_token", [
            'client_id'     => $cfg['app_id'],
            'client_secret' => $cfg['app_secret'],
            'code'          => $data['code'],
        ]);
        if (!$tokenResp->successful() || !$tokenResp->json('access_token')) {
            return response()->json(['message' => 'Token exchange failed: ' . $tokenResp->body()], 422);
        }
        $accessToken = $tokenResp->json('access_token');

        // 2) Pull waba_id / phone_number_id out of whichever session shape Meta sent --
        // v4 gives data.waba_id, v5 gives data.messaging_account_ids[0] instead.
        $sessionData = $data['session']['data'] ?? [];
        $wabaId = $sessionData['waba_id'] ?? ($sessionData['messaging_account_ids'][0] ?? null);
        $phoneNumberId = $sessionData['phone_number_id'] ?? null;
        $businessId = $sessionData['business_id'] ?? null;

        if (!$wabaId) {
            return response()->json(['message' => 'No WABA id in the signup session.'], 422);
        }

        if (!$phoneNumberId) {
            $phonesResp = Http::withToken($accessToken)->get("https://graph.facebook.com/{$ver}/{$wabaId}/phone_numbers");
            $phoneNumberId = $phonesResp->json('data.0.id');
        }
        if (!$phoneNumberId) {
            return response()->json(['message' => 'Could not resolve the phone_number_id.'], 422);
        }

        // 3) Subscribe this app to the WABA's webhooks (required before messages will arrive).
        Http::withToken($accessToken)->post("https://graph.facebook.com/{$ver}/{$wabaId}/subscribed_apps");

        // 4) Confirm it's still on the Business app (coexistence), not moved to the Cloud API.
        $check = Http::withToken($accessToken)->get("https://graph.facebook.com/{$ver}/{$phoneNumberId}", [
            'fields' => 'is_on_biz_app,display_phone_number,platform_type',
        ]);

        $account = WhatsappAccount::updateOrCreate(
            ['phone_number_id' => $phoneNumberId],
            [
                'tenant_id'       => $request->user()->tenant_id,
                'business_id'     => $businessId,
                'waba_id'         => $wabaId,
                'display_phone'   => $check->json('display_phone_number'),
                'access_token'    => $accessToken,
                'status'          => 'connected',
                'onboarded_at'    => now(),
                'es_session_json' => $data['session'] ?? null,
            ],
        );

        // 5) One-time syncs -- contacts first, then history. Each can only ever run once;
        // if skipped, the owner must disconnect on the phone and onboard again.
        $syncs = [];
        foreach (['smb_app_state_sync' => 'contacts_sync_request_id', 'history' => 'history_sync_request_id'] as $syncType => $column) {
            $resp = Http::withToken($accessToken)->post("https://graph.facebook.com/{$ver}/{$phoneNumberId}/smb_app_data", [
                'messaging_product' => 'whatsapp',
                'sync_type'         => $syncType,
            ]);
            $requestId = $resp->json('request_id');
            $syncs[$syncType] = $requestId;
            if ($requestId) {
                $account->update([$column => $requestId]);
            }
        }

        return response()->json([
            'message' => $check->json('is_on_biz_app')
                ? 'Connected -- still on the WhatsApp Business app (coexistence confirmed).'
                : 'Connected, but is_on_biz_app is false -- check the dashboard, this may have moved to Cloud-API-only mode.',
            'data' => ['phone_number_id' => $phoneNumberId, 'waba_id' => $wabaId, 'syncs' => $syncs],
        ]);
    }
}
