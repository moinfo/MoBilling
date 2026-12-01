<?php

namespace App\Console\Commands;

use App\Models\CronLog;
use App\Models\LinodeAccount;
use App\Models\LinodeResource;
use App\Services\Linode\LinodeService;
use Illuminate\Console\Command;

/**
 * ProvisionLinodeVpsInstance only ever records the "provisioning" status
 * Linode returns the instant createInstance() is called — nothing else
 * refreshes it afterwards, so every VPS looks stuck "provisioning" forever
 * unless a client happens to use the one power action (reboot) that
 * incidentally re-syncs it. This polls each active Linode account's real
 * instance list and writes the live status/IPs back.
 */
class SyncLinodeInstanceStatus extends Command
{
    protected $signature = 'linode:sync-status';
    protected $description = 'Sync Linode VPS instance status/IPs from the Linode API';

    public function handle(): int
    {
        $startedAt = now();
        $synced = 0;
        $errors = 0;

        $accounts = LinodeAccount::withoutGlobalScopes()->where('status', 'active')->get();

        foreach ($accounts as $account) {
            try {
                $live = collect((new LinodeService($account))->listInstances())->keyBy('id');
            } catch (\Throwable $e) {
                $errors++;
                $this->warn("Fetch failed for account {$account->id}: {$e->getMessage()}");
                continue;
            }

            $resources = LinodeResource::withoutGlobalScopes()
                ->where('linode_account_id', $account->id)
                ->where('type', 'instance')
                ->where('status', '!=', 'gone')
                ->get();

            foreach ($resources as $resource) {
                $instance = $live->get((int) $resource->remote_id);

                if (!$instance) {
                    // No longer exists at Linode (deleted outside MoBilling) — flag, never auto-delete the record.
                    if ($resource->status !== 'gone') {
                        $resource->update(['status' => 'gone', 'synced_at' => now()]);
                        $synced++;
                    }
                    continue;
                }

                if ($instance['status'] !== $resource->status
                    || $instance['ipv4'] !== $resource->ipv4
                    || $instance['ipv6'] !== $resource->ipv6) {
                    $resource->update([
                        'status'    => $instance['status'],
                        'ipv4'      => $instance['ipv4'] ?? $resource->ipv4,
                        'ipv6'      => $instance['ipv6'] ?? $resource->ipv6,
                        'synced_at' => now(),
                    ]);
                    $synced++;
                } elseif ($resource->synced_at === null || $resource->synced_at->lt(now()->subHour())) {
                    $resource->update(['synced_at' => now()]);
                }
            }
        }

        $this->info("Synced {$synced} instance(s), {$errors} account error(s)");

        CronLog::create([
            'tenant_id'   => null,
            'command'     => $this->signature,
            'description' => "Synced {$synced} Linode instance(s), {$errors} account error(s)",
            'results'     => ['synced' => $synced, 'errors' => $errors],
            'status'      => $errors > 0 ? 'failed' : 'success',
            'started_at'  => $startedAt,
            'finished_at' => now(),
        ]);

        return self::SUCCESS;
    }
}
