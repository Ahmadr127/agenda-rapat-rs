<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sinkronisasi user dua arah dengan SSO (POST /api/sync/reconcile).
 *
 * Penyesuaian Agenda Rapat (D-ASSA) dari pola supplychain/pum:
 * - Role lokal many-to-many (role_user), bukan role_id tunggal.
 * - Unit organisasi lewat Employee.unit_id (model Unit, hanya punya `name`).
 * - Password TIDAK pernah dipush (SSO = source of truth); password ditarik dari snapshot SSO.
 * - Role/unit yang tidak dikenal SSO dipetakan / dikosongkan agar item tidak gagal total.
 * - Item gagal/conflict dijadwalkan ulang pada run berikutnya (jendela last_at tidak melompatinya).
 */
class SsoSyncCommand extends Command
{
    protected $signature = 'sso:sync {--limit=100 : Jumlah maksimum user lokal yang dipush per siklus}';

    protected $description = 'Sinkronisasi user dua arah dengan SSO (POST /api/sync/reconcile)';

    /** Nama role SSO yang dikenal (slug). Role lokal lain dipetakan lewat mapRoleForSso(). */
    protected const SSO_ROLE_NAMES = [
        'admin', 'user', 'manager', 'staff', 'direktur', 'hospital_director', 'presiden_komisaris', 'kepala',
    ];

    /** Identifier unit SSO yang dikenal (code & name di main-sso, huruf besar). */
    protected const SSO_UNIT_IDENTIFIERS = [
        'MUTU', 'PENMED', 'PENUNJANG MEDIK', 'SDM', 'DIR', 'DIREKTUR', 'PTASP', 'PT. ASP',
        'PELMED', 'PELAYANAN MEDIK', 'KEU', 'KEUANGAN', 'IT', 'AKPAJ', 'AKUNTANSI & PAJAK',
        'LEGAL', 'DIVKEP', 'DIVISI KEPERAWATAN', 'SEKR', 'SEKRETARIAT', 'UMUM', 'MARK', 'MARKETING',
    ];

    /** Alias nama unit Agenda -> identifier SSO. */
    protected const SSO_UNIT_ALIASES = [
        'AKUNTANSI' => 'AKUNTANSI & PAJAK',
        'KEPERAWATAN' => 'DIVISI KEPERAWATAN',
        'UMUM & OUTSOURCE' => 'UMUM',
    ];

