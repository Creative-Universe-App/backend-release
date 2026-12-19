<?php

namespace Database\Seeders;

use App\Services\Development\LocalPortalAccounts;
use Illuminate\Database\Seeder;

final class DevAccountSeeder extends Seeder
{
    public function run(LocalPortalAccounts $accounts): void
    {
        $accounts->provision('admin');
    }
}
