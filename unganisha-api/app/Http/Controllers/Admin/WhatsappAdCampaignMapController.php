<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\WhatsappAdCampaignMap;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Maps a click-to-WhatsApp ad id to the campaign new leads from it should attribute to. */
class WhatsappAdCampaignMapController extends Controller
{
    public function index(Request $request)
    {
        return response()->json(
            WhatsappAdCampaignMap::with('campaign:id,name')
                ->where('tenant_id', $request->user()->tenant_id)
                ->get()
        );
    }

    public function store(Request $request)
    {
        $tenantId = $request->user()->tenant_id;
        $data = $request->validate([
            'ad_id'       => ['required', 'string', 'max:255', Rule::unique('whatsapp_ad_campaign_map')->where('tenant_id', $tenantId)],
            'campaign_id' => ['required', 'uuid', Rule::exists('whatsapp_campaigns', 'id')->where('tenant_id', $tenantId)],
        ]);

        $map = WhatsappAdCampaignMap::create($data);

        return response()->json($map->load('campaign:id,name'), 201);
    }

    public function destroy(WhatsappAdCampaignMap $whatsappAdCampaignMap)
    {
        $whatsappAdCampaignMap->delete();

        return response()->json(null, 204);
    }
}
