<?php

namespace App\Console\Commands;

use App\Models\CronLog;
use App\Models\WhatsappContact;
use App\Models\WhatsappFollowupTouch;
use App\Services\Whatsapp\WhatsappCloudSender;
use App\Services\Whatsapp\WhatsappFollowupCadenceService;
use Illuminate\Console\Command;

/**
 * Daily: sends due automated follow-up WhatsApp messages (via the approved lead_check_in
 * template -- reliable whether or not the lead is inside the 24h session window), pulls
 * next_followup_date forward for due call touches (so they surface in the existing Follow-up
 * tab -- no new screen needed), and keeps leads still active past day 60 on a once-a-month
 * WhatsApp drip. Stops the moment a lead converts, is opted out, or gets logged
 * not_interested/converted -- see WhatsappContact::followupCadenceActive().
 */
class WhatsappProcessFollowupTouches extends Command
{
    protected $signature = 'whatsapp:process-followup-touches {--dry-run}';
    protected $description = 'Send due WhatsApp lead follow-up messages and surface due call touches';

    /**
     * Sanity ceiling, not a real daily quota -- the stagger (whatsapp:seed-followup-cadence,
     * ~20/day) keeps normal volume far below this. If a bug ever makes more touches due on one
     * day than this, something is wrong (stagger broken, double-seeded, cron run twice) and
     * blasting everyone anyway would be worse than stopping and alerting.
     */
    private const MAX_SENDS_PER_RUN = 300;

    private int $failedSends = 0;
    private int $skippedAlreadyMessagedToday = 0;

    public function handle(WhatsappCloudSender $cloud): int
    {
        $startedAt = now();
        $dry = (bool) $this->option('dry-run');
        $sentCount = 0;
        $surfacedCalls = 0;

        $account = $cloud->account();
        $tenantId = config('services.mcp_internal.tenant_id');

        $dueTouches = WhatsappFollowupTouch::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('status', 'pending')
            ->where('scheduled_for', '<=', now()->toDateString())
            ->with(['contact' => fn ($q) => $q->withoutGlobalScopes()])
            ->get();

        $dueWhatsappCount = $dueTouches->where('channel', 'whatsapp')->count();
        if (!$dry && $dueWhatsappCount > self::MAX_SENDS_PER_RUN) {
            CronLog::create([
                'tenant_id'   => $tenantId,
                'command'     => $this->signature,
                'description' => 'Aborted: ' . $dueWhatsappCount . ' WhatsApp touches due at once, above the ' . self::MAX_SENDS_PER_RUN . ' sanity ceiling -- sent nothing, needs a human look.',
                'results'     => ['due' => $dueWhatsappCount],
                'status'      => 'failed',
                'started_at'  => $startedAt,
                'finished_at' => now(),
            ]);
            $this->error("Aborted: {$dueWhatsappCount} WhatsApp touches due at once, above the sanity ceiling of " . self::MAX_SENDS_PER_RUN . '.');
            return self::FAILURE;
        }

        foreach ($dueTouches as $touch) {
            $contact = $touch->contact;
            if (!$contact) {
                $touch->update(['status' => 'cancelled']);
                continue;
            }

            if (!$contact->followupCadenceActive()) {
                $touch->update(['status' => 'cancelled']);
                continue;
            }

            if ($touch->channel === 'call') {
                $surfacedCalls++;
                if (!$dry && (!$contact->next_followup_date || $contact->next_followup_date->gt($touch->scheduled_for))) {
                    $contact->update(['next_followup_date' => $touch->scheduled_for]);
                }
                continue;
            }

            if (!$account || !$contact->phone) {
                continue;
            }

            if ($dry) {
                $this->line("[dry] WhatsApp template day {$touch->day_mark} -> {$contact->phone}");
                $sentCount++;
                continue;
            }

            $this->sendTouch($cloud, $account, $touch, $contact);
            $sentCount++;
        }

        $dripped = $this->runLongTermDrip($cloud, $account, $dry);

        $summary = "{$sentCount} WhatsApp message(s) sent, {$surfacedCalls} call touch(es) surfaced, {$dripped} long-term drip message(s) sent, "
            . "{$this->failedSends} failed, {$this->skippedAlreadyMessagedToday} skipped (already messaged today).";
        $this->info(($dry ? 'Dry run: ' : '') . $summary);

        if (!$dry) {
            CronLog::create([
                'tenant_id'   => $tenantId,
                'command'     => $this->signature,
                'description' => $summary,
                'results'     => [
                    'sent' => $sentCount, 'calls_surfaced' => $surfacedCalls, 'dripped' => $dripped,
                    'failed' => $this->failedSends, 'skipped_already_messaged' => $this->skippedAlreadyMessagedToday,
                ],
                // Not "no touches were due today" (failedSends stays 0 then too) -- only a
                // real send error counts as a cron failure worth alerting on.
                'status'      => $this->failedSends > 0 ? 'failed' : 'success',
                'started_at'  => $startedAt,
                'finished_at' => now(),
            ]);
        }

        return self::SUCCESS;
    }

