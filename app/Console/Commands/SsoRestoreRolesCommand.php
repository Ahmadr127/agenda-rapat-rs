<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pemulihan role pengguna (pivot role_user) dari peta CSV hasil dump prod pre-SSO.
 *
 * Latar belakang: sebelum kontrak sinkronisasi diperbaiki, `role` ikut
 * disinkronkan dari SSO sehingga role lokal banyak yang tertimpa. Command ini
 * mengembalikan penetapan role berdasarkan pemetaan `username -> nama role`
 * (bukan `role_id` mentah, jadi aman walau id role berbeda antar lingkungan).
 *
 * Mendukung multi-role: satu username boleh muncul di beberapa baris.
 * User yang pada kondisi sehat tidak punya role ditulis dengan role_name kosong.
 *
 * Pencocokan user memakai username lebih dulu. Bila username sudah tertimpa
 * nilai SSO (username termasuk field tersinkron), dipakai cadangan: NIP pada
 * tabel employees, lalu email — masing-masing hanya dipakai bila hasilnya unik.
 *
 * Sifat: idempotent, satu transaksi, dan berhenti tanpa mengubah data bila ada
 * nama role yang tidak dikenal.
 */
class SsoRestoreRolesCommand extends Command
{
    protected $signature = 'sso:restore-roles
                            {--file= : Path file CSV peta role (kolom: username,role_name,nik,nip,email)}
                            {--dry-run : Tampilkan rencana tanpa mengubah data}
                            {--force : Lewati konfirmasi}';

    protected $description = 'Pulihkan role pengguna lokal (pivot role_user) dari peta CSV';

