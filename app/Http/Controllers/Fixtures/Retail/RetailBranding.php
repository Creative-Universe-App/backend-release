<?php

namespace App\Http\Controllers\Fixtures\Retail;

use App\Services\Retail\RetailOpeningProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

trait RetailBranding
{
    public function access(Request $request, string $scope, int $user): Response
    {
        $this->manager($request);
        $data = $request->validate(['allowed' => 'required|boolean']);
        abort_unless(DB::table('users')->where('id', $user)->exists(), 404);
        $keys = ['user_id' => $user, 'scope' => $scope];
        $grants = DB::table('fixture_retail_access');
        if ($data['allowed']) {
            $grants->insertOrIgnore($keys);
        } else {
            $grants->where($keys)->delete();
        }

        return response()->noContent();
    }

    public function createStore(Request $request): JsonResponse
    {
        $actor = $this->manager($request);
        $data = $request->validate($this->branchRules());

        return DB::transaction(function () use ($actor, $data) {
            $this->reserveWrite();

            return response()->json(['id' => $this->branch($data, $actor)], 201);
        });
    }

    public function updateStore(Request $request, int $store): JsonResponse
    {
        $actor = $this->manager($request);
        $data = $request->validate($this->branchRules() + ['note' => 'required|string|max:1000']);
        $branch = ['name' => $data['name'], 'location' => $data['location']];

        return DB::transaction(function () use ($store, $actor, $branch, $data) {
            $this->reserveWrite();
            $table = DB::table('fixture_retail_stores');
            $before = (clone $table)->find($store, ['name', 'location']);
            abort_if($before === null, 404);
            $identity = $this->identity($branch);
            abort_if((clone $table)->where('id', '!=', $store)->where('identity', $identity)->exists(), 409);
            $table->where('id', $store)->update($branch + ['identity' => $identity]);
            $this->brandingEvent($store, null, $actor, ['before' => $before, 'after' => $branch, 'note' => $data['note']]);

            return response()->json(['id' => $store] + $branch);
        });
    }

    public function createOpening(Request $request, int $store): JsonResponse
    {
        $actor = $this->manager($request);
        $data = $request->validate(['scheduled' => 'nullable|date_format:Y-m-d']);

        return DB::transaction(function () use ($store, $actor, $data) {
            $this->reserveWrite();
            abort_unless(DB::table('fixture_retail_stores')->where('id', $store)->exists(), 404);
            $id = DB::table('fixture_retail_openings')->insertGetId($data + ['store_id' => $store]);
            $this->brandingEvent($store, $id, $actor, ['created' => $data]);

            return response()->json(['id' => $id, 'revision' => 1], 201);
        });
    }

    public function updateOpening(Request $request, int $opening): JsonResponse
    {
        $actor = $this->manager($request);
        $data = $request->validate([
            'revision' => 'required|integer|min:1', 'note' => 'required|string|max:1000',
            'scheduled' => 'nullable|date_format:Y-m-d', 'actual' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'status' => 'sometimes|in:planned,complete,cancelled',
            'stages' => 'sometimes|array|list|max:4',
            'stages.*' => 'array:code,status,required,due,note',
            'stages.*.code' => 'required|distinct|in:branding,installation,handover,publication',
            'stages.*.status' => 'required|in:pending,active,complete,not_applicable',
            'stages.*.required' => 'required|boolean', 'stages.*.due' => 'nullable|date_format:Y-m-d',
            'stages.*.note' => 'required_if:stages.*.status,not_applicable|nullable|string|max:1000',
        ]);

        return DB::transaction(function () use ($opening, $actor, $data) {
            $this->reserveWrite();
            $query = DB::table('fixture_retail_openings')->where('id', $opening);
            $before = $query->first();
            abort_if($before === null, 404);
            abort_if($before->revision !== (int) $data['revision'] || $before->status === 'cancelled', 409);
            $stages = DB::table('fixture_retail_stages')->where('opening_id', $opening);
            $previousStages = $stages->get();
            foreach ($data['stages'] ?? [] as $stage) {
                DB::table('fixture_retail_stages')->updateOrInsert(['opening_id' => $opening, 'code' => $stage['code']], $stage + ['due' => null, 'note' => null]);
            }
            $after = array_intersect_key($data, array_flip(['status', 'scheduled', 'actual']));
            $metrics = $this->openingMetrics($stages->get(), (object) ($after + (array) $before));
            abort_if(($after['status'] ?? $before->status) === 'complete' && $metrics['progress'] !== 100, 409);
            $after['revision'] = $before->revision + 1;
            $query->update($after);
            $this->brandingEvent($before->store_id, $opening, $actor, ['before' => $before, 'after' => $after, 'previous_stages' => $previousStages, 'stages' => $data['stages'] ?? [], 'note' => $data['note']]);

            return response()->json($after + $metrics);
        });
    }

