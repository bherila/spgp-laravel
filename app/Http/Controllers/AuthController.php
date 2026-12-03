<?php

namespace App\Http\Controllers;

use App\Models\InviteCode;
use App\Models\User;
use App\Services\Auth\ProviderRegistration;
use App\Services\SeasonCodes\SeasonCodeRedemptions;
use App\Support\IdentityProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Registration (invite code and agreement), while season codes live in this application. Once
 * they live at the identity provider (docs/season-codes.md) it sends people to the provider's
 * code page instead. Sign-in, sign-out and recovery belong to the
 * identity provider embedded at /auth (Auth\ProviderLoginController), and people are managed in
 * its directory administration (/auth/admin/users).
 */
class AuthController extends Controller
{
    /**
     * Show the registration form.
     */
    public function showRegister(Request $request)
    {
        if (Auth::check()) {
            return redirect('/dashboard');
        }

        if (SeasonCodeRedemptions::atProvider()) {
            return redirect()->away(IdentityProvider::codesUrl($request->query('code')));
        }

        return view('auth.register');
    }

    /**
     * Handle registration request.
     */
    public function register(Request $request)
    {
        // Season codes are redeemed at the provider, which proves the address and admits the
        // person; their first sign-in here creates the account (docs/season-codes.md).
        if (SeasonCodeRedemptions::atProvider()) {
            return redirect()->away(IdentityProvider::codesUrl($request->input('invite_code')));
        }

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

        // Counting and attaching under the code's row lock: two registrations for its last use
        // at once would otherwise both see it available.
        $user = DB::transaction(function () use ($inviteCode, $validated): ?User {
            $locked = InviteCode::query()->lockForUpdate()->find($inviteCode->id);
            if ($locked === null || ! $locked->canBeUsed()) {
                return null;
            }

            $user = User::create([
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
            ]);
            $user->forceFill(['agreement_accepted_at' => now()])->save();
            $user->inviteCodes()->attach($locked->id);

            return $user;
        });

        if ($user === null) {
            Log::info("Invite code #{$inviteCode->id} is exhausted.");

            return back()->withErrors([
                'invite_code' => 'This invite code has reached its maximum number of uses.',
            ])->withInput();
        }

        // The person signs in at the provider next, and its first emailed code proves the
        // address. If the provider could not be reached, spgp:register-pending-identities
        // finishes the account.
        $ready = app(ProviderRegistration::class)->register($user);

        return response()->view('auth.registered', ['ready' => $ready]);
    }
}
