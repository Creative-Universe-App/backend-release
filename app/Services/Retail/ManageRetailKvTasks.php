<?php

namespace App\Services\Retail;

use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use Closure;
use Illuminate\Support\Facades\DB;

final class ManageRetailKvTasks
{
    public const REPORT_PERMISSION = 'retail.performance.view';

    public function __construct(
        private PortalAccountAccess $accounts,
        private RetailKvEvents $events,
        private RetailBranchChanges $branches,
    ) {}

    public function create(PortalActor $current, Closure $validate): array
    {
        $actor = $this->manager($current);
        $data = $validate();
        $assignees = array_map(intval(...), $data['assignees']);
        $cc = array_map(intval(...), $data['cc'] ?? []);
        sort($assignees);
        sort($cc);
        $values = [
            'store_id' => isset($data['store_id']) ? (int) $data['store_id'] : null, 'vendor_id' => (int) $data['vendor_id'],
            'title' => $data['title'] ?? null, 'vendor_pic' => $data['vendor_pic'] ?? null, 'deadline' => $data['deadline'] ?? null,
        ];
        $fingerprint = hash('sha256', json_encode([$values, $data['branch'] ?? null, $assignees, $cc], JSON_THROW_ON_ERROR));
        $key = ['created_by' => $actor, 'create_key' => strtolower($data['key'])];
        $existing = DB::table('retail_kv_tasks')->where($key)->lockForUpdate()->first();
        if ($existing !== null) {
            abort_unless(hash_equals($existing->fingerprint, $fingerprint), 409);

            return ['id' => $existing->id, 'created' => false];
        }
        $this->validatePeople($assignees, $cc);
        if (isset($data['branch'])) {
            $result = $this->branches->createBranch($data['branch'], $actor);
            if ($result['branch'] === null) {
                return ['candidates' => $result['candidates']];
            }
            $values['store_id'] = $result['branch']->id;
        }
        $id = DB::table('retail_kv_tasks')->insertGetId($key + $values + ['fingerprint' => $fingerprint, 'created_at' => now(), 'updated_at' => now()]);
        $this->replacePeople($id, 'designer', $assignees);
        $this->replacePeople($id, 'cc', $cc);
        $this->events->record($id, $actor, 'created', $values + ['assignees' => $assignees, 'cc' => $cc]);

        return ['id' => $id, 'created' => true];
    }

    public function updatePeople(PortalActor $current, int $task, Closure $validate): int
    {
        $actor = $this->manager($current);
        $row = DB::table('retail_kv_tasks')->where('id', $task)->lockForUpdate()->first();
        abort_if($row === null, 404);
        $data = $validate();
        abort_if($data === [], 422);
        $assignees = array_map(intval(...), $data['assignees'] ?? []);
        $cc = array_map(intval(...), $data['cc'] ?? []);
        sort($assignees);
        sort($cc);
        $this->validatePeople($assignees, $cc);
        $changes = [];
        foreach (['assignees' => 'designer', 'cc' => 'cc'] as $field => $role) {
            if (array_key_exists($field, $data)) {
                $next = $field === 'cc' ? $cc : $assignees;
                $previous = DB::table('retail_kv_people')->where(['task_id' => $task, 'role' => $role])
                    ->orderBy('user_id')->pluck('user_id')->all();
                if ($previous !== $next) {
                    $this->replacePeople($task, $role, $next);
                    $changes[$field] = ['before' => $previous, 'after' => $next];
                }
            }
        }
        if ($changes !== []) {
            $this->events->record($task, $actor, 'people_changed', $changes);
        }

        return $task;
    }

    public function changeReportAccess(PortalActor $current, int $account, Closure $validate): void
    {
        $actor = $this->manager($current);
        $input = $validate();
        abort_if(DB::table('users')->where('id', $account)->lockForUpdate()->value('id') === null, 404);
        $active = $this->accounts->activePermission($account, self::REPORT_PERMISSION);
        $existing = (clone $active)->lockForUpdate()->value('id');
        $grant = (bool) $input['granted'];
        if ($grant === ($existing !== null)) {
            return;
        }
        if ($grant) {
            abort_unless($this->accounts->activeAccounts()->where('users.id', $account)->exists(), 409);
            DB::table('user_permissions')->insert(['user_id' => $account, 'permission' => self::REPORT_PERMISSION, 'granted_by_user_id' => $actor, 'granted_at' => now()]);
        } else {
            $active->update(['ended_at' => now()]);
        }
        $this->accounts->auditAdministration($account, $actor, $grant ? 'permission_granted' : 'permission_revoked', ['permission' => self::REPORT_PERMISSION, 'granted' => $grant]);
    }

    private function manager(PortalActor $current): int
    {
        abort_unless($current->state === PortalAccessState::Completed && $current->role === PortalRole::Manager, 403);
        DB::table('users')->where('id', $current->user->id)->lockForUpdate()->value('id');

        return $current->user->id;
    }

    private function validatePeople(array $assignees, array $cc): void
    {
        abort_unless($this->accounts->activeAccounts()->whereIn('users.id', $assignees)->where('user_roles.role', PortalRole::CreativeDesigner->value)->count() === count($assignees), 422);
        abort_unless($this->accounts->activeAccounts()->whereIn('users.id', $cc)->count() === count($cc), 422);
    }

    private function replacePeople(int $task, string $role, array $users): void
    {
        DB::table('retail_kv_people')->where(['task_id' => $task, 'role' => $role])->delete();
        foreach ($users as $user) {
            DB::table('retail_kv_people')->insert(['task_id' => $task, 'user_id' => $user, 'role' => $role]);
        }
    }
}
