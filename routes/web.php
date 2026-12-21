<?php

use App\Http\Controllers\AgendaController;
use App\Http\Controllers\AgendaExternalMemberController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\BankSoalController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\EmployeeRecapController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicAgendaController;
use App\Http\Controllers\PublicAgendaInputController;
use App\Http\Controllers\PublicQuizController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\RoomController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UserController;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

// Public agenda list
Route::get('/', [PublicAgendaController::class, 'index'])->name('home');

// SSO Routes (Browser SSO — Authorization Code Grant, lihat integration-guide.blade.php)
Route::get('/auth/sso/redirect', function (Request $request) {
    $state = Str::random(40);
    $request->session()->put('sso_state', $state);
    $query = http_build_query([
        'client_id' => config('services.sso.client_id'),
        'redirect_uri' => config('services.sso.redirect_uri'),
        'response_type' => 'code',
        'scope' => '',
        'state' => $state,
    ]);
    return redirect(rtrim((string) config('services.sso.base_url'), '/') . '/oauth/authorize?' . $query);
})->middleware('web')->name('auth.sso.redirect');

$ssoCallback = function (Request $request) {
    $expected = $request->session()->pull('sso_state');
    if ($request->filled('state') && $expected) {
        abort_unless(hash_equals($expected, (string) $request->state), 419, 'Invalid SSO state.');
    }
    $base = rtrim((string) config('services.sso.base_url'), '/');

    // 1) Tukar code -> access_token (form-encoded)
    $tokenResponse = Http::asForm()->acceptJson()->post($base . '/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => config('services.sso.client_id'),
        'client_secret' => config('services.sso.client_secret'),
        'redirect_uri' => config('services.sso.redirect_uri'),
        'code' => $request->code,
    ]);

    if (! $tokenResponse->successful()) {
        $body = $tokenResponse->json() ?? [];
        $errDetail = $body['error_description'] ?? $body['error'] ?? $body['message'] ?? ('HTTP ' . $tokenResponse->status());
        Log::error('SSO token exchange failed', ['status' => $tokenResponse->status(), 'body' => $body]);

        return redirect('/login')->withErrors(['sso' => 'Gagal mendapatkan token dari SSO: ' . $errDetail]);
    }

    $accessToken = $tokenResponse->json('access_token');

    // 2) Ambil profil user SSO. Respons berbentuk { status, data: {...} }
    try {
        $userResponse = Http::withToken($accessToken)->acceptJson()->get($base . '/api/user');
        $ssoUser = $userResponse->json('data') ?? $userResponse->json();
    } catch (\Throwable $e) {
        Log::error('SSO User Fetch Exception', ['message' => $e->getMessage()]);
        return redirect('/login')->withErrors(['sso' => 'Koneksi ke SSO gagal: ' . $e->getMessage()]);
    }

    if (empty($ssoUser['nik'])) {
        return redirect('/login')->withErrors(['sso' => 'Gagal mengambil data user dari SSO. Akun SSO belum memiliki NIK.']);
    }

    // 3) Cocokkan user lokal: sso_id -> nik -> employee.nip -> email (termasuk soft-deleted)
    $localUser = ! empty($ssoUser['id']) ? User::withTrashed()->where('sso_id', $ssoUser['id'])->first() : null;
    $localUser ??= User::withTrashed()->where('nik', $ssoUser['nik'])->first();
    if (! $localUser) {
        $localUser = Employee::where('nip', $ssoUser['nik'])->first()?->user;
    }
    $localUser ??= ! empty($ssoUser['email']) ? User::withTrashed()->where('email', $ssoUser['email'])->first() : null;

    // 4) Upsert + simpan password hash SSO (source of truth) + resolve role/unit lokal.
    //    users.email NOT NULL di Agenda -> fallback dari NIK bila SSO tidak mengirim email.
    $attributes = [
        'sso_id' => $ssoUser['id'] ?? $localUser?->sso_id,
        'sso_sync_version' => $ssoUser['sync_version'] ?? $localUser?->sso_sync_version,
        'sso_synced_at' => now(),
        'nik' => $ssoUser['nik'],
        'name' => $ssoUser['name'],
        'email' => $ssoUser['email'] ?: ($localUser->email ?? (Str::slug($ssoUser['nik']) . '@sso.local')),
        'username' => $ssoUser['username'] ?: ($localUser->username ?? $ssoUser['nik']),
        'email_verified_at' => $localUser?->email_verified_at ?? now(),
    ];
    if (is_string($ssoUser['password'] ?? null) && $ssoUser['password'] !== '') {
        $attributes['password'] = $ssoUser['password']; // hash dari SSO
    }

    // Role: nama role SSO -> alias user=Staff -> SSO_DEFAULT_ROLE -> role lokal yang sudah ada.
    $roleId = null;
    $candidates = array_filter([
        $ssoUser['role']['name'] ?? null,
        strtolower((string) ($ssoUser['role']['name'] ?? '')) === 'user' ? Role::SYSTEM_STAFF : null,
        config('services.sso.default_role'),
    ]);
    foreach ($candidates as $candidate) {
        $role = Role::whereRaw('LOWER(name) = ?', [strtolower((string) $candidate)])->first();
        if ($role) {
            $roleId = $role->id;
            break;
        }
    }
    $roleId ??= $localUser?->roles->first()?->id;

    if ($localUser) {
        if ($localUser->trashed()) {
            $localUser->restore();
        }
        $localUser->fill($attributes)->save();
    } else {
        $attributes['password'] = $attributes['password'] ?? bcrypt(Str::random(32));
        $localUser = User::create($attributes);
    }

    if ($roleId) {
        $localUser->roles()->sync([$roleId]);
    }

    // Unit: /api/user hanya memberi {id, name, type} (id SSO != id lokal) -> resolve by name, simpan di employee.
    $unitName = $ssoUser['organization_unit']['name'] ?? null;
    if (is_string($unitName) && trim($unitName) !== '') {
        $unit = Unit::whereRaw('LOWER(name) = ?', [strtolower(trim($unitName))])->first();
        if ($unit) {
            $employee = $localUser->employee;
            if (! $employee) {
                // employees: nip, full_name, job_position, structural_role, profession, unit_id semua NOT NULL.
                Employee::create([
                    'user_id' => $localUser->id,
                    'nip' => $ssoUser['nik'],
                    'full_name' => $localUser->name,
                    'job_position' => $ssoUser['role']['display_name'] ?? $ssoUser['role']['name'] ?? '-',
                    'structural_role' => $ssoUser['role']['name'] ?? '-',
                    'profession' => '-',
                    'unit_id' => $unit->id,
                ]);
            } elseif ((int) $employee->unit_id !== (int) $unit->id) {
                $employee->forceFill(['unit_id' => $unit->id])->saveQuietly();
            }
        }
    }

    Auth::login($localUser, remember: true);
    $request->session()->regenerate();
    return redirect()->intended('/dashboard');
};

