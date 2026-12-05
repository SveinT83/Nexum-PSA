<?php

namespace App\Modules\Ticket\Tests\Feature;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Clients\ClientUser;
use App\Models\Core\User;
use App\Models\Knowledge\Article;
use App\Models\Settings\CommonSetting;
use App\Models\Tech\Work\Assets\Asset;
use App\Modules\Commercial\Models\Contracts\ContractItem;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Models\Sla\Sla;
use App\Modules\Commercial\Models\TimeRate;
use App\Modules\Contact\Models\Contact;
use App\Modules\Documentation\Models\Vendor;
use App\Modules\Email\Models\EmailAccount;
use App\Modules\Email\Models\EmailConversationTicketSuppression;
use App\Modules\Email\Models\EmailFolder;
use App\Modules\Email\Models\EmailLog;
use App\Modules\Email\Models\EmailMailboxPlacement;
use App\Modules\Email\Models\EmailMessage;
use App\Modules\Email\Models\EmailRule;
use App\Modules\Email\Models\EmailTemplate;
use App\Modules\Email\Services\SmtpAccountMailer;
use App\Modules\Relationship\Models\NexumRelationship;
use App\Modules\Relationship\Models\NexumSyncLink;
use App\Modules\Relationship\Support\RelationshipCapability;
use App\Modules\Relationship\Support\RelationshipDirection;
use App\Modules\Relationship\Support\RelationshipHealthStatus;
use App\Modules\Relationship\Support\RelationshipStatus;
use App\Modules\Relationship\Support\RelationshipType;
use App\Modules\Sales\Models\SalesOpportunity;
use App\Modules\Sales\Models\SalesQuote;
use App\Modules\Sales\Models\SalesQuoteLine;
use App\Modules\Sales\Models\SalesQuoteVersion;
use App\Modules\Signal\Actions\RecordSignal;
use App\Modules\Signal\Models\Signal;
use App\Modules\Signal\Models\SignalRule;
use App\Modules\Storage\Models\Item as StorageItem;
use App\Modules\Storage\Models\PurchaseOrder;
use App\Modules\Storage\Models\PurchaseOrderLine;
use App\Modules\Storage\Models\Reservation as StorageReservation;
use App\Modules\Storage\Models\Warehouse as StorageWarehouse;
use App\Modules\Storage\Support\StorageWorkflowFacts;
use App\Modules\Task\Actions\StoreTask;
use App\Modules\Task\Models\TaskStatus;
use App\Modules\Taxonomy\Models\Category;
use App\Modules\Taxonomy\Models\Tag;
use App\Modules\Ticket\Actions\AddTicketMessage;
use App\Modules\Ticket\Actions\EnsureTicketDefaults;
use App\Modules\Ticket\Actions\StoreTicket;
use App\Modules\Ticket\Controllers\Admin\TicketSettingsController;
use App\Modules\Ticket\Controllers\Tech\TicketController;
use App\Modules\Ticket\Controllers\Tech\TicketSlaReportController;
use App\Modules\Ticket\Jobs\SendTicketInternalNotificationEmail;
use App\Modules\Ticket\Jobs\SendTicketReplyEmail;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketAssignmentRule;
use App\Modules\Ticket\Models\TicketAssignmentSetting;
use App\Modules\Ticket\Models\TicketAttachment;
use App\Modules\Ticket\Models\TicketCostEntry;
use App\Modules\Ticket\Models\TicketMergeSuggestionDismissal;
use App\Modules\Ticket\Models\TicketMessage;
use App\Modules\Ticket\Models\TicketPlannedLine;
use App\Modules\Ticket\Models\TicketPriority;
use App\Modules\Ticket\Models\TicketQueue;
use App\Modules\Ticket\Models\TicketRule;
use App\Modules\Ticket\Models\TicketSalesContext;
use App\Modules\Ticket\Models\TicketStatus;
use App\Modules\Ticket\Models\TicketType;
use App\Modules\Ticket\Models\TicketWorkflow;
use App\Modules\Ticket\Models\TicketWorkflowTransition;
use App\Modules\Ticket\Support\TicketAction;
use App\Modules\Ticket\Support\TicketMergeSnapshot;
use App\Modules\UserManagement\Models\UserProfile;
use App\Modules\WorkContext\Actions\ResolveWorkContext;
use App\Modules\WorkContext\Support\WorkContextType;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TicketModuleTest extends TestCase
{
    use RefreshDatabase;

    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();

        Role::create(['name' => 'Tech']);
        Role::create(['name' => 'Admin']);

        $this->tech = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $this->tech->assignRole('Tech');
        $this->tech->givePermissionTo([
            'ticket.view',
            'ticket.create',
            'ticket.update',
            'ticket.delete',
            'ticket.assign',
            'ticket.reply_customer',
            'ticket.note_internal',
            'ticket.register_time',
            'ticket.close',
            'ticket.plan_cost',
            'ticket.approval_record',
            'report.view',
            'sales.email_send',
            'sales.quote_manage',
            'storage.view',
            'storage.purchase_manage',
            'storage.reserve',
            'storage.pick',
        ]);
    }

    #[Test]
    public function automatic_ticket_key_allocation_is_locked_and_skips_an_occupied_sequence(): void
    {
        $year = (int) now()->format('Y');
        $prefix = 'TD-'.$year.'-';
        $duplicateKey = $prefix.'999990';
        $nextKey = $prefix.'999991';
        $this->createTicket(null, [
            'ticket_key' => $duplicateKey,
            'subject' => 'Existing collision ticket',
        ]);

        DB::table('ticket_key_sequences')->updateOrInsert(
            ['year' => $year],
            [
                'next_sequence' => 999990,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        $ticket = DB::transaction(fn (): Ticket => app(StoreTicket::class)->handle([
            'subject' => 'Nested collision retry ticket',
            'description' => 'Created exactly once after the Ticket key collision.',
            'owner_id' => $this->tech->id,
            'suppress_notifications' => true,
        ], $this->tech));

        $this->assertSame($nextKey, $ticket->ticket_key);
        $this->assertDatabaseHas('ticket_key_sequences', [
            'year' => $year,
            'next_sequence' => 999992,
        ]);
        $this->assertSame(1, Ticket::query()->where('subject', $ticket->subject)->count());
        $this->assertSame(1, $ticket->events()->where('type', 'created')->count());
        $this->assertSame(1, $ticket->messages()
            ->where('type', 'internal_note')
            ->where('metadata->is_default_initial_note', true)
            ->count());
    }

    #[Test]
    public function ticket_cannot_be_closed_when_it_has_unresolved_tasks(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999301',
            'subject' => 'Ticket with unresolved task',
        ]);

        app(StoreTask::class)->handle([
            'title' => 'Unresolved follow-up task',
        ], $this->tech, $ticket);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.close', $ticket))
            ->assertRedirect()
            ->assertSessionHasErrors('status_id');

        $ticket->refresh();

        $this->assertNull($ticket->closed_at);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'type' => 'ticket_close_blocked',
            'message' => 'Ticket cannot be closed while it has unresolved tasks.',
        ]);
    }

    #[Test]
    public function ticket_can_be_closed_when_linked_tasks_are_resolved(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999302',
            'subject' => 'Ticket with resolved task',
        ]);

        $task = app(StoreTask::class)->handle([
            'title' => 'Resolved follow-up task',
        ], $this->tech, $ticket);

        $doneStatus = TaskStatus::query()->where('is_done', true)->firstOrFail();

        $task->forceFill([
            'status_id' => $doneStatus->id,
            'completed_at' => now(),
            'completed_by' => $this->tech->id,
        ])->save();

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.close', $ticket))
            ->assertRedirect()
            ->assertSessionHas('success', 'Ticket closed.');

        $this->assertNotNull($ticket->refresh()->closed_at);
    }

    #[Test]
    public function ticket_routes_are_owned_by_ticket_module(): void
    {
        $this->assertSame(TicketController::class.'@index', Route::getRoutes()->getByName('tech.tickets.index')->getActionName());
        $this->assertSame(TicketSlaReportController::class.'@index', Route::getRoutes()->getByName('tech.reports.tickets.sla')->getActionName());
        $this->assertSame(TicketController::class.'@show', Route::getRoutes()->getByName('tech.tickets.show')->getActionName());
        $this->assertSame(TicketController::class.'@edit', Route::getRoutes()->getByName('tech.tickets.edit')->getActionName());
        $this->assertSame(TicketController::class.'@update', Route::getRoutes()->getByName('tech.tickets.update')->getActionName());
        $this->assertSame(TicketController::class.'@close', Route::getRoutes()->getByName('tech.tickets.close')->getActionName());
        $this->assertSame(TicketController::class.'@requestDocumentation', Route::getRoutes()->getByName('tech.tickets.documentation-request')->getActionName());
        $this->assertSame(TicketController::class.'@markRead', Route::getRoutes()->getByName('tech.tickets.read')->getActionName());
        $this->assertSame(TicketController::class.'@storeTimeEntry', Route::getRoutes()->getByName('tech.tickets.time-entries.store')->getActionName());
        $this->assertSame(TicketController::class.'@draftTimeEntryInvoiceText', Route::getRoutes()->getByName('tech.tickets.time-entries.draft')->getActionName());
        $this->assertSame(TicketController::class.'@updateTimeEntry', Route::getRoutes()->getByName('tech.tickets.time-entries.update')->getActionName());
        $this->assertSame(TicketController::class.'@storeCostEntry', Route::getRoutes()->getByName('tech.tickets.cost-entries.store')->getActionName());
        $this->assertSame(TicketController::class.'@updateCostEntry', Route::getRoutes()->getByName('tech.tickets.cost-entries.update')->getActionName());
        $this->assertSame(TicketController::class.'@destroyCostEntry', Route::getRoutes()->getByName('tech.tickets.cost-entries.destroy')->getActionName());
        $this->assertSame(TicketController::class.'@markMessageRead', Route::getRoutes()->getByName('tech.tickets.messages.read')->getActionName());
        $this->assertSame(TicketController::class.'@markMessageSolution', Route::getRoutes()->getByName('tech.tickets.messages.solution')->getActionName());
        $this->assertSame(TicketController::class.'@assign', Route::getRoutes()->getByName('tech.tickets.assign')->getActionName());
        $this->assertSame(TicketController::class.'@mergeSelected', Route::getRoutes()->getByName('tech.tickets.merge')->getActionName());
        $this->assertSame(TicketController::class.'@dismissMergeSuggestion', Route::getRoutes()->getByName('tech.tickets.merge-suggestions.dismiss')->getActionName());
        $this->assertSame(TicketController::class.'@markNotTicket', Route::getRoutes()->getByName('tech.tickets.not-ticket')->getActionName());
        $this->assertSame(TicketController::class.'@destroy', Route::getRoutes()->getByName('tech.tickets.destroy')->getActionName());
        $this->assertSame(TicketController::class.'@downloadAttachment', Route::getRoutes()->getByName('tech.tickets.attachments.download')->getActionName());
        $this->assertSame(TicketSettingsController::class.'@index', Route::getRoutes()->getByName('tech.admin.settings.tickets')->getActionName());
        $this->assertSame(TicketSettingsController::class.'@updateMergeSettings', Route::getRoutes()->getByName('tech.admin.settings.tickets.merge-settings.update')->getActionName());
        $this->assertSame(TicketSettingsController::class.'@updateSolutionPolicy', Route::getRoutes()->getByName('tech.admin.settings.tickets.solution-policy.update')->getActionName());
        $this->assertSame(TicketSettingsController::class.'@storeStatus', Route::getRoutes()->getByName('tech.admin.settings.tickets.statuses.store')->getActionName());
        $this->assertSame(TicketSettingsController::class.'@storePriority', Route::getRoutes()->getByName('tech.admin.settings.tickets.priorities.store')->getActionName());
        $this->assertSame(\App\Modules\Ticket\Controllers\Tech\TicketAssignmentSettingsController::class.'@edit', Route::getRoutes()->getByName('tech.tickets.profile.edit')->getActionName());
        $this->assertSame(\App\Modules\Ticket\Controllers\Admin\TicketAssignmentSettingsAdminController::class.'@index', Route::getRoutes()->getByName('tech.admin.settings.tickets.technicians')->getActionName());
        $this->assertSame(\App\Modules\Ticket\Controllers\Admin\AssignmentRuleAdminController::class.'@index', Route::getRoutes()->getByName('tech.admin.settings.tickets.assignment-rules')->getActionName());
        $this->assertSame(TicketSettingsController::class.'@workflows', Route::getRoutes()->getByName('tech.admin.settings.tickets.workflows')->getActionName());
        $this->assertSame(TicketSettingsController::class.'@createWorkflow', Route::getRoutes()->getByName('tech.admin.settings.tickets.workflows.create')->getActionName());
        $this->assertSame(TicketSettingsController::class.'@storeWorkflow', Route::getRoutes()->getByName('tech.admin.settings.tickets.workflows.store')->getActionName());
        $this->assertSame(TicketSettingsController::class.'@editWorkflow', Route::getRoutes()->getByName('tech.admin.settings.tickets.workflows.edit')->getActionName());
        $this->assertSame(TicketSettingsController::class.'@updateWorkflow', Route::getRoutes()->getByName('tech.admin.settings.tickets.workflows.update')->getActionName());
        $this->assertSame(\App\Modules\Ticket\Controllers\Api\V1\TicketController::class.'@storeExternalMessage', Route::getRoutes()->getByName('api.v1.tickets.external-messages.store')->getActionName());
    }

    #[Test]
    public function tech_user_can_open_ticket_index_and_defaults_are_created(): void
    {
        $this->actingAs($this->tech)
            ->get(route('tech.tickets.index'))
            ->assertOk()
            ->assertViewIs('ticket::Tech.Tickets.index')
            ->assertViewHas('tickets')
            ->assertViewHas('queues')
            ->assertViewHas('statuses')
            ->assertSee('<h1 class="mb-0">Tickets</h1>', false)
            ->assertSee('bi bi-arrow-left', false)
            ->assertSee('Ticket Search')
            ->assertSee('ticket_index_search')
            ->assertSee('ticketIndexFiltersCollapse')
            ->assertSee('ticket_index_status_id')
            ->assertSee('New ticket')
            ->assertSee('lifecycle=open&amp;ownership=all', false)
            ->assertSee('lifecycle=open&amp;ownership=mine', false)
            ->assertSee('lifecycle=open&amp;ownership=all&amp;unread=1', false)
            ->assertSee('lifecycle=open&amp;ownership=all&amp;unassigned=1', false);

        $this->assertDatabaseHas('ticket_queues', ['slug' => 'support', 'is_default' => true]);
        $this->assertDatabaseHas('ticket_statuses', ['slug' => 'new', 'is_default' => true]);
        $this->assertDatabaseHas('ticket_statuses', ['slug' => 'in-progress', 'is_closed' => false]);
        $this->assertDatabaseHas('ticket_statuses', ['slug' => 'waiting-customer', 'is_closed' => false]);
        $this->assertDatabaseHas('ticket_statuses', ['slug' => 'resolved', 'state' => 'resolved']);
        $this->assertDatabaseHas('ticket_statuses', ['slug' => 'closed', 'is_closed' => true]);
        $this->assertDatabaseHas('ticket_priorities', ['slug' => 'normal', 'is_default' => true]);
    }

    #[Test]
    public function authenticated_api_user_can_create_list_show_and_update_tickets(): void
    {
        $defaults = app(EnsureTicketDefaults::class)->handle();
        $client = Client::factory()->create(['name' => 'API Ticket Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id, 'name' => 'API Ticket Site']);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id, 'name' => 'API Ticket Contact']);
        $asset = Asset::create([
            'client_id' => $client->id,
            'site_id' => $site->id,
            'name' => 'API Ticket Asset',
            'type' => 'laptop',
            'ip_type' => 'dhcp',
            'status' => 'online',
        ]);
        $inProgress = TicketStatus::query()->where('slug', 'in-progress')->firstOrFail();

        Sanctum::actingAs($this->tech, ['tickets.read', 'tickets.create', 'tickets.update']);

        $this->postJson(route('api.v1.tickets.store'), [
            'subject' => 'API Created Ticket',
            'description' => 'Created from API test.',
            'client_id' => $client->id,
            'site_id' => $site->id,
            'contact_id' => $contact->id,
            'asset_id' => $asset->id,
            'priority_id' => $defaults['priority']->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.subject', 'API Created Ticket')
            ->assertJsonPath('data.client_id', $client->id)
            ->assertJsonPath('data.work_context.type', WorkContextType::CLIENT)
            ->assertJsonPath('data.site_id', $site->id)
            ->assertJsonPath('data.asset_id', $asset->id);

        $ticket = Ticket::query()->where('subject', 'API Created Ticket')->firstOrFail()->load('workContext');
        $this->assertSame(WorkContextType::CLIENT, $ticket->workContext?->type);

        $this->getJson(route('api.v1.tickets.index', ['q' => $ticket->ticket_key]))
            ->assertOk()
            ->assertJsonPath('data.0.ticket_key', $ticket->ticket_key);

        $this->getJson(route('api.v1.tickets.index', ['context_type' => WorkContextType::CLIENT]))
            ->assertOk()
            ->assertJsonPath('data.0.ticket_key', $ticket->ticket_key);

        $this->getJson(route('api.v1.tickets.index', ['work_context_id' => $ticket->work_context_id]))
            ->assertOk()
            ->assertJsonPath('data.0.ticket_key', $ticket->ticket_key);

        $this->getJson(route('api.v1.tickets.index', ['q' => $ticket->ticket_key, 'context_type' => WorkContextType::INTERNAL]))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson(route('api.v1.tickets.show', $ticket))
            ->assertOk()
            ->assertJsonPath('data.ticket_key', $ticket->ticket_key);

        $this->patchJson(route('api.v1.tickets.update', $ticket), [
            'subject' => 'API Updated Ticket',
            'status_id' => $inProgress->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.subject', 'API Updated Ticket')
            ->assertJsonPath('data.status_id', $inProgress->id);

        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'type' => 'fields_updated',
        ]);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'type' => 'status_changed',
        ]);
    }

    #[Test]
    public function ticket_created_without_client_uses_internal_work_context(): void
    {
        $ticket = app(StoreTicket::class)->handle([
            'subject' => 'Internal maintenance window',
        ], $this->tech);

        $ticket->load('workContext');

        $this->assertNull($ticket->client_id);
        $this->assertSame(WorkContextType::INTERNAL, $ticket->workContext?->type);
    }

    #[Test]
    public function ticket_api_keeps_internal_and_client_assets_in_their_own_context(): void
    {
        $workContexts = app(ResolveWorkContext::class);
        $client = Client::factory()->create(['name' => 'Ticket Asset Boundary Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $internalAsset = Asset::create([
            'name' => 'Internal spare laptop',
            'type' => 'laptop',
            'ip_type' => 'dhcp',
            'status' => 'online',
            'work_context_id' => $workContexts->internal()->id,
        ]);
        $clientAsset = Asset::create([
            'client_id' => $client->id,
            'site_id' => $site->id,
            'name' => 'Client workstation',
            'type' => 'desktop',
            'ip_type' => 'dhcp',
            'status' => 'online',
            'work_context_id' => $workContexts->client($client)->id,
        ]);

        Sanctum::actingAs($this->tech, ['tickets.create']);

        $this->postJson(route('api.v1.tickets.store'), [
            'subject' => 'Internal asset support',
            'asset_id' => $internalAsset->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.asset_id', $internalAsset->id)
            ->assertJsonPath('data.client_id', null)
            ->assertJsonPath('data.work_context.type', WorkContextType::INTERNAL);

        $this->postJson(route('api.v1.tickets.store'), [
            'subject' => 'Internal asset on client ticket',
            'client_id' => $client->id,
            'asset_id' => $internalAsset->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('asset_id');

        $this->postJson(route('api.v1.tickets.store'), [
            'subject' => 'Client asset on internal ticket',
            'asset_id' => $clientAsset->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('asset_id');
    }

    #[Test]
    public function authenticated_api_user_can_sync_external_msp_manager_comments_idempotently(): void
    {
        Queue::fake([SendTicketReplyEmail::class]);

        $client = Client::factory()->create(['name' => 'MSP Manager Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id]);
        $ticket = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999045',
            'client_id' => $client->id,
            'site_id' => $site->id,
            'contact_id' => $contact->id,
            'subject' => 'MSP Manager synced ticket',
            'is_unread' => false,
        ]);

        Sanctum::actingAs($this->tech, ['tickets.update']);

        $payload = [
            'source' => 'msp_manager',
            'external_id' => 'comment-8842',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'subject' => 'MSP Manager response',
            'body' => 'Technician answered from MSP Manager.',
            'author_name' => 'N-able Technician',
            'author_email' => 'tech@example.test',
            'occurred_at' => now()->subMinutes(5)->toISOString(),
        ];

        $this->postJson(route('api.v1.tickets.external-messages.store', $ticket), $payload)
            ->assertCreated()
            ->assertJsonPath('created', true)
            ->assertJsonPath('data.metadata.external_source', 'msp_manager')
            ->assertJsonPath('data.metadata.external_id', 'comment-8842');

        $this->postJson(route('api.v1.tickets.external-messages.store', $ticket), array_merge($payload, [
            'body' => 'Technician updated the MSP Manager response.',
        ]))
            ->assertOk()
            ->assertJsonPath('created', false)
            ->assertJsonPath('data.body', 'Technician updated the MSP Manager response.');

        $this->assertSame(1, TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->where('metadata->external_source', 'msp_manager')
            ->where('metadata->external_id', 'comment-8842')
            ->count());

        $message = TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->where('metadata->external_id', 'comment-8842')
            ->firstOrFail();

        $this->assertSame('external', $message->author_type);
        $this->assertSame('customer_reply', $message->type);
        $this->assertSame('public', $message->visibility);
        $this->assertSame('N-able Technician', $message->metadata['external_author_name']);
        $this->assertTrue($ticket->fresh()->is_unread);
        $this->assertNotNull($ticket->fresh()->first_responded_at);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'type' => 'external_message_synced',
        ]);

        Queue::assertNotPushed(SendTicketReplyEmail::class);
    }

    #[Test]
    public function external_message_metadata_cannot_control_ticket_workflow_action(): void
    {
        Queue::fake([SendTicketReplyEmail::class]);

        app(EnsureTicketDefaults::class)->handle();
        $new = TicketStatus::where('slug', 'new')->firstOrFail();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999046',
            'status_id' => $new->id,
            'subject' => 'External workflow injection guard',
        ]);

        Sanctum::actingAs($this->tech, ['tickets.update']);

        $this->postJson(route('api.v1.tickets.external-messages.store', $ticket), [
            'source' => 'msp_manager',
            'external_id' => 'comment-8843',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'Imported reply with untrusted metadata.',
            'metadata' => [
                'reply_intent' => TicketAction::SEND_SOLUTION,
                'is_solution' => true,
                'external_url' => 'https://example.test/comments/8843',
            ],
        ])->assertCreated();

        $message = TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->where('metadata->external_id', 'comment-8843')
            ->firstOrFail();

        $this->assertSame($new->id, $ticket->fresh()->status_id);
        $this->assertArrayNotHasKey('reply_intent', $message->metadata);
        $this->assertArrayNotHasKey('is_solution', $message->metadata);
        $this->assertSame('https://example.test/comments/8843', $message->metadata['external_url']);

        Queue::assertNotPushed(SendTicketReplyEmail::class);
    }

    #[Test]
    public function ticket_read_api_token_cannot_create_tickets(): void
    {
        Sanctum::actingAs($this->tech, ['tickets.read']);

        $this->postJson(route('api.v1.tickets.store'), [
            'subject' => 'Blocked API Ticket',
        ])->assertForbidden();
    }

    #[Test]
    public function ticket_index_shows_merge_suggestions_when_enabled(): void
    {
        CommonSetting::updateOrCreate(
            ['type' => 'ticket_merge', 'name' => 'ai_merge_enabled'],
            ['description' => 'Ticket merge automation setting.', 'value' => '1']
        );
        CommonSetting::updateOrCreate(
            ['type' => 'ticket_merge', 'name' => 'ai_similarity_threshold'],
            ['description' => 'Ticket merge automation setting.', 'value' => '80']
        );

        $client = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create([
            'client_site_id' => $site->id,
            'email' => 'merge-suggestion@example.com',
        ]);

        $target = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999201',
            'subject' => 'Laptop battery fails after login',
            'description' => 'The laptop battery drains fast and the device shuts down shortly after login.',
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);
        $source = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999202',
            'subject' => 'Laptop battery fails after login',
            'description' => 'The laptop battery drains fast and the device shuts down shortly after login.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($this->tech)
            ->get(route('tech.tickets.index'))
            ->assertOk()
            ->assertSee('Merge suggestions')
            ->assertSee($source->ticket_key)
            ->assertSee($target->ticket_key)
            ->assertSee('Merge suggestion')
            ->assertSee('100%');

        preg_match_all(
            '/name="ticket_snapshots\[(\d+)\]" value="([a-f0-9]{64})"/',
            (string) $response->getContent(),
            $snapshotMatches,
            PREG_SET_ORDER
        );

        $renderedSnapshots = collect($snapshotMatches)
            ->mapWithKeys(fn (array $match): array => [(int) $match[1] => $match[2]])
            ->all();

        $this->assertSame([
            $target->id => TicketMergeSnapshot::fingerprint($target),
            $source->id => TicketMergeSnapshot::fingerprint($source),
        ], $renderedSnapshots);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.merge'), [
                'ticket_ids' => [$target->id, $source->id],
                'target_ticket_id' => $target->id,
                'ticket_snapshots' => $renderedSnapshots,
                'reason' => 'Merge suggestion: identical ticket content.',
            ])
            ->assertRedirect(route('tech.tickets.show', $target));

        $this->assertSoftDeleted('tickets', ['id' => $source->id]);
    }

    #[Test]
    public function ticket_index_suggests_same_client_tickets_with_same_external_reference(): void
    {
        CommonSetting::updateOrCreate(
            ['type' => 'ticket_merge', 'name' => 'ai_merge_enabled'],
            ['description' => 'Ticket merge automation setting.', 'value' => '1']
        );
        CommonSetting::updateOrCreate(
            ['type' => 'ticket_merge', 'name' => 'ai_similarity_threshold'],
            ['description' => 'Ticket merge automation setting.', 'value' => '90']
        );

        $client = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $firstContact = ClientUser::factory()->create(['client_site_id' => $site->id]);
        $secondContact = ClientUser::factory()->create(['client_site_id' => $site->id]);

        $target = $this->createTicket($firstContact, [
            'ticket_key' => 'TD-2026-999203',
            'subject' => 'MSP-558812 Backup warning from server',
            'description' => 'Backup job failed on the accounting server.',
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);
        $source = $this->createTicket($secondContact, [
            'ticket_key' => 'TD-2026-999204',
            'subject' => 'MSP-558812 Backup warning from server',
            'description' => 'Customer called about the same backup warning.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.index'))
            ->assertOk()
            ->assertSee('Merge suggestions')
            ->assertSee($source->ticket_key)
            ->assertSee($target->ticket_key)
            ->assertSee('100%');
    }

    #[Test]
    public function ticket_index_suggests_reply_subjects_after_internal_ticket_reference_is_removed(): void
    {
        CommonSetting::updateOrCreate(
            ['type' => 'ticket_merge', 'name' => 'ai_merge_enabled'],
            ['description' => 'Ticket merge automation setting.', 'value' => '1']
        );
        CommonSetting::updateOrCreate(
            ['type' => 'ticket_merge', 'name' => 'ai_similarity_threshold'],
            ['description' => 'Ticket merge automation setting.', 'value' => '90']
        );

        $client = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id]);

        $target = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999205',
            'subject' => 'Hjelp med Windows',
            'description' => 'Original Windows support request.',
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);
        $source = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999206',
            'subject' => 'Re: [TD-2026-000009] Hjelp med Windows',
            'description' => 'Reply created as a separate ticket.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.index'))
            ->assertOk()
            ->assertSee('Merge suggestions')
            ->assertSee($source->ticket_key)
            ->assertSee($target->ticket_key)
            ->assertSee('Subject matches after removing reply prefixes and internal ticket references.')
            ->assertSee('100%');
    }

    #[Test]
    public function tech_user_can_dismiss_merge_suggestion(): void
    {
        CommonSetting::updateOrCreate(
            ['type' => 'ticket_merge', 'name' => 'ai_merge_enabled'],
            ['description' => 'Ticket merge automation setting.', 'value' => '1']
        );
        CommonSetting::updateOrCreate(
            ['type' => 'ticket_merge', 'name' => 'ai_similarity_threshold'],
            ['description' => 'Ticket merge automation setting.', 'value' => '90']
        );

        $client = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id]);
        $first = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999207',
            'subject' => 'Duplicate printer case',
        ]);
        $second = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999208',
            'subject' => 'Duplicate printer case',
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.merge-suggestions.dismiss'), [
                'ticket_ids' => [$first->id, $second->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Merge suggestion dismissed.');

        $this->assertDatabaseHas('ticket_merge_suggestion_dismissals', array_merge(
            TicketMergeSuggestionDismissal::pairIds($first, $second),
            ['dismissed_by' => $this->tech->id]
        ));

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.index'))
            ->assertOk()
            ->assertDontSee('Merge suggestions');
    }

    #[Test]
    public function ticket_index_groups_multiple_related_tickets_into_one_merge_suggestion(): void
    {
        CommonSetting::updateOrCreate(
            ['type' => 'ticket_merge', 'name' => 'ai_merge_enabled'],
            ['description' => 'Ticket merge automation setting.', 'value' => '1']
        );
        CommonSetting::updateOrCreate(
            ['type' => 'ticket_merge', 'name' => 'ai_similarity_threshold'],
            ['description' => 'Ticket merge automation setting.', 'value' => '80']
        );

        $client = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id]);

        $target = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999209',
            'subject' => '[Info] [App Center] Notification from your device: NAS99D3C6',
            'description' => 'Notification from NAS99D3C6.',
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ]);
        $firstSource = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999210',
            'subject' => '[Info] [Power] Notification from your device: NAS99D3C6',
            'description' => 'Power notification from NAS99D3C6.',
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);
        $secondSource = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999211',
            'subject' => '[Warning] [Storage] Notification from your device: NAS99D3C6',
            'description' => 'Storage warning from NAS99D3C6.',
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.index'))
            ->assertOk()
            ->assertSee('Merge suggestions')
            ->assertSee($target->ticket_key)
            ->assertSee($firstSource->ticket_key)
            ->assertSee($secondSource->ticket_key)
            ->assertSee('3 tickets appear related.')
            ->assertSee('NAS99D3C6');
    }

    #[Test]
    public function ticket_index_can_sort_by_clickable_table_headers(): void
    {
        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999041',
            'subject' => 'Zulu ticket subject',
            'owner_id' => $this->tech->id,
        ]);
        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999040',
            'subject' => 'Alpha ticket subject',
            'owner_id' => $this->tech->id,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.index', [
                'sort' => 'subject',
                'direction' => 'asc',
            ]))
            ->assertOk()
            ->assertSee('sort=ticket', false)
            ->assertSee('sort=subject', false)
            ->assertSee('sort=client', false)
            ->assertSee('sort=technician', false)
            ->assertSee('sort=queue', false)
            ->assertSee('sort=priority', false)
            ->assertSee('sort=sla', false)
            ->assertSee('sort=status', false)
            ->assertSee('sort=updated', false)
            ->assertSeeInOrder(['Alpha ticket subject', 'Zulu ticket subject']);
    }

    #[Test]
    public function ticket_index_can_filter_by_priority_category_unread_assignment_and_lifecycle(): void
    {
        $defaults = app(EnsureTicketDefaults::class)->handle();
        $category = Category::create([
            'name' => 'Network',
            'slug' => 'network',
            'type' => Category::TYPE_TICKET,
            'is_active' => true,
        ]);
        $closed = TicketStatus::where('slug', 'closed')->firstOrFail();
        $high = TicketPriority::where('slug', 'high')->firstOrFail();

        $matching = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999010',
            'subject' => 'Filtered network issue',
            'category_id' => $category->id,
            'priority_id' => $high->id,
            'owner_id' => null,
            'is_unread' => true,
        ]);
        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999011',
            'subject' => 'Closed normal issue',
            'status_id' => $closed->id,
            'priority_id' => $defaults['priority']->id,
            'category_id' => null,
            'owner_id' => $this->tech->id,
            'is_unread' => false,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.index', [
                'ownership' => 'all',
                'priority_id' => $high->id,
                'category_id' => $category->id,
                'lifecycle' => 'open',
                'unread' => '1',
                'unassigned' => '1',
            ]))
            ->assertOk()
            ->assertSee($matching->ticket_key)
            ->assertDontSee('Closed normal issue');
    }

    #[Test]
    public function ticket_index_defaults_to_open_mine_and_unassigned_tickets(): void
    {
        $defaults = app(EnsureTicketDefaults::class)->handle();
        $otherTech = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $otherTech->assignRole('Tech');
        $closed = TicketStatus::where('slug', 'closed')->firstOrFail();

        $mine = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999020',
            'subject' => 'Open mine default visible',
            'owner_id' => $this->tech->id,
        ]);
        $unassigned = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999021',
            'subject' => 'Open unassigned default visible',
            'owner_id' => null,
        ]);
        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999022',
            'subject' => 'Open other owner hidden',
            'owner_id' => $otherTech->id,
        ]);
        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999023',
            'subject' => 'Closed mine hidden',
            'status_id' => $closed->id,
            'priority_id' => $defaults['priority']->id,
            'owner_id' => $this->tech->id,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.index'))
            ->assertOk()
            ->assertSee($mine->ticket_key)
            ->assertSee($unassigned->ticket_key)
            ->assertDontSee('Open other owner hidden')
            ->assertDontSee('Closed mine hidden');
    }

    #[Test]
    public function ticket_index_mine_and_unread_stats_count_open_tickets_only(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        $otherTech = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $otherTech->assignRole('Tech');
        $closed = TicketStatus::where('slug', 'closed')->firstOrFail();

        $openMine = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999320',
            'subject' => 'Open mine stat visible',
            'owner_id' => $this->tech->id,
        ]);
        $closedMine = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999321',
            'subject' => 'Closed mine stat hidden',
            'status_id' => $closed->id,
            'owner_id' => $this->tech->id,
        ]);
        $openUnread = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999322',
            'subject' => 'Open unread stat visible',
            'owner_id' => $otherTech->id,
            'is_unread' => true,
        ]);
        $closedUnread = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999323',
            'subject' => 'Closed unread stat hidden',
            'status_id' => $closed->id,
            'owner_id' => $otherTech->id,
            'is_unread' => true,
        ]);

        $response = $this->actingAs($this->tech)
            ->get(route('tech.tickets.index'))
            ->assertOk()
            ->assertSee('lifecycle=open&amp;ownership=mine', false)
            ->assertSee('lifecycle=open&amp;ownership=all&amp;unread=1', false);

        $this->assertSame(1, $response->viewData('stats')['mine']);
        $this->assertSame(1, $response->viewData('stats')['unread']);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.index', [
                'lifecycle' => 'open',
                'ownership' => 'mine',
            ]))
            ->assertOk()
            ->assertSee($openMine->ticket_key)
            ->assertDontSee($closedMine->ticket_key)
            ->assertDontSee($openUnread->ticket_key);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.index', [
                'lifecycle' => 'open',
                'ownership' => 'all',
                'unread' => '1',
            ]))
            ->assertOk()
            ->assertSee($openUnread->ticket_key)
            ->assertDontSee($closedUnread->ticket_key)
            ->assertDontSee($openMine->ticket_key);
    }

    #[Test]
    public function ticket_index_unassigned_stat_counts_open_unassigned_tickets_only(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        $closed = TicketStatus::where('slug', 'closed')->firstOrFail();

        $openUnassigned = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999024',
            'subject' => 'Open unassigned stat visible',
            'owner_id' => null,
        ]);
        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999025',
            'subject' => 'Closed unassigned stat hidden',
            'status_id' => $closed->id,
            'owner_id' => null,
        ]);

        $response = $this->actingAs($this->tech)
            ->get(route('tech.tickets.index'))
            ->assertOk()
            ->assertSee('lifecycle=open&amp;ownership=all&amp;unassigned=1', false);

        $this->assertSame(1, $response->viewData('stats')['unassigned']);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.index', [
                'lifecycle' => 'open',
                'ownership' => 'all',
                'unassigned' => '1',
            ]))
            ->assertOk()
            ->assertSee($openUnassigned->ticket_key)
            ->assertDontSee('Closed unassigned stat hidden');
    }

    #[Test]
    public function tech_user_can_mark_ticket_as_not_ticket_from_ticket_list(): void
    {
        $this->tech->givePermissionTo(['email.inbox_view', 'email.inbox_manage']);
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999026',
            'subject' => 'Not ticket action target',
            'owner_id' => $this->tech->id,
        ]);
        $account = EmailAccount::create([
            'address' => 'support@example.test',
            'imap_host' => 'imap.example.test',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => 'support@example.test',
            'imap_secret' => 'secret',
            'smtp_host' => 'smtp.example.test',
            'smtp_port' => 587,
            'smtp_encryption' => 'tls',
            'smtp_username' => 'support@example.test',
            'smtp_secret' => 'secret',
        ]);
        DB::table('email_account_user_grants')->insert([
            'email_account_id' => $account->id,
            'user_id' => $this->tech->id,
            'can_view' => true,
            'can_organize' => true,
            'can_send' => false,
            'granted_by' => $this->tech->id,
            'granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $folder = EmailFolder::create([
            'account_id' => $account->id,
            'path' => 'INBOX',
            'name' => 'INBOX',
            'role' => EmailFolder::ROLE_INBOX,
            'is_selectable' => true,
            'sync_enabled' => true,
            'uid_validity' => 1,
        ]);
        $email = EmailMessage::create([
            'account_id' => $account->id,
            'mailbox' => 'INBOX',
            'imap_uid' => 990026,
            'message_id' => '<not-ticket@example.test>',
            'subject' => 'Newsletter status',
            'from_email' => 'sender@example.test',
            'received_at' => now(),
            'state' => 'linked',
            'body_text' => 'This is not a support request.',
            'ticket_id' => $ticket->id,
        ]);
        $forgedMetadataTarget = EmailMessage::create([
            'account_id' => $account->id,
            'mailbox' => 'INBOX',
            'imap_uid' => 990027,
            'message_id' => '<not-ticket-forged-target@example.test>',
            'subject' => 'Unrelated inbox message',
            'from_email' => 'other@example.test',
            'received_at' => now(),
            'state' => 'untriaged',
            'body_text' => 'Must remain untouched.',
            'ticket_id' => null,
        ]);
        EmailMailboxPlacement::create([
            'email_message_id' => $email->id,
            'account_id' => $account->id,
            'email_folder_id' => $folder->id,
            'folder_path' => 'INBOX',
            'imap_uid_validity' => 1,
            'imap_uid' => $email->imap_uid,
            'local_state' => EmailMailboxPlacement::LOCAL_ACTIVE,
        ]);
        $ticketMessage = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'source_inbound_email_message_id' => $email->id,
            'inbound_email_message_id' => $email->id,
            'author_type' => 'contact',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'subject' => $email->subject,
            'body' => $email->body_text,
            'metadata' => ['email_message_id' => $email->id],
        ]);
        $ticketMessageBefore = (array) DB::table('ticket_messages')
            ->where('id', $ticketMessage->id)
            ->first();
        try {
            DB::table('ticket_messages')->where('id', $ticketMessage->id)->update([
                'metadata' => json_encode(
                    ['email_message_id' => $forgedMetadataTarget->id],
                    JSON_THROW_ON_ERROR,
                ),
                'updated_at' => now(),
            ]);
            $this->fail('Frozen inbound Ticket-message metadata cannot be reparented.');
        } catch (QueryException) {
            $this->assertSame(
                $ticketMessageBefore,
                (array) DB::table('ticket_messages')->where('id', $ticketMessage->id)->first(),
            );
        }

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.not-ticket', $ticket))
            ->assertRedirect(route('tech.tickets.index'))
            ->assertSessionHas('success', 'Ticket '.$ticket->ticket_key.' returned to Inbox. 1 email(s) tagged as not-ticket.');

        $email->refresh();

        $this->assertSoftDeleted('tickets', ['id' => $ticket->id]);
        $this->assertNull($email->ticket_id);
        $this->assertSame('untriaged', $email->state);
        $this->assertTrue($email->tags()->where('tags.slug', 'not-ticket')->exists());
        $this->assertNull($forgedMetadataTarget->fresh()->ticket_id);
        $this->assertSame('untriaged', $forgedMetadataTarget->fresh()->state);
        $this->assertFalse(
            $forgedMetadataTarget->tags()->where('tags.slug', 'not-ticket')->exists(),
        );
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'type' => 'marked_not_ticket',
        ]);

        $suppression = EmailConversationTicketSuppression::query()->first();

        $this->assertNotNull($suppression);
        $this->assertSame(EmailConversationTicketSuppression::STATUS_ACTIVE, $suppression->status);
        $this->assertSame($account->id, $suppression->account_id);
        $this->assertSame($ticket->id, $suppression->source_ticket_id);
        $this->assertSame($this->tech->id, $suppression->suppressed_by);
        $this->assertNull(EmailRule::query()->where('name', 'like', 'Not ticket:%')->first());
    }

    #[Test]
    public function tech_user_can_soft_delete_ticket_from_ticket_list(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999027',
            'subject' => 'Delete action target',
            'owner_id' => $this->tech->id,
        ]);

        $this->actingAs($this->tech)
            ->delete(route('tech.tickets.destroy', $ticket))
            ->assertRedirect(route('tech.tickets.index'))
            ->assertSessionHas('success', 'Ticket '.$ticket->ticket_key.' deleted.');

        $this->assertSoftDeleted('tickets', ['id' => $ticket->id]);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'type' => 'deleted',
        ]);
    }

    #[Test]
    public function ticket_index_exposes_bulk_merge_controls(): void
    {
        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999028',
            'subject' => 'Merge candidate one',
            'owner_id' => $this->tech->id,
        ]);
        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999029',
            'subject' => 'Merge candidate two',
            'owner_id' => $this->tech->id,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.index'))
            ->assertOk()
            ->assertSee('ticket_bulk_select_all')
            ->assertSee('ticketBulkMergeButton')
            ->assertSee('Merge selected');
    }

    #[Test]
    public function tech_user_can_bulk_merge_selected_tickets_into_a_primary_ticket(): void
    {
        $target = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999030',
            'subject' => 'Primary outage ticket',
            'owner_id' => $this->tech->id,
        ]);
        $source = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999031',
            'subject' => 'Duplicate outage ticket',
            'owner_id' => $this->tech->id,
            'is_unread' => true,
        ]);
        $message = TicketMessage::create([
            'ticket_id' => $source->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'internal_note',
            'visibility' => 'internal',
            'body' => 'Duplicate ticket context.',
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.merge'), [
                'ticket_ids' => [$target->id, $source->id],
                'target_ticket_id' => $target->id,
                'ticket_snapshots' => [
                    $target->id => TicketMergeSnapshot::fingerprint($target),
                    $source->id => TicketMergeSnapshot::fingerprint($source),
                ],
                'reason' => 'Same customer issue.',
            ])
            ->assertRedirect(route('tech.tickets.show', $target))
            ->assertSessionHas('success', 'Merged 1 ticket(s) into '.$target->ticket_key.'.');

        $source->refresh();
        $target->refresh();

        $this->assertSoftDeleted('tickets', ['id' => $source->id]);
        $this->assertSame($target->id, $source->merged_into_ticket_id);
        $this->assertTrue($target->is_unread);
        $this->assertSame($target->id, $message->fresh()->ticket_id);
        $this->assertDatabaseHas('ticket_messages', [
            'ticket_id' => $target->id,
            'subject' => 'Ticket merged',
        ]);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $target->id,
            'type' => 'merged_ticket',
        ]);
    }

    #[Test]
    public function ticket_merge_rejects_a_stale_rendered_snapshot_without_partial_changes(): void
    {
        $target = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999032',
            'subject' => 'Primary ticket before preview',
            'owner_id' => $this->tech->id,
        ]);
        $source = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999033',
            'subject' => 'Duplicate ticket before preview',
            'owner_id' => $this->tech->id,
        ]);
        $renderedSnapshots = [
            $target->id => TicketMergeSnapshot::fingerprint($target),
            $source->id => TicketMergeSnapshot::fingerprint($source),
        ];

        $source->update(['subject' => 'Ticket changed after preview']);

        $this->actingAs($this->tech)
            ->from(route('tech.tickets.index'))
            ->post(route('tech.tickets.merge'), [
                'ticket_ids' => [$target->id, $source->id],
                'target_ticket_id' => $target->id,
                'ticket_snapshots' => $renderedSnapshots,
                'reason' => 'Stale preview regression.',
            ])
            ->assertRedirect(route('tech.tickets.index'))
            ->assertSessionHasErrors([
                'ticket_ids' => 'The merge preview is stale. Reopen it and review the current Tickets before merging.',
            ]);

        $this->assertDatabaseHas('tickets', [
            'id' => $source->id,
            'merged_into_ticket_id' => null,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseMissing('ticket_messages', [
            'ticket_id' => $target->id,
            'subject' => 'Ticket merged',
        ]);
    }

    #[Test]
    public function merged_ticket_show_redirects_to_target_ticket(): void
    {
        $target = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999037',
            'owner_id' => $this->tech->id,
        ]);
        $source = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999038',
            'owner_id' => $this->tech->id,
            'merged_into_ticket_id' => $target->id,
            'merged_by' => $this->tech->id,
            'merged_at' => now(),
        ]);
        $source->delete();

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $source))
            ->assertRedirect(route('tech.tickets.show', $target))
            ->assertSessionHas('warning');
    }

    #[Test]
    public function ticket_index_displays_sla_risk_badges_and_can_sort_by_sla(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-15 10:00:00'));
        $sla = $this->createSla('Index SLA', true, 8, 4, 1);

        $responseOverdue = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999030',
            'subject' => 'Response overdue ticket',
            'sla_id' => $sla->id,
            'first_response_due_at' => now()->subHour(),
            'resolve_due_at' => now()->addHours(5),
            'first_responded_at' => null,
            'updated_at' => now()->subMinutes(20),
        ]);

        $resolveOverdue = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999031',
            'subject' => 'Resolve overdue ticket',
            'sla_id' => $sla->id,
            'first_response_due_at' => now()->subHours(2),
            'resolve_due_at' => now()->subMinutes(30),
            'first_responded_at' => now()->subHour(),
            'resolved_at' => null,
            'updated_at' => now()->subMinutes(10),
        ]);

        $futureSla = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999032',
            'subject' => 'Future SLA ticket',
            'sla_id' => $sla->id,
            'first_response_due_at' => now()->addHours(2),
            'resolve_due_at' => now()->addHours(8),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.index', ['sort' => 'sla']))
            ->assertOk()
            ->assertSee('Response overdue')
            ->assertSee('Resolve overdue')
            ->assertSee('Index SLA')
            ->assertSeeInOrder([
                $responseOverdue->ticket_key,
                $resolveOverdue->ticket_key,
                $futureSla->ticket_key,
            ]);

        Carbon::setTestNow();
    }

    #[Test]
    public function ticket_sla_report_shows_operational_counts_and_current_risk(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-15 10:00:00'));

        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999033',
            'subject' => 'Report response overdue',
            'first_response_due_at' => now()->subHour(),
            'resolve_due_at' => now()->addHours(4),
            'first_responded_at' => null,
        ]);

        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999034',
            'subject' => 'Report resolve overdue',
            'first_response_due_at' => now()->subHour(),
            'resolve_due_at' => now()->subMinutes(30),
            'first_responded_at' => now()->subHours(2),
            'resolved_at' => null,
        ]);

        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999035',
            'subject' => 'Report responded within SLA',
            'first_response_due_at' => now()->subHour(),
            'first_responded_at' => now()->subHours(2),
        ]);

        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999036',
            'subject' => 'Report resolved within SLA',
            'resolve_due_at' => now()->subHour(),
            'resolved_at' => now()->subHours(2),
        ]);

        $response = $this->actingAs($this->tech)
            ->get(route('tech.reports.tickets.sla', ['period' => 'all', 'context' => 'all']))
            ->assertOk()
            ->assertViewIs('ticket::Tech.Reports.sla')
            ->assertSee('Ticket SLA Report')
            ->assertSee('Response overdue')
            ->assertSee('Resolve overdue')
            ->assertSee('Responded within SLA')
            ->assertSee('Resolved within SLA')
            ->assertSee('TD-2026-999033')
            ->assertSee('TD-2026-999034');

        $summary = $response->viewData('summary');

        $this->assertSame(1, $summary['response_overdue']);
        $this->assertSame(1, $summary['resolve_overdue']);
        $this->assertSame(2, $summary['responded_within_sla']);
        $this->assertSame(1, $summary['resolved_within_sla']);

        Carbon::setTestNow();
    }

    #[Test]
    public function ticket_sla_report_excludes_internal_work_by_default(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-15 10:00:00'));

        $client = Client::factory()->create(['name' => 'SLA Report Client']);
        $workContexts = app(ResolveWorkContext::class);

        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999037',
            'subject' => 'Internal SLA risk',
            'client_id' => null,
            'work_context_id' => $workContexts->internal()->id,
            'first_response_due_at' => now()->subHour(),
            'first_responded_at' => null,
        ]);

        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999038',
            'subject' => 'Client SLA risk',
            'client_id' => $client->id,
            'work_context_id' => $workContexts->client($client)->id,
            'first_response_due_at' => now()->subHour(),
            'first_responded_at' => null,
        ]);

        $response = $this->actingAs($this->tech)
            ->get(route('tech.reports.tickets.sla', ['period' => 'all']))
            ->assertOk()
            ->assertSee('TD-2026-999038')
            ->assertDontSee('TD-2026-999037');

        $this->assertSame(1, $response->viewData('summary')['response_overdue']);

        $this->actingAs($this->tech)
            ->get(route('tech.reports.tickets.sla', ['period' => 'all', 'context' => 'internal']))
            ->assertOk()
            ->assertSee('TD-2026-999037')
            ->assertDontSee('TD-2026-999038');

        Carbon::setTestNow();
    }

    #[Test]
    public function tech_user_can_create_ticket_and_add_internal_note(): void
    {
        $category = Category::create([
            'name' => 'Printing',
            'slug' => 'printing',
            'type' => Category::TYPE_TICKET,
            'is_active' => true,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.create'))
            ->assertOk()
            ->assertViewIs('ticket::Tech.Tickets.create')
            ->assertSee('Printing');

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.store'), [
                'subject' => 'Printer cannot scan',
                'description' => 'Scan to mail fails with authentication error.',
                'category_id' => $category->id,
                'channel' => 'manual',
            ])
            ->assertRedirect();

        $ticket = Ticket::firstOrFail();

        $this->assertStringStartsWith('TD-'.now()->format('Y').'-', $ticket->ticket_key);
        $this->assertSame('Printer cannot scan', $ticket->subject);
        $this->assertSame($category->id, $ticket->category_id);
        $this->assertSame($this->tech->id, $ticket->owner_id);
        $this->assertSame(1, $ticket->messages()->count());
        $this->assertSame(1, $ticket->events()->where('type', 'created')->count());

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.store', $ticket), [
                'type' => 'internal_note',
                'visibility' => 'internal',
                'body' => 'Restarted SMTP connector.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertSame(2, TicketMessage::count());
        $this->assertSame(2, $ticket->events()->where('type', 'message_added')->count());
    }

    #[Test]
    public function technician_activity_claims_open_unassigned_ticket(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999070',
            'owner_id' => null,
            'subject' => 'Unassigned activity claim ticket',
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.store', $ticket), [
                'type' => 'internal_note',
                'visibility' => 'internal',
                'body' => 'Started working on this.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertSame($this->tech->id, $ticket->fresh()->owner_id);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'type' => 'assigned',
            'message' => 'Ticket assigned to technician by activity.',
        ]);
    }

    #[Test]
    public function ticket_stopwatch_keeps_elapsed_draft_until_time_form_is_submitted(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999139',
            'owner_id' => $this->tech->id,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('id="ticketAddTimeForm"', false)
            ->assertSee('stopwatch.elapsedMs = elapsed;', false)
            ->assertSee('saveStopwatch();', false)
            ->assertSee('openTimeModalFromStopwatch(elapsed);', false)
            ->assertSee("addTimeForm?.addEventListener('submit'", false)
            ->assertSee('localStorage.removeItem(stopwatchStorageKey);', false);
    }

    #[Test]
    public function tech_user_can_register_ticket_time_with_without_contract_rate(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999140',
            'owner_id' => $this->tech->id,
        ]);
        $rate = TimeRate::create([
            'name' => 'Time without contract',
            'slug' => 'time-without-contract-test',
            'code' => 'TIME_WITHOUT_CONTRACT_TEST',
            'rate_type' => 'labor',
            'unit' => 'hour',
            'amount_ex_vat' => 1200,
            'currency' => 'NOK',
            'applies_without_contract' => true,
            'applies_with_contract' => false,
            'is_active' => true,
            'sort_order' => 10,
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.time-entries.store', $ticket), [
                '_time_entry_form' => '1',
                'work_date' => '2026-05-19',
                'minutes' => 45,
                'rate_key' => 'global:'.$rate->id,
                'invoice_text' => 'Bluetooth troubleshooting and driver follow-up.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertDatabaseHas('ticket_time_entries', [
            'ticket_id' => $ticket->id,
            'user_id' => $this->tech->id,
            'minutes' => 45,
            'billing_basis' => 'without_contract',
            'billing_status' => 'pending',
            'timebank_status' => 'pending',
            'time_rate_id' => $rate->id,
            'rate_name' => 'Time without contract',
            'rate_amount_ex_vat' => 1200,
            'invoice_text' => 'Bluetooth troubleshooting and driver follow-up.',
        ]);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'type' => 'time_entry_added',
        ]);
    }

    #[Test]
    public function tech_user_can_update_registered_ticket_time(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999143',
            'owner_id' => $this->tech->id,
        ]);
        $originalRate = TimeRate::create([
            'name' => 'Time without contract',
            'slug' => 'time-without-contract-update-test',
            'code' => 'TIME_WITHOUT_CONTRACT_UPDATE_TEST',
            'rate_type' => 'labor',
            'unit' => 'hour',
            'amount_ex_vat' => 1200,
            'currency' => 'NOK',
            'applies_without_contract' => true,
            'applies_with_contract' => false,
            'is_active' => true,
            'sort_order' => 10,
        ]);
        $updatedRate = TimeRate::create([
            'name' => 'Driving',
            'slug' => 'driving-update-test',
            'code' => 'DRIVING_UPDATE_TEST',
            'rate_type' => 'driving',
            'unit' => 'hour',
            'amount_ex_vat' => 520,
            'currency' => 'NOK',
            'applies_without_contract' => true,
            'applies_with_contract' => true,
            'is_active' => true,
            'sort_order' => 20,
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.time-entries.store', $ticket), [
                '_time_entry_form' => '1',
                'work_date' => '2026-05-19',
                'minutes' => 45,
                'rate_key' => 'global:'.$originalRate->id,
                'invoice_text' => 'Initial technical work.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $entry = $ticket->timeEntries()->firstOrFail();

        $this->actingAs($this->tech)
            ->patch(route('tech.tickets.time-entries.update', [$ticket, $entry]), [
                'work_date' => '2026-05-20',
                'minutes' => 30,
                'rate_key' => 'global:'.$updatedRate->id,
                'invoice_text' => 'Kjoring til kunde.',
                'note' => 'Adjusted from timer.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertDatabaseHas('ticket_time_entries', [
            'id' => $entry->id,
            'work_date' => '2026-05-20 00:00:00',
            'minutes' => 30,
            'time_rate_id' => $updatedRate->id,
            'rate_name' => 'Driving',
            'rate_amount_ex_vat' => 520,
            'invoice_text' => 'Kjoring til kunde.',
            'note' => 'Adjusted from timer.',
            'billing_status' => 'pending',
            'timebank_status' => 'pending',
        ]);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'type' => 'time_entry_updated',
        ]);
    }

    #[Test]
    public function ticket_time_registration_can_use_accepted_contract_item_rates(): void
    {
        $client = Client::factory()->create(['name' => 'Contract Time Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id]);
        $ticket = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999141',
            'owner_id' => $this->tech->id,
        ]);
        $contract = Contracts::create([
            'client_id' => $client->id,
            'description' => 'Accepted test contract',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'approval_status' => 'won',
            'created_by' => $this->tech->id,
            'accepted_at' => now(),
        ]);
        $item = ContractItem::create([
            'contract_id' => $contract->id,
            'name' => 'Managed support',
            'unit_price' => 0,
            'quantity' => 1,
            'unit' => 'month',
            'billing_interval' => 'monthly',
        ]);
        $rate = $item->timeRates()->create([
            'name' => 'Contract support time',
            'code' => 'CONTRACT_SUPPORT_TIME',
            'rate_type' => 'labor',
            'unit' => 'hour',
            'amount_ex_vat' => 650,
            'currency' => 'NOK',
            'is_active' => true,
            'sort_order' => 10,
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.time-entries.store', $ticket), [
                '_time_entry_form' => '1',
                'work_date' => '2026-05-19',
                'minutes' => 30,
                'rate_key' => 'contract:'.$rate->id,
                'invoice_text' => 'Remote support according to active agreement.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertDatabaseHas('ticket_time_entries', [
            'ticket_id' => $ticket->id,
            'contract_id' => $contract->id,
            'contract_item_id' => $item->id,
            'contract_item_time_rate_id' => $rate->id,
            'minutes' => 30,
            'billing_basis' => 'contract',
            'rate_name' => 'Contract support time',
            'rate_amount_ex_vat' => 650,
            'invoice_text' => 'Remote support according to active agreement.',
        ]);
    }

    #[Test]
    public function tech_user_can_reserve_storage_item_on_ticket_and_update_quantity(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999142',
            'owner_id' => $this->tech->id,
        ]);
        $warehouse = StorageWarehouse::create([
            'name' => 'Main Warehouse',
            'code' => 'MAIN',
        ]);
        $item = StorageItem::create([
            'warehouse_id' => $warehouse->id,
            'sku' => 'USB-CABLE',
            'name' => 'USB Cable',
            'short_description' => 'USB cable for customer equipment.',
            'sale_price' => 149,
            'qty_on_hand' => 5,
            'qty_reserved' => 0,
            'status' => 'active',
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.cost-entries.store', $ticket), [
                'storage_item_id' => $item->id,
                'quantity' => 2,
                'note' => 'Reserved from main shelf.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $reservation = StorageReservation::firstOrFail();
        $this->assertSame(2, $item->refresh()->qty_reserved);
        $this->assertDatabaseHas('ticket_cost_entries', [
            'ticket_id' => $ticket->id,
            'storage_item_id' => $item->id,
            'storage_reservation_id' => $reservation->id,
            'quantity' => 2,
            'item_name' => 'USB Cable',
            'item_sku' => 'USB-CABLE',
            'status' => 'reserved',
            'billing_status' => 'pending',
            'invoice_text' => 'USB cable for customer equipment.',
        ]);

        $entry = $ticket->costEntries()->firstOrFail();

        $this->actingAs($this->tech)
            ->patch(route('tech.tickets.cost-entries.update', [$ticket, $entry]), [
                'quantity' => 3,
                'invoice_text' => 'USB cable and adapter for customer equipment.',
                'note' => 'Adjusted after finding adapter.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertSame(3, $item->refresh()->qty_reserved);
        $this->assertSame(3, $reservation->refresh()->qty);
        $this->assertDatabaseHas('ticket_cost_entries', [
            'id' => $entry->id,
            'quantity' => 3,
            'invoice_text' => 'USB cable and adapter for customer equipment.',
        ]);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'type' => 'storage_reservation_updated',
        ]);
    }

    #[Test]
    public function quote_required_storage_item_adds_ticket_scope_without_reserving_stock(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999143',
            'owner_id' => $this->tech->id,
        ]);
        $warehouse = StorageWarehouse::create([
            'name' => 'Quote Warehouse',
            'code' => 'QUOTE',
        ]);
        $item = StorageItem::create([
            'warehouse_id' => $warehouse->id,
            'sku' => 'APPROVAL-ROUTER',
            'name' => 'Approval Router',
            'short_description' => 'Router that requires customer approval.',
            'purchase_price' => 1800,
            'sale_price' => 2900,
            'vat_rate' => 25,
            'qty_on_hand' => 5,
            'qty_reserved' => 0,
            'requires_customer_quote' => true,
            'status' => 'active',
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertDontSee('Quote and customer approval');

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.cost-entries.store', $ticket), [
                'storage_item_id' => $item->id,
                'quantity' => 2,
                'invoice_text' => 'Approved router for customer site.',
                'note' => 'Customer must approve before picking.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket))
            ->assertSessionHas('success', 'Storage item requires customer approval and was added to quote scope.');

        $this->assertSame(0, $item->refresh()->qty_reserved);
        $this->assertDatabaseMissing('storage_reservations', [
            'item_id' => $item->id,
            'source_type' => 'ticket',
            'source_id' => (string) $ticket->id,
        ]);
        $this->assertDatabaseMissing('ticket_cost_entries', [
            'ticket_id' => $ticket->id,
            'storage_item_id' => $item->id,
        ]);

        $line = TicketPlannedLine::query()->where('ticket_id', $ticket->id)->firstOrFail();
        $this->assertSame($item->id, $line->storage_item_id);
        $this->assertSame('equipment', $line->line_type);
        $this->assertSame('planned', $line->status);
        $this->assertSame('Storage item requires customer quote approval.', $line->metadata['quote_required_reason']);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket->refresh()))
            ->assertOk()
            ->assertSee('Quote and customer approval')
            ->assertSee('Approval Router');
    }

    #[Test]
    public function manual_cost_above_quote_threshold_adds_ticket_scope_instead_of_actual_cost(): void
    {
        CommonSetting::updateOrCreate(
            ['type' => 'ticket', 'name' => 'quote_cost_policy'],
            [
                'description' => 'Ticket quote-required cost routing policy.',
                'json' => json_encode(['quote_required_cost_threshold' => 500]),
            ],
        );
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999144',
            'owner_id' => $this->tech->id,
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.cost-entries.store', $ticket), [
                'cost_mode' => 'manual',
                'item_name' => 'High value manual hardware',
                'quantity' => 2,
                'unit_price_ex_vat' => 300,
                'currency' => 'nok',
                'invoice_text' => 'Hardware requiring approval.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket))
            ->assertSessionHas('success', 'Cost requires customer approval and was added to quote scope.');

        $this->assertDatabaseMissing('ticket_cost_entries', [
            'ticket_id' => $ticket->id,
            'item_name' => 'High value manual hardware',
        ]);
        $this->assertDatabaseHas('ticket_planned_lines', [
            'ticket_id' => $ticket->id,
            'source_type' => 'manual_cost',
            'name' => 'High value manual hardware',
            'quantity' => '2.00',
            'unit_price_ex_vat' => '300.00',
            'status' => 'planned',
        ]);
    }

    #[Test]
    public function accepted_ticket_quote_uses_delivery_card_title(): void
    {
        $client = Client::factory()->create(['name' => 'Accepted Quote Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id]);
        $ticket = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999145',
            'owner_id' => $this->tech->id,
            'subject' => 'Accepted quote title ticket',
        ]);
        $opportunity = SalesOpportunity::query()->create([
            'opportunity_key' => 'SO-2026-TICKET145',
            'client_id' => $client->id,
            'primary_contact_id' => $contact->id,
            'owner_id' => $this->tech->id,
            'title' => 'Accepted quote title ticket',
            'type' => 'ticket_service_quote',
            'status' => 'won',
            'created_by' => $this->tech->id,
        ]);
        $quote = SalesQuote::query()->create([
            'opportunity_id' => $opportunity->id,
            'quote_key' => 'SQ-2026-TICKET145',
            'status' => 'accepted',
        ]);
        $version = SalesQuoteVersion::query()->create([
            'quote_id' => $quote->id,
            'version_number' => 1,
            'status' => 'accepted',
            'secure_token' => Str::random(48),
            'title' => 'Accepted customer quote',
            'total_ex_vat' => 1200,
            'total_inc_vat' => 1500,
            'accepted_at' => now(),
            'accepted_by_name' => 'Customer Contact',
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
        ]);
        $quote->forceFill(['current_version_id' => $version->id])->save();
        $opportunity->forceFill([
            'current_quote_version_id' => $version->id,
            'won_quote_version_id' => $version->id,
        ])->save();
        TicketSalesContext::query()->create([
            'ticket_id' => $ticket->id,
            'opportunity_id' => $opportunity->id,
            'quote_id' => $quote->id,
            'created_by' => $this->tech->id,
        ]);
        $relationship = NexumRelationship::query()->create([
            'name' => 'Partner PSA',
            'direction' => RelationshipDirection::WE_ARE_PROVIDER,
            'relationship_type' => RelationshipType::CUSTOMER_PROVIDER,
            'client_id' => $client->id,
            'status' => RelationshipStatus::ACTIVE,
            'health_status' => RelationshipHealthStatus::UNKNOWN,
            'capabilities' => array_merge(RelationshipCapability::defaults(), [
                RelationshipCapability::TICKET_SYNC => true,
            ]),
        ]);
        NexumSyncLink::query()->create([
            'relationship_id' => $relationship->id,
            'domain' => 'ticket',
            'local_type' => Ticket::class,
            'local_id' => $ticket->id,
            'remote_type' => 'ticket',
            'remote_id' => 'remote-ticket-145',
            'direction' => 'outbound',
            'sync_status' => 'synced',
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('Accepted quote and delivery')
            ->assertSee('Customer approval is recorded.')
            ->assertSeeInOrder([
                'Activity',
                'Accepted quote and delivery',
                'Nexum relationship',
            ])
            ->assertDontSee('Quote and customer approval');
    }

    #[Test]
    public function accepted_ticket_quote_with_pending_delivery_stays_above_activity(): void
    {
        $client = Client::factory()->create(['name' => 'Pending Accepted Quote Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id]);
        $ticket = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999146',
            'owner_id' => $this->tech->id,
            'subject' => 'Pending accepted quote delivery ticket',
        ]);
        $opportunity = SalesOpportunity::query()->create([
            'opportunity_key' => 'SO-2026-TICKET146',
            'client_id' => $client->id,
            'primary_contact_id' => $contact->id,
            'owner_id' => $this->tech->id,
            'title' => 'Pending accepted quote delivery ticket',
            'type' => 'ticket_service_quote',
            'status' => 'won',
            'created_by' => $this->tech->id,
        ]);
        $quote = SalesQuote::query()->create([
            'opportunity_id' => $opportunity->id,
            'quote_key' => 'SQ-2026-TICKET146',
            'status' => 'accepted',
        ]);
        $version = SalesQuoteVersion::query()->create([
            'quote_id' => $quote->id,
            'version_number' => 1,
            'status' => 'accepted',
            'secure_token' => Str::random(48),
            'title' => 'Accepted customer quote with pending delivery',
            'total_ex_vat' => 1200,
            'total_inc_vat' => 1500,
            'accepted_at' => now(),
            'accepted_by_name' => 'Customer Contact',
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
        ]);
        $quote->forceFill(['current_version_id' => $version->id])->save();
        $opportunity->forceFill([
            'current_quote_version_id' => $version->id,
            'won_quote_version_id' => $version->id,
        ])->save();
        TicketSalesContext::query()->create([
            'ticket_id' => $ticket->id,
            'opportunity_id' => $opportunity->id,
            'quote_id' => $quote->id,
            'created_by' => $this->tech->id,
        ]);
        TicketPlannedLine::query()->create([
            'ticket_id' => $ticket->id,
            'line_type' => 'custom',
            'source_type' => 'manual_cost',
            'section' => 'one_time_costs',
            'downstream_type' => 'one_time_order',
            'name' => 'Accepted work that still needs delivery',
            'quantity' => 1,
            'unit' => 'pcs',
            'unit_price_ex_vat' => 1200,
            'vat_rate' => 25,
            'status' => 'approved',
            'approved_quote_version_id' => $version->id,
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('Accepted quote and delivery')
            ->assertSeeInOrder([
                'Accepted quote and delivery',
                'Activity',
            ])
            ->assertDontSee('Quote and customer approval');
    }

    #[Test]
    public function sent_ticket_quote_is_superseded_when_new_scope_is_added(): void
    {
        $client = Client::factory()->create(['name' => 'Revision Quote Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id]);
        $ticket = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999147',
            'owner_id' => $this->tech->id,
            'subject' => 'Sent quote revision ticket',
        ]);
        $existingLine = TicketPlannedLine::query()->create([
            'ticket_id' => $ticket->id,
            'line_type' => 'custom',
            'source_type' => 'manual_cost',
            'section' => 'one_time_costs',
            'downstream_type' => 'one_time_order',
            'name' => 'Already quoted router',
            'quantity' => 1,
            'unit' => 'pcs',
            'unit_price_ex_vat' => 1200,
            'vat_rate' => 25,
            'status' => 'quoted',
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
        ]);
        $context = $this->createTicketQuoteContext($ticket, $client, $contact, 'REV147', 'sent');
        $this->createQuoteLineForPlannedLine($context['version'], $existingLine);
        $oldToken = $context['version']->secure_token;

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.planned-lines.store', $ticket), [
                'name' => 'Docking station added after sending',
                'quantity' => 1,
                'unit' => 'pcs',
                'unit_price_ex_vat' => 1900,
                'vat_rate' => 25,
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket))
            ->assertSessionHas('success', 'Planned cost added. No stock or billing record was created.');

        $oldVersion = $context['version']->refresh();
        $newVersion = $context['opportunity']->refresh()->currentQuoteVersion()->firstOrFail();
        $newLine = TicketPlannedLine::query()
            ->where('ticket_id', $ticket->id)
            ->where('name', 'Docking station added after sending')
            ->firstOrFail();

        $this->assertSame('superseded', $oldVersion->status);
        $this->assertSame('draft', $newVersion->status);
        $this->assertSame(2, (int) $newVersion->version_number);
        $this->assertSame('revision', $newVersion->snapshots['revision_mode']);
        $this->assertSame($oldVersion->id, $newVersion->snapshots['supersedes_quote_version_id']);
        $this->assertSame(2, $newVersion->lines()->count());
        $this->assertTrue($newVersion->lines()->get()->contains(
            fn (SalesQuoteLine $line): bool => (int) data_get($line->snapshot, 'ticket_planned_line_id') === (int) $existingLine->id,
        ));
        $this->assertTrue($newVersion->lines()->get()->contains(
            fn (SalesQuoteLine $line): bool => (int) data_get($line->snapshot, 'ticket_planned_line_id') === (int) $newLine->id,
        ));
        $this->assertSame('quoted', $newLine->refresh()->status);

        $this->post(route('sales.quotes.public.accept', $oldToken), [
            'name' => 'Kari Kunde',
            'confirm' => '1',
        ])->assertSessionHas('error', 'This quote cannot be accepted in its current status.');
    }

    #[Test]
    public function accepted_ticket_quote_keeps_history_and_new_scope_becomes_additional_quote(): void
    {
        $client = Client::factory()->create(['name' => 'Additional Quote Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id]);
        $ticket = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999149',
            'owner_id' => $this->tech->id,
            'subject' => 'Accepted quote additional scope ticket',
        ]);
        $acceptedLine = TicketPlannedLine::query()->create([
            'ticket_id' => $ticket->id,
            'line_type' => 'custom',
            'source_type' => 'manual_cost',
            'section' => 'one_time_costs',
            'downstream_type' => 'one_time_order',
            'name' => 'Previously accepted implementation',
            'quantity' => 1,
            'unit' => 'pcs',
            'unit_price_ex_vat' => 2400,
            'vat_rate' => 25,
            'status' => 'converted',
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
        ]);
        $context = $this->createTicketQuoteContext($ticket, $client, $contact, 'ADD149', 'accepted');
        $acceptedLine->forceFill(['approved_quote_version_id' => $context['version']->id])->save();
        $this->createQuoteLineForPlannedLine($context['version'], $acceptedLine);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.planned-lines.store', $ticket), [
                'name' => 'Forgotten docking station',
                'quantity' => 1,
                'unit' => 'pcs',
                'unit_price_ex_vat' => 1800,
                'vat_rate' => 25,
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $oldVersion = $context['version']->refresh();
        $newVersion = $context['opportunity']->refresh()->currentQuoteVersion()->firstOrFail();
        $newLine = TicketPlannedLine::query()
            ->where('ticket_id', $ticket->id)
            ->where('name', 'Forgotten docking station')
            ->firstOrFail();

        $this->assertSame('accepted', $oldVersion->status);
        $this->assertSame('draft', $newVersion->status);
        $this->assertSame('additional_after_acceptance', $newVersion->snapshots['revision_mode']);
        $this->assertSame($oldVersion->id, $newVersion->snapshots['additional_after_accepted_quote_version_id']);
        $this->assertSame(1, $newVersion->lines()->count());
        $this->assertTrue($newVersion->lines()->get()->contains(
            fn (SalesQuoteLine $line): bool => (int) data_get($line->snapshot, 'ticket_planned_line_id') === (int) $newLine->id,
        ));
        $this->assertFalse($newVersion->lines()->get()->contains(
            fn (SalesQuoteLine $line): bool => (int) data_get($line->snapshot, 'ticket_planned_line_id') === (int) $acceptedLine->id,
        ));

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket->refresh()))
            ->assertOk()
            ->assertSee('Additional customer approval')
            ->assertSee('Accepted quote and delivery')
            ->assertSeeInOrder([
                'Additional customer approval',
                'Activity',
                'Accepted quote and delivery',
            ]);
    }

    #[Test]
    public function api_can_void_accepted_ticket_quote_before_delivery_becomes_irreversible(): void
    {
        $client = Client::factory()->create(['name' => 'Void Quote Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id]);
        $ticket = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999150',
            'owner_id' => $this->tech->id,
            'subject' => 'Accepted quote void ticket',
        ]);
        $context = $this->createTicketQuoteContext($ticket, $client, $contact, 'VOID150', 'accepted');
        $records = $this->createReservedStorageCost($ticket, 'VOID-ROUTER', 2);
        $plannedLine = TicketPlannedLine::query()->create([
            'ticket_id' => $ticket->id,
            'line_type' => 'equipment',
            'source_type' => 'storage_item',
            'source_id' => $records['item']->id,
            'storage_item_id' => $records['item']->id,
            'section' => 'equipment',
            'downstream_type' => 'equipment',
            'sku' => $records['item']->sku,
            'name' => $records['item']->name,
            'quantity' => 2,
            'unit' => 'pcs',
            'unit_price_ex_vat' => 500,
            'vat_rate' => 25,
            'status' => 'converted',
            'approved_quote_version_id' => $context['version']->id,
            'converted_cost_entry_id' => $records['entry']->id,
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
        ]);
        $this->createQuoteLineForPlannedLine($context['version'], $plannedLine);

        Sanctum::actingAs($this->tech, ['tickets.actions']);
        $this->postJson(route('api.v1.tickets.sales-quote.void', [$ticket, $context['version']]), [
            'reason' => 'Customer changed the hardware scope before picking.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'voided');

        $this->assertSame('voided', $context['version']->refresh()->status);
        $this->assertNull($context['quote']->refresh()->current_version_id);
        $this->assertNull($context['opportunity']->refresh()->current_quote_version_id);
        $this->assertNull($context['opportunity']->won_quote_version_id);
        $this->assertSame('qualified', $context['opportunity']->status);
        $this->assertSame('cancelled', $plannedLine->refresh()->status);
        $this->assertSame('released', $records['entry']->refresh()->status);
        $this->assertSame('cancelled', $records['entry']->billing_status);
        $this->assertSame('released', $records['reservation']->refresh()->status);
        $this->assertSame(0, $records['item']->refresh()->qty_reserved);
    }

    #[Test]
    public function voiding_accepted_ticket_quote_cancels_draft_purchase_need(): void
    {
        $client = Client::factory()->create(['name' => 'Void Purchase Quote Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id]);
        $ticket = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999156',
            'owner_id' => $this->tech->id,
            'subject' => 'Accepted quote void purchase ticket',
        ]);
        $context = $this->createTicketQuoteContext($ticket, $client, $contact, 'VOID156', 'accepted');
        $warehouse = StorageWarehouse::query()->create([
            'name' => 'Void Purchase Warehouse',
            'code' => 'VPUR',
            'is_active' => true,
        ]);
        $vendor = Vendor::query()->create([
            'name' => 'Void Supplier',
            'vendor_code' => 'VOID-SUP',
            'is_vendor' => true,
            'is_supplier' => true,
            'is_active' => true,
        ]);
        $item = StorageItem::query()->create([
            'warehouse_id' => $warehouse->id,
            'primary_vendor_id' => $vendor->id,
            'sku' => 'VOID-ORDER',
            'name' => 'Order-only quote item',
            'purchase_price' => 800,
            'sale_price' => 1400,
            'qty_on_hand' => 0,
            'qty_reserved' => 0,
            'can_be_ordered' => true,
            'status' => 'active',
        ]);
        $plannedLine = TicketPlannedLine::query()->create([
            'ticket_id' => $ticket->id,
            'line_type' => 'equipment',
            'source_type' => 'storage_item',
            'source_id' => $item->id,
            'storage_item_id' => $item->id,
            'section' => 'equipment',
            'downstream_type' => 'equipment',
            'sku' => $item->sku,
            'name' => $item->name,
            'quantity' => 2,
            'unit' => 'pcs',
            'unit_price_ex_vat' => 1400,
            'vat_rate' => 25,
            'status' => 'approved',
            'approved_quote_version_id' => $context['version']->id,
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
        ]);
        $this->createQuoteLineForPlannedLine($context['version'], $plannedLine);
        $purchaseOrder = PurchaseOrder::query()->create([
            'po_number' => 'PO-VOID-156',
            'vendor_id' => $vendor->id,
            'supplier_name_snapshot' => $vendor->name,
            'deliver_to_warehouse_id' => $warehouse->id,
            'status' => PurchaseOrder::STATUS_DRAFT,
            'currency' => 'NOK',
            'status_changed_at' => now(),
            'status_changed_by' => $this->tech->id,
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
        ]);
        $purchaseLine = PurchaseOrderLine::query()->create([
            'purchase_order_id' => $purchaseOrder->id,
            'item_id' => $item->id,
            'item_name_snapshot' => $item->name,
            'sku_snapshot' => $item->sku,
            'ticket_id' => $ticket->id,
            'ticket_planned_line_id' => $plannedLine->id,
            'qty_ordered' => 2,
            'qty_received' => 0,
            'qty_cancelled' => 0,
            'unit_cost' => 800,
            'tax_rate' => 25,
            'currency' => 'NOK',
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
        ]);

        Sanctum::actingAs($this->tech, ['tickets.actions']);
        $this->postJson(route('api.v1.tickets.sales-quote.void', [$ticket, $context['version']]), [
            'reason' => 'Customer removed the order-only hardware before vendor order.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'voided');

        $this->assertSame('voided', $context['version']->refresh()->status);
        $this->assertSame('cancelled', $plannedLine->refresh()->status);
        $this->assertSame(2, $purchaseLine->refresh()->qty_cancelled);
        $this->assertSame(0, $purchaseLine->qty_outstanding);
        $this->assertNotNull($purchaseLine->cancelled_at);
        $this->assertSame($this->tech->id, $purchaseLine->cancelled_by);
        $this->assertStringContainsString('Accepted Ticket quote voided', $purchaseLine->cancellation_reason);
        $this->assertSame(PurchaseOrder::STATUS_CANCELLED, $purchaseOrder->refresh()->status);
        $this->assertNotNull($purchaseOrder->cancelled_at);
    }

    #[Test]
    public function voiding_accepted_ticket_quote_is_blocked_after_irreversible_delivery(): void
    {
        $client = Client::factory()->create(['name' => 'Blocked Void Quote Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create(['client_site_id' => $site->id]);
        $ticket = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999155',
            'owner_id' => $this->tech->id,
            'subject' => 'Accepted quote blocked void ticket',
        ]);
        $context = $this->createTicketQuoteContext($ticket, $client, $contact, 'BLK155', 'accepted');
        $records = $this->createReservedStorageCost($ticket, 'VOID-BLOCK', 1);
        $records['entry']->forceFill(['status' => 'picked'])->save();
        $records['reservation']->forceFill(['status' => 'fulfilled'])->save();
        $plannedLine = TicketPlannedLine::query()->create([
            'ticket_id' => $ticket->id,
            'line_type' => 'equipment',
            'source_type' => 'storage_item',
            'source_id' => $records['item']->id,
            'storage_item_id' => $records['item']->id,
            'section' => 'equipment',
            'downstream_type' => 'equipment',
            'sku' => $records['item']->sku,
            'name' => $records['item']->name,
            'quantity' => 1,
            'unit' => 'pcs',
            'unit_price_ex_vat' => 500,
            'vat_rate' => 25,
            'status' => 'converted',
            'approved_quote_version_id' => $context['version']->id,
            'converted_cost_entry_id' => $records['entry']->id,
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
        ]);
        $this->createQuoteLineForPlannedLine($context['version'], $plannedLine);

        Sanctum::actingAs($this->tech, ['tickets.actions']);
        $this->postJson(route('api.v1.tickets.sales-quote.void', [$ticket, $context['version']]), [
            'reason' => 'Customer wants to cancel after picking.',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quote');

        $this->assertSame('accepted', $context['version']->refresh()->status);
        $this->assertSame('converted', $plannedLine->refresh()->status);
        $this->assertSame('picked', $records['entry']->refresh()->status);
        $this->assertSame('fulfilled', $records['reservation']->refresh()->status);
    }

    #[Test]
    public function tech_user_can_remove_reserved_storage_cost_and_release_picking(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999151',
            'owner_id' => $this->tech->id,
        ]);
        $records = $this->createReservedStorageCost($ticket, 'RELEASE-ROUTER', 2);
        $item = $records['item'];
        $reservation = $records['reservation'];
        $entry = $records['entry'];
        $plannedLine = TicketPlannedLine::create([
            'ticket_id' => $ticket->id,
            'line_type' => 'equipment',
            'source_type' => 'custom',
            'storage_item_id' => $item->id,
            'sku' => $item->sku,
            'name' => $item->name,
            'quantity' => 2,
            'status' => 'converted',
            'converted_cost_entry_id' => $entry->id,
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee(route('tech.tickets.cost-entries.destroy', [$ticket, $entry]), false)
            ->assertSee('id="ticketDeleteCost"', false)
            ->assertSee('Delete reservation')
            ->assertDontSee('ticket-remove-cost', false)
            ->assertSee('Set quantity to 0 to remove the reservation.');

        $this->actingAs($this->tech)
            ->delete(route('tech.tickets.cost-entries.destroy', [$ticket, $entry]))
            ->assertRedirect(route('tech.tickets.show', $ticket))
            ->assertSessionHas('success', 'Storage reservation removed and stock released.');

        $this->assertSame(0, $item->refresh()->qty_reserved);
        $this->assertSame('released', $reservation->refresh()->status);
        $this->assertSame('released', $entry->refresh()->status);
        $this->assertSame('cancelled', $entry->billing_status);
        $this->assertSame('approved', $plannedLine->refresh()->status);
        $this->assertNull($plannedLine->converted_cost_entry_id);
        $this->assertFalse(app(StorageWorkflowFacts::class)->resolve($ticket, 'storage.approved_lines_reserved')['value']);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'actor_id' => $this->tech->id,
            'type' => 'storage_reservation_released',
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertDontSee('ticketCostEntryCollapse'.$entry->id)
            ->assertSee('Storage reservation removed from Ticket and released.');

        $this->actingAs($this->tech)
            ->get(route('tech.storage.picking'))
            ->assertOk()
            ->assertDontSee('RELEASE-ROUTER');
    }

    #[Test]
    public function updating_reserved_storage_cost_to_zero_uses_the_release_flow(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999152',
            'owner_id' => $this->tech->id,
        ]);
        $records = $this->createReservedStorageCost($ticket, 'ZERO-ROUTER', 1);

        $this->actingAs($this->tech)
            ->patch(route('tech.tickets.cost-entries.update', [$ticket, $records['entry']]), [
                'quantity' => 0,
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket))
            ->assertSessionHas('success', 'Storage reservation removed and stock released.');

        $this->assertSame(0, $records['item']->refresh()->qty_reserved);
        $this->assertSame('released', $records['reservation']->refresh()->status);
        $this->assertSame('released', $records['entry']->refresh()->status);
        $this->assertSame('cancelled', $records['entry']->billing_status);
    }

    #[Test]
    public function storage_reservation_release_rejects_other_ticket_and_picked_costs(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999153',
            'owner_id' => $this->tech->id,
        ]);
        $otherTicket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999154',
            'owner_id' => $this->tech->id,
        ]);
        $records = $this->createReservedStorageCost($ticket, 'PICKED-ROUTER', 1);

        $this->actingAs($this->tech)
            ->delete(route('tech.tickets.cost-entries.destroy', [$otherTicket, $records['entry']]))
            ->assertNotFound();

        $records['item']->forceFill(['qty_reserved' => 0])->save();
        $records['reservation']->forceFill(['status' => 'fulfilled'])->save();
        $records['entry']->forceFill(['status' => 'picked'])->save();

        $this->actingAs($this->tech)
            ->delete(route('tech.tickets.cost-entries.destroy', [$ticket, $records['entry']]))
            ->assertSessionHasErrors('cost_entry');

        $this->assertSame('picked', $records['entry']->refresh()->status);
        $this->assertSame('fulfilled', $records['reservation']->refresh()->status);
        $this->assertSame(0, $records['item']->refresh()->qty_reserved);
    }

    #[Test]
    public function tech_user_can_reserve_orderable_storage_item_when_stock_is_short(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999148',
            'owner_id' => $this->tech->id,
        ]);
        $warehouse = StorageWarehouse::create([
            'name' => 'Order Warehouse',
            'code' => 'ORDER',
        ]);
        $item = StorageItem::create([
            'warehouse_id' => $warehouse->id,
            'sku' => 'ORDERABLE-PART',
            'name' => 'Orderable Part',
            'short_description' => 'Part to order for ticket.',
            'sale_price' => 249,
            'qty_on_hand' => 0,
            'qty_reserved' => 0,
            'can_be_ordered' => true,
            'status' => 'active',
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.cost-entries.store', $ticket), [
                'storage_item_id' => $item->id,
                'quantity' => 2,
                'invoice_text' => 'Part to order for ticket.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $reservation = StorageReservation::firstOrFail();

        $this->assertSame(2, $item->refresh()->qty_reserved);
        $this->assertTrue($item->needs_reorder);
        $this->assertSame(2, $item->suggested_order_qty);
        $this->assertDatabaseHas('ticket_cost_entries', [
            'ticket_id' => $ticket->id,
            'storage_item_id' => $item->id,
            'storage_reservation_id' => $reservation->id,
            'quantity' => 2,
            'status' => 'reserved',
        ]);
    }

    #[Test]
    public function not_orderable_storage_item_cannot_be_reserved_beyond_available_stock(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999149',
            'owner_id' => $this->tech->id,
        ]);
        $warehouse = StorageWarehouse::create([
            'name' => 'Limited Warehouse',
            'code' => 'LIMIT',
        ]);
        $item = StorageItem::create([
            'warehouse_id' => $warehouse->id,
            'sku' => 'LIMITED-PART',
            'name' => 'Limited Part',
            'sale_price' => 199,
            'qty_on_hand' => 1,
            'qty_reserved' => 0,
            'can_be_ordered' => false,
            'status' => 'active',
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.cost-entries.store', $ticket), [
                'storage_item_id' => $item->id,
                'quantity' => 2,
            ])
            ->assertSessionHasErrors('storage_item_id');

        $this->assertSame(0, StorageReservation::count());
        $this->assertSame(0, $item->refresh()->qty_reserved);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.cost-entries.store', $ticket), [
                'storage_item_id' => $item->id,
                'quantity' => 1,
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertSame(1, $item->refresh()->qty_reserved);
    }

    #[Test]
    public function storage_reservation_updates_allow_shortage_only_when_item_can_be_ordered(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999150',
            'owner_id' => $this->tech->id,
        ]);
        $warehouse = StorageWarehouse::create([
            'name' => 'Update Warehouse',
            'code' => 'UPDATE',
        ]);
        $item = StorageItem::create([
            'warehouse_id' => $warehouse->id,
            'sku' => 'UPDATE-PART',
            'name' => 'Update Part',
            'sale_price' => 99,
            'qty_on_hand' => 1,
            'qty_reserved' => 0,
            'can_be_ordered' => false,
            'status' => 'active',
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.cost-entries.store', $ticket), [
                'storage_item_id' => $item->id,
                'quantity' => 1,
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $entry = $ticket->costEntries()->firstOrFail();

        $this->actingAs($this->tech)
            ->patch(route('tech.tickets.cost-entries.update', [$ticket, $entry]), [
                'quantity' => 2,
            ])
            ->assertSessionHasErrors('cost_entry');

        $item->forceFill(['can_be_ordered' => true])->save();

        $this->actingAs($this->tech)
            ->patch(route('tech.tickets.cost-entries.update', [$ticket, $entry]), [
                'quantity' => 2,
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertSame(2, $item->refresh()->qty_reserved);
        $this->assertSame(2, $entry->refresh()->quantity);
    }

    #[Test]
    public function tech_user_can_add_manual_ticket_cost_without_storage_item(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999147',
            'owner_id' => $this->tech->id,
        ]);
        $warehouse = StorageWarehouse::create([
            'name' => 'Main Warehouse',
            'code' => 'MAIN',
        ]);
        $item = StorageItem::create([
            'warehouse_id' => $warehouse->id,
            'sku' => 'STOCK-ITEM',
            'name' => 'Stock Item',
            'sale_price' => 100,
            'qty_on_hand' => 5,
            'qty_reserved' => 0,
            'status' => 'active',
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.cost-entries.store', $ticket), [
                'cost_mode' => 'manual',
                'item_name' => 'Parking fee',
                'quantity' => 1,
                'unit_price_ex_vat' => 75,
                'currency' => 'NOK',
                'invoice_text' => 'Parking fee during onsite support.',
                'note' => 'Receipt stored separately.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertSame(0, StorageReservation::count());
        $this->assertSame(0, $item->refresh()->qty_reserved);
        $this->assertDatabaseHas('ticket_cost_entries', [
            'ticket_id' => $ticket->id,
            'storage_item_id' => null,
            'storage_reservation_id' => null,
            'quantity' => 1,
            'item_name' => 'Parking fee',
            'unit_price_ex_vat' => '75.00',
            'currency' => 'NOK',
            'status' => 'manual',
            'billing_status' => 'pending',
            'invoice_text' => 'Parking fee during onsite support.',
        ]);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'type' => 'manual_cost_added',
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('Manual cost')
            ->assertSee('Parking fee during onsite support.');
    }

    #[Test]
    public function ticket_show_displays_top_three_relevant_knowledge_articles(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999130',
            'subject' => 'RMM alert SMTP authentication failure',
            'description' => 'RMM reports mail relay auth rejected when sending scan to mail.',
        ]);

        foreach ([
            'SMTP authentication runbook',
            'RMM mail relay troubleshooting',
            'Scan to mail auth rejected',
            'SMTP queue monitoring',
        ] as $title) {
            Article::create([
                'title' => $title,
                'slug' => \Illuminate\Support\Str::slug($title),
                'body_markdown' => 'Steps for SMTP auth rejected errors from RMM and scan to mail.',
                'body_html' => '<p>Steps for SMTP auth rejected errors from RMM and scan to mail.</p>',
                'visibility' => 'internal',
                'status' => 'published',
                'owner_id' => $this->tech->id,
                'created_by' => $this->tech->id,
            ]);
        }

        Article::create([
            'title' => 'Draft SMTP article',
            'slug' => 'draft-smtp-article',
            'body_markdown' => 'SMTP authentication notes.',
            'body_html' => '<p>SMTP authentication notes.</p>',
            'visibility' => 'internal',
            'status' => 'draft',
            'owner_id' => $this->tech->id,
            'created_by' => $this->tech->id,
        ]);

        Article::create([
            'title' => 'Printer toner replacement',
            'slug' => 'printer-toner-replacement',
            'body_markdown' => 'Replace toner cartridge.',
            'body_html' => '<p>Replace toner cartridge.</p>',
            'visibility' => 'internal',
            'status' => 'published',
            'owner_id' => $this->tech->id,
            'created_by' => $this->tech->id,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('Knowledge')
            ->assertSee('SMTP authentication runbook')
            ->assertSee('RMM mail relay troubleshooting')
            ->assertSee('Scan to mail auth rejected')
            ->assertDontSee('SMTP queue monitoring')
            ->assertDontSee('Draft SMTP article')
            ->assertDontSee('Printer toner replacement')
            ->assertViewHas('knowledgeSuggestions', fn ($suggestions) => $suggestions->count() === 3);
    }

    #[Test]
    public function ticket_show_displays_open_task_widget_and_quick_view_modal(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999021',
        ]);
        $task = app(StoreTask::class)->handle([
            'title' => 'Follow up supplier',
            'checklist' => [
                ['title' => 'Call warehouse'],
            ],
        ], $this->tech, $ticket);
        TimeRate::create([
            'name' => 'Task modal support',
            'slug' => 'task-modal-support-test',
            'code' => 'TASK_MODAL_SUPPORT_TEST',
            'rate_type' => 'labor',
            'unit' => 'hour',
            'amount_ex_vat' => 950,
            'currency' => 'NOK',
            'applies_without_contract' => true,
            'applies_with_contract' => false,
            'is_active' => true,
            'sort_order' => 10,
        ]);
        $item = $task->checklistItems()->firstOrFail();

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('ticketTasksCollapse', false)
            ->assertSee('class="accordion-collapse collapse show"', false)
            ->assertSee('id="ticketTaskQuickCreateModalAiAssist"', false)
            ->assertSee('id="ticketTaskQuickCreateModalChecklistText"', false)
            ->assertSee('id="ticketTaskQuickCreateModalEstimatedMinutes"', false)
            ->assertSee('id="ticketTaskQuickCreateModalTicketRateKey"', false)
            ->assertSee('data-bs-target="#ticketTaskQuickViewModal'.$task->id.'"', false)
            ->assertSee(route('tech.tasks.checklist.toggle', [$task, $item]), false)
            ->assertSee('data-task-checklist-toggle-form', false)
            ->assertSee(route('tech.tasks.assign', $task), false)
            ->assertSee('name="rate_key"', false)
            ->assertSee('Task modal support')
            ->assertSee('View in Task workspace');
    }

    #[Test]
    public function tech_user_can_upload_and_download_ticket_message_attachment(): void
    {
        Storage::fake('local');

        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999020',
            'owner_id' => $this->tech->id,
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.store', $ticket), [
                'type' => 'internal_note',
                'visibility' => 'internal',
                'body' => 'Attached diagnostics.',
                'attachments' => [
                    UploadedFile::fake()->createWithContent('diagnostics.txt', 'log lines'),
                ],
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $attachment = TicketAttachment::firstOrFail();

        $this->assertSame($ticket->id, $attachment->ticket_id);
        $this->assertSame('diagnostics.txt', $attachment->filename);
        Storage::disk('local')->assertExists($attachment->path);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('diagnostics.txt');

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.attachments.download', [$ticket, $attachment]))
            ->assertOk();
    }

    #[Test]
    public function ticket_forms_only_use_active_ticket_categories(): void
    {
        $ticketCategory = Category::create([
            'name' => 'Access',
            'slug' => 'ticket-access',
            'type' => Category::TYPE_TICKET,
            'is_active' => true,
        ]);
        $generalCategory = Category::create([
            'name' => 'General Operations',
            'slug' => 'general-operations',
            'type' => null,
            'is_active' => true,
        ]);
        $documentationCategory = Category::create([
            'name' => 'Documentation Only',
            'slug' => 'documentation-only',
            'type' => 'documentation',
            'is_active' => true,
        ]);
        Category::create([
            'name' => 'Inactive Ticket Category',
            'slug' => 'inactive-ticket-category',
            'type' => Category::TYPE_TICKET,
            'is_active' => false,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.create'))
            ->assertOk()
            ->assertSee('Access')
            ->assertSee('General Operations')
            ->assertDontSee('Documentation Only')
            ->assertDontSee('Inactive Ticket Category');

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.store'), [
                'subject' => 'Wrong category type',
                'category_id' => $documentationCategory->id,
            ])
            ->assertSessionHasErrors('category_id');

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.store'), [
                'subject' => 'Right category type',
                'category_id' => $ticketCategory->id,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('tickets', [
            'subject' => 'Right category type',
            'category_id' => $ticketCategory->id,
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.store'), [
                'subject' => 'General category ticket',
                'category_id' => $generalCategory->id,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('tickets', [
            'subject' => 'General category ticket',
            'category_id' => $generalCategory->id,
        ]);
    }

    #[Test]
    public function ticket_forms_use_tag_chip_input_and_create_new_tags(): void
    {
        Tag::create([
            'name' => 'Existing Tag',
            'slug' => 'existing-tag',
            'active' => true,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.create'))
            ->assertOk()
            ->assertSee('data-ticket-tag-input', false)
            ->assertSee('list="ticketTagSuggestions"', false)
            ->assertSee('<option value="Existing Tag"></option>', false)
            ->assertDontSee('name="tag_ids[]"', false);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.store'), [
                'subject' => 'Tagged ticket',
                'tag_names' => ['Existing Tag', 'New Ticket Tag'],
            ])
            ->assertRedirect();

        $ticket = Ticket::query()->where('subject', 'Tagged ticket')->firstOrFail();

        $this->assertSame(['Existing Tag', 'New Ticket Tag'], $ticket->tags()->orderBy('name')->pluck('name')->all());
        $this->assertDatabaseHas('tags', [
            'name' => 'New Ticket Tag',
            'slug' => 'new-ticket-tag',
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.edit', $ticket))
            ->assertOk()
            ->assertSee('data-ticket-tag-input', false)
            ->assertSee('Existing Tag')
            ->assertSee('New Ticket Tag');
    }

    #[Test]
    public function create_ticket_form_scopes_contacts_and_open_tickets_to_selected_client(): void
    {
        $defaults = app(EnsureTicketDefaults::class)->handle();
        $client = Client::factory()->create(['name' => 'Acme Support']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create([
            'client_site_id' => $site->id,
            'name' => 'Ada Contact',
        ]);
        $otherContact = ClientUser::factory()->create(['name' => 'Other Contact']);

        Ticket::create([
            'ticket_key' => 'TD-2026-999001',
            'queue_id' => $defaults['queue']->id,
            'status_id' => $defaults['status']->id,
            'priority_id' => $defaults['priority']->id,
            'client_id' => $client->id,
            'owner_id' => $this->tech->id,
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
            'channel' => 'manual',
            'subject' => 'Existing open issue',
            'is_unread' => false,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.create', ['client_id' => $client->id]))
            ->assertOk()
            ->assertSee('Ada Contact')
            ->assertDontSee('Other Contact')
            ->assertSee('Existing open issue');

        $this->actingAs($this->tech)
            ->from(route('tech.tickets.create', ['client_id' => $client->id]))
            ->post(route('tech.tickets.store'), [
                'subject' => 'New issue',
                'client_id' => $client->id,
                'contact_id' => $otherContact->id,
            ])
            ->assertSessionHasErrors('contact_id');

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.store'), [
                'subject' => 'New issue',
                'client_id' => $client->id,
                'contact_id' => $contact->id,
                'owner_id' => $this->tech->id,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('tickets', [
            'subject' => 'New issue',
            'client_id' => $client->id,
            'contact_id' => $contact->id,
            'owner_id' => $this->tech->id,
            'channel' => 'manual',
        ]);
    }

    #[Test]
    public function technician_can_assign_unassigned_ticket_to_client_and_contact_from_edit_form(): void
    {
        $this->tech->givePermissionTo('client.view');
        $client = Client::factory()->create(['name' => 'Reassign Client']);
        $site = ClientSite::factory()->create([
            'client_id' => $client->id,
            'name' => 'Default Site',
            'is_default' => true,
        ]);
        $contact = ClientUser::factory()->create([
            'client_site_id' => $site->id,
            'name' => 'Reassign Contact',
            'email' => 'reassign@example.com',
        ]);
        $otherContact = ClientUser::factory()->create(['name' => 'Other Client Contact']);
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999064',
            'client_id' => null,
            'site_id' => null,
            'contact_id' => null,
            'subject' => 'Unassigned customer ticket',
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.edit', $ticket))
            ->assertOk()
            ->assertSee('Reassign Client')
            ->assertSee('Reassign Contact')
            ->assertSee('data-client-id="'.$client->id.'"', false)
            ->assertSee('const syncContactOptions', false)
            ->assertSee('contactSelect.disabled = selectedClientId ===', false);

        $this->actingAs($this->tech)
            ->from(route('tech.tickets.edit', $ticket))
            ->patch(route('tech.tickets.update', $ticket), [
                'subject' => 'Unassigned customer ticket',
                'description' => null,
                'queue_id' => $ticket->queue_id,
                'status_id' => $ticket->status_id,
                'priority_id' => $ticket->priority_id,
                'client_id' => $client->id,
                'contact_id' => $otherContact->id,
                'owner_id' => $this->tech->id,
            ])
            ->assertSessionHasErrors('contact_id');

        $this->actingAs($this->tech)
            ->patch(route('tech.tickets.update', $ticket), [
                'subject' => 'Assigned customer ticket',
                'description' => 'Client context added.',
                'queue_id' => $ticket->queue_id,
                'status_id' => $ticket->status_id,
                'priority_id' => $ticket->priority_id,
                'client_id' => $client->id,
                'contact_id' => $contact->id,
                'owner_id' => $this->tech->id,
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $ticket->refresh()->load('workContext');

        $this->assertSame($client->id, $ticket->client_id);
        $this->assertSame(WorkContextType::CLIENT, $ticket->workContext?->type);
        $this->assertSame($site->id, $ticket->site_id);
        $this->assertSame($contact->id, $ticket->contact_id);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'type' => 'client_transferred',
        ]);
    }

    #[Test]
    public function changing_ticket_client_requires_client_access_and_clears_stale_children_from_the_form(): void
    {
        $oldClient = Client::factory()->create(['name' => 'Old Ticket Client']);
        $oldSite = ClientSite::factory()->create([
            'client_id' => $oldClient->id,
            'name' => 'Old Default Site',
            'is_default' => true,
        ]);
        $oldAsset = Asset::create([
            'client_id' => $oldClient->id,
            'site_id' => $oldSite->id,
            'name' => 'Old Client Laptop',
            'type' => Asset::TYPE_LAPTOP,
        ]);
        $newClient = Client::factory()->create([
            'name' => 'Internal Tronder Data',
            'client_number' => '00000',
        ]);
        $newSite = ClientSite::factory()->create([
            'client_id' => $newClient->id,
            'name' => 'New Default Site',
            'is_default' => true,
        ]);
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999065',
            'client_id' => $oldClient->id,
            'site_id' => $oldSite->id,
            'asset_id' => $oldAsset->id,
            'subject' => 'Ticket with stale client context',
        ]);

        $transfer = [
            'subject' => 'Ticket with new client context',
            'description' => null,
            'queue_id' => $ticket->queue_id,
            'status_id' => $ticket->status_id,
            'priority_id' => $ticket->priority_id,
            'client_id' => $newClient->id,
            'site_id' => $oldSite->id,
            'asset_id' => $oldAsset->id,
            'owner_id' => $this->tech->id,
        ];
        $this->actingAs($this->tech)->patch(route('tech.tickets.update', $ticket), $transfer)->assertForbidden();
        $this->assertSame($oldClient->id, $ticket->fresh()->client_id);
        $this->tech->givePermissionTo('client.view');
        $this->actingAs($this->tech)->patch(route('tech.tickets.update', $ticket), $transfer)
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $ticket->refresh();

        $this->assertSame($newClient->id, $ticket->client_id);
        $this->assertSame($newSite->id, $ticket->site_id);
        $this->assertNull($ticket->asset_id);
    }

    #[Test]
    public function create_ticket_form_prioritizes_contact_assets_before_site_assets(): void
    {
        $client = Client::factory()->create(['name' => 'Asset Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create([
            'client_site_id' => $site->id,
            'name' => 'Asset Contact',
        ]);
        $contactAsset = Asset::create([
            'client_id' => $client->id,
            'site_id' => $site->id,
            'user_id' => $contact->id,
            'name' => 'Contact Laptop',
            'type' => Asset::TYPE_LAPTOP,
            'hostname' => 'contact-laptop',
        ]);
        Asset::create([
            'client_id' => $client->id,
            'site_id' => $site->id,
            'name' => 'Site Printer',
            'type' => Asset::TYPE_OTHER,
            'hostname' => 'site-printer',
        ]);
        $otherClient = Client::factory()->create();
        Asset::create([
            'client_id' => $otherClient->id,
            'name' => 'Other Client Server',
            'type' => Asset::TYPE_SERVER,
        ]);

        $response = $this->actingAs($this->tech)
            ->get(route('tech.tickets.create', [
                'client_id' => $client->id,
                'contact_id' => $contact->id,
            ]))
            ->assertOk()
            ->assertSee('Contact Laptop')
            ->assertSee('Site Printer')
            ->assertDontSee('Other Client Server');

        $response->assertSeeInOrder(['Contact assets', 'Contact Laptop', 'Site assets', 'Site Printer']);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.store'), [
                'subject' => 'Asset linked issue',
                'client_id' => $client->id,
                'contact_id' => $contact->id,
                'asset_id' => $contactAsset->id,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('tickets', [
            'subject' => 'Asset linked issue',
            'client_id' => $client->id,
            'site_id' => $site->id,
            'contact_id' => $contact->id,
            'asset_id' => $contactAsset->id,
        ]);
    }

    #[Test]
    public function create_ticket_form_scopes_assets_to_selected_site_without_contact(): void
    {
        $client = Client::factory()->create(['name' => 'Site Asset Client']);
        $site = ClientSite::factory()->create([
            'client_id' => $client->id,
            'name' => 'Main Office',
        ]);
        $otherSite = ClientSite::factory()->create([
            'client_id' => $client->id,
            'name' => 'Branch Office',
        ]);
        $siteAsset = Asset::create([
            'client_id' => $client->id,
            'site_id' => $site->id,
            'name' => 'Main Office Firewall',
            'type' => Asset::TYPE_FIREWALL,
        ]);
        Asset::create([
            'client_id' => $client->id,
            'site_id' => $otherSite->id,
            'name' => 'Branch Switch',
            'type' => Asset::TYPE_SWITCH,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.create', [
                'client_id' => $client->id,
                'site_id' => $site->id,
            ]))
            ->assertOk()
            ->assertSee('Main Office')
            ->assertSee('Main Office Firewall')
            ->assertDontSee('Branch Switch');

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.store'), [
                'subject' => 'Site scoped asset issue',
                'client_id' => $client->id,
                'site_id' => $site->id,
                'asset_id' => $siteAsset->id,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('tickets', [
            'subject' => 'Site scoped asset issue',
            'client_id' => $client->id,
            'site_id' => $site->id,
            'asset_id' => $siteAsset->id,
        ]);
    }

    #[Test]
    public function create_ticket_form_does_not_require_a_tech_role_to_exist(): void
    {
        $admin = User::factory()->create([
            'name' => 'Fallback Technician',
            'status' => User::STATUS_ACTIVE,
        ]);
        $admin->assignRole('Admin');
        Role::where('name', 'Tech')->delete();

        $this->actingAs($admin)
            ->get(route('tech.tickets.create'))
            ->assertOk()
            ->assertSee('Fallback Technician');
    }

    #[Test]
    public function customer_reply_requires_ticket_contact_with_email(): void
    {
        $defaults = app(EnsureTicketDefaults::class)->handle();

        $ticket = Ticket::create([
            'ticket_key' => 'TD-2026-999002',
            'queue_id' => $defaults['queue']->id,
            'status_id' => $defaults['status']->id,
            'priority_id' => $defaults['priority']->id,
            'owner_id' => $this->tech->id,
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
            'channel' => 'manual',
            'subject' => 'No contact ticket',
            'is_unread' => false,
        ]);

        $this->actingAs($this->tech)
            ->from(route('tech.tickets.show', $ticket))
            ->post(route('tech.tickets.messages.store', $ticket), [
                'type' => 'customer_reply',
                'visibility' => 'public',
                'body' => 'Customer-facing message.',
            ])
            ->assertSessionHasErrors('type');

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.store', $ticket), [
                'type' => 'internal_note',
                'visibility' => 'public',
                'body' => 'Internal note.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $message = TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->where('body', 'Internal note.')
            ->firstOrFail();
        $this->assertDatabaseHas('ticket_messages', [
            'ticket_id' => $ticket->id,
            'type' => 'internal_note',
            'visibility' => 'internal',
            'body' => 'Internal note.',
        ]);
        $this->assertArrayNotHasKey('is_solution', $message->metadata ?? []);
    }

    #[Test]
    public function technician_can_mark_internal_note_as_solution_and_notify_a_technician(): void
    {
        Queue::fake();
        $recipient = User::factory()->create([
            'name' => 'Solution Review Tech',
            'status' => User::STATUS_ACTIVE,
        ]);

        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999063',
            'client_id' => null,
            'contact_id' => null,
            'subject' => 'No contact solution ticket',
        ]);

        $response = $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('<option value="internal_note"', false)
            ->assertDontSee('<option value="internal_solution"', false)
            ->assertSee('id="mark_as_solution"', false)
            ->assertSee('Mark as solution')
            ->assertSee('Notify technician')
            ->assertSee('Add an Internal note and mark it as the solution to document the fix without sending email.');

        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="mark_as_solution"[^>]*checked/s', $response->getContent());

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.store', $ticket), [
                'type' => 'internal_note',
                'mark_as_solution' => '1',
                'notify_user_id' => $recipient->id,
                'visibility' => 'internal',
                'body' => 'Resolved locally without a customer contact.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        Queue::assertNotPushed(SendTicketReplyEmail::class);
        Queue::assertPushed(SendTicketInternalNotificationEmail::class);

        $message = TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->where('body', 'Resolved locally without a customer contact.')
            ->firstOrFail();

        $this->assertSame('internal_note', $message->type);
        $this->assertSame('internal', $message->visibility);
        $this->assertTrue((bool) ($message->metadata['is_solution'] ?? false));
        $this->assertSame(TicketAction::SEND_SOLUTION, $message->metadata['reply_intent'] ?? null);
        $this->assertSame($recipient->id, $message->metadata['notify_user_id'] ?? null);
    }

    #[Test]
    public function legacy_internal_solution_alias_remains_compatible_when_policy_allows_it(): void
    {
        Queue::fake();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999064',
            'subject' => 'Legacy internal solution compatibility',
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.store', $ticket), [
                'type' => 'internal_solution',
                'visibility' => 'public',
                'body' => 'Legacy form solution note.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        Queue::assertNotPushed(SendTicketReplyEmail::class);
        $message = $ticket->messages()->where('body', 'Legacy form solution note.')->firstOrFail();

        $this->assertSame('internal_note', $message->type);
        $this->assertSame('internal', $message->visibility);
        $this->assertTrue((bool) ($message->metadata['is_solution'] ?? false));
    }

    #[Test]
    public function solution_marked_internal_note_allows_default_workflow_to_solve_and_close_without_customer_email(): void
    {
        Queue::fake();
        app(EnsureTicketDefaults::class)->handle();

        $inProgress = TicketStatus::where('slug', 'in-progress')->firstOrFail();
        $resolved = TicketStatus::where('slug', 'resolved')->firstOrFail();
        $closed = TicketStatus::where('slug', 'closed')->firstOrFail();
        $workflow = TicketWorkflow::where('is_default', true)->firstOrFail();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999068',
            'client_id' => null,
            'contact_id' => null,
            'status_id' => $inProgress->id,
            'workflow_id' => $workflow->id,
            'subject' => 'Internal solution close ticket',
        ]);
        $resolvedTransition = TicketWorkflowTransition::where('ticket_workflow_id', $workflow->id)
            ->where('from_status_id', $inProgress->id)
            ->where('to_status_id', $resolved->id)
            ->firstOrFail();

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.store', $ticket), [
                'type' => 'internal_note',
                'mark_as_solution' => '1',
                'visibility' => 'internal',
                'body' => 'Fixed internally without notifying the customer.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        Queue::assertNotPushed(SendTicketReplyEmail::class);

        $this->assertSame($resolved->id, $ticket->fresh()->status_id);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.close', $ticket->fresh()))
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertSame($closed->id, $ticket->fresh()->status_id);
    }

    #[Test]
    public function initial_internal_note_created_with_new_ticket_cannot_be_marked_as_solution(): void
    {
        app(EnsureTicketDefaults::class)->handle();

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.store'), [
                'subject' => 'Fresh ticket needs real work',
                'description' => 'Initial problem description.',
                'channel' => 'manual',
            ])
            ->assertRedirect();

        $ticket = Ticket::query()
            ->where('subject', 'Fresh ticket needs real work')
            ->firstOrFail();
        $initialNote = $ticket->messages()
            ->where('type', 'internal_note')
            ->firstOrFail();

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.solution', [$ticket, $initialNote]))
            ->assertRedirect()
            ->assertSessionHasErrors('message');

        $this->assertFalse((bool) ($initialNote->fresh()->metadata['is_solution'] ?? false));
    }

    #[Test]
    public function existing_internal_note_can_be_marked_as_solution_when_policy_allows_it(): void
    {
        app(EnsureTicketDefaults::class)->handle();

        $inProgress = TicketStatus::where('slug', 'in-progress')->firstOrFail();
        $resolved = TicketStatus::where('slug', 'resolved')->firstOrFail();
        $workflow = TicketWorkflow::where('is_default', true)->firstOrFail();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999069',
            'status_id' => $inProgress->id,
            'workflow_id' => $workflow->id,
            'subject' => 'Internal note solution ticket',
        ]);
        $note = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'internal_note',
            'visibility' => 'internal',
            'body' => 'Existing internal remediation note.',
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.solution', [$ticket, $note]))
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertTrue((bool) ($note->fresh()->metadata['is_solution'] ?? false));
        $this->assertSame($resolved->id, $ticket->fresh()->status_id);
    }

    #[Test]
    public function solution_switch_and_legacy_alias_are_blocked_when_ticket_solution_policy_disallows_them(): void
    {
        CommonSetting::updateOrCreate(
            ['type' => 'ticket', 'name' => 'solution_policy'],
            [
                'description' => 'Ticket solution policy.',
                'json' => json_encode(['allow_internal_solution_notes' => false]),
            ]
        );
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999067',
            'client_id' => null,
            'contact_id' => null,
            'subject' => 'No contact policy ticket',
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertDontSee('<option value="internal_solution"', false)
            ->assertDontSee('id="mark_as_solution"', false)
            ->assertSee('Mark as solution for Internal notes is disabled by Ticket settings.');

        $this->actingAs($this->tech)
            ->from(route('tech.tickets.show', $ticket))
            ->post(route('tech.tickets.messages.store', $ticket), [
                'type' => 'internal_note',
                'mark_as_solution' => '1',
                'visibility' => 'internal',
                'body' => 'Forced solution switch must be rejected.',
            ])
            ->assertSessionHasErrors('mark_as_solution');

        $this->actingAs($this->tech)
            ->from(route('tech.tickets.show', $ticket))
            ->post(route('tech.tickets.messages.store', $ticket), [
                'type' => 'internal_solution',
                'visibility' => 'internal',
                'body' => 'Legacy solution alias must be rejected.',
            ])
            ->assertSessionHasErrors('type');

        $this->assertDatabaseMissing('ticket_messages', [
            'ticket_id' => $ticket->id,
            'body' => 'Forced solution switch must be rejected.',
        ]);
        $this->assertDatabaseMissing('ticket_messages', [
            'ticket_id' => $ticket->id,
            'body' => 'Legacy solution alias must be rejected.',
        ]);
    }

    #[Test]
    public function customer_reply_is_queued_for_outbound_email(): void
    {
        Queue::fake();

        $defaults = app(EnsureTicketDefaults::class)->handle();
        $client = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create([
            'client_site_id' => $site->id,
            'email' => 'contact@example.com',
        ]);

        $ticket = Ticket::create([
            'ticket_key' => 'TD-2026-999003',
            'queue_id' => $defaults['queue']->id,
            'status_id' => $defaults['status']->id,
            'priority_id' => $defaults['priority']->id,
            'client_id' => $client->id,
            'contact_id' => $contact->id,
            'owner_id' => $this->tech->id,
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
            'channel' => 'manual',
            'subject' => 'Reply queue ticket',
            'is_unread' => false,
            'portal_visible_at' => now(),
            'portal_visible_by' => $this->tech->id,
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.store', $ticket), [
                'type' => 'customer_reply',
                'visibility' => 'public',
                'body' => 'Reply body.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        Queue::assertPushed(SendTicketReplyEmail::class);
        $ticket->refresh();
        $this->assertFalse($ticket->is_unread);
        $this->assertNotNull($ticket->first_responded_at);
    }

    #[Test]
    public function ticket_reply_cc_field_suggests_only_other_contacts_for_the_ticket_client(): void
    {
        $client = Client::factory()->create(['name' => 'CC Client']);
        $alphaSite = ClientSite::factory()->create(['client_id' => $client->id, 'name' => 'Alpha Site']);
        $betaSite = ClientSite::factory()->create(['client_id' => $client->id, 'name' => 'Beta Site']);
        $ticketContact = ClientUser::factory()->create([
            'client_site_id' => $betaSite->id,
            'name' => 'Ticket Contact',
            'email' => 'ticket.contact@example.com',
        ]);
        ClientUser::factory()->create([
            'client_site_id' => $betaSite->id,
            'name' => 'Beta Contact',
            'email' => 'beta.cc@example.com',
        ]);
        ClientUser::factory()->create([
            'client_site_id' => $alphaSite->id,
            'name' => 'Alpha Contact',
            'email' => 'alpha.cc@example.com',
        ]);

        $clientContact = Contact::query()->create([
            'type' => 'person',
            'status' => 'active',
            'display_name' => 'Canonical Client Contact',
        ]);
        $clientContact->emails()->create([
            'label' => 'work',
            'email' => 'canonical.cc@example.com',
            'is_primary' => true,
        ]);
        $clientContact->relations()->create([
            'related_type' => $client->getMorphClass(),
            'related_id' => $client->id,
            'relation_type' => 'contact',
            'is_primary' => true,
        ]);

        $globalContact = Contact::query()->create([
            'type' => 'person',
            'status' => 'active',
            'display_name' => 'Global Contact',
        ]);
        $globalContact->emails()->create([
            'label' => 'work',
            'email' => 'global.cc@example.com',
            'is_primary' => true,
        ]);

        $ticket = $this->createTicket($ticketContact, [
            'ticket_key' => 'TD-2026-999043',
            'client_id' => $client->id,
            'contact_id' => $ticketContact->id,
            'subject' => 'CC suggestion ticket',
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('Other client contacts')
            ->assertSee('data-reply-email="ticket.contact@example.com"', false)
            ->assertSee('data-reply-email="beta.cc@example.com"', false)
            ->assertSee('data-cc-email="alpha.cc@example.com"', false)
            ->assertSee('data-cc-email="beta.cc@example.com"', false)
            ->assertSee('data-cc-email="canonical.cc@example.com"', false)
            ->assertDontSee('data-cc-email="ticket.contact@example.com"', false)
            ->assertDontSee('data-cc-email="global.cc@example.com"', false)
            ->assertDontSee('Global contacts')
            ->assertSeeInOrder([
                'Alpha Contact',
                'Alpha Site',
                'Beta Contact',
                'Beta Site',
                'Canonical Client Contact',
            ]);
    }

    #[Test]
    public function ticket_show_displays_customer_contact_card_with_clickable_contact_details(): void
    {
        $this->tech->givePermissionTo('client.view');

        $client = Client::factory()->create([
            'name' => 'Customer Card Client',
            'client_number' => 'C-100',
            'website' => 'customer.example',
            'billing_email' => 'billing@customer.example',
        ]);
        $site = ClientSite::factory()->create([
            'client_id' => $client->id,
            'name' => 'Main Office',
            'address' => 'Serviceveien 1',
            'zip' => '1234',
            'city' => 'Oslo',
        ]);
        $contact = Contact::query()->create([
            'type' => 'person',
            'status' => 'active',
            'display_name' => 'Ada Lovelace',
        ]);
        $contact->emails()->create([
            'label' => 'support',
            'email' => 'support@customer.example',
            'is_primary' => true,
        ]);
        $contact->phones()->create([
            'label' => 'mobile',
            'phone' => '+47 11 22 33 44',
            'is_primary' => true,
        ]);
        $ticketContact = ClientUser::factory()->create([
            'client_site_id' => $site->id,
            'contact_id' => $contact->id,
            'role' => 'IT manager',
            'name' => 'Ada Lovelace',
            'email' => 'ada@customer.example',
            'phone' => '+47 99 88 77 66',
        ]);
        $ticket = $this->createTicket($ticketContact, [
            'ticket_key' => 'TD-2026-999044',
            'client_id' => $client->id,
            'site_id' => $site->id,
            'contact_id' => $ticketContact->id,
            'subject' => 'Customer card ticket',
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('id="ticketOperationalContext"', false)
            ->assertSeeInOrder([
                'Assigned to', $this->tech->name,
                'Customer', 'Customer Card Client',
                'Contact', 'Ada Lovelace',
            ])
            ->assertSee('Customer Card Client')
            ->assertSee('C-100')
            ->assertSee('href="https://customer.example"', false)
            ->assertSee('mailto:billing@customer.example', false)
            ->assertSee('Ada Lovelace')
            ->assertSee('IT manager')
            ->assertSee('tel:+4799887766', false)
            ->assertSee('tel:+4711223344', false)
            ->assertSee('mailto:ada@customer.example', false)
            ->assertSee('mailto:support@customer.example', false)
            ->assertSee(route('tech.clients.show', $client), false)
            ->assertSee('aria-label="Open customer Customer Card Client"', false)
            ->assertSee(route('tech.clients.user.show', $ticketContact), false)
            ->assertSee('aria-label="Open contact Ada Lovelace"', false)
            ->assertSee(route('tech.clients.sites.show', $site), false)
            ->assertSee('Serviceveien 1')
            ->assertSee('1234 Oslo')
            ->assertSee('ticketCustomerHeading', false)
            ->assertSee('ticketDetailsHeading', false);
    }

    #[Test]
    public function ticket_show_renders_client_context_as_text_without_client_view_permission(): void
    {
        $client = Client::factory()->create(['name' => 'Restricted Customer']);
        $site = ClientSite::factory()->create([
            'client_id' => $client->id,
            'name' => 'Restricted Site',
        ]);
        $ticketContact = ClientUser::factory()->create([
            'client_site_id' => $site->id,
            'name' => 'Restricted Contact',
        ]);
        $ticket = $this->createTicket($ticketContact, [
            'ticket_key' => 'TD-2026-999045',
            'client_id' => $client->id,
            'site_id' => $site->id,
            'contact_id' => $ticketContact->id,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('id="ticketOperationalContext"', false)
            ->assertSee('Restricted Customer')
            ->assertSee('Restricted Contact')
            ->assertSee('Restricted Site')
            ->assertDontSee(route('tech.clients.show', $client), false)
            ->assertDontSee(route('tech.clients.user.show', $ticketContact), false)
            ->assertDontSee(route('tech.clients.sites.show', $site), false);
    }

    #[Test]
    public function ticket_show_displays_explicit_operational_identity_fallbacks(): void
    {
        $client = Client::factory()->create(['name' => 'Client Without Contact']);
        $clientTicket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999046',
            'client_id' => $client->id,
            'contact_id' => null,
            'owner_id' => null,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $clientTicket))
            ->assertOk()
            ->assertSeeInOrder([
                'Assigned to', 'Unassigned',
                'Customer', 'Client Without Contact',
                'Contact', 'No contact',
            ]);

        $internalTicket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999047',
            'client_id' => null,
            'contact_id' => null,
            'work_context_id' => app(ResolveWorkContext::class)->internal()->id,
            'subject' => 'Imported customer name is not identity',
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $internalTicket))
            ->assertOk()
            ->assertSeeInOrder([
                'Customer', 'Internal work',
                'Contact', 'No contact',
            ]);

        $unscopedTicket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999048',
            'client_id' => null,
            'contact_id' => null,
            'work_context_id' => null,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $unscopedTicket))
            ->assertOk()
            ->assertSeeInOrder([
                'Customer', 'No customer',
                'Contact', 'No contact',
            ]);
    }

    #[Test]
    public function tech_user_can_mark_ticket_as_read(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999109',
            'is_unread' => true,
        ]);
        $message = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => null,
            'author_type' => 'contact',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'Customer replied.',
            'read_at' => null,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('ticketReplyShortcut')
            ->assertSee('Reply')
            ->assertSee('Mark as read');

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.read', $ticket))
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertFalse($ticket->fresh()->is_unread);
        $this->assertNotNull($message->fresh()->read_at);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'actor_id' => $this->tech->id,
            'type' => 'marked_read',
            'message' => 'Ticket marked as read.',
        ]);
    }

    #[Test]
    public function tech_user_can_mark_single_customer_reply_as_read(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999115',
            'is_unread' => true,
        ]);
        $firstMessage = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => null,
            'author_type' => 'contact',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'First unread reply.',
            'read_at' => null,
        ]);
        $secondMessage = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => null,
            'author_type' => 'contact',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'Second unread reply.',
            'read_at' => null,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee(route('tech.tickets.messages.read', [$ticket, $firstMessage]), false)
            ->assertSee(route('tech.tickets.messages.read', [$ticket, $secondMessage]), false);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.read', [$ticket, $firstMessage]))
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertNotNull($firstMessage->fresh()->read_at);
        $this->assertNull($secondMessage->fresh()->read_at);
        $this->assertTrue($ticket->fresh()->is_unread);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.read', [$ticket, $secondMessage]))
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertFalse($ticket->fresh()->is_unread);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'actor_id' => $this->tech->id,
            'type' => 'message_marked_read',
            'message' => 'Ticket reply marked as read.',
        ]);
    }

    #[Test]
    public function tech_user_can_update_ticket_lifecycle_fields(): void
    {
        Notification::fake();
        $ticket = $this->createTicket(null, ['ticket_key' => 'TD-2026-999110']);
        $resolved = TicketStatus::where('slug', 'resolved')->firstOrFail();
        $high = TicketPriority::where('slug', 'high')->firstOrFail();
        $category = Category::create([
            'name' => 'Access',
            'slug' => 'access',
            'is_active' => true,
            'type' => Category::TYPE_TICKET,
        ]);
        $newOwner = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $newOwner->assignRole('Tech');
        $solution = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'Use this answer to fix the issue.',
            'metadata' => ['is_solution' => true],
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('Edit ticket');

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.edit', $ticket))
            ->assertOk()
            ->assertViewIs('ticket::Tech.Tickets.edit')
            ->assertSee('Ticket text')
            ->assertSee('Lifecycle')
            ->assertSee('Access');

        $this->actingAs($this->tech)
            ->patch(route('tech.tickets.update', $ticket), [
                'subject' => 'Updated lifecycle subject',
                'description' => 'Updated description text.',
                'queue_id' => $ticket->queue_id,
                'status_id' => $resolved->id,
                'priority_id' => $high->id,
                'category_id' => $category->id,
                'owner_id' => $newOwner->id,
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $ticket->refresh();

        $this->assertSame('Updated lifecycle subject', $ticket->subject);
        $this->assertSame('Updated description text.', $ticket->description);
        $this->assertSame($resolved->id, $ticket->status_id);
        $this->assertSame($high->id, $ticket->priority_id);
        $this->assertSame($category->id, $ticket->category_id);
        $this->assertSame($newOwner->id, $ticket->owner_id);
        $this->assertNotNull($ticket->resolved_at);
        $this->assertNull($ticket->closed_at);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'actor_id' => $this->tech->id,
            'type' => 'fields_updated',
            'message' => 'Ticket fields updated.',
        ]);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'actor_id' => $this->tech->id,
            'type' => 'status_changed',
            'message' => 'Ticket status changed to Resolved.',
        ]);
    }

    #[Test]
    public function technician_can_explicitly_unassign_ticket_from_edit_form(): void
    {
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999112',
            'owner_id' => $this->tech->id,
            'subject' => 'Explicit unassign ticket',
        ]);

        $this->actingAs($this->tech)
            ->patch(route('tech.tickets.update', $ticket), [
                'subject' => 'Explicit unassign ticket updated',
                'description' => $ticket->description,
                'queue_id' => $ticket->queue_id,
                'status_id' => $ticket->status_id,
                'priority_id' => $ticket->priority_id,
                'category_id' => $ticket->category_id,
                'owner_id' => null,
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertNull($ticket->fresh()->owner_id);
    }

    #[Test]
    public function tech_user_can_close_ticket_with_lifecycle_timestamps(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        $resolved = TicketStatus::where('slug', 'resolved')->firstOrFail();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999111',
            'status_id' => $resolved->id,
            'resolved_at' => now(),
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('Close');

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.close', $ticket))
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $ticket->refresh();

        $this->assertTrue($ticket->status->is_closed);
        $this->assertNotNull($ticket->resolved_at);
        $this->assertNotNull($ticket->closed_at);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'actor_id' => $this->tech->id,
            'type' => 'status_changed',
            'message' => 'Ticket status changed to Closed.',
        ]);
    }

    #[Test]
    public function admin_can_open_ticket_workflows_and_default_workflow_is_created(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');

        $this->actingAs($admin)
            ->get(route('tech.admin.settings.tickets.workflows'))
            ->assertOk()
            ->assertViewIs('ticket::Admin.Settings.workflows.index')
            ->assertSee('Default Ticket Workflow');

        $this->actingAs($admin)
            ->get(route('tech.admin.settings.tickets.workflows.create'))
            ->assertOk()
            ->assertSee('1. Workflow steps')
            ->assertSee('Add next step')
            ->assertSee('Next-step buttons')
            ->assertDontSee('Reporting status for new step')
            ->assertSee('Requirement groups')
            ->assertSee('Available actions')
            ->assertSee('Add action')
            ->assertSee('Actions not added inherit normal permission-aware behavior.')
            ->assertSee('2. Escalate Ticket paths');

        $workflow = TicketWorkflow::where('is_default', true)->firstOrFail();

        $this->assertGreaterThan(0, $workflow->states()->count());
        $this->assertGreaterThan(0, $workflow->transitions()->count());
    }

    #[Test]
    public function ticket_show_displays_available_workflow_transitions(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999035',
            'status_id' => TicketStatus::where('slug', 'new')->firstOrFail()->id,
            'workflow_id' => TicketWorkflow::where('is_default', true)->firstOrFail()->id,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSeeHtml('data-ticket-workflow-step')
            ->assertSeeHtml('class="ticket-workflow__track"')
            ->assertSeeHtml('class="ticket-workflow__step is-current"')
            ->assertSeeHtml('data-bs-toggle="popover"')
            ->assertSeeHtml('aria-current="step"')
            ->assertSee('Next step')
            ->assertSee('Start work')
            ->assertSee('Add cost/item')
            ->assertDontSee('Quote and customer approval')
            ->assertDontSeeHtml('class="card mb-3 border-primary-subtle"');
    }

    #[Test]
    public function workflow_transition_route_changes_ticket_status_when_allowed(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        $new = TicketStatus::where('slug', 'new')->firstOrFail();
        $inProgress = TicketStatus::where('slug', 'in-progress')->firstOrFail();
        $workflow = TicketWorkflow::where('is_default', true)->firstOrFail();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999036',
            'status_id' => $new->id,
            'workflow_id' => $workflow->id,
        ]);
        $transition = TicketWorkflowTransition::where('ticket_workflow_id', $workflow->id)
            ->where('from_status_id', $new->id)
            ->where('to_status_id', $inProgress->id)
            ->firstOrFail();

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.workflow.transition', [$ticket, $transition]))
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertSame($inProgress->id, $ticket->fresh()->status_id);
        $this->assertSame(1, $ticket->events()->where('type', 'status_changed')->count());
    }

    #[Test]
    public function workflow_blocks_status_changes_without_transition(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        $new = TicketStatus::where('slug', 'new')->firstOrFail();
        $waiting = TicketStatus::where('slug', 'waiting-customer')->firstOrFail();
        $workflow = TicketWorkflow::where('is_default', true)->firstOrFail();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999037',
            'status_id' => $new->id,
            'workflow_id' => $workflow->id,
        ]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        app(\App\Modules\Ticket\Actions\ChangeTicketStatus::class)->handle($ticket, $waiting, $this->tech);
    }

    #[Test]
    public function workflow_blocks_solved_transition_until_response_is_marked_as_solution(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        $new = TicketStatus::where('slug', 'new')->firstOrFail();
        $inProgress = TicketStatus::where('slug', 'in-progress')->firstOrFail();
        $resolved = TicketStatus::where('slug', 'resolved')->firstOrFail();
        $workflow = TicketWorkflow::where('is_default', true)->firstOrFail();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999038',
            'status_id' => $new->id,
            'workflow_id' => $workflow->id,
        ]);
        $transition = TicketWorkflowTransition::where('ticket_workflow_id', $workflow->id)
            ->where('from_status_id', $new->id)
            ->where('to_status_id', $resolved->id)
            ->firstOrFail();
        $transition->forceFill(['requires_response' => false, 'requires_resolution' => true])->save();
        \App\Modules\Ticket\Models\TicketWorkflowState::query()
            ->where('ticket_workflow_id', $workflow->id)
            ->where('ticket_status_id', $resolved->id)
            ->update(['requires_response' => false, 'requires_resolution' => true]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.workflow.transition', [$ticket, $transition]))
            ->assertSessionHasErrors('status_id');

        $response = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'This fixes the issue.',
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.workflow.transition', [$ticket, $transition]))
            ->assertSessionHasErrors('status_id');

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.solution', [$ticket, $response]))
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertSame($inProgress->id, $ticket->fresh()->status_id);
        $this->assertTrue((bool) $response->fresh()->metadata['is_solution']);

        $progressTransition = TicketWorkflowTransition::where('ticket_workflow_id', $workflow->id)
            ->where('from_status_id', $inProgress->id)
            ->where('to_status_id', $resolved->id)
            ->firstOrFail();
        $this->actingAs($this->tech)
            ->post(route('tech.tickets.workflow.transition', [$ticket->fresh(), $progressTransition]))
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertSame($resolved->id, $ticket->fresh()->status_id);
    }

    #[Test]
    public function workflow_solution_requirement_respects_internal_solution_policy(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        $new = TicketStatus::where('slug', 'new')->firstOrFail();
        $resolved = TicketStatus::where('slug', 'resolved')->firstOrFail();
        $workflow = TicketWorkflow::where('is_default', true)->firstOrFail();
        $transition = TicketWorkflowTransition::where('ticket_workflow_id', $workflow->id)
            ->where('from_status_id', $new->id)
            ->where('to_status_id', $resolved->id)
            ->firstOrFail();
        $transition->forceFill(['requires_response' => false, 'requires_resolution' => true])->save();
        \App\Modules\Ticket\Models\TicketWorkflowState::query()
            ->where('ticket_workflow_id', $workflow->id)
            ->where('ticket_status_id', $resolved->id)
            ->update(['requires_response' => false, 'requires_resolution' => true]);
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-9990672',
            'status_id' => $new->id,
            'workflow_id' => $workflow->id,
        ]);

        TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'internal_note',
            'visibility' => 'internal',
            'body' => 'Internal remediation completed.',
            'metadata' => ['is_solution' => true],
        ]);

        CommonSetting::updateOrCreate(
            ['type' => 'ticket', 'name' => 'solution_policy'],
            [
                'description' => 'Ticket solution policy.',
                'json' => json_encode(['allow_internal_solution_notes' => false]),
            ]
        );

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.workflow.transition', [$ticket, $transition]))
            ->assertSessionHasErrors('status_id');

        CommonSetting::updateOrCreate(
            ['type' => 'ticket', 'name' => 'solution_policy'],
            [
                'description' => 'Ticket solution policy.',
                'json' => json_encode(['allow_internal_solution_notes' => true]),
            ]
        );

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.workflow.transition', [$ticket, $transition]))
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertSame($resolved->id, $ticket->fresh()->status_id);
    }

    #[Test]
    public function workflow_auto_advance_after_solution_does_not_close_ticket(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        $new = TicketStatus::where('slug', 'new')->firstOrFail();
        $inProgress = TicketStatus::where('slug', 'in-progress')->firstOrFail();
        $resolved = TicketStatus::where('slug', 'resolved')->firstOrFail();
        $closed = TicketStatus::where('slug', 'closed')->firstOrFail();
        $workflow = TicketWorkflow::where('is_default', true)->firstOrFail();
        TicketWorkflowTransition::where('ticket_workflow_id', $workflow->id)
            ->where('from_status_id', $resolved->id)
            ->where('to_status_id', $closed->id)
            ->firstOrFail()
            ->forceFill(['requires_resolution' => true])
            ->save();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999044',
            'status_id' => $new->id,
            'workflow_id' => $workflow->id,
        ]);
        $response = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'This fixes the issue.',
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.solution', [$ticket, $response]))
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $ticket->refresh();

        $this->assertSame($inProgress->id, $ticket->status_id);
        $this->assertNull($ticket->closed_at);
    }

    #[Test]
    public function workflow_blocks_knowledge_required_transition_until_documentation_follow_up_exists(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        $new = TicketStatus::where('slug', 'new')->firstOrFail();
        $progress = TicketStatus::where('slug', 'in-progress')->firstOrFail();
        $workflow = TicketWorkflow::where('is_default', true)->firstOrFail();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999045',
            'status_id' => $new->id,
            'workflow_id' => $workflow->id,
        ]);
        $transition = TicketWorkflowTransition::where('ticket_workflow_id', $workflow->id)
            ->where('from_status_id', $new->id)
            ->where('to_status_id', $progress->id)
            ->firstOrFail();
        $transition->forceFill(['requires_knowledge_update' => true])->save();

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.workflow.transition', [$ticket, $transition]))
            ->assertSessionHasErrors('status_id');

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.documentation-request', $ticket), [
                'reason' => 'Document the known fix for this category.',
            ])
            ->assertRedirect(route('tech.tickets.show', $ticket))
            ->assertSessionHas('success', 'Documentation follow-up was created.');

        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'actor_id' => $this->tech->id,
            'type' => 'documentation_requested',
            'message' => 'Document the known fix for this category.',
        ]);

        $this->assertDatabaseHas('knowledge_documentation_requests', [
            'ticket_id' => $ticket->id,
            'requested_by' => $this->tech->id,
            'status' => 'open',
            'reason' => 'Document the known fix for this category.',
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.workflow.transition', [$ticket->fresh(), $transition]))
            ->assertRedirect(route('tech.tickets.show', $ticket));

        $this->assertSame($progress->id, $ticket->fresh()->status_id);
    }

    #[Test]
    public function workflow_does_not_allow_closing_before_solved_state(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        $new = TicketStatus::where('slug', 'new')->firstOrFail();
        $closed = TicketStatus::where('slug', 'closed')->firstOrFail();
        $workflow = TicketWorkflow::where('is_default', true)->firstOrFail();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999039',
            'status_id' => $new->id,
            'workflow_id' => $workflow->id,
        ]);

        $this->assertFalse(TicketWorkflowTransition::where('ticket_workflow_id', $workflow->id)
            ->where('from_status_id', $new->id)
            ->where('to_status_id', $closed->id)
            ->where('is_active', true)
            ->exists());

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.close', $ticket))
            ->assertSessionHasErrors('status_id');

        $this->assertSame($new->id, $ticket->fresh()->status_id);
    }

    #[Test]
    public function workflow_can_disable_manual_transition_and_allow_action_trigger(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        $new = TicketStatus::where('slug', 'new')->firstOrFail();
        $inProgress = TicketStatus::where('slug', 'in-progress')->firstOrFail();
        $workflow = TicketWorkflow::where('is_default', true)->firstOrFail();
        $transition = TicketWorkflowTransition::where('ticket_workflow_id', $workflow->id)
            ->where('from_status_id', $new->id)
            ->where('to_status_id', $inProgress->id)
            ->firstOrFail();
        $transition->forceFill([
            'manual_enabled' => false,
            'trigger_actions' => [TicketAction::ADD_INTERNAL_NOTE],
        ])->save();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999040',
            'status_id' => $new->id,
            'workflow_id' => $workflow->id,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertDontSee('Start work');

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.workflow.transition', [$ticket, $transition]))
            ->assertSessionHasErrors('status_id');

        app(AddTicketMessage::class)->handle($ticket->fresh(), [
            'type' => 'internal_note',
            'visibility' => 'internal',
            'body' => 'Started triage.',
        ], $this->tech);

        $this->assertSame($inProgress->id, $ticket->fresh()->status_id);
    }

    #[Test]
    public function customer_reply_intent_controls_workflow_action_trigger(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        $inProgress = TicketStatus::where('slug', 'in-progress')->firstOrFail();
        $waiting = TicketStatus::where('slug', 'waiting-customer')->firstOrFail();
        $workflow = TicketWorkflow::where('is_default', true)->firstOrFail();
        TicketWorkflowTransition::where('ticket_workflow_id', $workflow->id)
            ->where('from_status_id', $inProgress->id)
            ->where('to_status_id', $waiting->id)
            ->firstOrFail()
            ->forceFill(['trigger_actions' => [TicketAction::REQUEST_CUSTOMER_INPUT]])
            ->save();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999041',
            'status_id' => $inProgress->id,
            'workflow_id' => $workflow->id,
        ]);

        app(AddTicketMessage::class)->handle($ticket->fresh(), [
            'type' => 'customer_reply',
            'visibility' => 'public',
            'reply_intent' => TicketAction::CUSTOMER_UPDATE,
            'body' => 'We are still working on this.',
        ], $this->tech);

        $this->assertSame($inProgress->id, $ticket->fresh()->status_id);

        app(AddTicketMessage::class)->handle($ticket->fresh(), [
            'type' => 'customer_reply',
            'visibility' => 'public',
            'reply_intent' => TicketAction::REQUEST_CUSTOMER_INPUT,
            'body' => 'Can you send the screenshot?',
        ], $this->tech);

        $this->assertSame($waiting->id, $ticket->fresh()->status_id);
    }

    #[Test]
    public function admin_can_create_ticket_workflow_with_states_and_transitions(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');
        app(EnsureTicketDefaults::class)->handle();
        $new = TicketStatus::where('slug', 'new')->firstOrFail();
        $progress = TicketStatus::where('slug', 'in-progress')->firstOrFail();
        $closed = TicketStatus::where('slug', 'closed')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('tech.admin.settings.tickets.workflows.create'))
            ->assertOk()
            ->assertViewIs('ticket::Admin.Settings.workflows.form')
            ->assertSee('Create Ticket Workflow');

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.workflows.store'), [
                'name' => 'Escalation Workflow',
                'slug' => 'escalation-workflow',
                'description' => 'Workflow for escalated tickets.',
                'is_active' => '1',
                'is_default' => '0',
                'sort_order' => 20,
                'states' => [
                    $new->id => ['enabled' => '1', 'name' => 'New', 'is_initial' => '1', 'sort_order' => 10],
                    $progress->id => ['enabled' => '1', 'name' => 'Working', 'sort_order' => 20],
                    $closed->id => ['enabled' => '1', 'name' => 'Closed', 'is_terminal' => '1', 'sort_order' => 30],
                ],
                'transitions' => [
                    ['enabled' => '1', 'from_status_id' => $new->id, 'to_status_id' => $progress->id, 'label' => 'Start escalation', 'sort_order' => 10],
                    ['enabled' => '1', 'from_status_id' => $progress->id, 'to_status_id' => $closed->id, 'label' => 'Close escalation', 'requires_resolution' => '1', 'sort_order' => 20],
                ],
            ])
            ->assertRedirect();

        $workflow = TicketWorkflow::where('slug', 'escalation-workflow')->firstOrFail();

        $this->assertSame(3, $workflow->states()->count());
        $this->assertSame(2, $workflow->transitions()->count());
        $this->assertDatabaseHas('ticket_workflow_transitions', [
            'ticket_workflow_id' => $workflow->id,
            'from_status_id' => $progress->id,
            'to_status_id' => $closed->id,
            'requires_resolution' => true,
        ]);
    }

    #[Test]
    public function admin_can_edit_ticket_workflow_and_replace_transitions(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');
        app(EnsureTicketDefaults::class)->handle();
        $new = TicketStatus::where('slug', 'new')->firstOrFail();
        $progress = TicketStatus::where('slug', 'in-progress')->firstOrFail();
        $waiting = TicketStatus::where('slug', 'waiting-customer')->firstOrFail();
        $workflow = TicketWorkflow::where('is_default', true)->firstOrFail();

        $this->actingAs($admin)
            ->get(route('tech.admin.settings.tickets.workflows.edit', $workflow))
            ->assertOk()
            ->assertViewIs('ticket::Admin.Settings.workflows.form')
            ->assertSee('Edit Ticket Workflow');

        $this->actingAs($admin)
            ->put(route('tech.admin.settings.tickets.workflows.update', $workflow), [
                'name' => 'Updated Default Workflow',
                'slug' => $workflow->slug,
                'description' => 'Updated workflow text.',
                'is_active' => '1',
                'is_default' => '1',
                'sort_order' => 10,
                'states' => [
                    $new->id => ['enabled' => '1', 'name' => 'New', 'is_initial' => '1', 'sort_order' => 10],
                    $progress->id => ['enabled' => '1', 'name' => 'Working', 'sort_order' => 20],
                    $waiting->id => ['enabled' => '1', 'name' => 'Waiting', 'sort_order' => 30],
                ],
                'transitions' => [
                    ['enabled' => '1', 'from_status_id' => $new->id, 'to_status_id' => $progress->id, 'label' => 'Start work', 'sort_order' => 10],
                    ['enabled' => '1', 'from_status_id' => $progress->id, 'to_status_id' => $waiting->id, 'label' => 'Wait', 'requires_note' => '1', 'sort_order' => 20],
                ],
            ])
            ->assertRedirect(route('tech.admin.settings.tickets.workflows.edit', $workflow));

        $workflow->refresh();

        $this->assertSame('Updated Default Workflow', $workflow->name);
        $this->assertSame(3, $workflow->states()->count());
        $this->assertSame(2, $workflow->transitions()->count());
        $this->assertDatabaseHas('ticket_workflow_transitions', [
            'ticket_workflow_id' => $workflow->id,
            'from_status_id' => $progress->id,
            'to_status_id' => $waiting->id,
            'requires_note' => true,
        ]);
    }

    #[Test]
    public function ticket_show_displays_latest_outbound_email_status_per_customer_reply(): void
    {
        $contact = ClientUser::factory()->create([
            'name' => 'Ada Contact',
            'email' => 'ada@example.com',
        ]);
        $ticket = $this->createTicket($contact, ['ticket_key' => 'TD-2026-999104']);
        $message = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'Visible reply.',
        ]);

        EmailLog::create([
            'direction' => 'outbound',
            'scope' => 'tickets',
            'level' => 'info',
            'code' => 'TICKET_EMAIL_SENT',
            'message' => 'Ticket reply email sent.',
            'context_json' => ['ticket_message_id' => $message->id],
            'rfc_message_id' => '<show-status@example.com>',
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('Technician reply')
            ->assertSee($this->tech->name)
            ->assertSee('Visible reply.')
            ->assertSee('SMTP accepted')
            ->assertSee('Ticket reply email sent.')
            ->assertSee('&lt;show-status@example.com&gt;', false);
    }

    #[Test]
    public function send_ticket_reply_email_job_renders_template_and_logs_success(): void
    {
        $defaults = app(EnsureTicketDefaults::class)->handle();
        $client = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create([
            'client_site_id' => $site->id,
            'name' => 'Ada Contact',
            'email' => 'ada@example.com',
        ]);
        $account = EmailAccount::create($this->emailAccountData([
            'address' => 'support@example.com',
            'defaults_for' => ['tickets'],
        ]));
        EmailTemplate::create([
            'scope' => 'tickets',
            'key' => 'ticket_reply',
            'name' => 'Ticket reply',
            'subject' => '[{{ ticket_key }}] {{ ticket_subject }}',
            'body_html' => '<p>{{ message_body }}</p>',
            'body_text' => '{{ message_body }}',
            'variables' => ['ticket_key', 'ticket_subject', 'contact_name', 'message_body', 'technician_name'],
            'is_default' => true,
            'is_active' => true,
        ]);

        $ticket = Ticket::create([
            'ticket_key' => 'TD-2026-999004',
            'queue_id' => $defaults['queue']->id,
            'status_id' => $defaults['status']->id,
            'priority_id' => $defaults['priority']->id,
            'client_id' => $client->id,
            'contact_id' => $contact->id,
            'owner_id' => $this->tech->id,
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
            'channel' => 'manual',
            'subject' => 'SMTP job ticket',
            'is_unread' => false,
        ]);
        $message = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'Rendered reply.',
        ]);

        $this->mock(SmtpAccountMailer::class, function ($mock) use ($account) {
            $mock->shouldReceive('generateMessageId')->once()->andReturn('<reserved-ticket-reply@example.com>');
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(fn ($resolvedAccount, $toEmail, $toName, $subject, $html, $text, $attachments = []) => $resolvedAccount->is($account)
                    && $toEmail === 'ada@example.com'
                    && $toName === 'Ada Contact'
                    && $subject === '[TD-2026-999004] SMTP job ticket'
                    && str_contains($html, '<p>Rendered reply.</p>')
                    && str_contains($html, '--- Please reply above this line ---')
                    && str_contains($text, 'Rendered reply.')
                    && str_contains($text, '--- Please reply above this line ---')
                    && $attachments === []
                )
                ->andReturn('<message-id@example.com>');
        });

        app(SendTicketReplyEmail::class, ['ticketMessageId' => $message->id])->handle(
            app(\App\Modules\Email\Services\DefaultEmailAccountResolver::class),
            app(\App\Modules\Email\Services\EmailTemplateRenderer::class),
            app(SmtpAccountMailer::class)
        );

        $this->assertDatabaseHas('email_logs', [
            'direction' => 'outbound',
            'account_id' => $account->id,
            'scope' => 'tickets',
            'level' => 'info',
            'code' => 'TICKET_EMAIL_SENT',
            'rfc_message_id' => '<message-id@example.com>',
        ]);
        $this->assertDatabaseCount('email_logs', 1);
        $this->assertNotNull(EmailLog::query()->sole()->idempotency_key);
    }

    #[Test]
    public function send_ticket_reply_email_job_sends_ticket_message_attachments(): void
    {
        Storage::fake('local');

        $client = Client::factory()->create(['name' => 'Attachment Mail Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create([
            'client_site_id' => $site->id,
            'name' => 'Attachment Contact',
            'email' => 'attach@example.com',
        ]);
        $account = EmailAccount::create($this->emailAccountData([
            'address' => 'support-attachments@example.com',
            'defaults_for' => ['tickets'],
        ]));
        EmailTemplate::create($this->ticketReplyTemplateData());

        $ticket = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999024',
            'client_id' => $client->id,
            'contact_id' => $contact->id,
            'subject' => 'Attachment reply ticket',
        ]);
        $message = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'See attachment.',
        ]);
        Storage::disk('local')->put('ticket/attachments/test/report.txt', 'report body');
        TicketAttachment::create([
            'ticket_id' => $ticket->id,
            'ticket_message_id' => $message->id,
            'uploaded_by' => $this->tech->id,
            'source' => 'upload',
            'filename' => 'report.txt',
            'original_filename' => 'report.txt',
            'content_type' => 'text/plain',
            'size_bytes' => 11,
            'disk' => 'local',
            'path' => 'ticket/attachments/test/report.txt',
            'checksum_sha1' => sha1('report body'),
        ]);

        $this->mock(SmtpAccountMailer::class, function ($mock) use ($account) {
            $mock->shouldReceive('generateMessageId')->once()->andReturn('<reserved-ticket-reply@example.com>');
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(fn ($resolvedAccount, $toEmail, $toName, $subject, $html, $text, $attachments) => $resolvedAccount->is($account)
                    && $toEmail === 'attach@example.com'
                    && $toName === 'Attachment Contact'
                    && $subject === '[TD-2026-999024] Attachment reply ticket'
                    && count($attachments) === 1
                    && $attachments[0]['filename'] === 'report.txt'
                    && $attachments[0]['content_type'] === 'text/plain'
                    && is_file($attachments[0]['path'])
                )
                ->andReturn('<attachment-message@example.com>');
        });

        app(SendTicketReplyEmail::class, ['ticketMessageId' => $message->id])->handle(
            app(\App\Modules\Email\Services\DefaultEmailAccountResolver::class),
            app(\App\Modules\Email\Services\EmailTemplateRenderer::class),
            app(SmtpAccountMailer::class)
        );

        $this->assertDatabaseHas('email_logs', [
            'direction' => 'outbound',
            'account_id' => $account->id,
            'scope' => 'tickets',
            'level' => 'info',
            'code' => 'TICKET_EMAIL_SENT',
            'rfc_message_id' => '<attachment-message@example.com>',
        ]);
    }

    #[Test]
    public function send_ticket_reply_email_job_uses_selected_reply_contact_and_cc(): void
    {
        $client = Client::factory()->create(['name' => 'Reply Routing Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $ticketContact = ClientUser::factory()->create([
            'client_site_id' => $site->id,
            'name' => 'Wrong Contact',
            'email' => 'wrong@example.com',
        ]);
        $replyContact = ClientUser::factory()->create([
            'client_site_id' => $site->id,
            'name' => 'Correct Contact',
            'email' => 'correct@example.com',
        ]);
        $account = EmailAccount::create($this->emailAccountData([
            'address' => 'support-routing@example.com',
            'defaults_for' => ['tickets'],
        ]));
        EmailTemplate::create($this->ticketReplyTemplateData());
        $ticket = $this->createTicket($ticketContact, [
            'ticket_key' => 'TD-2026-999042',
            'client_id' => $client->id,
            'contact_id' => $ticketContact->id,
            'subject' => 'Reply routing ticket',
        ]);
        $message = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'Routed reply.',
            'metadata' => [
                'reply_contact_id' => $replyContact->id,
                'cc' => ['thirdparty@example.com'],
            ],
        ]);

        $this->mock(SmtpAccountMailer::class, function ($mock) use ($account) {
            $mock->shouldReceive('generateMessageId')->once()->andReturn('<reserved-ticket-reply@example.com>');
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(fn ($resolvedAccount, $toEmail, $toName, $subject, $html, $text, $attachments, $ccRecipients) => $resolvedAccount->is($account)
                    && $toEmail === 'correct@example.com'
                    && $toName === 'Correct Contact'
                    && $ccRecipients === [['email' => 'thirdparty@example.com', 'name' => '']]
                )
                ->andReturn('<routed-message@example.com>');
        });

        app(SendTicketReplyEmail::class, ['ticketMessageId' => $message->id])->handle(
            app(\App\Modules\Email\Services\DefaultEmailAccountResolver::class),
            app(\App\Modules\Email\Services\EmailTemplateRenderer::class),
            app(SmtpAccountMailer::class)
        );

        $this->assertDatabaseHas('email_logs', [
            'direction' => 'outbound',
            'account_id' => $account->id,
            'scope' => 'tickets',
            'level' => 'info',
            'code' => 'TICKET_EMAIL_SENT',
            'rfc_message_id' => '<routed-message@example.com>',
        ]);
    }

    #[Test]
    public function internal_note_can_notify_selected_technician_by_email(): void
    {
        $recipient = User::factory()->create([
            'name' => 'Notify Tech',
            'email' => 'notify-tech@example.com',
            'status' => User::STATUS_ACTIVE,
        ]);
        $account = EmailAccount::create($this->emailAccountData([
            'address' => 'support-internal@example.com',
            'defaults_for' => ['tickets'],
        ]));
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999043',
            'subject' => 'Internal notify ticket',
        ]);
        $message = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'internal_note',
            'visibility' => 'internal',
            'body' => 'Please review this note.',
            'metadata' => ['notify_user_id' => $recipient->id],
        ]);

        $this->mock(SmtpAccountMailer::class, function ($mock) use ($account) {
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(fn ($resolvedAccount, $toEmail, $toName, $subject, $html, $text) => $resolvedAccount->is($account)
                    && $toEmail === 'notify-tech@example.com'
                    && $toName === 'Notify Tech'
                    && $subject === '[TD-2026-999043] Internal note notification'
                    && str_contains($text, 'Please review this note.')
                )
                ->andReturn('<internal-notify@example.com>');
        });

        app(SendTicketInternalNotificationEmail::class, ['ticketMessageId' => $message->id])->handle(
            app(\App\Modules\Email\Services\DefaultEmailAccountResolver::class),
            app(SmtpAccountMailer::class)
        );

        $this->assertDatabaseHas('email_logs', [
            'direction' => 'outbound',
            'account_id' => $account->id,
            'scope' => 'tickets',
            'level' => 'info',
            'code' => 'TICKET_INTERNAL_NOTIFY_SENT',
            'rfc_message_id' => '<internal-notify@example.com>',
        ]);
    }

    #[Test]
    public function send_ticket_reply_email_job_logs_missing_contact_email(): void
    {
        $ticket = $this->createTicket(null, ['ticket_key' => 'TD-2026-999105']);
        $message = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'Cannot send without contact.',
        ]);

        app(SendTicketReplyEmail::class, ['ticketMessageId' => $message->id])->handle(
            app(\App\Modules\Email\Services\DefaultEmailAccountResolver::class),
            app(\App\Modules\Email\Services\EmailTemplateRenderer::class),
            app(SmtpAccountMailer::class)
        );

        $this->assertDatabaseHas('email_logs', [
            'direction' => 'outbound',
            'scope' => 'tickets',
            'level' => 'error',
            'code' => 'TICKET_EMAIL_NO_CONTACT',
            'message' => 'Ticket reply has no contact email.',
        ]);
    }

    #[Test]
    public function send_ticket_reply_email_job_logs_missing_default_account(): void
    {
        $contact = ClientUser::factory()->create(['email' => 'ada@example.com']);
        $ticket = $this->createTicket($contact, ['ticket_key' => 'TD-2026-999106']);
        $message = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'No account reply.',
        ]);

        EmailTemplate::create($this->ticketReplyTemplateData());

        app(SendTicketReplyEmail::class, ['ticketMessageId' => $message->id])->handle(
            app(\App\Modules\Email\Services\DefaultEmailAccountResolver::class),
            app(\App\Modules\Email\Services\EmailTemplateRenderer::class),
            app(SmtpAccountMailer::class)
        );

        $this->assertDatabaseHas('email_logs', [
            'direction' => 'outbound',
            'scope' => 'tickets',
            'level' => 'error',
            'code' => 'TICKET_EMAIL_NO_ACCOUNT',
            'message' => 'No active ticket outbound email account is configured.',
        ]);
    }

    #[Test]
    public function send_ticket_reply_email_job_logs_missing_template(): void
    {
        $contact = ClientUser::factory()->create(['email' => 'ada@example.com']);
        $ticket = $this->createTicket($contact, ['ticket_key' => 'TD-2026-999107']);
        $message = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'No template reply.',
        ]);
        $account = EmailAccount::create($this->emailAccountData([
            'address' => 'support@example.com',
            'defaults_for' => ['tickets'],
        ]));

        app(SendTicketReplyEmail::class, ['ticketMessageId' => $message->id])->handle(
            app(\App\Modules\Email\Services\DefaultEmailAccountResolver::class),
            app(\App\Modules\Email\Services\EmailTemplateRenderer::class),
            app(SmtpAccountMailer::class)
        );

        $this->assertDatabaseHas('email_logs', [
            'direction' => 'outbound',
            'account_id' => $account->id,
            'scope' => 'tickets',
            'level' => 'error',
            'code' => 'TICKET_EMAIL_NO_TEMPLATE',
            'message' => 'No active ticket_reply email template exists.',
        ]);
    }

    #[Test]
    public function send_ticket_reply_email_job_logs_smtp_failure_and_reraises(): void
    {
        $contact = ClientUser::factory()->create([
            'name' => 'Ada Contact',
            'email' => 'ada@example.com',
        ]);
        $ticket = $this->createTicket($contact, ['ticket_key' => 'TD-2026-999108']);
        $message = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'Failure reply.',
        ]);
        $account = EmailAccount::create($this->emailAccountData([
            'address' => 'support@example.com',
            'defaults_for' => ['tickets'],
        ]));
        EmailTemplate::create($this->ticketReplyTemplateData());

        $this->mock(SmtpAccountMailer::class, function ($mock) {
            $mock->shouldReceive('generateMessageId')->once()->andReturn('<reserved-ticket-reply@example.com>');
            $mock->shouldReceive('send')
                ->once()
                ->andThrow(new \RuntimeException('SMTP refused the message.'));
        });

        try {
            app(SendTicketReplyEmail::class, ['ticketMessageId' => $message->id])->handle(
                app(\App\Modules\Email\Services\DefaultEmailAccountResolver::class),
                app(\App\Modules\Email\Services\EmailTemplateRenderer::class),
                app(SmtpAccountMailer::class)
            );

            $this->fail('Expected unresolved provider outcome exception was not thrown.');
        } catch (\App\Modules\Email\Services\EmailSendOutcomeUnresolvedException $exception) {
            $this->assertSame(
                'The ticket reply provider outcome could not be confirmed. Do not resend until Sent mail is reconciled.',
                $exception->getMessage(),
            );
        }

        $this->assertDatabaseHas('email_logs', [
            'direction' => 'outbound',
            'account_id' => $account->id,
            'scope' => 'tickets',
            'level' => 'error',
            'code' => 'TICKET_EMAIL_OUTCOME_UNRESOLVED',
            'message' => 'The ticket reply provider outcome could not be confirmed. Do not resend until Sent mail is reconciled.',
        ]);
        $this->assertSame('SMTP_SEND', $account->fresh()->last_error_code);
        $this->assertSame(
            'The ticket Email provider outcome could not be confirmed. Review Sent mail before retrying.',
            $account->fresh()->last_error_message,
        );
    }

    #[Test]
    public function send_ticket_reply_email_job_never_replays_an_existing_reservation(): void
    {
        $contact = ClientUser::factory()->create([
            'name' => 'Ada Contact',
            'email' => 'ada@example.com',
        ]);
        $ticket = $this->createTicket($contact, ['ticket_key' => 'TD-2026-999118']);
        $message = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => 'Idempotent reply.',
        ]);
        EmailAccount::create($this->emailAccountData([
            'address' => 'support-idempotent@example.com',
            'defaults_for' => ['tickets'],
        ]));
        EmailTemplate::create($this->ticketReplyTemplateData());

        $this->mock(SmtpAccountMailer::class, function ($mock) {
            $mock->shouldReceive('generateMessageId')
                ->once()
                ->andReturn('<reserved-ticket-reply@example.com>');
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(fn (...$arguments) => data_get($arguments, '8.message_id') === '<reserved-ticket-reply@example.com>')
                ->andReturn('<reserved-ticket-reply@example.com>');
        });

        $job = app(SendTicketReplyEmail::class, ['ticketMessageId' => $message->id]);
        $dependencies = [
            app(\App\Modules\Email\Services\DefaultEmailAccountResolver::class),
            app(\App\Modules\Email\Services\EmailTemplateRenderer::class),
            app(SmtpAccountMailer::class),
        ];

        $job->handle(...$dependencies);
        $job->handle(...$dependencies);

        $this->assertDatabaseCount('email_logs', 1);
        $this->assertDatabaseHas('email_logs', [
            'idempotency_key' => 'ticket-reply:'.$message->id,
            'code' => 'TICKET_EMAIL_SENT',
            'rfc_message_id' => '<reserved-ticket-reply@example.com>',
        ]);
    }

    #[Test]
    public function admin_user_can_open_ticket_settings_from_module(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');
        $ticket = $this->createTicket(null, ['ticket_key' => 'TD-2026-999046']);
        $ticket->events()->create([
            'actor_id' => $this->tech->id,
            'type' => 'documentation_requested',
            'message' => 'Write an article for this recurring issue.',
        ]);

        $this->actingAs($admin)
            ->get(route('tech.admin.settings.tickets'))
            ->assertOk()
            ->assertViewIs('ticket::Admin.Settings.index')
            ->assertSee('Solution Policy')
            ->assertSee('Allow internal notes to be marked as ticket solutions')
            ->assertSee('Quote Cost Policy')
            ->assertSee('Require quote at line total ex VAT')
            ->assertSee('Ticket Merging')
            ->assertSee('Documentation Follow-Ups')
            ->assertSee('TD-2026-999046')
            ->assertSee('Write an article for this recurring issue.')
            ->assertSee('Automatically merge exact duplicate inbound tickets')
            ->assertSee('Allow AI-assisted merge suggestions')
            ->assertSee('AI similarity threshold');
    }

    #[Test]
    public function admin_can_update_ticket_solution_policy(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.solution-policy.update'), [
                'allow_internal_solution_notes' => '0',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Ticket solution policy updated.');

        $payload = json_decode((string) CommonSetting::query()
            ->where('type', 'ticket')
            ->where('name', 'solution_policy')
            ->value('json'), true);

        $this->assertFalse($payload['allow_internal_solution_notes']);

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.solution-policy.update'), [
                'allow_internal_solution_notes' => '1',
            ])
            ->assertRedirect();

        $payload = json_decode((string) CommonSetting::query()
            ->where('type', 'ticket')
            ->where('name', 'solution_policy')
            ->value('json'), true);

        $this->assertTrue($payload['allow_internal_solution_notes']);
    }

    #[Test]
    public function admin_can_update_ticket_quote_cost_policy(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.quote-cost-policy.update'), [
                'quote_required_cost_threshold' => '1500.50',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Ticket quote cost policy updated.');

        $payload = json_decode((string) CommonSetting::query()
            ->where('type', 'ticket')
            ->where('name', 'quote_cost_policy')
            ->value('json'), true);

        $this->assertSame(1500.50, $payload['quote_required_cost_threshold']);

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.quote-cost-policy.update'), [
                'quote_required_cost_threshold' => '',
            ])
            ->assertRedirect();

        $payload = json_decode((string) CommonSetting::query()
            ->where('type', 'ticket')
            ->where('name', 'quote_cost_policy')
            ->value('json'), true);

        $this->assertNull($payload['quote_required_cost_threshold']);
    }

    #[Test]
    public function admin_can_update_ticket_merge_settings(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.merge-settings.update'), [
                'auto_merge_enabled' => '1',
                'ai_merge_enabled' => '1',
                'ai_similarity_threshold' => '90',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Ticket merge settings updated.');

        $this->assertSame('1', CommonSetting::where('type', 'ticket_merge')->where('name', 'auto_merge_enabled')->value('value'));
        $this->assertSame('1', CommonSetting::where('type', 'ticket_merge')->where('name', 'ai_merge_enabled')->value('value'));
        $this->assertSame('90', CommonSetting::where('type', 'ticket_merge')->where('name', 'ai_similarity_threshold')->value('value'));
    }

    #[Test]
    public function admin_can_update_default_ticket_email_account(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');

        $oldDefault = EmailAccount::create($this->emailAccountData([
            'address' => 'old@example.com',
            'defaults_for' => ['tickets', 'sales'],
        ]));
        $newDefault = EmailAccount::create($this->emailAccountData([
            'address' => 'new@example.com',
            'defaults_for' => ['alerts'],
        ]));

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.default-email-account.update'), [
                'email_account_id' => $newDefault->id,
            ])
            ->assertRedirect();

        $this->assertSame(['sales'], $oldDefault->fresh()->defaults_for);
        $this->assertEqualsCanonicalizing(['alerts', 'tickets'], $newDefault->fresh()->defaults_for);
    }

    #[Test]
    public function technician_can_manage_own_ticket_profile_skills_and_hours(): void
    {
        $category = Category::create([
            'name' => 'Networking',
            'slug' => 'networking',
            'type' => Category::TYPE_TICKET,
            'is_active' => true,
        ]);
        $tag = Tag::create([
            'name' => 'Fortigate',
            'slug' => 'fortigate',
            'active' => true,
        ]);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.profile.edit'))
            ->assertOk()
            ->assertViewIs('ticket::Tech.TicketAssignmentSettings.edit')
            ->assertSee('Ticket Assignment Settings');

        $this->actingAs($this->tech)
            ->patch(route('tech.tickets.profile.update'), [
                'is_assignable' => '1',
                'max_open_tickets' => 7,
                'category_ids' => [$category->id],
                'tag_ids' => [$tag->id],
                'notes' => 'Prefers firewall tickets.',
            ])
            ->assertRedirect();

        $profile = TicketAssignmentSetting::where('user_id', $this->tech->id)->firstOrFail();

        $this->assertTrue($profile->is_assignable);
        $this->assertSame(7, $profile->max_open_tickets);
        $this->assertTrue($profile->categories()->whereKey($category->id)->exists());
        $this->assertTrue($profile->tags()->whereKey($tag->id)->exists());
    }

    #[Test]
    public function admin_can_create_and_update_ticket_technician_profile(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');
        $technician = User::factory()->create([
            'name' => 'Assignment Tech',
            'status' => User::STATUS_ACTIVE,
        ]);
        $category = Category::create([
            'name' => 'Email Support',
            'slug' => 'email-support',
            'type' => Category::TYPE_TICKET,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('tech.admin.settings.tickets.technicians'))
            ->assertOk()
            ->assertViewIs('ticket::Admin.TicketAssignmentSettings.index')
            ->assertSee('Assignment Tech');

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.technicians.store'), [
                'user_id' => $technician->id,
            ])
            ->assertRedirect();

        $profile = TicketAssignmentSetting::where('user_id', $technician->id)->firstOrFail();

        $this->actingAs($admin)
            ->patch(route('tech.admin.settings.tickets.technicians.update', $profile), [
                'is_assignable' => '0',
                'max_open_tickets' => 4,
                'category_ids' => [$category->id],
            ])
            ->assertRedirect(route('tech.admin.settings.tickets.technicians'));

        $profile->refresh();

        $this->assertFalse($profile->is_assignable);
        $this->assertSame(4, $profile->max_open_tickets);
        $this->assertTrue($profile->categories()->whereKey($category->id)->exists());
    }

    #[Test]
    public function assignment_rule_can_assign_new_ticket_to_specific_technician(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');
        $assignee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $client = Client::factory()->create();

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.assignment-rules.store'), [
                'name' => 'Client owner',
                'weight' => 5,
                'is_active' => '1',
                'stop_processing' => '1',
                'conditions' => [
                    ['field' => 'client_id', 'operator' => 'equals', 'value' => (string) $client->id],
                    ['field' => 'queue_id', 'operator' => 'equals', 'value' => ''],
                ],
                'action_value' => $assignee->id,
            ])
            ->assertRedirect();

        $ticket = app(\App\Modules\Ticket\Actions\StoreTicket::class)->handle([
            'subject' => 'Assignment rule subject',
            'client_id' => $client->id,
            'channel' => 'email',
        ]);

        $this->assertSame($assignee->id, $ticket->owner_id);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'type' => 'assigned',
            'message' => 'Ticket assigned by assignment rule: Client owner',
        ]);
        $this->assertSame(1, TicketAssignmentRule::firstOrFail()->hit_count);
    }

    #[Test]
    public function assignment_engine_falls_back_to_profile_category_skill_and_capacity(): void
    {
        Notification::fake();
        $category = Category::create([
            'name' => 'Firewall',
            'slug' => 'firewall',
            'type' => Category::TYPE_TICKET,
            'is_active' => true,
        ]);
        $skilled = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $generalist = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        UserProfile::create([
            'user_id' => $skilled->id,
            'timezone' => config('app.timezone'),
            'working_hours' => [
                strtolower(now()->format('l')) => ['enabled' => true, 'start' => '00:00', 'end' => '23:59'],
            ],
        ]);
        UserProfile::create([
            'user_id' => $generalist->id,
            'timezone' => config('app.timezone'),
            'working_hours' => [
                strtolower(now()->format('l')) => ['enabled' => true, 'start' => '00:00', 'end' => '23:59'],
            ],
        ]);
        $skilledProfile = TicketAssignmentSetting::create([
            'user_id' => $skilled->id,
            'is_assignable' => true,
            'max_open_tickets' => 10,
        ]);
        TicketAssignmentSetting::create([
            'user_id' => $generalist->id,
            'is_assignable' => true,
            'max_open_tickets' => 10,
        ]);
        $skilledProfile->categories()->attach($category->id);

        $ticket = app(\App\Modules\Ticket\Actions\StoreTicket::class)->handle([
            'subject' => 'Firewall assignment subject',
            'category_id' => $category->id,
            'channel' => 'email',
        ]);

        $this->assertSame($skilled->id, $ticket->owner_id);
        $this->assertDatabaseHas('ticket_events', [
            'ticket_id' => $ticket->id,
            'type' => 'assigned',
            'message' => 'Ticket assigned by assignment settings scoring.',
        ]);
    }

    #[Test]
    public function assignment_engine_scores_matching_ticket_tag_skills(): void
    {
        Notification::fake();
        $tag = Tag::create([
            'name' => 'Fortigate',
            'slug' => 'fortigate',
            'active' => true,
        ]);
        $skilled = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $generalist = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        UserProfile::create([
            'user_id' => $skilled->id,
            'timezone' => config('app.timezone'),
            'working_hours' => [
                strtolower(now()->format('l')) => ['enabled' => true, 'start' => '00:00', 'end' => '23:59'],
            ],
        ]);
        UserProfile::create([
            'user_id' => $generalist->id,
            'timezone' => config('app.timezone'),
            'working_hours' => [
                strtolower(now()->format('l')) => ['enabled' => true, 'start' => '00:00', 'end' => '23:59'],
            ],
        ]);
        $skilledProfile = TicketAssignmentSetting::create([
            'user_id' => $skilled->id,
            'is_assignable' => true,
            'max_open_tickets' => 10,
        ]);
        TicketAssignmentSetting::create([
            'user_id' => $generalist->id,
            'is_assignable' => true,
            'max_open_tickets' => 10,
        ]);
        $skilledProfile->tags()->attach($tag->id);

        $ticket = app(\App\Modules\Ticket\Actions\StoreTicket::class)->handle([
            'subject' => 'Tagged assignment subject',
            'channel' => 'email',
            'tag_ids' => [$tag->id],
        ]);

        $this->assertSame($skilled->id, $ticket->owner_id);
    }

    #[Test]
    public function tech_can_rerun_assignment_from_ticket_show(): void
    {
        $assignee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $client = Client::factory()->create();
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999114',
            'client_id' => $client->id,
            'owner_id' => $this->tech->id,
        ]);

        TicketAssignmentRule::create([
            'name' => 'Rerun client owner',
            'weight' => 1,
            'is_active' => true,
            'conditions_json' => [
                ['field' => 'client_id', 'operator' => 'equals', 'value' => (string) $client->id],
            ],
            'action_type' => 'assign_user',
            'action_value' => (string) $assignee->id,
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.assign', $ticket))
            ->assertRedirect(route('tech.tickets.show', $ticket->refresh()));

        $this->assertSame($assignee->id, $ticket->fresh()->owner_id);

        $this->actingAs($this->tech)
            ->get(route('tech.tickets.show', $ticket->fresh()))
            ->assertOk()
            ->assertSee('Run assignment')
            ->assertSee('Ticket assigned by assignment rule: Rerun client owner');
    }

    #[Test]
    public function admin_can_manage_ticket_types_and_queues(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.types.store'), [
                'name' => 'Sales Lead',
                'slug' => 'sales-lead',
                'description' => 'Inbound sales conversations.',
                'is_active' => '1',
                'is_deletable' => '1',
                'sort_order' => 30,
            ])
            ->assertRedirect();

        $type = TicketType::where('slug', 'sales-lead')->firstOrFail();

        $this->actingAs($admin)
            ->put(route('tech.admin.settings.tickets.types.update', $type), [
                'name' => 'Lead',
                'slug' => 'lead-custom',
                'description' => 'Custom lead type.',
                'is_active' => '1',
                'is_deletable' => '1',
                'sort_order' => 35,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('ticket_types', [
            'id' => $type->id,
            'name' => 'Lead',
            'slug' => 'lead-custom',
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.queues.store'), [
                'name' => 'Sales',
                'slug' => 'sales',
                'description' => 'Sales queue.',
                'email_address' => 'sales@example.com',
                'is_active' => '1',
                'is_default' => '1',
                'sort_order' => 20,
            ])
            ->assertRedirect();

        $queue = TicketQueue::where('slug', 'sales')->firstOrFail();

        $this->assertTrue($queue->is_default);
        $this->assertDatabaseHas('ticket_queues', [
            'id' => $queue->id,
            'email_address' => 'sales@example.com',
        ]);

        $billingQueue = TicketQueue::create([
            'name' => 'Billing',
            'slug' => 'billing',
            'is_active' => true,
            'is_default' => false,
            'sort_order' => 30,
        ]);

        $this->actingAs($admin)
            ->put(route('tech.admin.settings.tickets.queues.update', $billingQueue), [
                'name' => $billingQueue->name,
                'slug' => $billingQueue->slug,
                'description' => $billingQueue->description,
                'email_address' => $billingQueue->email_address,
                'is_active' => '1',
                'is_default' => '0',
                'sort_order' => $billingQueue->sort_order,
            ])
            ->assertRedirect();

        $this->assertTrue($queue->fresh()->is_default);

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.statuses.store'), [
                'name' => 'Pending Vendor',
                'slug' => 'pending-vendor',
                'state' => 'waiting',
                'is_active' => '1',
                'is_closed' => '0',
                'is_default' => '1',
                'sort_order' => 60,
            ])
            ->assertRedirect();

        $status = TicketStatus::where('slug', 'pending-vendor')->firstOrFail();

        $this->actingAs($admin)
            ->put(route('tech.admin.settings.tickets.statuses.update', $status), [
                'name' => 'Waiting Vendor',
                'slug' => 'waiting-vendor',
                'state' => 'waiting',
                'is_active' => '1',
                'is_closed' => '0',
                'is_default' => '1',
                'sort_order' => 65,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('ticket_statuses', [
            'id' => $status->id,
            'name' => 'Waiting Vendor',
            'slug' => 'waiting-vendor',
            'is_default' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.priorities.store'), [
                'name' => 'Escalated',
                'slug' => 'escalated',
                'level' => 2,
                'is_active' => '1',
                'is_default' => '1',
                'sort_order' => 15,
            ])
            ->assertRedirect();

        $priority = TicketPriority::where('slug', 'escalated')->firstOrFail();

        $this->actingAs($admin)
            ->put(route('tech.admin.settings.tickets.priorities.update', $priority), [
                'name' => 'Urgent',
                'slug' => 'urgent-custom',
                'level' => 1,
                'is_active' => '1',
                'is_default' => '1',
                'sort_order' => 12,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('ticket_priorities', [
            'id' => $priority->id,
            'name' => 'Urgent',
            'slug' => 'urgent-custom',
            'level' => 1,
            'is_default' => true,
        ]);
    }

    #[Test]
    public function protected_or_used_ticket_types_cannot_be_deleted(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');
        $defaults = app(EnsureTicketDefaults::class)->handle();

        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999112',
            'ticket_type_id' => $defaults['type']->id,
            'type' => $defaults['type']->slug,
        ]);

        $this->actingAs($admin)
            ->delete(route('tech.admin.settings.tickets.types.destroy', $defaults['type']))
            ->assertSessionHasErrors('type');

        $this->assertDatabaseHas('ticket_types', [
            'id' => $defaults['type']->id,
        ]);
    }

    #[Test]
    public function used_statuses_and_priorities_cannot_be_deleted(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');
        $defaults = app(EnsureTicketDefaults::class)->handle();

        $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999113',
            'status_id' => $defaults['status']->id,
            'priority_id' => $defaults['priority']->id,
        ]);

        $this->actingAs($admin)
            ->delete(route('tech.admin.settings.tickets.statuses.destroy', $defaults['status']))
            ->assertSessionHasErrors('status');

        $this->actingAs($admin)
            ->delete(route('tech.admin.settings.tickets.priorities.destroy', $defaults['priority']))
            ->assertSessionHasErrors('priority');

        $this->assertDatabaseHas('ticket_statuses', ['id' => $defaults['status']->id]);
        $this->assertDatabaseHas('ticket_priorities', ['id' => $defaults['priority']->id]);
    }

    #[Test]
    public function admin_can_create_ticket_rule(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');
        $admin->givePermissionTo([
            'ticket.manage_rules',
            'ticket.rule_publish',
            'ticket.update',
        ]);
        $defaults = app(EnsureTicketDefaults::class)->handle();

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.rules.store'), [
                'name' => 'Inbound email to support',
                'description' => 'Route email-created tickets.',
                'weight' => 10,
                'is_active' => '1',
                'stop_processing' => '1',
                'conditions' => [
                    ['field' => 'channel', 'operator' => 'equals', 'value' => 'email'],
                ],
                'actions' => [
                    ['type' => 'set_ticket_type', 'value' => (string) $defaults['type']->id],
                    ['type' => 'set_queue', 'value' => (string) $defaults['queue']->id],
                ],
            ])
            ->assertRedirect(route('tech.admin.settings.tickets.rules'));

        $this->assertDatabaseHas('ticket_rules', [
            'name' => 'Inbound email to support',
            'trigger' => 'on_create',
            'is_active' => true,
            'stop_processing' => true,
        ]);
    }

    #[Test]
    public function admin_can_create_ticket_rule_that_emits_signal(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');
        $admin->givePermissionTo([
            'ticket.manage_rules',
            'ticket.rule_publish',
            'signal.action.execute',
        ]);

        $this->actingAs($admin)
            ->post(route('tech.admin.settings.tickets.rules.store'), [
                'name' => 'Emit security signal',
                'description' => 'Hand selected tickets to Signal.',
                'weight' => 15,
                'is_active' => '1',
                'stop_processing' => '0',
                'conditions' => [
                    ['field' => 'subject', 'operator' => 'contains', 'value' => 'security'],
                ],
                'actions' => [
                    ['type' => 'emit_signal', 'value' => 'Security Escalation'],
                ],
            ])
            ->assertRedirect(route('tech.admin.settings.tickets.rules'));

        $rule = TicketRule::query()->where('name', 'Emit security signal')->firstOrFail();

        $this->assertSame('emit_signal', $rule->actions_json[0]['type']);
        $this->assertSame('security_escalation', $rule->actions_json[0]['signal_type']);
        $this->assertSame('security_escalation', $rule->actions_json[0]['value']);
    }

    #[Test]
    public function ticket_create_rules_can_set_type_queue_and_priority(): void
    {
        $defaults = app(EnsureTicketDefaults::class)->handle();
        $leadType = TicketType::create([
            'name' => 'Lead Test',
            'slug' => 'lead-test',
            'is_active' => true,
            'is_deletable' => true,
            'sort_order' => 90,
        ]);
        $salesQueue = TicketQueue::create([
            'name' => 'Sales Test',
            'slug' => 'sales-test',
            'is_active' => true,
            'sort_order' => 90,
        ]);
        $high = TicketPriority::where('slug', 'high')->firstOrFail();

        TicketRule::create([
            'name' => 'No contract becomes lead',
            'trigger' => TicketRule::TRIGGER_CREATE,
            'weight' => 1,
            'is_active' => true,
            'stop_processing' => true,
            'conditions_json' => [
                ['field' => 'client_has_active_contract', 'operator' => 'equals', 'value' => '0'],
            ],
            'actions_json' => [
                ['type' => 'set_ticket_type', 'value' => (string) $leadType->id],
                ['type' => 'set_queue', 'value' => (string) $salesQueue->id],
                ['type' => 'set_priority', 'value' => (string) $high->id],
            ],
        ]);

        $ticket = app(\App\Modules\Ticket\Actions\StoreTicket::class)->handle([
            'subject' => 'Inbound sales question',
            'channel' => 'email',
            'client_has_active_contract' => '0',
        ], $this->tech);

        $this->assertSame($leadType->id, $ticket->ticket_type_id);
        $this->assertSame('lead-test', $ticket->type);
        $this->assertSame($salesQueue->id, $ticket->queue_id);
        $this->assertSame($high->id, $ticket->priority_id);
        $this->assertNotSame($defaults['queue']->id, $ticket->queue_id);
    }

    #[Test]
    public function ticket_create_rule_emit_signal_records_signal_with_ticket_context(): void
    {
        app(EnsureTicketDefaults::class)->handle();
        $client = Client::factory()->create(['name' => 'Ticket Signal Client']);
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = Contact::query()->create([
            'type' => 'person',
            'status' => 'active',
            'display_name' => 'Ticket Signal Contact',
        ]);
        $clientUser = ClientUser::factory()->create([
            'client_site_id' => $site->id,
            'contact_id' => $contact->id,
            'email' => 'ticket-signal@example.test',
        ]);
        $tag = Tag::create([
            'name' => 'Signal Tag',
            'slug' => 'signal-tag',
            'active' => true,
        ]);

        TicketRule::create([
            'name' => 'Security signal handoff',
            'trigger' => TicketRule::TRIGGER_CREATE,
            'weight' => 1,
            'is_active' => true,
            'stop_processing' => false,
            'conditions_json' => [
                ['field' => 'subject', 'operator' => 'contains', 'value' => 'Security'],
            ],
            'actions_json' => [
                ['type' => 'add_tag', 'value' => (string) $tag->id],
                ['type' => 'emit_signal', 'value' => 'security_escalation'],
            ],
        ]);

        $ticket = app(StoreTicket::class)->handle([
            'subject' => 'Security review needed',
            'channel' => 'email',
            'client_id' => $client->id,
            'site_id' => $site->id,
            'contact_id' => $clientUser->id,
        ], $this->tech);

        $signal = Signal::query()
            ->where('source_domain', 'ticket')
            ->where('source_type', Ticket::class)
            ->where('source_id', $ticket->id)
            ->firstOrFail();

        $this->assertSame('security_escalation', $signal->signal_type);
        $this->assertSame($client->id, $signal->client_id);
        $this->assertSame($contact->id, $signal->contact_id);
        $this->assertSame($ticket->ticket_key, $signal->payload['ticket_key']);
        $this->assertSame('Security signal handoff', $signal->payload['ticket_rule_name']);
        $this->assertSame(['Signal Tag'], $signal->payload['tags']);
    }

    #[Test]
    public function ticket_emit_signal_rule_skips_signal_created_tickets_to_avoid_loops(): void
    {
        app(EnsureTicketDefaults::class)->handle();

        TicketRule::create([
            'name' => 'Emit from all signal tickets',
            'trigger' => TicketRule::TRIGGER_CREATE,
            'weight' => 1,
            'is_active' => true,
            'stop_processing' => false,
            'conditions_json' => [
                ['field' => 'channel', 'operator' => 'equals', 'value' => 'signal'],
            ],
            'actions_json' => [
                ['type' => 'emit_signal', 'value' => 'recursive_ticket_signal'],
            ],
        ]);
        SignalRule::query()->create([
            'name' => 'Create ticket from signal',
            'is_active' => true,
            'priority' => 10,
            'conditions' => [
                'source_domain' => ['email'],
                'signal_type' => ['vendor_notice'],
            ],
            'actions' => [
                ['type' => 'ticket_follow_up', 'subject' => 'Investigate vendor notice'],
            ],
        ]);

        app(RecordSignal::class)->handle([
            'source_domain' => 'email',
            'signal_type' => 'vendor_notice',
            'severity' => 'warning',
            'confidence' => 100,
            'summary' => 'Vendor notice needs a ticket.',
            'payload' => ['vendor' => 'example'],
            'occurred_at' => now(),
        ]);

        $this->assertSame(1, Ticket::query()->where('channel', 'signal')->count());
        $this->assertSame(0, Signal::query()->where('source_domain', 'ticket')->count());
        $this->assertSame(1, Signal::query()->where('source_domain', 'email')->where('signal_type', 'vendor_notice')->count());
    }

    #[Test]
    public function new_tickets_use_default_sla_when_no_rule_or_contract_overrides_it(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-15 10:00:00'));
        $defaultSla = $this->createSla('Default SLA', true, 8, 4, 1);

        $ticket = app(\App\Modules\Ticket\Actions\StoreTicket::class)->handle([
            'subject' => 'Default SLA support request',
            'channel' => 'manual',
        ], $this->tech);

        $this->assertSame($defaultSla->id, $ticket->sla_id);
        $this->assertSame('default', $ticket->sla_source);
        $this->assertSame($defaultSla->id, $ticket->sla_source_id);
        $this->assertSame('medium', $ticket->sla_snapshot['priority_band']);
        $this->assertSame('2026-05-15 14:00:00', $ticket->first_response_due_at->toDateTimeString());
        $this->assertSame('2026-05-16 02:00:00', $ticket->resolve_due_at->toDateTimeString());

        Carbon::setTestNow();
    }

    #[Test]
    public function ticket_rules_can_override_sla_policy(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-15 10:00:00'));
        $this->createSla('Default SLA', true, 8, 4, 1);
        $priority = app(EnsureTicketDefaults::class)->handle()['priority'];
        $ruleSla = $this->createSla('VIP SLA', false, 2, 1, 1);

        TicketRule::create([
            'name' => 'VIP customer SLA',
            'trigger' => TicketRule::TRIGGER_CREATE,
            'weight' => 1,
            'is_active' => true,
            'stop_processing' => false,
            'conditions_json' => [
                ['field' => 'subject', 'operator' => 'contains', 'value' => 'VIP'],
            ],
            'actions_json' => [
                ['type' => 'set_sla', 'value' => (string) $ruleSla->id],
            ],
        ]);

        $ticket = app(\App\Modules\Ticket\Actions\StoreTicket::class)->handle([
            'subject' => 'VIP printer is down',
            'priority_id' => $priority->id,
        ], $this->tech);

        $this->assertSame($ruleSla->id, $ticket->sla_id);
        $this->assertSame('ticket_rule', $ticket->sla_source);
        $this->assertSame('2026-05-15 11:00:00', $ticket->first_response_due_at->toDateTimeString());

        Carbon::setTestNow();
    }

    #[Test]
    public function active_contract_sla_is_used_before_default_sla(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-15 10:00:00'));
        $this->createSla('Default SLA', true, 8, 4, 1);
        $contractSla = $this->createSla('Contract SLA', false, 3, 2, 1);
        $client = Client::factory()->create();
        $contract = Contracts::create([
            'client_id' => $client->id,
            'sla_id' => $contractSla->id,
            'created_by' => $this->tech->id,
            'description' => 'Active support contract',
            'approval_status' => 'won',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'auto_renew' => false,
        ]);

        $ticket = app(\App\Modules\Ticket\Actions\StoreTicket::class)->handle([
            'subject' => 'Contract backed support request',
            'client_id' => $client->id,
        ], $this->tech);

        $this->assertSame($contractSla->id, $ticket->sla_id);
        $this->assertSame('contract', $ticket->sla_source);
        $this->assertSame($contract->id, $ticket->sla_source_id);
        $this->assertSame('2026-05-15 12:00:00', $ticket->first_response_due_at->toDateTimeString());

        Carbon::setTestNow();
    }

    #[Test]
    public function ticket_action_guard_blocks_customer_reply_on_closed_ticket(): void
    {
        Queue::fake();
        $defaults = app(EnsureTicketDefaults::class)->handle();
        $closed = TicketStatus::where('slug', 'closed')->firstOrFail();
        $client = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create([
            'client_site_id' => $site->id,
            'email' => 'closed-contact@example.com',
        ]);
        $ticket = $this->createTicket($contact, [
            'ticket_key' => 'TD-2026-999033',
            'status_id' => $closed->id,
            'priority_id' => $defaults['priority']->id,
            'closed_at' => now(),
        ]);

        $this->actingAs($this->tech)
            ->post(route('tech.tickets.messages.store', $ticket), [
                'type' => 'customer_reply',
                'visibility' => 'public',
                'body' => 'This should not send.',
            ])
            ->assertSessionHasErrors('type');

        $this->assertSame(0, $ticket->messages()->count());
        Queue::assertNothingPushed();
    }

    #[Test]
    public function apply_ticket_sla_action_updates_policy_due_dates_and_audit_event(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-15 10:00:00'));
        $sla = $this->createSla('Manual SLA', false, 8, 4, 1);
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999034',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(\App\Modules\Ticket\Actions\ApplyTicketSla::class)->handle($ticket, $sla, $this->tech);

        $ticket->refresh();
        $this->assertSame($sla->id, $ticket->sla_id);
        $this->assertSame('manual', $ticket->sla_source);
        $this->assertSame($sla->id, $ticket->sla_source_id);
        $this->assertSame('2026-05-15 14:00:00', $ticket->first_response_due_at->toDateTimeString());
        $this->assertSame(1, $ticket->events()->where('type', 'sla_applied')->count());

        Carbon::setTestNow();
    }

    #[Test]
    public function ticket_types_referenced_by_ticket_rules_cannot_be_deleted(): void
    {
        $admin = User::factory()->create(['status' => User::STATUS_ACTIVE]);
        $admin->assignRole('Tech');
        $admin->assignRole('Admin');
        $type = TicketType::create([
            'name' => 'Rule Lead',
            'slug' => 'rule-lead',
            'is_active' => true,
            'is_deletable' => true,
        ]);

        TicketRule::create([
            'name' => 'Rule references type',
            'trigger' => TicketRule::TRIGGER_CREATE,
            'weight' => 1,
            'is_active' => true,
            'conditions_json' => [
                ['field' => 'channel', 'operator' => 'equals', 'value' => 'email'],
            ],
            'actions_json' => [
                ['type' => 'set_ticket_type', 'value' => (string) $type->id],
            ],
        ]);

        $this->actingAs($admin)
            ->delete(route('tech.admin.settings.tickets.types.destroy', $type))
            ->assertSessionHasErrors('type');

        $this->assertDatabaseHas('ticket_types', ['id' => $type->id]);
    }

    /**
     * @return array{opportunity: SalesOpportunity, quote: SalesQuote, version: SalesQuoteVersion}
     */
    private function createTicketQuoteContext(
        Ticket $ticket,
        Client $client,
        ClientUser $contact,
        string $keySuffix,
        string $versionStatus,
    ): array {
        $accepted = $versionStatus === 'accepted';
        $opportunity = SalesOpportunity::query()->create([
            'opportunity_key' => 'SO-2026-'.$keySuffix,
            'client_id' => $client->id,
            'primary_contact_id' => $contact->id,
            'owner_id' => $this->tech->id,
            'title' => $ticket->subject,
            'type' => 'ticket_service_quote',
            'status' => $accepted ? 'won' : 'proposal',
            'estimated_value_ex_vat' => 2500,
            'probability_percent' => $accepted ? 100 : 80,
            'weighted_value_ex_vat' => $accepted ? 2500 : 2000,
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
        ]);
        $quote = SalesQuote::query()->create([
            'opportunity_id' => $opportunity->id,
            'quote_key' => 'SQ-2026-'.$keySuffix,
            'status' => $versionStatus,
        ]);
        $version = SalesQuoteVersion::query()->create([
            'quote_id' => $quote->id,
            'version_number' => 1,
            'status' => $versionStatus,
            'secure_token' => Str::random(48),
            'title' => $ticket->subject,
            'intro_text' => 'Quote prepared from Ticket scope.',
            'scope_text' => 'Ticket quote scope.',
            'assumptions_text' => 'Prices are shown excluding VAT unless otherwise stated.',
            'next_steps_text' => 'Please accept the quote or ask a question.',
            'expires_at' => now()->addDays(14),
            'total_ex_vat' => 2500,
            'total_inc_vat' => 3125,
            'sent_at' => now()->subHour(),
            'accepted_at' => $accepted ? now()->subMinutes(30) : null,
            'accepted_by_name' => $accepted ? 'Kari Kunde' : null,
            'accepted_method' => $accepted ? 'public_link' : null,
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
        ]);
        $quote->forceFill(['current_version_id' => $version->id])->save();
        $opportunity->forceFill([
            'current_quote_version_id' => $version->id,
            'won_quote_version_id' => $accepted ? $version->id : null,
            'won_at' => $accepted ? now()->subMinutes(30) : null,
        ])->save();
        TicketSalesContext::query()->create([
            'ticket_id' => $ticket->id,
            'opportunity_id' => $opportunity->id,
            'quote_id' => $quote->id,
            'created_by' => $this->tech->id,
        ]);

        return compact('opportunity', 'quote', 'version');
    }

    private function createQuoteLineForPlannedLine(SalesQuoteVersion $version, TicketPlannedLine $plannedLine): SalesQuoteLine
    {
        $lineTotal = round((float) $plannedLine->quantity * (float) $plannedLine->unit_price_ex_vat, 2);
        $vatAmount = round($lineTotal * ((float) $plannedLine->vat_rate / 100), 2);

        return SalesQuoteLine::query()->create([
            'quote_version_id' => $version->id,
            'section' => $plannedLine->section,
            'sort_order' => $version->lines()->count() * 10 + 10,
            'source_type' => $plannedLine->source_type,
            'source_id' => $plannedLine->source_id,
            'downstream_type' => $plannedLine->downstream_type,
            'is_optional' => false,
            'sku' => $plannedLine->sku,
            'name' => $plannedLine->name,
            'description' => $plannedLine->description,
            'quantity' => $plannedLine->quantity,
            'unit' => $plannedLine->unit,
            'unit_cost_ex_vat' => $plannedLine->unit_cost_ex_vat ?? 0,
            'unit_price_ex_vat' => $plannedLine->unit_price_ex_vat ?? 0,
            'discount_value' => 0,
            'discount_type' => 'amount',
            'vat_rate' => $plannedLine->vat_rate,
            'line_total_ex_vat' => $lineTotal,
            'vat_amount' => $vatAmount,
            'line_total_inc_vat' => $lineTotal + $vatAmount,
            'snapshot' => array_merge($plannedLine->snapshot ?: [], ['ticket_planned_line_id' => $plannedLine->id]),
        ]);
    }

    private function createReservedStorageCost(Ticket $ticket, string $sku, int $quantity): array
    {
        $warehouse = StorageWarehouse::create([
            'name' => 'Release Warehouse',
            'code' => 'REL-'.$ticket->id,
        ]);
        $item = StorageItem::create([
            'warehouse_id' => $warehouse->id,
            'sku' => $sku,
            'name' => 'Release Test Item',
            'sale_price' => 500,
            'qty_on_hand' => 5,
            'qty_reserved' => $quantity,
            'status' => 'active',
        ]);
        $reservation = StorageReservation::create([
            'item_id' => $item->id,
            'warehouse_id' => $warehouse->id,
            'qty' => $quantity,
            'source_type' => 'ticket',
            'source_id' => (string) $ticket->id,
            'strength' => 'hard',
            'status' => 'active',
            'created_by' => $this->tech->id,
        ]);
        $entry = TicketCostEntry::create([
            'ticket_id' => $ticket->id,
            'user_id' => $this->tech->id,
            'storage_item_id' => $item->id,
            'storage_reservation_id' => $reservation->id,
            'quantity' => $quantity,
            'item_name' => $item->name,
            'item_sku' => $item->sku,
            'unit_price_ex_vat' => $item->sale_price,
            'currency' => 'NOK',
            'status' => 'reserved',
            'billing_status' => 'pending',
            'invoice_text' => $item->name,
        ]);

        return compact('item', 'reservation', 'entry');
    }

    #[Test]
    public function ticket_reply_email_renders_markdown_html_and_keeps_plain_source(): void
    {
        $defaults = app(EnsureTicketDefaults::class)->handle();
        $client = Client::factory()->create();
        $site = ClientSite::factory()->create(['client_id' => $client->id]);
        $contact = ClientUser::factory()->create([
            'client_site_id' => $site->id,
            'name' => 'Ada Contact',
            'email' => 'ada@example.com',
        ]);
        $account = EmailAccount::create($this->emailAccountData([
            'address' => 'support@example.com',
            'defaults_for' => ['tickets'],
        ]));
        EmailTemplate::create([
            'scope' => 'tickets',
            'key' => 'ticket_reply',
            'name' => 'Ticket reply',
            'subject' => '[{{ ticket_key }}] {{ ticket_subject }}',
            'body_html' => '<p>{{ message_body }}</p>',
            'body_text' => '{{ message_body }}',
            'variables' => ['ticket_key', 'ticket_subject', 'contact_name', 'message_body', 'technician_name'],
            'is_default' => true,
            'is_active' => true,
        ]);

        $ticket = Ticket::create([
            'ticket_key' => 'TD-2026-999004',
            'queue_id' => $defaults['queue']->id,
            'status_id' => $defaults['status']->id,
            'priority_id' => $defaults['priority']->id,
            'client_id' => $client->id,
            'contact_id' => $contact->id,
            'owner_id' => $this->tech->id,
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
            'channel' => 'manual',
            'subject' => 'SMTP job ticket',
            'is_unread' => false,
        ]);
        $message = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'customer_reply',
            'visibility' => 'public',
            'body' => "**Viktig**\nAndre linje\n\n- Ett\n- To\n\n![Diagram](https://tracker.example.test/pixel)\n\n<script>danger</script>",
        ]);

        $this->mock(SmtpAccountMailer::class, function ($mock) use ($account) {
            $mock->shouldReceive('generateMessageId')->once()->andReturn('<reserved-ticket-reply@example.com>');
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(fn ($resolvedAccount, $toEmail, $toName, $subject, $html, $text, $attachments = []) => $resolvedAccount->is($account)
                    && $toEmail === 'ada@example.com'
                    && $toName === 'Ada Contact'
                    && $subject === '[TD-2026-999004] SMTP job ticket'
                    && str_contains($html, '<strong>Viktig</strong>')
                    && str_contains($html, '<li>Ett</li>')
                    && ! str_contains($html, '<script>')
                    && ! str_contains($html, 'tracker.example.test')
                    && str_contains($html, '--- Please reply above this line ---')
                    && str_contains($text, '**Viktig**') && str_contains($text, '![Diagram]')
                    && str_contains($text, '--- Please reply above this line ---')
                    && $attachments === []
                )
                ->andReturn('<message-id@example.com>');
        });

        app(SendTicketReplyEmail::class, ['ticketMessageId' => $message->id])->handle(
            app(\App\Modules\Email\Services\DefaultEmailAccountResolver::class),
            app(\App\Modules\Email\Services\EmailTemplateRenderer::class),
            app(SmtpAccountMailer::class)
        );

        $this->assertDatabaseHas('email_logs', [
            'direction' => 'outbound',
            'account_id' => $account->id,
            'scope' => 'tickets',
            'level' => 'info',
            'code' => 'TICKET_EMAIL_SENT',
            'rfc_message_id' => '<message-id@example.com>',
        ]);
        $this->assertDatabaseCount('email_logs', 1);
        $this->assertNotNull(EmailLog::query()->sole()->idempotency_key);
    }

    #[Test]
    public function internal_note_notification_formats_markdown_without_changing_recipient(): void
    {
        $recipient = User::factory()->create([
            'name' => 'Notify Tech',
            'email' => 'notify-tech@example.com',
            'status' => User::STATUS_ACTIVE,
        ]);
        $account = EmailAccount::create($this->emailAccountData([
            'address' => 'support-internal@example.com',
            'defaults_for' => ['tickets'],
        ]));
        $ticket = $this->createTicket(null, [
            'ticket_key' => 'TD-2026-999043',
            'subject' => 'Internal notify ticket',
        ]);
        $message = TicketMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $this->tech->id,
            'author_type' => 'user',
            'type' => 'internal_note',
            'visibility' => 'internal',
            'body' => "**Review**\n\n- This note",
            'metadata' => ['notify_user_id' => $recipient->id],
        ]);

        $this->mock(SmtpAccountMailer::class, function ($mock) use ($account) {
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(fn ($resolvedAccount, $toEmail, $toName, $subject, $html, $text) => $resolvedAccount->is($account)
                    && $toEmail === 'notify-tech@example.com'
                    && $toName === 'Notify Tech'
                    && $subject === '[TD-2026-999043] Internal note notification'
                    && str_contains($text, '**Review**')
                    && str_contains($html, '<strong>Review</strong>')
                    && str_contains($html, '<li>This note</li>')
                )
                ->andReturn('<internal-notify@example.com>');
        });

        app(SendTicketInternalNotificationEmail::class, ['ticketMessageId' => $message->id])->handle(
            app(\App\Modules\Email\Services\DefaultEmailAccountResolver::class),
            app(SmtpAccountMailer::class)
        );

        $this->assertDatabaseHas('email_logs', [
            'direction' => 'outbound',
            'account_id' => $account->id,
            'scope' => 'tickets',
            'level' => 'info',
            'code' => 'TICKET_INTERNAL_NOTIFY_SENT',
            'rfc_message_id' => '<internal-notify@example.com>',
        ]);
    }

    private function emailAccountData(array $overrides = []): array
    {
        return array_merge([
            'address' => 'ticket@example.com',
            'description' => 'Ticket account',
            'from_name' => 'Support',
            'is_active' => true,
            'is_global_default' => false,
            'defaults_for' => [],
            'delete_policy' => 'local_only',
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => 'ticket@example.com',
            'imap_secret' => encrypt('secret'),
            'imap_auth_type' => 'password',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'smtp_username' => 'ticket@example.com',
            'smtp_secret' => encrypt('secret'),
            'smtp_auth_type' => 'password',
        ], $overrides);
    }

    private function createTicket(?ClientUser $contact = null, array $overrides = []): Ticket
    {
        $defaults = app(EnsureTicketDefaults::class)->handle();
        $contact?->loadMissing('site');

        $values = array_merge([
            'ticket_key' => 'TD-2026-999100',
            'queue_id' => $defaults['queue']->id,
            'ticket_type_id' => $defaults['type']->id,
            'type' => $defaults['type']->slug,
            'status_id' => $defaults['status']->id,
            'priority_id' => $defaults['priority']->id,
            'client_id' => $contact?->site?->client_id,
            'contact_id' => $contact?->id,
            'owner_id' => $this->tech->id,
            'created_by' => $this->tech->id,
            'updated_by' => $this->tech->id,
            'channel' => 'manual',
            'subject' => 'Ticket helper subject',
            'is_unread' => false,
        ], $overrides);
        if (! empty($values['client_id'])) {
            $values['work_context_id'] = app(\App\Modules\WorkContext\Actions\ResolveWorkContext::class)->fromClientId($values['client_id'])->id;
        }

        return Ticket::create($values);
    }

    private function createSla(string $name, bool $isDefault, int $lowFirstResponse, int $mediumFirstResponse, int $highFirstResponse): Sla
    {
        return Sla::create([
            'name' => $name,
            'description' => $name.' policy',
            'is_default' => $isDefault,
            'low_firstResponse' => $lowFirstResponse,
            'low_firstResponse_type' => 'hours',
            'low_onsite' => $lowFirstResponse * 4,
            'low_onsite_type' => 'hours',
            'medium_firstResponse' => $mediumFirstResponse,
            'medium_firstResponse_type' => 'hours',
            'medium_onsite' => $mediumFirstResponse * 4,
            'medium_onsite_type' => 'hours',
            'high_firstResponse' => $highFirstResponse,
            'high_firstResponse_type' => 'hours',
            'high_onsite' => $highFirstResponse * 4,
            'high_onsite_type' => 'hours',
            'created_by_user_id' => $this->tech->id,
        ]);
    }

    private function ticketReplyTemplateData(array $overrides = []): array
    {
        return array_merge([
            'scope' => 'tickets',
            'key' => 'ticket_reply',
            'name' => 'Ticket reply',
            'subject' => '[{{ ticket_key }}] {{ ticket_subject }}',
            'body_html' => '<p>{{ message_body }}</p>',
            'body_text' => '{{ message_body }}',
            'variables' => ['ticket_key', 'ticket_subject', 'contact_name', 'message_body', 'technician_name'],
            'is_default' => true,
            'is_active' => true,
        ], $overrides);
    }

    #[Test]
    public function ticket_timestamp_display_uses_viewer_timezone_and_preserves_stored_instants(): void
    {
        \App\Modules\UserManagement\Models\UserProfile::create(['user_id' => $this->tech->id, 'timezone' => 'Europe/Oslo']);
        $instant = \Illuminate\Support\Carbon::parse('2026-10-29T19:58:00Z');
        $ticket = $this->createTicket(null, [
            'created_at' => $instant, 'updated_at' => $instant,
            'first_response_due_at' => $instant, 'resolve_due_at' => $instant,
        ]);
        $before = $ticket->fresh()->getRawOriginal();
        app(StoreTask::class)->handle([
            'title' => 'Synthetic linked local deadline', 'due_at' => $instant,
            'assigned_to' => $this->tech->id,
        ], $this->tech, $ticket);
        $this->actingAs($this->tech)->get(route('tech.tickets.show', $ticket))
            ->assertOk()->assertSee('2026-10-29 20:58')->assertSee('Europe/Oslo')
            ->assertSee('Due 2026-10-29 20:58');
        $this->get(route('tech.reports.tickets.sla', ['period' => 'all', 'context' => 'all']))
            ->assertOk()->assertSee('2026-10-29 20:58');
        $after = $ticket->fresh();
        foreach (['created_at', 'updated_at', 'first_response_due_at', 'resolve_due_at'] as $field) {
            $this->assertSame($before[$field], $after->getRawOriginal($field));
        }
    }
}
