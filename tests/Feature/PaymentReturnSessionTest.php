<?php

namespace Tests\Feature;

use App\Http\Middleware\CanonicalLocalHost;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentReturnSessionTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function localOrigin(): void
    {
        $this->app['env'] = 'local';
        config(['app.url' => 'http://localhost:8000']);
    }

    public function test_local_browser_alias_is_redirected_before_login_and_preserves_return_parameters(): void
    {
        $this->localOrigin();
        $query = 'order_id='.(string) Str::ulid().'&billcode=syntheticbill01&status_id=1';
        $this->get('http://127.0.0.1:8000/tenant/payments/return?'.$query)
            ->assertRedirect('http://localhost:8000/tenant/payments/return?'.$query);
        $this->get('http://127.0.0.1:8000/login')->assertRedirect('http://localhost:8000/login');
        $this->get('http://localhost:8000/login')->assertOk();
        Http::assertNothingSent();
    }

    public function test_canonicalization_does_not_redirect_ngrok_other_ports_or_production(): void
    {
        $this->localOrigin();
        $this->get('https://synthetic-tunnel.ngrok-free.dev/')->assertOk();
        $this->get('http://127.0.0.1:9000/')->assertOk();
        $this->app['env'] = 'production';
        $this->get('http://127.0.0.1:8000/')->assertOk();
        Http::assertNothingSent();
    }

    public function test_payment_return_remains_authenticated_and_is_resumed_after_login_without_verification_calls(): void
    {
        $payer = User::factory()->tenant()->create();
        $property = Property::factory()->create();
        $profile = $payer->tenantProfile()->create([]);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'status' => 'approved',
            'move_in_date' => today(), 'duration_months' => 12, 'requested_slots' => 2])->save();
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'customer_id' => $payer->id, 'status' => 'active',
            'customer_accepted_at' => now(), 'activated_at' => now(), 'monthly_rent' => '360.50', 'start_date' => today(), 'currency' => 'MYR'])->save();
        $bill = RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'amount_due' => '360.50']);
        $attempt = PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'pending', 'provider_bill_code' => 'syntheticbill01']);
        $url = route('tenant.payments.return', ['order_id' => $attempt->transaction_reference, 'billcode' => 'syntheticbill01', 'status_id' => '1']);
        $before = $attempt->fresh()->getAttributes();
        $this->get($url)->assertRedirect(route('login'));
        $intended = session()->get('url.intended');
        $this->post(route('login.store'), ['email' => $payer->email, 'password' => 'password'])->assertRedirect($intended);
        $this->get($url)->assertOk()->assertSee('Verify Payment');
        $this->assertAuthenticatedAs($payer);
        $this->assertSame($before, $attempt->fresh()->getAttributes());
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_login_does_not_accept_an_external_payment_return_destination(): void
    {
        $payer = User::factory()->tenant()->create();
        $this->withSession(['url.intended' => 'https://evil.test/tenant/payments/return?status_id=1'])
            ->post(route('login.store'), ['email' => $payer->email, 'password' => 'password'])->assertRedirect(route('dashboard'));
    }

    public function test_post_requests_are_not_redirected_or_replayed(): void
    {
        $this->localOrigin();
        $request = Request::create('http://127.0.0.1:8000/logout', 'POST');
        $response = (new CanonicalLocalHost)->handle($request, fn () => response('', 204));
        $this->assertSame(204, $response->getStatusCode());
    }
}