// Browser bisa memanggil salah satu bentuk path; Redirect URI di SSO = /auth/sso-callback.
Route::get('/auth/sso/callback', $ssoCallback)->middleware('web')->name('auth.sso.callback');
Route::get('/auth/sso-callback', $ssoCallback)->middleware('web');

Route::get('/dashboard', function () {
    return view('dashboard');
})
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name(
        'profile.edit',
    );
    Route::patch('/profile', [ProfileController::class, 'update'])->name(
        'profile.update',
    );
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name(
        'profile.destroy',
    );
});

// Admin routes
Route::middleware('auth')
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('employees/search', [
            EmployeeController::class,
            'search',
        ])->name('employees.search');
        Route::resource('employees', EmployeeController::class);
        Route::get('employee-recaps', [
            EmployeeRecapController::class,
            'index',
        ])->name('employee-recaps.index');
        Route::get('employee-recaps/export-csv', [
            EmployeeRecapController::class,
            'exportCsv',
        ])->name('employee-recaps.export-csv');
        Route::get('employee-recaps/{employee}/agendas', [
            EmployeeRecapController::class,
            'agendas',
        ])->name('employee-recaps.agendas.index');
        Route::get('employee-recaps/{employee}/agendas/export-csv', [
            EmployeeRecapController::class,
            'exportAgendasCsv',
        ])->name('employee-recaps.agendas.export-csv');
        Route::get('rooms/search', [RoomController::class, 'search'])->name(
            'rooms.search',
        );
        Route::resource('rooms', RoomController::class);
        Route::get('agendas/export-csv', [
            AgendaController::class,
            'exportCsv',
        ])->name('agendas.export-csv');
        Route::get('agendas/types/search', [
            AgendaController::class,
            'searchTypes',
        ])->name('agendas.types.search');
        Route::get('agendas/mine', [
            AgendaController::class,
            'mine',
        ])->name('agendas.mine');
        Route::resource('agendas', AgendaController::class);
        Route::delete('agendas/{agenda}/attendees/{employee}', [
            AgendaController::class,
            'removeAttendee',
        ])->name('agendas.attendees.destroy');

        Route::get('agendas/{agenda}/external-members', [
            AgendaExternalMemberController::class,
            'index',
        ])->name('agendas.external-members.index');

        Route::post('agendas/{agenda}/external-members', [
            AgendaExternalMemberController::class,
            'store',
        ])->name('agendas.external-members.store');

        Route::put('agendas/{agenda}/external-members/{member}', [
            AgendaExternalMemberController::class,
            'update',
        ])->name('agendas.external-members.update');

        Route::delete('agendas/{agenda}/external-members/{member}', [
            AgendaExternalMemberController::class,
            'destroy',
        ])->name('agendas.external-members.destroy');
        Route::post('agendas/{agenda}/notes', [
            AgendaController::class,
            'storeNote',
        ])->name('agendas.notes.store');
        Route::put('agendas/{agenda}/notes/{note}', [
            AgendaController::class,
            'updateNote',
        ])->name('agendas.notes.update');
        Route::delete('agendas/{agenda}/notes/{note}', [
            AgendaController::class,
            'destroyNote',
        ])->name('agendas.notes.destroy');
        Route::get('agendas/{agenda}/invitation-letter', [
            AgendaController::class,
            'invitationLetter',
        ])->name('agendas.invitation-letter');
        Route::get('agendas/{agenda}/invitation-preview', [
            AgendaController::class,
            'invitationPreview',
        ])->name('agendas.invitation-preview');
        Route::get('agendas/{agenda}/export-quiz-csv', [
            AgendaController::class,
            'exportQuizCsv',
        ])->name('agendas.export-quiz-csv');
        Route::get('agendas/{agenda}/export-pdf', [
            AgendaController::class,
            'exportPdf',
        ])->name('agendas.export-pdf');
        Route::get('units/search', [UnitController::class, 'search'])->name(
            'units.search',
        );
        Route::resource('units', UnitController::class);
        Route::get('bank-soals/search', [
            BankSoalController::class,
            'search',
        ])->name('bank-soals.search');
        Route::get('bank-soals/template', [
            BankSoalController::class,
            'downloadTemplate',
        ])->name('bank-soals.template');
        Route::resource('bank-soals', BankSoalController::class)->except(['show']);
        Route::get('roles/search', [RoleController::class, 'search'])->name(
            'roles.search',
        );

        // Account management — pemegang izin users.manage
        Route::middleware('can:users.manage')->group(function () {
            Route::get('users', [UserController::class, 'index'])->name('users.index');
            Route::get('users/create', [UserController::class, 'create'])->name('users.create');
            Route::post('users', [UserController::class, 'store'])->name('users.store');
            Route::get('users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
            Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
            Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
            Route::get('users/{user}/change-password', [UserController::class, 'editPassword'])->name('users.change-password');
            Route::put('users/{user}/change-password', [UserController::class, 'updatePassword'])->name('users.update-password');
        });

        // Role & permission management — pemegang izin roles.manage
        Route::middleware('can:roles.manage')->group(function () {
            Route::resource('roles', RoleController::class)->except(['show']);
        });
    });

