<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use App\Traits\BelongsToTenant;

class WhatsappContact extends Model
{
    use HasUuids, BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'name',
        'phone',
        'label',
        'is_important',
        'source',
        'campaign_id',
        'notes',
        'next_followup_date',
        'assigned_to',
        'client_id',
        'services',
        'created_by',
        'followup_opt_out_at',
    ];

    protected $casts = [
        'is_important'        => 'boolean',
        'next_followup_date'  => 'date',
        'services'            => 'array',
        'followup_opt_out_at' => 'datetime',
    ];

    public function followups()
    {
        return $this->hasMany(WhatsappFollowup::class, 'whatsapp_contact_id')->latest('call_date');
    }

    public function followupTouches()
    {
        return $this->hasMany(WhatsappFollowupTouch::class, 'whatsapp_contact_id');
    }

    /**
     * Whether the automated follow-up cadence should still be running for this lead --
     * stops once they've converted, been explicitly opted out, or a staff call logged
     * them as not interested. Checked at send-time, not at touch-generation time, so a
     * lead that converts mid-cadence just has its remaining touches silently never fire.
     */
    public function followupCadenceActive(): bool
    {
        // 'lead' is the only stage the automated nurture cadence is for -- any label past it
        // (new_customer, new_order, follow_up, pending_payment, paid, order_complete) means
        // either a real conversion or a human already actively working them, so the blind
        // automated touches should stop regardless of whether client_id ever got set.
        if ($this->client_id || $this->label !== 'lead') {
            return false;
        }
        if ($this->followup_opt_out_at) {
            return false;
        }
        return !$this->followups()->whereIn('outcome', ['not_interested', 'converted'])->exists();
    }

    public function messages()
    {
        return $this->hasMany(WhatsappMessage::class, 'whatsapp_contact_id');
    }

    public function campaign()
    {
        return $this->belongsTo(WhatsappCampaign::class, 'campaign_id');
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function assignedUser()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
