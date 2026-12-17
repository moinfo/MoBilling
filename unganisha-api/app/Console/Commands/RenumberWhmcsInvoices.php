<?php

namespace App\Console\Commands;

use App\Models\Document;
use Illuminate\Console\Command;

/**
 * One-time cleanup: WHMCS-imported invoices kept their original WHMCS
 * numbering ("WHMCS-1276") instead of MoBilling's own INV-YYYY-NNNN
 * sequence — the owner explicitly asked that nothing in the live system
 * still reads "WHMCS" anywhere, since the migration is long done. The
 * original WHMCS invoice id is already preserved separately on
 * Document.legacy_id, so nothing is lost by renumbering.
 *
 * Assigns each one a real INV-{year}-{seq} number, grouped by tenant and
 * by the YEAR of its own `date` field (not today's year), continuing the
 * sequence after whatever genuine invoices already exist for that
 * tenant+year, in chronological order so the new numbers still read
 * sensibly oldest-to-newest.
 */
class RenumberWhmcsInvoices extends Command
{
    protected $signature = 'documents:renumber-whmcs {--dry-run : Show what would change without saving anything}';

    protected $description = 'Renumber WHMCS-imported invoices (document_number like WHMCS-%) into the standard INV-YYYY-NNNN sequence';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $tenantIds = Document::withoutGlobalScopes()
            ->where('document_number', 'like', 'WHMCS-%')
            ->distinct()
            ->pluck('tenant_id');

        $totalRenumbered = 0;
        $totalSkipped = 0;

        foreach ($tenantIds as $tenantId) {
            $docs = Document::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('document_number', 'like', 'WHMCS-%')
                ->orderBy('date')
                ->orderBy('created_at')
                ->get();

            $byYear = $docs->groupBy(fn ($d) => $d->date?->format('Y'));

            foreach ($byYear as $year => $group) {
                if (!$year) {
                    $this->warn("Tenant {$tenantId}: skipping {$group->count()} document(s) with no date set.");
                    $totalSkipped += $group->count();
                    continue;
                }

                $pattern = "INV-{$year}-";
                $lastNumber = Document::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('document_number', 'like', "{$pattern}%")
                    ->orderByDesc('document_number')
                    ->value('document_number');

                $seq = $lastNumber ? (int) substr($lastNumber, strlen($pattern)) : 0;

                foreach ($group as $doc) {
                    $seq++;
                    $newNumber = $pattern . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
                    $this->line("{$doc->document_number} -> {$newNumber}  (date={$doc->date->format('Y-m-d')}, status={$doc->status}, legacy_id={$doc->legacy_id})");

                    if (!$dryRun) {
                        $doc->update(['document_number' => $newNumber]);
                    }
                    $totalRenumbered++;
                }
            }
        }

        $this->info(($dryRun ? '[DRY RUN] Would renumber ' : 'Renumbered ') . "{$totalRenumbered} document(s)." . ($totalSkipped ? " Skipped {$totalSkipped} with no date." : ''));

        return self::SUCCESS;
    }
}
