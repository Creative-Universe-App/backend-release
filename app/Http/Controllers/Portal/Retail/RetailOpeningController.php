<?php

namespace App\Http\Controllers\Portal\Retail;

use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use App\Services\Retail\RetailOpeningProgress;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class RetailOpeningController
{
    private const OPENING_FIELDS = ['id', 'retail_store_id', 'status', 'scheduled', 'actual', 'revision'];

    private const STAGE_FIELDS = ['opening_id', 'code', 'status', 'required', 'due', 'note', 'pic_user_id'];

    public function __construct(private PortalSession $sessions, private PortalAccountAccess $accounts) {}

    public function index(Request $request, int $store): JsonResponse
    {
        $this->requireReader($request);
        abort_unless(DB::table('retail_stores')->where('id', $store)->exists(), 404);
        $page = DB::table('retail_store_openings')->where('retail_store_id', $store)->orderByDesc('id')->paginate(25, self::OPENING_FIELDS);
        $this->describe($page->getCollection());

        return response()->json($page);
    }

    public function history(Request $request, int $opening): JsonResponse
    {
        $this->requireReader($request);
        abort_unless(DB::table('retail_store_openings')->where('id', $opening)->exists(), 404);
        $events = DB::table('retail_opening_events')->where('opening_id', $opening)->orderByDesc('revision')
            ->paginate(25, ['revision', 'actor_id', 'reason', 'occurred_at', 'previous_values', 'new_values']);

        return response()->json($events->through(function (object $event): object {
            $event->previous_values = json_decode($event->previous_values ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            $event->new_values = json_decode($event->new_values, true, flags: JSON_THROW_ON_ERROR);

            return $event;
        }));
    }

    public function store(Request $request, int $store): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $store): JsonResponse {
            $actor = $this->manager($current);
            abort_unless(DB::table('retail_stores')->where('id', $store)->lockForUpdate()->value('id') !== null, 404);
            $input = $request->validate(['key' => ['required', 'uuid'], 'scheduled' => ['nullable', 'date_format:Y-m-d']]);
            $scheduled = $input['scheduled'] ?? null;
            $key = ['retail_store_id' => $store, 'create_key' => strtolower($input['key'])];
            $existing = DB::table('retail_store_openings')->where($key)->lockForUpdate()->first(self::OPENING_FIELDS);
            if ($existing !== null) {
                $initial = DB::table('retail_opening_events')->where(['opening_id' => $existing->id, 'revision' => 1])
                    ->lockForUpdate()->value('new_values');
                abort_unless(json_decode($initial, true, flags: JSON_THROW_ON_ERROR)['scheduled'] === $scheduled, 409);
                $this->describe(collect([$existing]), lock: true);

                return response()->json($existing);
            }
            $at = now();
            $id = DB::table('retail_store_openings')->insertGetId($key + [
                'scheduled' => $scheduled, 'status' => 'planned', 'created_at' => $at, 'updated_at' => $at,
            ]);
            $opening = DB::table('retail_store_openings')->find($id, self::OPENING_FIELDS);
            $this->describe(collect([$opening]), lock: true);
            $this->event($opening, $actor, null, null);

            return response()->json($opening, 201);
        });
    }

    public function update(Request $request, int $opening): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $opening): JsonResponse {
            $actor = $this->manager($current);
            $query = DB::table('retail_store_openings')->where('id', $opening);
            $before = (clone $query)->lockForUpdate()->first(self::OPENING_FIELDS);
            abort_if($before === null, 404);
            $input = $request->validate([
                'revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000'],
                'scheduled' => ['nullable', 'date_format:Y-m-d'], 'actual' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$this->today()],
                'status' => ['sometimes', 'required', 'in:planned,complete,cancelled'],
                'stages' => ['sometimes', 'array', 'list', 'max:4'],
                'stages.*' => ['array:code,status,required,due,note,pic_user_id'],
                'stages.*.code' => ['required', 'distinct', 'in:branding,installation,handover,publication'],
                'stages.*.status' => ['required', 'in:pending,active,complete,not_applicable'],
                'stages.*.required' => ['required', 'boolean'],
                'stages.*.due' => ['nullable', 'date_format:Y-m-d'],
                'stages.*.note' => ['required_if:stages.*.status,not_applicable', 'nullable', 'string', 'max:1000'],
                'stages.*.pic_user_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            ]);
            abort_unless($before->revision === (int) $input['revision'] && $before->status !== 'cancelled', 409);
            $this->describe(collect([$before]), lock: true);
            $stages = DB::table('retail_opening_stages');
            foreach ($input['stages'] ?? [] as $stage) {
                $stages->updateOrInsert(['opening_id' => $opening, 'code' => $stage['code']], $stage + ['due' => null, 'note' => null, 'pic_user_id' => null]);
            }
            $changes = array_intersect_key($input, array_flip(['scheduled', 'actual', 'status']));
            $query->update($changes + ['revision' => $before->revision + 1, 'updated_at' => now()]);
            $after = $query->first(self::OPENING_FIELDS);
            $this->describe(collect([$after]), lock: true);
            abort_if($after->status === 'complete' && $after->progress !== 100, 409, 'Complete each applicable required stage first.');
            $this->event($after, $actor, $before, $input['reason']);

            return response()->json($after);
        });
    }

    public function timeline(Request $request): JsonResponse
    {
        $this->requireReader($request);
        $data = $request->validate(['year' => ['required', 'integer', 'between:1900,9998'], 'month' => ['sometimes', 'integer', 'between:1,12']]);
        $year = (int) $data['year'];
        $rows = DB::table('retail_store_openings as openings')->join('retail_stores as stores', 'stores.id', '=', 'openings.retail_store_id')
            ->whereBetween('openings.scheduled', ["$year-01-01", "$year-12-31"])->where('openings.status', '!=', 'cancelled')
            ->orderBy('openings.scheduled')->orderBy('openings.id')->get([
                'openings.id', 'openings.retail_store_id', 'openings.status', 'openings.scheduled', 'openings.actual',
                'openings.revision', 'stores.name', 'stores.location',
            ]);
        $this->describe($rows);
        $periods = $rows->groupBy(fn (object $opening) => (int) substr($opening->scheduled, 5, 2));
        $months = [];
        foreach (range(1, 12) as $month) {
            $items = $periods->get($month, collect());
            $months[] = [
                'month' => $month, 'total' => $items->unique('retail_store_id')->count(),
                'complete' => $items->where('status', 'complete')->count(),
                'in_progress' => $items->where('in_progress', true)->count(), 'overdue' => $items->where('overdue', true)->count(),
            ];
        }

        return response()->json([
            'year' => $year, 'total' => $rows->unique('retail_store_id')->count(), 'months' => $months,
            'openings' => isset($data['month']) ? $periods->get((int) $data['month'], collect())->values() : [],
        ]);
    }

    private function describe(Collection $openings, bool $lock = false): void
    {
        $stages = DB::table('retail_opening_stages')->whereIn('opening_id', $openings->pluck('id'))
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->orderBy('code')->get(self::STAGE_FIELDS)->groupBy('opening_id');
        foreach ($openings as $opening) {
            $opening->stages = $stages->get($opening->id, collect());
            foreach (RetailOpeningProgress::calculate($opening->stages, $opening, $this->today()) as $field => $value) {
                $opening->{$field} = $value;
            }
        }
    }

    private function event(object $opening, int $actor, ?object $previous, ?string $reason): void
    {
        DB::table('retail_opening_events')->insert([
            'opening_id' => $opening->id, 'revision' => $opening->revision, 'actor_id' => $actor,
            'previous_values' => $previous === null ? null : json_encode($previous, JSON_THROW_ON_ERROR),
            'new_values' => json_encode($opening, JSON_THROW_ON_ERROR), 'reason' => $reason, 'occurred_at' => now(),
        ]);
    }

    private function requireReader(Request $request): void
    {
        abort_unless($this->accounts->canViewRetailBranding($this->sessions->current($request)), 403);
    }

    private function manager(array $current): int
    {
        abort_unless($current['state'] === 'completed' && $current['role'] === 'manager', 403);

        return $current['user']->id;
    }

    private function today(): string
    {
        return CarbonImmutable::now('Asia/Jakarta')->toDateString();
    }
}