    public function handle(): int
    {
        if (! config('services.sso.sync_enabled')) {
            $this->components->warn('SSO_SYNC_ENABLED=false, sinkronisasi dilewati.');

            return self::SUCCESS;
        }

        $base = rtrim((string) config('services.sso.base_url'), '/');
        $clientId = (string) config('services.sso.client_id');
        $clientSecret = (string) config('services.sso.client_secret');

        if ($base === '' || $clientId === '' || $clientSecret === '') {
            $this->components->error('Konfigurasi SSO belum lengkap (SSO_BASE_URL/SSO_CLIENT_ID/SSO_CLIENT_SECRET).');

            return self::FAILURE;
        }

        $token = $this->getAccessToken($base, $clientId, $clientSecret);

        if (! $token) {
            $this->components->error('Gagal mengambil token client_credentials dari SSO.');

            return self::FAILURE;
        }

        $cursor = Cache::get('sso_sync_cursor');
        $last = Cache::get('sso_sync_last_at');

        $locals = User::withTrashed()
            ->with(['roles', 'employee.unit'])
            // User yang belum pernah tersinkron (sso_id null) selalu ikut, agar sinkronisasi awal
            // bertahap tetap berjalan sampai semua ter-push walau updated_at-nya sudah lama.
            ->when($last, fn ($q) => $q->where(fn ($w) => $w->where('updated_at', '>=', $last)->orWhereNull('sso_id')))
            ->orderBy('updated_at')
            ->limit((int) $this->option('limit'))
            ->get();

        $push = $locals->map(fn (User $user) => $this->mapLocalUser($user))->values()->all();

        $response = Http::withToken($token)->acceptJson()->asJson()->post($base . '/api/sync/reconcile', [
            'cursor' => $cursor,
            'limit' => (int) $this->option('limit'),
            'push' => $push,
        ]);

        if ($response->status() === 401) {
            Cache::forget('sso_sync_token');
            $token = $this->getAccessToken($base, $clientId, $clientSecret, true);
            if ($token) {
                $response = Http::withToken($token)->acceptJson()->asJson()->post($base . '/api/sync/reconcile', [
                    'cursor' => $cursor,
                    'limit' => (int) $this->option('limit'),
                    'push' => $push,
                ]);
            }
        }

        if (! $response->successful()) {
            $this->components->error('Sync gagal: HTTP ' . $response->status() . ' ' . $response->body());
            Log::warning('sso:sync gagal', ['status' => $response->status(), 'body' => $response->body()]);

            return self::FAILURE;
        }

        $body = $response->json();
        $results = $body['results'] ?? [];
        $conflicts = 0;
        $failedAt = [];

        foreach ($results as $index => $result) {
            $local = $locals[$index] ?? null;
            $status = $result['status'] ?? null;

            if ($status === 'conflict') {
                $conflicts++;
                Log::warning('sso:sync konflik', ['index' => $index, 'result' => $result]);
                if ($local) {
                    $failedAt[] = $local->updated_at;
                }
                continue;
            }

            if ($status !== 'succeeded' || ! $local || ! is_array($result['data'] ?? null)) {
                if ($status === 'failed') {
                    Log::warning('sso:sync item gagal', ['index' => $index, 'result' => $result]);
                    $failedAt[] = $local?->updated_at;
                }
                continue;
            }

            // Snapshot hasil push: jangan timpa role/unit lokal dengan hasil pemetaan,
            // cukup terapkan marker sinkronisasi + password dari SSO.
            $snapshot = $result['data'];
            unset($snapshot['role'], $snapshot['organization_unit']);
            if (! $this->applyRemoteUser($snapshot)) {
                $local->forceFill([
                    'sso_id' => $snapshot['sso_id'] ?? $local->sso_id,
                    'sso_sync_version' => $snapshot['sync_version'] ?? $local->sso_sync_version,
                    'sso_synced_at' => now(),
                ])->saveQuietly();
            }
        }

        $applied = 0;
        foreach (($body['data'] ?? []) as $remote) {
            if ($this->applyRemoteUser($remote)) {
                $applied++;
            }
        }

        if (! empty($body['meta']['next_cursor'])) {
            Cache::put('sso_sync_cursor', $body['meta']['next_cursor']);
        }

        // Jendela push berikutnya: normalnya now-2mnt, tapi bila ada item gagal/conflict,
        // mundur ke updated_at item gagal tertua agar dicoba lagi run berikutnya (tidak hilang).
        $nextLast = now()->subMinutes(2);
        $failedAt = array_filter($failedAt);
        if ($failedAt !== []) {
            $oldest = min($failedAt);
            $candidate = \Illuminate\Support\Carbon::parse($oldest)->subMinute();
            if ($candidate->lt($nextLast)) {
                $nextLast = $candidate;
            }
        }
        Cache::put('sso_sync_last_at', $nextLast->toIso8601String());

        $this->components->info(sprintf(
            'SSO sync selesai. push=%d, pull_diterapkan=%d, konflik=%d, gagal=%d, has_more=%s',
            count($push),
            $applied,
            $conflicts,
            count($failedAt),
            ! empty($body['meta']['has_more']) ? 'ya' : 'tidak'
        ));

        return self::SUCCESS;
    }

    protected function getAccessToken(string $base, string $clientId, string $clientSecret, bool $force = false): ?string
    {
        if ($force) {
            Cache::forget('sso_sync_token');
        }

        $cached = Cache::get('sso_sync_token');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = Http::asForm()->acceptJson()->post($base . '/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'scope' => '',
        ]);

        if (! $response->successful()) {
            Log::warning('sso:sync gagal ambil token', ['status' => $response->status(), 'body' => $response->body()]);

            return null;
        }

        $token = $response->json('access_token');
        if (is_string($token) && $token !== '') {
            Cache::put('sso_sync_token', $token, 3300);

            return $token;
        }

