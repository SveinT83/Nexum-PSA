<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Clients\ClientUser;
use App\Models\Core\User;
use App\Modules\Contact\Models\Contact;
use App\Modules\Email\Models\EmailAccount;
use App\Modules\Email\Models\EmailAccountUserGrant;
use App\Modules\Email\Models\EmailLog;
use App\Modules\Email\Models\EmailTemplate;
use App\Modules\Integration\Support\AgentMarketingRecords as Tools;
use App\Modules\Marketing\Models\MarketingCampaign;
use App\Modules\Marketing\Models\MarketingCampaignEmail;
use App\Modules\Marketing\Models\MarketingCampaignEvent;
use App\Modules\Marketing\Models\MarketingCampaignRecipient;
use App\Modules\Marketing\Models\MarketingList;
use App\Modules\Marketing\Models\MarketingListMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentMarketingRecordsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        Http::preventStrayRequests();
    }

    public function test_list_projection_requires_exact_native_access_and_a_current_customer_relationship(): void
    {
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        $employee = $this->bind();
        $agent = $this->bind('agent');
        $list = $this->list();
        $otherList = $this->list();

        $foreign = $this->member($list, $other, $this->clientUser($other));
        $this->member($list, $client, $this->clientUser($other));
        $bridge = $this->clientUser($client);
        $verified = $this->member($list, $client, $bridge);
        $contact = Contact::create(['type' => 'person', 'status' => 'active', 'display_name' => 'Canonical fixture']);
        $relation = $contact->relations()->create(['related_type' => $client->getMorphClass(), 'related_id' => $client->id,
            'relation_type' => 'customer', 'starts_at' => now()->subDay()]);
        $canonical = $this->member($list, $client, null, ['contact_id' => $contact->id]);
        $this->member($otherList, $client, $bridge);
        $args = ['client_id' => $client->id, 'marketing_list_id' => $list->id];
        $this->grant($employee, $client, Tools::MEMBERS, 0);
        $this->grant($agent, $client, Tools::MEMBERS, $list->id);
        $this->invokeTool(Tools::MEMBERS, $args, $employee)->assertForbidden();
        $this->invokeTool(Tools::MEMBERS, $args, $agent)->assertForbidden();
        foreach ([Tools::LIST_DETAIL, Tools::MEMBERS, Tools::MEMBER] as $tool) {
            $this->grant($employee, $client, $tool, $list->id);
        }

        $this->invokeTool(Tools::LIST_DETAIL, $args, $employee)->assertOk()->assertExactJson([
            'data' => ['id' => $list->id, 'member_count' => 2],
        ]);
        $this->invokeTool(Tools::MEMBERS, $args + ['limit' => 1], $employee)->assertOk()->assertExactJson([
            'items' => [['id' => $verified->id, 'status' => 'eligible']], 'next_after' => $verified->id,
        ]);
        $this->invokeTool(Tools::MEMBERS, $args + ['after' => $verified->id], $employee)->assertOk()->assertJsonPath('items.0.id', $canonical->id);
        $this->invokeTool(Tools::MEMBER, $args + ['member_id' => $verified->id], $employee)->assertOk()
            ->assertExactJson(['data' => ['id' => $verified->id, 'status' => 'eligible']]);
        $this->invokeTool(Tools::MEMBER, $args + ['member_id' => $foreign->id], $employee)->assertNotFound();
        $this->invokeTool(Tools::MEMBERS, array_replace($args, ['client_id' => $other->id]), $employee)->assertForbidden();

        $relation->update(['ends_at' => now()->subMinute()]);
        $bridge->update(['active' => false]);
        $this->invokeTool(Tools::MEMBERS, $args, $employee)->assertNotFound();
        User::findOrFail($employee['X-Nexum-Expected-User'])->revokePermissionTo('marketing.view');
        $this->invokeTool(Tools::MEMBERS, $args, $employee)->assertForbidden();
    }

    public function test_campaign_delivery_and_event_projections_require_matching_historical_sender_evidence(): void
    {
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        $employee = $this->bind();
        $actorId = $employee['X-Nexum-Expected-User'];
        $list = $this->list();
        $sender = $this->sender();
        $otherSender = $this->sender();
        $campaign = MarketingCampaign::create(['name' => 'Unprojected campaign', 'marketing_list_id' => $list->id,
            'email_account_id' => $sender->id, 'status' => 'active']);
        $template = EmailTemplate::create(['key' => 'agent-marketing-fixture', 'scope' => 'marketing', 'name' => 'Private subject',
            'subject' => 'Private subject', 'body_html' => '<p>Private body</p>']);
        $step = $campaign->emails()->create(['email_template_id' => $template->id, 'sequence_order' => 1]);
        $otherStep = $campaign->emails()->create(['email_template_id' => $template->id, 'sequence_order' => 2]);

        $foreign = $this->recipient($step, $this->member($list, $other, $this->clientUser($other)), true);
        $this->sendEvidence($foreign, $sender);
        $pending = $this->recipient($step, $this->member($list, $client, $this->clientUser($client)));
        $sent = $this->recipient($step, $this->member($list, $client, $this->clientUser($client)), true);
        $this->sendEvidence($sent, $sender, ['marketing_campaign_email_id' => $otherStep->id]);
        $this->sendEvidence($sent, $sender);
        $previousSender = $this->recipient($step, $this->member($list, $client, $this->clientUser($client)), true);
        $this->sendEvidence($previousSender, $otherSender);
        $noEvidence = $this->recipient($step, $this->member($list, $client, $this->clientUser($client)), true);
        $this->sendEvidence($noEvidence, $sender, ['marketing_campaign_recipient_id' => $sent->id]);
        $unrelatedMember = $this->member($this->list(), $client, $this->clientUser($client));
        $this->recipient($step, $unrelatedMember);

        $event = $this->event($sent);
        $this->event($previousSender);
        $this->event($foreign, ['client_id' => $client->id]);
        $this->event($sent, ['marketing_campaign_email_id' => $otherStep->id]);
        $this->event($pending);
        $this->event($noEvidence);

        $args = ['client_id' => $client->id, 'marketing_campaign_id' => $campaign->id];
        $senderGrant = EmailAccountUserGrant::create(['user_id' => $actorId, 'email_account_id' => $sender->id, 'can_view' => true]);
        $this->invokeTool(Tools::CAMPAIGN, $args, $employee)->assertForbidden();
        foreach ([Tools::CAMPAIGN, Tools::RECIPIENTS, Tools::RECIPIENT, Tools::EVENTS] as $tool) {
            $this->grant($employee, $client, $tool, $campaign->id);
        }

        $this->invokeTool(Tools::CAMPAIGN, $args, $employee)->assertOk()->assertExactJson([
            'data' => ['id' => $campaign->id, 'status' => 'active', 'recipient_count' => 2, 'event_count' => 1],
        ]);
        $this->invokeTool(Tools::RECIPIENTS, $args + ['limit' => 1], $employee)->assertOk()
            ->assertJsonPath('items.0.id', $pending->id)->assertJsonPath('next_after', $pending->id)
            ->assertJsonMissingPath('items.0.email')->assertJsonMissingPath('items.0.tracking_token');
        $this->invokeTool(Tools::RECIPIENTS, $args + ['after' => $pending->id], $employee)->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $sent->id);
        $this->invokeTool(Tools::RECIPIENT, $args + ['recipient_id' => $sent->id], $employee)->assertOk()
            ->assertJsonPath('data.status', 'sent')->assertJsonMissingPath('data.rfc_message_id');
        $this->invokeTool(Tools::RECIPIENT, $args + ['recipient_id' => $noEvidence->id], $employee)->assertNotFound();
        $this->invokeTool(Tools::EVENTS, $args + ['recipient_id' => $sent->id], $employee)->assertOk()->assertExactJson([
            'items' => [['id' => $event->id, 'recipient_id' => $sent->id, 'type' => 'click',
                'occurred_at' => $event->occurred_at->toISOString()]], 'next_after' => null,
        ]);
        $this->invokeTool(Tools::EVENTS, $args + ['recipient_id' => $foreign->id], $employee)->assertOk()->assertJsonCount(0, 'items');

        $senderGrant->delete();
        $this->invokeTool(Tools::EVENTS, $args, $employee)->assertNotFound();
        EmailAccountUserGrant::create(['user_id' => $actorId, 'email_account_id' => $otherSender->id, 'can_view' => true]);
        $campaign->update(['email_account_id' => $otherSender->id]);
        $this->invokeTool(Tools::RECIPIENT, $args + ['recipient_id' => $sent->id], $employee)->assertNotFound();
        $this->invokeTool(Tools::RECIPIENT, $args + ['recipient_id' => $previousSender->id], $employee)->assertOk();
        $campaign->update(['email_account_id' => null]);
        $this->invokeTool(Tools::EVENTS, $args, $employee)->assertNotFound();
    }

    private function clientUser(Client $client): ClientUser
    {
        $site = ClientSite::factory()->create(['client_id' => $client->id, 'name' => 'Fixture '.Str::uuid()]);

        return ClientUser::factory()->create(['client_site_id' => $site->id]);
    }

    private function list(): MarketingList
    {
        return MarketingList::create(['name' => 'Unprojected list', 'status' => 'active', 'audience_type' => 'manual_contacts']);
    }

    private function member(MarketingList $list, Client $client, ?ClientUser $user, array $extra = []): MarketingListMember
    {
        return $list->members()->create($extra + ['client_id' => $client->id, 'client_user_id' => $user?->id,
            'source_type' => $user ? 'client_user' : 'manual_contact', 'source_id' => $user?->id ?? $extra['contact_id'],
            'email' => $user?->email ?? Str::uuid().'@example.test', 'status' => 'eligible',
            'metadata' => ['private' => 'fixture']]);
    }

    private function sender(): EmailAccount
    {
        return EmailAccount::create(['address' => Str::uuid().'@example.test', 'account_kind' => EmailAccount::KIND_SHARED,
            'is_active' => true, 'purpose' => 'marketing']);
    }

    private function recipient(MarketingCampaignEmail $step, MarketingListMember $member, bool $sent = false): MarketingCampaignRecipient
    {
        return $step->recipients()->create(['marketing_campaign_id' => $step->marketing_campaign_id, 'marketing_list_member_id' => $member->id,
            'client_id' => $member->client_id, 'client_user_id' => $member->client_user_id,
            'email' => $member->email, 'tracking_token' => (string) Str::uuid(), 'status' => $sent ? 'sent' : 'pending',
            'due_at' => now()->subDay(), 'sent_at' => $sent ? now()->subHour() : null,
            'attempts' => $sent ? 1 : 0, 'rfc_message_id' => $sent ? Str::uuid().'@example.test' : null]);
    }

    private function sendEvidence(MarketingCampaignRecipient $recipient, EmailAccount $account, array $extra = []): void
    {
        EmailLog::create(['account_id' => $account->id, 'direction' => 'outbound', 'rfc_message_id' => $recipient->rfc_message_id,
            'scope' => 'marketing', 'level' => 'info', 'code' => 'MARKETING_EMAIL_SENT', 'message' => 'Fixture send',
            'context_json' => $extra + ['marketing_campaign_id' => $recipient->marketing_campaign_id,
                'marketing_campaign_email_id' => $recipient->marketing_campaign_email_id, 'marketing_campaign_recipient_id' => $recipient->id]]);
    }

    private function event(MarketingCampaignRecipient $recipient, array $extra = []): MarketingCampaignEvent
    {
        return MarketingCampaignEvent::create($extra + ['marketing_campaign_id' => $recipient->marketing_campaign_id,
            'marketing_campaign_email_id' => $recipient->marketing_campaign_email_id, 'marketing_campaign_recipient_id' => $recipient->id,
            'client_id' => $recipient->client_id, 'type' => 'click', 'occurred_at' => now()->subMinute(),
            'url' => 'https://example.test/private?token=fixture', 'metadata' => ['ip' => '192.0.2.1']]);
    }

    private function bind(string $kind = 'employee'): array
    {
        $id = (string) Str::uuid();
        $actor = User::factory()->create($kind === 'agent'
            ? ['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id]
            : ['status' => User::STATUS_ACTIVE]);
        foreach (['marketing.view', 'email.inbox_view'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('Marketing fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => $kind, 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $id,
            'X-Nexum-Expected-Kind' => $kind, 'X-Nexum-Expected-User' => (string) $actor->id];
    }

    private function grant(array $auth, Client $client, string $tool, int $id): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $auth['X-Nexum-Principal'], 'client_id' => $client->id,
            'tool' => $tool, 'object_id' => $id]);
    }

    private function invokeTool(string $tool, array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.$tool, ['arguments' => $args],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
