<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class WhatsappAdCampaignMap extends Model
{
    use HasUuids, BelongsToTenant;

    protected $fillable = ['tenant_id', 'ad_id', 'campaign_id'];

    public function campaign()
    {
        return $this->belongsTo(WhatsappCampaign::class, 'campaign_id');
    }
}