        return null;
    }

    protected function mapLocalUser(User $user): array
    {
        return [
            'sso_id' => $user->sso_id,
            'base_version' => $user->sso_sync_version,
            'deleted' => $user->trashed(),
            'data' => [
                'name' => $user->name,
                'nik' => $user->nik ?: $user->employee?->nip,
                'username' => $user->username ?: $user->email,
                'email' => $user->email,
                // Password sengaja tidak dipush (SSO = source of truth untuk password).
                'role' => $this->mapRoleForSso($user->roles->first()?->name),
                'organization_unit' => $this->mapOrganizationUnitForSso($user->employee?->unit?->name),
            ],
        ];
    }

    protected function applyRemoteUser(array $remote): bool
    {
        $ssoId = $remote['sso_id'] ?? null;
        if (! $ssoId) {
            return false;
        }

        $local = User::withTrashed()->where('sso_id', $ssoId)->first();
        $local ??= ! empty($remote['nik']) ? User::withTrashed()->where('nik', $remote['nik'])->first() : null;
        if (! $local && ! empty($remote['nik'])) {
            $employee = Employee::where('nip', $remote['nik'])->first();
            $local = $employee?->user;
        }
        $local ??= ! empty($remote['email']) ? User::withTrashed()->where('email', $remote['email'])->first() : null;
        $local ??= ! empty($remote['username']) ? User::withTrashed()->where('username', $remote['username'])->first() : null;

        $remoteVersion = (int) ($remote['sync_version'] ?? 0);
        if ($local && $local->sso_sync_version !== null && (int) $local->sso_sync_version >= $remoteVersion && (int) $local->sso_id === (int) $ssoId) {
            if (empty($remote['deleted_at']) === ! $local->trashed()) {
                // Versi sama: tetap pulihkan employee/unit yang belum terbentuk (mis. run sebelumnya crash).
                $this->syncEmployeeUnit($local, $remote);

                return false;
            }
        }

        $attributes = [
            'sso_id' => $ssoId,
            'sso_sync_version' => $remote['sync_version'] ?? null,
            'sso_synced_at' => now(),
            'name' => $remote['name'] ?? $local?->name,
            'nik' => $remote['nik'] ?? $local?->nik,
            'username' => $remote['username'] ?? $local?->username ?? ($remote['nik'] ?? ('sso_' . $ssoId)),
            'email' => $remote['email'] ?? $local?->email ?? (Str::slug($remote['nik'] ?? ('sso-' . $ssoId)) . '@sso.local'),
        ];

        $password = $remote['password'] ?? null;
        if (is_string($password) && $password !== '') {
            $attributes['password'] = $password;
        }

        if (empty($attributes['email_verified_at'] ?? null) && ! empty($attributes['email'])) {
            $attributes['email_verified_at'] = now();
        }

        $roleId = array_key_exists('role', $remote)
            ? $this->resolveLocalRoleId($remote['role']['name'] ?? null, $local?->roles->first()?->id)
            : null;

        if (! $local) {
            if (! empty($remote['deleted_at'])) {
                return false;
            }

            // Cegah bentrok unique (username/email) bila ada user lokal yang belum ter-link.
            $conflict = User::withTrashed()->where('username', $attributes['username'])->first();
            $conflict ??= ! empty($attributes['email']) ? User::withTrashed()->where('email', $attributes['email'])->first() : null;
            if ($conflict && (empty($conflict->sso_id) || (int) $conflict->sso_id === (int) $ssoId)) {
                $local = $conflict;
                $local->fill($attributes);
                if ($local->trashed()) {
                    $local->restore();
                }
                $local->saveQuietly();
                $roleId ??= $this->resolveLocalRoleId(null, null);
                if ($roleId) {
                    $local->roles()->sync([$roleId]);
                }
                $this->syncEmployeeUnit($local, $remote);
                return true;
            }
            if ($conflict) {
                // Username/email bentrok dengan user SSO lain: buat username unik.
                $attributes['username'] = $attributes['username'] . '_sso_' . $ssoId;
            }

            $attributes['password'] = $attributes['password'] ?? bcrypt(Str::random(32));
            $local = User::create($attributes);

            $roleId ??= $this->resolveLocalRoleId(null, null);
            if ($roleId) {
                $local->roles()->sync([$roleId]);
            }
        } else {
            $local->fill($attributes);

            if (! empty($remote['deleted_at'])) {
                if (! $local->trashed()) {
                    $local->saveQuietly();
                    $local->delete();
                } else {
                    $local->saveQuietly();
                }
            } else {
                if ($local->trashed()) {
                    $local->restore();
                }
                $local->saveQuietly();
            }

            if ($roleId) {
                $local->roles()->sync([$roleId]);
            }
        }

        $this->syncEmployeeUnit($local, $remote);

        return true;
    }

    protected function syncEmployeeUnit(User $user, array $remote): void
    {
        if (! array_key_exists('organization_unit', $remote) || ! is_array($remote['organization_unit'])) {
            return;
        }

        $code = $remote['organization_unit']['code'] ?? null;
        $name = $remote['organization_unit']['name'] ?? null;

        $unit = null;
        if (is_string($code) && trim($code) !== '') {
            $unit = Unit::whereRaw('LOWER(name) = ?', [strtolower(trim($code))])->first();
        }
        if (! $unit && is_string($name) && trim($name) !== '') {
            $unit = Unit::whereRaw('LOWER(name) = ?', [strtolower(trim($name))])->first();
        }

        if (! $unit) {
            return;
        }

        $employee = $user->employee;
        if (! $employee) {
            // employees: nip, full_name, job_position, structural_role, profession, unit_id semua NOT NULL.
            Employee::create([
                'user_id' => $user->id,
                'nip' => $remote['nik'] ?? ('SSO' . $user->id),
                'full_name' => $user->name,
                'job_position' => $remote['role']['display_name'] ?? $remote['role']['name'] ?? '-',
                'structural_role' => $remote['role']['name'] ?? '-',
                'profession' => '-',
                'unit_id' => $unit->id,
            ]);

            return;
        }

        if ((int) $employee->unit_id !== (int) $unit->id) {
            $employee->forceFill(['unit_id' => $unit->id])->saveQuietly();
        }
    }

    protected function mapRoleForSso(?string $localRoleName): ?string
    {
        if (! $localRoleName || trim($localRoleName) === '') {
            return $this->defaultRoleName();
        }

        $needle = strtolower(trim($localRoleName));

        return match (true) {
            in_array($needle, self::SSO_ROLE_NAMES, true) => $needle,
            $needle === 'superadmin' => 'admin',
            default => $this->defaultRoleName(),
        };
    }

    protected function mapOrganizationUnitForSso(?string $localUnitName): ?string
    {
        if (! $localUnitName || trim($localUnitName) === '') {
            return null;
        }

        $needle = strtoupper(trim($localUnitName));

        if (isset(self::SSO_UNIT_ALIASES[$needle])) {
            return self::SSO_UNIT_ALIASES[$needle];
        }

        return in_array($needle, self::SSO_UNIT_IDENTIFIERS, true) ? $needle : null;
    }

    protected function resolveLocalRoleId(?string $remoteRoleName, $currentRoleId = null): ?int
    {
        $candidates = [];

        if (is_string($remoteRoleName) && trim($remoteRoleName) !== '') {
            $candidates[] = trim($remoteRoleName);
            // Alias SSO -> Agenda: user biasa mendapat Staff.
            if (strtolower(trim($remoteRoleName)) === 'user') {
                $candidates[] = Role::SYSTEM_STAFF;
            }
            $candidates[] = $this->defaultRoleName();
        }

        foreach (array_unique(array_filter($candidates)) as $name) {
            $role = Role::whereRaw('LOWER(name) = ?', [strtolower((string) $name)])->first();
            if ($role) {
                return (int) $role->id;
            }
        }

        if ($currentRoleId) {
            return (int) $currentRoleId;
        }

        $default = $this->defaultRoleName();
        if ($default) {
            $role = Role::whereRaw('LOWER(name) = ?', [strtolower($default)])->first();

            return $role?->id;
        }

        return null;
    }

    protected function defaultRoleName(): ?string
    {
        $name = config('services.sso.default_role');

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }
}