    public function handle(): int
    {
        $path = (string) ($this->option('file') ?: $this->defaultMapPath());

        if ($path === '' || ! is_file($path)) {
            $this->components->error('File peta role tidak ditemukan: '.($path === '' ? '(tidak ada kandidat)' : $path));
            $this->line('  Kandidat yang dicari: database/data/sso-restore-roles.csv, storage/app/sso-restore-roles.csv');
            $this->line('  Atau sebutkan path-nya lewat --file=/path/ke/restore_roles_agenda_rapat.csv.');

            return self::FAILURE;
        }

        $rows = $this->readMap($path);

        if ($rows === null) {
            return self::FAILURE;
        }

        // Validasi nama role SEBELUM mengubah apa pun (semua-atau-tidak sama sekali).
        $roleIds = Role::pluck('id', 'name')->all();
        $unknown = [];

        foreach ($rows as $row) {
            if ($row['role_name'] !== '' && ! array_key_exists($row['role_name'], $roleIds)) {
                $unknown[$row['role_name']] = true;
            }
        }

        if ($unknown !== []) {
            $this->components->error('Role berikut tidak ditemukan di tabel roles: '.implode(', ', array_keys($unknown)));

            return self::FAILURE;
        }

        [$targets, $unresolved] = $this->resolveTargets($rows);

        $planned = [];
        $noRole = 0;

        foreach ($targets as $target) {
            $user = $target['user'];
            $roleNames = $target['role_names'];

            $targetIds = array_map(fn ($n) => (int) $roleIds[$n], $roleNames);
            sort($targetIds);

            $currentIds = $user->roles->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

            if ($targetIds === $currentIds) {
                continue; // sudah sesuai
            }

            if ($targetIds === []) {
                $noRole++;
            }

            $planned[] = [
                'user' => $user,
                'target_ids' => $targetIds,
                'target_names' => $roleNames === [] ? '(tanpa role)' : implode(', ', $roleNames),
                'current_names' => $user->roles->pluck('name')->implode(', ') ?: '(tanpa role)',
                'matched_by' => $target['matched_by'],
            ];
        }

        $table = array_map(fn ($p) => [
            $p['user']->id,
            $p['user']->username,
            $p['current_names'],
            $p['target_names'],
            $p['matched_by'],
        ], $planned);

        if ($table !== []) {
            $this->table(['ID', 'Username', 'Role Sekarang', 'Role Target', 'Cocok Via'], $table);
        }

        $this->info(sprintf(
            'Peta: %d baris | user terpetakan: %d | perlu diubah: %d | sudah sesuai: %d | jadi tanpa role: %d | tidak ditemukan: %d',
            count($rows),
            count($targets),
            count($planned),
            count($targets) - count($planned),
            $noRole,
            count($unresolved),
        ));

        if ($unresolved !== []) {
            $this->warn('Baris peta yang tidak bisa dipetakan ke user lokal:');
            foreach (array_slice($unresolved, 0, 20) as $u) {
                $this->line('  - '.$u);
            }
            if (count($unresolved) > 20) {
                $this->line('  ... dan '.(count($unresolved) - 20).' lainnya');
            }
        }

        if ($planned === []) {
            $this->info('Tidak ada yang perlu diubah.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->info('[DRY-RUN] Tidak ada data yang diubah.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Terapkan pemulihan role di atas?', false)) {
            $this->warn('Dibatalkan.');

            return self::SUCCESS;
        }

        // Satu transaksi: semua berhasil atau tidak sama sekali.
        DB::transaction(function () use ($planned) {
            foreach ($planned as $p) {
                DB::table('role_user')->where('user_id', $p['user']->id)->delete();

                foreach ($p['target_ids'] as $roleId) {
                    DB::table('role_user')->insert([
                        'role_id' => $roleId,
                        'user_id' => $p['user']->id,
                    ]);
                }
            }
        });

        $this->components->info(count($planned).' user dipulihkan role-nya.');

        return self::SUCCESS;
    }

    protected function defaultMapPath(): string
    {
        foreach ([
            database_path('data/sso-restore-roles.csv'),
            storage_path('app/sso-restore-roles.csv'),
        ] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Petakan baris CSV ke user lokal.
     *
     * @param  list<array{username: string, role_name: string, nik: string, nip: string, email: string}>  $rows
     * @return array{0: array<int, array{user: User, role_names: list<string>, matched_by: string}>, 1: list<string>}
     */
    protected function resolveTargets(array $rows): array
    {
        $usernames = array_values(array_unique(array_filter(array_column($rows, 'username'))));
        $byUsername = User::withTrashed()->with('roles')
            ->whereIn('username', $usernames)
            ->get()
            ->keyBy('username');

        // Cadangan 1: NIP -> employee.user_id.
        $byNip = [];
        $nips = array_values(array_unique(array_filter(array_column($rows, 'nip'))));
        if ($nips !== []) {
            foreach (Employee::whereIn('nip', $nips)->get() as $e) {
                if ($e->user_id) {
                    $byNip[(string) $e->nip][] = (int) $e->user_id;
                }
            }
        }

        // Cadangan 2: email.
        $byEmail = [];
        $emails = array_values(array_unique(array_map('mb_strtolower', array_filter(array_column($rows, 'email')))));
        if ($emails !== []) {
            foreach (User::withTrashed()->with('roles')->get() as $u) {
                $key = mb_strtolower((string) $u->email);
                if ($key !== '' && in_array($key, $emails, true)) {
                    $byEmail[$key][] = $u;
                }
            }
        }

        $candidateIds = [];

        foreach ($byNip as $ids) {
            foreach ($ids as $id) {
                $candidateIds[$id] = true;
            }
        }

        foreach ($byEmail as $list) {
            foreach ($list as $u) {
                $candidateIds[$u->id] = true;
            }
        }

        $usersById = $candidateIds === []
            ? collect()
            : User::withTrashed()->with('roles')->whereIn('id', array_keys($candidateIds))->get()->keyBy('id');

        $targets = [];
        $unresolved = [];

        foreach ($rows as $row) {
            $user = $byUsername->get($row['username']);
            $matchedBy = 'username';

            if (! $user && $row['nip'] !== '' && isset($byNip[$row['nip']]) && count(array_unique($byNip[$row['nip']])) === 1) {
                $user = $usersById->get($byNip[$row['nip']][0]);
                $matchedBy = 'nip';
            }

            if (! $user && $row['email'] !== '') {
                $key = mb_strtolower($row['email']);
                if (isset($byEmail[$key]) && count($byEmail[$key]) === 1) {
                    $user = $byEmail[$key][0];
                    $matchedBy = 'email';
                }
            }

            if (! $user) {
                $unresolved[] = sprintf(
                    '%s (role=%s, nip=%s)',
                    $row['username'],
                    $row['role_name'] === '' ? '(tanpa role)' : $row['role_name'],
                    $row['nip'] === '' ? '-' : $row['nip'],
                );

                continue;
            }

            $id = $user->id;
            if (! isset($targets[$id])) {
                $targets[$id] = ['user' => $user, 'role_names' => [], 'matched_by' => $matchedBy];
            }
            if ($row['role_name'] !== '' && ! in_array($row['role_name'], $targets[$id]['role_names'], true)) {
                $targets[$id]['role_names'][] = $row['role_name'];
            }
        }

        return [$targets, $unresolved];
    }

    /**
     * Baca CSV peta role: username,role_name,nik,nip,email.
     *
     * Satu username boleh muncul beberapa kali (multi-role);
     * role_name kosong berarti user tidak punya role.
     *
     * @return list<array{username: string, role_name: string, nik: string, nip: string, email: string}>|null
     */
    protected function readMap(string $path): ?array
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            $this->components->error("Gagal membuka file: {$path}");

            return null;
        }

        $rows = [];
        $line = 0;

        while (($row = fgetcsv($handle)) !== false) {
            $line++;

            if ($line === 1 && isset($row[0]) && strtolower(trim((string) $row[0])) === 'username') {
                continue; // header
            }

            $username = trim((string) ($row[0] ?? ''));

            if ($username === '') {
                continue;
            }

            $rows[] = [
                'username' => $username,
                'role_name' => trim((string) ($row[1] ?? '')),
                'nik' => trim((string) ($row[2] ?? '')),
                'nip' => trim((string) ($row[3] ?? '')),
                'email' => trim((string) ($row[4] ?? '')),
            ];
        }

        fclose($handle);

        if ($rows === []) {
            $this->components->error("File peta role kosong atau formatnya salah: {$path}");

            return null;
        }

        return $rows;
    }
}
