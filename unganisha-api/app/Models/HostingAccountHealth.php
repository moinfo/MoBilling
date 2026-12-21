<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class HostingAccountHealth extends Model
{
    use HasUuids, BelongsToTenant;

    protected $table = 'hosting_account_health';

    protected $fillable = [
        'tenant_id', 'hosting_account_id', 'domain', 'status', 'fault',
        'http_status_code', 'response_time_ms', 'consecutive_failures',
        'last_checked_at', 'last_ok_at', 'last_alerted_at', 'ticket_id', 'client_notified_at',
    ];

    protected $casts = [
        'last_checked_at'    => 'datetime',
        'last_ok_at'         => 'datetime',
        'last_alerted_at'    => 'datetime',
        'client_notified_at' => 'datetime',
    ];

    public function hostingAccount()
    {
        return $this->belongsTo(HostingAccount::class);
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }
}
