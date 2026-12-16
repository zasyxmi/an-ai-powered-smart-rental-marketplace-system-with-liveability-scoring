<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\ApplicationConversationService;
use App\Services\ChatMessageService;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BuildsChatTestSchema;
use Tests\TestCase;

class ChatMessagingTest extends TestCase
{
    use BuildsChatTestSchema;

    /** @return array{thread: ChatThread, tenant: User, landlord: User, property: Property, application: RentalApplication} */
    private function conversation(string $status = 'pending'): array
    {
        $tenant = User::factory()->tenant()->create();
        $property = Property::factory()->create();
        $landlord = $property->landlordProfile->user;
        $application = new RentalApplication;
        $thread = DB::transaction(function () use ($tenant, $property, $application): ChatThread {
            $profile = $tenant->tenantProfile()->firstOrCreate();
            $application->forceFill(['tenant_profile_id' => $profile->id, 'property_id' => $property->id,
                'status' => 'pending', 'duration_months' => 6, 'requested_slots' => 1, 'move_in_date' => today()])->save();

            return app(ApplicationConversationService::class)->openForSubmission($application, $property);
        });
        if ($status !== 'pending') {
            $application->status = $status;
            $application->save();
        }

        return compact('thread', 'tenant', 'landlord', 'property', 'application');
    }

    public function test_tenant_and_landlord_can_send_persisted_messages_for_pending_application(): void
    {
        $this->freezeTime();
        $c = $this->conversation();
        $originalProperty = $c['property']->fresh()->getAttributes();
        $originalApplication = $c['application']->fresh()->getAttributes();
        $text = "  Salam 😊\nBoleh viewing esok?\n  ";
        $this->actingAs($c['tenant'])->post(route('tenant.conversations.messages.store', $c['thread']), [
            'message' => $text, 'sender_id' => $c['landlord']->id, 'chat_thread_id' => 999, 'message_type' => 'system',
            'attachment_path' => 'secret.pdf', 'read_at' => now()->toDateTimeString(), 'created_at' => '2000-01-01',
        ])->assertRedirect()->assertSessionHas('status', 'Message sent.');
        $message = ChatMessage::sole();
        $this->assertSame($text, $message->message);
        $this->assertSame($c['tenant']->id, $message->sender_id);
        $this->assertSame($c['thread']->id, $message->chat_thread_id);
        $this->assertSame('text', $message->message_type);
        $this->assertNull($message->attachment_path);
        $this->assertNull($message->read_at);
        $this->assertSame(now()->toDateTimeString(), $message->created_at->toDateTimeString());
        $this->assertTrue($message->created_at->equalTo($c['thread']->fresh()->last_message_at));
        $this->travel(1)->seconds();
        $this->actingAs($c['landlord'])->post(route('landlord.conversations.messages.store', $c['thread']), ['message' => 'Boleh, terima kasih.'])->assertRedirect();
        $this->assertSame($c['landlord']->id, ChatMessage::latest('id')->first()->sender_id);
        $this->get(route('landlord.conversations.show', $c['thread']))->assertOk()->assertSee('Boleh viewing esok?')->assertSee('Boleh, terima kasih.');
        $this->assertSame($originalProperty, $c['property']->fresh()->getAttributes());
        $this->assertSame($originalApplication, $c['application']->fresh()->getAttributes());
        $this->assertDatabaseCount('rentals', 0);
        $this->assertSame(0, ChatMessage::whereNotNull('read_at')->count());
        Http::assertNothingSent();
    }

    public function test_approved_application_allows_messaging(): void
    {
        $c = $this->conversation('approved');
        $this->actingAs($c['landlord'])->post(route('landlord.conversations.messages.store', $c['thread']), ['message' => 'Please review your agreement.'])->assertRedirect();
        $this->assertDatabaseCount('chat_messages', 1);
        $this->assertTrue(Gate::forUser($c['tenant'])->allows('sendMessage', $c['thread']->fresh()));
    }

