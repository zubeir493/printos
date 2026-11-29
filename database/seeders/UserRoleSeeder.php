<?php

namespace Database\Seeders;

use App\Models\UserRole;
use App\UserRole as RoleType;
use Illuminate\Database\Seeder;

class UserRoleSeeder extends Seeder
{
    public function run(): void
    {
        foreach (RoleType::cases() as $role) {
            $name = match ($role) {
                RoleType::Admin => 'Administrator',
                RoleType::HR => 'HR',
                default => ucfirst($role->value),
            };

            UserRole::query()->firstOrCreate(['base_role' => $role->value], ['name' => $name]);
        }
    }
}
