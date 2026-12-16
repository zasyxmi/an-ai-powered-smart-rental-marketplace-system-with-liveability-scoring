<?php

namespace Tests\Feature;

use App\Models\LandlordProfile;
use App\Models\ListingReport;
use App\Models\Payment;
use App\Models\Property;
use App\Models\PropertyImage;
use App\Models\PropertyRule;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\LandlordPropertyService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class LandlordPropertyTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Property write tests require SQLite :memory:, never smart_rental.');
        }
        Mail::fake();
        Http::preventStrayRequests();
        Storage::fake('public');
    }

    private function landlord(): User
    {
        return LandlordProfile::factory()->create()->user;
    }

    private function property(User $owner, array $attributes = []): Property
    {
        $property = Property::factory()->for($owner->landlordProfile)->create($attributes);
        $this->createOccupancySources($property);

        return $property;
    }

    private function payload(): array
    {
        return [
            'title' => 'Bright room near UiTM Shah Alam', 'description' => 'A furnished room with a shared kitchen.',
            'property_type' => 'room', 'address' => '12 Jalan Kristal, Seksyen 7', 'city' => 'Shah Alam', 'state' => 'Selangor',
            'postcode' => '40000', 'latitude' => '3.0724000', 'longitude' => '101.4884000',
            'monthly_rent' => '850.50', 'platform_fee' => '25.50', 'total_slots' => 3,
            'rules' => ['preferred_gender' => 'female', 'preferred_occupation' => 'Student', 'smoking_allowed' => '0',
                'pets_allowed' => '0', 'visitors_allowed' => '1', 'cooking_allowed' => '1', 'minimum_stay_months' => 6, 'additional_rules' => 'Quiet hours after 10 pm.'],
        ];
    }

    private function image(string $name = 'room.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aFOsAAAAASUVORK5CYII='));
    }

    public function test_verified_landlord_publishes_listing_with_own_profile_rules_and_multiple_images(): void
    {
        $owner = $this->landlord();
        $other = $this->landlord();
        $data = $this->payload() + ['images' => [$this->image('../../evil.png'), $this->image('second.png')],
            'landlord_profile_id' => $other->landlordProfile->id, 'status' => 'suspended', 'occupied_slots' => 9, 'reserved_slots' => 9,
            'view_count' => 999, 'liveability_score' => 100, 'deposit_amount' => 9999];

        $response = $this->actingAs($owner)->post('/landlord/properties', $data);

        $property = Property::sole();
        $response->assertRedirectToRoute('landlord.properties.show', $property)->assertSessionHasNoErrors();
        $this->assertSame($owner->landlordProfile->id, $property->landlord_profile_id);
        $this->assertSame('active', $property->status);
        $this->assertSame('850.50', $property->monthly_rent);
        $this->assertSame('25.50', $property->platform_fee);
        $this->assertSame(0, $property->occupied_slots);
        $this->assertSame(0, $property->reserved_slots);
        $this->assertSame(0, $property->view_count);
        $this->assertNull($property->liveability_score);
        $this->assertSame('0.00', $property->deposit_amount);
        $this->assertDatabaseCount('property_rules', 1);
        $this->assertSame('female', $property->rules->preferred_gender);
        $this->assertSame(6, $property->rules->minimum_stay_months);
        $this->assertFalse($property->rules->smoking_allowed);
        $this->assertTrue($property->rules->cooking_allowed);
        $this->assertCount(2, $property->images);
        $this->assertSame(1, $property->images->where('is_cover', true)->count());
        $this->assertSame([1, 2], $property->images->pluck('sort_order')->all());
        foreach ($property->images as $image) {
            $this->assertTrue($image->hasManagedPath());
            Storage::disk('public')->assertExists($image->image_path);
            $this->assertStringEndsWith('.png', $image->image_path);
        }
        Mail::assertNothingSent();
    }

    public function test_update_preserves_ownership_status_counters_and_unexposed_fields(): void
    {
        $owner = $this->landlord();
        $property = $this->property($owner, ['total_slots' => 4, 'occupied_slots' => 1, 'reserved_slots' => 1, 'status' => 'inactive', 'deposit_amount' => '800.00', 'liveability_score' => '75.00']);
        PropertyRule::factory()->for($property)->create();
        PropertyImage::factory()->for($property)->create(['is_cover' => true]);
        $data = $this->payload();
        $data['rules']['pets_allowed'] = '1';
        $data += ['occupied_slots' => 0, 'reserved_slots' => 0, 'status' => 'active', 'landlord_profile_id' => 999, 'deposit_amount' => 0];

        $this->actingAs($owner)->put('/landlord/properties/'.$property->id, $data)->assertRedirectToRoute('landlord.properties.show', $property);

        $property->refresh();
        $this->assertSame('inactive', $property->status);
        $this->assertSame(1, $property->occupied_slots);
        $this->assertSame(1, $property->reserved_slots);
        $this->assertSame(3, $property->total_slots);
        $this->assertSame($owner->landlordProfile->id, $property->landlord_profile_id);
        $this->assertSame('800.00', $property->deposit_amount);
        $this->assertSame('75.00', $property->liveability_score);
        $this->assertTrue($property->rules->pets_allowed);
        $this->assertDatabaseCount('property_rules', 1);
        $this->assertSame(1, $property->images()->where('is_cover', true)->count());
        $this->get('/landlord/properties/'.$property->id)->assertOk()->assertSee('RM 850.50')->assertSee('RM 25.50')->assertSee('Available');
    }

    public function test_slot_reduction_below_occupied_plus_reserved_is_rejected_atomically(): void
    {
        $owner = $this->landlord();
        $property = $this->property($owner, ['total_slots' => 5, 'occupied_slots' => 2, 'reserved_slots' => 1]);
        $data = $this->payload();
        $data['total_slots'] = 2;
        $data['images'] = [$this->image()];

        $this->actingAs($owner)->put('/landlord/properties/'.$property->id, $data)->assertSessionHasErrors(['total_slots' => 'Total slots cannot be less than occupied and reserved slots combined.']);

        $this->assertSame(5, $property->refresh()->total_slots);
        $this->assertSame('800.00', $property->monthly_rent);
        $this->assertDatabaseCount('property_rules', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_listing_pages_only_show_owned_properties_and_have_empty_state_and_placeholder(): void
    {
        $owner = $this->landlord();
        $this->actingAs($owner)->get('/landlord/properties')->assertOk()->assertSee('Your first listing starts here');
        $property = $this->property($owner, ['title' => 'My own listing']);
        $this->property($this->landlord(), ['title' => 'Another landlord listing']);

        $this->get('/landlord/properties')->assertOk()->assertSee('My own listing')->assertDontSee('Another landlord listing')->assertSee('images/development/room.svg');
        $this->get('/landlord/properties/create')->assertOk()->assertSee('Publish Property');
        $this->get('/landlord/properties/'.$property->id)->assertOk()->assertSee('No photos uploaded yet');
        $this->get('/landlord/properties/'.$property->id.'/edit')->assertOk()->assertSee('Save Changes');
        $this->get('/landlord/dashboard')->assertOk()->assertSee('My Properties');
    }

    public function test_primary_selection_reselection_reordering_and_cover_removal_are_consistent(): void
    {
        $owner = $this->landlord();
        $data = $this->payload() + ['images' => [$this->image(), $this->image('other.png'), $this->image('third.png')]];
        $this->actingAs($owner)->post('/landlord/properties', $data)->assertSessionHasNoErrors();
        $property = Property::sole();
        [$first, $second, $third] = $property->images()->orderBy('sort_order')->get()->all();

        $this->patch('/landlord/properties/'.$property->id.'/images/'.$second->id.'/cover')->assertRedirect();
        $this->patch('/landlord/properties/'.$property->id.'/images/'.$second->id.'/cover')->assertRedirect();
        $this->assertSame([$second->id], $property->images()->where('is_cover', true)->pluck('id')->all());
        $this->patch('/landlord/properties/'.$property->id.'/images/order', ['image_ids' => [$third->id, $second->id, $first->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([$third->id, $second->id, $first->id], $property->images()->orderBy('sort_order')->pluck('id')->all());
        $this->delete('/landlord/properties/'.$property->id.'/images/'.$second->id)->assertRedirect();
        $this->assertModelMissing($second);
        Storage::disk('public')->assertMissing($second->image_path);
        $this->assertSame([$third->id], $property->images()->where('is_cover', true)->pluck('id')->all());
        $this->delete('/landlord/properties/'.$property->id.'/images/'.$first->id)->assertRedirect();
        $this->delete('/landlord/properties/'.$property->id.'/images/'.$third->id)->assertRedirect();
        $this->assertDatabaseCount('property_images', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_image_actions_cannot_use_images_from_another_listing(): void
    {
        $owner = $this->landlord();
        $property = $this->property($owner);
        $image = PropertyImage::factory()->for($this->property($this->landlord()))->create();

        $this->actingAs($owner)->delete('/landlord/properties/'.$property->id.'/images/'.$image->id)->assertNotFound();
        $this->patch('/landlord/properties/'.$property->id.'/images/'.$image->id.'/cover')->assertNotFound();
        $this->patch('/landlord/properties/'.$property->id.'/images/order', ['image_ids' => [$image->id]])->assertSessionHasErrors('image_ids');
        $this->assertModelExists($image);
    }

    public function test_image_order_must_include_every_image_exactly_once(): void
    {
        $owner = $this->landlord();
        $property = $this->property($owner);
        $images = PropertyImage::factory()->count(2)->for($property)->create();

        $this->actingAs($owner)->patch('/landlord/properties/'.$property->id.'/images/order', ['image_ids' => [$images[0]->id]])->assertSessionHasErrors('image_ids');
        $this->patch('/landlord/properties/'.$property->id.'/images/order', ['image_ids' => [$images[0]->id, $images[0]->id]])->assertSessionHasErrors('image_ids.0');
        $this->assertSame([0, 0], $property->images()->pluck('sort_order')->all());
    }

    public function test_seeded_shared_placeholder_is_retained_after_removing_image_record(): void
    {
        $owner = $this->landlord();
        $property = $this->property($owner);
        $image = PropertyImage::factory()->for($property)->create(['image_path' => 'images/development/room.svg', 'is_cover' => true]);

        $this->actingAs($owner)->delete('/landlord/properties/'.$property->id.'/images/'.$image->id)->assertRedirect();

        $this->assertModelMissing($image);
        $this->assertFileExists(public_path('images/development/room.svg'));
    }

    public static function unsafePaths(): array
    {
        return ['traversal' => ['../victim.png'], 'absolute' => ['C:/victim.png'], 'remote' => ['https://evil.test/image.png'], 'other property folder' => ['properties/999/'.str_repeat('a', 40).'.png']];
    }

    #[DataProvider('unsafePaths')]
    public function test_unmanaged_image_paths_are_not_deleted_or_rendered_as_urls(string $path): void
    {
        $owner = $this->landlord();
        $property = $this->property($owner);
        $image = PropertyImage::factory()->for($property)->create(['image_path' => $path]);
        Storage::disk('public')->put('victim.png', 'untouched');

        $this->actingAs($owner)->delete('/landlord/properties/'.$property->id.'/images/'.$image->id)->assertSessionHasErrors('images');

        $this->assertModelExists($image);
        Storage::disk('public')->assertExists('victim.png');
        $this->assertSame(asset('images/development/room.svg'), $image->displayUrl());
    }

    public static function invalidFields(): array
    {
        return [
            'missing title' => ['title', ''], 'long title' => ['title', str_repeat('a', 256)],
            'description required' => ['description', ''], 'long description' => ['description', str_repeat('a', 10001)],
            'type allowlist' => ['property_type', 'castle'], 'address required' => ['address', ''],
            'city required' => ['city', ''], 'state required' => ['state', ''], 'postcode format' => ['postcode', '4000x'],
            'latitude range' => ['latitude', 91], 'longitude range' => ['longitude', 181], 'latitude precision' => ['latitude', '3.12345678'],
            'zero rent' => ['monthly_rent', 0], 'negative fee' => ['platform_fee', -1], 'rent precision' => ['monthly_rent', '10.001'],
            'rent overflow' => ['monthly_rent', '100000000.00'], 'fee overflow' => ['platform_fee', '100000000.00'],
            'zero slots' => ['total_slots', 0], 'fractional slots' => ['total_slots', 1.5], 'too many slots' => ['total_slots', 1001],
            'gender allowlist' => ['rules.preferred_gender', 'unknown'], 'occupation length' => ['rules.preferred_occupation', str_repeat('a', 101)],
            'minimum stay' => ['rules.minimum_stay_months', 0], 'stay upper bound' => ['rules.minimum_stay_months', 121],
            'smoking boolean' => ['rules.smoking_allowed', 'yes'], 'pets boolean' => ['rules.pets_allowed', 'yes'],
            'visitors boolean' => ['rules.visitors_allowed', 'yes'], 'cooking boolean' => ['rules.cooking_allowed', 'yes'],
            'long rules' => ['rules.additional_rules', str_repeat('a', 5001)],
        ];
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_listing_input_is_rejected_without_writes(string $field, mixed $value): void
    {
        $owner = $this->landlord();
        $data = $this->payload();
        data_set($data, $field, $value);

        $this->actingAs($owner)->post('/landlord/properties', $data)->assertSessionHasErrors($field);

        $this->assertDatabaseCount('properties', 0);
        $this->assertDatabaseCount('property_rules', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_optional_coordinates_and_preferences_can_be_empty(): void
    {
        $owner = $this->landlord();
        $data = $this->payload();
        $data['latitude'] = '';
        $data['longitude'] = '';
        $data['postcode'] = '';
        $data['rules']['preferred_gender'] = '';
        $data['rules']['preferred_occupation'] = '';

        $this->actingAs($owner)->post('/landlord/properties', $data)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNull(Property::sole()->latitude);
        $this->assertNull(Property::sole()->rules->preferred_gender);
    }

    public function test_invalid_files_svg_oversize_and_upload_count_are_rejected(): void
    {
        $owner = $this->landlord();
        $this->actingAs($owner);
        $malware = UploadedFile::fake()->createWithContent('malware.png', '<?php echo 1;');
        $this->post('/landlord/properties', $this->payload() + ['images' => [new UploadedFile($malware->getPathname(), 'malware.png', 'image/png', null, true)]])->assertSessionHasErrors('images.0');
        $this->post('/landlord/properties', $this->payload() + ['images' => [UploadedFile::fake()->createWithContent('vector.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>')]])->assertSessionHasErrors('images.0');
        $this->post('/landlord/properties', $this->payload() + ['images' => [$this->image()->size(5121)]])->assertSessionHasErrors(['images.0' => 'Each image must be no larger than 5 MB.']);
        $this->post('/landlord/properties', $this->payload() + ['images' => array_map(fn (): UploadedFile => $this->image(), range(1, 11))])->assertSessionHasErrors(['images' => 'Upload at most 10 images at a time.']);
        $this->assertDatabaseCount('properties', 0);
    }

    public static function propertyEndpoints(): array
    {
        return [
            'show' => ['GET', ''], 'edit' => ['GET', '/edit'], 'update' => ['PUT', ''], 'archive' => ['DELETE', ''],
            'visibility' => ['PATCH', '/status'], 'cover' => ['PATCH', '/images/1/cover'], 'remove image' => ['DELETE', '/images/1'], 'order' => ['PATCH', '/images/order'],
        ];
    }

    #[DataProvider('propertyEndpoints')]
    public function test_other_landlord_cannot_access_owner_endpoints(string $method, string $suffix): void
    {
        $property = $this->property($this->landlord());
        $original = $property->refresh()->getAttributes();

        $this->actingAs($this->landlord())->call($method, '/landlord/properties/'.$property->id.$suffix, $this->payload() + ['status' => 'active', 'image_ids' => [1]])->assertNotFound();

        $this->assertSame($original, $property->refresh()->getAttributes());
    }

    #[DataProvider('propertyEndpoints')]
    public function test_guests_and_other_roles_cannot_manage_property_endpoints(string $method, string $suffix): void
    {
        $property = $this->property($this->landlord());
        $url = '/landlord/properties/'.$property->id.$suffix;

        $this->call($method, $url, $this->payload())->assertRedirectToRoute('login');
        $this->actingAs(User::factory()->tenant()->create())->call($method, $url, $this->payload())->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->call($method, $url, $this->payload())->assertForbidden();
        $this->assertSame('active', $property->refresh()->status);
    }

    public function test_guests_tenants_unverified_suspended_and_missing_profile_cannot_create_or_list(): void
    {
        $this->get('/landlord/properties')->assertRedirectToRoute('login');
        $this->post('/landlord/properties', $this->payload())->assertRedirectToRoute('login');
        $this->actingAs(User::factory()->tenant()->create())->get('/landlord/properties/create')->assertForbidden();
        $this->post('/landlord/properties', $this->payload())->assertForbidden();
        $unverified = User::factory()->landlord()->unverified()->create();
        LandlordProfile::factory()->for($unverified)->create();
        $this->actingAs($unverified)->get('/landlord/properties')->assertRedirectToRoute('verification.notice');
        $this->post('/landlord/properties', $this->payload())->assertRedirectToRoute('verification.notice');
        $suspended = $this->landlord();
        $suspended->account_status = 'suspended';
        $suspended->save();
        $this->actingAs($suspended)->post('/landlord/properties', $this->payload())->assertRedirectToRoute('login');
        $this->actingAs(User::factory()->landlord()->create())->get('/landlord/properties')->assertForbidden();
        $this->assertDatabaseCount('properties', 0);
    }

    public static function moderationStatuses(): array
    {
        return ['suspended' => ['suspended'], 'removed' => ['removed'], 'unknown fail closed' => ['admin_review']];
    }

    #[DataProvider('moderationStatuses')]
    public function test_admin_restricted_listing_is_read_only_for_owner(string $status): void
    {
        $owner = $this->landlord();
        $property = $this->property($owner, ['status' => $status]);
        $image = PropertyImage::factory()->for($property)->create();

        $this->actingAs($owner)->get('/landlord/properties/'.$property->id)->assertOk()->assertSee('restricted by administration')->assertDontSee('Edit Property');
        $this->get('/landlord/properties/'.$property->id.'/edit')->assertForbidden();
        $this->put('/landlord/properties/'.$property->id, $this->payload())->assertForbidden();
        $this->patch('/landlord/properties/'.$property->id.'/status', ['status' => 'active'])->assertForbidden();
        $this->delete('/landlord/properties/'.$property->id)->assertForbidden();
        $this->delete('/landlord/properties/'.$property->id.'/images/'.$image->id)->assertForbidden();
        $this->patch('/landlord/properties/'.$property->id.'/images/'.$image->id.'/cover')->assertForbidden();
        $this->patch('/landlord/properties/'.$property->id.'/images/order', ['image_ids' => [$image->id]])->assertForbidden();
        $this->assertSame($status, $property->refresh()->status);
        $this->assertModelExists($image);
    }

    public function test_status_allowlist_supports_unpublish_archive_and_republish_only(): void
    {
        $owner = $this->landlord();
        $property = $this->property($owner);
        $this->actingAs($owner);

        foreach (['inactive', 'archived', 'active'] as $status) {
            $this->patch('/landlord/properties/'.$property->id.'/status', ['status' => $status])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($status, $property->refresh()->status);
        }
        $this->patch('/landlord/properties/'.$property->id.'/status', ['status' => 'removed'])->assertSessionHasErrors('status');
        $this->assertSame('active', $property->refresh()->status);
    }

    public function test_archive_preserves_rental_payment_application_report_and_image_history(): void
    {
        $owner = $this->landlord();
        $property = $this->property($owner, ['total_slots' => 2, 'occupied_slots' => 1]);
        $application = RentalApplication::factory()->approved()->for($property)->create();
        $rental = Rental::factory()->for($application)->create(['status' => 'active', 'occupied_slots' => 1]);
        $payment = Payment::factory()->paid()->for($rental)->create();
        $report = ListingReport::factory()->for($property)->create();
        $image = PropertyImage::factory()->for($property)->create();
        $historical = [$application->refresh()->getAttributes(), $rental->refresh()->getAttributes(), $payment->refresh()->getAttributes(), $report->refresh()->getAttributes(), $image->refresh()->getAttributes()];

        $this->actingAs($owner)->delete('/landlord/properties/'.$property->id)->assertRedirectToRoute('landlord.properties.index');

        $this->assertSame('archived', $property->refresh()->status);
        $this->assertSame(1, $property->occupied_slots);
        $this->assertSame($historical, [$application->refresh()->getAttributes(), $rental->refresh()->getAttributes(), $payment->refresh()->getAttributes(), $report->refresh()->getAttributes(), $image->refresh()->getAttributes()]);
    }

    public function test_database_failure_rolls_back_new_property_rules_images_and_uploaded_files(): void
    {
        $owner = $this->landlord();
        Exceptions::fake();
        $attempt = 0;
        PropertyImage::creating(function () use (&$attempt): void {
            if (++$attempt === 2) {
                throw new RuntimeException('Simulated image database failure.');
            }
        });
        try {
            $this->actingAs($owner)->post('/landlord/properties', $this->payload() + ['images' => [$this->image(), $this->image()]])->assertServerError();
            $this->assertDatabaseCount('properties', 0);
            $this->assertDatabaseCount('property_rules', 0);
            $this->assertDatabaseCount('property_images', 0);
            $this->assertSame([], Storage::disk('public')->allFiles());
            Exceptions::assertReported(RuntimeException::class);
        } finally {
            PropertyImage::flushEventListeners();
        }
    }

    public function test_image_file_is_restored_if_database_delete_fails(): void
    {
        $owner = $this->landlord();
        $this->actingAs($owner)->post('/landlord/properties', $this->payload() + ['images' => [$this->image()]])->assertRedirect();
        $property = Property::sole();
        $image = $property->images()->sole();
        $contents = Storage::disk('public')->get($image->image_path);
        Exceptions::fake();
        PropertyImage::deleting(fn () => throw new RuntimeException('Simulated deletion failure.'));
        try {
            $this->delete('/landlord/properties/'.$property->id.'/images/'.$image->id)->assertServerError();
            $this->assertModelExists($image);
            $this->assertSame($contents, Storage::disk('public')->get($image->image_path));
            $this->assertTrue($image->refresh()->is_cover);
            Exceptions::assertReported(RuntimeException::class);
        } finally {
            PropertyImage::flushEventListeners();
        }
    }

    public function test_fresh_transaction_check_rejects_stale_moderation_state(): void
    {
        $owner = $this->landlord();
        $property = $this->property($owner);
        $property->refresh();
        Property::whereKey($property->id)->update(['status' => 'suspended']);
        $this->assertSame('active', $property->status);

        try {
            app(LandlordPropertyService::class)->save($owner, $this->payload(), $property);
            $this->fail('A stale property must not bypass the locked moderation check.');
        } catch (AuthorizationException $exception) {
            $this->assertTrue($exception->response()->denied());
        }
        $this->assertSame('suspended', $property->refresh()->status);
        $this->assertSame('800.00', $property->monthly_rent);
    }

    public function test_fresh_transaction_check_rejects_stale_slot_counts(): void
    {
        $owner = $this->landlord();
        $property = $this->property($owner, ['total_slots' => 5]);
        Property::whereKey($property->id)->update(['occupied_slots' => 2, 'reserved_slots' => 2]);
        $this->createOccupancySources($property->fresh());
        try {
            app(LandlordPropertyService::class)->save($owner, $this->payload(), $property);
            $this->fail('A stale property must not bypass locked slot validation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('total_slots', $exception->errors());
        }
        $this->assertSame(5, $property->refresh()->total_slots);
    }

    public function test_blade_escapes_property_and_rule_text(): void
    {
        $owner = $this->landlord();
        $script = '<script>alert(1)</script>';
        $property = $this->property($owner, ['title' => $script, 'description' => $script, 'address' => $script, 'city' => $script, 'state' => $script]);
        PropertyRule::factory()->for($property)->create(['additional_rules' => $script, 'preferred_occupation' => $script]);

        $this->actingAs($owner)->get('/landlord/properties/'.$property->id)->assertOk()->assertSee($script)->assertDontSee($script, false);
        $this->get('/landlord/properties/'.$property->id.'/edit')->assertOk()->assertDontSee($script, false);
        $this->get('/landlord/properties')->assertOk()->assertDontSee($script, false);
    }

    public static function policyCases(): array
    {
        return [
            'active owner' => ['landlord', 'active', true, true, 'active', true, true],
            'inactive owner' => ['landlord', 'active', true, true, 'inactive', true, true],
            'archived owner' => ['landlord', 'active', true, true, 'archived', true, true],
            'suspended listing' => ['landlord', 'active', true, true, 'suspended', true, false],
            'removed listing' => ['landlord', 'active', true, true, 'removed', true, false],
            'different owner' => ['landlord', 'active', true, false, 'active', false, false],
            'unverified owner' => ['landlord', 'active', false, true, 'active', false, false],
            'suspended account' => ['landlord', 'suspended', true, true, 'active', false, false],
            'tenant' => ['tenant', 'active', true, false, 'active', false, false],
            'admin' => ['admin', 'active', true, false, 'active', false, false],
        ];
    }

    #[DataProvider('policyCases')]
    public function test_policy_enforces_complete_owner_role_verification_and_moderation_matrix(string $role, string $accountStatus, bool $verified, bool $owns, string $status, bool $canView, bool $canUpdate): void
    {
        $owner = $this->landlord();
        $property = $this->property($owner, ['status' => $status])->refresh();
        $actor = $owns ? $owner : User::factory()->create(['role' => $role]);
        if ($role === 'landlord' && ! $owns) {
            LandlordProfile::factory()->for($actor)->create();
        }
        $actor->account_status = $accountStatus;
        $actor->email_verified_at = $verified ? now() : null;
        $actor->save();

        $this->assertSame($canView, Gate::forUser($actor)->allows('view', $property));
        $this->assertSame($canUpdate, Gate::forUser($actor)->allows('update', $property));
        $this->assertSame($canUpdate, Gate::forUser($actor)->allows('delete', $property));
        $this->assertSame($role === 'landlord' && $verified && $accountStatus === 'active', Gate::forUser($actor)->allows('create', Property::class));
    }

    public function test_failed_storage_write_rolls_back_listing_and_attempts_partial_file_cleanup(): void
    {
        $owner = $this->landlord();
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->once()->andReturn(false);
        $disk->shouldReceive('delete')->once()->with(\Mockery::on(fn (string $path): bool => str_starts_with($path, 'properties/1/')))->andReturn(true);
        Storage::shouldReceive('disk')->with('public')->andReturn($disk);
        Exceptions::fake();

        $this->actingAs($owner)->post('/landlord/properties', $this->payload() + ['images' => [$this->image()]])->assertServerError();

        $this->assertDatabaseCount('properties', 0);
        $this->assertDatabaseCount('property_rules', 0);
        $this->assertDatabaseCount('property_images', 0);
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_failed_file_deletion_keeps_image_record_and_cover(): void
    {
        $owner = $this->landlord();
        $this->actingAs($owner)->post('/landlord/properties', $this->payload() + ['images' => [$this->image()]])->assertRedirect();
        $property = Property::sole();
        $image = $property->images()->sole();
        $realDisk = Storage::disk('public');
        $failingDisk = \Mockery::mock($realDisk);
        $failingDisk->shouldReceive('delete')->once()->with($image->image_path)->andReturn(false);
        Storage::shouldReceive('disk')->with('public')->andReturn($failingDisk);
        Exceptions::fake();

        $this->delete('/landlord/properties/'.$property->id.'/images/'.$image->id)->assertServerError();

        $this->assertModelExists($image);
        $this->assertTrue($image->refresh()->is_cover);
        $realDisk->assertExists($image->image_path);
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_failed_update_upload_preserves_existing_details_rules_and_cover(): void
    {
        $owner = $this->landlord();
        $property = $this->property($owner)->refresh();
        $rule = PropertyRule::factory()->for($property)->create()->refresh();
        $cover = PropertyImage::factory()->for($property)->create(['is_cover' => true]);
        $oldProperty = $property->getAttributes();
        $oldRule = $rule->getAttributes();
        PropertyImage::creating(fn () => throw new RuntimeException('Simulated insert failure.'));
        Exceptions::fake();
        try {
            $this->actingAs($owner)->put('/landlord/properties/'.$property->id, $this->payload() + ['images' => [$this->image()]])->assertServerError();
            $this->assertSame($oldProperty, $property->refresh()->getAttributes());
            $this->assertSame($oldRule, $rule->refresh()->getAttributes());
            $this->assertTrue($cover->refresh()->is_cover);
            $this->assertDatabaseCount('property_images', 1);
            $this->assertSame([], Storage::disk('public')->allFiles());
            Exceptions::assertReported(RuntimeException::class);
        } finally {
            PropertyImage::flushEventListeners();
        }
    }

    public function test_slot_total_can_equal_combined_occupancy_without_overbooking(): void
    {
        $owner = $this->landlord();
        $property = $this->property($owner, ['total_slots' => 5, 'occupied_slots' => 2, 'reserved_slots' => 1]);

        $this->actingAs($owner)->patch('/landlord/properties/'.$property->id, $this->payload())->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(3, $property->refresh()->total_slots);
        $this->assertSame(2, $property->occupied_slots);
        $this->assertSame(1, $property->reserved_slots);
    }

    private function createOccupancySources(Property $property): void
    {
        foreach (['occupied_slots', 'reserved_slots'] as $kind) {
            $count = (int) $property->{$kind};
            if ($count === 0) {
                continue;
            }
            $profile = User::factory()->create()->tenantProfile()->create([]);
            $application = new RentalApplication;
            $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'move_in_date' => today(), 'duration_months' => 12, 'requested_slots' => $count, 'status' => 'approved', 'submitted_at' => now()])->save();
            if ($kind === 'occupied_slots') {
                $rental = new Rental;
                $rental->forceFill(['rental_application_id' => $application->id, 'start_date' => today(), 'monthly_rent' => $property->monthly_rent, 'occupied_slots' => $count, 'status' => 'active'])->save();
            }
        }
    }
}
