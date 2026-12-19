<?php

namespace App\Http\Controllers\Fixtures\Auth;

use App\Services\Fixtures\PortalPrincipal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PortalController
{
    private const PHOTO_URL = '/api/auth/account/photo';

    private const MODULES = [
        'account' => ['path' => '/api/auth/account', 'roles' => null],
        'admin' => ['path' => '/api/auth/home/modules/admin', 'roles' => ['admin']],
        'support' => ['path' => '/api/auth/home/modules/support', 'roles' => null],
    ];

    public function __construct(private PortalPrincipal $portalPrincipal) {}

    public function home(Request $request): JsonResponse
    {
        [, $role] = $this->principal($request);
        $modules = [];
        foreach (self::MODULES as $code => $entry) {
            if ($entry['roles'] === null || in_array($role, $entry['roles'], true)) {
                $modules[$code] = $entry['path'];
            }
        }

        return $this->privateJson(['role' => $role, 'modules' => (object) $modules]);
    }

    public function module(Request $request, string $module): JsonResponse
    {
        [, $role] = $this->principal($request);
        $entry = self::MODULES[$module] ?? null;
        abort_if($entry === null, 404);
        abort_unless($entry['roles'] === null || in_array($role, $entry['roles'], true), 403);

        $links = match ($module) {
            'support' => ['guides' => '/api/support/guides', 'tickets' => '/api/support/tickets'],
            'admin' => ['queue' => '/api/support/queue', 'login_queue' => '/api/support/login-queue', 'operations' => '/api/support/operations'],
            default => [],
        };

        return $this->privateJson(['module' => $module, 'role' => $role, 'links' => $links]);
    }

    public function account(Request $request): JsonResponse
    {
        return $this->profile(...$this->principal($request));
    }

    public function updateAccount(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            [$id, $role, $provider] = $this->principal($request);
            $rules = [
                'name' => ['sometimes', 'required', 'string', 'max:150'],
                'whatsapp_number' => ['sometimes', 'required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/D'],
            ];
            if ($request->all() === [] || array_diff_key($request->all(), $rules) !== []) {
                throw ValidationException::withMessages(['profile' => 'Send only editable profile fields.']);
            }
            abort_unless($provider === 'doran', 403);
            abort_if($request->has('name') && $role !== 'member', 403);
            abort_if($request->has('whatsapp_number') && $role === 'member', 403);
            $input = $request->validate($rules);
            DB::table('users')->where('id', $id)->update($input + ['updated_at' => now()]);

            return $this->profile($id, $role, $provider);
        });
    }

    private function profile(int $id, string $role, string $provider): JsonResponse
    {
        $profile = DB::table('users')->leftJoin('departments', 'departments.id', '=', 'users.department_id')
            ->where('users.id', $id)->first(['users.id', 'users.name', 'users.email', 'users.whatsapp_number', 'departments.code as department_code']);
        abort_if($profile === null, 401);
        $identities = DB::table('auth_identities')->where('user_id', $id)->where('provider', $provider)->limit(2)->pluck('username');
        abort_unless($identities->count() === 1, 403);

        return $this->privateJson((array) $profile + [
            'role' => $role, 'provider' => $provider, 'username' => $identities->first(),
            'photo_url' => DB::table('fixture_profile_photos')->where('user_id', $id)->exists() ? self::PHOTO_URL : null,
        ]);
    }

    public function photo(Request $request): Response
    {
        [$id] = $this->principal($request);
        $photo = DB::table('fixture_profile_photos')->where('user_id', $id)->first();
        abort_if($photo === null, 404);

        return response(base64_decode($photo->encoded_contents, true), 200, [
            'Content-Type' => $photo->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function replacePhoto(Request $request): Response
    {
        DB::transaction(function () use ($request): void {
            [$id] = $this->principal($request);
            $photo = $request->validate([
                'photo' => ['required', 'file', 'mimetypes:image/png,image/jpeg', 'max:512', 'dimensions:max_width=2048,max_height=2048'],
            ])['photo'];
            $contents = $photo->get();
            abort_if($contents === false || $contents === '', 422);
            DB::table('fixture_profile_photos')->upsert([
                'user_id' => $id, 'mime_type' => $photo->getMimeType(), 'encoded_contents' => base64_encode($contents),
            ], ['user_id'], ['mime_type', 'encoded_contents']);
        });

        return response()->noContent();
    }

    public function removePhoto(Request $request): Response
    {
        DB::transaction(function () use ($request): void {
            [$id] = $this->principal($request);
            DB::table('fixture_profile_photos')->where('user_id', $id)->delete();
        });

        return response()->noContent();
    }

    private function principal(Request $request): array
    {
        return $this->portalPrincipal->resolve($request);
    }

    private function privateJson(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
