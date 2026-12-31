<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Expense;
use App\Models\PaymentIn;
use App\Models\Payslip;
use App\Models\PettyCashTransaction;
use Barryvdh\DomPDF\Facade\Pdf;

class PdfService
{
    public function generate(Document $document)
    {
        $document->load(['items', 'client', 'tenant', 'installments', 'payments' => fn ($q) => $q->orderBy('payment_date')]);

        $tenant = $document->tenant;
        $paymentMethods = $tenant->payment_methods ?? [];

        return Pdf::loadView('pdf.document', [
            'document' => $document,
            'tenant' => $tenant,
            'client' => $document->client,
            'items' => $document->items,
            'payments' => $document->payments,
            'installments' => $document->installments,
            'paymentMethods' => $paymentMethods,
        ])->setPaper('a4');
    }

    public function generateReceipt(PaymentIn $payment, Document $document)
    {
        $document->load('client', 'tenant');
        $payment->loadMissing('installment');

        $totalPaid = $document->payments()->sum('amount');
        $balanceDue = $document->total - $totalPaid;
        $remainingInstallment = $document->installments()->where('status', 'pending')->orderBy('sequence')->first();

        return Pdf::loadView('pdf.receipt', [
            'document' => $document,
            'payment' => $payment,
            'tenant' => $document->tenant,
            'client' => $document->client,
            'totalPaid' => $totalPaid,
            'balanceDue' => $balanceDue,
            'isFullyPaid' => $balanceDue <= 0.01,
            'installment' => $payment->installment,
            'remainingInstallment' => $remainingInstallment,
        ])->setPaper('a4');
    }

    /**
     * Generate a printable petty-cash voucher from either an Expense (paid
     * from petty cash) or a PettyCashTransaction (top-up / return). The
     * Blade template consumes a normalized payload so it doesn't care which.
     */
    public function generatePettyCashVoucher($source)
    {
        if ($source instanceof Expense) {
            $source->load('tenant', 'subCategory.category');
            $tenant = $source->tenant;
            if (!$tenant) {
                throw new \RuntimeException("Cannot render voucher: tenant missing for source {$source->id}");
            }
            $payload = [
                'voucher_number' => 'PCV-' . strtoupper(substr($source->id, 0, 8)),
                'title' => 'Petty Cash Voucher',
                'date' => $source->expense_date,
                'amount' => (float) $source->amount,
                'purpose' => $source->description,
                'category' => $source->subCategory?->category?->name,
                'sub_category' => $source->subCategory?->name,
                'given_by_name' => $source->given_by_name,
                'received_by_name' => $source->received_by_name,
                'reference' => $source->reference,
                'notes' => $source->notes,
            ];
        } elseif ($source instanceof PettyCashTransaction) {
            $source->load('tenant');
            $tenant = $source->tenant;
            if (!$tenant) {
                throw new \RuntimeException("Cannot render voucher: tenant missing for source {$source->id}");
            }
            $title = match ($source->type) {
                'top_up' => 'Petty Cash Top-Up Voucher',
                'return' => 'Petty Cash Return Voucher',
                'adjustment_in' => 'Petty Cash Adjustment (Gain) Voucher',
                'adjustment_out' => 'Petty Cash Adjustment (Loss) Voucher',
                default => 'Petty Cash Voucher',
            };
            $payload = [
                'voucher_number' => 'PCV-' . strtoupper(substr($source->id, 0, 8)),
                'title' => $title,
                'date' => $source->transaction_date,
                'amount' => (float) $source->amount,
                'purpose' => $source->notes ?: $title,
                'category' => null,
                'sub_category' => null,
                'given_by_name' => $source->given_by_name,
                'received_by_name' => $source->received_by_name,
                'reference' => $source->reference,
                'notes' => $source->notes,
            ];
        } else {
            throw new \InvalidArgumentException('generatePettyCashVoucher requires an Expense or PettyCashTransaction.');
        }

        return Pdf::loadView('pdf.petty_cash_voucher', [
            'tenant' => $tenant,
            'voucher' => $payload,
        ])->setPaper('a5');
    }

    public function generateBankBalanceStatement(\App\Models\Tenant $tenant, array $report)
    {
        return Pdf::loadView('pdf.bank-balance-statement', [
            'tenant' => $tenant,
            'report' => $report,
        ])->setPaper('a4');
    }

    public function generatePayslip(Payslip $payslip)
    {
        // A column-constrained eager load ('user:id,name') drops the
        // foreign key the nested user.tenant relation needs to resolve —
        // it silently comes back null, taking the whole header (company
        // name + logo) with it. tenant_id must be in the column list.
        $payslip->load('user:id,name,email,tenant_id', 'payrollRun:id,month_key,status', 'user.tenant', 'user.employeeProfile');
        $tenant = $payslip->user->tenant;

        return Pdf::loadView('pdf.payslip', [
            'payslip' => $payslip,
            'tenant' => $tenant,
            'employee' => $payslip->user,
            'employeeProfile' => $payslip->user->employeeProfile,
        ])->setPaper('a4');
    }
}
