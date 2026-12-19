<?php

namespace App\Services\Doran;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class HttpDoranLogin implements DoranLoginPort
{
    public function verify(#[\SensitiveParameter] string $username, #[\SensitiveParameter] string $password): array
    {
        $url = config('app.doran_api_url');
        $key = config('app.doran_api_key');
        $subjectField = config('app.doran_api_subject_field');

        if ($url !== 'https://api.doran.id/api/dorangroup/login'
            || ! is_string($key) || $key === ''
            || ! is_string($subjectField) || $subjectField === '') {
            return ['status' => 'unavailable'];
        }

        try {
            $response = Http::acceptJson()
                ->asForm()
                ->withoutRedirecting()
                ->connectTimeout(3)
                ->timeout(8)
                ->withQueryParameters(['X-API-KEY' => $key])
                ->post($url, [
                    'username' => $username,
                    'password' => $password,
                    'X-API-KEY' => $key,
                    'from' => 'creative',
                ]);
        } catch (ConnectionException) {
            return ['status' => 'unavailable'];
        }

        if (! $response->successful()) {
            return ['status' => 'unavailable'];
        }

        $status = $response->json('status');
        if ($status === false) {
            return ['status' => 'rejected'];
        }
        if ($status !== true && $status !== 'success') {
            return ['status' => 'unavailable'];
        }

        $subject = $response->json($subjectField);
        if (is_int($subject)) {
            $subject = (string) $subject;
        }

        if (! DoranAccounts::validIdentifier($subject) || str_starts_with($subject, 'sandbox:')) {
            return ['status' => 'verified'];
        }

        $identity = ['status' => 'verified', 'subject' => $subject, 'username' => $username];
        $nameField = config('app.doran_api_name_field');
        if (is_string($nameField) && $nameField !== '') {
            $name = $response->json($nameField);
            if (is_string($name) && DoranAccounts::validIdentifier(trim($name))) {
                $identity['name'] = trim($name);
            }
        }

        return $identity;
    }
}
