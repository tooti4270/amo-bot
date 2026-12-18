<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Modules\Agency\Exceptions\TrafficShortException;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Subscriptions\DTO\DeviceClaim;
use App\Modules\Subscriptions\DTO\TestTerms;
use App\Modules\Subscriptions\Enums\TestRefusal;
use App\Modules\Subscriptions\Exceptions\TestAccountRefusedException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\TestAccount;
use App\Modules\Subscriptions\Models\TrialDevice;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Users\Models\User;
use App\Support\LocalTime;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Free test accounts («اکانت تست»): which servers a customer may take one on now (offer()) and taking one (issue()).
 *
 * The quota: test accounts switched on; newcomers only, if the shop says so (a purchase with a price —
 * Order::paidPurchases() — makes a buyer); at most perUser() tests a customer, for good or within periodDays(); at most
 * dailyLimit() a day of the shop's clock (an admin's tests count there too). A bot admin is held to none but the switch.
 * A test is judged under a lock — the shop's bot row while there is a cap a day, else the customer's row — and claimed
 * with a `test_accounts` row before the panel is asked, so two taps at once never take more than the quota; one that
 * fails gives its claim back. What a test gets is its server's terms (TestServers), and in an agent's shop its traffic
 * comes out of the agent's pool as it is made. An agent's shop whose selling is suspended (Bot::sellsNow(), read
 * afresh) gives none.
 *
 * A channel that brings a device (the app) is held to the trial device ledger first (TrialDeviceLedger): one test a
 * phone for good, across every shop and account, claimed in the same locked transaction and spent once the test is
 * given — a failure gives the phone back, as it gives the quota back. A channel with no device (the bot, the website)
 * gives a test only while the shop does not require one (`test_device_required`). An admin's test never spends a
 * phone: no ledger row is written for it, device brought or not.
 */
