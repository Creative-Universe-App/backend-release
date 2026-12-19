<?php

namespace App\Services\Retail;

use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use Closure;
use Illuminate\Support\Facades\DB;

final class RetailKvFiles
{
    public function __construct(private RetailKvAccess $access, private RetailKvEvents $events) {}

    public function upload(PortalActor $current, int $task, Closure $validate): array
    {
        $row = $this->access->visible($current->toSessionArray())->where('id', $task)->lockForUpdate()->first();
        abort_if($row === null, 404);
        $data = $validate();
        $actor = $current->user->id;
        $manager = $current->role === PortalRole::Manager;
        $assigned = DB::table('retail_kv_people')->where(['task_id' => $task, 'user_id' => $actor, 'role' => 'designer'])->exists();
        $canUpload = match ($data['kind']) {
            'support' => $manager,
            'proof' => $current->isCreativeLeader(),
            default => $assigned && $current->role === PortalRole::CreativeDesigner,
        };
        abort_unless($canUpload, 403);
        $file = $data['file'];
        $name = $file->getClientOriginalName();
        abort_if($name === '' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/', $name), 422, 'The file name is invalid.');
        $bytes = file_get_contents($file->getRealPath());
        abort_if($bytes === false || $bytes === '', 422);
        $key = ['task_id' => $task, 'upload_key' => strtolower($data['key'])];
        $hash = hash('sha256', $bytes);
        $existing = DB::table('retail_kv_files')->where($key)->lockForUpdate()->first();
        if ($existing !== null) {
            abort_unless($existing->uploader_id === $actor && $existing->kind === $data['kind'] && hash_equals($existing->content_hash, $hash)
                && $existing->name === $name, 409);
            $stored = base64_decode($existing->encoded_contents, true);
            abort_unless($stored !== false && hash_equals($existing->content_hash, hash('sha256', $stored)), 409, 'The stored file failed its integrity check.');

            return [['id' => $existing->id, 'version' => $existing->version], false];
        }
        abort_if($row->status === RetailKvStatus::Cancelled->value || ($row->status === RetailKvStatus::Sent->value && $data['kind'] !== 'proof'), 409);
        abort_if($data['kind'] === 'draft' && $row->status !== RetailKvStatus::Pending->value, 409);
        abort_if($data['kind'] === 'design' && ! in_array($row->status, [RetailKvStatus::Designing->value, RetailKvStatus::DesignApproved->value], true), 409);
        $last = DB::table('retail_kv_files')->where(['task_id' => $task, 'kind' => $data['kind']])->orderByDesc('version')->lockForUpdate()->value('version');
        $version = 1 + (int) $last;
        $id = DB::table('retail_kv_files')->insertGetId($key + [
            'uploader_id' => $actor, 'kind' => $data['kind'], 'version' => $version,
            'name' => $name, 'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'encoded_contents' => base64_encode($bytes), 'content_hash' => $hash, 'created_at' => now(),
        ]);
        $this->events->record($task, $actor, 'file_uploaded', ['file_id' => $id, 'kind' => $data['kind'], 'version' => $version]);

        return [['id' => $id, 'version' => $version], true];
    }

    public function download(PortalActor $current, int $task, int $file): array
    {
        abort_unless($this->access->visible($current->toSessionArray())->where('id', $task)->exists(), 404);
        $row = DB::table('retail_kv_files')->where('task_id', $task)->find($file);
        abort_if($row === null, 404);

        $bytes = base64_decode($row->encoded_contents, true);
        abort_if($bytes === false || ! hash_equals($row->content_hash, hash('sha256', $bytes)), 500, 'The stored file failed its integrity check.');

        return [$bytes, $row->mime_type];
    }
}
