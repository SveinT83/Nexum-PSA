<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Core\User;
use App\Models\Tech\Work\Assets\Asset;
use App\Modules\Integration\Support\AgentExternalTicketCommands;
use App\Modules\Integration\Support\AgentSalesQuoteDraftTools;
use App\Modules\Integration\Support\AgentTicketCosts;
use App\Modules\Integration\Support\AgentToolCatalogue;
use App\Modules\Ticket\Actions\StoreTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_generated_openapi_matches_the_private_access_routes_and_required_identity_headers(): void
    {
        $document = json_decode(file_get_contents(storage_path('api-docs/api-docs.json')), true, flags: JSON_THROW_ON_ERROR);
        $published = array_filter($document['paths'], static fn (string $path): bool => str_starts_with($path, '/api/v1/agent-access/'), ARRAY_FILTER_USE_KEY);
        $registered = [];
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/agent-access/')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $path = '/'.$route->uri();
                $operation = $published[$path][strtolower($method)];
                $registered[] = $path;
                $this->assertArrayHasKey('200', $operation['responses']);
                if ($route->getName() === 'api.v1.agent-access.readiness') {
                    $this->assertEmpty($operation['security']);

                    continue;
                }
                $this->assertSame([['bearerAuth' => []]], $operation['security']);
                $headers = array_column(array_filter($operation['parameters'], fn (array $parameter): bool => $parameter['in'] === 'header' && $parameter['required']), 'name');
                foreach (['X-Nexum-Principal', 'X-Nexum-Expected-User', 'X-Nexum-Expected-Kind'] as $header) {
                    $this->assertContains($header, $headers);
                }
            }
        }
        $this->assertEqualsCanonicalizing(array_keys($published), $registered);
    }

    public function test_every_business_tool_requires_its_grant_rejects_unknown_fields_and_enforces_the_customer(): void
    {
        $organization = (string) Str::uuid();
        $principal = (string) Str::uuid();
        config(['agent-access.organization_id' => $organization, 'agent-access.environment' => 'test']);
        $agent = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        $token = $agent->createToken('catalogue boundary test', ['nexum.mcp.use'], now()->addDay());
        $customer = Client::factory()->create();
        $other = Client::factory()->create();
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $agent->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $organization, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addDay()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent',
            'X-Nexum-Expected-User' => (string) $agent->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $call = fn (string $name, array $arguments) => $this->postJson('/api/v1/agent-access/tools/'.$name, ['arguments' => $arguments], $headers);
        $definitions = AgentToolCatalogue::definitions();
        $names = array_keys($definitions);
        $startRateWindow = function (int $index): void {
            if ($index % 100 === 0) {
                $this->travel(61)->seconds();
            }
        };
        foreach (array_unique(explode('|', implode('|', array_column($definitions, 'permission')))) as $permission) {
            $agent->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        foreach ($names as $index => $name) {
            $startRateWindow($index);
            $call($name, [])->assertForbidden();
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $customer->id, 'tool' => $name]);
        }
        $this->travel(61)->seconds();
        $listed = array_column($this->getJson('/api/v1/agent-access/catalogue', $headers)->assertOk()->json('tools'), 'name');
        foreach ($names as $index => $name) {
            $startRateWindow($index);
            if (($definitions[$name]['scope'] ?? 'customer') === 'organization'
                || ! AgentToolCatalogue::eligible($definitions[$name], 'agent')
                || in_array($definitions[$name]['pack'], [AgentExternalTicketCommands::PACKAGE, AgentSalesQuoteDraftTools::PACKAGE], true)) {
                $this->assertNotContains($name, $listed);
                $call($name, [])->assertForbidden();
                continue;
            }
            $this->assertContains($name, $listed);
            $call($name, ['unrecognized' => 'invalid'])->assertUnprocessable();
        }
        foreach ($names as $index => $name) {
            $startRateWindow($index);
            if (($definitions[$name]['scope'] ?? 'customer') === 'organization') {
                $call($name, ['client_id' => $other->id])->assertForbidden();

                continue;
            }
            $schema = AgentToolCatalogue::contract($name, $definitions[$name])['inputSchema'];
            if (! isset($schema['properties']['client_id'])) {
                $response = $call($name, [])->assertOk()->json('items');
                $this->assertNotContains($other->id, array_column($response, 'id'));

                continue;
            }
            $arguments = ['client_id' => $other->id];
            foreach (array_diff($schema['required'], ['client_id']) as $field) {
                $property = $schema['properties'][$field];
                $arguments[$field] = match (true) {
                    isset($property['enum']) => $property['enum'][0],
                    ($property['format'] ?? null) === 'uuid' => (string) Str::uuid(),
                    ($property['format'] ?? null) === 'date' => '2026-12-01',
                    $property['type'] === 'integer' => $property['minimum'] ?? 1,
                    $property['type'] === 'number' => $property['minimum'] ?? 1,
                    $property['type'] === 'boolean' => false,
                    $property['type'] === ['integer', 'null'] => null,
                    ($property['pattern'] ?? null) === '^[0-9a-f]{64}$' => str_repeat('0', 64),
                    $field === 'slug' => 'controlled-fixture',
                    default => 'controlled fixture',
                };
            }
            $call($name, $arguments)->assertForbidden();
        }
        $this->assertDatabaseCount('mcp_operation_receipts', 0);
    }

    public function test_employee_binding_needs_the_personal_token_native_right_and_customer_grant(): void
    {
        $org = (string) Str::uuid();
        $id = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $permission = Permission::findOrCreate('client.view', 'web');
        $employee->givePermissionTo($permission);
        $customer = Client::factory()->create();
        $token = $employee->createToken('fixture employee', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'kind' => 'employee', 'organization_id' => $org, 'environment' => 'test', 'user_id' => $employee->id,
            'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        DB::table('mcp_tool_grants')->insert(['principal_id' => $id, 'client_id' => $customer->id, 'tool' => 'nexum.clients.get']);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id, 'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $employee->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $read = function (array $headers) use ($customer) {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/nexum.clients.get', ['arguments' => ['client_id' => $customer->id]], $headers);
        };
        $read($headers)->assertOk()->assertJsonPath('id', $customer->id);
        DB::table('mcp_principals')->where('id', $id)->update(['department' => 'support']);
        $read($headers)->assertForbidden();
        DB::table('mcp_tool_grants')->where('principal_id', $id)->update(['department' => 'support']);
        $read($headers)->assertOk();
        $read(array_merge($headers, ['X-Nexum-Expected-Kind' => 'agent']))->assertForbidden();
        $other = User::factory()->create()->createToken('other', ['*'], now()->addHour());
        $read(array_merge($headers, ['Authorization' => 'Bearer '.$other->plainTextToken]))->assertForbidden();
        $employee->revokePermissionTo($permission);
        $read($headers)->assertForbidden();
        $employee->givePermissionTo($permission);
        config(['agent-access.organization_id' => (string) Str::uuid()]);
        $read($headers)->assertForbidden();
        config(['agent-access.organization_id' => $org]);
        $token->accessToken->forceFill(['expires_at' => now()->subMinute()])->save();
        $read($headers)->assertUnauthorized();
    }

    public function test_assignment_requires_a_separate_approver_and_provisioner_and_revoke_stops_new_calls(): void
    {
        $org = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $make = function (string $kind, array $rights) use ($org): array {
            $id = (string) Str::uuid();
            $machine = in_array($kind, ['agent', 'provisioner'], true);
            $actor = User::factory()->create(['is_system_actor' => $machine, 'system_actor_key' => $machine ? 'agentkontoret:'.$id : null, 'status' => $machine ? User::STATUS_DISABLED : User::STATUS_ACTIVE]);
            foreach ($rights as $right) {
                $actor->givePermissionTo(Permission::findOrCreate($right, 'web'));
            }
            $ability = match ($kind) {
                'approver' => 'approve','provisioner' => 'provision',default => 'use'
            };
            $token = $actor->createToken('test-'.$kind, ['nexum.mcp.'.$ability], now()->addHour());
            DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'personal_access_token_id' => $token->accessToken->id,
                'environment' => 'test', 'organization_id' => $org, 'expires_at' => now()->addHour()]);

            return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id, 'X-Nexum-Expected-Kind' => $kind,
                'X-Nexum-Expected-User' => (string) $actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        };
        $requester = $make('agent', ['integration.mcp.request']);
        $target = $make('agent', ['ticket.view']);
        $approver = $make('approver', ['integration.mcp.approve']);
        $executor = $make('provisioner', ['integration.mcp.provision']);
        $customer = Client::factory()->create();
        $invoke = function (array $identity, string $name, array $args) {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/nexum.access.'.$name, ['arguments' => $args], $identity);
        };
        foreach (['grant', 'revoke'] as $operation) {
            $id = (string) Str::uuid();
            $proposal = ['request_id' => $id, 'target_id' => $target['X-Nexum-Principal'], 'package' => 'service', 'client_id' => $customer->id, 'operation' => $operation];
            $invoke($requester, 'request', $proposal)->assertOk()->assertJsonPath('status', 'requested');
            $invoke($requester, 'request', $proposal)->assertOk()->assertJsonPath('id', $id);
            $invoke($requester, 'request', array_merge($proposal, ['package' => 'sales']))->assertConflict();
            $ref = ['request_id' => $id];
            $invoke($requester, 'approve', $ref)->assertForbidden();
            $invoke($target, 'apply', $ref)->assertForbidden();
            $invoke($executor, 'apply', $ref)->assertConflict();
            $invoke($approver, 'approve', $ref)->assertOk()->assertJsonPath('status', 'approved');
            $invoke($executor, 'apply', $ref)->assertOk()->assertJsonPath('status', 'applied')->assertJsonPath('executor_id', $executor['X-Nexum-Principal']);
            $invoke($executor, 'apply', $ref)->assertOk();
            $invoke($requester, 'status', $ref)->assertOk()->assertJsonPath('approver_id', $approver['X-Nexum-Principal']);
            Auth::forgetGuards();
            $tools = $this->getJson('/api/v1/agent-access/catalogue', $target)->assertOk()->json('tools');
            $this->assertSame($operation === 'grant', in_array('nexum.tickets.get', array_column($tools, 'name'), true));
            $invoke($target, 'identities', [])->assertForbidden();
            $invoke($executor, 'identities', [])->assertOk()->assertJsonCount(4, 'items')->assertJsonMissingPath('items.0.personal_access_token_id');
            $list = $invoke($executor, 'assignments', ['target_id' => $target['X-Nexum-Principal']])->assertOk()->json('items');
            $this->assertSame($operation === 'grant', in_array('nexum.tickets.get', array_column($list, 'tool'), true));
        }
        Auth::forgetGuards();
        $owner = User::factory()->create();
        $chosen = app(StoreTicket::class)->handle(['client_id' => $customer->id, 'subject' => 'Granted record'], $owner);
        $sibling = app(StoreTicket::class)->handle(['client_id' => $customer->id, 'subject' => 'Other same-customer record'], $owner);
        $scoped = ['request_id' => (string) Str::uuid(), 'target_id' => $target['X-Nexum-Principal'], 'package' => 'service', 'client_id' => $customer->id, 'operation' => 'grant', 'object_id' => $chosen->id, 'tool_name' => 'nexum.tickets.get'];
        $invoke($requester, 'request', $scoped)->assertOk();
        $invoke($requester, 'request', array_merge($scoped, ['object_id' => $sibling->id]))->assertConflict();
        $ref = ['request_id' => $scoped['request_id']];
        $invoke($approver, 'approve', $ref)->assertOk();
        $invoke($executor, 'apply', $ref)->assertOk();
        $read = function (int $ticket) use ($target, $customer) {
            Auth::forgetGuards();

            return $this->postJson('/api/v1/agent-access/tools/nexum.tickets.get', ['arguments' => ['client_id' => $customer->id, 'ticket_id' => $ticket]], $target);
        };
        $read($chosen->id)->assertOk();
        $read($sibling->id)->assertForbidden();
        $scopedSite = ClientSite::factory()->create(['client_id' => $customer->id]);
        $siteRequest = array_merge($scoped, ['request_id' => (string) Str::uuid(), 'package' => 'customers', 'object_id' => $scopedSite->id, 'tool_name' => 'nexum.sites.update']);
        $invoke($requester, 'request', $siteRequest)->assertOk();
        $siteRequestId = ['request_id' => $siteRequest['request_id']];
        $invoke($approver, 'approve', $siteRequestId)->assertOk();
        $invoke($executor, 'apply', $siteRequestId)->assertOk();
        $this->assertDatabaseHas('mcp_tool_grants', ['principal_id' => $target['X-Nexum-Principal'], 'tool' => 'nexum.sites.update_receipt', 'object_id' => $scopedSite->id]);
        $singleTool = array_merge($scoped, ['request_id' => (string) Str::uuid(), 'tool_name' => 'nexum.tickets.list']);
        unset($singleTool['object_id']);
        $invoke($requester, 'request', $singleTool)->assertOk()->assertJsonPath('tools', ['nexum.tickets.list']);
        $singleRef = ['request_id' => $singleTool['request_id']];
        $invoke($approver, 'approve', $singleRef)->assertOk();
        $invoke($executor, 'apply', $singleRef)->assertOk();
        $this->assertDatabaseHas('mcp_tool_grants', ['principal_id' => $target['X-Nexum-Principal'], 'tool' => 'nexum.tickets.list', 'object_id' => 0]);
        $deactivate = ['request_id' => (string) Str::uuid(), 'target_id' => $target['X-Nexum-Principal']];
        $deactivationRef = ['request_id' => $deactivate['request_id']];
        $invoke($target, 'request_deactivation', $deactivate)->assertForbidden();
        $invoke($requester, 'request_deactivation', array_merge($deactivate, ['target_id' => $executor['X-Nexum-Principal']]))->assertNotFound();
        $invoke($requester, 'request_deactivation', $deactivate)->assertOk()->assertJsonPath('operation', 'deactivate');
        $invoke($executor, 'apply', $deactivationRef)->assertConflict();
        $invoke($approver, 'approve', $deactivationRef)->assertOk();
        $read($chosen->id)->assertOk();
        $boundId = DB::table('mcp_principals')->where('id', $target['X-Nexum-Principal'])->value('personal_access_token_id');
        $requesterTokenId = DB::table('mcp_principals')->where('id', $requester['X-Nexum-Principal'])->value('personal_access_token_id');
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $boundId]);
        DB::table('personal_access_tokens')->where('id', $boundId)->update(['abilities' => json_encode(['ticket.view'], JSON_THROW_ON_ERROR)]);
        $invoke($executor, 'apply', $deactivationRef)->assertOk()->assertJsonPath('status', 'applied');
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $boundId]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $requesterTokenId]);
        $read($chosen->id)->assertUnauthorized();
        $invoke($executor, 'apply', $deactivationRef)->assertOk();
        $invoke($requester, 'request_deactivation', $deactivate)->assertOk()->assertJsonPath('status', 'applied');
        $this->getJson('/api/v1/agent-access/readiness')->assertOk()->assertJsonPath('ready', true);
        config(['agent-access.environment' => null]);
        $this->getJson('/api/v1/agent-access/readiness')->assertServiceUnavailable();
    }

    public function test_bound_agent_is_scoped_and_a_note_can_be_reconciled_after_retry(): void
    {
        $principal = (string) Str::uuid();
        $org = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $owner = User::factory()->create();
        $actor = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$principal, 'status' => User::STATUS_DISABLED]);
        foreach (['client.view', 'ticket.view', 'ticket.note_internal'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('test direct', ['nexum.mcp.use'], now()->addHour());
        $client = Client::factory()->create();
        $other = Client::factory()->create(['name' => 'Another scope '.Str::uuid()]);
        $ticket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Fixture A'], $owner);
        $elsewhere = app(StoreTicket::class)->handle(['client_id' => $other->id, 'subject' => 'Fixture B'], $owner);
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $actor->id, 'kind' => 'agent', 'environment' => 'test',
            'organization_id' => $org, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        foreach (['nexum.clients.get', 'nexum.tickets.get', 'nexum.tickets.list', 'nexum.tickets.add_internal_note', 'nexum.tickets.note_receipt'] as $tool) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id, 'tool' => $tool]);
        }
        $base = '/api/v1/agent-access/';
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => 'agent', 'X-Nexum-Expected-User' => (string) $actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $this->getJson($base.'catalogue')->assertUnauthorized();
        Auth::forgetGuards();
        $this->getJson($base.'catalogue', $headers)->assertOk()->assertJsonCount(7, 'tools')->assertJsonPath('principal', $principal);
        $this->getJson($base.'catalogue', array_merge($headers, ['X-Nexum-Expected-User' => (string) $owner->id]))->assertForbidden();
        $post = fn (string $tool, array $args) => $this->postJson($base.'tools/'.$tool, ['arguments' => $args, 'task_reference' => 'TEST-1'], $headers);
        $post('nexum.tickets.list', ['client_id' => $client->id])->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $ticket->id);
        $ticket->update(['first_response_due_at' => now()->addHour()->startOfSecond(), 'resolve_due_at' => now()->addDay()->startOfSecond()]);
        $detail = ['client_id' => $client->id, 'ticket_id' => $ticket->id];
        $post('nexum.tickets.get', $detail)->assertOk()->assertJsonPath('sla.available', true)
            ->assertJsonPath('sla.first_response_due_at', $ticket->first_response_due_at->toJSON())
            ->assertJsonPath('sla.resolve_due_at', $ticket->resolve_due_at->toJSON())->assertJsonPath('sla.resolved_at', null);
        $priorMetadata = $ticket->metadata;
        $ticket->update(['metadata' => ['transfer_message_cutoff' => 0]]);
        $post('nexum.tickets.get', $detail)->assertOk()->assertJsonPath('sla.reason', 'customer_transfer')
            ->assertJsonMissingPath('sla.resolve_due_at');
        $ticket->update(['metadata' => $priorMetadata]);
        $post('nexum.tickets.get', ['client_id' => $client->id, 'ticket_id' => $elsewhere->id])->assertNotFound();
        $post('nexum.tickets.list', ['client_id' => $other->id])->assertForbidden();
        $post('nexum.tickets.list', ['client_id' => $client->id, 'q' => 'Fixture B'])->assertOk()->assertJsonCount(0, 'items');
        $post('nexum.tickets.list', ['client_id' => $client->id, 'q' => '%'])->assertOk()->assertJsonCount(0, 'items');
        $post('nexum.tickets.list', ['client_id' => $client->id, 'q' => 'Fixture A', 'direction' => 'desc', 'limit' => 1])->assertOk()->assertJsonPath('items.0.id', $ticket->id);
        $post('nexum.tickets.get', ['client_id' => $client->id, 'ticket_id' => $ticket->id, 'actor_id' => $owner->id])->assertUnprocessable();
        $key = (string) Str::uuid();
        $args = ['client_id' => $client->id, 'ticket_id' => $ticket->id, 'idempotency_key' => $key, 'body' => 'Controlled note'];
        $first = $post('nexum.tickets.add_internal_note', $args)->assertOk()->json();
        $post('nexum.tickets.add_internal_note', $args)->assertExactJson($first);
        $post('nexum.tickets.add_internal_note', array_merge($args, ['body' => 'Other']))->assertConflict();
        $post('nexum.tickets.note_receipt', ['client_id' => $client->id, 'idempotency_key' => $key])->assertExactJson($first);
        $this->assertDatabaseHas('ticket_messages', ['id' => $first['note_id'], 'author_id' => $actor->id, 'visibility' => 'internal']);
        $this->assertDatabaseCount('mcp_operation_receipts', 1);
        Queue::fake();
        foreach (AgentToolCatalogue::definitions() as $name => $definition) {
            if ($definition['permission'] !== null) {
                $actor->givePermissionTo(Permission::findOrCreate($definition['permission'], 'web'));
            }
            DB::table('mcp_tool_grants')->insertOrIgnore(['principal_id' => $principal, 'client_id' => $client->id, 'tool' => $name]);
        }
        Auth::forgetGuards();
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $post('nexum.clients.list', [])->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $client->id);
        $post('nexum.clients.list', ['q' => $other->name])->assertOk()->assertJsonCount(0, 'items');
        $post('nexum.clients.list', ['client_id' => $other->id])->assertUnprocessable();
        $post('nexum.leads.list', [])->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $client->id);
        $post('nexum.leads.get', ['client_id' => $client->id])->assertOk()->assertJsonPath('id', $client->id);
        $post('nexum.leads.get', ['client_id' => $other->id])->assertForbidden();
        $otherSite = ClientSite::factory()->create(['client_id' => $other->id]);
        foreach ([$otherSite, $site, $client] as $relationOwner) {
            $contact = \App\Modules\Contact\Models\Contact::create(['type' => 'person', 'display_name' => 'MCP contact '.$relationOwner->id, 'status' => 'active']);
            $contact->relations()->create(['related_type' => $relationOwner->getMorphClass(), 'related_id' => $relationOwner->id, 'relation_type' => 'billing_contact']);
            $read = $post('nexum.contacts.get', ['client_id' => $client->id, 'record_id' => $contact->id]);
            if ($relationOwner === $otherSite) {
                $read->assertNotFound();
            } else {
                $read->assertOk()->assertJsonPath('display_name', $contact->display_name)->assertJsonMissingPath('relations');
            }
        }
        $post('nexum.contacts.list', ['client_id' => $client->id, 'q' => 'MCP contact'])->assertOk()->assertJsonCount(2, 'items');
        $actor->revokePermissionTo('contact.view');
        $post('nexum.contacts.get', ['client_id' => $client->id, 'record_id' => $contact->id])->assertForbidden();
        $actor->givePermissionTo('contact.view');
        $otherOwner = \App\Models\Clients\ClientUser::factory()->create(['client_site_id' => $otherSite->id]);
        $assetFields = ['client_id' => $client->id, 'name' => 'Asset fixture', 'type' => 'server'];
        $contexts = app(\App\Modules\WorkContext\Actions\ResolveWorkContext::class);
        $legacyAsset = Asset::create($assetFields);
        $validAsset = Asset::create($assetFields + ['work_context_id' => $contexts->fromClientId($client->id)->id, 'site_id' => $site->id]);
        foreach ([$legacyAsset, $validAsset] as $asset) {
            $post('nexum.assets.get', ['client_id' => $client->id, 'record_id' => $asset->id])->assertOk()->assertJsonPath('id', $asset->id);
        }
        foreach ([['work_context_id' => $contexts->fromClientId($other->id)->id], ['work_context_id' => $contexts->internal()->id], ['site_id' => $otherSite->id], ['user_id' => $otherOwner->id]] as $conflictingOwner) {
            $asset = Asset::create($assetFields + $conflictingOwner);
            $post('nexum.assets.get', ['client_id' => $client->id, 'record_id' => $asset->id])->assertNotFound();
        }
        $post('nexum.assets.list', ['client_id' => $client->id, 'q' => 'Asset fixture'])->assertOk()->assertJsonCount(2, 'items');
        $post('nexum.sites.get', ['client_id' => $client->id, 'record_id' => $site->id])->assertOk()->assertJsonPath('id', $site->id);
        $post('nexum.sites.get', ['client_id' => $client->id, 'record_id' => $otherSite->id])->assertNotFound();
        $nextSite = ClientSite::factory()->create(['client_id' => $client->id, 'name' => 'Warehouse 100%']);
        $post('nexum.sites.list', ['client_id' => $client->id, 'q' => '100%'])->assertOk()->assertJsonPath('items.0.id', $nextSite->id);
        $firstPage = $post('nexum.sites.list', ['client_id' => $client->id, 'direction' => 'desc', 'limit' => 1])->assertOk()->json();
        $this->assertSame($nextSite->id, $firstPage['next_after']);
        $post('nexum.sites.list', ['client_id' => $client->id, 'direction' => 'desc', 'limit' => 1, 'after' => $firstPage['next_after']])->assertOk()->assertJsonPath('items.0.id', $site->id);
        $createSite = ['client_id' => $client->id, 'idempotency_key' => (string) Str::uuid(), 'name' => 'Customer branch', 'city' => 'Trondheim'];
        $createdSite = $post('nexum.sites.create', $createSite)->assertOk()->json();
        $post('nexum.sites.create', $createSite)->assertExactJson($createdSite);
        $post('nexum.sites.create_receipt', array_intersect_key($createSite, array_flip(['client_id', 'idempotency_key'])))->assertExactJson($createdSite);
        $post('nexum.sites.create', array_merge($createSite, ['idempotency_key' => (string) Str::uuid()]))->assertUnprocessable();
        $readSite = ['client_id' => $client->id, 'record_id' => $createdSite['object_id']];
        $updateSite = ['client_id' => $client->id, 'site_id' => $createdSite['object_id'], 'idempotency_key' => (string) Str::uuid(), 'name' => 'Renamed branch', 'expected_revision' => $post('nexum.sites.get', $readSite)->assertOk()->json('revision')];
        $post('nexum.sites.update', array_merge($updateSite, ['site_id' => $otherSite->id]))->assertNotFound();
        $savedSite = $post('nexum.sites.update', $updateSite)->assertOk()->json();
        $post('nexum.sites.update', $updateSite)->assertExactJson($savedSite);
        $post('nexum.sites.update', array_merge($updateSite, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        $post('nexum.sites.get', $readSite)->assertOk()->assertJsonPath('name', 'Renamed branch')->assertJsonPath('city', 'Trondheim');
        $post('nexum.sites.update_receipt', ['client_id' => $client->id, 'scope_id' => $createdSite['object_id'], 'idempotency_key' => $updateSite['idempotency_key']])->assertExactJson($savedSite);
        $notes = ['client_id' => $client->id, 'notes' => 'Reviewed customer notes', 'idempotency_key' => (string) Str::uuid(), 'expected_revision' => $post('nexum.clients.notes', ['client_id' => $client->id])->assertOk()->json('revision')];
        $post('nexum.clients.update_notes', array_merge($notes, ['client_id' => $other->id]))->assertForbidden();
        $savedNotes = $post('nexum.clients.update_notes', $notes)->assertOk()->json();
        $post('nexum.clients.update_notes', $notes)->assertExactJson($savedNotes);
        $post('nexum.clients.update_notes', array_merge($notes, ['idempotency_key' => (string) Str::uuid()]))->assertConflict();
        $post('nexum.clients.update_notes_receipt', ['client_id' => $client->id, 'idempotency_key' => $notes['idempotency_key']])->assertExactJson($savedNotes);
        $post('nexum.clients.notes', ['client_id' => $client->id])->assertOk()->assertJsonPath('notes', $notes['notes']);
        $this->travel(61)->seconds();
        foreach (['sites', 'contacts', 'opportunities', 'quotes', 'sales_activities', 'contracts', 'assets', 'tasks'] as $kind) {
            $post('nexum.'.$kind.'.list', ['client_id' => $client->id])->assertOk()->assertJsonStructure(['items', 'next_after']);
            $post('nexum.'.$kind.'.list', ['client_id' => $other->id])->assertForbidden();
        }
        $post('nexum.orders.list', ['client_id' => $client->id])->assertForbidden();
        $post('nexum.reports.ticket_status_counts', ['client_id' => $client->id, 'from' => now()->toDateString(), 'through' => now()->toDateString()])
            ->assertOk()->assertJsonPath('counts.0.count', 1);
        $post('nexum.mail.ticket_delivery_status', ['client_id' => $client->id, 'ticket_id' => $ticket->id, 'communication_id' => 999999])->assertNotFound();
        foreach (['nexum.tasks.create' => ['title' => 'Scope fixture'], 'nexum.opportunities.create' => ['title' => 'Opportunity fixture'],
            'nexum.tickets.create' => ['subject' => 'Another test ticket', 'description' => 'Synthetic test']] as $tool => $fields) {
            $input = ['client_id' => $client->id, 'idempotency_key' => (string) Str::uuid()] + $fields;
            $out = $post($tool, $input)->assertOk()->json();
            $post($tool, $input)->assertExactJson($out);
            $post($tool.'_receipt', ['client_id' => $client->id, 'idempotency_key' => $input['idempotency_key']])->assertExactJson($out);
            if ($tool === 'nexum.opportunities.create') {
                $oppId = $out['object_id'];
                $readOpportunity = fn () => $post('nexum.opportunities.get', ['client_id' => $client->id, 'record_id' => $oppId])->assertOk()->json();
                $revision = $readOpportunity()['revision'];
                $lost = ['client_id' => $client->id, 'opportunity_id' => $oppId, 'expected_revision' => $revision, 'lost_reason' => 'Fixture loss', 'idempotency_key' => (string) Str::uuid()];
                $post('nexum.opportunities.mark_lost', array_merge($lost, ['expected_revision' => str_repeat('0', 64)]))->assertConflict();
                $post('nexum.opportunities.mark_lost', array_merge($lost, ['client_id' => $other->id]))->assertForbidden();
                $result = $post('nexum.opportunities.mark_lost', $lost)->assertOk()->json();
                $post('nexum.opportunities.mark_lost', $lost)->assertExactJson($result);
                $post('nexum.opportunities.mark_lost_receipt', ['client_id' => $client->id, 'idempotency_key' => $lost['idempotency_key']])->assertExactJson($result);
                $afterLoss = $readOpportunity();
                $this->assertSame('lost', $afterLoss['status']);
                $reopen = ['client_id' => $client->id, 'opportunity_id' => $oppId, 'expected_revision' => $afterLoss['revision'], 'status' => 'contacted', 'idempotency_key' => (string) Str::uuid()];
                $post('nexum.opportunities.reopen', $reopen)->assertOk();
                $this->assertSame('contacted', $readOpportunity()['status']);
            }
            if ($tool === 'nexum.tasks.create') {
                $time = ['client_id' => $client->id, 'task_id' => $out['object_id'], 'work_date' => now()->toDateString(), 'minutes' => 15, 'idempotency_key' => (string) Str::uuid()];
                $entry = $post('nexum.tasks.register_time', $time)->assertOk()->json();
                $post('nexum.tasks.register_time', $time)->assertExactJson($entry);
                $post('nexum.tasks.register_time_receipt', ['client_id' => $client->id, 'idempotency_key' => $time['idempotency_key']])->assertExactJson($entry);
                $task = \App\Modules\Task\Models\Task::query()->findOrFail($out['object_id']);
                $this->travel(61)->seconds();
                $taskScope = ['client_id' => $client->id, 'task_id' => $task->id];
                $detailsKey = (string) Str::uuid();
                $details = $taskScope + ['idempotency_key' => $detailsKey, 'description' => 'Details fixture', 'due_at' => '2026-12-15', 'estimated_minutes' => 45];
                $updated = $post('nexum.tasks.update_details', $details)->assertOk()->assertJsonPath('object_id', $task->id)->json();
                $post('nexum.tasks.update_details', $details)->assertExactJson($updated);
                $post('nexum.tasks.update_details_receipt', ['client_id' => $client->id, 'scope_id' => $task->id, 'idempotency_key' => $detailsKey])->assertExactJson($updated);
                $this->assertSame('2026-12-15', $task->refresh()->due_at->toDateString());
                $post('nexum.tasks.update_details', $taskScope + ['idempotency_key' => (string) Str::uuid(), 'due_at' => null])->assertOk();
                $post('nexum.tasks.get', ['client_id' => $client->id, 'record_id' => $task->id])->assertOk()
                    ->assertJsonPath('description', 'Details fixture')->assertJsonPath('due_at', null);
                $post('nexum.tasks.update_details', $taskScope + ['idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
                $customerArgs = ['client_id' => $client->id];
                $post('nexum.tasks.create_context', $customerArgs)->assertOk()->assertJsonPath('client_id', $client->id)
                    ->assertJsonPath('defaults.status_id', $task->status_id)->assertJsonPath('owner_types', ['client']);
                $tag = \App\Modules\Taxonomy\Models\Tag::query()->create(['name' => 'MCP form fixture tag', 'active' => true]);
                \App\Modules\Taxonomy\Models\Tag::query()->create(['name' => 'MCP form fixture tag inactive', 'active' => false]);
                $post('nexum.tasks.form_options', $customerArgs + ['catalog' => 'tags', 'q' => 'MCP form fixture tag'])
                    ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $tag->id);
                $post('nexum.tasks.form_options', $customerArgs + ['catalog' => 'contacts'])->assertUnprocessable();
                $guide = $post('nexum.tasks.guide', $customerArgs)->assertOk()->assertJsonPath('content_type', 'text/markdown')->assertJsonMissingPath('path');
                $this->assertSame(file_get_contents(app_path('Modules/Task/Docs/knowledge/task-overview.md')), $guide->json('markdown'));
                $capabilities = $post('nexum.tasks.capabilities', $taskScope)->assertOk()->assertJsonPath('runtime_checks_required', true);
                $this->assertContains('nexum.tasks.set_status', $capabilities->json('tools'));
                $statusGrant = ['principal_id' => $principal, 'client_id' => $client->id, 'tool' => 'nexum.tasks.set_status'];
                DB::table('mcp_tool_grants')->where($statusGrant)->delete();
                $this->assertNotContains('nexum.tasks.set_status', $post('nexum.tasks.capabilities', $taskScope)->assertOk()->json('tools'));
                DB::table('mcp_tool_grants')->insert($statusGrant);
                $post('nexum.tasks.context', $taskScope)->assertOk()->assertJsonPath('owner_type', 'client')
                    ->assertJsonPath('owner_id', $client->id)->assertJsonPath('completed', false);
                $post('nexum.tasks.time_entries', $taskScope)->assertOk()->assertJsonPath('items.0.minutes', 15)->assertJsonMissingPath('items.0.note');
                $readTask = fn () => $post('nexum.tasks.get', ['client_id' => $client->id, 'record_id' => $task->id])->assertOk();
                $assignee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
                $post('nexum.tasks.assignee_options', $taskScope + ['q' => $assignee->name])->assertOk()
                    ->assertJsonPath('items.0.id', $assignee->id)->assertJsonMissingPath('items.0.email');
                $post('nexum.tasks.assignee_options', $taskScope + ['q' => $actor->name])->assertOk()->assertJsonCount(0, 'items');
                $post('nexum.tasks.assignee_options', array_replace($taskScope, ['client_id' => $other->id]))->assertForbidden();
                $assign = $taskScope + ['assigned_to' => $assignee->id, 'idempotency_key' => (string) Str::uuid()];
                $assignment = $post('nexum.tasks.assign', $assign)->assertOk()->json();
                $post('nexum.tasks.assign', $assign)->assertExactJson($assignment);
                $post('nexum.tasks.assign_receipt', ['client_id' => $client->id, 'scope_id' => $task->id, 'idempotency_key' => $assign['idempotency_key']])->assertExactJson($assignment);
                $readTask()->assertJsonPath('assigned_to', $assignee->id);
                $post('nexum.tasks.assign', $taskScope + ['idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
                $post('nexum.tasks.assign', array_replace($assign, ['assigned_to' => $actor->id, 'idempotency_key' => (string) Str::uuid()]))->assertUnprocessable();
                $post('nexum.tasks.assign', array_replace($assign, ['assigned_to' => null, 'idempotency_key' => (string) Str::uuid()]))->assertOk();
                $readTask()->assertJsonPath('assigned_to', null);
                $status = \App\Modules\Task\Models\TaskStatus::query()->create(['name' => 'MCP fixture status', 'is_active' => true, 'is_open' => true]);
                \App\Modules\Task\Models\TaskStatus::query()->create(['name' => 'MCP fixture status inactive', 'is_active' => false]);
                $post('nexum.tasks.status_options', $taskScope + ['q' => 'MCP fixture status'])->assertOk()
                    ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $status->id);
                $post('nexum.tasks.status_options', array_replace($taskScope, ['task_id' => 999999]))->assertNotFound();
                $statusArgs = $taskScope + ['status_id' => $status->id, 'idempotency_key' => (string) Str::uuid()];
                $updatedStatus = $post('nexum.tasks.set_status', $statusArgs)->assertOk()->json();
                $post('nexum.tasks.set_status', $statusArgs)->assertExactJson($updatedStatus);
                $post('nexum.tasks.set_status_receipt', ['client_id' => $client->id, 'scope_id' => $task->id, 'idempotency_key' => $statusArgs['idempotency_key']])->assertExactJson($updatedStatus);
                $readTask()->assertJsonPath('status_id', $status->id)->assertJsonPath('completed_at', null);
                $this->assertSame(1, $task->activities()->where('type', 'status_changed')->count());
                $item = $task->checklistItems()->create(['title' => 'Fixture completion gate']);
                $complete = ['client_id' => $client->id, 'task_id' => $task->id, 'idempotency_key' => (string) Str::uuid()];
                $post('nexum.tasks.complete', $complete)->assertUnprocessable();
                $this->assertNull($task->refresh()->completed_at);
                $post('nexum.tasks.complete_receipt', ['client_id' => $client->id, 'idempotency_key' => $complete['idempotency_key']])->assertJsonPath('status', 'not_found');
                $checklist = ['client_id' => $client->id, 'task_id' => $task->id];
                $post('nexum.tasks.checklist', $checklist)->assertOk()->assertJsonPath('items.0.id', $item->id)->assertJsonPath('items.0.is_checked', false);
                $check = $checklist + ['item_id' => $item->id, 'is_checked' => true, 'idempotency_key' => (string) Str::uuid()];
                $otherTask = app(\App\Modules\Task\Actions\StoreTask::class)->handle(['title' => 'Other checklist fixture'], $owner, $client);
                $post('nexum.tasks.set_checklist_item', array_replace($check, ['task_id' => $otherTask->id]))->assertNotFound();
                $checked = $post('nexum.tasks.set_checklist_item', $check)->assertOk()->assertJsonPath('object_id', $item->id)->json();
                $post('nexum.tasks.set_checklist_item', $check)->assertExactJson($checked);
                $post('nexum.tasks.set_checklist_item', array_replace($check, ['is_checked' => false]))->assertConflict();
                $post('nexum.tasks.set_checklist_item_receipt', ['client_id' => $client->id, 'scope_id' => $task->id, 'idempotency_key' => $check['idempotency_key']])->assertExactJson($checked);
                $post('nexum.tasks.checklist', $checklist)->assertOk()->assertJsonPath('items.0.is_checked', true);
                $post('nexum.tasks.set_checklist_item', array_replace($check, ['is_checked' => false, 'idempotency_key' => (string) Str::uuid()]))->assertOk();
                $post('nexum.tasks.checklist', $checklist)->assertOk()->assertJsonPath('items.0.is_checked', false);
                $post('nexum.tasks.set_checklist_item', array_replace($check, ['idempotency_key' => (string) Str::uuid()]))->assertOk();
                $receipt = $post('nexum.tasks.complete', $complete)->assertOk()->assertJsonPath('object_id', $task->id)->json();
                $post('nexum.tasks.complete', $complete)->assertExactJson($receipt);
                $post('nexum.tasks.complete_receipt', ['client_id' => $client->id, 'idempotency_key' => $complete['idempotency_key']])->assertExactJson($receipt);
                $this->assertSame($actor->id, (int) $task->refresh()->completed_by);
                $this->assertSame(1, $task->activities()->where('type', 'completed')->count());
                $post('nexum.tasks.context', $taskScope)->assertOk()->assertJsonPath('completed', true);
                $activities = $post('nexum.tasks.activities', $taskScope)->assertOk()->json('items');
                $this->assertContains('completed', array_column($activities, 'type'));
                $this->assertArrayNotHasKey('body', $activities[0]);
            }
        }
        $this->travel(61)->seconds();
        $contact = \App\Models\Clients\ClientUser::factory()->create(['client_site_id' => $site->id, 'email' => 'fixture@example.invalid', 'active' => true]);
        $ticket->forceFill(['contact_id' => $contact->id, 'portal_visible_at' => now()])->save();
        $ticketArgs = ['client_id' => $client->id, 'ticket_id' => $ticket->id];
        $billingTicket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Billing fixture'], $owner);
        $billingArgs = ['client_id' => $client->id, 'ticket_id' => $billingTicket->id];
        $assignee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $rule = \App\Modules\Ticket\Models\TicketAssignmentRule::create(['name' => 'Direct assignment fixture', 'weight' => 1,
            'conditions_json' => [], 'action_type' => 'assign_user', 'action_value' => $assignee->id, 'is_active' => true]);
        $preview = $post('nexum.tickets.assignment_preview', $billingArgs)->assertOk()
            ->assertJsonPath('allowed', true)->assertJsonPath('planned_owner_id', $assignee->id)->json();
        $this->assertSame(0, (int) $rule->refresh()->hit_count);
        $assignment = $billingArgs + ['idempotency_key' => (string) Str::uuid(), 'expected_revision' => $preview['revision']];
        $post('nexum.tickets.assign', array_merge($assignment, ['expected_revision' => str_repeat('0', 64)]))->assertConflict();
        $post('nexum.tickets.assign', $assignment + ['owner_id' => $owner->id])->assertUnprocessable();
        $assigned = $post('nexum.tickets.assign', $assignment)->assertOk()->assertJsonPath('object_id', $billingTicket->id)->json();
        $post('nexum.tickets.assign', $assignment)->assertExactJson($assigned);
        $post('nexum.tickets.assign_receipt', ['client_id' => $client->id, 'idempotency_key' => $assignment['idempotency_key']])->assertExactJson($assigned);
        $this->assertSame($assignee->id, $billingTicket->refresh()->owner_id);
        $this->assertSame(1, $rule->refresh()->hit_count);
        $this->assertSame($actor->id, $billingTicket->events()->where('type', 'api_assignment_confirmed')->sole()->actor_id);
        $rule->update(['is_active' => false]);
        $privateTask = app(\App\Modules\Task\Actions\StoreTask::class)->handle(['title' => 'Private fixture', 'visibility' => \App\Modules\Task\Models\Task::VISIBILITY_PRIVATE], $owner, $billingTicket);
        $billing = ['ticket_id' => $billingTicket->id, 'user_id' => $owner->id, 'type' => 'task_billing', 'work_date' => now()->toDateString(), 'minutes' => 10, 'billable' => true];
        $privateEntry = \App\Modules\Ticket\Models\TicketTimeEntry::create($billing + ['task_id' => $privateTask->id]);
        $post('nexum.tickets.time_entries', $billingArgs)->assertOk()->assertJsonCount(0, 'items');
        $post('nexum.tickets.time_entry', $billingArgs + ['time_entry_id' => $privateEntry->id])->assertNotFound();
        $visibleTask = app(\App\Modules\Task\Actions\StoreTask::class)->handle(['title' => 'Shared fixture'], $owner, $billingTicket);
        $post('nexum.tasks.update_details', ['client_id' => $client->id, 'task_id' => $visibleTask->id, 'title' => 'Forbidden change', 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
        $post('nexum.tasks.complete', ['client_id' => $client->id, 'task_id' => $visibleTask->id, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertNull($visibleTask->refresh()->completed_at);
        $storeTask = app(\App\Modules\Task\Actions\StoreTask::class);
        $parent = $storeTask->handle(['title' => 'Delivery'], $owner, $billingTicket);
        $foreignTask = $storeTask->handle(['title' => 'Other customer project'], $owner, $elsewhere);
        $secondChild = $storeTask->handle(['title' => 'Second work item'], $owner, $billingTicket);
        foreach ([$privateTask, $foreignTask, $visibleTask, $secondChild] as $target) {
            $target->forceFill(['parent_id' => $parent->id])->save();
            $parent->dependencies()->create(['depends_on_task_id' => $target->id, 'dependency_type' => 'blocks_completion', 'is_required' => true]);
        }
        $parentScope = ['client_id' => $client->id, 'task_id' => $parent->id];
        $post('nexum.tasks.context', $parentScope)->assertOk()->assertJsonPath('has_visible_blocking_dependency', true);
        DB::table('mcp_tool_grants')->where(['principal_id' => $principal, 'client_id' => $client->id, 'tool' => 'nexum.tasks.context'])->update(['object_id' => $parent->id]);
        $post('nexum.tasks.context', $parentScope)->assertOk()->assertJsonPath('has_visible_blocking_dependency', false);
        $post('nexum.tasks.time_entries', array_replace($parentScope, ['task_id' => $privateTask->id]))->assertNotFound();
        foreach (['nexum.tasks.children' => 'id', 'nexum.tasks.dependencies' => 'target.id'] as $name => $path) {
            $relationArgs = ['client_id' => $client->id, 'task_id' => $parent->id, 'limit' => 1];
            $firstPage = $post($name, $relationArgs)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.'.$path, $visibleTask->id);
            $post($name, $relationArgs + ['after' => $firstPage->json('next_after')])->assertOk()->assertJsonCount(1, 'items')
                ->assertJsonPath('items.0.'.$path, $secondChild->id)->assertJsonPath('next_after', null);
            $grant = ['principal_id' => $principal, 'client_id' => $client->id, 'tool' => $name];
            DB::table('mcp_tool_grants')->where($grant)->update(['object_id' => $parent->id]);
            $post($name, $relationArgs)->assertOk()->assertExactJson(['items' => [], 'next_after' => null]);
            DB::table('mcp_tool_grants')->insert($grant + ['object_id' => $secondChild->id]);
            $post($name, $relationArgs)->assertOk()->assertJsonCount(1, 'items')
                ->assertJsonPath('items.0.'.$path, $secondChild->id)->assertJsonPath('next_after', null);
            $post($name, array_merge($relationArgs, ['task_id' => $visibleTask->id]))->assertForbidden();
        }
        $visibleEntry = \App\Modules\Ticket\Models\TicketTimeEntry::create($billing + ['task_id' => $visibleTask->id]);
        $time = $post('nexum.tickets.time_entries', $billingArgs)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $visibleEntry->id)->json('items.0');
        $post('nexum.tickets.time_entry', $billingArgs + ['time_entry_id' => $visibleEntry->id])->assertOk()->assertExactJson($time);
        $cost = $billingTicket->costEntries()->create(['item_name' => 'Fixture', 'quantity' => 2, 'unit_price_ex_vat' => '25.00',
            'currency' => 'NOK', 'status' => 'actual', 'billing_status' => 'pending']);
        $costData = $post('nexum.tickets.cost_entries', $billingArgs)->assertOk()->json('items.0');
        $post('nexum.tickets.cost_entry', $billingArgs + ['cost_entry_id' => $cost->id])->assertOk()
            ->assertExactJson($costData + ['revision' => AgentTicketCosts::revision($cost->fresh())]);
        $post('nexum.tickets.cost_entry', $ticketArgs + ['cost_entry_id' => $cost->id])->assertNotFound();
        foreach (['workflow_options', 'conversation', 'attachments', 'cost_entries', 'time_entries', 'planned_lines'] as $record) {
            $post('nexum.tickets.'.$record, $ticketArgs)->assertOk();
            $post('nexum.tickets.'.$record, array_merge($ticketArgs, ['ticket_id' => $elsewhere->id]))->assertNotFound();
        }
        $post('nexum.tickets.conversation', $ticketArgs)->assertJsonPath('items.0.id', $first['note_id']);
        $attachment = $ticket->attachments()->create(['ticket_message_id' => $first['note_id'], 'filename' => 'fixture.txt',
            'content_type' => 'text/plain', 'size_bytes' => 17, 'path' => 'private/attachments/fixture.txt']);
        $attachmentArgs = $ticketArgs + ['attachment_id' => $attachment->id];
        $metadata = $post('nexum.tickets.attachments', $ticketArgs)->assertOk()->json('items.0');
        $this->assertSame($attachment->id, $metadata['id']);
        $post('nexum.tickets.attachment', $attachmentArgs)->assertOk()->assertExactJson($metadata)->assertJsonMissingPath('path');
        $post('nexum.tickets.attachment', array_replace($attachmentArgs, ['ticket_id' => $billingTicket->id]))->assertNotFound();
        $disk = \Illuminate\Support\Facades\Storage::fake('local');
        $chunk = str_repeat('a', 512 * 1024);
        $disk->put($attachment->path, $chunk."\x00\xff");
        $page = $post('nexum.tickets.download_attachment', $attachmentArgs)->assertOk()->assertJsonMissingPath('path')->json();
        $this->assertSame(strlen($chunk), $page['next_offset']);
        $this->assertSame($chunk, base64_decode($page['content_base64'], true));
        $last = $post('nexum.tickets.download_attachment', $attachmentArgs + ['offset' => $page['next_offset']])->assertOk()->assertJsonPath('next_offset', null)->json();
        $this->assertSame("\x00\xff", base64_decode($last['content_base64'], true));
        $post('nexum.tickets.download_attachment', $attachmentArgs + ['offset' => strlen($chunk) + 3])->assertUnprocessable();
        $post('nexum.tickets.download_attachment', array_replace($attachmentArgs, ['ticket_id' => $billingTicket->id]))->assertNotFound();
        $ticket->forceFill(['metadata' => ['transfer_message_cutoff' => $first['note_id']]])->save();
        $post('nexum.tickets.conversation', $ticketArgs)->assertJsonCount(0, 'items');
        $post('nexum.tickets.attachment', $attachmentArgs)->assertNotFound();
        $post('nexum.tickets.attachments', $ticketArgs)->assertJsonCount(0, 'items');
        $post('nexum.tickets.download_attachment', $attachmentArgs)->assertNotFound();
        $post('nexum.tickets.cost_entries', $ticketArgs)->assertForbidden();
        $revision = fn () => $post('nexum.tickets.get', $ticketArgs)->assertOk()->json('revision');
        $send = $ticketArgs + ['body' => 'Controlled notification', 'idempotency_key' => (string) Str::uuid(), 'expected_revision' => $revision()];
        $post('nexum.tickets.reply', array_merge($send, ['expected_revision' => str_repeat('0', 64)]))->assertConflict();
        $reply = $post('nexum.tickets.reply', $send)->assertOk()->json();
        $post('nexum.tickets.reply', $send)->assertExactJson($reply);
        $this->assertDatabaseHas('ticket_messages', ['id' => $reply['object_id'], 'author_id' => $actor->id, 'author_type' => 'system', 'type' => 'customer_reply', 'visibility' => 'public']);
        $close = $ticketArgs + ['outcome' => 'cancelled', 'reason' => 'Synthetic closure', 'idempotency_key' => (string) Str::uuid(), 'expected_revision' => $revision()];
        $post('nexum.tickets.close', array_merge($close, ['ticket_id' => $elsewhere->id]))->assertNotFound();
        $closed = $post('nexum.tickets.close', $close)->assertOk()->json();
        $post('nexum.tickets.close', $close)->assertExactJson($closed);
        $post('nexum.tickets.close_receipt', ['client_id' => $client->id, 'idempotency_key' => $close['idempotency_key']])->assertExactJson($closed);
        DB::table('mcp_tool_grants')->where('principal_id', $principal)->whereIn('tool', ['nexum.tickets.add_internal_note', 'nexum.tickets.note_receipt'])->update(['object_id' => $ticket->id]);
        $post('nexum.tickets.note_receipt', ['client_id' => $client->id, 'idempotency_key' => $key])->assertForbidden();
        $post('nexum.tickets.note_receipt', ['client_id' => $client->id, 'scope_id' => $ticket->id, 'idempotency_key' => $key])->assertExactJson($first);
        DB::table('mcp_principals')->where('id', $principal)->update(['disabled_at' => now()]);
        $post('nexum.tickets.add_internal_note', $args)->assertForbidden();
    }
}
