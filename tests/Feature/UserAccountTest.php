<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UserAccountTest extends TestCase
{
    use RefreshDatabase;

    private function createManager(): User
    {
        $unit = Unit::create(['name' => 'IT']);

        $user = User::factory()->create();

        Employee::create([
            'nip' => '900000000000000001',
            'full_name' => 'Manager IT',
            'unit_id' => $unit->id,
            'job_position' => 'MANAGER IT',
            'structural_role' => 'Manager',
            'profession' => 'Administrasi',
            'user_id' => $user->id,
        ]);

        return $user;
    }

    private function createPlainEmployee(string $nip = '900000000000000002'): Employee
    {
        $unit = Unit::create(['name' => 'Unit '.$nip]);

        return Employee::create([
            'nip' => $nip,
            'full_name' => 'Pegawai '.$nip,
            'unit_id' => $unit->id,
            'job_position' => 'Pelaksana',
            'structural_role' => 'Staf',
            'profession' => 'Administrasi',
        ]);
    }

    public function test_manager_can_create_account_linked_to_employee(): void
    {
        $manager = $this->createManager();
        $employee = $this->createPlainEmployee();

        $response = $this->actingAs($manager)->post(route('admin.users.store'), [
            'employee_id' => $employee->id,
            'name' => 'Akun Baru',
            'username' => 'akun.baru',
            'email' => 'akun.baru@rsazra.co.id',
        ]);

        $response->assertRedirect(route('admin.users.index'));

        $user = User::where('username', 'akun.baru')->firstOrFail();
        // K2: password tidak lagi ditetapkan lokal; hash acak tidak bisa dipakai login.
        $this->assertFalse(Hash::check('rsazra2026', $user->password));
        $this->assertFalse(Hash::check('secret123', $user->password));
        $this->assertSame($user->id, $employee->refresh()->user_id);
    }

    public function test_create_does_not_use_default_password(): void
    {
        $manager = $this->createManager();
        $employee = $this->createPlainEmployee();

        $this->actingAs($manager)->post(route('admin.users.store'), [
            'employee_id' => $employee->id,
            'name' => 'Akun Default',
            'username' => 'akun.default',
            'email' => 'akun.default@rsazra.co.id',
        ])->assertRedirect(route('admin.users.index'));

        $user = User::where('username', 'akun.default')->firstOrFail();
        $this->assertFalse(Hash::check('rsazra2026', $user->password));
        $this->assertNotNull($user->password);
    }

    public function test_admin_reset_password_requires_sso_link(): void
    {
        $manager = $this->createManager();
        $user = User::factory()->create(['sso_id' => null]);

        $this->actingAs($manager)
            ->from(route('admin.users.change-password', $user))
            ->put(route('admin.users.update-password', $user), [
                'password' => 'password-baru-123',
                'password_confirmation' => 'password-baru-123',
            ])
            ->assertSessionHasErrors('password');

        $this->assertFalse(Hash::check('password-baru-123', $user->refresh()->password));
    }

    public function test_admin_reset_password_goes_through_sso(): void
    {
        $manager = $this->createManager();
        $user = User::factory()->create(['sso_id' => 4242, 'sso_sync_version' => 1]);

        $ssoHash = Hash::make('password-baru-123');

        \Illuminate\Support\Facades\Http::fake([
            '*/oauth/token' => \Illuminate\Support\Facades\Http::response(['access_token' => 'tok', 'expires_in' => 3600], 200),
            '*/api/sync/password/reset' => \Illuminate\Support\Facades\Http::response([
                'status' => 'success',
                'data' => ['sso_id' => 4242, 'sync_version' => 7, 'password' => $ssoHash],
            ], 200),
        ]);

        $this->actingAs($manager)
            ->put(route('admin.users.update-password', $user), [
                'password' => 'password-baru-123',
                'password_confirmation' => 'password-baru-123',
            ])
            ->assertRedirect(route('admin.users.index'));

        $user->refresh();
        $this->assertTrue(Hash::check('password-baru-123', $user->password));
        $this->assertSame(7, $user->sso_sync_version);
    }

    public function test_cannot_create_second_account_for_same_employee(): void
    {
        $manager = $this->createManager();
        $employee = $this->createPlainEmployee();
        $employee->update(['user_id' => User::factory()->create()->id]);

        $response = $this->actingAs($manager)->post(route('admin.users.store'), [
            'employee_id' => $employee->id,
            'name' => 'Duplikat',
            'username' => 'duplikat',
            'email' => 'duplikat@rsazra.co.id',
        ]);

        $response->assertSessionHasErrors('employee_id');
        $this->assertNull(User::where('username', 'duplikat')->first());
    }

    public function test_manager_can_update_account_and_unit(): void
    {
        $manager = $this->createManager();
        $employee = $this->createPlainEmployee();
        $user = User::factory()->create();
        $employee->update(['user_id' => $user->id]);

        $newUnit = Unit::create(['name' => 'Unit Baru']);

        $response = $this->actingAs($manager)->put(route('admin.users.update', $user), [
            'name' => 'Nama Baru',
            'username' => $user->username,
            'email' => $user->email,
            'unit_id' => $newUnit->id,
        ]);

        $response->assertRedirect(route('admin.users.index'));
        $this->assertSame('Nama Baru', $user->refresh()->name);
        $this->assertSame($newUnit->id, $employee->refresh()->unit_id);
    }

    public function test_manager_can_delete_account_but_employee_remains(): void
    {
        $manager = $this->createManager();
        $employee = $this->createPlainEmployee();
        $user = User::factory()->create();
        $employee->update(['user_id' => $user->id]);

        $response = $this->actingAs($manager)->delete(route('admin.users.destroy', $user));

        $response->assertRedirect(route('admin.users.index'));
        $this->assertNull(User::find($user->id));
        $this->assertNotNull(Employee::find($employee->id));
        $this->assertNull($employee->refresh()->user_id);
    }

    public function test_manager_cannot_delete_own_account(): void
    {
        $manager = $this->createManager();

        $response = $this->actingAs($manager)->delete(route('admin.users.destroy', $manager));

        $response->assertForbidden();
        $this->assertNotNull(User::find($manager->id));
    }

    public function test_regular_user_cannot_manage_accounts(): void
    {
        $user = User::factory()->create();
        // Akun biasa: tanpa role apa pun (factory memberi superadmin).
        $user->roles()->detach();
        $employee = $this->createPlainEmployee();

        $this->actingAs($user)->get(route('admin.users.index'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.users.create'))->assertForbidden();
        $this->actingAs($user)->post(route('admin.users.store'), [
            'employee_id' => $employee->id,
            'name' => 'X',
            'username' => 'x',
            'email' => 'x@rsazra.co.id',
        ])->assertForbidden();
    }

    public function test_manager_can_save_digital_signature_on_account_update(): void
    {
        Storage::fake('public');
        $manager = $this->createManager();

        $response = $this->actingAs($manager)->put(route('admin.users.update', $manager), [
            'name' => $manager->name,
            'username' => $manager->username,
            'email' => $manager->email,
            'signature_data' => 'data:image/png;base64,'.base64_encode('fake-png-bytes'),
        ]);

        $response->assertRedirect(route('admin.users.index'));
        $path = $manager->refresh()->signature_path;
        $this->assertStringStartsWith('user-signatures/', $path);
        Storage::disk('public')->assertExists($path);
    }

    public function test_manager_can_create_account_with_digital_signature(): void
    {
        Storage::fake('public');
        $manager = $this->createManager();
        $employee = $this->createPlainEmployee('900000000000000009');

        $response = $this->actingAs($manager)->post(route('admin.users.store'), [
            'employee_id' => $employee->id,
            'name' => 'Akun TTD',
            'username' => 'akun.ttd',
            'email' => 'akun.ttd@rsazra.co.id',
            'signature_data' => 'data:image/png;base64,'.base64_encode('fake-png-bytes'),
        ]);

        $response->assertRedirect(route('admin.users.index'));
        $user = User::where('username', 'akun.ttd')->firstOrFail();
        $this->assertStringStartsWith('user-signatures/', $user->signature_path);
        Storage::disk('public')->assertExists($user->signature_path);
    }
}
