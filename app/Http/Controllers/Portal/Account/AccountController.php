<?php

namespace App\Http\Controllers\Portal\Account;

use App\Http\Responses\ProfilePhotoResponse;
use App\Services\Development\AdminIdentity;
use App\Services\Portal\DeviceSessionRegistry;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalProfileChanges;
use App\Services\Portal\PortalSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AccountController
{
    public function __construct(private PortalSession $sessions, private DeviceSessionRegistry $devices, private ProfilePhotoResponse $photos, private PortalProfileChanges $profileChanges) {}

    public function profile(Request $request): JsonResponse
    {
        $current = PortalAccountAccess::requireCompleted($this->sessions->currentActor($request));

        return response()->json($this->profileChanges->profileFields($current));
    }

    public function photo(Request $request): Response
    {
        $current = PortalAccountAccess::requireCompleted($this->sessions->currentActor($request));

        return $this->photos->forUser($current->user->id);
    }

    public function replacePhoto(Request $request): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->profileChanges->replacePhoto($actor, fn () => $request->validate(['photo' => ['required', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp']])['photo']));

        return response()->noContent();
    }

    public function removePhoto(Request $request): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->profileChanges->removePhoto($actor));

        return response()->noContent();
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $profile = $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->profileChanges->updateProfile($actor, fn (array $rules) => $this->validateProfile($request, $rules)));

        return response()->json($profile);
    }

    public function changePassword(Request $request, AdminIdentity $identities): Response
    {
        $identities->changePortalPassword($this->sessions->currentActor($request), fn () => $this->validatePasswordFields($request));
        $this->sessions->forget($request);

        return response()->noContent();
    }

    public function resetAdminPassword(Request $request, int $account, AdminIdentity $identities): Response
    {
        $identities->resetPortalPassword($this->sessions->currentActor($request), $account, fn () => $request->validate([
            'new_password' => ['required', 'string'],
            'reason' => ['required', 'string', 'max:1000'],
        ]));

        return response()->noContent();
    }

    public function localAdmins(Request $request): JsonResponse
    {
        return response()->json(app(AdminIdentity::class)->localPortalAdmins($this->sessions->currentActor($request), fn () => $request->validate(['q' => ['sometimes', 'required', 'string', 'max:150']])))
            ->header('Cache-Control', 'private, no-store');
    }

    public function preferences(Request $request): JsonResponse
    {
        return response()->json($this->profileChanges->preferences($this->sessions->currentActor($request)));
    }

    public function departments(Request $request): JsonResponse
    {
        return response()->json($this->profileChanges->transferDepartments($this->sessions->currentActor($request)));
    }

    public function savePreferences(Request $request): JsonResponse
    {
        $preferences = $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->profileChanges->savePreferences($actor, fn () => $request->validate([
            'theme' => ['required', Rule::in(['auto', 'light', 'dark'])],
            'language_code' => ['sometimes', 'required', Rule::in(['id'])],
        ])));

        return response()->json($preferences);
    }

    public function devices(Request $request): JsonResponse
    {
        $current = PortalAccountAccess::requireCompleted($this->sessions->currentActor($request));

        return response()->json(['current_device_id' => $current->device, 'devices' => $this->devices->devices($current->user->id)]);
    }

    public function revokeDevice(Request $request, int $device): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->devices->revokeDevice($actor, $device));

        return response()->noContent();
    }

    public function logoutAll(Request $request): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->devices->logoutAll($actor, fn () => $request->validate(['confirm' => ['required', 'accepted']])));
        $this->sessions->forget($request);

        return response()->noContent();
    }

    public function history(Request $request): JsonResponse
    {
        return response()->json($this->devices->historyForActor($this->sessions->currentActor($request), fn () => $request->query('type') === 'sign-in'));
    }

    private function validateProfile(Request $request, array $rules): array
    {
        if (array_diff_key($request->all(), $rules) !== []) {
            throw ValidationException::withMessages(['profile' => 'Send only the fields editable by this account.']);
        }

        return $request->validate($rules);
    }

    private function validatePasswordFields(Request $request): array
    {
        if (array_diff_key($request->all(), ['current_password' => true, 'new_password' => true]) !== []) {
            throw ValidationException::withMessages(['password' => 'Send only password fields.']);
        }

        return $request->validate(['current_password' => ['required', 'string'], 'new_password' => ['required', 'string']]);
    }
}
