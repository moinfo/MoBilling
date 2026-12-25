<?php

namespace App\Http\Controllers;

use App\Models\Refund;
use App\Models\WhatsappCampaign;
use App\Models\WhatsappContact;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WhatsappCampaignController extends Controller
{
    public function index()
    {
        $campaigns = WhatsappCampaign::withCount([
            'contacts as leads_count',
            'contacts as converted_count' => fn ($q) => $q->whereNotNull('client_id'),
        ])->latest('start_date')->get();

        foreach ($campaigns as $campaign) {
            $campaign->revenue = $this->revenueFor($campaign);
            $campaign->cost_per_paying_customer = $campaign->converted_count > 0
                ? round((float) $campaign->budget / $campaign->converted_count, 2)
                : null;
        }

        return response()->json($campaigns);
    }

    /**
     * Lifetime revenue from every client this campaign converted: every payment they've ever
     * made (not just the order that converted them), minus refunds. A payment's own client_id
     * is often null on gateway (Pesapal) rows, so it falls back to the invoice's client — same
     * COALESCE the MCP's v_mcp_invoice_payments view uses.
     */
    private function revenueFor(WhatsappCampaign $campaign): float
    {
        $clientIds = WhatsappContact::withoutGlobalScopes()
            ->where('campaign_id', $campaign->id)
            ->whereNotNull('client_id')
            ->pluck('client_id')
            ->all();

        if (empty($clientIds)) {
            return 0.0;
        }

        $paid = (float) DB::table('payments_in as p')
            ->leftJoin('documents as d', 'd.id', '=', 'p.document_id')
            ->whereIn(DB::raw('COALESCE(p.client_id, d.client_id)'), $clientIds)
            ->sum('p.amount');

        $refunded = (float) Refund::withoutGlobalScopes()->whereIn('client_id', $clientIds)->sum('amount');

        return round($paid - $refunded, 2);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name'       => 'required|string|max:255',
            'start_date' => 'required|date',
            'end_date'   => 'nullable|date|after_or_equal:start_date',
            'budget'     => 'required|numeric|min:0',
            'notes'      => 'nullable|string',
        ]);

        $campaign = WhatsappCampaign::create($data);

        return response()->json($campaign, 201);
    }

    public function update(Request $request, WhatsappCampaign $whatsappCampaign)
    {
        $data = $request->validate([
            'name'       => 'sometimes|string|max:255',
            'start_date' => 'sometimes|date',
            'end_date'   => 'nullable|date|after_or_equal:start_date',
            'budget'     => 'sometimes|numeric|min:0',
            'notes'      => 'nullable|string',
        ]);

        $whatsappCampaign->update($data);

        return response()->json($whatsappCampaign);
    }

    public function destroy(WhatsappCampaign $whatsappCampaign)
    {
        $whatsappCampaign->delete();
        return response()->json(null, 204);
    }
}
