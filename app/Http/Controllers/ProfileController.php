<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\TwoFactorAuth;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
            'avatar' => $request->user()->avatar,
            'twoFactor' => TwoFactorAuth::appliesTo($request->user()) ? [
                'enabled' => (bool) $request->user()->two_factor_confirmed_at,
                'recoveryCodesLeft' => count($request->user()->two_factor_recovery_codes ?? []),
            ] : null,
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        // Los expedientes de crédito y la bitácora se conservan por el plazo legal: esas cuentas no se borran
        $customer = \App\Models\Customer::where('user_id', $user->id)->first();
        if ($customer?->hasRetainedRecords() || $user->isStaff()) {
            return back()->withErrors([
                'password' => $user->isStaff()
                    ? 'Las cuentas del equipo no se borran; pide a un administrador que la desactive.'
                    : 'Tu cuenta está ligada a un crédito cuyo expediente debemos conservar por ley, así que no se puede eliminar. Si quieres dejar de recibir comunicaciones, contáctanos.',
            ]);
        }

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }

    public function updateAvatar(Request $request)
    {
        $request->validate([
            'avatar' => ['required', 'image', 'max:1024'],
        ]);

        $path = $request->file('avatar')->store('avatars', 'public');

        $request->user()->update(['avatar' => "storage/$path"]);

        return redirect()->back()->with('success', 'Avatar actualizado correctamente');
    }
}
