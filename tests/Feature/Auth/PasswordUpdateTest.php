<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PasswordUpdateTest extends TestCase
{
    use RefreshDatabase;

    private function fakeSso(): void
    {
        Http::fake([
            '*/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600], 200),
            '*/api/sync/password' => Http::response([
                'status' => 'success',
                'data' => [
                    'sso_id' => 9001,
                    'sync_version' => 5,
                    'password' => Hash::make('new-password'),
                ],
            ], 200),
        ]);
    }

    public function test_password_can_be_updated(): void
    {
        $user = User::factory()->create(['sso_id' => 9001, 'sso_sync_version' => 4]);
        $this->fakeSso();

        $response = $this
            ->actingAs($user)
            ->from('/profile')
            ->put('/password', [
                'current_password' => 'password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        // K2: hash baru berasal dari SSO, bukan Hash::make lokal.
        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
        $this->assertSame(5, $user->sso_sync_version);
    }

    public function test_correct_password_must_be_provided_to_update_password(): void
    {
        $user = User::factory()->create(['sso_id' => 9001, 'sso_sync_version' => 4]);

        Http::fake([
            '*/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600], 200),
            '*/api/sync/password' => Http::response([
                'code' => 'invalid_current_password',
                'message' => 'Password saat ini tidak sesuai.',
                'errors' => ['current_password' => ['Password saat ini tidak sesuai.']],
            ], 422),
        ]);

        $response = $this
            ->actingAs($user)
            ->from('/profile')
            ->put('/password', [
                'current_password' => 'wrong-password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

        $response
            ->assertSessionHasErrorsIn('updatePassword', 'current_password')
            ->assertRedirect('/profile');

        $this->assertTrue(Hash::check('password', $user->refresh()->password));
        $this->assertSame(4, $user->sso_sync_version);
    }
}
