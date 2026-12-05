<?php

namespace Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Integration\Support\AgentSalesQuotePdf;
use App\Modules\Sales\Actions\EnsureSalesQuoteDraft;
use App\Modules\Sales\Actions\SalesOpportunityWorkflow;
use App\Modules\Sales\Actions\StoreSalesOpportunity;
use App\Modules\Sales\Queries\SalesQuotePdf;
use App\Modules\Sales\Support\TicketQuotePdfEvidence;
use App\Modules\Ticket\Actions\StoreTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AgentSalesQuotePdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_mcp_reads_exact_local_bytes_with_current_sales_and_ticket_authority(): void
    {
        config(['agent-access.organization_id' => (string) Str::uuid(), 'agent-access.environment' => 'test']);
        Storage::fake('local');
        $this->mock(SalesQuotePdf::class)->shouldNotReceive('handle');
        $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        foreach (['sales.view', 'ticket.view'] as $permission) {
            $employee->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $principal = (string) Str::uuid();
        $token = $employee->createToken('Direct PDF fixture', ['nexum.mcp.use'], now()->addHour());
        DB::table('mcp_principals')->insert(['id' => $principal, 'user_id' => $employee->id, 'kind' => 'employee', 'environment' => 'test',
            'organization_id' => config('agent-access.organization_id'), 'personal_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addHour()]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Nexum-Principal' => $principal,
            'X-Nexum-Expected-Kind' => 'employee', 'X-Nexum-Expected-User' => (string) $employee->id];

        $client = Client::factory()->create();
        $ticket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'PDF fixture'], $employee);
        $opportunity = app(StoreSalesOpportunity::class)->handle(['client_id' => $client->id, 'title' => 'PDF fixture'], $employee);
        $version = app(EnsureSalesQuoteDraft::class)->handle($opportunity, $employee);
        $ticket->salesContext()->create(['opportunity_id' => $opportunity->id, 'quote_id' => $version->quote_id, 'created_by' => $employee->id]);

        $content = '%PDF-1.7'.str_repeat('0', 512 * 1024)."\n%%EOF";
        $sha = hash('sha256', $content);
        $path = 'sales/quote-snapshots/'.$version->quote->quote_key.'/v1-'.$sha.'.pdf';
        Storage::disk('local')->put($path, $content);
        $version->forceFill(['status' => 'sent', 'pdf_snapshot_disk' => 'local', 'pdf_snapshot_path' => $path, 'pdf_snapshot_sha256' => $sha])->save();
        $evidence = $ticket->events()->create(['actor_id' => $employee->id, 'type' => 'sales_quote_sent', 'message' => 'Fixture archive',
            'after' => ['quote_version_id' => $version->id, 'pdf_sha256' => $sha]]);

        $args = ['client_id' => $client->id, 'opportunity_id' => $opportunity->id, 'version_id' => $version->id];
        $this->invokePdf($args, $headers)->assertForbidden();
        $this->grant($principal, $client->id, AgentSalesQuotePdf::TOOL, $opportunity->id);
        $this->invokePdf($args, $headers)->assertForbidden();
        $this->grant($principal, $client->id, 'nexum.tickets.get', $ticket->id);
        $this->invokePdf($args, $headers)->assertNotFound();
        $evidence->forceFill(['after' => $evidence->after + [TicketQuotePdfEvidence::ARCHIVE_CUSTOMER => $client->id]])->save();

        $first = $this->invokePdf($args, $headers)->assertOk()->assertJsonPath('sha256', $sha)->assertJsonPath('mime_type', 'application/pdf')
            ->assertJsonPath('filename', $version->quote->quote_key.'-v1.pdf')->assertJsonPath('next_offset', 512 * 1024)->json();
        $next = $this->invokePdf($args + ['offset' => $first['next_offset']], $headers)->assertOk()->assertJsonPath('next_offset', null)->json();
        $this->assertSame($content, base64_decode($first['content_base64'], true).base64_decode($next['content_base64'], true));
        $this->invokePdf($args + ['offset' => strlen($content) + 1], $headers)->assertUnprocessable();

        Storage::disk('local')->put($path, $content.' tampered');
        $this->invokePdf($args, $headers)->assertConflict();
        Storage::disk('local')->put($path, $content);
        $version->forceFill(['pdf_snapshot_disk' => 's3'])->save();
        $this->invokePdf($args, $headers)->assertNotFound();
        $version->forceFill(['pdf_snapshot_disk' => 'local', 'pdf_snapshot_path' => 'unexpected.pdf'])->save();
        $this->invokePdf($args, $headers)->assertNotFound();
        $version->forceFill(['pdf_snapshot_path' => $path])->save();

        $foreign = Client::factory()->create();
        $this->changeOpportunityCustomer($opportunity->id, $foreign->id, $employee);
        $this->invokePdf($args, $headers)->assertNotFound();
        $ticket->forceFill(['client_id' => $foreign->id])->save();
        $this->grant($principal, $foreign->id, AgentSalesQuotePdf::TOOL, $opportunity->id);
        $this->grant($principal, $foreign->id, 'nexum.tickets.get', $ticket->id);
        $foreignArgs = array_replace($args, ['client_id' => $foreign->id]);
        $this->invokePdf($foreignArgs, $headers)->assertNotFound();
        $ticket->forceFill(['metadata' => ['transfer_message_cutoff' => 0]])->save();
        $this->invokePdf($foreignArgs, $headers)->assertForbidden();
    }

    public function test_native_customer_changes_invalidate_draft_proof_even_after_a_move_back(): void
    {
        $employee = User::factory()->create();
        $client = Client::factory()->create();
        $other = Client::factory()->create();
        $ticket = app(StoreTicket::class)->handle(['client_id' => $client->id, 'subject' => 'Draft fixture'], $employee);
        $opportunity = app(StoreSalesOpportunity::class)->handle(['client_id' => $client->id, 'title' => 'Draft fixture'], $employee);
        $version = app(EnsureSalesQuoteDraft::class)->handle($opportunity, $employee);
        $this->assertNull(TicketQuotePdfEvidence::archiveCustomer($ticket, $opportunity, $version));
        TicketQuotePdfEvidence::recordDraft($ticket, $opportunity, $version, $version);
        $this->assertNull(TicketQuotePdfEvidence::archiveCustomer($ticket, $opportunity, $version));

        TicketQuotePdfEvidence::recordDraft($ticket, $opportunity, $version, null);
        $this->assertSame($client->id, TicketQuotePdfEvidence::archiveCustomer($ticket, $opportunity, $version));
        $version->forceFill(['pdf_snapshot_sha256' => str_repeat('b', 64)])->save();
        $this->assertNull(TicketQuotePdfEvidence::archiveCustomer($ticket, $opportunity, $version));
        $version->forceFill(['pdf_snapshot_sha256' => null])->save();

        $this->changeOpportunityCustomer($opportunity->id, $other->id, $employee);
        $this->assertNull(TicketQuotePdfEvidence::archiveCustomer($ticket, $opportunity->refresh(), $version));
        $this->changeOpportunityCustomer($opportunity->id, $client->id, $employee);
        $this->assertNull(TicketQuotePdfEvidence::archiveCustomer($ticket, $opportunity->refresh(), $version));
    }

    private function changeOpportunityCustomer(int $id, int $client, User $employee): void
    {
        $request = Request::create('/', 'PATCH', ['client_id' => $client]);
        $request->setUserResolver(static fn () => $employee);
        app(SalesOpportunityWorkflow::class)->update($request, \App\Modules\Sales\Models\SalesOpportunity::query()->findOrFail($id));
    }

    private function grant(string $principal, int $client, string $tool, int $scope): void
    {
        DB::table('mcp_tool_grants')->insert(['principal_id' => $principal, 'client_id' => $client, 'tool' => $tool, 'object_id' => $scope]);
    }

    private function invokePdf(array $args, array $headers): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/agent-access/tools/'.AgentSalesQuotePdf::TOOL, ['arguments' => $args],
            $headers + ['X-Correlation-ID' => (string) Str::uuid()]);
    }
}