    private function sendTouch(WhatsappCloudSender $cloud, $account, WhatsappFollowupTouch $touch, WhatsappContact $contact): void
    {
        // A staff broadcast (or anything else) may have already messaged this contact today --
        // never pile a second automated WhatsApp message on top in the same day.
        $alreadyToday = $contact->messages()
            ->where('direction', 'out')
            ->whereDate('wa_timestamp', now()->toDateString())
            ->exists();
        if ($alreadyToday) {
            $touch->update(['status' => 'sent', 'completed_at' => now(), 'notes' => 'skipped: already messaged today']);
            $this->skippedAlreadyMessagedToday++;
            return;
        }

        $phone = preg_replace('/\D+/', '', $contact->phone);
        $result = $cloud->sendTemplate(
            $account,
            $phone,
            WhatsappFollowupCadenceService::TEMPLATE_NAME,
            WhatsappFollowupCadenceService::TEMPLATE_LANGUAGE,
            [$contact->name ?: 'Mteja']
        );

        if ($result['ok']) {
            $touch->update(['status' => 'sent', 'completed_at' => now(), 'body' => WhatsappFollowupCadenceService::TEMPLATE_NAME]);
            \App\Models\WhatsappMessage::create([
                'tenant_id'           => $contact->tenant_id,
                'account_id'          => $account->id,
                'wa_message_id'       => $result['wa_message_id'],
                'contact_phone'       => $phone,
                'whatsapp_contact_id' => $contact->id,
                'direction'           => 'out',
                'source'              => 'api',
                'msg_type'            => 'template',
                'body'                => WhatsappFollowupCadenceService::TEMPLATE_NAME,
                'is_history'          => false,
                'wa_timestamp'        => now(),
            ]);
        } else {
            $touch->update(['notes' => 'send failed: ' . $result['error']]);
            $this->failedSends++;
        }
    }

    /** Contacts past the fixed 60-day cadence, still active, idle 30+ days -- one more WhatsApp touch, generated on the fly. */
    private function runLongTermDrip(WhatsappCloudSender $cloud, $account, bool $dry): int
    {
        $sent = 0;
        if (!$account) {
            return 0;
        }
        $cutoff = now()->subDays(WhatsappFollowupCadenceService::LONG_TERM_DRIP_DAYS)->toDateString();

        $candidates = WhatsappContact::withoutGlobalScopes()
            ->where('tenant_id', config('services.mcp_internal.tenant_id'))
            ->whereNull('client_id')
            ->whereNotIn('label', ['paid', 'order_complete'])
            ->whereNull('followup_opt_out_at')
            ->whereDoesntHave('followupTouches', fn ($q) => $q->where('status', 'pending'))
            ->whereDoesntHave('followups', fn ($q) => $q->whereIn('outcome', ['not_interested', 'converted']))
            ->get();

        foreach ($candidates as $contact) {
            if (!$contact->phone) {
                continue;
            }

            $lastTouchAt = $contact->followupTouches()
                ->whereIn('status', ['sent', 'done'])
                ->orderByDesc('scheduled_for')
                ->value('scheduled_for');

            if (!$lastTouchAt || $lastTouchAt > $cutoff) {
                continue;
            }

            $dayMark = (int) $contact->created_at->diffInDays(now());

            if ($dry) {
                $this->line("[dry-drip] WhatsApp template -> {$contact->phone}");
                $sent++;
                continue;
            }

            $touch = WhatsappFollowupTouch::create([
                'tenant_id'           => $contact->tenant_id,
                'whatsapp_contact_id' => $contact->id,
                'channel'             => 'whatsapp',
                'day_mark'            => $dayMark,
                'scheduled_for'       => now()->toDateString(),
                'status'              => 'pending',
            ]);

            $this->sendTouch($cloud, $account, $touch, $contact);
            $sent++;
        }

        return $sent;
    }
}
