<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Exceptions\ValidationException;
use App\Core\Security\Encrypter;
use App\Modules\Bots\CurrentBot;
use App\Modules\Subscriptions\DTO\DeviceClaim;
use App\Modules\Subscriptions\Enums\TestRefusal;
use App\Modules\Subscriptions\Enums\TrialDeviceStatus;
use App\Modules\Subscriptions\Exceptions\TestAccountRefusedException;
use App\Modules\Subscriptions\Models\TestAccount;
use App\Modules\Subscriptions\Models\TrialDevice;
use App\Modules\Subscriptions\Models\TrialDeviceAttempt;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * The trial device ledger: one free test a phone, for good, across the whole installation — a second shop, a fresh
 * account on the same phone, a deleted account: none gives the phone another (TestAccounts::issue() claims here inside
 * its locked transaction, before the panel is asked; the customer's own quota stays the second defence). Only a
 * channel that brings a device can be held to it — the app; the bot and the website bring none, and whether they may
 * give a test at all then is the shop's `test_device_required` (TestAccountSettings).
 *
 * The device's id is kept only as its HMAC-SHA256 under a key derived from APP_KEY for this purpose alone
 * (Encrypter::mac()): the database alone does not give the id away, and the raw id is written nowhere. A claim whose
 * test was not made is given back (release(), releaseStale()) so a panel failure never spends a phone; an issued one
 * is spent, and only an operator's exception (allowAgain()) lets the phone take one more. A refused try is recorded
 * apart (`trial_device_attempts`), the ledger holding one row a device.
 */
final class TrialDeviceLedger
{
    /** The HKDF label of the device hash's key, derived from APP_KEY (Encrypter::mac()). */
    private const PURPOSE = 'amobot-trial-device';

    public function __construct(
        private readonly Encrypter $encrypter,
        private readonly LoggerInterface $logger,
    ) {}

    /** What the ledger keeps of a device's id: its HMAC-SHA256, 64 hex characters. */
    public function hashOf(string $deviceId): string
    {
        return $this->encrypter->mac(trim($deviceId), self::PURPOSE);
    }

    /** Whether the phone has had its test (or is taking it now): an operator's exception waiting is not spent. */
    public function spent(DeviceClaim $device): bool
    {
        return TrialDevice::query()
            ->where('device_hash', $this->hashOf($device->deviceId))
            ->where('status', '!=', TrialDeviceStatus::Exception->value)
            ->exists();
    }

    /**
     * Claim the phone for the customer's test, in the caller's transaction: a new row claimed, or an operator's
     * exception taken up again as claimed (its who and why kept). A phone already claimed or issued — by any shop, any
     * account — is refused; so is one another claim took between the look and the insert (the hash is unique).
     *
     * @throws TestAccountRefusedException DeviceUsed
     */
    public function claim(User $user, DeviceClaim $device): TrialDevice
    {
        $hash = $this->hashOf($device->deviceId);
        $row = TrialDevice::query()->where('device_hash', $hash)->lockForUpdate()->first();
        if ($row !== null && $row->status !== TrialDeviceStatus::Exception) {
            throw TestAccountRefusedException::because(TestRefusal::DeviceUsed);
        }

        $values = [
            'bot_id' => CurrentBot::id(),
            'user_id' => $user->id,
            'test_account_id' => null,
            'status' => TrialDeviceStatus::Claimed,
            'attestation' => $device->attestation,
            'device_model' => $device->deviceModel,
            'claimed_at' => now(),
            'issued_at' => null,
        ];
        if ($row !== null) {
            $row->forceFill($values)->save();

            return $row;
        }

        try {
            return TrialDevice::query()->create(['device_hash' => $hash] + $values);
        } catch (QueryException $e) {
            // Another claim took the phone first: the unique hash is the judge the look above could not be.
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }

            throw TestAccountRefusedException::because(TestRefusal::DeviceUsed);
        }
    }

    /** The test the claim is for, once its `test_accounts` row stands (the claim came first). */
    public function attach(TrialDevice $row, TestAccount $test): void
    {
        $row->forceFill(['test_account_id' => $test->id])->save();
    }

    /** The test was given: the phone is spent. Only a claim still standing is issued; an issued row stays as it is. */
    public function issued(TrialDevice $row): void
    {
        TrialDevice::query()->whereKey($row->id)->where('status', TrialDeviceStatus::Claimed->value)
            ->update(['status' => TrialDeviceStatus::Issued->value, 'issued_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Give a claim back — its test was not made — so the phone is not spent by a failure: the row goes, or, where an
     * operator's exception had let it claim again, back to that exception, its who and why kept. An issued row is never
     * given back.
     */
    public function release(TrialDevice $row): void
    {
        $claimed = TrialDevice::query()->whereKey($row->id)->where('status', TrialDeviceStatus::Claimed->value);
        if ($row->exception_at !== null) {
            $claimed->update(['status' => TrialDeviceStatus::Exception->value, 'test_account_id' => null, 'updated_at' => now()]);
        } else {
            $claimed->delete();
        }
    }

    /**
     * A try a spent phone was refused, recorded apart from the ledger. Outside the claim's transaction (TestAccounts
     * calls it once that has rolled back), or the refusal would take the record with it. A record that cannot be
     * written is logged and no more: the customer is still refused, in the refusal's words.
     */
    public function refusedAttempt(User $user, DeviceClaim $device): void
    {
        try {
            TrialDeviceAttempt::query()->create([
                'device_hash' => $this->hashOf($device->deviceId),
                'bot_id' => CurrentBot::id(),
                'user_id' => $user->id,
                'reason' => TestRefusal::DeviceUsed->value,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('A refused trial-device attempt could not be recorded: {message}', ['message' => $e->getMessage()]);
        }
    }

    /**
     * An operator lets a spent phone take one more test, with who and why kept on its row: the next claim takes the
     * row up again. Only an issued row is excepted — a claim still being made is nobody's to except.
     *
     * @throws ValidationException 422 on `reason`: none given; on `status`: the row is not issued
     */
    public function allowAgain(TrialDevice $row, string $by, string $reason): TrialDevice
    {
        if (trim($reason) === '') {
            throw ValidationException::on('reason', 'دلیل استثنا را بنویسید.');
        }
        $excepted = TrialDevice::query()->whereKey($row->id)->where('status', TrialDeviceStatus::Issued->value)->update([
            'status' => TrialDeviceStatus::Exception->value,
            'exception_by' => mb_substr(trim($by), 0, 191),
            'exception_reason' => mb_substr(trim($reason), 0, 500),
            'exception_at' => now(),
            'updated_at' => now(),
        ]);
        if ($excepted === 0) {
            throw ValidationException::on('status', 'فقط گوشی‌ای که تستش داده شده می‌تواند یک تست دیگر بگیرد.');
        }

        return $row->refresh();
    }

    /**
     * Claims a process left when it died before its test was made, given back as release() gives one — the clean-up's
     * step (Tasks\CleanupServicesTask), across every shop at once, the ledger being the installation's. A claim whose
     * test was issued is never touched, however old: only one with no test, or a test never issued, is stale.
     *
     * @return int How many claims were given back
     */
    public function releaseStale(Carbon $before): int
    {
        $stale = TrialDevice::query()
            ->where('status', TrialDeviceStatus::Claimed->value)
            ->where('claimed_at', '<', $before)
            ->where(static function (Builder $query): void {
                $query->whereNull('test_account_id')
                    ->orWhereIn('test_account_id', TestAccount::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereNull('issued_at')->select('id'));
            });

        $excepted = (clone $stale)->whereNotNull('exception_at')
            ->update(['status' => TrialDeviceStatus::Exception->value, 'test_account_id' => null, 'updated_at' => now()]);

        return $excepted + (clone $stale)->whereNull('exception_at')->delete();
    }
}
