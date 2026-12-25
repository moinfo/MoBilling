<?php

namespace App\Services\Whatsapp;

use App\Models\WhatsappAccount;
use App\Models\WhatsappAdCampaignMap;
use App\Models\WhatsappContact;
use App\Support\PhoneNumber;

/**
 * Matches an inbound/outbound WhatsApp number to an existing WhatsappContact (by phone,
 * formats vary), or creates a new lead for one that's never been seen before -- auto-populating
 * the CRM straight from real traffic instead of someone typing it in after reading WhatsApp Web.
 */
class WhatsappMessageLinker
{
    /** @param array{source_url?:string,source_id?:string,source_type?:string,headline?:string,ctwa_clid?:string}|null $referral */
    public function findOrCreateContact(WhatsappAccount $account, string $waId, ?string $profileName, ?array $referral): WhatsappContact
    {
        $last9 = PhoneNumber::last9($waId);

        $existing = WhatsappContact::withoutGlobalScopes()
            ->where('tenant_id', $account->tenant_id)
            ->get(['id', 'phone', 'campaign_id'])
            ->first(fn ($c) => PhoneNumber::last9($c->phone) === $last9);

        if ($existing) {
            // Attribute to a campaign retroactively only if it doesn't have one yet --
            // never overwrite an existing attribution with a later ad click.
            if (!$existing->campaign_id && $referral) {
                $campaignId = $this->resolveCampaignId($account->tenant_id, $referral);
                if ($campaignId) {
                    $existing->update(['campaign_id' => $campaignId]);
                }
            }

            return WhatsappContact::withoutGlobalScopes()->find($existing->id);
        }

        return WhatsappContact::withoutGlobalScopes()->create([
            'tenant_id'    => $account->tenant_id,
            'name'         => $profileName ?: ('+' . $waId),
            'phone'        => '+' . $waId,
            'label'        => 'lead',
            'source'       => $referral ? 'whatsapp_ad' : 'direct',
            'campaign_id'  => $referral ? $this->resolveCampaignId($account->tenant_id, $referral) : null,
        ]);
    }

    private function resolveCampaignId(string $tenantId, array $referral): ?string
    {
        $adId = $referral['source_id'] ?? null;
        if (!$adId) {
            return null;
        }

        return WhatsappAdCampaignMap::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('ad_id', $adId)
            ->value('campaign_id');
    }
}
