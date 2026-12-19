<?php

namespace App\Http\Controllers\Portal\Forms;

use App\Services\Forms\FormResponseAccess;
use App\Services\Forms\PortalFormDefinition;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class FormResponseController
{
    public function __construct(private PortalSession $sessions, private PortalFormDefinition $definitions, private PortalAccountAccess $accounts, private FormResponseAccess $responseAccess) {}

    public function store(Request $request, int $form): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $form): JsonResponse {
            abort_unless($current['state'] === 'completed', 403);
            $draft = $this->responseAccess->form($form, lock: true);
            $version = $this->version($form);
            abort_unless($draft->publication_status === 'published' && $this->definition($version)['mode'] === 'login', 404);
            $data = $request->validate(['key' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:1'], 'answers' => ['present', 'array']]);
            $actor = $current['user']->id;
            $key = strtolower($data['key']);
            $answers = $this->definitions->encode($data['answers']);
            $old = DB::table('portal_form_responses')->where(['form_id' => $form, 'user_id' => $actor])->first();
            if ($old !== null) {
                $original = DB::table('portal_form_versions')->where('id', $old->version_id)->value('version_no');
                abort_unless($old->action_key === $key && $original === (int) $data['version'] && $old->answers === $answers, 409);

                return response()->json(['id' => $old->id]);
            }
            abort_unless($version->version_no === (int) $data['version'], 409);
            $this->definitions->preview($this->definition($version), $data['answers']);
            $saved = DB::table('portal_form_responses')->insertOrIgnore([
                'form_id' => $form, 'version_id' => $version->id, 'user_id' => $actor, 'action_key' => $key,
                'answers' => $answers, 'submitted_at' => now(),
            ]);
            abort_unless($saved === 1, 409);

            return response()->json(['id' => DB::table('portal_form_responses')->where(['form_id' => $form, 'user_id' => $actor])->value('id')], 201);
        });
    }

    public function update(Request $request, int $form, int $response): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $form, $response): JsonResponse {
            abort_unless($current['state'] === 'completed', 403);
            $draft = $this->responseAccess->form($form, lock: true);
            $query = DB::table('portal_form_responses')->where(['form_id' => $form, 'id' => $response, 'user_id' => $current['user']->id]);
            $old = (clone $query)->first();
            abort_if($old === null, 404);
            $definition = $this->definition($this->version($form, $old->version_id));
            abort_unless($draft->publication_status === 'published' && $definition['mode'] === 'login' && $definition['allow_response_edit'], 409);
            $answers = $request->validate(['answers' => ['present', 'array']])['answers'];
            $this->definitions->preview($definition, $answers);
            $encoded = $this->definitions->encode($answers);
            if ($encoded !== $old->answers) {
                $query->update(['answers' => $encoded, 'edited_at' => now()]);
            }

            return response()->json(['id' => $response]);
        });
    }

    public function publicForm(int $form): JsonResponse
    {
        $version = $this->publicVersion($form);

        return response()->json(['version' => $version->version_no, 'definition' => $this->definition($version)])->header('Cache-Control', 'no-store');
    }

    public function publicSubmit(Request $request, int $form): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:1'], 'answers' => ['present', 'array']]);

        return DB::transaction(function () use ($data, $form): JsonResponse {
            $version = $this->publicVersion($form, lock: true);
            abort_unless($version->version_no === (int) $data['version'], 409);
            $this->definitions->preview($this->definition($version), $data['answers']);
            $key = ['form_id' => $form, 'action_key' => strtolower($data['key'])];
            $answers = $this->definitions->encode($data['answers']);
            $written = DB::table('portal_form_responses')->insertOrIgnore($key + [
                'version_id' => $version->id, 'answers' => $answers, 'submitted_at' => now(),
            ]);
            $row = DB::table('portal_form_responses')->where($key)->first();
            abort_unless($row !== null && $row->user_id === null && $row->version_id === $version->id && $row->answers === $answers, 409);

            return response()->json(['id' => $row->id], $written === 1 ? 201 : 200)->header('Cache-Control', 'no-store');
        }, 3);
    }

    public function delete(Request $request, int $form, int $response): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $form, $response): void {
            abort_unless($current['state'] === 'completed' && $current['role'] === 'admin', 403);
            $draft = $this->responseAccess->form($form, lock: true);
            abort_unless($draft->publication_status === 'closed', 409);
            $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
            $target = ['form_id' => $form, 'response_id' => $response];
            $events = DB::table('portal_form_retention_events');
            $old = (clone $events)->where($target)->first();
            $actor = $current['user']->id;
            if ($old !== null) {
                abort_unless($old->actor_id === $actor && $old->reason === $reason, 409);

                return;
            }
            abort_unless(DB::table('portal_form_responses')->where(['form_id' => $form, 'id' => $response])->delete() === 1, 404);
            $events->insert($target + ['actor_id' => $actor, 'reason' => $reason, 'created_at' => now()]);
        });

        return response()->noContent();
    }

    private function publicVersion(int $form, bool $lock = false): object
    {
        abort_unless($this->responseAccess->form($form, $lock)->publication_status === 'published', 404);
        $version = $this->version($form);
        abort_unless($this->definition($version)['mode'] === 'public', 404);

        return $version;
    }

    public function index(Request $request, int $form): JsonResponse
    {
        $rows = $this->managementQuery($request, $form)->orderByDesc('responses.id')->paginate(25)
            ->through(function (object $row): object {
                $row->answers = json_decode($row->answers, true, flags: JSON_THROW_ON_ERROR);

                return $row;
            });

        return response()->json($rows)->header('Cache-Control', 'private, no-store');
    }

    public function export(Request $request, int $form): StreamedResponse
    {
        $query = $this->managementQuery($request, $form, export: true);
        $this->responseAccess->auditExport($this->sessions->current($request)['user']->id, $form);

        return response()->streamDownload(function () use ($query): void {
            $file = fopen('php://output', 'wb');
            fputcsv($file, ['response_id', 'version', 'submitted_at', 'edited_at', 'answers_json'], escape: '');
            foreach ($query->lazyById(250, 'responses.id', 'id') as $row) {
                fputcsv($file, [$row->id, $row->version, $row->submitted_at, $row->edited_at, $row->answers], escape: '');
            }
            fclose($file);
        }, 'form-responses.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function setAccess(Request $request, int $form, int $account): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $form, $account): void {
            abort_unless($current['state'] === 'completed' && in_array($current['role'], ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true)
                && $this->responseAccess->form($form, lock: true)->owner_id === $current['user']->id, 404);
            $input = $request->validate(['read' => ['required', 'boolean'], 'export' => ['required', 'boolean']]);
            $read = (bool) $input['read'];
            $export = (bool) $input['export'];
            abort_if($export && ! $read, 422);
            $table = DB::table('portal_form_response_access');
            $key = ['form_id' => $form, 'user_id' => $account];
            if (! $read) {
                $table->where($key)->delete();

                return;
            }
            abort_unless($account !== $current['user']->id && $this->accounts->activeAccounts()->where('users.id', $account)->exists(), 422);
            $table->updateOrInsert($key, ['can_export' => $export, 'granted_by' => $current['user']->id, 'updated_at' => now()]);
        });

        return response()->noContent();
    }

    private function managementQuery(Request $request, int $form, bool $export = false): Builder
    {
        $current = $this->sessions->current($request);
        $this->responseAccess->requireAccess($current, $form, $export);
        $filter = $request->validate([
            'version' => ['sometimes', 'required', 'integer', 'min:1'],
            'from' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'required', 'date_format:Y-m-d'],
        ]);

        return $this->responseAccess->responses($form, $filter);
    }

    private function version(int $form, ?int $id = null): object
    {
        $version = DB::table('portal_form_versions')->where('form_id', $form)->when($id !== null, fn (Builder $query) => $query->where('id', $id))
            ->latest('version_no')->first();
        abort_if($version === null, 404);

        return $version;
    }

    private function definition(object $version): array
    {
        return json_decode($version->definition, true, flags: JSON_THROW_ON_ERROR);
    }
}
