<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Contact\Models\Contact;
use App\Modules\Nextcloud\Models\NextcloudConnection;
use App\Modules\Notification\Models\NotificationChannel;
use App\Modules\Notification\Models\NotificationSmsTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentNativeNotificationChannelReadsTest extends TestCase
{
    use RefreshDatabase;

    private const LIST = 'nexum.org.notifications.channels.index.get';
    private const SHOW = 'nexum.org.notifications.channels.show.get';
    private const CONTEXT = 'nexum.org.notifications.channels.context.get';
    private const PATH = '/api/v1/notifications/channels';
    private const PERMISSION = 'notification.manage_channels';
    private const ABILITY = 'notifications.channels.read';

    public function test_channel_reads_require_the_exact_grant_current_employee_right_and_owner_token(): void
    {
        [$actor, $identity] = $this->bind();
        $token = $actor->createToken('Synthetic channel reader', [self::ABILITY], now()->addHour());
        $headers = $this->withNative($identity, $token->plainTextToken);
        $channel = $this->channel('sms');
        $path = ['path' => ['channel' => (string) $channel->id]];

        $this->invoke(self::LIST, [], $headers)->assertForbidden();
        $this->grant($identity, self::LIST);
        $this->invoke(self::SHOW, $path, $headers)->assertForbidden();
        $this->invoke(self::CONTEXT, $path, $headers)->assertForbidden();
        $this->grant($identity, self::SHOW);
        $this->grant($identity, self::CONTEXT);
        $names = $this->catalogue($headers);
        foreach ([self::LIST, self::SHOW, self::CONTEXT] as $tool) {
            $this->assertContains($tool, $names);
            $this->assertNotContains($tool, $this->catalogue($identity));
        }
        $this->assertNotContains('nexum.org.notifications.channels.test.post', $names);
        $this->assertNotContains('nexum.org.notifications.channels.update.put', $names);
        $wrongScope = $actor->createToken('Wrong channel ability', ['notifications.channels.write'], now()->addHour());
        $this->invoke(self::LIST, [], $this->withNative($identity, $wrongScope->plainTextToken))->assertForbidden();
        $otherActor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $otherToken = $otherActor->createToken('Other channel reader', [self::ABILITY], now()->addHour());
        $this->invoke(self::LIST, [], $this->withNative($identity, $otherToken->plainTextToken))->assertForbidden();
        [$machine, $machineIdentity] = $this->bind('agent');
        $machineToken = $machine->createToken('Machine channel token', [self::ABILITY], now()->addHour());
        $this->grant($machineIdentity, self::LIST);
        $this->invoke(self::LIST, [], $this->withNative($machineIdentity, $machineToken->plainTextToken))->assertForbidden();

        $nativeList = $this->native(self::PATH, $token->plainTextToken)->assertOk()->json('data');
        $list = $this->invoke(self::LIST, [], $headers)->assertOk()->json('body.data');
        $this->assertSame(array_map($this->safeChannel(...), $nativeList), $list);
        $native = $this->native(self::PATH.'/'.$channel->id, $token->plainTextToken)->assertOk();
        $shown = $this->invoke(self::SHOW, $path, $headers)->assertOk()
            ->assertJsonPath('body.data.webhook_configured', true)->assertJsonPath('body.data.base_url_configured', true)
            ->assertJsonPath('body.data.last_test_recorded', true)->assertJsonMissingPath('body.data.secrets')
            ->assertJsonMissingPath('body.data.config.default_webhook_url')->assertJsonMissingPath('body.data.last_test_result')
            ->assertDontSee('fixture-synthetic-secret')->assertDontSee('fixture-private-provider-error');
        $this->assertSame($this->safeChannel($native->json('data')), $shown->json('body.data'));
        $this->assertSame($native->headers->get('ETag'), $shown->json('headers.ETag'));
        $this->assertNotNull($token->accessToken->fresh()->last_used_at);

        $actor->revokePermissionTo(self::PERMISSION);
        $this->invoke(self::SHOW, $path, $headers)->assertForbidden();
        $this->assertNotContains(self::CONTEXT, $this->catalogue($headers));
        $this->assertDatabaseCount('notification_api_commands', 0);
        $this->assertDatabaseCount('mcp_organization_operation_receipts', 0);
        Http::assertNothingSent();
    }

    public function test_channel_context_excludes_recipient_inventory_and_scoped_connections(): void
    {
        [$actor, $identity] = $this->bind();
        $token = $actor->createToken('Synthetic channel configuration reader', [self::ABILITY], now()->addHour())->plainTextToken;
        $headers = $this->withNative($identity, $token);
        $this->grant($identity, self::CONTEXT);
        $client = Client::factory()->create();
        $contact = Contact::create(['display_name' => 'Private synthetic SMS recipient', 'status' => 'active', 'type' => 'person']);
        $contact->relations()->create(['related_type' => $client->getMorphClass(), 'related_id' => $client->id, 'relation_type' => 'customer']);
        $contact->phones()->create(['phone' => '99999999', 'label' => 'work', 'is_primary' => true, 'sms_allowed' => true]);
        NotificationSmsTemplate::create(['key' => 'fixture-sms-template', 'name' => 'Fixture template', 'body' => 'Private fixture template body', 'is_active' => true]);
        $sms = $this->channel('sms');
        $talk = $this->channel('nextcloud_talk');
        $connection = NextcloudConnection::create(['name' => 'Private synthetic scoped connection', 'scope' => NextcloudConnection::SCOPE_CLIENT,
            'client_id' => $client->id, 'mode' => NextcloudConnection::MODE_SYNC, 'is_active' => true,
            'base_url' => 'https://nextcloud-fixture.invalid', 'service_password' => 'fixture-private-service-secret']);

        $nativeSms = $this->native(self::PATH.'/'.$sms->id.'/context', $token)->assertOk();
        $this->assertContains($contact->id, array_column($nativeSms->json('data.sms_contacts'), 'id'));
        $smsContext = $this->invoke(self::CONTEXT, ['path' => ['channel' => (string) $sms->id]], $headers)->assertOk()
            ->assertJsonMissingPath('body.data.sms_contacts')->assertDontSee($contact->display_name)->assertDontSee('Private fixture template body');
        $this->assertSame($this->safeChannel($nativeSms->json('data.channel')), $smsContext->json('body.data.channel'));
        $this->assertSame($nativeSms->json('data.sms_templates'), $smsContext->json('body.data.sms_templates'));
        $this->assertContains('fixture-sms-template', array_column($smsContext->json('body.data.sms_templates'), 'key'));
        $this->assertSame($nativeSms->headers->get('ETag'), $smsContext->json('headers.ETag'));

        $nativeTalk = $this->native(self::PATH.'/'.$talk->id.'/context', $token)->assertOk();
        $this->assertContains($connection->id, array_column($nativeTalk->json('data.nextcloud_connections'), 'id'));
        $talkContext = $this->invoke(self::CONTEXT, ['path' => ['channel' => (string) $talk->id]], $headers)->assertOk()
            ->assertJsonMissingPath('body.data.nextcloud_connections')->assertJsonMissingPath('body.data.talk_connections')
            ->assertDontSee($connection->name)->assertDontSee('fixture-private-service-secret');
        $this->assertSame($this->safeChannel($nativeTalk->json('data.channel')), $talkContext->json('body.data.channel'));
        $this->assertSame($nativeTalk->headers->get('ETag'), $talkContext->json('headers.ETag'));
        $this->assertDatabaseCount('notification_api_commands', 0);
        $this->assertDatabaseCount('mcp_organization_operation_receipts', 0);
        Http::assertNothingSent();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
    }

    private function channel(string $driver): NotificationChannel
    {
        $channel = NotificationChannel::factory()->create([
            'name' => 'fixture-'.$driver, 'driver' => $driver, 'is_enabled' => true,
            'config' => ['default_webhook_url' => 'https://webhook-fixture.invalid/private', 'base_url' => 'https://provider-fixture.invalid',
                'provider' => 'dry_run', 'sender_name' => 'Fixture sender'], 'last_test_result' => 'fixture-private-provider-error',
        ]);
        $channel->setSecret('api_token', 'fixture-synthetic-secret')->save();

        return $channel;
    }

    private function safeChannel(array $data): array
    {
        unset($data['api_token_configured']);

        return $data;
    }

    private function bind(string $kind = 'employee'): array
    {
        $id = (string) Str::uuid();
        $actor = User::factory()->create($kind === 'agent'
            ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE]);
        $actor->givePermissionTo(Permission::findOrCreate(self::PERMISSION, 'web'));
        $token = $actor->createToken('Synthetic MPC Notification credential', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);

        return [$actor, ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id]];
    }

    private function grant(array $identity, string $tool): void
    {
        $id = (string) Str::uuid();
        $principal = $identity['X-Nexum-Principal'];
        $actor = (int) $identity['X-Nexum-Expected-User'];
        $kind = $identity['X-Nexum-Expected-Kind'];
        $scope = ['organization_id' => config('agent-access.organization_id'), 'environment' => 'test'];
        DB::table('mcp_access_requests')->insert($scope + ['id' => $id, 'requester_id' => $principal, 'target_id' => $principal,
            'target_user_id' => $actor, 'target_kind' => $kind, 'scope' => 'organization', 'package' => 'native_organization',
            'target_tool' => $tool, 'tools' => json_encode([$tool], JSON_THROW_ON_ERROR), 'operation' => 'grant',
            'status' => 'applied', 'expires_at' => now()->addHour(), 'grant_expires_at' => now()->addHour()]);
        DB::table('mcp_organization_tool_grants')->insert($scope + ['principal_id' => $principal, 'user_id' => $actor, 'principal_kind' => $kind,
            'request_id' => $id, 'tool' => $tool, 'expires_at' => now()->addHour()]);
    }

    private function withNative(array $identity, string $token): array
    {
        return $identity + ['X-Nexum-Native-Bearer' => 'Bearer '.$token];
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

    private function invoke(string $tool, array $arguments, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $arguments],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
