<?php

namespace App\Console\Commands;

use App\Models\WhatsappContact;
use App\Services\Whatsapp\WhatsappFollowupCadenceService;
use Illuminate\Console\Command;

/**
 * One-time backfill: give every existing WhatsApp lead (created before this cadence feature
 * shipped) its 6 fixed touches too. Anchored to TODAY (or later), not their real created_at --
 * anchoring to the real date would mean every old lead's touches are already "overdue", and
 * the very first cron run would blast all of them with every WhatsApp/call touch at once.
 *
 * Also staggered across many days (--per-day, default 20): with ~1000 leads, anchoring them
 * ALL to today would still cluster every lead's day-3 call on the same calendar date (~1000
 * calls due in one day -- no staff could handle that), and every lead's day-1 WhatsApp send on
 * the same day too (a sudden, costly, spam-looking batch of ~1000 marketing messages). Instead
 * each batch of --per-day leads gets its own anchor, one day later than the previous batch, so
 * both calls and WhatsApp sends land at a sustainable daily pace going forward. Newest leads
 * (most likely to still remember reaching out) are staggered in first; the oldest historical
 * leads start last. Safe to re-run: skips any contact that already has touches.
 */
class WhatsappSeedFollowupCadence extends Command
{
    protected $signature = 'whatsapp:seed-followup-cadence {--dry-run} {--per-day=20} {--priority-campaign-id=}';
    protected $description = 'One-time: generate follow-up cadence touches (staggered, anchored from today) for existing WhatsApp leads that have none yet';

    public function handle(WhatsappFollowupCadenceService $cadence): int
    {
        $dry = (bool) $this->option('dry-run');
        $perDay = max(1, (int) $this->option('per-day'));
        // Kamata Offa first, then every other (mostly historical) lead.
        $priorityCampaignId = $this->option('priority-campaign-id') ?? '01a2ac04-72e8-7344-8894-09bf0cd37eb4';

        $contacts = WhatsappContact::withoutGlobalScopes()
            ->where('tenant_id', config('services.mcp_internal.tenant_id'))
            ->whereDoesntHave('followupTouches')
            ->orderByRaw('campaign_id = ? desc', [$priorityCampaignId])
            ->orderByDesc('created_at')
            ->get();

        $count = 0;
        $batch = 0;
        foreach ($contacts as $contact) {
            if (!$contact->followupCadenceActive()) {
                continue;
            }

            $anchor = now()->addDays(intdiv($count, $perDay));

            if ($dry) {
                $this->line("[dry] would seed cadence for {$contact->name} ({$contact->phone}) anchored {$anchor->toDateString()}");
                $count++;
                continue;
            }
            $cadence->generateInitialTouches($contact, $anchor);
            $count++;
        }

        $days = $perDay > 0 ? intdiv(max(0, $count - 1), $perDay) + 1 : 1;
        $this->info(($dry ? 'Dry run: ' : '') . "Seeded cadence for {$count} existing lead(s), staggered across {$days} day(s) at ~{$perDay}/day.");
        return self::SUCCESS;
    }
}
