<?php

namespace App\Http\Controllers\Portal\Retail;

use App\Http\Responses\RetailBranchResponse;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use App\Services\Retail\RetailBranchChanges;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class RetailStoreController
{
    private const PROFILE = ['id', 'code', 'name', 'location', 'official_branch_code', 'revision'];

    public function __construct(private PortalSession $sessions, private PortalAccountAccess $accounts, private RetailBranchChanges $branches) {}

    public function index(Request $request): JsonResponse
    {
        $this->requireReader($request);
        $input = $request->validate([
            'q' => ['sometimes', 'required', 'string', 'max:250'], 'unscheduled' => ['sometimes', 'required', 'boolean'],
        ]);
        $search = $input['q'] ?? null;
        $stores = DB::table('retail_stores')->when($search !== null, fn (Builder $query) => $query->where(
            fn (Builder $fields) => $fields->whereLike('name', "%$search%")->orWhereLike('location', "%$search%")
                ->orWhere('official_code_key', $this->branches->hashNormalized($search))
        ))->when($input['unscheduled'] ?? false, fn (Builder $query) => $query->whereNotExists(
            DB::table('retail_store_openings')->whereColumn('retail_store_id', 'retail_stores.id')
                ->where('status', '!=', 'cancelled')->whereNotNull('scheduled')
        ));

        return response()->json($stores->orderBy('name')->orderBy('id')->paginate(25, self::PROFILE));
    }

    public function vendors(Request $request): JsonResponse
    {
        $this->requireReader($request, allowGrant: false);

        return response()->json(['vendors' => DB::table('retail_vendors')->orderBy('name')->get(['id', 'code', 'name'])]);
    }

    public function access(Request $request, int $account): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $account): void {
            abort_unless($current['state'] === 'completed' && $current['role'] === 'manager', 403);
            $actor = $current['user']->id;
            $input = $request->validate(['granted' => ['required', 'boolean']]);
            $target = DB::table('users')->where('id', $account)->lockForUpdate()->value('id');
            abort_if($target === null, 404);
            $grant = (bool) $input['granted'];
            $active = $this->accounts->activePermission($account, PortalAccountAccess::RETAIL_BRANDING_VIEW);
            $existing = (clone $active)->lockForUpdate()->value('id');
            if ($grant === ($existing !== null)) {
                return;
            }
            if ($grant) {
                abort_unless($this->accounts->activeAccounts()->where('users.id', $account)->exists(), 409);
                DB::table('user_permissions')->insert([
                    'user_id' => $account, 'permission' => PortalAccountAccess::RETAIL_BRANDING_VIEW,
                    'granted_by_user_id' => $actor, 'granted_at' => now(),
                ]);
            } else {
                $active->update(['ended_at' => now()]);
            }
            $this->accounts->auditAdministration($account, $actor, $grant ? 'permission_granted' : 'permission_revoked', [
                'permission' => PortalAccountAccess::RETAIL_BRANDING_VIEW, 'granted' => $grant,
            ]);
        });

        return response()->noContent();
    }

    public function show(Request $request, int $store): JsonResponse
    {
        $this->requireReader($request);
        $branch = DB::table('retail_stores')->find($store, self::PROFILE);
        abort_if($branch === null, 404);

        return response()->json($branch);
    }

    public function history(Request $request, int $store): JsonResponse
    {
        $this->requireReader($request);
        abort_unless(DB::table('retail_stores')->where('id', $store)->exists(), 404);
        $events = DB::table('retail_store_events')->where('retail_store_id', $store)->orderByDesc('revision')
            ->paginate(25, ['revision', 'actor_id', 'event_type', 'previous_values', 'new_values', 'reason', 'occurred_at']);

        return response()->json($events->through(function (object $event): object {
            $event->previous_values = json_decode($event->previous_values ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            $event->new_values = json_decode($event->new_values, true, flags: JSON_THROW_ON_ERROR);

            return $event;
        }));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request): JsonResponse {
            $actor = $this->manager($current);
            $data = $request->validate($this->rules() + ['key' => ['required', 'uuid'], 'confirm_distinct' => ['sometimes', 'required', 'boolean']]);

            return RetailBranchResponse::fromChange($this->branches->createBranch($data, $actor));
        });
    }

    public function update(Request $request, int $store): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $store): JsonResponse {
            $actor = $this->manager($current);
            $data = $request->validate($this->rules() + ['revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']]);

            return RetailBranchResponse::fromChange($this->branches->correct($store, $actor, $data));
        });
    }

    private function requireReader(Request $request, bool $allowGrant = true): void
    {
        $current = $this->sessions->current($request);
        abort_unless($allowGrant ? $this->accounts->canViewRetailBranding($current)
            : $current['state'] === 'completed' && in_array($current['role'], CreativeRoleGroups::CREATIVE_LEADERS, true), 403);
    }

    private function manager(array $current): int
    {
        abort_unless($current['state'] === 'completed' && $current['role'] === 'manager', 403);
        $actor = $current['user']->id;
        DB::table('users')->where('id', $actor)->lockForUpdate()->value('id');

        return $actor;
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'location' => ['required_without:official_branch_code', 'nullable', 'string', 'max:250'],
            'official_branch_code' => ['nullable', 'string', 'max:60'],
        ];
    }
}
