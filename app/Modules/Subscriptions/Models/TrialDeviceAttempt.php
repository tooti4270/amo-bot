<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A free test a spent phone was refused (`trial_device_attempts`, Services\TrialDeviceLedger): kept apart from the
 * ledger, which holds one row a device — who tried, in which shop, and why (`device_used`). No shop scope, as the
 * ledger has none: `bot_id` only says where they tried.
 *
 * @property int $id
 * @property string $device_hash The HMAC of the device's id, as the ledger keeps it
 * @property int $bot_id The shop they tried in
 * @property int|null $user_id
 * @property string $reason A TestRefusal's value
 * @property Carbon|null $created_at
 * @property-read User|null $user
 */
class TrialDeviceAttempt extends Model
{
    protected $table = 'trial_device_attempts';

    public const UPDATED_AT = null;

    protected $fillable = ['device_hash', 'bot_id', 'user_id', 'reason'];

    /** @var array<string, string> */
    protected $casts = [
        'bot_id' => 'integer',
        'user_id' => 'integer',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
