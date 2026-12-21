<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DomainReview extends Model
{
    use HasUuids, BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'domain_id', 'due_date', 'status',
        'reviewed_by', 'reviewed_at', 'notes', 'ticket_id',
    ];

    protected $casts = [
        'due_date'    => 'date',
        'reviewed_at' => 'datetime',
    ];

    public function domain()
    {
        return $this->belongsTo(Domain::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }
}