    public static function invalidMessages(): array
    {
        return [[null], [''], ['  '], ["\n\t\r"], ["\u{00A0}\u{2003}\u{200B}"], [str_repeat('x', 2001)], [['bad']], [123], [true], ["hello\0world"]];
    }

    #[DataProvider('invalidMessages')]
    public function test_invalid_messages_are_rejected_without_persistence(mixed $message): void
    {
        $c = $this->conversation();
        $this->actingAs($c['tenant'])->post(route('tenant.conversations.messages.store', $c['thread']), ['message' => $message])
            ->assertRedirectToRoute('tenant.conversations.show', $c['thread'])->assertSessionHasErrors('message');
        $this->assertDatabaseCount('chat_messages', 0);
        $this->assertNull($c['thread']->fresh()->last_message_at);
        $this->get(route('tenant.conversations.show', $c['thread']))->assertOk();
    }

    public function test_exact_unicode_character_limit_and_intentionally_identical_messages_are_supported(): void
    {
        $c = $this->conversation();
        $text = str_repeat('😊', 2000);
        $this->actingAs($c['tenant']);
        foreach (range(1, 2) as $unused) {
            $this->post(route('tenant.conversations.messages.store', $c['thread']), ['message' => $text])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertDatabaseCount('chat_messages', 2);
        $this->assertSame($text, ChatMessage::first()->message);
    }

    public function test_guests_admins_and_unrelated_users_cannot_send_or_read_private_messages(): void
    {
        $c = $this->conversation();
        ChatMessage::factory()->create(['chat_thread_id' => $c['thread']->id, 'sender_id' => $c['tenant']->id, 'message' => 'PRIVATE SYNTHETIC TEXT']);
        $this->post(route('tenant.conversations.messages.store', $c['thread']), ['message' => 'forged'])->assertRedirectToRoute('login');
        foreach (['tenant', 'landlord'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            $this->post(route($role.'.conversations.messages.store', $c['thread']), ['message' => 'forged'])->assertNotFound();
            $this->get(route($role.'.conversations.show', $c['thread']))->assertNotFound()->assertDontSee('PRIVATE SYNTHETIC TEXT');
        }
        $this->actingAs(User::factory()->admin()->create());
        $this->post(route('landlord.conversations.messages.store', $c['thread']), ['message' => 'forged'])->assertForbidden();
        $this->get(route('landlord.conversations.show', $c['thread']))->assertForbidden();
        $this->assertDatabaseCount('chat_messages', 1);
    }

    public function test_html_is_rendered_as_plain_text_in_history_and_preview(): void
    {
        $c = $this->conversation();
        $html = '<script>alert("xss")</script><img src=x onerror=alert(1)>';
        $this->actingAs($c['tenant'])->post(route('tenant.conversations.messages.store', $c['thread']), ['message' => $html])->assertRedirect();
        $this->get(route('tenant.conversations.show', $c['thread']))->assertOk()->assertSee($html)->assertDontSee($html, false);
        $this->get(route('tenant.conversations.index'))->assertOk()->assertSee($html)->assertDontSee($html, false);
    }

    public static function closedStatuses(): array
    {
        return [['rejected'], ['withdrawn'], ['cancelled'], ['expired']];
    }

    #[DataProvider('closedStatuses')]
    public function test_closed_conversations_keep_history_but_reject_new_messages(string $status): void
    {
        $c = $this->conversation();
        ChatMessage::factory()->create(['chat_thread_id' => $c['thread']->id, 'sender_id' => $c['tenant']->id, 'message' => 'Existing history']);
        $c['application']->status = $status;
        $c['application']->save();
        $this->actingAs($c['tenant'])->post(route('tenant.conversations.messages.store', $c['thread']), ['message' => 'not allowed'])->assertStatus(409);
        $this->get(route('tenant.conversations.show', $c['thread']))->assertOk()->assertSee('Existing history')->assertDontSee('name="message"', false);
        $this->assertDatabaseCount('chat_messages', 1);
        $this->assertSame('closed', $c['thread']->fresh()->status);
    }

    public function test_terminal_application_blocks_send_even_if_thread_closure_metadata_is_stale(): void
    {
        $c = $this->conversation();
        DB::table('rental_applications')->where('id', $c['application']->id)->update(['status' => 'rejected']);
        $this->actingAs($c['tenant'])->post(route('tenant.conversations.messages.store', $c['thread']), ['message' => 'not allowed'])->assertStatus(409);
        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_database_insert_failure_does_not_advance_thread_metadata_and_does_not_log_the_body(): void
    {
        $c = $this->conversation();
        DB::statement("CREATE TRIGGER fail_chat_insert BEFORE INSERT ON chat_messages BEGIN SELECT RAISE(ABORT, 'synthetic insert failure'); END");
        Log::shouldReceive('warning')->once()->with('chat.message_persistence_failed', ['thread_id' => $c['thread']->id]);
        $this->actingAs($c['tenant'])->post(route('tenant.conversations.messages.store', $c['thread']), ['message' => 'PRIVATE FAILURE BODY'])
            ->assertRedirectToRoute('tenant.conversations.show', $c['thread'])->assertSessionHasErrors('message')->assertSessionMissing('status');
        $this->assertDatabaseCount('chat_messages', 0);
        $this->assertNull($c['thread']->fresh()->last_message_at);
    }

    public function test_failed_thread_update_rolls_back_the_new_message(): void
    {
        $c = $this->conversation();
        DB::statement("CREATE TRIGGER fail_chat_update BEFORE UPDATE ON chat_threads BEGIN SELECT RAISE(ABORT, 'synthetic update failure'); END");
        $this->actingAs($c['tenant'])->post(route('tenant.conversations.messages.store', $c['thread']), ['message' => 'Rollback this message'])->assertSessionHasErrors('message');
        $this->assertDatabaseCount('chat_messages', 0);
        $this->assertNull($c['thread']->fresh()->last_message_at);
    }

    public function test_message_activity_timestamp_does_not_move_backwards_when_clock_moves_back(): void
    {
        $this->freezeTime();
        $c = $this->conversation();
        $service = app(ChatMessageService::class);
        $first = $service->send($c['tenant'], $c['thread']->id, 'First at current time');
        $this->travel(-1)->minutes();
        $service->send($c['tenant'], $c['thread']->id, 'Later insert at earlier clock');
        $this->assertTrue($first->created_at->equalTo($c['thread']->fresh()->last_message_at));
        $this->assertSame($first->id, $c['thread']->fresh()->latestMessage->id);
    }

    public function test_cursor_history_is_bounded_chronological_and_isolated_when_new_messages_arrive(): void
    {
        $this->freezeTime();
        $c = $this->conversation();
        $other = $this->conversation();
        ChatMessage::factory()->create(['chat_thread_id' => $other['thread']->id, 'sender_id' => $other['tenant']->id, 'message' => 'OTHER THREAD SECRET']);
        $ids = [];
        for ($index = 0; $index < 65; $index++) {
            $ids[] = ChatMessage::factory()->create(['chat_thread_id' => $c['thread']->id, 'sender_id' => $c['tenant']->id, 'message' => 'History '.$index])->id;
        }
        $service = app(ChatMessageService::class);
        $page = $service->history($c['tenant'], $c['thread'], null);
        $this->assertSame(array_reverse(array_slice($ids, -30)), $page->getCollection()->modelKeys());
        $cursor = $page->nextCursor()->encode();
        $service->send($c['tenant'], $c['thread']->id, 'New arrival');
        $older = $service->history($c['tenant'], $c['thread'], $cursor);
        $oldest = $service->history($c['tenant'], $c['thread'], $older->nextCursor()->encode());
        $this->assertSame(array_reverse($ids), array_merge($page->getCollection()->modelKeys(), $older->getCollection()->modelKeys(), $oldest->getCollection()->modelKeys()));
        $this->actingAs($c['tenant'])->get(route('tenant.conversations.show', $c['thread']))->assertOk()
            ->assertSeeInOrder(['History 64', 'New arrival'])->assertDontSee('OTHER THREAD SECRET')->assertSee('Older messages');
        $this->get(route('tenant.conversations.show', [$c['thread'], 'cursor' => 'invalid']))->assertSessionHasErrors('cursor');
    }

    public function test_owner_transfer_does_not_change_who_can_send(): void
    {
        $c = $this->conversation();
        $newOwner = Property::factory()->create()->landlordProfile;
        $c['property']->landlord_profile_id = $newOwner->id;
        $c['property']->save();
        $this->actingAs($newOwner->user)->post(route('landlord.conversations.messages.store', $c['thread']), ['message' => 'intrusion'])->assertNotFound();
        $this->actingAs($c['landlord'])->post(route('landlord.conversations.messages.store', $c['thread']), ['message' => 'Original participant'])->assertRedirect();
        $this->assertDatabaseCount('chat_messages', 1);
    }

    public function test_message_endpoint_is_rate_limited_and_has_no_get_writer(): void
    {
        config(['chat.messages_per_minute' => 1]);
        $c = $this->conversation();
        $url = route('tenant.conversations.messages.store', $c['thread']);
        $this->actingAs($c['tenant'])->post($url, ['message' => 'First'])->assertRedirect();
        $this->post($url, ['message' => 'Second'])->assertStatus(429);
        $this->get($url)->assertStatus(405);
        $this->assertDatabaseCount('chat_messages', 1);
    }

    public function test_message_endpoint_enforces_csrf_with_test_bypass_disabled(): void
    {
        $c = $this->conversation();
        $this->app->bind(PreventRequestForgery::class, function ($app) {
            return new class($app, $app['encrypter']) extends PreventRequestForgery
            {
                protected function runningUnitTests(): bool
                {
                    return false;
                }
            };
        });
        $this->actingAs($c['tenant'])->post(route('tenant.conversations.messages.store', $c['thread']), ['message' => 'No token'])->assertStatus(419);
        $this->assertDatabaseCount('chat_messages', 0);
    }

    public static function continuingTenancyStates(): array
    {
        return [['awaiting_acceptance'], ['active']];
    }

    #[DataProvider('continuingTenancyStates')]
    public function test_tenancy_progression_does_not_replace_thread_or_modify_contract_records(string $status): void
    {
        $c = $this->conversation('approved');
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $c['application']->id, 'property_id' => $c['property']->id,
            'landlord_id' => $c['landlord']->id, 'customer_id' => $c['tenant']->id, 'status' => $status])->save();
        $before = $rental->fresh()->getAttributes();
        $this->actingAs($c['tenant'])->post(route('tenant.conversations.messages.store', $c['thread']), ['message' => 'About my tenancy'])->assertRedirect();
        $this->assertSame($before, $rental->fresh()->getAttributes());
        $this->assertDatabaseCount('chat_threads', 1);
        $this->assertDatabaseCount('chat_messages', 1);
    }

    public function test_invalid_thread_identifiers_and_expired_authentication_cannot_write_messages(): void
    {
        $c = $this->conversation();
        $this->actingAs($c['tenant'])->post(route('tenant.conversations.messages.store', 99999), ['message' => 'Missing thread'])->assertNotFound();
        $this->get(route('tenant.conversations.show', 99999))->assertNotFound();
        auth()->forgetGuards();
        $this->post(route('tenant.conversations.messages.store', $c['thread']), ['message' => 'Expired session'])->assertRedirectToRoute('login');
        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_suspended_and_unverified_participants_cannot_send(): void
    {
        $c = $this->conversation();
        $c['tenant']->email_verified_at = null;
        $c['tenant']->save();
        $this->actingAs($c['tenant'])->post(route('tenant.conversations.messages.store', $c['thread']), ['message' => 'Not verified'])->assertRedirectToRoute('verification.notice');
        $c['tenant']->account_status = 'suspended';
        $c['tenant']->save();
        $this->post(route('tenant.conversations.messages.store', $c['thread']), ['message' => 'Suspended'])->assertRedirectToRoute('login');
        $this->assertDatabaseCount('chat_messages', 0);
    }
}
