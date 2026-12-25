<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Portal\PortalOrderController;
use App\Models\Client;
use App\Models\User;
use App\Models\WhatsappCampaign;
use App\Models\WhatsappContact;
use App\Models\WhatsappFollowup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Session-less API for the MCP server: create a client / place a simple
 * order, scoped to one fixed tenant, attributed to one real staff user
 * (config('services.mcp_internal.*')). No addons/coupon/domain-registration/
 * admin-discount here — createOrder forwards to the real
 * PortalOrderController::store() so pricing, tax and invoice numbering never
 * drift from the page staff actually use; it only exposes a deliberately
 * narrow field set (v1 scope: product + client only).
 */
class McpInternalController extends Controller
{
    private function assertKey(Request $request): void
    {
        $key = (string) config('services.mcp_internal.key');
        if ($key === '' || !hash_equals($key, (string) $request->header('X-Mcp-Key'))) {
            abort(401, 'Invalid MCP key');
        }
    }

    private function actingUser(): User
    {
        return User::findOrFail(config('services.mcp_internal.author_id'));
    }

    /** Sets the acting staff user as the current request's auth user, so the
     *  real controllers' tenant scoping, auth()->id() and permission checks
     *  resolve exactly as if that user had made the call themselves. */
    private function impersonate(Request $request): void
    {
        $user = $this->actingUser();
        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);
    }

    public function createClient(Request $request)
    {
        $this->assertKey($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $data = Validator::make($request->all(), [
            'name'    => 'required|string|max:255',
            'email'   => ['nullable', 'email', 'max:255', Rule::unique('clients')->where('tenant_id', $tenantId)],
            'phone'   => ['nullable', 'string', 'max:20', Rule::unique('clients')->where('tenant_id', $tenantId)],
            'address' => 'nullable|string|max:1000',
            'tax_id'  => 'nullable|string|max:50',
            'first_name'   => 'nullable|string|max:255',
            'last_name'    => 'nullable|string|max:255',
            'company_name' => 'nullable|string|max:255',
            'city'         => 'nullable|string|max:255',
            'country'      => 'nullable|string|size:2',
        ])->validate();

        $client = Client::create($data + ['tenant_id' => $tenantId, 'status' => 'active']);

        return response()->json(['data' => [
            'id'    => $client->id,
            'name'  => $client->name,
            'email' => $client->email,
            'phone' => $client->phone,
        ]], 201);
    }

    /**
     * Simple order: product + client only (no addons/coupon/domain
     * register-transfer/admin-discount) — reuses the real order pipeline so
     * invoice totals/numbering/notifications are identical to a staff-placed
     * WHMCS-style "Add New Order".
     */
    public function createOrder(Request $request)
    {
        $this->assertKey($request);

        $mcpUser = $this->actingUser();
        Auth::setUser($mcpUser);
        $request->setUserResolver(fn () => $mcpUser);

        return app(PortalOrderController::class)->store($request);
    }

    /**
     * WhatsApp Contacts (leads/CRM): every action below forwards straight
     * into the real WhatsappContactController/WhatsappFollowupController
     * methods — ownership rules (authorizeAccess, view_all), phone-dedup
     * checks and convert-to-client logic stay exactly as staff experience
     * them, just attributed to the one fixed acting user above.
     */
    public function listContacts(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->index($request);
    }

    public function contactStats(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->stats();
    }

    public function storeContact(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->store($request);
    }

    public function updateContact(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->update($request, WhatsappContact::findOrFail($id));
    }

    public function destroyContact(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->destroy(WhatsappContact::findOrFail($id));
    }

    public function convertContact(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->convertToClient($request, WhatsappContact::findOrFail($id));
    }

    public function claimContact(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->claim(WhatsappContact::findOrFail($id));
    }

    public function unclaimContact(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->unclaim(WhatsappContact::findOrFail($id));
    }

    public function claimBulkContacts(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->claimBulk($request);
    }

    public function assignContact(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->assign($request, WhatsappContact::findOrFail($id));
    }

    public function listFollowups(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappFollowupController::class)->index(WhatsappContact::findOrFail($id));
    }

    public function storeFollowup(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappFollowupController::class)->store($request, WhatsappContact::findOrFail($id));
    }

    public function destroyFollowup(Request $request, string $id, string $followupId)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappFollowupController::class)->destroy(
            WhatsappContact::findOrFail($id),
            WhatsappFollowup::findOrFail($followupId)
        );
    }

    /** WhatsApp message history for one contact (by id or phone) -- "nani anatusubiri" support. */
    public function listMessages(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $data = $request->validate([
            'contact_id' => 'nullable|uuid',
            'phone'      => 'nullable|string',
            'limit'      => 'nullable|integer|min:1|max:500',
        ]);

        $query = \App\Models\WhatsappMessage::with('contact:id,name,phone');
        if (!empty($data['contact_id'])) {
            $query->where('whatsapp_contact_id', $data['contact_id']);
        } elseif (!empty($data['phone'])) {
            $digits = preg_replace('/\D+/', '', $data['phone']);
            $query->where('contact_phone', 'like', '%' . substr($digits, -9));
        } else {
            return response()->json(['message' => 'Provide contact_id or phone.'], 422);
        }

        return response()->json(
            $query->orderByDesc('wa_timestamp')->limit($data['limit'] ?? 100)->get()
        );
    }

    /**
     * Sends a real free-text WhatsApp message from +255 689 011 111 via the Cloud API.
     * Only works inside WhatsApp's 24-hour customer-service window (Meta rejects free-text
     * outside it -- a template would be needed, not supported here). Stores the sent message as
     * source=api so it shows in the thread/Messages tab like any other message. Never marks
     * anything paid or financial -- this is messaging only.
     */
    public function sendWhatsappMessage(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $data = $request->validate([
            'contact_id' => 'nullable|uuid',
            'phone'      => 'nullable|string',
            'text'       => 'required|string|max:4096',
        ]);

        if (empty($data['contact_id']) && empty($data['phone'])) {
            return response()->json(['message' => 'Provide contact_id or phone.'], 422);
        }

        $account = \App\Models\WhatsappAccount::where('phone_number_id', '1547708075328655')->first();
        if (!$account) {
            return response()->json(['message' => 'WhatsApp account not configured.'], 422);
        }

        if (!empty($data['contact_id'])) {
            $contact = \App\Models\WhatsappContact::findOrFail($data['contact_id']);
            $phone = preg_replace('/\D+/', '', $contact->phone);
        } else {
            $phone = preg_replace('/\D+/', '', $data['phone']);
            $linker = app(\App\Services\Whatsapp\WhatsappMessageLinker::class);
            $contact = $linker->findOrCreateContact($account, $phone, null, null);
        }

        $ver = config('services.meta_whatsapp.graph_version');
        $resp = \Illuminate\Support\Facades\Http::withToken($account->access_token)
            ->post("https://graph.facebook.com/{$ver}/{$account->phone_number_id}/messages", [
                'messaging_product' => 'whatsapp',
                'recipient_type'    => 'individual',
                'to'                => $phone,
                'type'              => 'text',
                'text'              => ['body' => $data['text']],
            ]);

        if (!$resp->successful()) {
            $err = $resp->json('error.message') ?? 'Failed to send message.';
            \Illuminate\Support\Facades\Log::warning('mcp_internal.send_whatsapp_message failed', [
                'phone' => $phone, 'error' => $err, 'meta' => $resp->json('error'),
            ]);
            return response()->json(['message' => $err], 422);
        }

        $waMessageId = $resp->json('messages.0.id');

        \App\Models\WhatsappMessage::create([
            'account_id'          => $account->id,
            'wa_message_id'       => $waMessageId,
            'contact_phone'       => $phone,
            'whatsapp_contact_id' => $contact->id,
            'direction'           => 'out',
            'source'              => 'api',
            'msg_type'            => 'text',
            'body'                => $data['text'],
            'is_history'          => false,
            'wa_timestamp'        => now(),
        ]);

        \Illuminate\Support\Facades\Log::info('mcp_internal.send_whatsapp_message', ['phone' => $phone, 'contact_id' => $contact->id]);

        return response()->json([
            'wa_message_id' => $waMessageId,
            'contact_id'    => $contact->id,
            'phone'         => $phone,
            'status'        => 'sent',
        ]);
    }

    /**
     * One-time manual import of a customer's old WhatsApp Web chat, for numbers where
     * Meta's smb_app_data history sync isn't available (not onboarded via Embedded
     * Signup). Writes only to our own whatsapp_messages table as is_history=1,
     * source=manual_web — never sends a WhatsApp message, never touches webhook-sourced
     * rows. wa_message_id is a deterministic hash so re-running the same import is a
     * no-op (dedup), not a duplicate.
     */
    public function importWhatsappHistory(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $data = $request->validate([
            'phone'                => 'required|string',
            'contact_name'         => 'nullable|string',
            'messages'             => 'required|array|min:1|max:200',
            'messages.*.direction' => ['required', Rule::in(['in', 'out'])],
            'messages.*.sent_at'   => 'required|date',
            'messages.*.text'      => 'required|string',
            'messages.*.kind'      => ['nullable', Rule::in(['text', 'image', 'document', 'audio', 'video', 'other'])],
        ]);

        foreach ($data['messages'] as $i => $m) {
            if (\Carbon\Carbon::parse($m['sent_at'])->isFuture()) {
                return response()->json(['message' => "messages.$i.sent_at is in the future."], 422);
            }
        }

        $account = \App\Models\WhatsappAccount::where('phone_number_id', '1547708075328655')->first();
        if (!$account) {
            return response()->json(['message' => 'WhatsApp account not configured.'], 422);
        }

        $phone = preg_replace('/\D+/', '', $data['phone']);
        $last9 = \App\Support\PhoneNumber::last9($phone);
        $contactBefore = \App\Models\WhatsappContact::query()
            ->get(['id', 'phone'])
            ->first(fn ($c) => \App\Support\PhoneNumber::last9($c->phone) === $last9);

        $linker = app(\App\Services\Whatsapp\WhatsappMessageLinker::class);
        $contact = $linker->findOrCreateContact($account, $phone, $data['contact_name'] ?? null, null);

        $inserted = 0;
        $skipped = 0;
        foreach ($data['messages'] as $m) {
            $waMessageId = 'hist_' . sha1($phone . '|' . $m['direction'] . '|' . $m['sent_at'] . '|' . $m['text']);
            if (\App\Models\WhatsappMessage::where('wa_message_id', $waMessageId)->exists()) {
                $skipped++;
                continue;
            }
            \App\Models\WhatsappMessage::create([
                'account_id'          => $account->id,
                'wa_message_id'       => $waMessageId,
                'contact_phone'       => $phone,
                'whatsapp_contact_id' => $contact->id,
                'direction'           => $m['direction'],
                'source'              => 'manual_web',
                'msg_type'            => $m['kind'] ?? 'text',
                'body'                => mb_substr($m['text'], 0, 4096),
                'is_history'          => true,
                'wa_timestamp'        => $m['sent_at'],
            ]);
            $inserted++;
        }

        \Illuminate\Support\Facades\Log::info('mcp_internal.import_whatsapp_history', [
            'phone' => $phone,
            'count' => count($data['messages']),
            'inserted' => $inserted,
            'skipped_duplicates' => $skipped,
        ]);

        return response()->json([
            'inserted'           => $inserted,
            'skipped_duplicates' => $skipped,
            'contact_id'         => $contact->id,
            'created_contact'    => !$contactBefore,
        ]);
    }

    /** Read-only: how much manual history has been imported, overall or for one phone. */
    public function whatsappHistoryStatus(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $phone = $request->query('phone');
        $base = \App\Models\WhatsappMessage::where('source', 'manual_web')->where('is_history', true);

        if ($phone) {
            $digits = preg_replace('/\D+/', '', (string) $phone);
            $row = (clone $base)->where('contact_phone', $digits)
                ->selectRaw('count(*) as count, min(wa_timestamp) as oldest, max(wa_timestamp) as newest')
                ->first();
            return response()->json([
                'phone'  => $digits,
                'count'  => (int) $row->count,
                'oldest' => $row->oldest,
                'newest' => $row->newest,
            ]);
        }

        $rows = $base->selectRaw('contact_phone, count(*) as count, min(wa_timestamp) as oldest, max(wa_timestamp) as newest')
            ->groupBy('contact_phone')
            ->orderByDesc('count')
            ->get();

        return response()->json(['by_phone' => $rows]);
    }

    /**
     * Due/overdue call touches from the follow-up cadence -- a "call queue" meant to be pushed
     * into an external calendar (Google Calendar etc.) so a scheduled call is never silently
     * skipped. A touch keeps appearing here every day it stays pending; it only drops off once
     * a real call is logged via add_whatsapp_followup (which closes the oldest pending call
     * touch) or the lead's cadence otherwise stops (converted/opted out/not interested).
     */
    public function listWhatsappCallQueue(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $touches = \App\Models\WhatsappFollowupTouch::where('channel', 'call')
            ->where('status', 'pending')
            ->where('scheduled_for', '<=', now()->toDateString())
            ->with('contact:id,name,phone,label')
            ->orderBy('scheduled_for')
            ->get();

        $queue = $touches->filter(fn ($t) => $t->contact)->map(fn ($t) => [
            'touch_id'      => $t->id,
            'contact_id'    => $t->contact->id,
            'name'          => $t->contact->name,
            'phone'         => $t->contact->phone,
            'label'         => $t->contact->label,
            'day_mark'      => $t->day_mark,
            'scheduled_for' => $t->scheduled_for->toDateString(),
            // scheduled_for is always <= today here, so this is always >= 0 (0 = due today).
            'days_overdue'  => (int) now()->startOfDay()->diffInDays($t->scheduled_for),
        ])->values();

        return response()->json(['queue' => $queue]);
    }

    /** Full follow-up cadence (all 6 touches + any long-term drip ones) for one lead. */
    public function listFollowupTouches(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $contact = \App\Models\WhatsappContact::findOrFail($id);
        $touches = $contact->followupTouches()->orderBy('day_mark')
            ->get(['id', 'channel', 'day_mark', 'scheduled_for', 'status', 'completed_at', 'notes']);

        return response()->json([
            'contact_id'     => $contact->id,
            'cadence_active' => $contact->followupCadenceActive(),
            'opted_out_at'   => $contact->followup_opt_out_at,
            'touches'        => $touches,
        ]);
    }

    /** Overall follow-up cadence health, for monitoring pace/cost rather than any one lead. */
    public function followupCadenceStats(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $base = \App\Models\WhatsappFollowupTouch::query();

        return response()->json([
            'active_leads_in_cadence' => (clone $base)->where('status', 'pending')->distinct('whatsapp_contact_id')->count('whatsapp_contact_id'),
            'sent_today'              => (clone $base)->whereIn('status', ['sent', 'done'])->whereDate('completed_at', now()->toDateString())->count(),
            'sent_this_week'         => (clone $base)->whereIn('status', ['sent', 'done'])->where('completed_at', '>=', now()->subDays(7))->count(),
            // Cast to object: an empty PHP array always encodes as JSON [] -- a record-typed
            // consumer (the MCP tool's output schema) needs {} even when there's nothing yet.
            'sent_by_channel'        => (object) (clone $base)->whereIn('status', ['sent', 'done'])->selectRaw('channel, count(*) as c')->groupBy('channel')->pluck('c', 'channel')->toArray(),
            'calls_due_now'          => (clone $base)->where('channel', 'call')->where('status', 'pending')->where('scheduled_for', '<=', now()->toDateString())->count(),
            'opted_out_leads'        => \App\Models\WhatsappContact::whereNotNull('followup_opt_out_at')->count(),
        ]);
    }

    /** Stop the automated cadence for one lead -- cancels any still-pending touches. */
    public function optOutWhatsappFollowup(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $contact = \App\Models\WhatsappContact::findOrFail($id);
        $contact->update(['followup_opt_out_at' => now()]);
        $contact->followupTouches()->where('status', 'pending')->update(['status' => 'cancelled']);

        return response()->json(['contact_id' => $contact->id, 'opted_out_at' => $contact->followup_opt_out_at]);
    }

    /**
     * Pesapal payment link for one of our own invoices, so Claude can text the customer a
     * "pay here" link instead of just the invoice number. Forwards to the real public checkout
     * endpoint (no auth — the same one a customer's own browser hits), deliberately NOT
     * impersonated: that endpoint treats a logged-in portal user differently (callback URL), and
     * the payer here is the customer, not staff. This never marks anything paid — Pesapal's own
     * webhook does that once money actually moves.
     */
    public function getPaymentLink(Request $request, string $documentId)
    {
        $this->assertKey($request);

        $tenantId = config('services.mcp_internal.tenant_id');
        $doc = \App\Models\Document::withoutGlobalScopes()->find($documentId);
        if (!$doc || $doc->tenant_id !== $tenantId) {
            abort(404, 'Invoice not found.');
        }

        return app(InvoicePaymentController::class)->checkout($request, $documentId);
    }

    /** WhatsApp Campaigns ("Ad Campaigns" tab) — same forward-to-real-controller pattern. */
    public function listCampaigns(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappCampaignController::class)->index();
    }

    public function storeCampaign(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappCampaignController::class)->store($request);
    }

    public function updateCampaign(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappCampaignController::class)->update($request, WhatsappCampaign::findOrFail($id));
    }

    public function destroyCampaign(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappCampaignController::class)->destroy(WhatsappCampaign::findOrFail($id));
    }
}
