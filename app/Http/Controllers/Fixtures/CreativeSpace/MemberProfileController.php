<?php

namespace App\Http\Controllers\Fixtures\CreativeSpace;

use App\Services\Fixtures\PortalPrincipal;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class MemberProfileController
{
    public function __construct(private PortalPrincipal $principal) {}

    public function index(Request $request): JsonResponse
    {
        $this->viewer($request);

        return $this->privateJson(['members' => $this->profiles()->orderBy('users.id')->get()->map($this->project(...))]);
    }

    public function showcase(Request $request, int $member): JsonResponse
    {
        $this->viewer($request);
        $profile = $this->profiles()->where('users.id', $member)->first();
        abort_if($profile === null, 404);

        return $this->privateJson(['member' => $this->project($profile)]);
    }

    public function history(Request $request, int $member): JsonResponse
    {
        // Cross-account history and report access are not part of this fixture policy.
        abort_unless($this->viewer($request) === $member, 403);
        $periods = DB::table('creative_memberships')->where('user_id', $member)
            ->orderBy('started_at')->orderBy('id')->get(['started_at', 'ended_at']);

        return $this->privateJson(['user_id' => $member, 'periods' => $periods]);
    }

    public function photo(Request $request, int $member): Response
    {
        $this->viewer($request);
        $photo = $this->activeMembers()->where('users.id', $member)
            ->join('fixture_profile_photos', 'fixture_profile_photos.user_id', '=', 'users.id')
            ->first(['mime_type', 'encoded_contents']);
        abort_unless($photo !== null && in_array($photo->mime_type, ['image/png', 'image/jpeg'], true), 404);
        $bytes = base64_decode($photo->encoded_contents, true);
        abort_if($bytes === false || $bytes === '', 404);

        return response($bytes, 200, [
            'Content-Type' => $photo->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function viewer(Request $request): int
    {
        [$id, , $provider] = $this->principal->resolve($request);
        abort_unless($provider === 'doran' && $this->activeMembers()->where('users.id', $id)->exists(), 403);

        return $id;
    }

    private function activeMembers(): Builder
    {
        return DB::table('users')->join('departments', 'departments.id', '=', 'users.department_id')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('onboarding_states', 'onboarding_states.user_id', '=', 'users.id')
            ->where('departments.code', 'creative')->where('onboarding_states.status', 'completed')
            ->where('user_roles.access_enabled', true)->where('user_roles.role', '<>', 'member')
            ->whereIn('user_roles.role', PortalPrincipal::DORAN_ROLES)
            ->whereExists(DB::table('auth_identities')->whereColumn('auth_identities.user_id', 'users.id')->where('provider', 'doran'))
            ->whereExists(DB::table('creative_memberships')->whereColumn('creative_memberships.user_id', 'users.id')
                ->whereColumn('creative_memberships.role', 'user_roles.role')->where('started_at', '<=', now())->whereNull('ended_at'));
    }

    private function profiles(): Builder
    {
        return $this->activeMembers()
            ->leftJoin('fixture_creative_profiles', 'fixture_creative_profiles.user_id', '=', 'users.id')
            ->select('users.id', 'users.name', 'job_title', 'specializations')
            ->addSelect(['photo_owner' => DB::table('fixture_profile_photos')->whereColumn('fixture_profile_photos.user_id', 'users.id')->select('user_id')]);
    }

    private function project(object $row): array
    {
        $specializations = json_decode($row->specializations ?? '[]', true);

        return [
            'id' => $row->id,
            'name' => $row->name,
            'job_title' => $row->job_title,
            'specializations' => is_array($specializations) && array_is_list($specializations)
                ? array_values(array_filter($specializations, is_string(...))) : [],
            'photo_url' => $row->photo_owner === null ? null : route('fixture.creative-space.photo', ['member' => $row->id], false),
        ];
    }

    private function privateJson(array $payload): JsonResponse
    {
        return response()->json($payload, headers: ['Cache-Control' => 'private, no-store']);
    }
}
