<?php

namespace App\Console\Commands;

use App\Models\DomainTld;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * One-off promo cleanup: co.tz and friends were discounted 19,999 -> 18,750
 * for NEW registrations only (register price — renew price is untouched, so
 * an existing customer always renews at 19,999) for Moinfotech, running to
 * 2027-01-15. This reverts register_price once that date has passed. Safe
 * to leave scheduled indefinitely — it no-ops every day until the date gate
 * opens, and only touches rows still sitting at the exact promo price, so a
 * manual price change in the meantime is never clobbered.
 */
class RevertTzDomainPromoPricing extends Command
{
    protected $signature = 'domains:revert-tz-promo-pricing';
    protected $description = 'Revert the temporary .tz registration promo (18,750 -> 19,999) after it ends';

    private const TENANT_ID = '019c8f39-679e-70d2-af92-ac72a25b0d9c';
    private const TLDS = ['ac.tz', 'co.tz', 'hotel.tz', 'info.tz', 'me.tz', 'ne.tz', 'or.tz', 'sc.tz', 'tv.tz'];
    private const PROMO_PRICE = 18750.00;
    private const NORMAL_PRICE = 19999.00;
    private const ENDS_AT = '2027-01-16';

    public function handle(): int
    {
        if (Carbon::now('Africa/Dar_es_Salaam')->lt(Carbon::parse(self::ENDS_AT, 'Africa/Dar_es_Salaam'))) {
            return self::SUCCESS;
        }

        $n = DomainTld::where('tenant_id', self::TENANT_ID)
            ->whereIn('tld', self::TLDS)
            ->where('register_price', self::PROMO_PRICE)
            ->update(['register_price' => self::NORMAL_PRICE]);

        if ($n > 0) {
            $this->info("Reverted {$n} .tz TLD(s) back to " . self::NORMAL_PRICE);
        }

        return self::SUCCESS;
    }
}
