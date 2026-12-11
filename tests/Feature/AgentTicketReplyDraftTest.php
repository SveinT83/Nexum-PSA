<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Clients\ClientUser;
use App\Models\Core\User;
use App\Modules\Email\Models\EmailAccount;
use App\Modules\Email\Models\EmailAccountUserGrant;
use App\Modules\Email\Models\EmailComposerDraft;
use App\Modules\Email\Models\EmailFolder;
use App\Modules\Email\Models\EmailMailboxPlacement;
use App\Modules\Email\Models\EmailMessage;
use App\Modules\Email\Models\EmailOutboundSubmission;
use App\Modules\Email\Models\EmailTicketConversationLink;
use App\Modules\Email\Services\EmailConversationProjector;
use App\Modules\Email\Services\EmailProviderDraftSyncService;
use App\Modules\Integration\Support\AgentTicketReplyDraft;
use App\Modules\Ticket\Actions\EnsureTicketDefaults;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketEmailOutboundCommunication;
use App\Modules\Ticket\Models\TicketEvent;
use App\Modules\WorkContext\Actions\ResolveWorkContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class AgentTicketReplyDraftTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    private Ticket $ticket;

    private EmailTicketConversationLink $relationship;

    private string $principal;

    private array $headers;

    private array $arguments;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake();
        Http::preventStrayRequests();
        $this->mock(EmailProviderDraftSyncService::class)->shouldNotReceive('sync');

        $rights = ['ticket.view', 'ticket.update', 'ticket.reply_customer', 'email.inbox_view', 'email.inbox_manage'];
        foreach ($rights as $right) {
            Permission::findOrCreate($right, 'web');
        }
        $this->employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $this->employee->assignRole(Role::findOrCreate('Tech', 'web'));
        $this->employee->givePermissionTo($rights);
        $client = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id, 'active' => true, 'email' => 'customer@example.test']);
        $defaults = app(EnsureTicketDefaults::class)->handle();
        $this->ticket = Ticket::query()->create([
            'ticket_key' => 'TD-2026-916771', 'queue_id' => $defaults['queue']->id, 'status_id' => $defaults['status']->id,
            'priority_id' => $defaults['priority']->id, 'client_id' => $client->id, 'site_id' => $site->id, 'contact_id' => $contact->id,
            'owner_id' => $this->employee->id, 'created_by' => $this->employee->id, 'updated_by' => $this->employee->id, 'channel' => 'email',
            'subject' => 'Synthetic Ticket', 'portal_visible_at' => now(), 'portal_visible_by' => $this->employee->id,
        ]);
        $this->ticket->forceFill(['work_context_id' => app(ResolveWorkContext::class)->fromClientId($client->id)->id])->save();
        $this->relationship = $this->createRelationship($contact);
        $this->principal = (string) Str::uuid();
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        $this->headers = $this->bind($this->employee, $this->principal, 'employee');
        $this->arguments = ['client_id' => $client->id, 'ticket_id' => $this->ticket->id, 'relationship_id' => $this->relationship->id,
            'mode' => 'reply', 'idempotency_key' => (string) Str::uuid()];
    }

    public function test_original_draft_and_receipt_are_reused_without_delivering_mail(): void
    {
        $this->grant($this->principal, $this->ticket->id);
        $this->assertContains(AgentTicketReplyDraft::TOOL, $this->catalogue($this->headers));
        $result = $this->invokeDraft()->assertOk()->assertJsonPath('data.state', 'draft')
            ->assertJsonPath('data.relationship_id', $this->relationship->id)->assertJsonPath('data.draft_scope', 'private')
            ->assertJsonMissingPath('data.links')->json('data');
        $draft = EmailComposerDraft::sole();
        $this->assertSame($draft->public_id, $result['draft_public_id']);
        $this->assertSame($this->employee->id, $draft->user_id);
        $this->assertSame(EmailComposerDraft::PROVIDER_DRAFT_LOCAL_ONLY, $draft->provider_draft_status);
        Auth::forgetGuards();
        $native = $this->postJson(route('api.v1.tickets.email-relationships.reply-draft', [$this->ticket, $this->relationship->id]),
            Arr::only($this->arguments, ['mode', 'idempotency_key']), ['Authorization' => $this->headers['X-Nexum-Native-Bearer']])->assertOk()->json('data');
        $this->assertSame($result, Arr::only($native, array_keys($result)));
        $this->invokeDraft()->assertOk()->assertJsonPath('data.id', $result['id']);
        $this->invokeDraft(['mode' => 'reply_all'])->assertConflict();
        $this->invokeDraft(['mode' => 'forward'])->assertUnprocessable();
        $this->assertSame(1, TicketEmailOutboundCommunication::count());
        $this->assertSame(1, TicketEvent::where('type', 'api_email_draft_prepared')->count());
        $this->assertSame(1, EmailComposerDraft::count());
        $this->assertSame(0, EmailOutboundSubmission::count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_own_token_current_rights_and_exact_ticket_grant_are_required_even_for_replay(): void
    {
        $this->grant($this->principal, 0);
        $this->assertNotContains(AgentTicketReplyDraft::TOOL, $this->catalogue($this->headers));
        $this->invokeDraft()->assertForbidden();
        $this->grant($this->principal, $this->ticket->id);
        $withoutNative = Arr::except($this->headers, ['X-Nexum-Native-Bearer']);
        $this->assertNotContains(AgentTicketReplyDraft::TOOL, $this->catalogue($withoutNative));
        $this->invokeDraft(headers: $withoutNative)->assertForbidden();
        $wrongSubject = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $this->invokeDraft(headers: ['X-Nexum-Native-Bearer' => $this->nativeBearer($wrongSubject)] + $this->headers)->assertForbidden();
        $partial = $this->employee->createToken('partial original fixture', ['tickets.email-drafts.create']);
        $this->invokeDraft(headers: ['X-Nexum-Native-Bearer' => 'Bearer '.$partial->plainTextToken] + $this->headers)->assertForbidden();

        $otherPrincipal = (string) Str::uuid();
        $machine = User::factory()->create(['status' => User::STATUS_DISABLED, 'is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$otherPrincipal]);
        $machine->givePermissionTo(['ticket.view', 'ticket.reply_customer']);
        $machineHeaders = $this->bind($machine, $otherPrincipal, 'agent');
        $this->grant($otherPrincipal, $this->ticket->id);
        $this->assertNotContains(AgentTicketReplyDraft::TOOL, $this->catalogue($machineHeaders));
        $this->invokeDraft(headers: $machineHeaders)->assertForbidden();

        $this->invokeDraft()->assertOk();
        $mailGrant = EmailAccountUserGrant::query()->where('email_account_id', $this->relationship->account_id)->sole();
        $mailGrant->update(['can_send' => false]);
        $this->invokeDraft()->assertForbidden();
        $mailGrant->update(['can_send' => true]);
        $this->employee->revokePermissionTo('ticket.view');
        $this->assertNotContains(AgentTicketReplyDraft::TOOL, $this->catalogue($this->headers));
        $this->invokeDraft()->assertForbidden();
        $this->employee->givePermissionTo('ticket.view');
        DB::table('mcp_tool_grants')->where('principal_id', $this->principal)->where('object_id', $this->ticket->id)->delete();
        $this->invokeDraft()->assertForbidden();
        $this->assertSame(1, EmailComposerDraft::count());
        Http::assertNothingSent();
    }

    public function test_foreign_and_shared_relationships_and_transferred_tickets_are_denied(): void
    {
        $this->grant($this->principal, $this->ticket->id);
        $otherClient = Client::factory()->create();
        $otherTicket = app(StoreTicket::class)->handle(['subject' => 'Another customer', 'client_id' => $otherClient->id], $this->employee);
        $this->invokeDraft(['client_id' => $otherClient->id])->assertForbidden();
        $this->grant($this->principal, $otherTicket->id, $otherClient->id);
        $this->invokeDraft(['client_id' => $otherClient->id, 'ticket_id' => $otherTicket->id])->assertNotFound();
        $foreign = $this->relationship->replicate();
        $foreign->ticket_id = $otherTicket->id;
        $foreign->save();
        $this->invokeDraft(['relationship_id' => $foreign->id])->assertNotFound();
        $this->invokeDraft()->assertNotFound();
        $foreign->delete();
        $this->ticket->update(['metadata' => ['transfer_message_cutoff' => 0]]);
        $this->invokeDraft()->assertForbidden();
        $this->assertSame(0, EmailComposerDraft::count());
        $this->assertSame(0, EmailOutboundSubmission::count());
        Http::assertNothingSent();
    }

    private function createRelationship(ClientUser $contact): EmailTicketConversationLink
    {
        $secret = Crypt::encryptString('synthetic-mail-fixture');
        $account = EmailAccount::query()->create([
            'address' => 'support@example.test', 'from_name' => 'Synthetic Mail', 'account_kind' => EmailAccount::KIND_SHARED, 'is_active' => true,
            'imap_host' => '8.8.8.8', 'imap_port' => 993, 'imap_encryption' => 'ssl', 'imap_username' => 'support@example.test',
            'imap_secret' => $secret, 'imap_auth_type' => 'password',
            'smtp_host' => '1.1.1.1', 'smtp_port' => 587, 'smtp_encryption' => 'tls', 'smtp_username' => 'support@example.test',
            'smtp_secret' => $secret, 'smtp_auth_type' => 'password',
        ]);
        EmailAccountUserGrant::query()->create(['email_account_id' => $account->id, 'user_id' => $this->employee->id,
            'can_view' => true, 'can_organize' => true, 'can_send' => true, 'granted_at' => now()]);
        $folder = EmailFolder::query()->create(['account_id' => $account->id, 'path' => 'INBOX', 'name' => 'INBOX',
            'role' => EmailFolder::ROLE_INBOX, 'is_selectable' => true, 'sync_enabled' => true, 'uid_validity' => 77]);
        $message = EmailMessage::query()->create(['account_id' => $account->id, 'mailbox' => 'INBOX', 'imap_uid' => 593,
            'message_id' => '<synthetic-source@example.test>', 'subject' => 'Synthetic thread', 'from_name' => $contact->name,
            'from_email' => $contact->email, 'to_json' => [['email' => $account->address]], 'received_at' => now(), 'state' => 'untriaged']);
        $placement = EmailMailboxPlacement::query()->create(['account_id' => $account->id, 'email_message_id' => $message->id,
            'email_folder_id' => $folder->id, 'folder_path' => 'INBOX', 'imap_uid_validity' => 77, 'imap_uid' => 593,
            'provider_seen' => false, 'local_state' => EmailMailboxPlacement::LOCAL_ACTIVE]);
        $conversation = app(EmailConversationProjector::class)->assignPlacement($placement);

        return EmailTicketConversationLink::query()->create(['ticket_id' => $this->ticket->id, 'account_id' => $account->id,
            'email_message_id' => $message->id, 'email_mailbox_placement_id' => $placement->id, 'email_conversation_id' => $conversation->id,
            'linked_by' => $this->employee->id, 'conversation_key' => $conversation->conversation_key,
            'relationship_role' => EmailTicketConversationLink::ROLE_PRIMARY, 'audience' => EmailTicketConversationLink::AUDIENCE_CUSTOMER,
            'status' => EmailTicketConversationLink::STATUS_ACTIVE, 'linked_at' => now()]);
    }

    private function bind(User $actor, string $principal, string $kind): array
    {
        $token = $actor->createToken('MCP fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'kind' => $kind, 'organization_id' => config('agent-access.organization_id'),
            'environment' => 'test', 'user_id' => $actor->id, 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Native-Bearer' => $this->nativeBearer($actor),
            'X-Nexum-Expected-User' => (string) $actor->id, 'X-Nexum-Principal' => $principal, 'X-Nexum-Expected-Kind' => $kind,
            'X-Correlation-ID' => (string) Str::uuid()];
    }

    private function nativeBearer(User $actor): string
    {
        return 'Bearer '.$actor->createToken('native Mail fixture', ['tickets.email-drafts.create', 'email.drafts.write'])->plainTextToken;
    }

    private function grant(string $principal, int $ticketId, ?int $clientId = null): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $clientId ?? $this->ticket->client_id,
            'object_id' => $ticketId, 'tool' => AgentTicketReplyDraft::TOOL]);
    }

    private function invokeDraft(array $changes = [], ?array $headers = null): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.AgentTicketReplyDraft::TOOL,
            ['arguments' => array_replace($this->arguments, $changes)], $headers ?? $this->headers);
    }

    private function catalogue(array $headers): array
    {
        Auth::forgetGuards();

        return array_column($this->getJson('/api/v1/agent-access/catalogue', $headers)->assertOk()->json('tools'), 'name');
    }
}
