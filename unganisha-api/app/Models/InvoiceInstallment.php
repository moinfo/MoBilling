<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class InvoiceInstallment extends Model
{
    use HasUuids;

    protected $fillable = [
        'id', 'document_id', 'sequence', 'label', 'percent', 'amount', 'status', 'paid_at',
    ];

    protected $casts = [
        'percent' => 'decimal:2',
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    public function document()
    {
        return $this->belongsTo(Document::class);
    }

    public function payments()
    {
        return $this->hasMany(PaymentIn::class, 'invoice_installment_id');
    }
}
