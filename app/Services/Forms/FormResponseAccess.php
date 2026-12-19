<?php

namespace App\Services\Forms;

use App\Services\Portal\CreativeRoleGroups;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class FormResponseAccess
{
    public function requireAccess(array $current, int $form, bool $export): void
    {
        abort_unless($current['state'] === 'completed', 404);
        $actor = $current['user']->id;
        $owner = $this->form($form)->owner_id === $actor && in_array($current['role'], ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true);
        $grant = DB::table('portal_form_response_access')->where(['form_id' => $form, 'user_id' => $actor]);
        abort_unless($owner || $grant->when($export, fn (Builder $query) => $query->where('can_export', true))->exists(), 404);
    }

    public function responses(int $form, array $filter): Builder
    {
        return DB::table('portal_form_responses as responses')->join('portal_form_versions as versions', 'versions.id', '=', 'responses.version_id')
            ->where('responses.form_id', $form)
            ->when(isset($filter['version']), fn (Builder $query) => $query->where('versions.version_no', $filter['version']))
            ->when(isset($filter['from']), fn (Builder $query) => $query->whereDate('responses.submitted_at', '>=', $filter['from']))
            ->when(isset($filter['to']), fn (Builder $query) => $query->whereDate('responses.submitted_at', '<=', $filter['to']))
            ->select(['responses.id', 'versions.version_no as version', 'responses.answers', 'responses.submitted_at', 'responses.edited_at']);
    }

    public function form(int $form, bool $lock = false): object
    {
        $draft = DB::table('portal_form_drafts')->where('id', $form)->when($lock, fn (Builder $query) => $query->lockForUpdate())->first();
        abort_if($draft === null, 404);

        return $draft;
    }

    public function auditExport(int $actor, int $form): void
    {
        DB::table('portal_form_response_exports')->insert([
            'form_id' => $form, 'actor_id' => $actor, 'created_at' => now(),
        ]);
    }
}
