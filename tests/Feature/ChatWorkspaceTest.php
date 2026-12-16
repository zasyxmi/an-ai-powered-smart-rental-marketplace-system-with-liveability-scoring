<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\ApplicationConversationService;
use Illuminate\Support\Facades\DB;
use Tests\BuildsChatTestSchema;
use Tests\TestCase;

class ChatWorkspaceTest extends TestCase
{
    use BuildsChatTestSchema;

    private function thread(User $tenant, string $title): ChatThread
    {
        $property = Property::factory()->create(['title' => $title]);

        return DB::transaction(function () use ($tenant, $property): ChatThread {
            $application = new RentalApplication;
            $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $tenant->tenantProfile()->firstOrCreate()->id,
                'status' => 'pending', 'move_in_date' => today(), 'duration_months' => 6, 'requested_slots' => 1])->save();

            return app(ApplicationConversationService::class)->openForSubmission($application, $property);
        });
    }

    public function test_search_filters_and_pagination_remain_participant_scoped(): void
    {
        $tenant = User::factory()->create();
        $thread = $this->thread($tenant, 'Garden rental');
        $foreign = $this->thread(User::factory()->create(), 'Secret rental');
        ChatMessage::factory()->create(['chat_thread_id' => $thread->id, 'sender_id' => $thread->landlord_id]);
        $this->actingAs($tenant)->get(route('tenant.conversations.index', ['q' => 'Garden', 'filter' => 'unread']))
            ->assertOk()->assertSee('Garden rental')->assertDontSee('Secret rental');
        $this->get(route('tenant.conversations.index', ['q' => 'Secret']))->assertOk()->assertSee('No matching conversations');
        $this->get(route('tenant.conversations.index', ['q' => '#'.$thread->rental_application_id]))->assertOk()->assertSee('Garden rental');
        $this->get(route('tenant.conversations.index', ['filter' => 'closed']))->assertOk()->assertSee('No matching conversations');
        $thread->forceFill(['closed_at' => now(), 'status' => 'closed'])->save();
        $this->get(route('tenant.conversations.index', ['filter' => 'closed']))->assertOk()->assertSee('Garden rental');
        $this->get(route('tenant.conversations.index', ['filter' => 'invalid']))->assertSessionHasErrors('filter');
        $this->assertNull(ChatMessage::where('chat_thread_id', $thread->id)->first()->read_at);
        $this->get(route('tenant.conversations.show', $foreign))->assertNotFound();
    }

    public function test_shared_workspace_for_both_roles_preserves_safe_messages_and_closed_composer(): void
    {
        $tenant = User::factory()->create();
        $thread = $this->thread($tenant, 'Workspace rental');
        ChatMessage::factory()->create(['chat_thread_id' => $thread->id, 'sender_id' => $tenant->id, 'message' => '<script>alert(1)</script>']);
        foreach ([$tenant, $thread->landlord] as $actor) {
            $this->actingAs($actor)->get(route($actor->role.'.conversations.show', $thread))->assertOk()
                ->assertSee('chat-workspace--active')->assertSee('chat-sidebar')->assertSee('data-chat-scroll', false)
                ->assertSee('data-chat-message-form', false)->assertSee('is-selected')->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
                ->assertDontSee('<script>alert(1)</script>', false);
        }
        $thread->forceFill(['closed_at' => now(), 'status' => 'closed'])->save();
        $this->get(route('landlord.conversations.show', $thread))->assertOk()->assertSee('Closed — read only')->assertDontSee('data-chat-message-form', false);
    }
}
