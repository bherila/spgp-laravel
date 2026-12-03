<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The confidentiality agreement is this application's own admission rule. People who registered
 * here accepted it then; people the provider admits (an invite code redeemed at the provider, or
 * someone an administrator added) accept it here before anything else.
 */
class EnsureAgreementAccepted
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User && ! $user->hasAcceptedAgreement()) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => 'Accept the confidentiality agreement first.', 'agreement_url' => route('agreement.show')], 403);
            }

            return redirect()->guest(route('agreement.show'));
        }

        return $next($request);
    }
}
