<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use App\Models\Role;
use Illuminate\Support\Facades\Hash;

class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $superAdmin = User::firstOrCreate(
            ['email' => 'superadmin@rihris.id'],
            [
                'name' => 'Super Administrator',
                'password' => Hash::make('Password123#'),
                'phone' => '+6281100000001',
                'email_verified_at' => now(),
            ]
        );

        if (!$superAdmin->is_super_admin) {
            $superAdmin->forceFill(['is_super_admin' => true])->save();
        }

        $superAdminRole = Role::where('slug', 'super-admin')->first();
        if ($superAdminRole) {
            $superAdmin->assignRole($superAdminRole);
        }
    }
}

