<?php

namespace App\Console\Commands;

use App\Models\Attendance;
use App\Models\AttendancePenalty;
use App\Models\AttendanceSettings;
use App\Models\StaffReportHoliday;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Charge attendance deductions once a working day's check-out time has passed:
 * absent (no check-in — even if they checked out), late (in after check-in
 * time), left early (out before check-out time), and no check-out. Backfills
 * the current month; idempotent via the (user, date, type) unique index.
 */
class ApplyAttendancePenalties extends Command
{
    protected $signature = 'attendance:apply-penalties {--dry-run}';
    protected $description = 'Charge attendance deductions (absent/late/left-early/no-checkout)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $now = now();
        $charged = 0;

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            $s = AttendanceSettings::withoutGlobalScopes()->where('tenant_id', $tenantId)->first();
            if (!$s || !$s->penalties_enabled) {
                continue;
            }

            $defaultWorkDays = $s->working_days ?: [1, 2, 3, 4, 5, 6];
            $holidays = StaffReportHoliday::withoutGlobalScopes()->where('tenant_id', $tenantId)
                ->pluck('date')->map(fn ($d) => Carbon::parse($d)->toDateString())->flip();

            $userIds = User::withoutGlobalScopes()->where('tenant_id', $tenantId)
                ->where('is_active', true)->pluck('id');
            if ($userIds->isEmpty()) {
                continue;
            }
            // A staff member's own working_days override (if set) replaces the
            // tenant default for THEM only — e.g. someone who also works
            // Saturday shouldn't be skipped as "not a working day" on it, and
            // someone who only works Mon–Fri shouldn't be charged "absent" on
            // a Saturday everyone else happens to work.
            $overrides = User::withoutGlobalScopes()->whereIn('id', $userIds)
                ->whereNotNull('working_days')->pluck('working_days', 'id');

            // Start the day AFTER attendance was enabled — never backfill
            // absences for days before the feature existed (or its launch day).
            // Bounded to the last 60 days rather than just the current
            // calendar month: a device/CSV import that lands late (e.g. after
            // the month has already rolled over) still gets its penalties
            // auto-charged on the next nightly run, instead of becoming
            // permanently unchargeable the moment the clock crosses into a
            // new month.
            $lookbackFloor = $now->copy()->subDays(60)->startOfDay();
            $begin = $s->penalties_from
                ? $s->penalties_from->copy()->startOfDay()
                : ($s->created_at ? $s->created_at->copy()->addDay()->startOfDay() : $lookbackFloor);
            if ($begin->lt($lookbackFloor)) {
                $begin = $lookbackFloor;
            }
            for ($d = $begin->copy(); $d->lte($now); $d->addDay()) {
                if ($holidays->has($d->toDateString())) {
                    continue;
                }
                // Only assess a day once its check-out time has passed.
                $checkoutDeadline = $d->copy()->setTimeFromTimeString($s->check_out_time);
                if (!$now->gt($checkoutDeadline)) {
                    continue;
                }

                $records = Attendance::withoutGlobalScopes()->where('tenant_id', $tenantId)
                    ->whereDate('date', $d->toDateString())->get()->keyBy('user_id');

                $inCut  = $d->copy()->setTimeFromTimeString($s->check_in_time);
                $outCut = $checkoutDeadline;

                foreach ($userIds as $uid) {
                    if (!in_array($d->dayOfWeekIso, $overrides[$uid] ?? $defaultWorkDays)) {
                        continue;
                    }
                    $att = $records->get($uid);
                    $charges = [];

                    // Excused day (leave / sick / field duty) — never charge, and
                    // clear any stale unwaived charges for the day.
                    if ($att && in_array($att->status, Attendance::EXCUSED, true)) {
                        if (!$dry) {
                            $this->reconcile($uid, $d->toDateString(), []);
                        }
                        continue;
                    }

                    if (!$att || !$att->check_in_at) {
                        // No check-in → absent (even if they checked out).
                        $charges['absent'] = [(float) $s->penalty_absent, 'Absent (no check-in)'];
                    } else {
                        if ($att->check_in_at->gt($inCut)) {
                            $charges['late'] = [(float) $s->penalty_late, 'Late check-in (' . $att->check_in_at->format('H:i') . ')'];
                        }
                        if (!$att->check_out_at) {
                            $charges['no_checkout'] = [(float) $s->penalty_no_checkout, 'No check-out'];
                        } elseif ($att->check_out_at->lt($outCut)) {
                            $charges['left_early'] = [(float) $s->penalty_left_early, 'Left early (' . $att->check_out_at->format('H:i') . ')'];
                        }
                    }

                    // Self-heal: attendance may have been backfilled (device
                    // import) since a charge was made — drop unwaived charges
                    // the current data no longer supports (e.g. "absent" on a
                    // day that now has a check-in).
                    if (!$dry) {
                        $this->reconcile($uid, $d->toDateString(), array_keys($charges));
                    }

                    foreach ($charges as $type => [$amount, $note]) {
                        if ($amount <= 0) {
                            continue;
                        }
                        if ($dry) {
                            $charged++;
                            continue;
                        }
                        $created = AttendancePenalty::firstOrCreate(
                            ['user_id' => $uid, 'date' => $d->toDateString(), 'penalty_type' => $type],
                            ['tenant_id' => $tenantId, 'amount' => $amount, 'notes' => $note],
                        );
                        if ($created->wasRecentlyCreated) {
                            $charged++;
                        }
                    }
                }
            }
        }

        $this->info($dry ? "Dry run: {$charged} attendance penalties." : "Charged {$charged} attendance penalties.");
        return self::SUCCESS;
    }

    /** Delete unwaived charges for a day that current data no longer supports. */
    private function reconcile(string $userId, string $date, array $validTypes): void
    {
        AttendancePenalty::withoutGlobalScopes()
            ->where('user_id', $userId)->whereDate('date', $date)
            ->where('waived', false)
            ->when($validTypes, fn ($q) => $q->whereNotIn('penalty_type', $validTypes))
            ->delete();
    }
}
