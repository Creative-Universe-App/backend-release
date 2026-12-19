<?php

namespace App\Services\Retail;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RetailBranchChanges
{
    private const PROFILE = ['id', 'code', 'name', 'location', 'official_branch_code', 'revision'];

    public function createBranch(array $data, int $actor): array
    {
        $branch = $this->fields($data);
        $identity = $this->identity($branch);
        $key = strtolower($data['key']);
        $table = DB::table('retail_stores');
        $fingerprint = hash('sha256', json_encode($branch, JSON_THROW_ON_ERROR));
        $keys = DB::table('retail_store_create_keys');
        $replay = (clone $keys)->where('create_key', $key)->lockForUpdate()->first();
        if ($replay !== null) {
            abort_unless(hash_equals($replay->fingerprint, $fingerprint), 409);

            return $this->changed($replay->retail_store_id);
        }
        $matches = $this->matches($identity)->lockForUpdate()->get();
        if ($matches->count() === 1 && $this->sameBranch($matches->first(), $identity)) {
            $id = $matches->first()->id;
            $keys->insert(['create_key' => $key, 'retail_store_id' => $id, 'fingerprint' => $fingerprint]);

            return $this->changed($id);
        }
        if ($matches->isNotEmpty()) {
            $columns = array_flip(self::PROFILE);

            return $this->conflict($matches->map(fn (object $candidate) => array_intersect_key((array) $candidate, $columns))->all());
        }
        $sameName = (clone $table)->where('name_key', $identity['name_key'])->orderBy('id')->limit(25)->lockForUpdate()->get(self::PROFILE);
        if ($sameName->isNotEmpty() && ! ($data['confirm_distinct'] ?? false)) {
            return $this->conflict($sameName->all());
        }
        $at = now();
        $id = $table->insertGetId($branch + $identity + [
            'code' => (string) Str::uuid(), 'created_at' => $at, 'updated_at' => $at,
        ]);
        $keys->insert(['create_key' => $key, 'retail_store_id' => $id, 'fingerprint' => $fingerprint]);
        $this->event($id, 1, $actor, null, $branch, null);

        return $this->changed($id, created: true);
    }

    public function correct(int $store, int $actor, array $data): array
    {
        $table = DB::table('retail_stores')->where('id', $store);
        $branch = (clone $table)->lockForUpdate()->first();
        abort_if($branch === null, 404);
        $previous = $this->fields((array) $branch);
        $next = $this->fields($data);
        $revision = (int) $data['revision'];
        if ($branch->revision === $revision + 1 && $previous === $next) {
            $event = DB::table('retail_store_events')->where(['retail_store_id' => $store, 'revision' => $branch->revision])->lockForUpdate()->first();
            abort_unless($event?->actor_id === $actor && $event->reason === $data['reason'], 409);

            return $this->changed($store);
        }
        abort_unless($branch->revision === $revision, 409, 'The store changed. Reload it before saving.');
        $identity = $this->identity($next);
        $duplicates = $this->matches($identity)->where('id', '!=', $store)->lockForUpdate()->get(self::PROFILE);
        if ($duplicates->isNotEmpty()) {
            return $this->conflict($duplicates->all());
        }
        $table->update($next + $identity + ['revision' => $revision + 1, 'updated_at' => now()]);
        $this->event($store, $revision + 1, $actor, $previous, $next, $data['reason']);

        return $this->changed($store);
    }

    private function fields(array $input): array
    {
        return [
            'name' => Str::squish($input['name']),
            'location' => isset($input['location']) ? Str::squish($input['location']) : null,
            'official_branch_code' => isset($input['official_branch_code']) ? Str::squish($input['official_branch_code']) : null,
        ];
    }

    private function identity(array $branch): array
    {
        return [
            'name_key' => $this->hashNormalized($branch['name']),
            'official_code_key' => $branch['official_branch_code'] === null ? null : $this->hashNormalized($branch['official_branch_code']),
            'name_location_key' => $branch['location'] === null ? null : RetailBranchIdentity::fingerprint($branch['name'], $branch['location']),
        ];
    }

    public function hashNormalized(string $value): string
    {
        return hash('sha256', RetailBranchIdentity::normalize($value));
    }

    private function matches(array $identity): Builder
    {
        return DB::table('retail_stores')->where(function (Builder $query) use ($identity): void {
            foreach (['official_code_key', 'name_location_key'] as $key) {
                if ($identity[$key] !== null) {
                    $query->orWhere($key, $identity[$key]);
                }
            }
        });
    }

    private function sameBranch(object $branch, array $identity): bool
    {
        return $branch->name_key === $identity['name_key']
            && ($identity['name_location_key'] === null || $branch->name_location_key === $identity['name_location_key'])
            && ($identity['official_code_key'] === null || $branch->official_code_key === $identity['official_code_key']);
    }

    private function event(int $store, int $revision, int $actor, ?array $previous, array $next, ?string $reason): void
    {
        DB::table('retail_store_events')->insert([
            'retail_store_id' => $store, 'revision' => $revision, 'actor_id' => $actor,
            'event_type' => $previous === null ? 'created' : 'corrected', 'reason' => $reason, 'occurred_at' => now(),
            'previous_values' => $previous === null ? null : json_encode($previous, JSON_THROW_ON_ERROR),
            'new_values' => json_encode($next, JSON_THROW_ON_ERROR),
        ]);
    }

    private function changed(int $store, bool $created = false): array
    {
        return ['branch' => DB::table('retail_stores')->where('id', $store)->lockForUpdate()->first(self::PROFILE), 'created' => $created, 'candidates' => []];
    }

    private function conflict(array $candidates): array
    {
        return ['branch' => null, 'created' => false, 'candidates' => $candidates];
    }
}
