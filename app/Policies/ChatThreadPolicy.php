<?php

namespace App\Policies;

use App\Models\ChatThread;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\ApplicationConversationService;
use Illuminate\Auth\Access\Response;

class ChatThreadPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->account_status === 'active' && $user->hasVerifiedEmail()
            && in_array($user->role, ['tenant', 'landlord'], true);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    /** Creation permission is separate from historical access. No landlord ID comes from a request. */
    public function initiate(User $user, RentalApplication $application): bool
    {
        return $this->create($user) && $application->exists
            && app(ApplicationConversationService::class)->entry($user, $application)['can_initialize'];
    }

    /** Missing legacy participant snapshots never fall back to current property ownership. */
    public function view(User $user, ChatThread $thread): Response
    {
        $raw = $thread->getAttributes();
        $tenant = filter_var($raw['tenant_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $landlord = filter_var($raw['landlord_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $property = filter_var($raw['property_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $participant = $this->viewAny($user) && $thread->exists && $tenant !== false && $landlord !== false
            && $property !== false && $tenant !== $landlord
            && (($user->role === 'tenant' && (int) $user->id === $tenant) || ($user->role === 'landlord' && (int) $user->id === $landlord));

        return $participant ? Response::allow() : Response::denyAsNotFound();
    }

    public function markRead(User $user, ChatThread $thread): bool
    {
        return $this->view($user, $thread)->allowed();
    }

    public function subscribe(User $user, ChatThread $thread): bool
    {
        return $this->view($user, $thread)->allowed();
    }

    /** Backend writers recheck this against locked, freshly loaded records. */
    public function sendMessage(User $user, ChatThread $thread): bool
    {
        return $this->view($user, $thread)->allowed()
            && app(ApplicationConversationService::class)->permitsMessages($thread);
    }

    public function update(User $user, ChatThread $thread): bool
    {
        return false;
    }

    public function delete(User $user, ChatThread $thread): bool
    {
        return false;
    }
}
