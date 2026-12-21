<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SsoController extends Controller
{
    /**
     * Handle SSO Login from Main SSO Token.
     */
    public function loginViaToken(Request $request)
    {
        $request->validate([
            'access_token' => 'required|string',
        ]);

        $ssoBaseUrl = rtrim((string) config('services.sso.base_url', 'http://127.0.0.1:8000'), '/');

        try {
            $response = Http::withToken($request->access_token)
                ->acceptJson()
                ->get($ssoBaseUrl . '/api/user');

            if ($response->failed()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid SSO token or SSO server unreachable.',
                    'details' => $response->body(),
                ], 401);
            }

            $ssoUser = $response->json();
            $ssoUserData = $ssoUser['data'] ?? $ssoUser;

            if (empty($ssoUserData['nik'])) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'SSO user does not have a NIK. Cannot authenticate.',
                ], 422);
            }

            $nik = trim((string) $ssoUserData['nik']);
            $name = trim((string) ($ssoUserData['name'] ?? 'User SSO'));
            $email = isset($ssoUserData['email']) ? trim((string) $ssoUserData['email']) : null;
            $username = isset($ssoUserData['username']) ? trim((string) $ssoUserData['username']) : null;
            $ssoId = isset($ssoUserData['id']) ? (int) $ssoUserData['id'] : null;
            $syncVersion = isset($ssoUserData['sync_version']) ? (int) $ssoUserData['sync_version'] : null;

            // Cocokkan lokal: sso_id -> nik -> employee.nip -> email -> username (termasuk soft-deleted)
            $user = $ssoId ? User::withTrashed()->where('sso_id', $ssoId)->first() : null;
            $user ??= User::withTrashed()->where('nik', $nik)->first();
            if (! $user) {
                $user = Employee::where('nip', $nik)->first()?->user;
            }
            $user ??= $email ? User::withTrashed()->where('email', $email)->first() : null;
            $user ??= $username ? User::withTrashed()->where('username', $username)->first() : null;

            $attributes = [
                'sso_id' => $ssoId ?: $user?->sso_id,
                'sso_sync_version' => $syncVersion ?? $user?->sso_sync_version,
                'sso_synced_at' => now(),
                'nik' => $nik,
                'name' => $name,
                'email' => $email ?: ($user->email ?? (Str::slug($nik) . '@sso.local')),
                'username' => $username ?: ($user->username ?? $nik),
                'email_verified_at' => $user?->email_verified_at ?? now(),
            ];

            $ssoPassword = $ssoUserData['password'] ?? null;
            if (is_string($ssoPassword) && $ssoPassword !== '') {
                $attributes['password'] = $ssoPassword;
            }

            $roleId = $this->resolveLocalRoleId($ssoUserData['role']['name'] ?? null, $user?->roles->first()?->id);

            if ($user) {
                if ($user->trashed()) {
                    $user->restore();
                }
                $user->fill($attributes)->save();
            } else {
                $attributes['password'] = $attributes['password'] ?? bcrypt(Str::random(32));
                $user = User::create($attributes);
            }

            if ($roleId) {
                $user->roles()->sync([$roleId]);
            }

            $this->syncEmployeeUnit($user, $ssoUserData);

            $token = $user->createToken('Agenda API Token')->plainTextToken;
            $permissions = $user->roles->flatMap(fn (Role $role) => $role->permissions)->pluck('key')->unique()->values()->toArray();

            return response()->json([
                'status' => 'success',
                'message' => 'SSO Login successful',
                'data' => [
                    'user' => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'username' => $user->username,
                        'nik' => $user->nik ?? null,
                        'roles' => $user->roles->pluck('name')->values()->all(),
                        'unit_id' => $user->employee?->unit_id,
                        'unit_name' => $user->employee?->unit?->name,
                    ],
                    'permissions' => $permissions,
                    'access_token' => $token,
                    'token_type' => 'Bearer',
                ],
            ], 200);
        } catch (\GuzzleHttp\Exception\ConnectException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'SSO server is unreachable. Connection refused.',
                'error' => $e->getMessage(),
            ], 500);
        } catch (\Throwable $e) {
            Log::error('SSO loginViaToken failed', ['message' => $e->getMessage()]);

            return response()->json([
                'status' => 'error',
                'message' => 'An error occurred during SSO authentication.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    protected function syncEmployeeUnit(User $user, array $ssoUserData): void
    {
        $unitName = $ssoUserData['organization_unit']['name'] ?? null;
        if (! is_string($unitName) || trim($unitName) === '') {
            return;
        }

        $unit = Unit::whereRaw('LOWER(name) = ?', [strtolower(trim($unitName))])->first();
        if (! $unit) {
            return;
        }

        $employee = $user->employee;
        if (! $employee) {
            // employees: nip, full_name, job_position, structural_role, profession, unit_id semua NOT NULL.
            Employee::create([
                'user_id' => $user->id,
                'nip' => $ssoUserData['nik'] ?? ('SSO' . $user->id),
                'full_name' => $user->name,
                'job_position' => $ssoUserData['role']['display_name'] ?? $ssoUserData['role']['name'] ?? '-',
                'structural_role' => $ssoUserData['role']['name'] ?? '-',
                'profession' => '-',
                'unit_id' => $unit->id,
            ]);

            return;
        }

        if ((int) $employee->unit_id !== (int) $unit->id) {
            $employee->forceFill(['unit_id' => $unit->id])->saveQuietly();
        }
    }

    protected function resolveLocalRoleId(?string $remoteRoleName, $currentRoleId = null): ?int
    {
        $candidates = [];

        if (is_string($remoteRoleName) && trim($remoteRoleName) !== '') {
            $candidates[] = trim($remoteRoleName);
            if (strtolower(trim($remoteRoleName)) === 'user') {
                $candidates[] = Role::SYSTEM_STAFF;
            }
            $default = config('services.sso.default_role');
            if (is_string($default) && trim($default) !== '') {
                $candidates[] = trim($default);
            }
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

        $default = config('services.sso.default_role');
        if (is_string($default) && trim($default) !== '') {
            return Role::whereRaw('LOWER(name) = ?', [strtolower(trim($default))])->value('id');
        }

        return null;
    }
}
