<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Calendar\Actions\EnsureCalendarDefaults;
use App\Modules\Calendar\Actions\StoreCalendarEvent;
use App\Modules\Calendar\Models\CalendarEvent;
use App\Modules\WorkContext\Actions\ResolveWorkContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentCalendarToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_context_visibility_and_owned_writes_through_the_direct_tools(): void
    {
        Queue::fake();
        $org = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach (['calendar.view', 'calendar.create', 'calendar.update', 'calendar.delete'] as $permission) {
            $employee->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $employee->createToken('Calendar direct fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $employee->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => $org, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'employee',
            'X-Nexum-Expected-User' => (string) $employee->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $name, array $args) => $this->postJson('/api/v1/agent-access/tools/nexum.calendar.'.$name, ['arguments' => $args], $headers);
        $grant = fn (string $name, int $client, ?int $object = null) => DB::table('mcp_tool_grants')->insert(['principal_id' => $principal,
            'client_id' => $client, 'object_id' => $object ?? 0, 'tool' => 'nexum.calendar.'.$name]);

        $client = Client::factory()->create(['active' => true]);
        $foreign = Client::factory()->create(['active' => true]);
        $workContexts = app(ResolveWorkContext::class);
        $context = $workContexts->client($client);
        $otherContext = $workContexts->client($foreign);
        $defaults = app(EnsureCalendarDefaults::class);
        $calendar = $defaults->ensurePersonalCalendar($employee);
        $anotherEmployee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $anotherCalendar = $defaults->ensurePersonalCalendar($anotherEmployee);
        $anotherCalendar->update(['is_visible_by_default' => true]);
        $times = ['starts_at' => '2026-12-15T09:00:00+01:00', 'ends_at' => '2026-12-15T10:00:00+01:00'];
        $store = app(StoreCalendarEvent::class);
        $secret = $store->handle($times + ['calendar_id' => $anotherCalendar->id, 'work_context_id' => $context->id,
            'title' => 'Fixture private appointment', 'visibility' => 'private'], $anotherEmployee);
        $wrong = $store->handle($times + ['calendar_id' => $calendar->id, 'work_context_id' => $otherContext->id, 'title' => 'Foreign appointment'], $employee);
        $series = $store->handle($times + ['calendar_id' => $calendar->id, 'work_context_id' => $context->id,
            'title' => 'Recurring appointment', 'recurrence_frequency' => 'weekly'], $employee);
        $customer = ['client_id' => $client->id];
        $call('context', $customer)->assertForbidden();
        foreach (['context', 'events', 'create_event', 'create_event_receipt'] as $name) {
            $grant($name, $client->id);
        }
        $call('context', $customer)->assertOk()->assertJsonPath('data.work_contexts.0.id', $context->id)
            ->assertJsonCount(1, 'data.personal_calendars')->assertJsonPath('data.personal_calendars.0.id', $calendar->id);
        $range = $customer + ['work_context_id' => $context->id, 'from' => '2026-12-15T00:00:00Z', 'to' => '2026-12-16T00:00:00Z'];
        $listing = $call('events', $range)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $series->id);
        $this->assertStringNotContainsString($secret->title, $listing->getContent());
        $this->assertStringNotContainsString($wrong->title, $listing->getContent());
        $call('events', array_replace($range, ['work_context_id' => $otherContext->id]))->assertNotFound();
        $call('events', array_replace($range, ['to' => '2027-12-16T00:00:00Z']))->assertUnprocessable();
        $call('events', array_replace($range, ['from' => '2026-12-15']))->assertUnprocessable();
        foreach ([$secret, $wrong] as $event) {
            $grant('event', $client->id, $event->id);
            $call('event', $customer + ['calendar_event_id' => $event->id])->assertNotFound();
        }
        $grant('delete_preview', $client->id, $series->id);
        $call('delete_preview', $customer + ['calendar_event_id' => $series->id])->assertUnprocessable();

        $create = $customer + $times + ['calendar_id' => $calendar->id, 'work_context_id' => $context->id, 'title' => 'Internal customer meeting',
            'description' => 'Keep omitted description', 'idempotency_key' => (string) Str::uuid()];
        $call('create_event', array_replace($create, ['calendar_id' => $anotherCalendar->id]))->assertNotFound();
        $call('create_event', array_replace($create, ['work_context_id' => $otherContext->id]))->assertNotFound();
        $call('create_event', $create + ['participants' => [['email' => 'external@example.test']]])->assertUnprocessable();
        $created = $call('create_event', $create)->assertOk()->json();
        $call('create_event', $create)->assertOk()->assertExactJson($created);
        $this->assertDatabaseHas('calendar_events', ['id' => $created['object_id'], 'work_context_id' => $context->id, 'calendar_id' => $calendar->id,
            'source' => 'local', 'created_by' => $employee->id]);
        $event = CalendarEvent::query()->findOrFail($created['object_id']);
        $event->participants()->create(['participant_type' => 'email', 'email' => 'local@example.test', 'name' => 'Fixture participant',
            'role' => 'optional', 'response_status' => 'accepted', 'notify' => false]);
        foreach (['event', 'participants', 'update_event', 'update_event_receipt', 'delete_preview', 'delete_event', 'delete_event_receipt'] as $name) {
            $grant($name, $client->id, $event->id);
        }
        $target = $customer + ['calendar_event_id' => $event->id];
        $call('participants', $target)->assertOk()->assertJsonPath('data.0.response_status', 'accepted')->assertJsonMissingPath('data.0.email');
        $before = $call('event', $target)->assertOk()->assertJsonPath('data.work_context_id', $context->id)->json('data');
        $stalePreview = $call('delete_preview', $target)->assertOk()->json();
        $update = $target + ['title' => 'Updated meeting', 'expected_revision' => $before['revision'], 'idempotency_key' => (string) Str::uuid()];
        $call('update_event', $update + ['calendar_id' => $anotherCalendar->id])->assertUnprocessable();
        $updated = $call('update_event', $update)->assertOk()->assertJsonPath('object_id', $event->id)->json();
        $call('update_event_receipt', $customer + ['scope_id' => $event->id, 'idempotency_key' => $update['idempotency_key']])->assertOk()->assertExactJson($updated);
        $call('event', $target)->assertOk()->assertJsonPath('data.title', 'Updated meeting')->assertJsonPath('data.description', 'Keep omitted description')
            ->assertJsonCount(1, 'data.participants');
        $delete = $target + ['expected_revision' => $stalePreview['revision'], 'preview_proof' => $stalePreview['preview_proof'],
            'idempotency_key' => (string) Str::uuid(), 'confirm_delete' => true];
        $call('delete_event', $delete)->assertConflict();
        $preview = $call('delete_preview', $target)->assertOk()->json();
        $delete = array_replace($delete, ['expected_revision' => $preview['revision'], 'preview_proof' => $preview['preview_proof']]);
        $call('delete_event', array_replace($delete, ['confirm_delete' => false]))->assertUnprocessable();
        $deleted = $call('delete_event', $delete)->assertOk()->assertJsonPath('object_id', $event->id)->json();
        $call('delete_event', $delete)->assertOk()->assertExactJson($deleted);
        $call('delete_event_receipt', $customer + ['scope_id' => $event->id, 'idempotency_key' => $delete['idempotency_key']])->assertOk()->assertExactJson($deleted);
        $call('event', $target)->assertNotFound();
        $this->assertSoftDeleted($event);
        CalendarEvent::withTrashed()->whereKey($event->id)->update(['work_context_id' => $otherContext->id]);
        $call('delete_event', $delete)->assertNotFound();
        Queue::assertNothingPushed();
    }
}
