<?php

namespace App\Http\Controllers\Fixtures\Forms;

use App\Services\Fixtures\Forms\FormDefinition;
use App\Services\Fixtures\PortalPrincipal;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class FormController
{
    public function __construct(private PortalPrincipal $principal, private FormDefinition $definitions) {}

    public function store(Request $request)
    {
        $actor = $this->actor($request);
        $this->permit($actor, 'create');
        $id = DB::table('fixture_forms')->insertGetId(['owner_id' => $actor, 'draft' => $this->encode($this->definitions->read($request))]);

        return response()->json(['id' => $id], 201);
    }

    public function preview(Request $request, int $form): array
    {
        return $this->definitions->validateAnswers($request, $this->previewDefinition($request, $form));
    }

    public function previewDefinition(Request $request, int $form): array
    {
        $actor = $this->actor($request);
        $row = $this->form($form);
        $this->permitEditor($actor, $row);

        return $this->decode($row->draft);
    }

    public function draft(Request $request, int $form): array
    {
        $actor = $this->actor($request);
        $this->permitEditor($actor, $this->form($form));
        $definition = $this->definitions->read($request);
        DB::table('fixture_forms')->where('id', $form)->update(['draft' => $this->encode($definition)]);

        return $definition;
    }

    public function publish(Request $request, int $form)
    {
        $this->permit($this->actor($request), 'publish', $form);
        $version = DB::transaction(function () use ($form) {
            // First write obtains the SQLite writer lock before taking the draft snapshot.
            $updated = DB::table('fixture_forms')->where('id', $form)->increment('current_version', 1, ['open' => true]);
            abort_unless($updated === 1, 404);
            $row = $this->form($form);
            DB::table('fixture_form_versions')->insert(['form_id' => $form, 'version' => $row->current_version, 'definition' => $row->draft]);

            return $row->current_version;
        });

        return response()->json(['version' => $version], 201);
    }

    public function close(Request $request, int $form)
    {
        $this->permit($this->actor($request), 'publish', $form);
        $this->form($form);
        DB::table('fixture_forms')->where('id', $form)->update(['open' => false]);

        return response()->noContent();
    }

    public function fill(Request $request, int $form): array
    {
        $this->actor($request);
        $row = $this->form($form);
        abort_unless($row->open, 404);

        return ['version' => $row->current_version, 'definition' => $this->version($form, $row->current_version)];
    }

    public function submit(Request $request, int $form)
    {
        $actor = $this->actor($request);
        $row = $this->form($form);
        abort_unless($row->open, 404);
        $version = (int) $request->validate(['version' => 'required|integer|min:1'])['version'];
        $identity = ['form_id' => $form, 'account_id' => $actor];
        $existing = DB::table('fixture_form_responses')->where($identity)->first(['id', 'version']);
        if ($existing !== null) {
            abort_unless((int) $existing->version === $version, 409);

            return response()->json($existing);
        }
        abort_unless($version === (int) $row->current_version, 409);
        $answers = $this->definitions->validateAnswers($request, $this->version($form, $version))['answers'];
        [$id, $created] = DB::transaction(function () use ($form, $identity, $version, $answers) {
            $this->lockOpen($form, $version);
            $inserted = DB::table('fixture_form_responses')->insertOrIgnore($identity + [
                'version' => $version,
                'answers' => $this->encode($answers),
            ]);
            $saved = DB::table('fixture_form_responses')->where($identity)->first(['id', 'version']);
            abort_unless($saved !== null && (int) $saved->version === $version, 409);

            return [$saved->id, $inserted === 1];
        });

        return response()->json(['id' => $id, 'version' => $version], $created ? 201 : 200);
    }

    public function editResponse(Request $request, int $form, int $response): array
    {
        $actor = $this->actor($request);
        $query = DB::table('fixture_form_responses')->where(['id' => $response, 'form_id' => $form, 'account_id' => $actor]);
        $row = $query->first() ?? abort(404);
        $definition = $this->version($form, $row->version);
        abort_unless($definition['allow_edit'], 403);
        $answers = $this->definitions->validateAnswers($request, $definition)['answers'];
        DB::transaction(function () use ($form, $query, $answers) {
            $this->lockOpen($form);
            $query->update(['answers' => $this->encode($answers)]);
        });

        return ['id' => $response, 'version' => $row->version];
    }

    public function historicalDefinition(Request $request, int $form, int $version)
    {
        $this->permit($this->actor($request), 'read', $form);

        return response()->json(['version' => $version, 'definition' => $this->version($form, $version)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function responses(Request $request, int $form)
    {
        $query = $this->responseQuery($request, $form, 'read');
        $rows = $query->cursorPaginate(50)->through(function (object $row): object {
            $row->answers = $this->decode($row->answers);

            return $row;
        });

        return response()->json($rows)->header('Cache-Control', 'private, no-store');
    }

    public function export(Request $request, int $form)
    {
        $query = $this->responseQuery($request, $form, 'export');

        return response()->streamDownload(function () use ($query) {
            $stream = fopen('php://output', 'wb');
            try {
                fputcsv($stream, ['id', 'version', 'answers_json'], escape: '');
                foreach ($query->lazyById(100) as $row) {
                    // Answers stay in a JSON object/array cell, never an executable formula cell.
                    fputcsv($stream, [$row->id, $row->version, $row->answers], escape: '');
                }
            } finally {
                fclose($stream);
            }
        }, 'form-responses.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private function responseQuery(Request $request, int $form, string $ability): Builder
    {
        $this->permit($this->actor($request), $ability, $form);
        $this->form($form);
        $version = $request->validate(['version' => 'sometimes|required|integer|min:1'])['version'] ?? null;

        return DB::table('fixture_form_responses')->where('form_id', $form)
            ->select('id', 'version', 'answers')
            ->when($version !== null, fn (Builder $query) => $query->where('version', $version))->orderBy('id');
    }

    private function lockOpen(int $form, ?int $version = null): void
    {
        $query = DB::table('fixture_forms')->where(['id' => $form, 'open' => true]);
        if ($version !== null) {
            $query->where('current_version', $version);
        }
        // Serialize the subsequent response write with close/publish.
        abort_unless($query->update(['open' => true]) === 1, 409);
    }

    private function version(int $form, int $version): array
    {
        $value = DB::table('fixture_form_versions')->where(['form_id' => $form, 'version' => $version])->value('definition');

        return $this->decode($value ?? abort(404));
    }

    private function actor(Request $request): int
    {
        abort_unless(is_array(config('app.form_fixture')) && DB::connection()->getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:', 404);

        return $this->principal->resolve($request)[0];
    }

    private function permit(int $actor, string $ability, ?int $form = null): void
    {
        $fixture = config('app.form_fixture');
        $ids = $form === null ? ($fixture[$ability] ?? null) : ($fixture['forms'][$form][$ability] ?? null);
        abort_unless(is_array($ids) && in_array($actor, $ids, true), 403);
    }

    private function permitEditor(int $actor, object $row): void
    {
        if ($actor !== (int) $row->owner_id) {
            $this->permit($actor, 'draft', (int) $row->id);
        }
    }

    private function form(int $id): object
    {
        return DB::table('fixture_forms')->find($id) ?? abort(404);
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
