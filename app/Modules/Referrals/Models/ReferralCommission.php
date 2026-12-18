<?php

declare(strict_types=1);

namespace App\Modules\Referrals\Models;

use App\Modules\Bots\Models\Concerns\BelongsToBot;
use App\Modules\Payments\Models\Payment;
use App\Modules\Referrals\Enums\CommissionStatus;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What one payment earned the customer's referrer (ReferralService::reward()), one row per payment. `referrer_id` is
 * kept as it was when earned: a later account merge may change the customer's referrer, but earnings stay put. Its
 * `status` (CommissionStatus) says whether the money is in the referrer's wallet yet: `pending` until `available_at`
 * while a settlement period is set, then `released` (at `released_at`) by the settlement task, or at once with no
 * period; a refund that takes it back leaves the row `reversed` for the record, counted in no earnings figure. Rows
 * from before the settlement period are `released` with no dates. `pending_notified_at` is claimed by the «در انتظار»
 * message, `notified_at` by the one that says the money landed.
 *
 * @property int $id
 * @property int $payment_id
 * @property int $referrer_id Whose wallet it was credited to
 * @property int $rate The commission percent then in force
 * @property string $commission What the referrer's wallet got, or will get while pending
 * @property CommissionStatus $status
 * @property Carbon|null $available_at When a pending commission may be released (its payment's time plus the settlement period)
 * @property Carbon|null $released_at When it reached the referrer's wallet; null while pending, and on rows from before the period
 * @property Carbon|null $pending_notified_at When the referrer was told it is waiting (claimed by the one message)
 * @property Carbon|null $notified_at When the referrer was told it landed (claimed by the one message)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Payment $payment
 * @property-read User $referrer
 */
class ReferralCommission extends Model
{
    use BelongsToBot;

    /** What withPayer() calls the customer who paid. */
    public const PAYER = 'payers';

    protected $table = 'referral_commissions';

    protected $fillable = ['payment_id', 'referrer_id', 'rate', 'commission', 'status', 'available_at', 'released_at', 'pending_notified_at', 'notified_at'];

    /** @var array<string, string> */
    protected $casts = [
        'referrer_id' => 'integer',
        'rate' => 'integer',
        'commission' => 'decimal:2',
        'status' => CommissionStatus::class,
        'available_at' => 'datetime',
        'released_at' => 'datetime',
        'pending_notified_at' => 'datetime',
        'notified_at' => 'datetime',
    ];

    /**
     * Commissions joined with the customer who paid each, as `payers` (PAYER).
     *
     * @return Builder<static>
     */
    public static function withPayer(): Builder
    {
        return static::query()
            ->join('payments', 'payments.id', '=', 'referral_commissions.payment_id')
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->join('users as ' . self::PAYER, self::PAYER . '.id', '=', 'orders.user_id');
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }
}
