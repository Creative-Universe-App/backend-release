<?php

namespace App\Http\Controllers\Portal\Forms;

use App\Http\Forms\FormDraftInput;
use App\Services\Forms\PortalFormDefinition;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class FormDraftController
{
    public function __construct(private PortalSession $sessions, private PortalFormDefinition $definitions, private FormDraftInput $draftInput) {}

    public function index(Request $request): JsonResponse
    {
        $drafts = $this->owned($this->sessions->current($request))->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate(25, ['id', 'revision', 'definition', 'updated_at']);

        return response()->json($drafts->through(fn (object $draft) => [
            'id' => $draft->id, 'revision' => $draft->revision,
            'title' => $this->definition($draft)['title'], 'updated_at' => $draft->updated_at,
        ]));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request): JsonResponse {
            $drafts = $this->owned($current);
            $input = $this->draftInput->read($request, ['key' => ['required', 'uuid']]);
            $key = strtolower($input['key']);
            $definition = $this->definitions->encode($input['definition']);
            $fingerprint = hash('sha256', $definition);
            $at = now();
            $inserted = DB::table('portal_form_drafts')->insertOrIgnore([
                'owner_id' => $current['user']->id, 'create_key' => $key, 'initial_fingerprint' => $fingerprint,
                'definition' => $definition, 'created_at' => $at, 'updated_at' => $at,
            ]);
            $draft = $drafts->where('create_key', $key)->lockForUpdate()->first();
            abort_unless($draft !== null && hash_equals($draft->initial_fingerprint, $fingerprint), 409);

            return $this->result($draft, $inserted === 1 ? 201 : 200);
        });
    }

    public function show(Request $request, int $form): JsonResponse
    {
        $draft = $this->owned($this->sessions->current($request))->find($form);
        abort_if($draft === null, 404);

        return $this->result($draft);
    }

    public function update(Request $request, int $form): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $form): JsonResponse {
            $query = $this->owned($current)->where('id', $form);
            $draft = (clone $query)->lockForUpdate()->first();
            abort_if($draft === null, 404);
            $input = $this->draftInput->read($request, ['revision' => ['required', 'integer', 'min:1']]);
            $revision = (int) $input['revision'];
            $definition = $this->definitions->encode($input['definition']);
            if ($draft->revision === $revision + 1 && $this->definitions->encode($this->definition($draft)) === $definition) {
                return $this->result($draft);
            }
            abort_unless($draft->revision === $revision, 409, 'The draft changed. Reload it before saving.');
            $query->update(['definition' => $definition, 'revision' => $revision + 1, 'updated_at' => now()]);

            return $this->result($query->first());
        });
    }

    public function preview(Request $request, int $form): JsonResponse
    {
        $draft = $this->owned($this->sessions->current($request))->find($form);
        abort_if($draft === null, 404);
        $input = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'answers' => ['present', 'array', 'max:600']]);
        abort_unless($draft->revision === (int) $input['revision'], 409, 'The draft changed. Reload it before previewing.');

        return response()->json($this->definitions->preview($this->definition($draft), $input['answers']));
    }

    public function publish(Request $request, int $form): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $form): JsonResponse {
            $query = $this->owned($current)->where('id', $form);
            $draft = (clone $query)->lockForUpdate()->first();
            abort_if($draft === null, 404);
            $input = $request->validate(['revision' => ['required', 'integer', 'min:1']]);
            abort_unless($draft->revision === (int) $input['revision'], 409, 'The draft changed. Reload it before publishing.');
            $definition = $this->definition($draft);
            abort_if(count($definition['sections']) === 0 || array_sum(array_map(fn ($section) => count($section['questions']), $definition['sections'])) === 0, 422, 'A form needs at least one question.');
            abort_if($definition['mode'] === 'public' && $definition['allow_response_edit'], 422, 'Anonymous response editing is not available.');
            $version = DB::table('portal_form_versions')->where('form_id', $form)->where('draft_revision', $draft->revision)->first();
            abort_if($draft->publication_status === 'closed' && $version !== null, 409, 'A closed version cannot be reopened by retrying publication.');
            if ($version === null) {
                $number = (int) DB::table('portal_form_versions')->where('form_id', $form)->max('version_no') + 1;
                DB::table('portal_form_versions')->insert([
                    'form_id' => $form, 'version_no' => $number, 'draft_revision' => $draft->revision,
                    'definition' => $draft->definition, 'published_by' => $current['user']->id, 'published_at' => now(),
                ]);
            } else {
                $number = $version->version_no;
            }
            $query->update(['publication_status' => 'published', 'updated_at' => now()]);

            return response()->json(['id' => $form, 'status' => 'published', 'version' => $number]);
        });
    }

    public function close(Request $request, int $form): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $form): JsonResponse {
            $query = $this->owned($current)->where('id', $form);
            $draft = (clone $query)->lockForUpdate()->first();
            abort_if($draft === null, 404);
            $input = $request->validate(['revision' => ['required', 'integer', 'min:1']]);
            abort_unless($draft->revision === (int) $input['revision'] && $draft->publication_status !== 'draft', 409);
            $query->update(['publication_status' => 'closed', 'updated_at' => now()]);

            return response()->json(['id' => $form, 'status' => 'closed']);
        });
    }

    private function owned(array $current): Builder
    {
        abort_unless($current['state'] === 'completed' && in_array($current['role'], ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true), 403);

        return DB::table('portal_form_drafts')->where('owner_id', $current['user']->id);
    }

    private function definition(object $draft): array
    {
        return json_decode($draft->definition, true, flags: JSON_THROW_ON_ERROR);
    }

    private function result(object $draft, int $status = 200): JsonResponse
    {
        return response()->json([
            'id' => $draft->id, 'revision' => $draft->revision, 'definition' => $this->definition($draft), 'updated_at' => $draft->updated_at,
        ], $status);
    }
}
