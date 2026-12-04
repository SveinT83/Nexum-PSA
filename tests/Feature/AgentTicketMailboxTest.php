<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Email\Models\EmailAccount;
use App\Modules\Email\Models\EmailAccountUserGrant;
use App\Modules\Email\Models\EmailConversation;
use App\Modules\Email\Models\EmailFolder;
use App\Modules\Email\Models\EmailMailboxPlacement;
use App\Modules\Email\Models\EmailMessage;
use App\Modules\Integration\Support\AgentTicketMailbox;
use App\Modules\Ticket\Actions\StoreTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentTicketMailboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_mail_membership_and_ticket_ownership_apply_to_each_message_in_a_thread(): void
    {
        $org = (string) Str::uuid();
        config(['agent-access.organization_id' => $org, 'agent-access.environment' => 'test']);
        $actor = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $principal = (string) Str::uuid();
        foreach (['ticket.view', 'email.inbox_view'] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $token = $actor->createToken('employee mail test', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'kind' => 'employee', 'user_id' => $actor->id, 'organization_id' => $org,
            'environment' => 'test', 'personal_access_token_id' => $token->accessToken->id, 'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-User' => (string) $actor->id, 'X-Correlation-ID' => (string) Str::uuid()];
        $client = Client::factory()->create();
        $ticket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Shared inbox support'], $actor);
        $other = app(StoreTicket::class)->handle(['client_id' => Client::factory()->create()->id, 'subject' => 'Separate customer'], $actor);
        $scope = ['client_id' => $client->id, 'ticket_id' => $ticket->id];
        $invoke = fn ($name, $args = []) => $this->postJson('/api/v1/agent-access/tools/nexum.mail.'.$name, ['arguments' => $scope + $args], $headers);
        $account = EmailAccount::create(['address' => 'shared@example.test', 'account_kind' => EmailAccount::KIND_SHARED, 'is_active' => true,
            'imap_host' => 'mail.example.test', 'imap_port' => 993, 'imap_encryption' => 'ssl', 'imap_username' => 'fixture', 'imap_secret' => Str::random(),
            'smtp_host' => 'mail.example.test', 'smtp_port' => 587, 'smtp_encryption' => 'tls', 'smtp_username' => 'fixture', 'smtp_secret' => Str::random()]);
        $folder = EmailFolder::create(['account_id' => $account->id, 'path' => 'INBOX', 'name' => 'INBOX', 'role' => EmailFolder::ROLE_INBOX]);
        $thread = EmailConversation::create(['account_id' => $account->id, 'conversation_key' => 'fixture', 'status' => EmailConversation::STATUS_ACTIVE]);
        $place = function ($ticket, int $uid) use ($account, $folder, $thread) {
            $message = EmailMessage::create(['account_id' => $account->id, 'mailbox' => 'INBOX', 'imap_uid_validity' => 1, 'imap_uid' => $uid,
                'message_id' => "<fixture-{$uid}@example.test>", 'subject' => $ticket->subject, 'from_email' => 'sender@example.test',
                'received_at' => now(), 'state' => 'linked', 'ticket_id' => $ticket->id, 'body_text' => 'Fixture '.$uid]);
            return EmailMailboxPlacement::create(['account_id' => $account->id, 'email_folder_id' => $folder->id, 'email_message_id' => $message->id,
                'email_conversation_id' => $thread->id, 'provider' => 'imap', 'folder_path' => 'INBOX', 'imap_uid_validity' => 1, 'imap_uid' => $uid,
                'local_state' => EmailMailboxPlacement::LOCAL_ACTIVE, 'sync_status' => EmailMailboxPlacement::SYNC_SYNCED]);
        };
        $allowed = $place($ticket, 1);
        $foreign = $place($other, 2);
        $hidden = $place($ticket, 3);
        $hidden->update(['local_state' => EmailMailboxPlacement::LOCAL_HIDDEN]);
        $invoke('ticket_placements')->assertForbidden();
        foreach (array_keys(AgentTicketMailbox::definitions()) as $tool) {
            DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client->id, 'object_id' => $ticket->id, 'tool' => $tool]);
        }
        $invoke('placement', ['placement_id' => $allowed->id])->assertNotFound();
        $grant = EmailAccountUserGrant::create(['email_account_id' => $account->id, 'user_id' => $actor->id,
            'can_view' => true, 'can_organize' => false, 'can_send' => false, 'granted_by' => $actor->id, 'granted_at' => now()]);
        $invoke('ticket_placements')->assertOk()->assertJsonCount(1, 'items')->assertJsonMissingPath('items.0.message');
        $invoke('placement', ['placement_id' => $allowed->id])->assertOk()->assertJsonPath('message.body_text', 'Fixture 1');
        $invoke('placement', ['placement_id' => $foreign->id])->assertNotFound();
        $invoke('placement', ['placement_id' => $hidden->id])->assertNotFound();
        $invoke('ticket_conversation', ['conversation_id' => $thread->id])->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $allowed->id)->assertJsonPath('next_after', null);
        $invoke('placement_thread', ['placement_id' => $allowed->id])->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $allowed->id);
        $grant->delete();
        $invoke('placement', ['placement_id' => $allowed->id])->assertNotFound();
        $ticket->update(['metadata' => ['transfer_message_cutoff' => 1]]);
        $invoke('ticket_placements')->assertForbidden();
    }
}
