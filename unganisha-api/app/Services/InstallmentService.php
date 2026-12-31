<?php

namespace App\Services;

use App\Models\Document;
use App\Models\InvoiceInstallment;
use Illuminate\Support\Str;

/**
 * An installment plan is a payment schedule over an invoice's existing total
 * - it never creates a second invoice and never recomputes totals itself
 * (that stays DocumentTotalsService's job). Percentages are turned into
 * amounts here once, up front; the last installment absorbs rounding so the
 * installments always sum to exactly the invoice total, even on a total
 * that doesn't split evenly (e.g. 499,999 at 60/40).
 */
class InstallmentService
{
    public const EPSILON = 0.01;

    /**
     * @param float[] $percentages e.g. [40, 60], must sum to 100 (+/- 0.01)
     * @return array<int, array{sequence:int, label:string, percent:float, amount:float}>
     */
    public function buildPlan(float $total, array $percentages): array
    {
        if (count($percentages) < 2) {
            throw new \InvalidArgumentException('An installment plan needs at least 2 installments.');
        }

        $sum = array_sum($percentages);
        if (abs($sum - 100) > self::EPSILON) {
            throw new \InvalidArgumentException("Installment percentages must sum to 100, got {$sum}.");
        }

        $plan = [];
        $runningAmount = 0.0;
        $count = count($percentages);

        foreach ($percentages as $i => $percent) {
            $sequence = $i + 1;
            if ($sequence < $count) {
                $amount = round($total * ($percent / 100), 2);
                $runningAmount = round($runningAmount + $amount, 2);
            } else {
                // last installment absorbs whatever rounding left on the table
                $amount = round($total - $runningAmount, 2);
            }

            $plan[] = [
                'sequence' => $sequence,
                'label' => "Awamu ya {$sequence} ({$percent}%)",
                'percent' => (float) $percent,
                'amount' => $amount,
            ];
        }

        return $plan;
    }

    /**
     * @param float[] $amounts must sum to $total (+/- 0.01)
     * @return array<int, array{sequence:int, label:string, percent:float, amount:float}>
     */
    public function buildPlanFromAmounts(float $total, array $amounts): array
    {
        if (count($amounts) < 2) {
            throw new \InvalidArgumentException('An installment plan needs at least 2 installments.');
        }

        $sum = round(array_sum($amounts), 2);
        if (abs($sum - $total) > self::EPSILON) {
            throw new \InvalidArgumentException("Installment amounts must sum to the invoice total ({$total}), got {$sum}.");
        }

        $plan = [];
        foreach ($amounts as $i => $amount) {
            $sequence = $i + 1;
            $percent = $total > 0 ? round(($amount / $total) * 100, 2) : 0;
            $plan[] = [
                'sequence' => $sequence,
                'label' => "Awamu ya {$sequence} ({$percent}%)",
                'percent' => $percent,
                'amount' => round((float) $amount, 2),
            ];
        }

        return $plan;
    }

    /**
     * @param array<int, array{sequence:int, label:string, percent:float, amount:float}> $plan
     */
    public function applyPlan(Document $document, array $plan, string $startAfter): void
    {
        $document->installments()->delete();

        foreach ($plan as $row) {
            InvoiceInstallment::create([
                'id' => (string) Str::uuid(),
                'document_id' => $document->id,
                'sequence' => $row['sequence'],
                'label' => $row['label'],
                'percent' => $row['percent'],
                'amount' => $row['amount'],
                'status' => 'pending',
            ]);
        }

        $document->update([
            'allow_installments' => true,
            'installment_start_after' => $startAfter,
        ]);

        $this->syncAfterPayment($document->fresh());
    }

    /**
     * Mark each installment paid/pending from the document's current net paid
     * amount (idempotent, safe to call after every payment AND every undo/
     * refund - a refund that drops paid below an installment's cumulative
     * threshold correctly un-marks it as paid again).
     */
    public function syncAfterPayment(Document $document): void
    {
        $installments = $document->installments()->orderBy('sequence')->get();
        if ($installments->isEmpty()) {
            return;
        }

        $paid = (float) $document->paid_amount;
        $cumulative = 0.0;

        foreach ($installments as $installment) {
            $cumulative = round($cumulative + (float) $installment->amount, 2);
            $isPaid = $paid + self::EPSILON >= $cumulative;

            if ($isPaid && $installment->status !== 'paid') {
                $installment->update(['status' => 'paid', 'paid_at' => now()]);
            } elseif (!$isPaid && $installment->status === 'paid') {
                $installment->update(['status' => 'pending', 'paid_at' => null]);
            }
        }
    }

    /**
     * The installment a given cumulative-paid-to-date amount falls into -
     * used to label a receipt ("Awamu ya 2 (60%)") right after a payment is
     * recorded. Falls back to null when the invoice has no plan, or the
     * payment overshoots the last installment (shouldn't happen - the
     * invoice can't absorb more than its own total).
     */
    public function installmentForPayment(Document $document, float $paidBefore, float $paidAfter): ?InvoiceInstallment
    {
        $installments = $document->installments()->orderBy('sequence')->get();
        $cumulative = 0.0;

        foreach ($installments as $installment) {
            $cumulative = round($cumulative + (float) $installment->amount, 2);
            if ($paidAfter <= $cumulative + self::EPSILON) {
                return $installment;
            }
        }

        return $installments->last();
    }
}
