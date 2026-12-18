<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\RefundRefusedException;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Referrals\Enums\CommissionStatus;
use App\Modules\Referrals\Models\ReferralCommission;
use App\Modules\Referrals\Services\ReferralDirectory;
use App\Modules\Referrals\Services\ReferralService;
use App\Modules\Referrals\Tasks\ReferralSettlementTask;
use App\Modules\Store\Services\CustomerReferral;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use App\Support\Persian;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;

/**
 * Tiered referral commissions, the settlement period and the purchase-and-renewal rule — each switched on from
 * defaults that keep the old behaviour (ReferralCommissionTest): the rate climbs at the buyer threshold and is
 * snapshotted, a commission waits pending and is released once by the hourly task, a refund inside the wait cancels
 * it untouched and after release takes it back, and under purchase-and-renewal a wallet purchase earns while a
 * top-up and an extra earn nothing.
 */
final class ReferralTiersSettlementTest extends BotTestCase
{
    private const FRIEND = 777_000_222;

    private User $referrer;
    private User $friend;
    private Plan $plan;
    private Server $server;
    private int $friends = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-01 12:00:00');
        $this->withoutQr();
        $this->referralProgram();
        $this->referrer = $this->customer();
        $this->friend = $this->friend();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan([], $this->server);
    }

    private function friend(): User
    {
        return $this->customer(['telegram_id' => self::FRIEND + $this->friends++, 'referred_by' => $this->referrer->id]);
    }

    public function testTheFifthBuyerRaisesTheRateAndEarlierCommissionsKeepTheirs(): void
    {
        // The sample tiers, switched on: 10% below 5 buyers, 14% from 5, 18% from 20.
        $this->referralProgram(overrides: ['referral_tiers_enabled' => true]);

        $first = $this->paidByCard($this->purchaseOrder($this->friend, $this->plan, $this->server));
        self::assertSame([10, '12000.00'], [$this->commissionOf($first->id)->rate, $this->referrer->balance()], 'the first buyer at the first tier');

        // Three more buyers (from the wallet: buyers all the same, no commission of their own under the money-in rule).
        for ($i = 0; $i < 3; $i++) {
            $this->buy($this->friend(), $this->plan, $this->server);
        }
        $fifth = $this->paidByCard($this->purchaseOrder($this->friend(), $this->plan, $this->server));

        self::assertSame(14, $this->commissionOf($fifth->id)->rate, 'the fifth buyer reaches the second tier with their own purchase');
        self::assertSame(10, $this->commissionOf($first->id)->rate, 'the earlier commission keeps the rate it was earned at');
        self::assertSame('28800.00', $this->referrer->balance(), '12,000 at 10% and 16,800 at 14%');

        $stats = $this->service(ReferralService::class)->statsFor($this->referrer);
        self::assertSame([5, 14, 20, 18, 15], [$stats['buyers'], $stats['rate'], $stats['next_tier_buyers'], $stats['next_tier_rate'], $stats['buyers_to_next_tier']], 'where they stand, and the next tier');
    }

    public function testTheThresholdsAndRatesAreTheShopsOwnAndARenewalKeepsItsRateUnlessTold(): void
    {
        $this->referralProgram(overrides: [
            'referral_tiers_enabled' => true,
            'referral_tier2_buyers' => 2,
            'referral_tier2_rate' => 16,
            'referral_tier3_buyers' => 3,
            'referral_renewal_rate' => 5,
        ]);
        $service = $this->buy($this->friend, $this->plan, $this->server)->subscription ?? self::fail('nothing delivered');
        $second = $this->paidByCard($this->purchaseOrder($this->friend(), $this->plan, $this->server));
        self::assertSame(16, $this->commissionOf($second->id)->rate, 'the shop set the second tier at two buyers and 16%');

        $renewal = $this->paidByCard($this->service(OrderService::class)->createRenewal($this->friend, $service, $this->plan));
        self::assertSame(5, $this->commissionOf($renewal->id)->rate, 'a renewal keeps its own rate while the tiers do not cover it');

        $this->referralProgram(overrides: [
            'referral_tiers_enabled' => true,
            'referral_tier2_buyers' => 2,
            'referral_tier2_rate' => 16,
            'referral_tier3_buyers' => 3,
            'referral_renewal_rate' => 5,
            'referral_tiers_on_renewal' => true,
        ]);
        $tiered = $this->paidByCard($this->service(OrderService::class)->createRenewal($this->friend, $service->refresh(), $this->plan));
        self::assertSame(16, $this->commissionOf($tiered->id)->rate, 'told to, the tier covers renewals too');
    }

    public function testACommissionWaitsOutItsSettlementPeriodAndIsReleasedOnce(): void
    {
        $this->referralProgram(overrides: ['referral_settlement_days' => 7]);
        $payment = $this->paidByCard($this->purchaseOrder($this->friend, $this->plan, $this->server));

        $commission = $this->commissionOf($payment->id);
        self::assertSame(CommissionStatus::Pending, $commission->status);
        self::assertSame('2026-10-08 12:00:00', $commission->available_at?->format('Y-m-d H:i:s'), 'the payment time plus the period');
        self::assertNull($commission->released_at);
        self::assertSame('0.00', $this->referrer->balance(), 'nothing in the wallet yet');
        $stats = $this->service(ReferralService::class)->statsFor($this->referrer);
        self::assertSame(['0.00', '12000.00'], [$stats['earned'], $stats['pending']], 'pending beside released, never inside it');

        // Told it is waiting, once — and not that it landed.
        $this->telegram()->reset();
        $this->service(CustomerNotifier::class)->paymentSettled($payment);
        self::assertSame([self::text(BotText::ReferralCommissionPending, ['commission' => Money::format('12000'), 'paid' => Money::format('120000'), 'date' => Persian::date($commission->available_at, withTime: true)])], $this->telegram()->sentTo(self::CHAT));
        $this->telegram()->reset();
        $this->service(CustomerNotifier::class)->paymentSettled($payment);
        self::assertSame([], $this->telegram()->sentTo(self::CHAT), 'a retry does not tell them again');

        // Not due: the hourly task leaves it.
        $this->service(ReferralSettlementTask::class)->run();
        self::assertSame(['0.00', CommissionStatus::Pending], [$this->referrer->balance(), $commission->refresh()->status]);

        Carbon::setTestNow(now()->addDays(7));
        $this->telegram()->reset();
        $this->service(ReferralSettlementTask::class)->run();
        self::assertSame('12000.00', $this->referrer->balance(), 'released into the wallet');
        self::assertSame([CommissionStatus::Released, '2026-10-08 12:00:00'], [$commission->refresh()->status, $commission->released_at?->format('Y-m-d H:i:s')]);
        self::assertSame([self::text(BotText::ReferralCommission, ['commission' => Money::format('12000'), 'paid' => Money::format('120000'), 'balance' => Messages::balance('12000.00')])], $this->telegram()->sentTo(self::CHAT), 'told it landed');

        $this->telegram()->reset();
        $this->service(ReferralSettlementTask::class)->run();
        self::assertSame(['12000.00', []], [$this->referrer->balance(), $this->telegram()->sentTo(self::CHAT)], 'a second run releases nothing twice');
        $stats = $this->service(ReferralService::class)->statsFor($this->referrer);
        self::assertSame(['12000.00', '0.00'], [$stats['earned'], $stats['pending']]);
    }

    public function testARefundInsideTheSettlementPeriodCancelsThePendingCommissionUntouched(): void
    {
        $this->referralProgram(overrides: ['referral_settlement_days' => 7]);
        $purchase = $this->paidByCard($this->purchaseOrder($this->friend, $this->plan, $this->server));
        $topUp = $this->paidByCard($this->topUpOrder($this->friend, '100000'));
        self::assertSame('22000.00', $this->service(ReferralService::class)->statsFor($this->referrer)['pending']);

        $this->telegram()->reset();
        $this->service(PaymentActions::class)->refund($purchase, $this->panelActor(), 'درخواست مشتری');
        $this->service(PaymentActions::class)->refund($topUp, $this->panelActor(), 'درخواست مشتری');

        self::assertSame([CommissionStatus::Reversed, CommissionStatus::Reversed], [$this->commissionOf($purchase->id)->status, $this->commissionOf($topUp->id)->status], 'whatever the order bought');
        self::assertSame(['0.00', '120000.00'], [$this->referrer->balance(), $this->friend->balance()], 'no wallet was touched for the commissions; the purchase refund sits in the friend\'s wallet and the top-up went back out');
        $stats = $this->service(ReferralService::class)->statsFor($this->referrer);
        self::assertSame(['0.00', '0.00'], [$stats['earned'], $stats['pending']], 'a reversed commission counts in neither');
        self::assertContains(self::text(BotText::ReferralCommissionReversed, ['commission' => Money::format('12000'), 'balance' => Messages::balance('0.00')]), $this->telegram()->sentTo(self::CHAT), 'told it was cancelled, not taken back');

        // And the settlement task never releases a reversed row.
        Carbon::setTestNow(now()->addDays(30));
        $this->service(ReferralSettlementTask::class)->run();
        self::assertSame('0.00', $this->referrer->balance());
    }

    public function testARefundAfterReleaseTakesTheCommissionBackAndLeavesTheRowReversed(): void
    {
        $this->referralProgram(overrides: ['referral_settlement_days' => 7]);
        $purchase = $this->paidByCard($this->purchaseOrder($this->friend, $this->plan, $this->server));
        Carbon::setTestNow(now()->addDays(7));
        $this->service(ReferralSettlementTask::class)->run();
        self::assertSame('12000.00', $this->referrer->balance());

        // Spent meanwhile: the refund is refused, as a top-up's is, and nothing is taken.
        $this->service(WalletService::class)->debit($this->referrer, '5000', 'خرید');
        try {
            $this->service(PaymentActions::class)->refund($purchase, $this->panelActor(), null);
            self::fail('refused while the commission is spent');
        } catch (RefundRefusedException $e) {
            self::assertSame(RefundRefusedException::commissionSpent('7000.00')->getMessage(), $e->getMessage());
        }
        self::assertSame([PaymentStatus::Paid, '7000.00', CommissionStatus::Released], [$purchase->refresh()->status, $this->referrer->balance(), $this->commissionOf($purchase->id)->status]);

        $this->service(WalletService::class)->credit($this->referrer, '5000', 'test');
        $this->telegram()->reset();
        $this->service(PaymentActions::class)->refund($purchase, $this->panelActor(), null);

        self::assertSame(['0.00', CommissionStatus::Reversed], [$this->referrer->balance(), $this->commissionOf($purchase->id)->status], 'back out of the wallet, the row kept reversed');
        self::assertSame([self::text(BotText::ReferralCommissionTakenBack, ['commission' => Money::format('12000'), 'balance' => Messages::balance('0.00')])], $this->telegram()->sentTo(self::CHAT));
    }

    public function testOnlyPurchasesAndRenewalsEarnAndAWalletPurchaseDoes(): void
    {
        $this->referralProgram(overrides: ['referral_eligible' => 'purchase_renewal', 'referral_renewal_rate' => 5]);

        // Charge-then-buy: the top-up earns nothing, the wallet purchase it pays for earns.
        $this->paidByCard($this->topUpOrder($this->friend, '200000'));
        self::assertSame(['0.00', 0], [$this->referrer->balance(), ReferralCommission::query()->count()], 'a top-up earns nothing');
        $order = $this->service(OrderService::class)->openPurchase($this->friend, $this->plan, $this->server);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        self::assertSame('12000.00', $this->referrer->balance(), 'the wallet purchase earns 10%');
        $service = $order->refresh()->subscription ?? self::fail('nothing delivered');

        $this->paidExtra($service, ExtraKind::Traffic, 10, '20000');
        self::assertSame(['12000.00', 1], [$this->referrer->balance(), ReferralCommission::query()->count()], 'an extra earns nothing');

        $this->renew($service);
        self::assertSame('18000.00', $this->referrer->balance(), 'the wallet renewal earns at its 5%');
    }

    public function testFirstOnlyUnderPurchaseRenewalMeansTheFirstPurchaseAndRenewalsAlwaysEarn(): void
    {
        $this->referralProgram(firstOnly: true, overrides: ['referral_eligible' => 'purchase_renewal', 'referral_renewal_rate' => 5]);

        $service = $this->buy($this->friend, $this->plan, $this->server)->subscription ?? self::fail('nothing delivered');
        self::assertSame('12000.00', $this->referrer->balance(), 'the first purchase');
        $this->buy($this->friend, $this->plan, $this->server);
        self::assertSame('12000.00', $this->referrer->balance(), 'the second purchase earns nothing');
        $this->renew($service);
        self::assertSame('18000.00', $this->referrer->balance(), 'a renewal still earns');
        $this->renew($service);
        self::assertSame('24000.00', $this->referrer->balance(), 'and every renewal after it');
    }

    public function testARefundedFirstPurchaseLeavesTheNextOneTheFirstAgain(): void
    {
        $this->referralProgram(firstOnly: true, overrides: [
            'referral_eligible' => 'purchase_renewal',
            'referral_settlement_days' => 7,
        ]);
        $purchase = $this->paidByCard($this->purchaseOrder($this->friend, $this->plan, $this->server));
        $this->service(PaymentActions::class)->refund($purchase, $this->panelActor(), null);
        self::assertSame(CommissionStatus::Reversed, $this->commissionOf($purchase->id)->status);

        $this->buy($this->friend, $this->plan, $this->server);
        $stats = $this->service(ReferralService::class)->statsFor($this->referrer);
        self::assertSame('12000.00', $stats['pending'], 'the next purchase is the first again and earns');
    }

    public function testTheDirectoryAndTheCustomersPageSplitPendingFromReleased(): void
    {
        $this->referralProgram(overrides: ['referral_settlement_days' => 7, 'referral_tiers_enabled' => true]);
        $this->paidByCard($this->purchaseOrder($this->friend, $this->plan, $this->server));

        $summary = $this->service(ReferralDirectory::class)->summary();
        self::assertSame([0, '0.00', 1, '12000.00', true, 7], [$summary['commissions'], $summary['paid'], $summary['pending_commissions'], $summary['pending'], $summary['tiers_enabled'], $summary['settlement_days']]);

        $present = $this->service(CustomerReferral::class)->present($this->referrer);
        self::assertSame(['0.00', '12000.00', 1, 10, 5, 14, 4], [$present['earned'], $present['pending'], $present['buyers'], $present['rate'], $present['next_tier_buyers'], $present['next_tier_rate'], $present['buyers_to_next_tier']]);
    }

    private function commissionOf(int $paymentId): ReferralCommission
    {
        return ReferralCommission::query()->where('payment_id', $paymentId)->firstOrFail();
    }
}
