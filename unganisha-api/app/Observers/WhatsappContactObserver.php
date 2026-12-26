<?php

namespace App\Observers;

use App\Models\WhatsappContact;
use App\Services\Whatsapp\WhatsappFollowupCadenceService;

class WhatsappContactObserver
{
    public function created(WhatsappContact $contact): void
    {
        // This cadence feature (and the one Cloud API account it sends through) is built for
        // Moinfotech only -- every other tenant sharing this table must never get an automated
        // touch generated, let alone sent from a number that isn't theirs.
        if ($contact->tenant_id !== config('services.mcp_internal.tenant_id')) {
            return;
        }

        try {
            app(WhatsappFollowupCadenceService::class)->generateInitialTouches($contact, $contact->created_at);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
