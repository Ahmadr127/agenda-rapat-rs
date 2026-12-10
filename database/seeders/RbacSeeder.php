<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RbacSeeder extends Seeder
{
    /**
     * Data awal role→permission, di-key berdasarkan NAMA role.
     * Setelah seed, komposisi ini dikelola lewat UI, bukan kode.
     *
     * Hanya tiga role bawaan, semuanya memakai permission yang sudah
     * ada di Permission::catalog() (tidak ada permission baru):
     * - Superadmin: semua akses.
     * - Admin: kelola operasional unit sendiri (ruangan, bank soal,
     *   agenda, pegawai) tanpa users/roles/units dan tanpa lintas unit.
     * - Staff: kelola agenda unit sendiri saja.
     *
     * Ketiga role memegang seluruh izin tipe agenda
     * (agendas.type-*) agar perilaku lama tetap jalan; pembatasan
     * tipe per role/unit dilakukan lewat UI Role & Izin.
     */
    public const ROLE_PERMISSIONS = [
        'Superadmin' => [
            'users.manage',
            'roles.manage',
            'units.manage',
            'rooms.manage',
            'bank-soals.manage',
            'agendas.manage',
            'agendas.manage-all',
            'agendas.mine',
            'agendas.type-rapat',
            'agendas.type-diklat',
            'agendas.type-pelatihan',
            'employees.manage',
            'employees.manage-all',
        ],
        'Admin' => [
            'rooms.manage',
            'bank-soals.manage',
            'agendas.manage',
            'agendas.mine',
            'agendas.type-rapat',
            'agendas.type-diklat',
            'agendas.type-pelatihan',
            'employees.manage',
        ],
        'Staff' => [
            'agendas.manage',
            'agendas.mine',
            'agendas.type-rapat',
            'agendas.type-diklat',
            'agendas.type-pelatihan',
        ],
    ];

    public const ROLE_DESCRIPTIONS = [
        'Superadmin' => 'Akses penuh semua fitur dan pengaturan sistem.',
        'Admin' => 'Mengelola ruangan, bank soal, agenda, dan pegawai pada unit sendiri.',
        'Staff' => 'Mengelola agenda pada unit sendiri.',
    ];

    public function run(): void
    {
        foreach (Permission::catalog() as $key => $meta) {
            Permission::firstOrCreate(
                ['key' => $key],
                ['label' => $meta['label'], 'group' => $meta['group']],
            );
        }

        foreach (static::ROLE_PERMISSIONS as $name => $keys) {
            $role = Role::firstOrCreate(
                ['name' => $name],
                ['description' => static::ROLE_DESCRIPTIONS[$name] ?? null],
            );

            $ids = Permission::whereIn('key', $keys)->pluck('id');
            $role->permissions()->sync($ids);
        }

        $this->migrateLegacyMasterPermission();
        $this->migrateLegacyRoles();
        $this->ensureAgendaTypePermissions();
        $this->ensureAgendaMinePermission();
    }

    /**
     * Backfill satu kali untuk database lama: permission `agendas.mine`
     * (Agenda Saya) diperkenalkan setelah role kustom dibuat lewat UI.
     * Setiap role yang sudah memegang `agendas.manage` diberi
     * `agendas.mine` TANPA melepas izin lain, agar fitur "Agenda Saya"
     * langsung tersedia di prod yang sudah punya data/role.
     */
    private function ensureAgendaMinePermission(): void
    {
        $mine = Permission::where('key', 'agendas.mine')->first();
        $manage = Permission::where('key', 'agendas.manage')->first();

        if (! $mine || ! $manage) {
            return;
        }

        $roleIds = DB::table('permission_role')
            ->where('permission_id', $manage->id)
            ->pluck('role_id');

        foreach (Role::whereIn('id', $roleIds)->get() as $role) {
            $role->permissions()->syncWithoutDetaching([$mine->id]);
        }
    }

    /**
     * Backfill satu kali untuk database lama: izin tipe agenda
     * (agendas.type-*) diperkenalkan setelah role kustom dibuat lewat
     * UI. Setiap role yang sudah memegang agendas.manage diberi
     * ketiga izin tipe TANPA melepas izin lain, agar perilaku lama
     * (boleh pilih semua tipe) tetap jalan. Pembatasan tipe per role
     * selanjutnya dikelola lewat UI Role & Izin.
     */
    private function ensureAgendaTypePermissions(): void
    {
        $typeKeys = ['agendas.type-rapat', 'agendas.type-diklat', 'agendas.type-pelatihan'];

        $typeIds = Permission::whereIn('key', $typeKeys)->pluck('id');

        if ($typeIds->isEmpty()) {
            return;
        }

        $manageId = Permission::where('key', 'agendas.manage')->value('id');

        if (! $manageId) {
            return;
        }

        $roleIds = DB::table('permission_role')
            ->where('permission_id', $manageId)
            ->pluck('role_id');

        foreach (Role::whereIn('id', $roleIds)->get() as $role) {
            $role->permissions()->syncWithoutDetaching($typeIds);
        }
    }

    /**
     * Migrasi satu kali: role lama (sebelum penyederhanaan 3 role)
     * dipetakan ke padanannya, user-nya dipindahkan, lalu role lama
     * dihapus agar hanya tersisa Superadmin, Admin, Staff.
     */
    private function migrateLegacyRoles(): void
    {
        $mapping = [
            'Operator Unit' => 'Admin',
            'Pengelola Konten' => 'Admin',
            'Viewer / Pimpinan' => 'Staff',
        ];

        foreach ($mapping as $oldName => $newName) {
            $old = Role::where('name', $oldName)->first();
            $new = Role::where('name', $newName)->first();

            if (! $old || ! $new || $old->id === $new->id) {
                continue;
            }

            $userIds = $old->users()->pluck('users.id');

            $old->users()->detach();

            foreach ($userIds as $userId) {
                $new->users()->syncWithoutDetaching([$userId]);
            }

            $old->delete();
        }
    }

    /**
     * Migrasi satu kali: izin gabungan lama master.manage dipecah menjadi
     * units.manage + rooms.manage + bank-soals.manage pada role yang
     * memegangnya, lalu baris izin lama dihapus.
     */
    private function migrateLegacyMasterPermission(): void
    {
        $legacy = Permission::where('key', 'master.manage')->first();

        if (! $legacy) {
            return;
        }

        $replacements = Permission::whereIn('key', [
            'units.manage',
            'rooms.manage',
            'bank-soals.manage',
        ])->pluck('id');

        foreach ($legacy->roles as $role) {
            $role->permissions()->syncWithoutDetaching($replacements);
        }

        $legacy->delete();
    }
}
