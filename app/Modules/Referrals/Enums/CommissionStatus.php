<?php

declare(strict_types=1);

namespace App\Modules\Referrals\Enums;

/**
 * Where a referral commission stands (Referrals\Services\ReferralService): `pending` while its settlement period
 * (ReferralSettings::settlementDays()) has not passed — earned, but not in the referrer's wallet yet —, `released`
 * once it is in the wallet (at once, while the period is 0 days, and for every row from before the period existed),
 * and `reversed` when its payment's refund took it back: out of the wallet when it had been released, or before it
 * ever reached it while pending. A reversed row stays for the record and counts in no earnings figure.
 */
enum CommissionStatus: string
{
    case Pending = 'pending';
    case Released = 'released';
    case Reversed = 'reversed';
}
