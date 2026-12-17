<?php

namespace App\Services\Hosting;

use App\Models\Server;
use App\Services\WhmService;
use Illuminate\Support\Facades\Log;

/**
 * A cPanel account can be deleted directly on the server (manual WHM
 * cleanup) with nothing telling MoBilling — the HostingAccount row just
 * sits there forever with a stale status like "suspended", looking like a
 * normal account that still exists. Confirmed live for 29 accounts (e.g.
 * latto.co.tz, tesha.co.tz, mazao.co.tz) whose cpanel_username is simply
 * not in the server's own `listaccts` output anymore.
 */
class WhmAccountExistenceChecker
{
    /**
     * @param  \Illuminate\Support\Collection<int,\App\Models\HostingAccount>  $accounts
     * @return \Illuminate\Support\Collection<string,bool> keyed by HostingAccount
     *   id; true = confirmed still on the server, false = confirmed gone.
     *   A server whose listaccts call itself failed is left out entirely
     *   (unknown, not "gone") rather than risk a false "missing" label.
     */
    public function check($accounts)
    {
        $result = collect();

        foreach ($accounts->groupBy('server_id') as $serverId => $group) {
            if (!$serverId) {
                continue;
            }
            $server = Server::find($serverId);
            if (!$server) {
                continue;
            }

            try {
                $realUsers = collect((new WhmService($server))->listAccounts())
                    ->pluck('user')
                    ->map(fn ($u) => strtolower((string) $u))
                    ->flip();
            } catch (\Throwable $e) {
                Log::warning("WhmAccountExistenceChecker: listAccounts failed for server {$serverId}: {$e->getMessage()}");
                continue;
            }

            foreach ($group as $account) {
                $result->put($account->id, $realUsers->has(strtolower((string) $account->cpanel_username)));
            }
        }

        return $result;
    }
}
