<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\DTO;

/**
 * The phone a free test is asked for (Services\TestAccounts::issue(), Services\TrialDeviceLedger): its raw device id —
 * hashed before it is kept, never stored as it came —, its model for support, and what the channel that brought it
 * reported of its attestation check (`play_integrity`, `app_attest`, `none`, `failed`). AmoBot verifies no attestation
 * itself: a channel that asserts one must have checked it (the app's Play Integrity / App Attest) before it says so.
 * A channel with no device at all — the bot, the website — passes no claim.
 */
final class DeviceClaim
{
    /** What an attestation check may be reported as; anything else is reported as none. */
    public const ATTESTATIONS = ['play_integrity', 'app_attest', 'none', 'failed'];

    public readonly string $deviceId;
    public readonly ?string $deviceModel;
    public readonly string $attestation;

    /** @throws \InvalidArgumentException on a blank device id: no device is no claim, not an empty one */
    public function __construct(string $deviceId, ?string $deviceModel = null, ?string $attestation = null)
    {
        $this->deviceId = trim($deviceId);
        if ($this->deviceId === '') {
            throw new \InvalidArgumentException('A device claim needs the device\'s id.');
        }
        $model = $deviceModel === null ? '' : trim($deviceModel);
        $this->deviceModel = $model === '' ? null : mb_substr($model, 0, 128);
        $this->attestation = in_array($attestation, self::ATTESTATIONS, true) ? $attestation : 'none';
    }
}
