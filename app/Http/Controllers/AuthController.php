<?php

namespace App\Http\Controllers;

use App\Support\IdentityProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Registration is a season invite code redeemed at the identity provider embedded at /auth
 * (docs/season-codes.md): the provider proves the address, creates the identity and admits the
 * person, and their first sign-in here creates the account. This application never collects a
 * password. Sign-in, sign-out and recovery belong to the provider too
 * (Auth\ProviderLoginController), and people are managed in its directory administration
 * (/auth/admin/users).
 */
class AuthController extends Controller
{
    /**
     * Send people to the provider's code page, with the code filled in when the link carries one.
     */
    public function showRegister(Request $request): RedirectResponse
    {
        if (Auth::check()) {
            return redirect('/dashboard');
        }

        return redirect()->away(IdentityProvider::codesUrl($request->query('code')));
    }
}
