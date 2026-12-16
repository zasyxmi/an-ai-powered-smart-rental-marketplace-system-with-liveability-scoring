<?php

namespace App\Policies;

use App\Models\Property;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class PropertyPolicy
{
    public function adminViewAny(User $user): bool
    {
        return $user->role === User::ROLE_ADMIN && $user->account_status === 'active';
    }

    public function adminModerate(User $user, Property $property): bool
    {
        return $this->adminViewAny($user) && $property->exists;
    }

    public function viewAny(User $user): bool
    {
        return $user->role === 'landlord' && $user->account_status === 'active'
            && $user->hasVerifiedEmail() && $user->landlordProfile !== null;
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function view(User $user, Property $property): Response
    {
        return $this->viewAny($user) && $user->landlordProfile->id === $property->landlord_profile_id
            ? Response::allow() : Response::denyAsNotFound();
    }

    public function update(User $user, Property $property): Response
    {
        $ownership = $this->view($user, $property);
        if ($ownership->denied()) {
            return $ownership;
        }

        return in_array($property->status, array_merge(Property::OWNER_STATUSES, ['full']), true)
            ? Response::allow() : Response::deny('This listing is restricted by administration and cannot be changed.');
    }

    public function delete(User $user, Property $property): Response
    {
        return $this->update($user, $property);
    }
}
