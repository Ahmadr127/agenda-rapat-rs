<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambah permission "Agenda Saya" (agendas.mine) dan backfill ke role
     * yang sudah punya agendas.manage. Idempotent, aman untuk prod yang
     * sudah punya data/role.
     */
    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('permission_role')) {
            return;
        }

        $now = now();

        $existing = DB::table('permissions')->where('key', 'agendas.mine')->first();

        if (! $existing) {
            $permissionId = DB::table('permissions')->insertGetId([
                'key' => 'agendas.mine',
                'label' => 'Lihat agenda saya',
                'group' => 'agenda',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            $permissionId = $existing->id;

            DB::table('permissions')->where('id', $permissionId)->update([
                'label' => 'Lihat agenda saya',
                'group' => 'agenda',
                'updated_at' => $now,
            ]);
        }

        $manageId = DB::table('permissions')->where('key', 'agendas.manage')->value('id');

        if (! $manageId) {
            return;
        }

        $roleIds = DB::table('permission_role')
            ->where('permission_id', $manageId)
            ->pluck('role_id');

        foreach ($roleIds as $roleId) {
            $already = DB::table('permission_role')
                ->where('role_id', $roleId)
                ->where('permission_id', $permissionId)
                ->exists();

            if (! $already) {
                DB::table('permission_role')->insert([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                ]);
            }
        }
    }

    /**
     * Rollback: lepas permission dari role lalu hapus permission.
     */
    public function down(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('permission_role')) {
            return;
        }

        $permissionId = DB::table('permissions')->where('key', 'agendas.mine')->value('id');

        if (! $permissionId) {
            return;
        }

        DB::table('permission_role')->where('permission_id', $permissionId)->delete();
        DB::table('permissions')->where('id', $permissionId)->delete();
    }
};
