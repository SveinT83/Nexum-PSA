<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Contact\Models\Contact;
use App\Modules\Integration\Support\AgentSignalRecords as Tools;
use App\Modules\Signal\Models\Signal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentContactSignalReadsTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_lookup_uses_its_own_native_permission_and_owned_token(): void
    {
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $client = Client::factory()->create();
        $contact = $this->contact($client);
        $subject = ['subject_type' => $contact->getMorphClass(), 'subject_id' => $contact->id];
        $older = $this->signal(['client_id' => $client->id, 'contact_id' => $contact->id, 'occurred_at' => now()->subDay()]);
        $newer = $this->signal(['client_id' => $client->id] + $subject);
        for ($i = 0; $i < 10; $i++) {
            $this->signal(['client_id' => $client->id, 'contact_id' => $contact->id, 'occurred_at' => now()->subDays(2)]);
        }
        [$actor, $employee] = $this->bind();
        $this->grant($employee, $client, Tools::CONTACT_SIGNALS, $contact->id);
        $this->grant($employee, $client, Tools::RELATED_CONTACT, $contact->id);
        $contactToken = $actor->createToken('Native contacts fixture', ['contacts.read'], now()->addHour())->plainTextToken;
        $signalToken = $actor->createToken('Native signals fixture', ['signals.read'], now()->addHour())->plainTextToken;
        $contactAuth = $this->withNative($employee, $contactToken);
        $signalAuth = $this->withNative($employee, $signalToken);
        $args = ['client_id' => $client->id, 'contact_id' => $contact->id];

        $names = $this->catalogue($contactAuth);
        $this->assertContains(Tools::CONTACT_SIGNALS, $names);
        $this->assertNotContains(Tools::RELATED_CONTACT, $names);
        $names = $this->catalogue($signalAuth);
        $this->assertContains(Tools::RELATED_CONTACT, $names);
        $this->assertNotContains(Tools::CONTACT_SIGNALS, $names);
        $this->assertNotContains(Tools::CONTACT_SIGNALS, $this->catalogue($employee));
        $this->invoke(Tools::CONTACT_SIGNALS, $args, $employee)->assertForbidden();
        $this->invoke(Tools::CONTACT_SIGNALS, $args, $signalAuth)->assertForbidden();
        $this->invoke(Tools::RELATED_CONTACT, $args, $contactAuth)->assertForbidden();
        $otherToken = User::factory()->create()->createToken('Other actor fixture', ['contacts.read'], now()->addHour());
        $this->invoke(Tools::CONTACT_SIGNALS, $args, $this->withNative($employee, $otherToken->plainTextToken))->assertForbidden();

        $nativeContact = $this->native('/api/v1/contacts/'.$contact->id.'/signals', $contactToken)->assertOk()->json('data');
        $contactResult = $this->invoke(Tools::CONTACT_SIGNALS, $args, $contactAuth)->assertOk()
            ->assertJsonCount(10, 'data')->assertJsonPath('data.0.id', $newer->id)->assertJsonPath('data.1.id', $older->id)
            ->assertJsonMissingPath('data.0.summary')->assertJsonMissingPath('data.0.payload')->json('data');
        $this->assertEquals($contactResult[0], array_intersect_key($nativeContact[0], $contactResult[0]));
        $this->invoke(Tools::CONTACT_SIGNALS, $args + ['per_page' => 1], $contactAuth)->assertUnprocessable();

        $nativeSignal = $this->native('/api/v1/signals/related/contacts/'.$contact->id.'?per_page=1', $signalToken)->assertOk()->json('data.0');
        $signalResult = $this->invoke(Tools::RELATED_CONTACT, $args + ['per_page' => 1], $signalAuth)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $newer->id)->assertJsonPath('data.0.status', 'new')
            ->assertJsonMissingPath('data.0.source_id')->assertJsonMissingPath('data.0.executions_count')->json('data.0');
        $this->assertEquals($signalResult, array_intersect_key($nativeSignal, $signalResult));
        $this->invoke(Tools::RELATED_CONTACT, $args + ['per_page' => 101], $signalAuth)->assertUnprocessable();

        $actor->revokePermissionTo('signal.view');
        $this->invoke(Tools::RELATED_CONTACT, $args, $signalAuth)->assertForbidden();
        $this->invoke(Tools::CONTACT_SIGNALS, $args, $contactAuth)->assertOk();
        $actor->givePermissionTo('signal.view');
        $actor->revokePermissionTo('contact.view');
        $this->invoke(Tools::RELATED_CONTACT, $args, $signalAuth)->assertForbidden();
        $this->invoke(Tools::CONTACT_SIGNALS, $args, $contactAuth)->assertForbidden();
    }

    public function test_contact_lookup_requires_an_exact_grant_and_fresh_customer_provenance(): void
    {
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        $contact = $this->contact($client);
        $sibling = $this->contact($client);
        [$actor, $employee] = $this->bind();
        $token = $actor->createToken('Native scope fixture', ['contacts.read', 'signals.read'], now()->addHour());
        $employee = $this->withNative($employee, $token->plainTextToken);
        [$machineActor, $machine] = $this->bind('agent');
        $machineToken = $machineActor->createToken('Machine scope fixture', ['contacts.read', 'signals.read'], now()->addHour());
        $machine = $this->withNative($machine, $machineToken->plainTextToken);
        $args = ['client_id' => $client->id, 'contact_id' => $contact->id];
        $good = $this->signal($args);
        $this->signal(['contact_id' => $contact->id]);
        $this->signal(['client_id' => $client->id, 'contact_id' => $sibling->id]);
        $this->signal(array_replace($args, ['client_id' => $other->id]) + ['subject_type' => $client->getMorphClass(), 'subject_id' => $client->id]);
        $this->signal($args + ['source_type' => $sibling->getMorphClass(), 'source_id' => $sibling->id]);
        $this->signal($args + ['subject_type' => $other->getMorphClass(), 'subject_id' => $other->id]);

        foreach ([Tools::CONTACT_SIGNALS, Tools::RELATED_CONTACT] as $tool) {
            $this->grant($machine, $client, $tool, $contact->id);
            $this->invoke($tool, $args, $machine)->assertForbidden();
            $this->grant($employee, $client, $tool, 0);
            $this->assertNotContains($tool, $this->catalogue($employee));
            $this->invoke($tool, $args, $employee)->assertForbidden();
            $this->grant($employee, $client, $tool, $contact->id);
            $this->invoke($tool, array_replace($args, ['contact_id' => $sibling->id]), $employee)->assertForbidden();
            $this->invoke($tool, array_replace($args, ['client_id' => $other->id]), $employee)->assertForbidden();
            $this->invoke($tool, $args, $employee)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $good->id);
        }

        $contact->relations()->delete();
        $this->attach($contact, $other);
        $newArgs = ['client_id' => $other->id, 'contact_id' => $contact->id];
        $nowOwned = $this->signal($newArgs);
        foreach ([Tools::CONTACT_SIGNALS, Tools::RELATED_CONTACT] as $tool) {
            $this->invoke($tool, $args, $employee)->assertNotFound();
            $this->grant($employee, $other, $tool, $contact->id);
            $this->invoke($tool, $newArgs, $employee)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $nowOwned->id);
        }
    }

    private function contact(Client $client): Contact
    {
        $contact = Contact::create(['display_name' => 'Synthetic contact', 'type' => 'person', 'status' => 'active']);
        $this->attach($contact, $client);

        return $contact;
    }

    private function attach(Contact $contact, Client $client): void
    {
        $contact->relations()->create(['related_type' => $client->getMorphClass(), 'related_id' => $client->id, 'relation_type' => 'customer']);
    }

    private function signal(array $fields): Signal
    {
        return Signal::create($fields + ['source_domain' => 'synthetic', 'signal_type' => 'fixture_notice', 'severity' => 'warning',
            'confidence' => 90, 'status' => 'new', 'summary' => 'Private fixture text', 'payload' => ['private' => 'fixture'], 'occurred_at' => now()]);
    }

    private function bind(string $kind = 'employee'): array
    {
        $id = (string) Str::uuid();
        $attributes = $kind === 'agent' ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE];
        $actor = User::factory()->create($attributes);
        foreach (['signal.view', 'contact.view'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('Synthetic signal MCP fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id]];
    }

    private function grant(array $headers, Client $client, string $tool, int $contact): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $headers['X-Nexum-Principal'], 'client_id' => $client->id,
            'tool' => $tool, 'object_id' => $contact]);
    }

    private function withNative(array $headers, string $token): array
    {
        return $headers + ['X-Nexum-Native-Bearer' => 'Bearer '.$token];
    }

    private function catalogue(array $headers): array
    {
        Auth::forgetGuards();

        return array_column($this->getJson('/api/v1/agent-access/catalogue', $headers)->assertOk()->json('tools'), 'name');
    }

    private function native(string $path, string $token): TestResponse
    {
        Auth::forgetGuards();

        return $this->getJson($path, ['Authorization' => 'Bearer '.$token]);
    }

    private function invoke(string $tool, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
