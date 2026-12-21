<?php

namespace App\Console\Commands;

use App\Services\SiteHealthCheckService;
use Illuminate\Console\Command;

class CheckSiteHealth extends Command
{
    protected $signature = 'site-health:check';
    protected $description = 'Check every live hosting/email account for DNS + HTTP reachability and alert staff of likely server-side outages';

    public function handle(SiteHealthCheckService $service): int
    {
        $counts = $service->checkAll();

        $this->info(sprintf(
            'Checked %d account(s): %d healthy, %d client-side, %d to investigate (%d new alert(s)).',
            $counts['checked'], $counts['healthy'], $counts['client_issue'], $counts['investigate'], $counts['alerted'],
        ));

        return self::SUCCESS;
    }
}
