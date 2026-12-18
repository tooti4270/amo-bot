<?php

declare(strict_types=1);

namespace App\Modules\Admin\Api;

use App\Core\Exceptions\ValidationException;
use App\Core\Http\ApiController;
use App\Modules\Auth\Principal;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\TrialDevice;
use App\Modules\Subscriptions\Services\TestAccountDirectory;
use App\Modules\Subscriptions\Services\TestServers;
use App\Modules\Subscriptions\Services\TrialDeviceLedger;
use App\Support\Input;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Free test accounts («اکانت تست»): the tests a shop gave and every server's test terms (both panels), a server's own
 * terms — the installation's, so the owner's alone —, and an operator's exception in the trial device ledger, the
 * owner's alone too: the ledger is the installation's, and an agent excepting a phone another shop spent is not theirs
 * to give.
 */
final class TestAccountsController extends ApiController
{
    public function __construct(
        private readonly TestAccountDirectory $tests,
        private readonly TestServers $servers,
        private readonly TrialDeviceLedger $devices,
    ) {}

    /** GET /tests — ?status=&user=&search=&page= */
    public function index(Request $request, Response $response): Response
    {
        return $this->json($response, $this->tests->search($this->pageRequest($request))->toArray('tests'));
    }

    /** GET /tests/servers — every server's test terms, and whether it would give a test in this shop now. */
    public function servers(Request $request, Response $response): Response
    {
        return $this->json($response, ['servers' => $this->tests->servers()]);
    }

    /**
     * GET /servers/{id}/test-account (the owner's)
     *
     * @param array<string, string> $args
     */
    public function show(Request $request, Response $response, array $args): Response
    {
        return $this->json($response, ['test_account' => TestServers::present($this->load(Server::class, $args))]);
    }

    /**
     * PUT /servers/{id}/test-account (the owner's) — {test_enabled, test_traffic_mb, test_duration_hours, test_on_hold}
     *
     * @param array<string, string> $args
     */
    public function update(Request $request, Response $response, array $args): Response
    {
        $server = $this->servers->update($this->load(Server::class, $args), $this->input($request));

        return $this->json($response, ['test_account' => TestServers::present($server)]);
    }

    /**
     * POST /tests/devices/{id}/exception (the owner's) — {reason}: a spent phone may take one more free test, with who
     * allowed it and why kept on its ledger row (TrialDeviceLedger::allowAgain()).
     *
     * @param array<string, string> $args
     * @throws ValidationException 422 on `reason`: none given; on `status`: the phone's test was not issued
     */
    public function exceptDevice(Request $request, Response $response, array $args): Response
    {
        $device = $this->load(TrialDevice::class, $args);
        $excepted = $this->devices->allowAgain($device, Principal::of($request)->name, Input::note($this->input($request), 'reason', 500) ?? '');

        return $this->json($response, ['device' => [
            'id' => $excepted->id,
            'status' => $excepted->status->value,
            'exception_by' => $excepted->exception_by,
            'exception_reason' => $excepted->exception_reason,
            'exception_at' => $excepted->exception_at?->toIso8601String(),
        ]]);
    }
}
