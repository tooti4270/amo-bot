<?php

declare(strict_types=1);

namespace App\Modules\Referrals\Services;

use App\Core\Database\Ledger;
use App\Core\Security\ReadableCode;
use App\Modules\Bots\Services\Bots;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Referrals\Enums\CommissionStatus;
use App\Modules\Referrals\Enums\ReferralEligible;
use App\Modules\Referrals\Models\ReferralCommission;
use App\Modules\Referrals\Models\ReferralReward;
use App\Modules\Users\Exceptions\InsufficientBalanceException;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use App\Support\Persian;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Container\ContainerInterface;

/**
 * The referral program («زیرمجموعه‌گیری»): invite codes and links, attributing a newcomer to a referrer, and the
 * commission a referred customer's payment earns (once per payment), at the flat rate or — while the tiers are on —
 * the rate of the tier the referrer's buying referrals (buyersOf()) have reached, snapshotted on the row. Which
 * payments earn is ReferralSettings::eligible(): by default only money that came in — a wallet payment spends money
 * already counted when the wallet was charged —; in the purchase-and-renewal mode only those two earn, paid any way,
 * and top-ups and extras earn nothing. With a settlement period the commission waits `pending` until it is due and
 * the settlement task releases it into the wallet (releaseDue()); with none (the default) it lands at once, as it
 * always did. A refund reverses a pending commission without touching the wallet, whatever it bought; after release
 * only money that leaves the shop takes it back — a top-up's refund (refundTakesBack()) —, unless the shop has
 * switched on the settlement period or the purchase-and-renewal mode, whose rule is that a refunded order's
 * commission is reversed either way. A reversed row stays for the record and counts in no figure. Start gifts, plan
 * rewards and alerts are ReferralGifts'.
 */
final class ReferralService
{
    /** What a referral link carries after /start: `ref_<code>`. */
    public const PAYLOAD = 'ref_';

    /** The referrer's wallet line of a commission its top-up's refund took back, by the payment's number. */
    public const LINE_TAKEN_BACK = 'برگشت پورسانت زیرمجموعه (پرداخت #%d)';

    /** An invite code's length: ReadableCode's characters, in lower case (no look-alikes: 0/o, 1/l/i). */
    private const CODE_LENGTH = 8;

    public function __construct(
        private readonly ReferralSettings $settings,
        private readonly WalletService $wallet,
        private readonly ConnectionInterface $db,
        private readonly Bots $bots,
        /**
         * ReferralGifts is resolved when needed: it gives through Rewards → PaymentService, whose settlement calls this
         * service, so injecting it would be a constructor loop.
         */
        private readonly ContainerInterface $container,
    ) {}

