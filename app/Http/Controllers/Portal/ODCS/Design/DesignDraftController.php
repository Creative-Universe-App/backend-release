<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class DesignDraftController
{
    public function __construct(private PortalSession $sessions, private PortalAccountAccess $accounts) {}

    public function index(Request $request): JsonResponse
    {
        $owner = $this->owner($this->sessions->current($request));

        return response()->json($this->drafts($owner)->whereNotExists($this->submitted())->orderByDesc('updated_at')->orderByDesc('id')->paginate(25, [
            'id', 'revision', 'title', 'stage', 'updated_at',
        ]));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request): JsonResponse {
            $owner = $this->owner($current);
            $input = $this->validateDraft($request, ['key' => ['required', 'uuid']]);
            $key = strtolower($input['key']);
            unset($input['key']);
            $fingerprint = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
            $created = DB::table('design_request_drafts')->insertOrIgnore($input + [
                'user_id' => $owner, 'create_key' => $key, 'initial_fingerprint' => $fingerprint,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $draft = $this->drafts($owner)->where('create_key', $key)->first();
            abort_unless($draft !== null && hash_equals($draft->initial_fingerprint, $fingerprint), 409);

            return response()->json($this->project($draft), $created === 1 ? 201 : 200);
        });
    }

    public function show(Request $request, int $draft): JsonResponse
    {
        $owner = $this->owner($this->sessions->current($request));
        $stored = $this->drafts($owner)->whereNotExists($this->submitted())->where('id', $draft)->first();
        abort_if($stored === null, 404);

        return response()->json($this->project($stored));
    }

    public function update(Request $request, int $draft): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $draft): JsonResponse {
            $owned = $this->drafts($this->owner($current))->where('id', $draft);
            abort_if($owned->doesntExist(), 404);
            abort_if(DB::table('design_requests')->where('draft_id', $draft)->exists(), 409);
            $input = $this->validateDraft($request, ['revision' => ['required', 'integer', 'min:1']]);
            $revision = (int) $input['revision'];
            unset($input['revision']);
            if ($input === []) {
                throw ValidationException::withMessages(['draft' => 'Send at least one editable field.']);
            }
            $updated = (clone $owned)->where('revision', $revision)->update($input + ['revision' => $revision + 1, 'updated_at' => now()]);
            abort_unless($updated === 1, 409, 'The draft changed. Reload it before saving.');

            return response()->json($this->project($owned->first()));
        });
    }

    private function owner(array $current): int
    {
        abort_unless($current['state'] === 'completed' && $this->accounts->canOrderOdcs($current['role']), 403);

        return $current['user']->id;
    }

    private function drafts(int $owner): Builder
    {
        return DB::table('design_request_drafts')->where('user_id', $owner);
    }

    private function submitted(): Builder
    {
        return DB::table('design_requests')->whereColumn('design_requests.draft_id', 'design_request_drafts.id');
    }

    private function validateDraft(Request $request, array $required): array
    {
        $fields = [
            'stage' => ['sometimes', 'required', Rule::in(['brief', 'review'])],
            'title' => ['nullable', 'string', 'max:255'],
            'brief' => ['nullable', 'string'],
            'work_type_code' => ['nullable', 'string', 'max:80'],
            'category_code' => ['nullable', 'string', 'max:80'],
            'designer_id' => ['nullable', 'integer', 'min:1'],
            'mode' => ['nullable', Rule::in(['auto', 'manual'])],
            'requested_date' => ['nullable', 'date_format:Y-m-d'],
            'reference_links' => ['nullable', 'array', 'list'],
        ];
        if (array_diff_key($request->all(), $required + $fields) !== []) {
            throw ValidationException::withMessages(['draft' => 'Unsupported draft fields.']);
        }
        $input = $request->validate($required + $fields + ['reference_links.*' => ['required', 'url:http,https', 'max:2048']]);
        if (isset($input['designer_id'])) {
            $input['designer_id'] = (int) $input['designer_id'];
        }
        if (isset($input['reference_links'])) {
            $input['reference_links'] = json_encode($input['reference_links'], JSON_THROW_ON_ERROR);
        }
        ksort($input);

        return $input;
    }

    private function project(object $row): array
    {
        $designer = $row->designer_id === null ? null : $this->accounts->activeAccounts()
            ->where('users.id', $row->designer_id)->whereIn('user_roles.role', ['creative_designer', 'spv'])->exists();

        return [
            'id' => $row->id, 'state' => 'draft', 'revision' => $row->revision, 'stage' => $row->stage,
            'title' => $row->title, 'brief' => $row->brief, 'work_type_code' => $row->work_type_code,
            'category_code' => $row->category_code, 'designer_id' => $row->designer_id,
            'mode' => $row->mode, 'requested_date' => $row->requested_date,
            'reference_links' => json_decode($row->reference_links ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            'selection_status' => [
                'category' => $row->category_code === null ? 'not_selected' : 'catalog_unconfigured',
                'designer' => match ($designer) {
                    null => 'not_selected', true => 'requires_category_review', false => 'unavailable'
                },
            ],
            'updated_at' => $row->updated_at,
        ];
    }
}
