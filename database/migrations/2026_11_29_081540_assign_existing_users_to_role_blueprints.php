<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['design', 'typist', 'production', 'finance', 'sales', 'warehouse', 'hr', 'retail', 'operations'] as $role) {
            $id = DB::table('role_blueprints')->insertGetId([
                'name' => $role === 'hr' ? 'HR' : ucfirst($role),
                'base_role' => $role,
                'permissions' => '{}',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('users')->where('role', $role)->update(['role_blueprint_id' => $id]);
        }
    }

    public function down(): void
    {
        $blueprints = DB::table('role_blueprints')->whereNotNull('base_role');
        DB::table('users')->whereIn('role_blueprint_id', $blueprints->clone()->select('id'))->update(['role_blueprint_id' => null]);
        $blueprints->delete();
    }
};