    /** The customer's invite code, made the first time it is asked for. */
    public function codeFor(User $user): string
    {
        while ($user->referral_code === null) {
            $code = strtolower(ReadableCode::make(self::CODE_LENGTH));
            try {
                // Two taps at once: whichever code lands first is the customer's; another customer's code is refused by the index.
                User::query()->whereKey($user->id)->whereNull('referral_code')->update(['referral_code' => $code]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }
            $user->refresh();
        }

        return $user->referral_code;
    }

    /** The link that brings a friend — t.me/<bot>?start=ref_<code> — or null while the bot's @username is not known yet. */
    public function linkFor(User $user): ?string
    {
        $bot = $this->bots->username();

        return $bot === '' ? null : "https://t.me/{$bot}?start=" . self::PAYLOAD . $this->codeFor($user);
    }

    /** The invite code a referral link's /start carries (`ref_<code>`, what follows the command); null for anything else. */
    public static function codeOf(?string $payload): ?string
    {
        return $payload !== null && str_starts_with($payload, self::PAYLOAD) ? substr($payload, strlen(self::PAYLOAD)) : null;
    }

    /**
     * Makes a just-registered customer the referral of the invite code's owner (a link's /start, or the website's
     * sign-in), while the program runs and the owner is not banned; returns the referrer. Only newcomers become referrals
     * — Users\Services\Customers calls this only for a customer it has just created.
     */
    public function attribute(User $newcomer, ?string $code): ?User
    {
        // As a code is typed by hand on a sign-up form: any case, Persian digits.
        $code = strtolower(Persian::latinDigits(trim($code ?? '')));
        if ($code === '' || $newcomer->referred_by !== null || !$this->settings->enabled()) {
            return null;
        }

        $referrer = User::query()->where('referral_code', $code)->first();
        if ($referrer === null || $referrer->id === $newcomer->id || $referrer->isBanned()) {
            return null;
        }

        $newcomer->forceFill(['referred_by' => $referrer->id])->save();

        return $referrer;
    }

    /** A newcomer joined through the referrer's link (ReferralGifts::joined()). */
    public function joined(User $newcomer, User $referrer): void
    {
        $this->container->get(ReferralGifts::class)->joined($newcomer, $referrer);
    }

    /** A payment settled, after its commit (ReferralGifts::purchased()). */
    public function purchased(Payment $payment): void
    {
        $this->container->get(ReferralGifts::class)->purchased($payment);
    }

    /**
     * How many of the referrer's referrals bought something with a price and kept it — the one definition of a buying
     * referral («خریدار»): Order::keptPurchases(), so neither a free plan nor a purchase refunded since counts, and a
     * referral an import found had bought in the bot the shop came from counts for none. The plan reward's milestones
     * (ReferralGifts) and the commission tiers both count these, never two definitions.
     */
    public static function buyersOf(User $referrer): int
    {
        return Order::keptPurchases()->whereIn('user_id', $referrer->referrals()->whereNull('bought_elsewhere_at')->select('id'))->distinct()->count('user_id');
    }

    /**
     * The percent a payment of this kind earns the referrer now: a renewal's own rate, unless the tiers are on and
     * set to cover renewals too; otherwise the tier their buying referrals have reached while the tiers are on (the
     * flat rate below the first threshold, and while they are off).
     */
    public function rateFor(User $referrer, OrderType $type): int
    {
        if ($type === OrderType::Renewal && !($this->settings->tiersEnabled() && $this->settings->tiersOnRenewal())) {
            return $this->settings->renewalRate();
        }
        if (!$this->settings->tiersEnabled()) {
            return $this->settings->rate();
        }

        return $this->settings->tierFor(self::buyersOf($referrer))['current']['rate'] ?? $this->settings->rate();
    }

    /**
     * Earns the commission a settled payment gives the customer's referrer (not banned), at the rate for its kind
     * (rateFor(), snapshotted on the row — a tier reached later never changes it); null when it earns nothing. Once
     * per payment (the row's `payment_id` is unique), in one transaction under a lock on the payment — a refund at
     * the same moment either came first, and nothing is earned, or waits, and then finds the commission to reverse
     * (takeBack()). With no settlement period the wallet is credited in the same transaction, as always; with one,
     * the row waits `pending` until `available_at` (the payment's time plus the period) and no money moves yet.
     */
    public function reward(Payment $payment): ?ReferralCommission
    {
        if (!$this->settings->enabled() || !$payment->isPaid() || !$this->eligible($payment)) {
            return null;
        }

        $customer = $payment->order->user;
        $referrer = $customer->referrer;
        if ($referrer === null || $referrer->isBanned()) {
            return null;
        }

        try {
            return $this->db->transaction(function () use ($payment, $customer, $referrer): ?ReferralCommission {
                // The payment first, as a refund takes it: refunded meanwhile, it earns nothing.
                if (Payment::query()->whereKey($payment->id)->lockForUpdate()->value('status') !== PaymentStatus::Paid) {
                    return null;
                }
                // Under a lock on the customer: of two of their payments settled in the same moment, the first-only rule
                // sees the commission the other one just earned. And on the referrer: two of their referrals' first
                // purchases at once take the tier each had reached when its own was settled, one after the other.
                User::query()->whereKey($customer->id)->lockForUpdate()->value('id');
                User::query()->whereKey($referrer->id)->lockForUpdate()->value('id');
                if ($this->settings->firstOnly() && $this->notFirst($customer, $payment)) {
                    return null;
                }
                $rate = $this->rateFor($referrer, $payment->order->type);
                $commission = Money::percentOf($payment->amount, $rate);
                if (!Money::isPositive($commission)) {
                    return null;
                }

                $days = $this->settings->settlementDays();
                $paidAt = $payment->paid_at ?? now();
                $row = ReferralCommission::query()->create([
                    'payment_id' => $payment->id,
                    'referrer_id' => $referrer->id,
                    'rate' => $rate,
                    'commission' => $commission,
                    'status' => $days > 0 ? CommissionStatus::Pending : CommissionStatus::Released,
                    'available_at' => $paidAt->copy()->addDays($days),
                    'released_at' => $days > 0 ? null : now(),
                ]);
                if ($days === 0) {
                    $this->wallet->credit($referrer, $commission, WalletService::describeReferral($payment));
                }

                return $row;
            }, Ledger::ATTEMPTS);
        } catch (UniqueConstraintViolationException) {
            return null; // the payment's commission is there already
        }
    }

    /**
     * Releases every pending commission of this shop whose settlement period has passed into its referrer's wallet —
     * the settlement task's work (Tasks\ReferralSettlementTask), hourly —, oldest first, a batch a run. Each row
     * moves under its own lock in its own transaction with the wallet credit, so two runs at once (or a refund
     * reversing it meanwhile) release it once, and one row's failure never holds the others' money back. It is owed
     * whatever the settings say now: a period switched off, or the program itself, never strands a pending row.
     * Returns the rows this call released, with their referrer and payment, for the «آزاد شد» message.
     *
     * @return list<ReferralCommission>
     */
    public function releaseDue(): array
    {
        $due = ReferralCommission::query()
            ->where('status', CommissionStatus::Pending->value)
            ->whereNotNull('available_at')
            ->where('available_at', '<=', now())
            ->orderBy('available_at')
            ->orderBy('id')
            ->limit(500)
            ->pluck('id');

        $released = [];
        foreach ($due as $id) {
            $row = $this->db->transaction(function () use ($id): ?ReferralCommission {
                $commission = ReferralCommission::query()->with(['referrer', 'payment'])->whereKey($id)->lockForUpdate()->first();
                if ($commission === null || $commission->status !== CommissionStatus::Pending || $commission->available_at === null || $commission->available_at->isFuture()) {
                    return null;
                }
                $this->wallet->credit($commission->referrer, $commission->commission, WalletService::describeReferral($commission->payment));
                $commission->forceFill(['status' => CommissionStatus::Released, 'released_at' => now()])->save();

                return $commission;
            }, Ledger::ATTEMPTS);
            if ($row !== null) {
                $released[] = $row;
            }
        }

        return $released;
    }

    /** Whether this payment earns a commission at all, by the shop's eligible rule (ReferralEligible). */
    private function eligible(Payment $payment): bool
    {
        return match ($this->settings->eligible()) {
            // Money that came in: a wallet payment spends money counted when the wallet was charged.
            ReferralEligible::AllMoneyIn => !$payment->isFromWallet(),
            // A purchase or a renewal, paid any way — the wallet too, since its top-up earned nothing. One whose
            // money went to the wallet after its order had closed bought nothing: the purchase it later pays earns.
            ReferralEligible::PurchaseRenewal => in_array($payment->order->type, [OrderType::Purchase, OrderType::Renewal], true) && !$payment->wentToWallet(),
        };
    }

    /**
     * Whether the order's refund takes back a commission already in the referrer's wallet, under the long-standing
     * rule: a top-up's only — support returns its money outside the shop, so it leaves the shop. A refunded purchase,
     * renewal, extra or agent's traffic gives its money back to the customer's wallet: it stays in the shop, and its
     * commission stands (the rule the shop's takings are counted by, Payment::moneyIn()).
     */
    public static function refundTakesBack(Order $order): bool
    {
        return $order->type === OrderType::WalletTopUp;
    }

    /**
     * Whether the order's refund reverses this commission: a pending one always — its money never reached the wallet,
     * which is what the settlement period is for, and no refund is refused over a commission the referrer spent —;
     * a released one by refundTakesBack(), and, while the shop has switched on a settlement period or the
     * purchase-and-renewal rule, whatever the order bought (that rule's commission belongs to the order, and a
     * refunded order's is reversed). With both at their defaults a released commission stands exactly as it always
     * has. A reversed one is never reversed again.
     */
    public function refundReverses(Order $order, ?ReferralCommission $commission): bool
    {
        if ($commission === null || $commission->status === CommissionStatus::Reversed) {
            return false;
        }

        return $commission->status === CommissionStatus::Pending
            || self::refundTakesBack($order)
            || $this->settings->settlementDays() > 0
            || $this->settings->eligible() === ReferralEligible::PurchaseRenewal;
    }

    /**
     * The commission the payment earned, with its referrer; null for none. A refund reads it first (Payments\Services\
     * PaymentActions::refund()): whom to tell once takeBack() has reversed it.
     */
    public function commissionOf(Payment $payment): ?ReferralCommission
    {
        return ReferralCommission::query()->with('referrer')->where('payment_id', $payment->id)->first();
    }

    /**
     * Reverses the commission the payment earned, inside its refund's transaction (refundReverses(); Payments\Services\
     * PaymentService::refund()): a pending one simply turns `reversed` — no money had moved, so nothing is taken and
     * the refund is never refused over it —; a released one comes out of the referrer's wallet as a line of its own
     * (LINE_TAKEN_BACK), below zero only as far as an agent's credit, the rule the refunded top-up comes back out of
     * its customer's wallet by. Either way the row stays, `reversed`, so the record stands and no figure counts it:
     * the earnings, the first-payment rule and the paid totals all read past it, as they read past the deleted row
     * before. True when this call reversed one.
     *
     * @throws InsufficientBalanceException the referrer spent a released one: nothing taken
     */
    public function takeBack(Payment $payment, ?Order $order = null): bool
    {
        $commission = ReferralCommission::query()->with('referrer')->where('payment_id', $payment->id)->lockForUpdate()->first();
        if (!$this->refundReverses($order ?? $payment->order, $commission)) {
            return false;
        }
        if ($commission->status === CommissionStatus::Released) {
            $referrer = $commission->referrer;
            $this->wallet->debit($referrer, $commission->commission, sprintf(self::LINE_TAKEN_BACK, $payment->id), $referrer->credit());
        }
        $commission->forceFill(['status' => CommissionStatus::Reversed])->save();

        return true;
    }

    /**
     * How many customers their link brought, what those earned them — `earned` released into the wallet, `pending`
     * still in its settlement period, a reversed commission in neither —, how many of them bought (buyersOf()), the
     * percent a purchase earns them now (rateFor()), and the next tier above them and how many more buyers it takes
     * (nulls while the tiers are off, or on the top tier).
     *
     * @return array{referrals: int, earned: string, pending: string, buyers: int, rate: int, next_tier_buyers: int|null, next_tier_rate: int|null, buyers_to_next_tier: int|null}
     */
    public function statsFor(User $user): array
    {
        $earned = ReferralCommission::query()->where('referrer_id', $user->id)->where('status', CommissionStatus::Released->value)->sum('commission');
        $pending = ReferralCommission::query()->where('referrer_id', $user->id)->where('status', CommissionStatus::Pending->value)->sum('commission');
        $buyers = self::buyersOf($user);
        $next = $this->settings->tierFor($buyers)['next'];

        return [
            'referrals' => User::query()->where('referred_by', $user->id)->count(),
            'earned' => Money::normalize(is_numeric($earned) ? (string) $earned : '0'),
            'pending' => Money::normalize(is_numeric($pending) ? (string) $pending : '0'),
            'buyers' => $buyers,
            'rate' => $this->rateFor($user, OrderType::Purchase),
            'next_tier_buyers' => $next['buyers'] ?? null,
            'next_tier_rate' => $next['rate'] ?? null,
            'buyers_to_next_tier' => $next === null ? null : $next['buyers'] - $buyers,
        ];
    }

    /** How many plans the customer was given free for their invitations («جایزه دعوت»: the milestones given, not withheld). */
    public function rewardsOf(User $user): int
    {
        return ReferralReward::query()->where('referrer_id', $user->id)->whereNotNull('order_id')->count();
    }

    /**
     * Whether the first-only rule keeps this payment from earning. Under the money-in rule: another payment came in
     * before it (by `paid_at`, then id), or one of theirs already earned a commission that stands. Under the
     * purchase-and-renewal rule the rule is the first purchase — a renewal always earns, at the renewal rate —: an
     * earlier purchase with a price that was kept, or a purchase commission that stands, makes this purchase not the
     * first; a refunded first purchase (its commission reversed with it) leaves the next one the first again.
     */
    private function notFirst(User $customer, Payment $payment): bool
    {
        if ($this->settings->eligible() === ReferralEligible::PurchaseRenewal) {
            return $payment->order->type === OrderType::Purchase && self::notFirstPurchase($customer, $payment);
        }
        $paidAt = $payment->paid_at ?? throw new \LogicException("Payment #{$payment->id} is paid without a time.");
        $earlier = Payment::moneyIn()
            ->whereRelation('order', 'user_id', $customer->id)
            ->whereKeyNot($payment->id)
            ->where(static fn(Builder $before) => $before
                ->where('paid_at', '<', $paidAt)
                ->orWhere(static fn(Builder $tie) => $tie->where('paid_at', $paidAt)->where('id', '<', $payment->id)))
            ->exists();

        return $earlier || ReferralCommission::withPayer()
            ->where(ReferralCommission::PAYER . '.id', $customer->id)
            ->where('referral_commissions.status', '!=', CommissionStatus::Reversed->value)
            ->exists();
    }

    /** Whether an earlier kept purchase, or a standing purchase commission, makes this purchase not the customer's first. */
    private static function notFirstPurchase(User $customer, Payment $payment): bool
    {
        $paidAt = $payment->paid_at ?? throw new \LogicException("Payment #{$payment->id} is paid without a time.");
        $earlier = Payment::query()
            ->where('status', PaymentStatus::Paid->value)
            ->whereHas('order', static fn(Builder $order) => $order
                ->where('user_id', $customer->id)
                ->where('type', OrderType::Purchase->value)
                ->where('amount', '>', 0)
                ->whereIn('status', Order::KEPT))
            ->whereKeyNot($payment->id)
            ->where(static fn(Builder $before) => $before
                ->where('paid_at', '<', $paidAt)
                ->orWhere(static fn(Builder $tie) => $tie->where('paid_at', $paidAt)->where('id', '<', $payment->id)))
            ->exists();

        return $earlier || ReferralCommission::withPayer()
            ->where(ReferralCommission::PAYER . '.id', $customer->id)
            ->where('orders.type', OrderType::Purchase->value)
            ->where('referral_commissions.status', '!=', CommissionStatus::Reversed->value)
            ->exists();
    }
}
