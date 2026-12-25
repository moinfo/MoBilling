<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class WhatsappAccount extends Model
{
    use HasUuids, BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'business_id', 'waba_id', 'phone_number_id', 'display_phone',
        'access_token', 'status', 'contacts_sync_request_id', 'history_sync_request_id',
        'onboarded_at', 'es_session_json',
    ];

    protected $casts = [
        'access_token'   => 'encrypted',
        'onboarded_at'   => 'datetime',
        'es_session_json' => 'array',
    ];

    public function messages()
    {
        return $this->hasMany(WhatsappMessage::class, 'account_id');
    }
}
