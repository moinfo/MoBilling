<?php

namespace App\Services\Whatsapp;

use App\Models\WhatsappContact;
use App\Models\WhatsappFollowupTouch;
use Carbon\Carbon;

/**
 * The fixed follow-up cadence for a new WhatsApp ad lead: alternating SMS (automated) and
 * call (staff task, surfaced via the existing next_followup_date/Follow-up tab) touches over
 * the first 60 days, tapering off rather than front-loading pressure -- designed after
 * industry sales-cadence practice (warm inbound leads get 5-7 touches over 7-10 days, then a
 * long tail) while staying well under SMS frequency/anti-spam guidance (a handful of
 * touches/month, never daily). Past day 60 there is no fixed row; WhatsappProcessFollowupTouches
 * generates one ad-hoc monthly SMS touch at a time for as long as the lead stays active.
 */
class WhatsappFollowupCadenceService
{
    public const CADENCE = [
        1  => 'whatsapp',
        3  => 'call',
        7  => 'whatsapp',
        14 => 'call',
        30 => 'whatsapp',
        60 => 'call',
    ];

    public const TEMPLATE_NAME = 'lead_check_in';
    public const TEMPLATE_LANGUAGE = 'sw';

    public const LONG_TERM_DRIP_DAYS = 30;

    public function generateInitialTouches(WhatsappContact $contact, Carbon $anchor): void
    {
        foreach (self::CADENCE as $dayMark => $channel) {
            WhatsappFollowupTouch::create([
                'tenant_id'           => $contact->tenant_id,
                'whatsapp_contact_id' => $contact->id,
                'channel'             => $channel,
                'day_mark'            => $dayMark,
                'scheduled_for'       => $anchor->copy()->addDays($dayMark)->toDateString(),
            ]);
        }
    }
}
