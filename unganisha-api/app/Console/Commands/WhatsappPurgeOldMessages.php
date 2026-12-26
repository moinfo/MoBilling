<?php

namespace App\Console\Commands;

use App\Models\CronLog;
use App\Models\WhatsappMessage;
use Illuminate\Console\Command;

/**
 * Data-minimization control for Tanzania's Personal Data Protection Act 2022: stored WhatsApp
 * message content (whatsapp_messages.body/caption/media_id) is personal data about customers
 * who never explicitly agreed to indefinite retention, so it must not be kept forever. Deletes
 * message rows older than the configured retention window -- the WhatsappContact/lead record
 * itself (name, phone, label, campaign, conversion history) is NOT touched, only the message
 * content/thread.
 */
class WhatsappPurgeOldMessages extends Command
{
    protected $signature = 'whatsapp:purge-old-messages {--dry-run}';
    protected $description = 'Delete WhatsApp message content older than the configured retention window (data-minimization/PDPA)';

    public function handle(): int
    {
        $startedAt = now();
        $days = (int) config('services.meta_whatsapp.message_retention_days', 730);
        $cutoff = now()->subDays($days);

        $query = WhatsappMessage::withoutGlobalScopes()
            ->where('tenant_id', config('services.mcp_internal.tenant_id'))
            ->where('wa_timestamp', '<', $cutoff);

        $count = $query->count();

        if ($this->option('dry-run')) {
            $this->info("Dry run: would delete {$count} message(s) older than {$days} days (before {$cutoff->toDateString()}).");
            return self::SUCCESS;
        }

        $deleted = $query->delete();
        $this->info("Deleted {$deleted} message(s) older than {$days} days.");

        CronLog::create([
            'tenant_id'   => config('services.mcp_internal.tenant_id'),
            'command'     => $this->signature,
            'description' => "Purged {$deleted} WhatsApp message(s) older than {$days} days (retention policy)",
            'results'     => ['deleted' => $deleted, 'retention_days' => $days],
            'status'      => 'success',
            'started_at'  => $startedAt,
            'finished_at' => now(),
        ]);

        return self::SUCCESS;
    }
}
