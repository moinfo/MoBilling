<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class WhatsappFollowupTouch extends Model
{
    use HasUuids, BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'whatsapp_contact_id', 'channel', 'day_mark', 'scheduled_for',
        'status', 'completed_at', 'completed_by', 'body', 'notes',
    ];

    protected $casts = [
        'scheduled_for' => 'date',
        'completed_at'  => 'datetime',
    ];

    public function contact()
    {
        return $this->belongsTo(WhatsappContact::class, 'whatsapp_contact_id');
    }

    public function completedBy()
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}
