<?php

declare(strict_types=1);

namespace Tests\Unit\Subscriptions;

use App\Modules\Subscriptions\DTO\DeviceClaim;
use PHPUnit\Framework\TestCase;

/** The phone a free test is asked for, as a channel brings it: trimmed, its model kept short, its attestation a known word or none. */
final class DeviceClaimTest extends TestCase
{
    public function testItKeepsWhatTheChannelBrought(): void
    {
        $claim = new DeviceClaim('  device-aaa  ', '  Pixel 8  ', 'app_attest');

        self::assertSame(['device-aaa', 'Pixel 8', 'app_attest'], [$claim->deviceId, $claim->deviceModel, $claim->attestation]);
    }

    public function testNoModelAndAnUnknownAttestationAreNone(): void
    {
        $claim = new DeviceClaim('device-aaa', '   ', 'trust-me');

        self::assertSame([null, 'none'], [$claim->deviceModel, $claim->attestation]);
        self::assertSame('none', (new DeviceClaim('device-aaa'))->attestation);
    }

    public function testALongModelIsCutToWhatTheLedgerHolds(): void
    {
        self::assertSame(128, mb_strlen((string) (new DeviceClaim('device-aaa', str_repeat('x', 200)))->deviceModel));
    }

    public function testABlankDeviceIdIsNoClaim(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DeviceClaim('   ');
    }
}
