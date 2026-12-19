<?php

namespace App\Http\Controllers\Portal\CreativeSpace;

use App\Services\CreativeSpace\CreativeAssessmentRecords;
use App\Services\CreativeSpace\PublishCreativeAssessment;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use App\Services\Portal\PortalSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CreativeAssessmentController
{
    private const PARTS = ['collaborative', 'performance', 'hrd'];

    public function __construct(private PortalSession $sessions, private PortalAccountAccess $accounts, private CreativeAssessmentRecords $records, private PublishCreativeAssessment $publication) {}

    public function save(Request $request, int $member, string $period): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $member, $period): JsonResponse {
            $hrd = $current->role === PortalRole::Admin || ($current->role === PortalRole::Member && $this->accounts->activeHrdGrant($current->user->id)->exists());
            $lead = in_array($current->roleValue(), CreativeRoleGroups::CREATIVE_LEADERS, true);
            abort_unless($current->state === PortalAccessState::Completed && ($lead || $hrd), 403);
            $input = $request->validate(['revision' => ['required', 'integer', 'min:0'], 'reason' => ['nullable', 'string', 'max:1000'],
                'scores' => ['required', 'array:collaborative,performance,hrd', 'min:1'], 'scores.*' => ['nullable', 'integer'],
                'attendance' => ['sometimes', 'required', 'array:reference,present_days'], 'attendance.reference' => ['required_with:attendance', 'string', 'max:180'],
                'attendance.present_days' => ['required_with:attendance', 'integer', 'between:0,31']]);
            $ranges = $this->records->ranges($member, $period);
            foreach (array_keys($input['scores']) as $part) {
                abort_unless($part === 'hrd' ? $hrd : $lead && ($current->role === PortalRole::Manager || $this->designerOnly($ranges)), 403);
            }
            abort_if(isset($input['attendance']) && ! $hrd, 403);
            $query = $this->records->assessment($member, $period);
            $row = (clone $query)->lockForUpdate()->first();
            $rubric = $row === null ? $this->rubric($period) : $this->decode($row->rubric);
            abort_unless(($row?->revision ?? 0) === (int) $input['revision'], 409);
            if ($row !== null) {
                abort_if($row->correction === null && $this->records->reports($row->id)->exists(), 409);
            }
            $previous = $row === null ? [] : $this->decode($row->scores);
            $scores = $previous;
            foreach ($input['scores'] as $part => $score) {
                $value = $score === null ? null : (int) $score;
                if ($value !== null && ($value < ($rubric['minimum'][$part] ?? 0) || $value > $rubric['maximum'][$part])) {
                    throw ValidationException::withMessages(["scores.$part" => 'Outside configured rubric bounds.']);
                }
                if ($part !== 'hrd' && $current->role === PortalRole::Manager && $this->designerOnly($ranges) && isset($previous[$part]) && $previous[$part] !== $value) {
                    abort_if(empty($input['reason']) && $row?->correction === null, 422, 'Record a reason when correcting an existing score.');
                }
                $scores[$part] = $value;
            }
            $revision = (int) $input['revision'] + 1;
            $changes = ['scores' => $this->encode($scores), 'revision' => $revision];
            if (isset($input['attendance'])) {
                $changes['attendance'] = $this->encode(['source' => 'development_manual'] + $input['attendance']);
            }
            if ($row === null) {
                $id = DB::table('creative_assessments')->insertGetId(['user_id' => $member, 'period' => $period, 'rubric' => $this->encode($rubric)] + $changes);
            } else {
                $id = $row->id;
                $query->where('revision', $row->revision)->update($changes);
            }
            $this->event($id, $current->user->id, $revision, ['before' => $previous, 'after' => $scores, 'reason' => $input['reason'] ?? null]);

            return response()->json(['revision' => $revision]);
        });
    }

    public function publish(Request $request, int $member, string $period): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $member, $period): JsonResponse {
            abort_unless($current->state === PortalAccessState::Completed && $current->role === PortalRole::Manager, 403);
            $input = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'design_task_id' => ['nullable', 'integer', 'min:1'],
                'evidence_reason' => ['required_with:design_task_id', 'nullable', 'string', 'max:500'],
                'production_task_ids' => ['sometimes', 'required', 'array', 'list', 'max:20'],
                'production_task_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
                'production_evidence_reason' => ['required_with:production_task_ids', 'nullable', 'string', 'max:500']]);

            return response()->json($this->publication->publish($current->user->id, $member, $period, $input));
        });
    }

    public function correct(Request $request, int $member, string $period): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $current) use ($request, $member, $period): JsonResponse {
            abort_unless($current->state === PortalAccessState::Completed && in_array($current->roleValue(), [PortalRole::Manager->value, PortalRole::Admin->value], true), 403);
            $input = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']]);
            $query = $this->records->assessment($member, $period);
            $row = (clone $query)->lockForUpdate()->first();
            abort_unless($row !== null && $row->correction === null && $row->revision === (int) $input['revision']
                && $this->records->reports($row->id)->where('source_revision', $row->revision)->exists(), 409);
            $revision = $row->revision + 1;
            $query->update(['revision' => $revision, 'correction' => $this->encode(['actor' => $current->user->id, 'reason' => $input['reason']])]);
            $this->event($row->id, $current->user->id, $revision, ['correction' => $input['reason']]);

            return response()->json(['revision' => $revision]);
        });
    }

    private function rubric(string $period): array
    {
        $config = config("app.development_creative_assessment_rubrics.$period");
        abort_unless(is_array($config) && is_string($config['version'] ?? null) && $config['version'] !== '', 503, 'No development rubric is configured for this month.');
        $min = $max = [];
        foreach (self::PARTS as $part) {
            $min[$part] = $config['minimum'][$part] ?? 0;
            $max[$part] = $config['maximum'][$part] ?? null;
            abort_unless(is_int($min[$part]) && is_int($max[$part]) && $min[$part] <= $max[$part] && abs($min[$part]) <= 10000 && abs($max[$part]) <= 10000, 503);
        }

        return ['version' => $config['version'], 'minimum' => $min, 'maximum' => $max, 'source' => 'development_config'];
    }

    private function designerOnly(array $ranges): bool
    {
        return array_values(array_unique(array_column($ranges, 'role'))) === [PortalRole::CreativeDesigner->value];
    }

    private function event(int $assessment, int $actor, int $revision, array $changes): void
    {
        DB::table('creative_assessment_events')->insert(['assessment_id' => $assessment, 'actor_id' => $actor, 'revision' => $revision,
            'changes' => $this->encode($changes), 'created_at' => now()]);
    }

    private function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    private function decode(string $value): array
    {
        return json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }
}
