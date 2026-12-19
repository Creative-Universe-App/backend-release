<?php

namespace App\Services\Portal;

use App\Services\Development\AdminIdentity;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PortalProfileChanges
{
    public function __construct(private DeviceSessionRegistry $devices, private PortalNameCorrection $names) {}

    public function replacePhoto(PortalActor $current, Closure $validate): void
    {
        PortalAccountAccess::requireCompleted($current);
        $file = $validate();
        $bytes = file_get_contents($file->getRealPath());
        abort_if($bytes === false || $bytes === '', 422);
        $mime = $file->getMimeType();
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true), 422);
        DB::table('portal_profile_photos')->updateOrInsert(['user_id' => $current->user->id], [
            'mime_type' => $mime, 'encoded_contents' => base64_encode($bytes),
            'content_hash' => hash('sha256', $bytes), 'updated_at' => now(),
        ]);
        $this->devices->audit('portal_photo_updated', $current->user->id, $current->provider);
    }

    public function removePhoto(PortalActor $current): void
    {
        PortalAccountAccess::requireCompleted($current);
        if (DB::table('portal_profile_photos')->where('user_id', $current->user->id)->delete() > 0) {
            $this->devices->audit('portal_photo_removed', $current->user->id, $current->provider);
        }
    }

    public function updateProfile(PortalActor $current, Closure $validate): array
    {
        PortalAccountAccess::requireCompleted($current);
        $rules = in_array($current->roleValue(), [PortalRole::Member->value, PortalRole::Admin->value], true)
            ? ['name' => ['required', 'string', 'max:150']]
            : ['whatsapp_number' => ['required', 'string', 'regex:/^\+[1-9][0-9]{6,14}$/D']];
        $data = $validate($rules);
        $user = $current->user->id;
        $profile = $this->profileFields($current);
        if ($current->role === PortalRole::Member && isset($data['name']) && ! $this->names->matchesFormatting($profile['name'], $data['name'])) {
            throw ValidationException::withMessages(['name' => 'The name must match the current profile.']);
        }
        if (array_intersect_key($profile, $data) !== $data) {
            DB::table('users')->where('id', $user)->update($data + ['updated_at' => now()]);
            $this->devices->audit('portal_profile_updated', $user, $current->provider);
        }

        return array_replace($profile, $data);
    }

    public function savePreferences(PortalActor $current, Closure $validate): array
    {
        PortalAccountAccess::requireCompleted($current);
        $preferences = $validate() + ['language_code' => 'id'];
        DB::table('user_preferences')->upsert([
            $preferences + ['user_id' => $current->user->id, 'updated_at' => now()],
        ], ['user_id'], ['theme', 'language_code', 'updated_at']);

        return $preferences;
    }

    public function profileFields(PortalActor $current): array
    {
        $id = $current->user->id;
        $profile = DB::table('users')->leftJoin('departments', 'departments.id', '=', 'users.department_id')
            ->where('users.id', $id)->first(['users.id', 'users.name', 'users.email', 'users.whatsapp_number',
                'departments.code as department_code', 'departments.name as department_name']);
        abort_if($profile === null, 401);
        $username = DB::table('auth_identities')->where(['user_id' => $id, 'provider' => $current->provider])->value('username');

        return (array) $profile + [
            'username' => $username, 'role' => $current->roleValue(), 'provider' => $current->provider,
            'can_change_password' => $current->role === PortalRole::Admin && $current->provider === 'local'
                && config('app.development_password_change') === true && app(AdminIdentity::class)->canChangePassword($id),
            'photo_url' => DB::table('portal_profile_photos')->where('user_id', $id)->exists()
                ? url('/api/portal/account/photo') : null,
        ];
    }

    public function preferences(PortalActor $actor): array|object
    {
        $current = PortalAccountAccess::requireCompleted($actor);
        $preferences = DB::table('user_preferences')->where('user_id', $current->user->id)->first(['theme', 'language_code']);

        return $preferences ?? ['theme' => 'auto', 'language_code' => 'id'];
    }

    public function transferDepartments(PortalActor $actor): array
    {
        $current = PortalAccountAccess::requireCompleted($actor);
        abort_unless($current->role === PortalRole::Member && $current->provider === 'doran', 403);

        return ['departments' => DB::table('departments')->where('is_active', true)
            ->where('code', '!=', 'creative')->orderBy('name')->get(['code', 'name'])];
    }
}
