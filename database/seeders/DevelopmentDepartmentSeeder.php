<?php

namespace Database\Seeders;

use App\Services\Development\DevelopmentProfile;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class DevelopmentDepartmentSeeder extends Seeder
{
    public function run(): void
    {
        $sqlite = app()->environment(['local', 'testing']) && DB::connection()->getDriverName() === 'sqlite';
        if (! $sqlite && ! DevelopmentProfile::mysqlPortalLoginEnabled()) {
            throw new \RuntimeException('The temporary department catalog requires local SQLite or the development MySQL Portal.');
        }

        DB::table('departments')->insertOrIgnore([
            ['code' => 'creative', 'name' => 'Creative', 'is_active' => true],
            ['code' => 'marketing', 'name' => 'Marketing', 'is_active' => true],
            ['code' => 'product-manager', 'name' => 'Product Manager', 'is_active' => true],
            ['code' => 'hrd', 'name' => 'HRD', 'is_active' => true],
        ]);
    }
}
