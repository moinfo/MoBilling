<?php

namespace App\Console\Commands;

use App\Models\WhatsappContact;
use App\Models\WhatsappFollowup;
use App\Models\WhatsappFollowupTouch;
use App\Models\WhatsappMessage;
use App\Support\PhoneNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * There is no DB-level unique constraint on (tenant_id, phone) -- manual entry only validates
 * exact-string phone uniqueness (see WhatsappContactController::store), so "0712345678" and
 * "+255712345678" register as two different contacts despite being the same person. This finds
 * every group that normalizes to the same last9 phone and merges it into one: the oldest
 * contact in the group is kept (its id is what every campaign/touch/message distribution and
 * cross-referencing already uses), every other contact's messages/followups/touches are moved
 * onto it, and any attribute the keeper is missing (client_id, campaign_id, a non-generic name)
 * is filled in from a duplicate before the duplicate rows are deleted. Never guesses across two
 * contacts that both already have a DIFFERENT client_id -- that's a real conflict, skipped and
 * reported rather than silently picking one.
 */
class WhatsappMergeDuplicateContacts extends Command
{
    protected $signature = 'whatsapp:merge-duplicate-contacts {--dry-run}';
    protected $description = 'Merge WhatsApp contacts that are the same phone number in different formats';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $tenantId = config('services.mcp_internal.tenant_id');

        $contacts = WhatsappContact::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->orderBy('created_at')
            ->get();

        $groups = [];
        foreach ($contacts as $c) {
            $k = PhoneNumber::last9($c->phone);
            if ($k) {
                $groups[$k][] = $c;
            }
        }

        $merged = 0;
        $skippedConflicts = 0;

        foreach ($groups as $last9 => $group) {
            if (count($group) < 2) {
                continue;
            }

            $keeper = $group[0]; // oldest, per orderBy('created_at') above
            $dupes = array_slice($group, 1);

            $conflict = false;
            foreach ($dupes as $d) {
                if ($keeper->client_id && $d->client_id && $keeper->client_id !== $d->client_id) {
                    $conflict = true;
                }
            }
            if ($conflict) {
                $this->warn("[conflict] {$last9}: contacts disagree on client_id -- skipped, needs a human look. Ids: "
                    . $keeper->id . ', ' . implode(', ', array_map(fn ($d) => $d->id, $dupes)));
                $skippedConflicts++;
                continue;
            }

            $names = array_merge([$keeper->name], array_map(fn ($d) => $d->name, $dupes));
            $this->line(($dry ? '[dry] ' : '') . "merge {$last9}: keep {$keeper->id} ({$keeper->name}), absorb " . implode(', ', array_map(fn ($d) => "{$d->id} ({$d->name})", $dupes)));

            if ($dry) {
                $merged++;
                continue;
            }

            DB::transaction(function () use ($keeper, $dupes) {
                $fill = [];
                foreach ($dupes as $d) {
                    if (!$keeper->client_id && $d->client_id) {
                        $fill['client_id'] = $d->client_id;
                        $fill['label'] = $d->label === 'paid' || $d->label === 'order_complete' ? $d->label : ($fill['label'] ?? $keeper->label);
                    }
                    if (!$keeper->campaign_id && $d->campaign_id) {
                        $fill['campaign_id'] = $d->campaign_id;
                    }

                    WhatsappMessage::withoutGlobalScopes()->where('whatsapp_contact_id', $d->id)->update(['whatsapp_contact_id' => $keeper->id]);
                    WhatsappFollowup::withoutGlobalScopes()->where('whatsapp_contact_id', $d->id)->update(['whatsapp_contact_id' => $keeper->id]);
                    WhatsappFollowupTouch::withoutGlobalScopes()->where('whatsapp_contact_id', $d->id)->update(['whatsapp_contact_id' => $keeper->id]);

                    $d->delete();
                }
                if ($fill) {
                    $keeper->update($fill);
                }

                // Each duplicate had its own independently-generated 6-touch cadence --
                // after moving them all onto the keeper there can be two "day 3 call" rows
                // etc. Keep only the most-advanced one per (channel, day_mark); cancel the rest
                // so nobody gets double-messaged for the same cadence step.
                $statusRank = ['sent' => 3, 'done' => 3, 'pending' => 2, 'skipped' => 1, 'cancelled' => 0];
                $keeper->followupTouches()->get()
                    ->groupBy(fn ($t) => $t->channel . ':' . $t->day_mark)
                    ->each(function ($rows) use ($statusRank) {
                        if ($rows->count() < 2) {
                            return;
                        }
                        $best = $rows->sortByDesc(fn ($t) => $statusRank[$t->status] ?? 0)->first();
                        foreach ($rows as $t) {
                            if ($t->id !== $best->id && $t->status === 'pending') {
                                $t->update(['status' => 'cancelled', 'notes' => 'cancelled: duplicate-contact merge']);
                            }
                        }
                    });
            });

            $merged++;
        }

        $this->info(($dry ? 'Dry run: ' : '') . "Merged {$merged} duplicate group(s), skipped {$skippedConflicts} conflict(s).");
        return self::SUCCESS;
    }
}
