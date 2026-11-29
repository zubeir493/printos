<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['admin' => 'Administrator', 'staff' => 'Staff'] as $type => $label) {
            $name = $label;
            $suffix = 1;

            while (DB::table('user_roles')->where('name', $name)->exists()) {
                $name = $label.' ('.$suffix++.')';
            }

            DB::table('user_roles')->insert([
                'name' => $name,
                'base_role' => $type,
                'permissions' => '{}',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach (DB::table('user_roles')->whereNotNull('base_role')->get(['id', 'base_role']) as $role) {
            DB::table('users')->whereNull('user_role_id')->where('role', $role->base_role)
                ->update(['user_role_id' => $role->id]);
        }
    }

    public function down(): void
    {
        $systemRoles = DB::table('user_roles')->whereIn('base_role', ['admin', 'staff']);

        DB::table('users')->whereIn('user_role_id', $systemRoles->clone()->select('id'))->update(['user_role_id' => null]);
        $systemRoles->delete();
    }
};
