<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Models;

use App\Modules\Subscriptions\Enums\TrialDeviceStatus;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A phone in the trial device ledger (`trial_device_ledger`, Services\TrialDeviceLedger): one free test a device, for
 * good, across the whole installation — `device_hash` is unique and is the HMAC of the device's id, never the id
 * itself. No shop scope (BelongsToBot) on purpose: `bot_id` only says which shop gave the test, and a scope would hide
 * another shop's row from the claim that must be refused by it. `user_id` is who took the test, null once that account
 * is deleted — the hash stays.
 *
 * @property int $id
 * @property string $device_hash
 * @property int $bot_id The shop that gave (or is giving) the test
 * @property int|null $user_id
 * @property int|null $test_account_id The test it was given
 * @property TrialDeviceStatus $status
 * @property string|null $attestation What the channel reported of its check: play_integrity, app_attest, none, failed
 * @property string|null $device_model For support alone
 * @property Carbon|null $claimed_at
 * @property Carbon|null $issued_at
 * @property string|null $exception_by Who allowed one more test, as a panel names them
 * @property string|null $exception_reason
 * @property Carbon|null $exception_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 * @property-read TestAccount|null $testAccount
 */
class TrialDevice extends Model
{
    protected $table = 'trial_device_ledger';

    protected $fillable = [
        'device_hash', 'bot_id', 'user_id', 'test_account_id', 'status', 'attestation', 'device_model',
        'claimed_at', 'issued_at', 'exception_by', 'exception_reason', 'exception_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'bot_id' => 'integer',
        'user_id' => 'integer',
        'test_account_id' => 'integer',
        'status' => TrialDeviceStatus::class,
        'claimed_at' => 'datetime',
        'issued_at' => 'datetime',
        'exception_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<TestAccount, $this> */
    public function testAccount(): BelongsTo
    {
        return $this->belongsTo(TestAccount::class);
    }
}
