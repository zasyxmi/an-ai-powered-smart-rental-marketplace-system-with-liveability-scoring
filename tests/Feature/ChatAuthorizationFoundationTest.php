<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use App\Policies\ChatMessagePolicy;
use App\Policies\ChatThreadPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ChatAuthorizationFoundationTest extends TestCase
{
    /** In-memory attributes describe the proposed participant schema; nothing is persisted. */
    private function thread(): ChatThread
    {
        $thread = new ChatThread;
        $thread->setRawAttributes(['id' => 50, 'tenant_id' => 10, 'landlord_id' => 20, 'property_id' => 30]);
        $thread->exists = true;

        return $thread;
    }

    private function actor(int $id, string $role): User
    {
        return User::factory()->make(['id' => $id, 'role' => $role]);
    }

    public static function accessMatrix(): array
    {
        return [['tenant', 10, true], ['landlord', 20, true], ['tenant', 11, false], ['landlord', 21, false],
            ['admin', 10, false], ['landlord', 10, false], ['tenant', 20, false]];
    }

    #[DataProvider('accessMatrix')]
    public function test_only_recorded_participants_in_the_correct_role_have_read_access(string $role, int $id, bool $allowed): void
    {
        $user = $this->actor($id, $role);
        $thread = $this->thread();
        $policy = app(ChatThreadPolicy::class);
        $this->assertSame($allowed, Gate::forUser($user)->allows('view', $thread));
        $this->assertSame($allowed, $policy->markRead($user, $thread));
        $this->assertSame($allowed, $policy->subscribe($user, $thread));
        if (! $allowed) {
            $this->assertSame(404, $policy->view($user, $thread)->status());
        }
        $this->assertFalse($policy->sendMessage($user, $thread));
        Http::assertNothingSent();
    }

    public function test_legacy_threads_without_recorded_participants_fail_closed(): void
    {
        $legacy = new ChatThread;
        $legacy->setRawAttributes(['id' => 50, 'rental_application_id' => 1]);
        $legacy->exists = true;
        $this->assertFalse(Gate::forUser($this->actor(10, 'tenant'))->allows('view', $legacy));
        $this->assertFalse(Gate::forUser($this->actor(20, 'landlord'))->allows('view', $legacy));
    }

    public function test_current_owner_and_unverified_or_inactive_users_do_not_gain_historical_access(): void
    {
        $thread = $this->thread();
        $thread->setRelation('property', (new Property)->forceFill(['landlord_profile_id' => 999]));
        $this->assertFalse(Gate::forUser($this->actor(999, 'landlord'))->allows('view', $thread));
        $this->assertTrue(Gate::forUser($this->actor(20, 'landlord'))->allows('view', $thread));
        $user = $this->actor(10, 'tenant');
        $user->email_verified_at = null;
        $this->assertFalse(Gate::forUser($user)->allows('view', $thread));
        $user = $this->actor(10, 'tenant');
        $user->account_status = 'suspended';
        $this->assertFalse(Gate::forUser($user)->allows('view', $thread));
    }

    public function test_message_access_is_bound_to_its_thread_and_a_participant_sender(): void
    {
        $thread = $this->thread();
        $message = new ChatMessage;
        $message->setRawAttributes(['id' => 60, 'chat_thread_id' => 50, 'sender_id' => 10, 'message' => '<script>untrusted plain text</script>']);
        $message->exists = true;
        $message->setRelation('chatThread', $thread);
        $policy = app(ChatMessagePolicy::class);
        $this->assertTrue(Gate::forUser($this->actor(20, 'landlord'))->allows('view', $message));
        $this->assertTrue($policy->markRead($this->actor(20, 'landlord'), $message));
        $this->assertFalse($policy->markRead($this->actor(10, 'tenant'), $message));
        $this->assertFalse($policy->view($this->actor(11, 'tenant'), $message)->allowed());
        $message->chat_thread_id = 51;
        $this->assertFalse($policy->view($this->actor(20, 'landlord'), $message)->allowed());
        $message->chat_thread_id = 50;
        $message->sender_id = 999;
        $this->assertFalse($policy->view($this->actor(20, 'landlord'), $message)->allowed());
    }

    public function test_initiation_requires_an_application_and_unscoped_message_creation_is_disabled(): void
    {
        $tenant = $this->actor(10, 'tenant');
        $threads = app(ChatThreadPolicy::class);
        $this->assertTrue($threads->create($tenant));
        $this->assertTrue($threads->create($this->actor(20, 'landlord')));
        $this->assertFalse($threads->create($this->actor(30, 'admin')));
        $this->assertFalse($threads->initiate($tenant, new RentalApplication));
        $this->assertFalse(app(ChatMessagePolicy::class)->create($tenant));
        $this->assertFalse($threads->delete($tenant, $this->thread()));
        $this->assertSame(2000, config('chat.max_message_length'));
    }

    public function test_foundation_authorization_performs_no_database_queries_or_external_requests(): void
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertTrue(Gate::forUser($this->actor(10, 'tenant'))->allows('view', $this->thread()));
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        Http::assertNothingSent();
    }
}
