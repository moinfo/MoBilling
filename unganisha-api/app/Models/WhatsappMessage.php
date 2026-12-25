<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class WhatsappMessage extends Model
{
    use HasUuids, BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'account_id', 'wa_message_id', 'contact_phone', 'whatsapp_contact_id',
        'direction', 'source', 'msg_type', 'body', 'media_id', 'media_mime', 'caption',
        'referral_json', 'campaign_id', 'status', 'is_history', 'wa_timestamp',
    ];

    protected $casts = [
        'referral_json' => 'array',
        'is_history'    => 'boolean',
        'wa_timestamp'  => 'datetime',
    ];

    public function account()
    {
        return $this->belongsTo(WhatsappAccount::class, 'account_id');
    }

    public function contact()
    {
        return $this->belongsTo(WhatsappContact::class, 'whatsapp_contact_id');
    }

    public function campaign()
    {
        return $this->belongsTo(WhatsappCampaign::class, 'campaign_id');
    }
}
