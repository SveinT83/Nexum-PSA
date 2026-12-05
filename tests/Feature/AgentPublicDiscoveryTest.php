<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Booking\Models\BookingServiceSetting;
use App\Modules\Booking\Support\BookingApiErrors;
use App\Modules\Commercial\Models\Economy\Units;
use App\Modules\Commercial\Models\Services\Services;
use App\Modules\Intake\Models\IntakeForm;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentPublicDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private const BOOKING_PATH = '/api/v1/booking/public/services';

    private const INTAKE_PATH = '/api/v1/public/intake/forms/';

    private string $principal;

    private User $actor;

    private Client $client;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-07-04 06:00:00', 'UTC'));
        $organization = (string) Str::uuid();
        $this->principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $this->actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach (['client.view', 'booking.view', 'intake.view'] as $permission) {
            $this->actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $this->actor->createToken('fixture public discovery', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $this->principal, 'user_id' => $this->actor->id, 'kind' => 'employee',
            'environment' => 'test', 'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);
        $this->headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $this->principal,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $this->actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $this->client = Client::factory()->create();
    }

    public function test_booking_reads_match_the_anonymous_public_handlers_and_visibility(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.11']);
        $booking = $this->booking('public-service');
        $hidden = $this->booking('archived-service', BookingServiceSetting::STATUS_ARCHIVED);
        $this->grant('booking.public_services');
        $this->grant('booking.public_context');
        $this->grant('booking.public_slots');
        $catalogue = array_column($this->getJson('/api/v1/agent-access/catalogue', $this->headers)->assertOk()->json('tools'), null, 'name');
        $this->assertTrue($catalogue['nexum.booking.public_context']['annotations']['readOnlyHint']);
        $this->assertFalse($catalogue['nexum.booking.public_slots']['annotations']['readOnlyHint']);

        $inspected = 0;
        $observe = function (Request $anonymous) use (&$inspected): void {
            $inspected++;
            $this->assertNull($anonymous->user());
            $this->assertNull($anonymous->bearerToken());
            $this->assertNull($anonymous->header('Cookie'));
            $this->assertSame('192.0.2.11', $anonymous->ip());
        };
        app()->extend(BookingApiErrors::class, static fn () => new class($observe) extends BookingApiErrors
        {
            public function __construct(private Closure $observe) {}

            public function handle(Request $request, Closure $next)
            {
                ($this->observe)($request);

                return parent::handle($request, $next);
            }
        });

        $publicList = $this->publicGet(self::BOOKING_PATH.'?per_page=1')->assertOk()->assertJsonCount(1, 'data.items')->json();
        $this->callTool('booking.public_services', ['per_page' => 1], ['Cookie' => 'fixture_session=credential'])
            ->assertOk()->assertExactJson($publicList)->assertDontSee($hidden->slug);
        $context = self::BOOKING_PATH.'/'.$booking->slug;
        $this->callTool('booking.public_context', ['slug' => $booking->slug])->assertOk()->assertExactJson($this->publicGet($context)->assertOk()->json());
        $this->callTool('booking.public_context', ['slug' => $hidden->slug])->assertNotFound();
        $this->publicGet(self::BOOKING_PATH.'/'.$hidden->slug)->assertNotFound();
        $past = $this->publicGet($context.'/slots?date=2020-01-01')->assertOk()->assertJsonCount(0, 'data.slots')->json();
        $this->callTool('booking.public_slots', ['slug' => $booking->slug, 'date' => '2020-01-01'])->assertOk()->assertExactJson($past);
        $available = $this->publicGet($context.'/slots?date=2026-07-06&limit=1')->assertOk()->json();
        $this->callTool('booking.public_slots', ['slug' => $booking->slug, 'date' => '2026-07-06', 'limit' => 1])->assertOk()->assertExactJson($available);
        $this->callTool('booking.public_context', ['slug' => '../settings'])->assertUnprocessable();
        $this->assertSame(10, $inspected);
        $this->assertDatabaseCount('booking_requests', 0);
        Http::assertNothingSent();
    }

    public function test_intake_uses_the_public_projection_and_enforces_explicit_customer_grants(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.12']);
        $form = $this->form('owned-form', $this->client);
        $hidden = $this->form('paused-form', $this->client, IntakeForm::STATUS_PAUSED);
        $other = Client::factory()->create();
        $foreign = $this->form('other-client-form', $other);
        $url = self::INTAKE_PATH.$form->slug;
        $public = $this->publicGet($url)->assertOk()->assertJsonMissingPath('data.owner_id')->assertJsonMissingPath('data.scope_client_id')->json();
        $this->callTool('intake.public_form', ['slug' => $form->slug])->assertForbidden();
        $this->grant('intake.public_form');
        $this->callTool('intake.public_form', ['slug' => $form->slug])->assertOk()->assertExactJson($public);
        $this->publicGet(self::INTAKE_PATH.$foreign->slug)->assertOk();
        $this->callTool('intake.public_form', ['slug' => $foreign->slug])->assertNotFound();
        $this->callTool('intake.public_form', ['slug' => $form->slug, 'client_id' => $other->id])->assertForbidden();
        $this->publicGet(self::INTAKE_PATH.$hidden->slug)->assertNotFound();
        $this->callTool('intake.public_form', ['slug' => $hidden->slug])->assertNotFound();
        $this->actor->revokePermissionTo('intake.view');
        $this->callTool('intake.public_form', ['slug' => $form->slug])->assertForbidden();
        $this->assertDatabaseCount('intake_submissions', 0);
    }

    public function test_public_and_mcp_requests_share_the_native_rate_limits(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.13']);
        $form = $this->form('limited-form', $this->client);
        $this->grant('booking.public_services');
        $this->grant('intake.public_form');
        $url = self::INTAKE_PATH.$form->slug;
        for ($call = 0; $call < 59; $call++) {
            $this->publicGet(self::BOOKING_PATH)->assertOk();
            $this->publicGet($url)->assertOk();
        }
        $this->callTool('booking.public_services')->assertOk();
        $this->callTool('intake.public_form', ['slug' => $form->slug])->assertOk();
        $this->publicGet(self::BOOKING_PATH)->assertTooManyRequests();
        $this->publicGet($url)->assertTooManyRequests();
        $this->callTool('booking.public_services')->assertTooManyRequests();
        $this->callTool('intake.public_form', ['slug' => $form->slug])->assertTooManyRequests();
    }

    public function test_a_bound_machine_needs_its_own_tool_grant_and_customer_permission(): void
    {
        $principal = (string) Str::uuid();
        $agent = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $agent->givePermissionTo(Permission::findOrCreate('booking.view', 'web'));
        $token = $agent->createToken('fixture booking machine', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $agent->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => 'agent', 'X-Nexum-Expected-User' => (string) $agent->id];
        $this->grant('booking.public_services');
        $this->callTool('booking.public_services', extraHeaders: $headers)->assertForbidden();
        DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $this->client->id, 'tool' => 'nexum.booking.public_services']);
        $this->callTool('booking.public_services', extraHeaders: $headers)->assertForbidden();
        $agent->givePermissionTo(Permission::findOrCreate('client.view', 'web'));
        $this->callTool('booking.public_services', extraHeaders: $headers)->assertOk();
    }

    private function booking(string $slug, string $status = BookingServiceSetting::STATUS_ACTIVE): BookingServiceSetting
    {
        $unit = Units::create(['name' => 'Booking hour', 'short' => 'bh']);
        $service = Services::create(['name' => 'Synthetic booking', 'sku' => $slug, 'unitId' => $unit->id,
            'status' => 'published', 'orderable' => true, 'billing_cycle' => 'one_time', 'price_ex_vat' => 100, 'price_currency' => 'NOK',
            'created_by_user_id' => $this->actor->id, 'updated_by_user_id' => $this->actor->id]);

        return BookingServiceSetting::create(['service_id' => $service->id, 'assigned_user_id' => $this->actor->id,
            'status' => $status, 'slug' => $slug, 'public_name' => 'Synthetic booking', 'booking_mode' => 'staff_confirmed',
            'technician_routing_mode' => 'fixed', 'working_hours_source' => 'company', 'duration_minutes' => 60,
            'slot_step_minutes' => 15, 'min_notice_hours' => 0, 'horizon_days' => 30, 'allow_new_clients' => true]);
    }

    private function form(string $slug, Client $client, string $status = IntakeForm::STATUS_PUBLISHED): IntakeForm
    {
        return IntakeForm::create(['name' => 'Synthetic Intake', 'slug' => $slug, 'status' => $status, 'target_type' => 'review_only',
            'owner_id' => $this->actor->id, 'metadata' => ['scope' => ['type' => 'client', 'client_id' => $client->id]]]);
    }

    private function grant(string $tool): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $this->principal, 'client_id' => $this->client->id, 'tool' => 'nexum.'.$tool]);
    }

    private function publicGet(string $path): TestResponse
    {
        Auth::forgetGuards();

        return $this->getJson($path);
    }

    private function callTool(string $tool, array $args = [], array $extraHeaders = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/nexum.'.$tool,
            ['arguments' => $args + ['client_id' => $this->client->id]], $extraHeaders + $this->headers);
    }
}
