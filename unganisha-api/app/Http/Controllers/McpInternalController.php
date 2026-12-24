<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Portal\PortalOrderController;
use App\Models\Client;
use App\Models\User;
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
}
