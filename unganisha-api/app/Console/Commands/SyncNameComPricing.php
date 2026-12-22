<?php

namespace App\Console\Commands;

use App\Models\CronLog;
use App\Models\NameComAccount;
use App\Services\Registrar\DomainRegistrarManager;
use App\Services\Registrar\NameComPricingService;
use Illuminate\Console\Command;

/**
 * Periodic refresh of Name.com's wholesale TLD cost (register/renew/transfer),
 * re-applying each tenant's usd_rate + fixed_markup to get that tenant's selling
 * price. Read-only toward Name.com (one paced GET /tldpricing per tenant), never
 * touches a manually-overridden op (see NameComPricingService::autoPrices()).
 *
 * Previously this only ran when a staff member clicked "Sync" in the Name.com
 * Manager UI (NameComSalesController::sync()) -- between clicks, a wholesale
 * cost rise (FX or Name.com's own price change) could leave us selling below
 * cost until someone remembered to click it again. This closes that gap.
 */
class SyncNameComPricing extends Command
{
    protected $signature = 'namecom:sync-pricing';
    protected $description = 'Refresh Name.com TLD pricing for every tenant with a Name.com account (read-only, paced)';

    public function handle(NameComPricingService $pricing, DomainRegistrarManager $registrar): int
    {
        $started = now();
        $tenantIds = NameComAccount::withoutGlobalScopes()->distinct()->pluck('tenant_id');
        $tot = ['created' => 0, 'adopted' => 0, 'updated' => 0, 'changed' => 0, 'unchanged' => 0, 'skipped_other_registrar' => 0, 'skipped_invalid' => 0, 'total' => 0];
        $failed = [];

        foreach ($tenantIds as $tenantId) {
            try {
                $driver = $registrar->namecomFor($tenantId);
                $r = $pricing->sync($tenantId, $driver);
                foreach ($tot as $k => $_) $tot[$k] += $r[$k] ?? 0;
            } catch (\Throwable $e) {
                $failed[] = $tenantId;
                CronLog::create(['tenant_id' => $tenantId, 'command' => $this->signature, 'description' => 'Name.com pricing sync failed', 'results' => null,
                    'status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'started_at' => $started, 'finished_at' => now()]);
            }
        }

        $desc = "Name.com pricing sync: {$tot['total']} TLD rows checked across " . $tenantIds->count() . ' tenant(s), '
            . "{$tot['changed']} with a changed USD cost, {$tot['created']} new, {$tot['adopted']} adopted" . (count($failed) ? ', ' . count($failed) . ' tenant(s) failed' : '');
        $this->info($desc);
        // Overall row always 'success' here -- a per-tenant failure above already got its
        // own 'failed' CronLog row, which is what triggers CronLog's super-admin alert.
        CronLog::create(['tenant_id' => null, 'command' => $this->signature, 'description' => $desc, 'results' => $tot,
            'status' => 'success', 'started_at' => $started, 'finished_at' => now()]);

        return self::SUCCESS;
    }
}
