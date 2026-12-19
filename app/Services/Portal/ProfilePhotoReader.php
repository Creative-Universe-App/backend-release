<?php

namespace App\Services\Portal;

use Illuminate\Support\Facades\DB;

final class ProfilePhotoReader
{
    /** @return array{bytes: string, mimeType: string}|null */
    public function read(int $userId): ?array
    {
        $photo = DB::table('portal_profile_photos')->where('user_id', $userId)->first();
        if ($photo === null) {
            return null;
        }

        $bytes = base64_decode($photo->encoded_contents, true);
        if ($bytes === false || ! hash_equals($photo->content_hash, hash('sha256', $bytes))) {
            throw new CorruptProfilePhotoException;
        }

        return ['bytes' => $bytes, 'mimeType' => $photo->mime_type];
    }
}