final class TestAccounts
{
    public function __construct(
        private readonly TestAccountSettings $settings,
        private readonly TrialDeviceLedger $devices,
        private readonly TestServers $servers,
        private readonly ProvisioningService $provisioning,
        private readonly TrafficPool $pool,
        private readonly ShopReports $reports,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * The servers the customer may take a test on now, in the servers' order, each with its terms.
     *
     * @return list<array{server: Server, terms: TestTerms, inbounds: Collection<int, ServerInbound>}>
     * @throws TestAccountRefusedException
     */
    public function offer(User $user, ?DeviceClaim $device = null): array
    {
        $this->admit($user, $device);

        return $this->servers->choices() ?: throw TestAccountRefusedException::because(TestRefusal::NoServer);
    }

    /**
     * Take a test on the server for the customer: the quota judged again and claimed under the lock — with the phone,
     * where the channel brought one (TrialDeviceLedger::claim()) —, then the client made on the panel, and the service,
     * the claim issued, the phone spent, — in an agent's shop — the traffic drawn from the agent's pool and the report
     * group's word of it (ShopReports::testTaken()) written in one transaction. A failure gives the claim and the phone
     * back (the client is taken back off the panel) and is thrown as it came; an agent's pool short at that moment is a
     * refusal. A spent phone is refused before anything is made, and the try is recorded
     * (TrialDeviceLedger::refusedAttempt()).
     *
     * @throws TestAccountRefusedException before anything was made
     * @throws \Throwable what the panel or the provisioning threw (ProviderException, NoServerAvailableException …)
     */
    public function issue(User $user, int $serverId, ?DeviceClaim $device = null): Subscription
    {
        try {
            $this->admit($user, $device);
            ['server' => $server, 'terms' => $terms, 'inbounds' => $inbounds] = $this->servers->choice($serverId)
                ?? throw TestAccountRefusedException::because(TestRefusal::NoServer);
            [$claim, $phone] = $this->claim($user, $server, $terms, $device);
        } catch (TestAccountRefusedException $e) {
            if ($device !== null && $e->reason === TestRefusal::DeviceUsed && !$user->isAdmin()) {
                $this->devices->refusedAttempt($user, $device);
            }

            throw $e;
        }
        $shop = CurrentBot::get();

        try {
            return $this->provisioning->provisionTest($user, $server, $inbounds, $terms, function (Subscription $subscription) use ($claim, $phone, $shop, $terms): void {
                if (!$shop->isMain()) {
                    $this->pool->drawTest($shop, $terms->bytes, $subscription->remote_name);
                }
                $claim->forceFill(['subscription_id' => $subscription->id, 'issued_at' => now()])->save();
                if ($phone !== null) {
                    $this->devices->issued($phone);
                }
                $this->reports->testTaken($subscription);
            });
        } catch (\Throwable $e) {
            // The claim given back only while it was never issued; the phone with it, and only then — a test that was
            // given spends both, whatever failed after it.
            if ($claim->newQuery()->whereKey($claim->id)->whereNull('issued_at')->delete() > 0 && $phone !== null) {
                $this->devices->release($phone);
            }

            throw $e instanceof TrafficShortException ? TestAccountRefusedException::because(TestRefusal::NoServer) : $e;
        }
    }

    /**
     * Claim a test under the lock, its quota judged again there: the phone first (an admin's test claims no phone, so
     * it never spends a customer's), then the `test_accounts` row it is for.
     *
     * @return array{TestAccount, TrialDevice|null}
     * @throws TestAccountRefusedException
     */
    private function claim(User $user, Server $server, TestTerms $terms, ?DeviceClaim $device): array
    {
        return $this->db->transaction(function () use ($user, $server, $terms, $device): array {
            // One judge at a time: every test of the shop while it caps a day, else the customer's own.
            if ($this->settings->dailyLimit() > 0) {
                $this->db->table('bots')->where('id', CurrentBot::get()->id)->lockForUpdate()->value('id');
            } else {
                $this->db->table('users')->where('id', $user->id)->lockForUpdate()->value('id');
            }
            $this->admit($user, $device);

            $phone = $device !== null && !$user->isAdmin() ? $this->devices->claim($user, $device) : null;
            $claim = TestAccount::query()->create([
                'user_id' => $user->id,
                'server_id' => $server->id,
                'traffic_bytes' => $terms->bytes,
                'duration_hours' => $terms->hours,
                'on_hold' => $terms->onHold,
            ]);
            if ($phone !== null) {
                $this->devices->attach($phone, $claim);
            }

            return [$claim, $phone];
        });
    }

    /**
     * Whether the customer may take a test now: the switch, the phone (the first defence: a spent one, or none where
     * the shop requires one), and the quota. An admin is held to the switch alone.
     *
     * @throws TestAccountRefusedException
     */
    private function admit(User $user, ?DeviceClaim $device = null): void
    {
        if (!$this->settings->enabled()) {
            throw TestAccountRefusedException::because(TestRefusal::Off);
        }
        // An agent's shop whose selling is suspended gives no test either — not even to its admins —, as the database has
        // it now (Bot::sellsNow()): the bot's poller keeps its copy of the shop a while.
        if (!CurrentBot::get()->sellsNow()) {
            throw TestAccountRefusedException::because(TestRefusal::Suspended);
        }
        if ($user->isAdmin()) {
            return;
        }
        if ($device === null) {
            if ($this->settings->deviceRequired()) {
                throw TestAccountRefusedException::because(TestRefusal::DeviceRequired);
            }
        } elseif ($this->devices->spent($device)) {
            throw TestAccountRefusedException::because(TestRefusal::DeviceUsed);
        }
        // A paid service had here, or one bought in the bot the shop came from (an import said so).
        if ($this->settings->newcomersOnly() && ($user->boughtElsewhere() || Order::paidPurchases()->where('user_id', $user->id)->exists())) {
            throw TestAccountRefusedException::because(TestRefusal::NewcomersOnly);
        }

        $days = $this->settings->periodDays();
        $theirs = TestAccount::query()->where('user_id', $user->id)
            ->when($days > 0, static fn(Builder $tests) => $tests->where('created_at', '>', now()->subDays($days)));
        $taken = (clone $theirs)->count();
        $allowed = $this->settings->perUser();
        if ($taken >= $allowed) {
            // Free again once enough of them leave the window: the one that leaves last, a window after it was taken.
            $leaves = $days > 0 ? $theirs->orderBy('created_at')->orderBy('id')->skip($taken - $allowed)->value('created_at') : null;

            throw TestAccountRefusedException::used($leaves instanceof Carbon ? $leaves->copy()->addDays($days) : null);
        }

        $cap = $this->settings->dailyLimit();
        if ($cap > 0 && TestAccount::query()->where('created_at', '>=', LocalTime::midnight())->count() >= $cap) {
            throw TestAccountRefusedException::because(TestRefusal::DailyLimit);
        }
    }
}
