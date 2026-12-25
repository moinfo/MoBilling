<?php

namespace App\Console\Commands;

use App\Models\WhatsappContact;
use App\Services\Whatsapp\WhatsappFollowupCadenceService;
use Illuminate\Console\Command;

/**
 * One-time backfill: give every existing WhatsApp lead (created before this cadence feature
 * shipped) its 6 fixed touches too. Anchored to TODAY, not their real created_at -- anchoring
 * to the real date would mean every old lead's touches are already "overdue", and the very
 * first cron run would blast all of them with every SMS at once. Safe to re-run: skips any
 * contact that already has touches.
 */
class WhatsappSeedFollowupCadence extends Command
{
    protected $signature = 'whatsapp:seed-followup-cadence {--dry-run}';
    protected $description = 'One-time: generate follow-up cadence touches (anchored to today) for existing WhatsApp leads that have none yet';

    public function handle(WhatsappFollowupCadenceService $cadence): int
    {
        $dry = (bool) $this->option('dry-run');

        $contacts = WhatsappContact::withoutGlobalScopes()
            ->whereDoesntHave('followupTouches')
            ->get();

        $count = 0;
        foreach ($contacts as $contact) {
            if (!$contact->followupCadenceActive()) {
                continue;
            }
            if ($dry) {
                $this->line("[dry] would seed cadence for {$contact->name} ({$contact->phone})");
                $count++;
                continue;
            }
            $cadence->generateInitialTouches($contact, now());
            $count++;
        }

        $this->info(($dry ? 'Dry run: ' : '') . "Seeded cadence for {$count} existing lead(s).");
        return self::SUCCESS;
    }
}
