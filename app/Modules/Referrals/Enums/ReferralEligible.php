<?php

declare(strict_types=1);

namespace App\Modules\Referrals\Enums;

/**
 * Which payments earn a referral commission (ReferralSettings::eligible()): `all_money_in`, the shop's long-standing
 * rule — every payment that is not from the wallet, whatever it bought (a purchase, a renewal, an extra, a top-up, an
 * agent's traffic), because a wallet purchase's money was counted when the wallet was charged —, or
 * `purchase_renewal` — only a purchase and a renewal earn, paid any way (the wallet too), and a top-up and the extras
 * earn nothing. The two halves move together: counting only purchases while wallet purchases earned nothing would
 * make charge-then-buy earn no commission at all.
 */
enum ReferralEligible: string
{
    case AllMoneyIn = 'all_money_in';
    case PurchaseRenewal = 'purchase_renewal';
}
