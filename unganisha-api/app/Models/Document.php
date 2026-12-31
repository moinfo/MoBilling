<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Document extends Model
{
    use HasFactory, HasUuids, SoftDeletes, BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'client_id', 'type', 'document_number',
        'parent_id', 'date', 'due_date', 'subtotal', 'discount_amount',
        'tax_amount', 'total', 'notes', 'status', 'overdue_stage', 'created_by', 'legacy_id',
        'collection_reviewed_by', 'collection_reviewed_at', 'collection_review_notes',
        'allow_installments', 'installment_start_after',
    ];

    protected $casts = [
        'date' => 'date',
        'due_date' => 'date',
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'collection_reviewed_at' => 'datetime',
        'allow_installments' => 'boolean',
    ];

    protected static function booted(): void
    {
        // A zero-total document (e.g. a free domain transfer, a 100%-discounted
        // invoice) has nothing left to collect, so it should never sit as
        // "sent" waiting for a payment that will never arrive. Every invoice
        // creation path across the app sets status => 'sent' the same way, so
        // this one hook covers all of them instead of patching each site.
        static::saving(function (Document $document) {
            if ($document->status === 'sent' && (float) $document->total <= 0) {
                $document->status = 'paid';
            }
        });
    }

    public function collectionReviewedBy()
    {
        return $this->belongsTo(User::class, 'collection_reviewed_by');
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function items()
    {
        return $this->hasMany(DocumentItem::class);
    }

    public function payments()
    {
        return $this->hasMany(PaymentIn::class);
    }

    public function refunds()
    {
        return $this->hasMany(Refund::class);
    }

    public function installments()
    {
        return $this->hasMany(InvoiceInstallment::class)->orderBy('sequence');
    }

    /**
     * Whether work/provisioning is authorized to start given this invoice's
     * installment_start_after rule - informational only (there is no
     * automated provisioning trigger for one-off project invoices like
     * website/design work, unlike hosting/domain subscriptions, which are
     * untouched and still gate on status === 'paid' via
     * SubscriptionActivationService).
     */
    public function getWorkCanStartAttribute(): bool
    {
        if (!$this->allow_installments) {
            return $this->status === 'paid';
        }

        if ($this->installment_start_after === 'first_installment') {
            $first = $this->installments->sortBy('sequence')->first();

            return (bool) $first && $first->status === 'paid';
        }

        return $this->status === 'paid';
    }

    public function followups()
    {
        return $this->hasMany(Followup::class);
    }

    public function parent()
    {
        return $this->belongsTo(Document::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(Document::class, 'parent_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function communicationLogs()
    {
        return $this->hasMany(CommunicationLog::class, 'client_id', 'client_id')
            ->whereRaw("JSON_EXTRACT(metadata, '$.document_id') = ?", [$this->id]);
    }

    public function getPaidAmountAttribute()
    {
        // Net paid = payments received − refunds returned. A refund correctly drops
        // the paid amount so the invoice reverts to partial/sent and balance_due rises.
        //
        // Prefer an eager-loaded sum (->withSum('payments', 'amount')) to avoid
        // running one SUM query per document when listing many invoices. Refunds
        // are rare, so ->withSum('refunds', 'amount') is optional: when it is not
        // eager-loaded we fall back to a per-row query only for the refund side.
        if (array_key_exists('payments_sum_amount', $this->attributes)) {
            $paid = (float) ($this->attributes['payments_sum_amount'] ?? 0);
            $refunded = array_key_exists('refunds_sum_amount', $this->attributes)
                ? (float) ($this->attributes['refunds_sum_amount'] ?? 0)
                : (float) $this->refunds()->sum('amount');

            return round($paid - $refunded, 2);
        }

        return round((float) $this->payments()->sum('amount') - (float) $this->refunds()->sum('amount'), 2);
    }

    public function getBalanceDueAttribute()
    {
        return $this->total - $this->paid_amount;
    }
}
