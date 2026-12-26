<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\Document;
use App\Models\WhatsappContact;
use App\Support\PhoneNumber;
use Illuminate\Console\Command;

/**
 * One-time: link WhatsApp leads to the client who paid, for leads that converted BEFORE
 * DocumentObserver's phone-match auto-link existed -- that observer only fires on a NEW
 * paid-status transition, so it never retroactively looked at already-paid invoices. Same
 * matching rule (last9 phone), same effect (client_id + label='paid'), only ever applied to a
 * lead with at least one real paid invoice -- never invents a conversion that didn't happen.
 * Safe to re-run: only touches contacts that still have no client_id.
 */
class WhatsappBackfillClientLinks extends Command
{
    protected $signature = 'whatsapp:backfill-client-links {--dry-run}';
    protected $description = 'Retroactively link WhatsApp leads to the paying client they match by phone, for leads that converted before the auto-link observer existed';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $tenantId = config('services.mcp_internal.tenant_id');

        $contacts = WhatsappContact::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNull('client_id')->get();

        $clients = Client::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNotNull('phone')->get(['id', 'name', 'phone']);
        $byLast9 = [];
        foreach ($clients as $c) {
            $k = PhoneNumber::last9($c->phone);
            if ($k) {
                $byLast9[$k][] = $c;
            }
        }

        $linked = 0;
        foreach ($contacts as $contact) {
            $k = PhoneNumber::last9($contact->phone);
            if (!$k || !isset($byLast9[$k])) {
                continue;
            }

            foreach ($byLast9[$k] as $client) {
                $hasPaid = Document::withoutGlobalScopes()
                    ->where('client_id', $client->id)->where('type', 'invoice')->where('status', 'paid')->exists();
                if (!$hasPaid) {
                    continue;
                }

                if ($dry) {
                    $this->line("[dry] would link {$contact->name} ({$contact->phone}) -> client {$client->name}");
                } else {
                    $contact->update(['client_id' => $client->id, 'label' => 'paid']);
                }
                $linked++;
                break;
            }
        }

        $this->info(($dry ? 'Dry run: ' : '') . "Linked {$linked} lead(s) to a paying client they matched by phone.");
        return self::SUCCESS;
    }
}
