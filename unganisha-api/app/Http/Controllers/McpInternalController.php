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
