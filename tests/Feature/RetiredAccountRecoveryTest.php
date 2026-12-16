<?php

namespace Tests\Feature;

use App\Models\AdminActionAudit;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class RetiredAccountRecoveryTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_legacy_routes_have_no_account_authority_and_preserve_historical_records(): void
    {
        Http::fake([]);
        $user = User::factory()->tenant()->create();
        $admin = User::factory()->admin()->create();
        $reference = (string) Str::uuid();
        $legacyId = DB::table('account_recovery_requests')->insertGetId([
            'reference' => $reference,
            'fingerprint' => str_repeat('a', 64),
            'type' => 'lost_email_access',
            'status' => 'reviewing',
            'claimant' => Crypt::encryptString('{}'),
            'candidate_id' => $user->id,
            'reviewer_id' => $admin->id,
            'expires_at' => now()->addDay(),
        ]);
        $audit = new AdminActionAudit;
        $audit->forceFill([
            'actor_id' => $admin->id, 'action' => 'user.account_recovery.account_matched',
            'target_type' => 'account_recovery_request', 'target_id' => $legacyId,
            'reason' => 'Historical candidate match', 'before_values' => [],
            'after_values' => ['candidate_id' => $user->id, 'ownership_verified' => false],
            'outcome' => 'succeeded', 'occurred_at' => now(), 'correlation_id' => (string) Str::uuid(),
        ])->saveOrFail();
        $before = DB::table('account_recovery_requests')->where('id', $legacyId)->first();
        $userBefore = $user->fresh()->getAttributes();
        $this->get('/account-recovery')->assertNotFound();
        $this->get('/account-recovery/received')->assertNotFound();
        $this->post('/account-recovery', ['reference' => $reference])->assertNotFound();
        $this->get(route('login'))->assertSee(route('password.request'))->assertDontSee('/account-recovery');

        $legacyPath = '/admin/users/recovery-requests';
        $this->actingAs($admin)->get($legacyPath)->assertNotFound();
        $this->get($legacyPath.'/'.$reference)->assertNotFound();
        $this->postJson($legacyPath.'/'.$reference, ['action' => 'complete', 'email' => 'replacement@example.test'])->assertNotFound();
        $this->postJson($legacyPath.'/'.$reference.'/candidates', ['q' => $user->email])->assertNotFound();
        $this->get(route('admin.users.index'))->assertOk()->assertDontSee($legacyPath);
        $this->get(route('admin.users.show', $user))->assertOk()->assertSee(route('admin.users.password-recovery.create', $user));

        $this->assertEquals($before, DB::table('account_recovery_requests')->where('id', $legacyId)->first());
        $this->assertSame('Historical candidate match', $audit->fresh()->reason);
        $this->assertSame($userBefore, $user->fresh()->getAttributes());
        Http::assertNothingSent();
    }
}
