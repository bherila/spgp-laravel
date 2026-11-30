<?php

namespace App\Http\Controllers;

use App\Models\InviteCode;
use App\Models\User;
use App\Services\Auth\ProviderRegistration;
use BWH\Auth\Models\AuthAuditLog;
use BWH\Auth\Support\ClientIp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Registration (invite code and agreement) and admin impersonation. Sign-in, sign-out and
 * recovery belong to the identity provider embedded at /auth (Auth\ProviderLoginController).
 */
class AuthController extends Controller
{
    /**
     * Show the registration form.
     */
    public function showRegister()
    {
        if (Auth::check()) {
            return redirect('/dashboard');
        }

        return view('auth.register');
    }

    /**
     * Handle registration request.
     */
    public function register(Request $request)
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'string', 'max:1024', 'confirmed', PasswordRule::defaults()],
            'invite_code' => ['required', 'string'],
            // user must agree to confidentially keep program details
            'agreement' => ['accepted'],
        ]);

        // Validate invite code
        $inviteCode = InviteCode::where('invite_code', $validated['invite_code'])->first();

        if (! $inviteCode) {
            return back()->withErrors([
                'invite_code' => 'Invalid invite code.',
            ])->withInput();
        }

        if (! $inviteCode->canBeUsed()) {
            Log::info("Invite code {$inviteCode->invite_code} is exhausted. Usage: {$inviteCode->users()->count()}, Max: {$inviteCode->max_number_of_uses}");

            return back()->withErrors([
                'invite_code' => 'This invite code has reached its maximum number of uses.',
            ])->withInput();
        }

        $user = User::create([
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
        ]);

        // Attach invite code to user
        $user->inviteCodes()->attach($inviteCode->id);

        // The person signs in at the provider next, and its first emailed code proves the
        // address. If the provider could not be reached, spgp:register-pending-identities
        // finishes the account.
        $ready = app(ProviderRegistration::class)->register($user);

        return response()->view('auth.registered', ['ready' => $ready]);
    }

    /**
     * Impersonate a user (admin only).
     */
    public function impersonate(Request $request, $id)
    {
        $admin = $request->user();

        if (! $admin->isAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $user = User::findOrFail($id);

        AuthAuditLog::create([
            'user_id' => $user->id,
            'acting_user_id' => $admin->id,
            'email' => $user->email,
            'event' => AuthAuditLog::EVENT_LOGIN_SUCCEEDED,
            'auth_method' => 'impersonation',
            'succeeded' => true,
            'ip_address' => ClientIp::resolve($request),
            'user_agent' => $request->userAgent(),
            'session_id' => $request->hasSession() ? $request->session()->getId() : null,
            'metadata' => ['impersonated_by' => $admin->email],
        ]);

        Auth::login($user);
        $request->session()->regenerate();

        return response()->json([
            'message' => 'Now logged in as '.$user->first_name,
            'redirect' => '/dashboard',
        ]);
    }
}
