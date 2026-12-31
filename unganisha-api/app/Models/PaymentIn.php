<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PaymentIn extends Model
{
    use HasFactory, HasUuids, BelongsToTenant;

    protected $table = 'payments_in';

    protected $fillable = [
        'tenant_id', 'client_id', 'document_id', 'invoice_installment_id', 'receipt_number', 'amount', 'payment_date',
        'payment_method', 'reference', 'notes', 'attachment_path', 'received_by', 'legacy_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'payment_date' => 'date',
    ];

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function receiver()
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function document()
    {
        return $this->belongsTo(Document::class);
    }

    public function installment()
    {
        return $this->belongsTo(InvoiceInstallment::class, 'invoice_installment_id');
    }
}
