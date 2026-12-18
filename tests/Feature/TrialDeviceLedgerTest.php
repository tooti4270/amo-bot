<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\DTO\DeviceClaim;
use App\Modules\Subscriptions\Enums\TestRefusal;
use App\Modules\Subscriptions\Enums\TrialDeviceStatus;
use App\Modules\Subscriptions\Exceptions\TestAccountRefusedException;
use App\Modules\Subscriptions\Models\TestAccount;
use App\Modules\Subscriptions\Models\TrialDevice;
use App\Modules\Subscriptions\Models\TrialDeviceAttempt;
use App\Modules\Subscriptions\Services\TestAccounts;
use App\Modules\Subscriptions\Services\TrialDeviceLedger;
use App\Modules\Subscriptions\Tasks\CleanupServicesTask;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * The trial device ledger: one free test a phone for good — a fresh account on the same phone, another shop, a deleted
 * account, none gives it another, and the try is recorded —, two taps on one phone taking one test, a panel failure
 * spending no phone, an admin's test spending none either, `test_device_required` refusing a channel with no device,
 * an operator's exception letting one more through, and a dead process's claim given back by the clean-up. The device
 * id itself is kept nowhere: only its HMAC.
 */
final class TrialDeviceLedgerTest extends DatabaseTestCase
{
    private Server $server;
    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->server = $this->sellingServer('آلمان', ['test_enabled' => true]);
        $this->ali = $this->customer(['username' => 'ali']);
        $this->testsOn();
    }

    public function testASecondTestOnTheSamePhoneIsRefusedWhateverAccountAsks(): void
    {
        $phone = new DeviceClaim('device-aaa', 'Pixel 8', 'play_integrity');
        $this->tests()->issue($this->ali, $this->server->id, $phone);

        $row = TrialDevice::query()->sole();
        self::assertSame(TrialDeviceStatus::Issued, $row->status);
        self::assertSame([$this->ali->id, TestAccount::query()->sole()->id], [$row->user_id, $row->test_account_id]);
        self::assertSame(['play_integrity', 'Pixel 8'], [$row->attestation, $row->device_model]);
        self::assertNotNull($row->issued_at);
        self::assertSame($this->ledger()->hashOf('device-aaa'), $row->device_hash);
        self::assertSame(64, strlen($row->device_hash));
        self::assertStringNotContainsString('device-aaa', (string) json_encode($row->getAttributes()), 'the raw id is kept nowhere');

        // A fresh account on the same phone: the quota is theirs, the phone is spent.
        $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
        $refused = $this->refused(fn() => $this->tests()->issue($reza, $this->server->id, new DeviceClaim('device-aaa')));
        self::assertSame(TestRefusal::DeviceUsed, $refused->reason);
        self::assertSame('این گوشی قبلاً تست رایگان گرفته است.', $refused->getMessage());
        self::assertSame(1, TestAccount::query()->count(), 'nothing made for the second account');
        self::assertCount(1, FakeProvider::$created);

        $attempt = TrialDeviceAttempt::query()->sole();
        self::assertSame([$row->device_hash, $reza->id, CurrentBot::id(), 'device_used'], [$attempt->device_hash, $attempt->user_id, $attempt->bot_id, $attempt->reason]);
        self::assertNotNull($attempt->created_at);

        // Another phone is another test, for the same fresh account.
        $this->tests()->issue($reza, $this->server->id, new DeviceClaim('device-bbb'));
        self::assertSame(2, TrialDevice::query()->count());
    }

    public function testTheLedgerIsTheInstallationsNotAShops(): void
    {
        $this->tests()->issue($this->ali, $this->server->id, new DeviceClaim('device-aaa'));

        $bot = $this->agentBot(traffic: 10);
        CurrentBot::run($bot, function () use ($bot): void {
            $this->testsOn();
            $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);

            $refused = $this->refused(fn() => $this->tests()->issue($reza, $this->server->id, new DeviceClaim('device-aaa')));
            self::assertSame(TestRefusal::DeviceUsed, $refused->reason, 'a reseller\'s shop gives the same phone no second test');
            self::assertSame($bot->id, TrialDeviceAttempt::query()->sole()->bot_id, 'the try recorded where it was tried');
            self::assertSame(0, TestAccount::query()->count(), 'none in this shop');
        });
        self::assertSame(1, TrialDevice::query()->count());
    }

    public function testOfTwoTapsOnOnePhoneOneTakesTheTest(): void
    {
        $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
        $second = null;
        $this->whileListening('eloquent.created: ' . TestAccount::class, function () use (&$second, $reza): void {
            if ($second === null) {
                $second = $this->refused(fn() => $this->tests()->issue($reza, $this->server->id, new DeviceClaim('device-aaa')));
            }
        }, fn() => $this->tests()->issue($this->ali, $this->server->id, new DeviceClaim('device-aaa')));

        self::assertSame(TestRefusal::DeviceUsed, $second?->reason);
        self::assertCount(1, FakeProvider::$created);
        self::assertSame(1, TestAccount::query()->count());
        self::assertSame(TrialDeviceStatus::Issued, TrialDevice::query()->sole()->status);
        self::assertSame(1, TrialDeviceAttempt::query()->count());
    }

    public function testAPanelFailureSpendsNoPhone(): void
    {
        FakeProvider::$unreachable = true;
        try {
            $this->tests()->issue($this->ali, $this->server->id, new DeviceClaim('device-aaa'));
            self::fail('the panel failed');
        } catch (ProviderException) {
        }
        self::assertSame([0, 0], [TestAccount::query()->count(), TrialDevice::query()->count()], 'the claim and the phone both given back');

        FakeProvider::$unreachable = false;
        $this->server->forceFill(['last_error' => null])->save();
        $this->tests()->issue($this->ali, $this->server->id, new DeviceClaim('device-aaa'));
        self::assertSame(TrialDeviceStatus::Issued, TrialDevice::query()->sole()->status, 'the phone could still take its test');
    }

    public function testAnAdminsTestSpendsNoPhone(): void
    {
        $boss = $this->admin(['telegram_id' => 7010, 'username' => 'boss']);
        $this->tests()->issue($boss, $this->server->id, new DeviceClaim('device-aaa'));
        $this->tests()->issue($boss, $this->server->id, new DeviceClaim('device-aaa'));
        self::assertSame(0, TrialDevice::query()->count(), 'no ledger row for an admin');

        $this->tests()->issue($this->ali, $this->server->id, new DeviceClaim('device-aaa'));
        self::assertSame(1, TrialDevice::query()->count(), 'the phone was still the customer\'s to spend');
    }

    public function testADeviceIsRequiredOnlyWhileTheShopSaysSo(): void
    {
        // Off by default: no device, a test as ever, and no ledger row.
        $this->tests()->issue($this->ali, $this->server->id);
        self::assertSame(0, TrialDevice::query()->count());

        $this->testsOn(['test_device_required' => true]);
        $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
        self::assertSame(TestRefusal::DeviceRequired, $this->refused(fn() => $this->tests()->offer($reza))->reason);
        $refused = $this->refused(fn() => $this->tests()->issue($reza, $this->server->id));
        self::assertSame([TestRefusal::DeviceRequired, 'تست رایگان فقط داخل اپ داده می‌شود.'], [$refused->reason, $refused->getMessage()]);
        self::assertSame(0, TrialDeviceAttempt::query()->count(), 'no device, no attempt to record');

        $this->tests()->issue($reza, $this->server->id, new DeviceClaim('device-aaa'));
        self::assertSame(1, TrialDevice::query()->count(), 'with a device, the test is given');

        // An admin is held to the switch alone, device or none.
        $boss = $this->admin(['telegram_id' => 7010, 'username' => 'boss']);
        $this->tests()->issue($boss, $this->server->id);
    }

    public function testAnOperatorsExceptionLetsOneMoreTestThrough(): void
    {
        $this->tests()->issue($this->ali, $this->server->id, new DeviceClaim('device-aaa'));
        $row = TrialDevice::query()->sole();

        try {
            $this->ledger()->allowAgain($row, 'root', '  ');
            self::fail('an exception without a reason');
        } catch (ValidationException) {
        }

        $excepted = $this->ledger()->allowAgain($row, 'root', 'گوشی دست دوم خریده');
        self::assertSame([TrialDeviceStatus::Exception, 'root', 'گوشی دست دوم خریده'], [$excepted->status, $excepted->exception_by, $excepted->exception_reason]);
        self::assertNotNull($excepted->exception_at);

        try {
            $this->ledger()->allowAgain($excepted, 'root', 'دوباره');
            self::fail('a waiting exception excepted again');
        } catch (ValidationException) {
        }

        $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
        $this->tests()->issue($reza, $this->server->id, new DeviceClaim('device-aaa'));
        $row->refresh();
        self::assertSame([TrialDeviceStatus::Issued, $reza->id, 'root'], [$row->status, $row->user_id, $row->exception_by], 'one more, and who allowed it kept');
        self::assertSame(1, TrialDevice::query()->count(), 'the same row, taken up again');

        $sara = $this->customer(['telegram_id' => 7004, 'username' => 'sara']);
        self::assertSame(TestRefusal::DeviceUsed, $this->refused(fn() => $this->tests()->issue($sara, $this->server->id, new DeviceClaim('device-aaa')))->reason, 'the exception was one test, not a pardon');
    }

    public function testDeletingTheAccountKeepsThePhoneSpent(): void
    {
        $this->tests()->issue($this->ali, $this->server->id, new DeviceClaim('device-aaa'));
        $this->ali->delete();

        $row = TrialDevice::query()->sole();
        self::assertSame([null, null, TrialDeviceStatus::Issued], [$row->user_id, $row->test_account_id, $row->status], 'the hash stays');

        $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
        self::assertSame(TestRefusal::DeviceUsed, $this->refused(fn() => $this->tests()->issue($reza, $this->server->id, new DeviceClaim('device-aaa')))->reason);
    }

    public function testADeadProcesssDeviceClaimIsGivenBackAndAnIssuedOneNever(): void
    {
        $this->tests()->issue($this->ali, $this->server->id, new DeviceClaim('device-issued'));
        $stale = TrialDevice::query()->create([
            'device_hash' => $this->ledger()->hashOf('device-stale'), 'bot_id' => CurrentBot::id(), 'user_id' => $this->ali->id,
            'status' => TrialDeviceStatus::Claimed, 'claimed_at' => now()->subMinutes(31),
        ]);
        $fresh = TrialDevice::query()->create([
            'device_hash' => $this->ledger()->hashOf('device-fresh'), 'bot_id' => CurrentBot::id(), 'user_id' => $this->ali->id,
            'status' => TrialDeviceStatus::Claimed, 'claimed_at' => now()->subMinutes(29),
        ]);
        // A claim whose test was issued is spent however old the claim is.
        $given = TestAccount::query()->sole();
        $spent = TrialDevice::query()->create([
            'device_hash' => $this->ledger()->hashOf('device-spent'), 'bot_id' => CurrentBot::id(), 'user_id' => $this->ali->id,
            'test_account_id' => $given->id, 'status' => TrialDeviceStatus::Claimed, 'claimed_at' => now()->subDay(),
        ]);

        $this->service(CleanupServicesTask::class)->run();

        self::assertFalse(TrialDevice::query()->whereKey($stale->id)->exists(), 'given back');
        self::assertTrue(TrialDevice::query()->whereKey($fresh->id)->exists(), 'maybe still being made');
        self::assertTrue(TrialDevice::query()->whereKey($spent->id)->exists(), 'its test was issued');
        self::assertSame(TrialDeviceStatus::Issued, TrialDevice::query()->where('device_hash', $this->ledger()->hashOf('device-issued'))->sole()->status);
    }

    public function testTheHashIsTheSameForTheSamePhoneAndAnotherForAnother(): void
    {
        self::assertSame($this->ledger()->hashOf('device-aaa'), $this->ledger()->hashOf(' device-aaa '));
        self::assertNotSame($this->ledger()->hashOf('device-aaa'), $this->ledger()->hashOf('device-bbb'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->ledger()->hashOf('device-aaa'));
    }

    /**
     * The shop's test accounts switched on: one test a customer for good, no device required — `$overrides` on top.
     *
     * @param array<string, mixed> $overrides
     */
    private function testsOn(array $overrides = []): void
    {
        $this->botSettings('test_accounts', $overrides + [
            'test_enabled' => true,
            'test_per_user' => 1,
            'test_period_days' => 0,
            'test_daily_limit' => 0,
            'test_newcomers_only' => false,
            'test_device_required' => false,
            'test_cleanup' => true,
            'test_cleanup_hours' => 24,
            'test_unused_days' => 7,
        ]);
    }

    /** @param \Closure(): mixed $work */
    private function refused(\Closure $work): TestAccountRefusedException
    {
        try {
            $work();
        } catch (TestAccountRefusedException $e) {
            return $e;
        }

        self::fail('refused');
    }

    private function tests(): TestAccounts
    {
        return $this->service(TestAccounts::class);
    }

    private function ledger(): TrialDeviceLedger
    {
        return $this->service(TrialDeviceLedger::class);
    }
}
