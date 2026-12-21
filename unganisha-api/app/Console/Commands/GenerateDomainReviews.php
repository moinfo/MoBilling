<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Models\DomainReview;
use Illuminate\Console\Command;

/**
 * Creates a manual content-review task for every ACTIVE domain roughly every
 * 10 days (~3 times a month) — regardless of who hosts it. As the registrar
 * we can carry liability for what a domain is used for even when the client
 * hosts it elsewhere, so this isn't limited to our own hosting accounts the
 * way site-health:check is. A domain that already has an outstanding
 * (pending) task is left alone — we don't pile up tasks faster than staff
 * can clear them; the task just shows as more overdue in the UI.
 *
 * A domain's FIRST-ever task is spread across the days left in the CURRENT
 * calendar month (not a fixed 10-day window) so the whole backlog is always
 * due before the month turns over — see DomainReviewController::schedule().
 * Because "days left in the month" is recomputed fresh every run, this
 * re-paces itself automatically on the 1st of each new month.
 */
class GenerateDomainReviews extends Command
{
    protected $signature = 'domains:generate-reviews';
    protected $description = 'Create a due manual content-review task for every active domain that needs one';

    private const REVIEW_EVERY_DAYS = 10;

    public function handle(): int
    {
        $created = 0;

        Domain::withoutGlobalScopes()
            ->where('status', 'active')
            ->chunkById(500, function ($domains) use (&$created) {
                $domainIds = $domains->pluck('id');

                $latestByDomain = DomainReview::withoutGlobalScopes()
                    ->whereIn('domain_id', $domainIds)
                    ->orderByDesc('created_at')
                    ->get(['id', 'domain_id', 'status', 'created_at'])
                    ->unique('domain_id')
                    ->keyBy('domain_id');

                foreach ($domains as $domain) {
                    $latest = $latestByDomain->get($domain->id);

                    if ($latest && $latest->status === 'pending') {
                        continue; // still outstanding — don't pile on
                    }
                    if ($latest && $latest->created_at->gt(now()->subDays(self::REVIEW_EVERY_DAYS))) {
                        continue; // reviewed recently enough
                    }

                    // A domain's FIRST-ever task would otherwise land "due
                    // today" for every domain at once (confirmed live: 251
                    // domains all dumped on staff the same day) — spread
                    // first tasks over the days remaining in the current
                    // month via a stable per-domain offset instead, so the
                    // backlog always finishes before the month rolls over.
                    // Once a domain has a real review history, completions
                    // naturally happen on different days anyway, so later
                    // cycles don't need this.
                    $daysLeftInMonth = max(now()->daysInMonth - now()->day + 1, 1);
                    $dueDate = $latest
                        ? now()->toDateString()
                        : now()->addDays(crc32($domain->id) % $daysLeftInMonth)->toDateString();

                    DomainReview::create([
                        'tenant_id' => $domain->tenant_id,
                        'domain_id' => $domain->id,
                        'due_date'  => $dueDate,
                        'status'    => 'pending',
                    ]);
                    $created++;
                }
            });

        $this->info("Created {$created} new domain review task(s).");

        return self::SUCCESS;
    }
}