// Public attendance routes
Route::get('/absen/{agenda}', [AttendanceController::class, 'show'])->name(
    'attendance.show',
);
Route::post('/absen/{agenda}/sign', [
    AttendanceController::class,
    'sign',
])->name('attendance.sign');
Route::delete('/absen/{agenda}/sign', [
    AttendanceController::class,
    'unsign',
])->name('attendance.unsign');
Route::post('/absen/{agenda}/pretest', [
    AttendanceController::class,
    'storePretest',
])->name('attendance.pretest.store');

// Public quiz routes (posttest)
Route::get('/absen/{agenda}/quiz', [PublicQuizController::class, 'show'])->name(
    'attendance.quiz',
);
Route::post('/absen/{agenda}/quiz', [
    PublicQuizController::class,
    'store',
])->name('attendance.quiz.store');

// Public agenda input (crowdsourced notes & images)
Route::get('/agenda/{agenda}/note', [
    PublicAgendaInputController::class,
    'showNote',
])->name('agenda.note.index');
Route::get('/agenda/{agenda}/image', [
    PublicAgendaInputController::class,
    'showImage',
])->name('agenda.image.index');
Route::post('/agenda/{agenda}/note', [
    PublicAgendaInputController::class,
    'storeNote',
])->name('agenda.note.store');
Route::put('/agenda/{agenda}/note/{note}', [
    PublicAgendaInputController::class,
    'updateNote',
])->name('agenda.note.update');
Route::delete('/agenda/{agenda}/note/{note}', [
    PublicAgendaInputController::class,
    'destroyNote',
])->name('agenda.note.destroy');
Route::post('/agenda/{agenda}/image', [
    PublicAgendaInputController::class,
    'storeImage',
])->name('agenda.image.store');

Route::get('/agenda/{agenda}/external-attend', [
    AgendaExternalMemberController::class,
    'publicShow',
])->name('agenda.external-attend.index');

Route::post('/agenda/{agenda}/external-attend', [
    AgendaExternalMemberController::class,
    'publicStore',
])->name('agenda.external-attend.store');

require __DIR__.'/auth.php';
