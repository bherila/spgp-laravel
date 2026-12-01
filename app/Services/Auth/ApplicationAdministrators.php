<?php

namespace App\Services\Auth;

use App\Models\User;
use BWH\Auth\OAuth\DelegatedAccess\DelegatedAccessSettings;
use Illuminate\Support\Collection;

/**
 * Who administers this application (`users.is_admin`), and who may change that. It is managed
 * from the identity provider's directory through delegated access
 * (App\Services\Auth\DelegatedApplicationAccess).
 */
final readonly class ApplicationAdministrators
{
    public function __construct(private DelegatedAccessSettings $settings) {}

    /** An administrator bound to the provider: someone the provider can vouch for. */
    public function eligible(User $user): bool
    {
        return $user->isAdmin()
            && $user->oauth_provider === $this->settings->bindingIssuer()
            && is_string($user->oauth_subject) && $user->oauth_subject !== '';
    }

    /**
     * Call within the mutation transaction: every role writer locks the administrators, plus
     * actor and target, in ID order.
     *
     * @return Collection<int, User>
     */
    public function lockDirectory(int $actorId, ?int $targetId): Collection
    {
        return User::query()->where(fn ($query) => $query->where('is_admin', true)
            ->orWhereIn('id', array_filter([$actorId, $targetId])))
            ->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * An eligible administrator may change anyone's role but their own, and never remove the
     * last eligible administrator.
     *
     * @param  Collection<int, User>  $directory
     */
    public function canChange(User $actor, User $target, Collection $directory): bool
    {
        return $this->eligible($actor) && $target->id !== $actor->id
            && ! ($this->eligible($target) && $directory->filter(fn (User $user): bool => $this->eligible($user))->count() <= 1);
    }
}
