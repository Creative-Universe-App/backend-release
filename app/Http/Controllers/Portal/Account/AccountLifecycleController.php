<?php

namespace App\Http\Controllers\Portal\Account;

use App\Services\Portal\AccountAccessStatus;
use App\Services\Portal\AccountLifecycleChanges;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use App\Services\Portal\PortalSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class AccountLifecycleController
{
    public function __construct(private PortalSession $sessions, private PortalAccountAccess $access, private AccountLifecycleChanges $lifecycle) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->access->manageableAccounts($this->sessions->currentActor($request), fn () => $request->validate([
            'q' => ['sometimes', 'required', 'string', 'max:150'],
            'role' => ['sometimes', 'required', Rule::in([PortalRole::Member->value, ...CreativeRoleGroups::CREATIVE_LEADERS, ...CreativeRoleGroups::CREATIVE_AGENTS])],
            'department_code' => ['sometimes', 'required', 'string', 'max:50'],
            'access_status' => ['sometimes', 'required', Rule::in([AccountAccessStatus::Active->value, AccountAccessStatus::Suspended->value, AccountAccessStatus::Resigned->value])],
        ])))
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $account): JsonResponse
    {
        return response()->json($this->access->managedProfile($this->sessions->currentActor($request), $account))
            ->header('Cache-Control', 'private, no-store');
    }

    public function history(Request $request, int $account): JsonResponse
    {
        return response()->json($this->access->managedHistory($this->sessions->currentActor($request), $account))
            ->header('Cache-Control', 'private, no-store');
    }

    public function suspend(Request $request, int $account): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->lifecycle->suspendManaged($actor, $account, fn () => $request->validate(['reason' => ['required', 'string', 'max:1000'], 'end_date' => ['sometimes', 'required', 'date_format:Y-m-d']])));

        return response()->noContent();
    }

    public function resume(Request $request, int $account): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->lifecycle->resumeManaged($actor, $account));

        return response()->noContent();
    }

    public function resign(Request $request, int $account): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->lifecycle->resignManaged($actor, $account));

        return response()->noContent();
    }

    public function reactivate(Request $request, int $account): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->lifecycle->reactivateManaged($actor, $account, fn () => $request->validate([
            'department_code' => ['required', 'string', 'max:50'],
            'role' => ['required', Rule::in([PortalRole::Member->value, ...CreativeRoleGroups::CREATIVE_LEADERS, ...CreativeRoleGroups::CREATIVE_AGENTS])],
        ])));

        return response()->noContent();
    }

    public function transfer(Request $request, int $account): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->lifecycle->transferManaged($actor, $account, $request->input('department_code') === 'creative', fn () => $request->validate([
            'department_code' => ['required', 'string', 'max:50'],
            'role' => ['required_if:department_code,creative', Rule::in([PortalRole::Member->value, ...CreativeRoleGroups::CREATIVE_LEADERS, ...CreativeRoleGroups::CREATIVE_AGENTS])],
            'reason' => ['required', 'string', 'max:1000'],
        ])));

        return response()->noContent();
    }

    public function transferOwn(Request $request): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->lifecycle->transferAsMember($actor, fn () => $request->validate(['department_code' => ['required', 'string', 'max:50']])));

        return response()->noContent();
    }

    public function assessmentHrd(Request $request, int $account): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->lifecycle->assessmentHrd($actor, $account, function () use ($request): bool {
            $request->validate(['granted' => ['required', 'boolean']]);

            return $request->boolean('granted');
        }));

        return response()->noContent();
    }

    public function correctMemberName(Request $request, int $account): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->lifecycle->correctMemberName($actor, $account, fn () => $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'reason' => ['required', 'string', 'max:1000'],
        ])));

        return response()->noContent();
    }

    public function revokeSessions(Request $request, int $account): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->lifecycle->revokeSessions($actor, $account, fn () => $request->validate(['reason' => ['required', 'string', 'max:1000']])));

        return response()->noContent();
    }
}
