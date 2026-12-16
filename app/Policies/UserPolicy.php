<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->role === User::ROLE_ADMIN && $actor->account_status === 'active';
    }

    public function view(User $actor, User $target): bool
    {
        return $this->viewAny($actor) && ! $actor->is($target) && $target->isMarketplaceAccount();
    }

    public function update(User $actor, User $target): bool
    {
        return $this->view($actor, $target);
    }

    public function requestPasswordRecovery(User $actor, User $target): bool
    {
        return $this->view($actor, $target) && $target->account_status === 'active' && $target->hasVerifiedEmail();
    }

    public function manageAccountStatus(User $actor, User $target): bool
    {
        return $this->view($actor, $target) && in_array($target->account_status, ['active', 'suspended'], true);
    }
}
