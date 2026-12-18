<?php

declare(strict_types=1);

namespace App\Modules\Referrals\Tasks;

use App\Core\Scheduling\Task;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Referrals\Services\ReferralService;

/**
 * «تسویه پورسانت»: hourly, in every shop, the referral commissions whose settlement period
 * (ReferralSettings::settlementDays()) has passed move from `pending` into their referrers' wallets
 * (ReferralService::releaseDue() — each under its row's lock, once, whatever the settings say now), and each
 * referrer is told theirs landed. While no period is set there is never a pending row and this does nothing.
 */
final class ReferralSettlementTask implements Task
{
    public function __construct(
        private readonly ReferralService $referrals,
        private readonly CustomerNotifier $notifier,
    ) {}

    public function run(): void
    {
        foreach ($this->referrals->releaseDue() as $commission) {
            $this->notifier->commissionReleased($commission);
        }
    }
}
