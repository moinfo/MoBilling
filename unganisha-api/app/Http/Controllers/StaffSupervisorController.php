<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Traits\AuthorizesPermissions;
use Illuminate\Http\Request;

class StaffSupervisorController extends Controller
{
    use AuthorizesPermissions;

    public function index()
    {
        $this->authorizePermission('staff_reports.review', 'staff_reports.settings');

        $tenantId = auth()->user()->tenant_id;

        $users = User::with('supervisor:id,name')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'supervisor_id', 'working_days']);

        return response()->json([
            'data' => $users->map(fn ($u) => [
                'id'           => $u->id,
                'name'         => $u->name,
                'supervisor'   => $u->supervisor ? ['id' => $u->supervisor->id, 'name' => $u->supervisor->name] : null,
                'working_days' => $u->working_days,
            ]),
        ]);
    }

    public function update(Request $request, string $userId)
    {
        $this->authorizePermission('staff_reports.settings');

        $tenantId = auth()->user()->tenant_id;

        $staff = User::where('tenant_id', $tenantId)->findOrFail($userId);

        $data = $request->validate([
            'supervisor_id' => [
                'nullable',
                'uuid',
                function ($attr, $value, $fail) use ($tenantId, $userId) {
                    if ($value === $userId) {
                        $fail('A user cannot be their own supervisor.');
                        return;
                    }
                    $exists = User::where('tenant_id', $tenantId)->where('id', $value)->exists();
                    if (!$exists) $fail('Supervisor not found in this organisation.');
                },
            ],
            // null/omitted = follow the company-wide default in Staff Report Settings.
            'working_days'   => 'nullable|array',
            'working_days.*' => 'integer|min:1|max:7',
        ]);

        // Each field is independent — a working_days-only call (or a
        // supervisor_id-only call) must leave the other one untouched, not
        // reset it to null just because it wasn't part of this particular
        // request.
        $staff->update([
            ...(array_key_exists('supervisor_id', $data) ? ['supervisor_id' => $data['supervisor_id']] : []),
            ...(array_key_exists('working_days', $data) ? ['working_days' => $data['working_days'] ?: null] : []),
        ]);
        $staff->load('supervisor:id,name');

        return response()->json([
            'data' => [
                'id'           => $staff->id,
                'name'         => $staff->name,
                'supervisor'   => $staff->supervisor ? ['id' => $staff->supervisor->id, 'name' => $staff->supervisor->name] : null,
                'working_days' => $staff->working_days,
            ],
        ]);
    }
}