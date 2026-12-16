<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\ApplicationConversationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\BuildsChatTestSchema;
use Tests\TestCase;

class ProfileSettingsTest extends TestCase
{
    use BuildsChatTestSchema { setUp as private setUpChatSchema; }

    protected function setUp(): void
    {
        $this->setUpChatSchema();
        Schema::table('users', function (Blueprint $table): void {
            $table->string('phone')->nullable();
            $table->string('profile_photo_path')->nullable();
        });
        Storage::fake('local');
    }

    private function photo(): UploadedFile
    {
        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 32, 32, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress(str_repeat("\0".str_repeat("\xff", 32 * 3), 32))).$chunk('IEND', '');

        return UploadedFile::fake()->createWithContent('portrait.png', $png);
    }

    public function test_role_access_is_enforced_and_registered_email_is_read_only(): void
    {
        $this->get('/tenant/profile')->assertRedirect(route('login'));
        foreach (['tenant', 'landlord'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->get('/'.$role.'/profile')->assertOk()->assertSee('Personal Information')->assertSee('Email verified')
                ->assertSee($user->email)->assertSee('readonly', false)->assertDontSee('Change Email');
            $this->get('/'.($role === 'tenant' ? 'landlord' : 'tenant').'/profile')->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get('/tenant/profile')->assertForbidden();
        $this->actingAs(User::factory()->unverified()->create())->get('/tenant/profile')->assertRedirect(route('verification.notice'));
        Http::assertNothingSent();
    }

    public function test_personal_information_is_allowlisted_normalized_and_self_scoped(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $before = $user->only(['id', 'email', 'role', 'email_verified_at', 'created_at']);
        $this->actingAs($user)->patch('/tenant/profile', ['name' => '  Nur Áisyah 林  ', 'phone' => '+60 (12) 345-6789',
            'id' => $other->id, 'email' => 'forged@example.test', 'role' => 'admin', 'email_verified_at' => null, 'created_at' => '2000-01-01'])
            ->assertRedirect()->assertSessionHas('status', 'Profile updated successfully.');
        $fresh = $user->fresh();
        $this->assertSame('Nur Áisyah 林', $fresh->name);
        $this->assertSame('+60123456789', $fresh->phone);
        $this->assertEquals($before, $fresh->only(array_keys($before)));
        $this->assertSame($other->name, $other->fresh()->name);
        foreach ([['name' => '  ', 'phone' => '+60123456789'], ['name' => 'Valid', 'phone' => 'not-a-phone']] as $data) {
            $this->patch('/tenant/profile', $data)->assertSessionHasErrors();
        }
        $this->assertSame('Nur Áisyah 林', $user->fresh()->name);
    }

    public function test_photo_replacement_removal_and_cross_user_path_protection(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post('/tenant/profile/photo', ['photo' => $this->photo(), 'user_id' => 999])->assertSessionHasNoErrors();
        $old = $user->fresh()->profile_photo_path;
        Storage::disk('local')->assertExists($old);
        $this->get('/tenant/profile/photos/'.$user->id)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->post('/tenant/profile/photo', ['photo' => $this->photo()])->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($old);
        $new = $user->fresh()->profile_photo_path;
        $this->delete('/tenant/profile/photo')->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($new);
        $this->assertNull($user->fresh()->profile_photo_path);
        $foreign = 'profile-photos/999/00000000-0000-0000-0000-000000000000.png';
        Storage::disk('local')->put($foreign, 'protected');
        $user->forceFill(['profile_photo_path' => $foreign])->save();
        $this->delete('/tenant/profile/photo')->assertSessionHasNoErrors();
        Storage::disk('local')->assertExists($foreign);
        $user->forceFill(['profile_photo_path' => 'images/default-avatar.png'])->save();
        Storage::disk('local')->put('images/default-avatar.png', 'shared');
        $this->delete('/tenant/profile/photo')->assertSessionHasNoErrors();
        Storage::disk('local')->assertExists('images/default-avatar.png');
    }

    public function test_invalid_or_oversized_photo_cannot_replace_the_existing_photo(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post('/tenant/profile/photo', ['photo' => $this->photo()])->assertSessionHasNoErrors();
        $old = $user->fresh()->profile_photo_path;
        foreach ([UploadedFile::fake()->createWithContent('bad.svg', '<svg onload="alert(1)"></svg>'),
            UploadedFile::fake()->create('large.png', 2049, 'image/png'), UploadedFile::fake()->createWithContent('corrupt.png', 'not an image'),
            UploadedFile::fake()->createWithContent('image.php', '<?php echo 1;')] as $photo) {
            $this->post('/tenant/profile/photo', ['photo' => $photo])->assertSessionHasErrors('photo');
            $this->assertSame($old, $user->fresh()->profile_photo_path);
            Storage::disk('local')->assertExists($old);
        }
        $this->actingAs(User::factory()->create())->get('/tenant/profile/photos/'.$user->id)->assertNotFound();
    }

    public function test_failed_database_photo_save_preserves_old_photo_and_cleans_new_file(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post('/tenant/profile/photo', ['photo' => $this->photo()])->assertSessionHasNoErrors();
        $old = $user->fresh()->profile_photo_path;
        DB::statement("CREATE TRIGGER reject_photo BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
        $this->post('/tenant/profile/photo', ['photo' => $this->photo()])->assertSessionHasErrors('photo');
        $this->assertSame($old, $user->fresh()->profile_photo_path);
        $this->assertCount(1, Storage::disk('local')->allFiles('profile-photos/'.$user->id));
    }

    public function test_password_requires_current_confirmation_strength_and_a_different_value(): void
    {
        $user = User::factory()->create(['password' => 'OldPassword9']);
        $this->actingAs($user);
        foreach ([['wrong', 'NewPassword8', 'NewPassword8'], ['OldPassword9', 'NewPassword8', 'Mismatch9'],
            ['OldPassword9', 'OldPassword9', 'OldPassword9'], ['OldPassword9', 'weak', 'weak']] as [$current, $next, $confirm]) {
            $this->put('/tenant/profile/password', ['current_password' => $current, 'password' => $next, 'password_confirmation' => $confirm])->assertSessionHasErrors();
            $this->assertTrue(Hash::check('OldPassword9', $user->fresh()->password));
        }
        $this->put('/tenant/profile/password', ['current_password' => 'OldPassword9', 'password' => 'NewPassword8', 'password_confirmation' => 'NewPassword8'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Password updated successfully.');
        $this->assertTrue(Hash::check('NewPassword8', $user->fresh()->password));
        $this->assertFalse(Hash::check('OldPassword9', $user->fresh()->password));
        $this->get('/tenant/profile')->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_profile_update_does_not_change_frozen_chat_participants_or_saved_records(): void
    {
        $tenant = User::factory()->create();
        $property = Property::factory()->create();
        $application = new RentalApplication;
        $thread = DB::transaction(function () use ($tenant, $property, $application) {
            $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $tenant->tenantProfile()->firstOrCreate()->id,
                'status' => 'pending', 'move_in_date' => today(), 'duration_months' => 6, 'requested_slots' => 1])->save();

            return app(ApplicationConversationService::class)->openForSubmission($application, $property);
        });
        $before = $thread->fresh()->getRawOriginal();
        $this->actingAs($thread->landlord)->post('/landlord/profile/photo', ['photo' => $this->photo()])->assertSessionHasNoErrors();
        $this->actingAs($tenant)->patch('/tenant/profile', ['name' => 'New Tenant Name', 'phone' => '+60123456789'])->assertSessionHasNoErrors();
        $this->assertSame($before, $thread->fresh()->getRawOriginal());
        $this->get(route('tenant.conversations.show', $thread))->assertOk()->assertSee(route('tenant.profile.photo.show', $thread->landlord), false);
        $this->get(route('tenant.profile.photo.show', $thread->landlord))->assertOk();
        Http::assertNothingSent();
    }

    public function test_password_change_rotates_remember_credentials_and_rejects_an_older_tracked_session(): void
    {
        $user = User::factory()->create(['password' => 'OldPassword9', 'remember_token' => 'old-token']);
        $this->actingAs($user)->get('/tenant/profile')->assertOk();
        $oldSession = session('password_hash_web');
        $this->put('/tenant/profile/password', ['current_password' => 'OldPassword9', 'password' => 'NewPassword8', 'password_confirmation' => 'NewPassword8'])
            ->assertSessionHasNoErrors();
        $this->assertNotSame('old-token', $user->fresh()->remember_token);
        $this->get('/tenant/profile')->assertOk();
        $this->withSession(['password_hash_web' => $oldSession])->get('/tenant/profile')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_password_attempts_are_rate_limited_and_inputs_are_not_flashed(): void
    {
        $user = User::factory()->create(['password' => 'OldPassword9']);
        $this->actingAs($user);
        for ($i = 0; $i < 5; $i++) {
            $this->put('/tenant/profile/password', ['current_password' => 'wrong', 'password' => 'NewPassword8', 'password_confirmation' => 'NewPassword8'])
                ->assertSessionHasErrors('current_password')->assertSessionMissing('_old_input.current_password')->assertSessionMissing('_old_input.password');
        }
        $this->put('/tenant/profile/password', ['current_password' => 'OldPassword9', 'password' => 'NewPassword8', 'password_confirmation' => 'NewPassword8'])->assertTooManyRequests();
        $this->assertTrue(Hash::check('OldPassword9', $user->fresh()->password));
    }

    public function test_profile_mutations_require_csrf(): void
    {
        $this->app->bind(PreventRequestForgery::class, function ($app) {
            return new class($app, $app['encrypter']) extends PreventRequestForgery
            {
                protected function runningUnitTests(): bool
                {
                    return false;
                }
            };
        });
        $user = User::factory()->create();
        $this->actingAs($user)->patchJson('/tenant/profile', ['name' => 'Forged', 'phone' => '+60123456789'])->assertStatus(419);
        $this->assertSame($user->name, $user->fresh()->name);
    }
}
