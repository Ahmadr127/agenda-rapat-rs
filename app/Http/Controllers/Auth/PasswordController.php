<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\SsoPasswordService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller
{
    public function __construct(protected SsoPasswordService $passwords)
    {
    }

    /**
     * Update the user's password.
     *
     * Password diubah TERPUSAT di main-sso (K2): jangan Hash::make lokal.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['required', 'string'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $result = $this->passwords->change(
            $request->user(),
            $validated['current_password'],
            $validated['password'],
        );

        if (! $result['ok']) {
            $errors = $result['errors'] ?? [];

            if (empty($errors)) {
                $errors = ['password' => [$result['message'] ?? 'Gagal mengubah password.']];
            }

            return back()->withErrors($errors, 'updatePassword');
        }

        return back()->with('status', 'password-updated');
    }
}
