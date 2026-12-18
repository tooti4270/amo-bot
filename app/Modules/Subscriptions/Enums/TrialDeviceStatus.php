<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Enums;

/**
 * Where a phone stands in the trial device ledger (Models\TrialDevice): claimed while its test is being made, issued
 * once it was given — spent for good —, or exception while an operator's allowance of one more test waits to be taken.
 * A try a spent phone was refused is no status here: it is a row of `trial_device_attempts`.
 */
enum TrialDeviceStatus: string
{
    case Claimed = 'claimed';
    case Issued = 'issued';
    case Exception = 'exception';
}
