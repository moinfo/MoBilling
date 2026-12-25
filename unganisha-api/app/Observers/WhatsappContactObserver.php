<?php

namespace App\Observers;

use App\Models\WhatsappContact;
use App\Services\Whatsapp\WhatsappFollowupCadenceService;

class WhatsappContactObserver
{
    public function created(WhatsappContact $contact): void
    {
        try {
            app(WhatsappFollowupCadenceService::class)->generateInitialTouches($contact, $contact->created_at);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
