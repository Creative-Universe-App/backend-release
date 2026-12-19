<?php

namespace App\Http\Controllers\Portal\CreativeSpace;

use App\Http\Responses\ProfilePhotoResponse;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MemberProfileController
{
    private const CREATIVE_ROLES = [...CreativeRoleGroups::CREATIVE_LEADERS, ...CreativeRoleGroups::CREATIVE_AGENTS];

    public function __construct(private PortalSession $sessions, private PortalAccountAccess $accounts, private ProfilePhotoResponse $photos) {}

    public function index(Request $request): JsonResponse
    {
        $this->requireCreative($this->sessions->current($request));
        $input = $request->validate(['q' => ['sometimes', 'required', 'string', 'max:150']]);
        $profiles = $this->members()->when(isset($input['q']), fn (Builder $query) => $query->whereLike('users.name', '%'.$input['q'].'%'))
            ->orderBy('users.name')->orderBy('users.id')->paginate(25, $this->profileColumns());

        return response()->json($profiles->through($this->profile(...)));
    }

    public function showcase(Request $request, int $member): JsonResponse
    {
        $this->requireCreative($this->sessions->current($request));
        $profile = $this->members()->where('users.id', $member)->first($this->profileColumns());
        abort_if($profile === null, 404);

        return response()->json(['member' => $this->profile($profile)]);
    }

    public function photo(Request $request, int $member): Response
    {
        $this->requireCreative($this->sessions->current($request));
        abort_unless($this->members()->where('users.id', $member)->exists(), 404);

        return $this->photos->forUser($member);
    }

    public function history(Request $request, int $member): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed', 403);
        $role = $current['role'];
        $own = $member === $current['user']->id && in_array($role, self::CREATIVE_ROLES, true);
        abort_unless($own || in_array($role, ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true), 403);
        $periods = DB::table('creative_memberships')->where('user_id', $member)
            ->when(! $own && $role === 'spv', fn (Builder $query) => $query->where('role', 'creative_designer'));
        abort_unless($periods->exists(), 404);

        return response()->json($periods->orderBy('started_at')->orderBy('id')->paginate(25, ['user_id', 'role', 'started_at', 'ended_at']));
    }

    public function rename(Request $request, int $member): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $member): JsonResponse {
            abort_unless($current['state'] === 'completed' && in_array($current['role'], ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true), 403);
            $profile = $this->members()->where('users.id', $member)->lockForUpdate()->first([...$this->profileColumns(), 'user_roles.role']);
            abort_if($profile === null, 404);
            abort_unless($this->accounts->canManage($current['role'], $profile->role)
                && ($current['role'] !== 'spv' || $profile->role === 'creative_designer'), 403);
            if (array_diff_key($request->all(), ['name' => true]) !== []) {
                throw ValidationException::withMessages(['profile' => 'Send only editable profile fields.']);
            }
            $name = $request->validate(['name' => ['required', 'string', 'max:150']])['name'];
            if ($name !== $profile->name) {
                DB::table('users')->where('id', $member)->update(['name' => $name, 'updated_at' => now()]);
                $this->accounts->auditAdministration($member, $current['user']->id, 'creative_name_updated', [
                    'name' => ['before' => $profile->name, 'after' => $name],
                ]);
                $profile->name = $name;
            }

            return response()->json(['member' => $this->profile($profile)]);
        });
    }

    public function updateWorkProfile(Request $request, int $member): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $member): JsonResponse {
            abort_unless($current['state'] === 'completed' && $current['role'] === 'manager', 403);
            $catalog = config('app.development_creative_profile_specializations');
            abort_unless(is_array($catalog) && $catalog !== [], 503);
            $profile = $this->members()->where('users.id', $member)->lockForUpdate()->first([...$this->profileColumns(), 'user_roles.role']);
            abort_if($profile === null, 404);
            abort_unless($this->accounts->canManage($current['role'], $profile->role), 403);
            $input = $request->validate(['job_title' => ['present', 'nullable', 'string', 'max:120'], 'specializations' => ['present', 'array', 'list', 'max:20'],
                'specializations.*' => ['required', 'string', 'distinct', Rule::in($catalog)], 'availability' => ['present', 'nullable', 'in:available,unavailable']]);
            sort($input['specializations'], SORT_STRING);
            $previous = ['job_title' => $profile->job_title, 'specializations' => json_decode($profile->specializations ?? '[]', true, flags: JSON_THROW_ON_ERROR), 'availability' => $profile->availability];
            $next = ['job_title' => $input['job_title'], 'specializations' => $input['specializations'], 'availability' => $input['availability']];
            if ($previous !== $next) {
                $nextStored = array_replace($next, ['specializations' => json_encode($next['specializations'], JSON_THROW_ON_ERROR)]);
                DB::table('creative_work_profiles')->updateOrInsert(['user_id' => $member], $nextStored + ['updated_at' => now()]);
                $this->accounts->auditAdministration($member, $current['user']->id, 'creative_work_profile_updated', ['before' => $previous, 'after' => $next]);
                $profile = (object) array_replace((array) $profile, $nextStored);
            }

            return response()->json(['member' => $this->profile($profile) + ['availability' => $next['availability']]])->header('Cache-Control', 'private, no-store');
        });
    }

    private function members(): Builder
    {
        return $this->accounts->activeAccounts()->leftJoin('portal_profile_photos', 'portal_profile_photos.user_id', '=', 'users.id')
            ->leftJoin('creative_work_profiles', 'creative_work_profiles.user_id', '=', 'users.id')
            ->whereIn('user_roles.role', self::CREATIVE_ROLES);
    }

    private function profileColumns(): array
    {
        return ['users.id', 'users.name', 'portal_profile_photos.user_id as photo_owner', 'creative_work_profiles.job_title',
            'creative_work_profiles.specializations', 'creative_work_profiles.availability'];
    }

    private function requireCreative(array $current): void
    {
        abort_unless($current['state'] === 'completed' && in_array($current['role'], self::CREATIVE_ROLES, true), 403);
    }

    private function profile(object $member): array
    {
        return [
            'id' => $member->id,
            'name' => $member->name,
            'job_title' => $member->job_title,
            'specializations' => json_decode($member->specializations ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            'photo_url' => $member->photo_owner === null ? null : url('/api/portal/creative-space/showcase/'.$member->id.'/photo'),
        ];
    }
}
