<?php

namespace App\Console\Commands;

use App\Models\CronLog;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappFollowupTouch;
use App\Models\WhatsappWebhookLog;
use App\Notifications\WhatsappWabaUnhealthyNotification;
use App\Services\Whatsapp\WhatsappFollowupCadenceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Snapshots the +255 689 011 111 WhatsApp Business Account's health and warns once a day
 * (not on every hourly check) while something is wrong. Meta exposes quality_rating and
 * template approval directly; a billing problem (today's actual incident) has no "is billing
 * OK" endpoint at all, so recent send failures recorded by the cadence command are used as a
 * proxy -- several failures in 24h is itself the signal, whatever Meta's error text says.
 */
class WhatsappWabaHealthCheck extends Command
{
    protected $signature = 'whatsapp:waba-health-check {--dry-run}';
    protected $description = 'Check the WhatsApp Business Account quality rating, template status, and recent send failures; alert if something is wrong';

    private const FAILURE_THRESHOLD = 3;

    public function handle(): int
    {
        $now = now();
        $issues = [];

        $account = WhatsappAccount::where('phone_number_id', '1547708075328655')->first();
        if (!$account) {
            $this->warn('WhatsApp account not configured -- nothing to check.');
            return self::SUCCESS;
        }

        $ver = config('services.meta_whatsapp.graph_version');
        $qualityRating = null;
        $messagingLimitTier = null;
        $isOnBizApp = null;

        try {
            $resp = Http::withToken($account->access_token)->get("https://graph.facebook.com/{$ver}/{$account->phone_number_id}", [
                'fields' => 'quality_rating,messaging_limit_tier,is_on_biz_app',
            ]);
            if ($resp->successful()) {
                $qualityRating = $resp->json('quality_rating');
                $messagingLimitTier = $resp->json('messaging_limit_tier');
                $isOnBizApp = $resp->json('is_on_biz_app');
            } else {
                $issues[] = 'Could not read phone number status from Meta: ' . ($resp->json('error.message') ?? $resp->status());
            }
        } catch (\Throwable $e) {
            $issues[] = 'Could not reach Meta Graph API: ' . $e->getMessage();
        }

        if ($qualityRating === 'RED') {
            $issues[] = "Quality rating is RED (messages likely blocked or heavily limited)";
        }
        if ($isOnBizApp === false) {
            $issues[] = 'Number is no longer connected to the WhatsApp Business app (coexistence may have been disconnected)';
        }

        $templateStatus = null;
        try {
            $resp = Http::withToken($account->access_token)->get("https://graph.facebook.com/{$ver}/{$account->waba_id}/message_templates", [
                'name' => WhatsappFollowupCadenceService::TEMPLATE_NAME,
            ]);
            $templateStatus = $resp->json('data.0.status');
            if ($templateStatus && $templateStatus !== 'APPROVED') {
                $issues[] = "Template \"" . WhatsappFollowupCadenceService::TEMPLATE_NAME . "\" is {$templateStatus}, not APPROVED -- automated follow-up sends outside the 24h window will fail";
            }
        } catch (\Throwable $e) {
            $issues[] = 'Could not check template status: ' . $e->getMessage();
        }

        $recentFailures = WhatsappFollowupTouch::where('tenant_id', config('services.mcp_internal.tenant_id'))
            ->where('notes', 'like', 'send failed:%')
            ->where('updated_at', '>=', $now->copy()->subDay())
            ->count();
        if ($recentFailures >= self::FAILURE_THRESHOLD) {
            $issues[] = "{$recentFailures} follow-up send(s) failed in the last 24h";
        }

        // The daily cadence cron runs at 09:00 Africa/Dar_es_Salaam -- if it's well past that
        // (grace period for a late/slow run) and today has no CronLog row at all, it silently
        // didn't run (queue worker down, scheduler not firing, timezone misconfiguration, etc).
        $localNow = $now->copy()->timezone('Africa/Dar_es_Salaam');
        if ($localNow->hour >= 10) {
            $ranToday = CronLog::where('command', 'whatsapp:process-followup-touches')
                ->whereDate('created_at', $localNow->toDateString())
                ->exists();
            if (!$ranToday) {
                $issues[] = 'The 09:00 daily follow-up cron has not run today';
            }
        }

        // A genuinely dead webhook (token revoked, subscription dropped, app unpublished)
        // delivers nothing at all -- not even Meta's own test pings -- for days.
        $lastWebhookAt = WhatsappWebhookLog::max('received_at');
        if (!$lastWebhookAt || \Carbon\Carbon::parse($lastWebhookAt)->lt($now->copy()->subHours(72))) {
            $issues[] = 'No webhook delivery of any kind in the last 72h -- the webhook may be disconnected';
        }

        $healthy = empty($issues);

        $lastAlert = DB::table('whatsapp_waba_health_snapshots')->where('alerted', true)->max('checked_at');
        $shouldAlert = !$healthy && !$this->option('dry-run')
            && (!$lastAlert || \Carbon\Carbon::parse($lastAlert)->lt($now->copy()->subDay()));

        if (!$this->option('dry-run')) {
            DB::table('whatsapp_waba_health_snapshots')->insert([
                'id'                    => (string) Str::orderedUuid(),
                'quality_rating'        => $qualityRating,
                'messaging_limit_tier'  => $messagingLimitTier,
                'is_on_biz_app'         => $isOnBizApp,
                'template_status'       => $templateStatus,
                'recent_send_failures'  => $recentFailures,
                'healthy'               => $healthy,
                'issues'                => $healthy ? null : implode('; ', $issues),
                'alerted'               => $shouldAlert,
                'checked_at'            => $now,
                'created_at'            => $now,
                'updated_at'            => $now,
            ]);

            DB::table('whatsapp_waba_health_snapshots')->where('checked_at', '<', $now->copy()->subDays(90))->delete();
        }

        if ($healthy) {
            $this->info('Healthy. quality=' . ($qualityRating ?? '?') . ' template=' . ($templateStatus ?? '?') . " failures_24h={$recentFailures}");
        } else {
            $this->warn(implode('; ', $issues));
        }

        if ($shouldAlert) {
            $emails = array_filter(array_map('trim', explode(',', (string) config('services.meta_whatsapp.health_alert_emails'))));
            $users = User::whereIn('email', $emails)->where('is_active', true)->get();
            if ($users->isNotEmpty()) {
                Notification::send($users, new WhatsappWabaUnhealthyNotification($issues));
            }
        }

        return self::SUCCESS;
    }
}