    public function timeline(Request $request): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        $this->scope($actor, $policy, 'branding');
        $data = $request->validate(['year' => 'required|integer|between:1900,9998', 'month' => 'sometimes|integer|between:1,12']);
        $year = (int) $data['year'];
        $rows = DB::table('fixture_retail_openings')->where('status', '!=', 'cancelled')
            ->whereBetween('scheduled', ["$year-01-01", "$year-12-31"])->orderBy('scheduled')->orderBy('id')->get();
        $this->describeOpenings($rows);
        $months = $rows->groupBy(fn ($row) => (int) substr($row->scheduled, 5, 2));
        $summary = [];
        for ($month = 1; $month <= 12; $month++) {
            $items = $months->get($month, collect());
            $summary[] = [
                'month' => $month, 'total' => $items->unique('store_id')->count(),
                'complete' => $items->where('status', 'complete')->count(),
                'in_progress' => $items->where('in_progress', true)->count(), 'overdue' => $items->where('overdue', true)->count(),
            ];
        }
        $unscheduled = DB::table('fixture_retail_stores as stores')->whereNotExists(function ($query) {
            $query->from('fixture_retail_openings')->whereColumn('store_id', 'stores.id')->where('status', '!=', 'cancelled')->whereNotNull('scheduled');
        })->orderBy('id')->get(['id', 'name', 'location']);

        return response()->json(['total' => $rows->unique('store_id')->count(), 'months' => $summary,
            'openings' => isset($data['month']) ? $months->get((int) $data['month'], collect())->values() : [], 'unscheduled' => $unscheduled]);
    }

    public function showStore(Request $request, int $store): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        $this->scope($actor, $policy, 'branding');
        $row = DB::table('fixture_retail_stores')->find($store, ['id', 'name', 'location']);
        abort_if($row === null, 404);
        $openings = DB::table('fixture_retail_openings')->where('store_id', $store)->orderBy('id')->get();
        $this->describeOpenings($openings);
        $history = DB::table('fixture_retail_branding_events')->where('store_id', $store)->orderBy('id')->get()->map(function ($event) {
            $event->details = json_decode($event->details, true, flags: JSON_THROW_ON_ERROR);

            return $event;
        });

        return response()->json(['store' => $row, 'openings' => $openings, 'history' => $history,
            'tasks' => $this->visibleTasks($actor, $policy)->where('store_id', $store)->orderBy('id')->get()]);
    }

    private function describeOpenings(Collection $rows): void
    {
        $stages = DB::table('fixture_retail_stages')->whereIn('opening_id', $rows->pluck('id'))->orderBy('code')->get()->groupBy('opening_id');
        foreach ($rows as $row) {
            $row->stages = $stages->get($row->id, collect());
            foreach ($this->openingMetrics($row->stages, $row) as $key => $value) {
                $row->{$key} = $value;
            }
        }
    }

    private function openingMetrics(Collection $stages, stdClass $opening): array
    {
        return RetailOpeningProgress::calculate($stages, $opening, now()->toDateString());
    }

    private function brandingEvent(int $store, ?int $opening, int $actor, array $details): void
    {
        DB::table('fixture_retail_branding_events')->insert(['store_id' => $store, 'opening_id' => $opening, 'actor' => $actor,
            'details' => json_encode($details, JSON_THROW_ON_ERROR), 'recorded_at' => now()]);
    }

    private function manager(Request $request): int
    {
        [$actor, $policy] = $this->context($request);
        abort_unless($actor === $policy['manager'], 403);

        return $actor;
    }

    private function scope(int $actor, array $policy, string $scope): void
    {
        abort_unless($actor === $policy['manager'] || in_array($actor, (array) ($policy['supervisors'] ?? []), true)
            || DB::table('fixture_retail_access')->where(['user_id' => $actor, 'scope' => $scope])->exists(), 403);
    }
}
