<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The confidentiality agreement, for people who did not accept it at registration (App\Http\Middleware\EnsureAgreementAccepted). */
class AgreementController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        if ($request->user()->hasAcceptedAgreement()) {
            return redirect('/dashboard');
        }

        return view('auth.agreement');
    }

    public function accept(Request $request): RedirectResponse
    {
        $request->validate(['agreement' => ['accepted']]);

        $user = $request->user();
        if (! $user->hasAcceptedAgreement()) {
            $user->forceFill(['agreement_accepted_at' => now()])->save();
        }

        return redirect()->intended('/dashboard');
    }
}
