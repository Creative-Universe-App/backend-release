<?php

namespace App\Http\Responses;

use App\Services\Portal\CorruptProfilePhotoException;
use App\Services\Portal\ProfilePhotoReader;
use Illuminate\Http\Response;

final class ProfilePhotoResponse
{
    public function __construct(private ProfilePhotoReader $photos) {}

    public function forUser(int $userId): Response
    {
        try {
            $photo = $this->photos->read($userId);
        } catch (CorruptProfilePhotoException) {
            abort(500);
        }
        abort_if($photo === null, 404);

        return response($photo['bytes'], 200, [
            'Content-Type' => $photo['mimeType'], 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
