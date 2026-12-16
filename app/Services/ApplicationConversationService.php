<?php

namespace App\Services;

use App\Models\ChatThread;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

class ApplicationConversationService
{
    public const TERMINAL_STATUSES = ['rejected', 'cancelled', 'withdrawn', 'expired'];

    /** No persistent cache: deploying the migration takes effect on the next request. */
    public function ready(): bool
    {
        return Schema::hasColumns('chat_threads', ['rental_application_id', 'tenant_id', 'landlord_id', 'property_id', 'status', 'opened_at', 'closed_at', 'last_message_at'])
            && Schema::hasColumns('chat_messages', ['chat_thread_id', 'sender_id', 'message', 'message_type', 'attachment_path', 'read_at', 'created_at', 'updated_at']);
    }

    /** Called only immediately after insertion, inside the existing submission transaction/property lock. */
    public function openForSubmission(RentalApplication $application, Property $property): ?ChatThread
    {
        if (! $this->ready()) {
            return null;
        }

        if (DB::transactionLevel() < 1 || ! $application->exists || ! $application->wasRecentlyCreated
            || $application->status !== 'pending' || $application->property_id !== $property->id) {
            throw new \LogicException('Conversation creation requires a newly submitted application transaction.');
        }

        $tenantId = (int) $application->tenantProfile()->value('user_id');
        $landlordId = (int) $property->landlordProfile()->value('user_id');

        return $this->insert($application, $tenantId, $landlordId);
    }

    /** Lock the common property before the application, matching the application review workflow. */
    public function initialize(User $actor, int $applicationId): ChatThread
    {
        Gate::forUser($actor)->authorize('viewAny', ChatThread::class);
        abort_unless($this->ready(), 503, 'Conversations are not available yet.');

        return DB::transaction(function () use ($actor, $applicationId): ChatThread {
            $reference = RentalApplication::findOrFail($applicationId);
            Property::whereKey($reference->property_id)->lockForUpdate()->firstOrFail();
            $application = RentalApplication::whereKey($applicationId)->lockForUpdate()->firstOrFail();
            abort_unless($application->property_id === $reference->property_id, 409, 'The application changed. Please reload.');
            $existing = ChatThread::where('rental_application_id', $application->id)->lockForUpdate()->first();
            if ($existing !== null) {
                Gate::forUser($actor)->authorize('view', $existing);

                return $existing;
            }

            /** Only accepted immutable tenancy identity is evidence for a historical missing thread. */
            $rental = Rental::where('rental_application_id', $application->id)->whereNotNull('customer_accepted_at')->first();
            $tenantId = (int) $application->tenantProfile()->value('user_id');
            $landlordId = (int) $rental?->landlord_id;
            $tenant = $actor->role === 'tenant' && $actor->id === $tenantId;
            $landlord = $actor->role === 'landlord' && $landlordId > 0 && $actor->id === $landlordId;
            abort_unless($tenant || $landlord, 404);
            abort_unless(in_array($application->status, ['pending', 'approved'], true), 409, 'This application cannot start a conversation.');
            abort_unless($rental !== null && $landlordId > 0 && $landlordId !== $tenantId
                && (int) $rental->customer_id === $tenantId && (int) $rental->property_id === $application->property_id,
                409, 'The original conversation participants require review.');

            return $this->insert($application, $tenantId, $landlordId);
        }, 3);
    }

    private function insert(RentalApplication $application, int $tenantId, int $landlordId): ChatThread
    {
        if ($tenantId < 1 || $landlordId < 1 || $tenantId === $landlordId) {
            throw new \LogicException('Invalid conversation participants.');
        }

        $existing = ChatThread::where('rental_application_id', $application->id)->lockForUpdate()->first();
        if ($existing !== null) {
            abort_unless($existing->tenant_id === $tenantId && $existing->landlord_id === $landlordId
                && $existing->property_id === $application->property_id, 409, 'Conversation participants require review.');

            return $existing;
        }

        $thread = new ChatThread;
        $thread->rental_application_id = $application->id;
        $thread->tenant_id = $tenantId;
        $thread->landlord_id = $landlordId;
        $thread->property_id = $application->property_id;
        $thread->status = 'active';
        $thread->opened_at = now();
        $thread->closed_at = null;
        $thread->last_message_at = null;
        $thread->save();

        return $thread;
    }

    /** Used by the existing application status writer; no new lifecycle endpoint. */
    public function closeForApplication(RentalApplication $application): void
    {
        if (! in_array($application->status, self::TERMINAL_STATUSES, true) || ! $this->ready()) {
            return;
        }

        ChatThread::where('rental_application_id', $application->id)->whereNull('closed_at')
            ->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);
    }

    public function forParticipant(User $actor): Builder
    {
        Gate::forUser($actor)->authorize('viewAny', ChatThread::class);
        abort_unless($this->ready(), 503, 'Conversations are not available yet.');

        return ChatThread::where($actor->role === 'tenant' ? 'tenant_id' : 'landlord_id', $actor->id)
            ->withCount(['messages as unread_count' => fn (Builder $query): Builder => $query->whereNull('read_at')
                ->whereColumn('chat_messages.sender_id', 'chat_threads.'.($actor->role === 'tenant' ? 'landlord_id' : 'tenant_id'))])
            ->where('tenant_id', '>', 0)->where('landlord_id', '>', 0)->where('property_id', '>', 0)
            ->whereColumn('tenant_id', '!=', 'landlord_id')
            ->with(['tenant', 'landlord', 'property:id,title',
                'rentalApplication:id,status', 'latestMessage:id,chat_thread_id,sender_id,message,message_type,created_at']);
    }

    /** One lifecycle decision for the composer, policy and transactional message writer. */
    public function permitsMessages(ChatThread $thread): bool
    {
        return $thread->status === 'active' && $thread->closed_at === null
            && in_array($thread->rentalApplication?->status, ['pending', 'approved'], true);
    }

    /**
     * Application detail entry points never initialize conversations while rendering a GET.
     *
     * @return array{thread: ?ChatThread, can_initialize: bool}
     */
    public function entry(User $actor, RentalApplication $application): array
    {
        if (! $this->ready() || ! Gate::forUser($actor)->allows('viewAny', ChatThread::class)) {
            return ['thread' => null, 'can_initialize' => false];
        }

        $thread = ChatThread::where('rental_application_id', $application->id)->first();
        if ($thread !== null) {
            return ['thread' => Gate::forUser($actor)->allows('view', $thread) ? $thread : null, 'can_initialize' => false];
        }

        $rental = $application->rental;
        $tenantId = (int) $application->tenantProfile()->value('user_id');
        $participant = ($actor->role === 'tenant' && $actor->id === $tenantId)
            || ($actor->role === 'landlord' && $actor->id === (int) $rental?->landlord_id);

        return ['thread' => null, 'can_initialize' => $participant && $rental?->customer_accepted_at !== null
            && (int) $rental?->landlord_id > 0 && (int) $rental?->landlord_id !== $tenantId
            && (int) $rental?->customer_id === $tenantId && (int) $rental?->property_id === $application->property_id
            && in_array($application->status, ['pending', 'approved'], true)];
    }
}
