<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\ProviderRegistration;
use App\Support\SignIn;
use BWH\Auth\Models\AuthAuditLog;
use BWH\Auth\OAuth\Session\RememberedProviderLogins;
use BWH\Auth\Support\PasswordChangeSessions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    /**
     * Display the users admin page.
     */
    public function index()
    {
        return view('admin.users', ['pageData' => ['users' => $this->users()]]);
    }

    /**
     * Get all users as JSON.
     */
    public function list(Request $request)
    {
        return response()->json($this->users());
    }

    private function users()
    {
        return User::query()
            ->withCount('passRequests as pass_request_count')
            ->with('inviteCodes:id,invite_code')
            ->addSelect(['last_login_at' => AuthAuditLog::query()
                ->select('created_at')
                ->whereColumn('user_id', 'users.id')
                ->where('event', AuthAuditLog::EVENT_LOGIN_SUCCEEDED)
                ->latest()
                ->limit(1),
            ])
            ->orderBy('created_at', 'desc')
            ->get();
    }

    /**
     * Store a new user (admin only).
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'string', 'min:8'],
            'is_admin' => ['sometimes', 'boolean'],
        ]);

        $user = User::create([
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'is_admin' => $validated['is_admin'] ?? false,
        ]);
        // Admin-created users are considered verified
        $user->markEmailAsVerified();

        // Under embedded sign-in the person signs in at the provider, so the account needs its
        // provider identity too. If the provider cannot be reached, the scheduled
        // spgp:register-pending-identities finishes it.
        if (SignIn::embedded()) {
            app(ProviderRegistration::class)->register($user);
        }

        return response()->json($user->fresh(), 201);
    }

    /**
     * Update a user.
     */
    public function update(Request $request, int $id)
    {
        // Keep the guard's model current when an administrator edits their own
        // password, without changing the acting identity when editing someone else.
        $actor = $request->user();
        $user = $actor instanceof User && $actor->getKey() === $id
            ? $actor
            : User::findOrFail($id);

        $validated = $request->validate([
            'first_name' => ['sometimes', 'string', 'max:255'],
            'last_name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'string', 'email', 'max:255', 'unique:users,email,'.$id],
            'is_admin' => ['sometimes', 'boolean'],
            'password' => ['sometimes', 'string', 'min:8', 'max:1024'],
        ]);

        // Under embedded sign-in the provider owns the sign-in address and password: a change
        // here would not reach it, and the next sign-in would overwrite the address. The editor
        // always sends the address, so only a different one is refused.
        if (SignIn::embedded()) {
            $errors = [];
            if (array_key_exists('email', $validated) && strcasecmp($validated['email'], (string) $user->email) !== 0) {
                $errors['email'] = 'The sign-in address is managed at the identity provider (/auth/admin/users).';
            }
            if (array_key_exists('password', $validated)) {
                $errors['password'] = 'Passwords are managed at the identity provider (/auth/admin/users).';
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            unset($validated['email']);
        }

        $newPassword = $validated['password'] ?? null;

        if ($newPassword !== null) {
            $validated['password'] = Hash::make($newPassword);
            $validated = array_merge($validated, PasswordChangeSessions::rotatedRememberToken($user));
        }

        $user->forceFill($validated)->save();

        if ($newPassword !== null) {
            PasswordChangeSessions::endOthers($request, $user, $newPassword);
        }

        return response()->json($user);
    }

    /**
     * Delete a user and their pass requests (cascade).
     */
    public function destroy(int $id)
    {
        $user = User::findOrFail($id);

        // Prevent deleting yourself
        if ($user->id === auth()->id()) {
            return response()->json(['message' => 'Cannot delete yourself'], 403);
        }

        DB::transaction(function () use ($user): void {
            $user->delete();
            app(RememberedProviderLogins::class)->forgetUser((string) $user->getAuthIdentifier());
        });

        return response()->json(['message' => 'User deleted successfully']);
    }
}
