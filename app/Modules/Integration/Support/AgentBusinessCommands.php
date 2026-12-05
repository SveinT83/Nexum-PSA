<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Modules\Clients\Actions\SaveClientSite;
use App\Modules\Clients\Actions\UpdateClientNotes;
use App\Modules\Clients\Support\ClientRevision;
use App\Modules\Sales\Actions\StoreSalesOpportunity;
use App\Modules\Task\Actions\StoreTask;
use App\Modules\Task\Controllers\Api\V1\TaskController;
use App\Modules\Task\Controllers\Api\V1\TaskOperationController;
use App\Modules\Task\Models\Task;
use App\Modules\Task\Services\TaskApiPayload;
use App\Modules\Task\Services\TaskApiScope;
use App\Modules\Ticket\Controllers\Api\V1\TicketController;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketPriority;
use App\Modules\Ticket\Models\TicketType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpFoundation\InputBag;

final class AgentBusinessCommands
{
    public const REGISTER_TASK_TIME = 'nexum.tasks.register_time';

    private const TASK_ACTIONS = [
        'nexum.tasks.assign' => 'assign',
        'nexum.tasks.set_status' => 'status',
        'nexum.tasks.complete' => 'complete',
        'nexum.tasks.set_checklist_item' => 'checklist',
        self::REGISTER_TASK_TIME => 'time',
    ];

    public static function definitions(): array
    {
        $siteFields = ['name' => 'site_text', 'address' => 'site_text?', 'co_address' => 'site_text?', 'zip' => 'postcode?', 'city' => 'locality?', 'county' => 'locality?', 'country' => 'locality?'];
        $commands = [
            'nexum.clients.update_notes' => ['permission' => 'client.update', 'pack' => 'customers', 'description' => 'Replace this customer’s internal notes using the current revision from clients.notes. Other customer fields are preserved.', 'fields' => ['notes' => 'note', 'expected_revision' => 'revision']],
            'nexum.sites.create' => ['permission' => 'client.create', 'pack' => 'customers', 'description' => 'Create a local site on the specified customer. The first site becomes the default. This command has no external provisioning effect.', 'fields' => $siteFields],
            'nexum.sites.update' => ['permission' => 'client.update', 'pack' => 'customers', 'description' => 'Save a customer site name and its supplied address fields. Use the current site revision from sites.get. Omitted fields retain their values.', 'fields' => ['site_id' => 'id', 'expected_revision' => 'revision'] + $siteFields],
            'nexum.opportunities.mark_lost' => ['permission' => 'sales.opportunity_manage', 'pack' => 'sales', 'description' => 'Mark this customer opportunity lost using its current revision from opportunities.get. The native Sales action records the loss reason and clears its scheduled sales follow-up.', 'fields' => ['opportunity_id' => 'id', 'expected_revision' => 'revision', 'lost_reason' => 'sales_note', 'internal_note' => 'sales_note?']],
            'nexum.opportunities.reopen' => ['permission' => 'sales.opportunity_manage', 'pack' => 'sales', 'description' => 'Reopen a lost opportunity for this customer in a supported sales status. Supply the current revision from opportunities.get.', 'fields' => ['opportunity_id' => 'id', 'expected_revision' => 'revision', 'status' => 'reopen_status']],
            'nexum.tickets.create' => ['permission' => 'ticket.create', 'pack' => 'service',
                'description' => 'Create a customer ticket through the native API with its ordinary rules, assignment, SLA and required-field validation. Optionally provide active priority and ticket type IDs.',
                'fields' => ['subject' => 'title', 'description' => 'note?', 'priority_id' => 'id?', 'ticket_type_id' => 'id?']],
            'nexum.tasks.create' => ['permission' => 'task.create', 'pack' => 'projects',
                'description' => 'Create an internal task owned by the granted customer. Optionally provide a due date, estimated minutes and one initial checklist item per line in checklist_text.',
                'fields' => ['title' => 'title', 'description' => 'note?', 'checklist_text' => 'nullable_note?',
                    'due_at' => 'nullable_date?', 'estimated_minutes' => 'task_estimate?']],
            'nexum.tasks.assign' => ['permission' => 'task.assign', 'pack' => 'projects', 'description' => 'Assign a visible task to an active employee by ID. Supply null explicitly to clear its current assignee.', 'fields' => ['task_id' => 'id', 'assigned_to' => 'nullable_id']],
            'nexum.tasks.set_status' => ['permission' => 'task.update', 'pack' => 'projects', 'description' => 'Set the status of a visible task using an active status ID. Use tasks.complete to record actual completion.', 'fields' => ['task_id' => 'id', 'status_id' => 'id']],
            'nexum.tasks.update_details' => ['permission' => 'task.update', 'pack' => 'projects', 'description' => 'Update the title, description, due date or estimate of one visible client-owned task. Omitted fields retain their values.', 'fields' => ['task_id' => 'id', 'title' => 'title?', 'description' => 'nullable_note?', 'due_at' => 'nullable_date?', 'estimated_minutes' => 'task_estimate?']],
            'nexum.tasks.complete' => ['permission' => 'task.complete', 'pack' => 'projects',
                'description' => 'Complete a visible task using Nexum’s native checklist and dependency rules. If a ticket-owned task has no registered time, an active employee with task time access and permission to register time on its parent ticket must record it first using tasks.register_time.',
                'fields' => ['task_id' => 'id']],
            'nexum.tasks.set_checklist_item' => ['permission' => 'task.update', 'pack' => 'projects', 'description' => 'Set one checklist item checked or unchecked on a visible task. Use the item ID returned by tasks.checklist.', 'fields' => ['task_id' => 'id', 'item_id' => 'id', 'is_checked' => 'boolean']],
            'nexum.opportunities.create' => ['permission' => 'sales.opportunity_manage', 'pack' => 'sales', 'description' => 'Create a sales opportunity for the granted customer and record its initial activity.', 'fields' => ['title' => 'title']],
            self::REGISTER_TASK_TIME => ['permission' => 'task.update', 'pack' => 'finance',
                'description' => 'Record the executing identity’s own work on one visible customer task. For a ticket-owned task, an active employee needs ticket.register_time and a tickets.register_time grant for the parent ticket. Provide rate_key from tickets.time_rate_options and invoice_text for ticket-owned tasks.',
                'fields' => ['task_id' => 'id', 'work_date' => 'date', 'minutes' => 'minutes', 'note' => 'note?',
                    'rate_key' => 'ticket_rate_key?', 'invoice_text' => 'ticket_invoice_text?']],
        ] + AgentTicketCommands::definitions() + AgentWorkflowCommands::definitions() + AgentTicketDocumentation::commands() + AgentTicketMailbox::commands() + AgentSalesQuotes::commands()
            + AgentSalesOpportunityTools::commands() + AgentSalesLeadTools::commands() + AgentRiskTools::commands() + AgentEconomyOrders::commands() + AgentManualAssets::commands()
            + AgentCalendarTools::commands() + AgentKnowledgeArticles::commands() + AgentDocumentationRecords::commands()
            + AgentTaskScheduleCommands::definitions() + AgentContacts::commands() + AgentTicketTimeTools::commands() + AgentCommercialCommunication::commands()
            + AgentTicketCosts::commands() + AgentTaskClassification::commands() + AgentSalesQuoteDraftTools::commands()
            + AgentSalesQuoteConversionPlans::commands() + AgentTicketReadState::commands() + AgentTicketDetailUpdates::commands();
        $result = [];
        foreach ($commands as $name => $command) {
            $result[$name] = $command;
            $result[$name]['fields'] = ['client_id' => 'id', 'idempotency_key' => 'uuid'] + $command['fields'];
            $result[$name]['write'] = true;
            $result[$name.'_receipt'] = ['permission' => $command['permission'], 'pack' => $command['pack'],
                'principal_kinds' => $command['principal_kinds'] ?? ['employee', 'agent'],
                'description' => 'Read the committed Nexum receipt for '.$name.' under the current identity, customer and idempotency key.',
                'fields' => ['client_id' => 'id', 'idempotency_key' => 'uuid'] + (AgentGrantObject::field($command) ? ['scope_id' => 'id?'] : [])];
            if ($command['pack'] === AgentTicketTimeTools::PACKAGE) {
                $result[$name.'_receipt']['fields']['scope_id'] = 'id';
                $result[$name.'_receipt']['description'] .= ' Supply the ticket ID as scope_id.';
            }
            if ($command['pack'] === AgentTicketReadState::PACKAGE) {
                $result[$name.'_receipt']['fields']['scope_id'] = 'id';
                $result[$name.'_receipt']['description'] .= ' Supply the ticket ID as scope_id. Requires a Nexum API token with tickets.read-state.write.';
                $result[$name.'_receipt']['nativeAuthorization'] = true;
                $result[$name.'_receipt']['nativeAbilities'] = $command['nativeAbilities'];
            }
            if ($command['pack'] === AgentTicketDetailUpdates::PACKAGE) {
                $result[$name.'_receipt']['fields']['scope_id'] = 'id';
                $result[$name.'_receipt']['description'] .= ' Supply the ticket ID as scope_id. Requires a Nexum API token with tickets.update.';
                $result[$name.'_receipt']['nativeAuthorization'] = true;
                $result[$name.'_receipt']['nativeAbilities'] = $command['nativeAbilities'];
            }
            if ($command['pack'] === AgentSalesQuoteConversionPlans::PACKAGE) {
                $result[$name.'_receipt']['fields']['scope_id'] = 'id';
                $result[$name.'_receipt']['description'] .= ' Supply the plan ID as scope_id.';
            }
        }

        return $result;
    }

    /** Called in the transaction holding this principal's row lock. */
    public static function execute(Request $request, stdClass $principal, string $name, array $args, string $correlation, ?string $taskReference): array
    {
        $key = strtolower($args['idempotency_key']);
        $client = (int) $args['client_id'];
        $reading = str_ends_with($name, '_receipt');
        $operation = $reading ? substr($name, 0, -8) : $name;
        $risk = isset(AgentRiskTools::commands()[$operation]);
        $calendar = isset(AgentCalendarTools::commands()[$operation]);
        $scheduleConfig = isset(AgentTaskScheduleCommands::definitions()[$operation]);
        $documentation = $operation === AgentTicketDocumentation::REQUEST;
        $mail = isset(AgentTicketMailbox::commands()[$operation]);
        $asset = isset(AgentManualAssets::commands()[$operation]);
        $economy = isset(AgentEconomyOrders::commands()[$operation]);
        $knowledge = isset(AgentKnowledgeArticles::commands()[$operation]);
        $document = isset(AgentDocumentationRecords::commands()[$operation]);
        $contact = isset(AgentContacts::commands()[$operation]);
        $ticketTime = isset(AgentTicketTimeTools::commands()[$operation]);
        $commercialUpdate = $operation === AgentSalesOpportunityTools::UPDATE_COMMERCIAL;
        $communicationPreview = $operation === AgentCommercialCommunication::PREVIEW;
        $ticketCost = isset(AgentTicketCosts::commands()[$operation]);
        $taskClassification = $operation === AgentTaskClassification::WRITE;
        $quoteTemplate = $operation === AgentSalesQuoteDraftTools::APPLY;
        $quoteConversion = $operation === AgentSalesQuoteConversionPlans::WRITE;
        $ticketReadState = isset(AgentTicketReadState::commands()[$operation]);
        $ticketDetails = $operation === AgentTicketDetailUpdates::UPDATE;
        if ($ticketReadState) {
            $readTicket = AgentTicketReadState::scope($request, $principal, $name, $operation, $client,
                (int) ($reading ? $args['scope_id'] : $args['ticket_id']));
        }
        $receipt = DB::table('mcp_operation_receipts')->where('principal_id', $principal->id)
            ->where('tool', $operation)->where('idempotency_key', $key)->first();
        if ($ticketDetails && ($reading || $receipt)) {
            AgentTicketDetailUpdates::authorize($request, $principal, $name, $client, (int) ($reading ? $args['scope_id'] : $args['ticket_id']));
        }
        if ($reading) {
            if (! $receipt || (int) $receipt->client_id !== $client || (isset($args['scope_id']) && (int) $receipt->scope_object_id !== (int) $args['scope_id'])) {
                return ['status' => 'not_found'];
            }
            $result = json_decode($receipt->result, true, flags: JSON_THROW_ON_ERROR);
            if ($operation === self::REGISTER_TASK_TIME) {
                $result = self::taskTimeReceipt($request, $principal, $receipt, $result);
            }
            if ($ticketReadState) {
                AgentTicketReadState::checkReceipt($readTicket, $operation, $result);
            }
            if ($mail) {
                AgentTicketMailbox::checkReceipt($principal, $receipt, $result, $request);
            }
            if ($asset) {
                AgentManualAssets::checkReceipt($principal, $receipt, $result);
            }
            if ($risk) {
                AgentRiskTools::authorizeReceipt($principal, $receipt, $result, $request);

                return AgentRiskTools::publicResult($result);
            }
            if ($calendar) {
                AgentCalendarTools::authorizeReceipt($principal, $receipt, $result, $request);
            }
            if ($scheduleConfig) {
                AgentTaskScheduleCommands::authorizeReceipt($principal, $receipt, $result, $request);
            }
            if ($documentation) {
                AgentTicketDocumentation::currentTicket($client, (int) $receipt->scope_object_id);
            }
            if ($economy) {
                AgentEconomyOrders::order($client, (int) $receipt->scope_object_id);
            }
            if ($knowledge) {
                AgentKnowledgeArticles::receiptScope($operation, $client, (int) $result['object_id'], $request, $principal);
            }
            if ($document) {
                AgentDocumentationRecords::receiptScope($operation, $client, (int) $result['object_id'], $request, $principal);
            }
            if ($contact) {
                AgentContacts::receiptScope($request, $principal, $name, $operation, $client, (int) $result['object_id']);
            }
            if ($ticketTime) {
                AgentTicketTimeTools::assertScope($request, $principal, $name, $client, (int) $receipt->scope_object_id);
            }
            if ($commercialUpdate) {
                AgentSalesOpportunityTools::currentOpportunity($client, (int) $receipt->scope_object_id);
            }
            if ($communicationPreview) {
                AgentCommercialCommunication::authorizeReceipt($client, (int) $receipt->scope_object_id, $result['data']['id'], $request);
            }
            if ($ticketCost) {
                AgentTicketCosts::authorizeReceipt($operation, $client, (int) $receipt->scope_object_id, $request);
            }
            if ($taskClassification) {
                AgentTaskClassification::task($client, (int) $receipt->scope_object_id, $request->user());
            }
            if ($quoteTemplate) {
                AgentSalesQuoteDraftTools::authorize($name, $principal, $client, (int) $receipt->scope_object_id);
                AgentSalesQuoteDraftTools::version($client, (int) $receipt->scope_object_id);
            }
            if ($quoteConversion) {
                AgentSalesQuoteConversionPlans::authorize($name, $principal, $client, (int) $receipt->scope_object_id);
                AgentSalesQuoteConversionPlans::plan($client, (int) $receipt->scope_object_id);
            }

            return $result;
        }
        unset($args['idempotency_key']);
        ksort($args);
        $fingerprint = hash('sha256', json_encode($args, JSON_THROW_ON_ERROR));
        if ($receipt) {
            if ($ticketDetails) {
                abort_unless((int) $receipt->client_id === $client && (int) $receipt->scope_object_id === (int) $args['ticket_id'], 404);
            }
            abort_if(($risk || $calendar || $scheduleConfig || $commercialUpdate || $contact || $ticketTime || $ticketReadState || $operation === self::REGISTER_TASK_TIME
                || $communicationPreview || $ticketCost || $taskClassification || $quoteTemplate || $quoteConversion)
                && (int) $receipt->client_id !== $client, 404);
            $result = json_decode($receipt->result, true, flags: JSON_THROW_ON_ERROR);
            if ($operation === self::REGISTER_TASK_TIME) {
                $result = self::taskTimeReceipt($request, $principal, $receipt, $result);
            }
            abort_unless(hash_equals($receipt->fingerprint, $fingerprint), 409);

            if ($ticketReadState) {
                AgentTicketReadState::checkReceipt($readTicket, $operation, $result);
            }

            if ($mail) {
                AgentTicketMailbox::checkReceipt($principal, $receipt, $result, $request);
            }
            if ($asset) {
                AgentManualAssets::checkReceipt($principal, $receipt, $result);
            }
            if ($risk) {
                AgentRiskTools::authorizeReceipt($principal, $receipt, $result, $request);

                return AgentRiskTools::publicResult($result);
            }
            if ($calendar) {
                AgentCalendarTools::authorizeReceipt($principal, $receipt, $result, $request);
            }
            if ($scheduleConfig) {
                AgentTaskScheduleCommands::authorizeReceipt($principal, $receipt, $result, $request);
            }
            if ($documentation) {
                AgentTicketDocumentation::currentTicket($client, (int) $receipt->scope_object_id);
            }
            if ($economy) {
                AgentEconomyOrders::order($client, (int) $receipt->scope_object_id);
            }
            if ($knowledge) {
                AgentKnowledgeArticles::receiptScope($operation, $client, (int) $result['object_id'], $request, $principal);
            }
            if ($document) {
                AgentDocumentationRecords::receiptScope($operation, $client, (int) $result['object_id'], $request, $principal);
            }
            if ($contact) {
                AgentContacts::receiptScope($request, $principal, $name, $operation, $client, (int) $result['object_id']);
            }
            if ($ticketTime) {
                AgentTicketTimeTools::assertScope($request, $principal, $name, $client, (int) $receipt->scope_object_id);
            }
            if ($commercialUpdate) {
                AgentSalesOpportunityTools::currentOpportunity($client, (int) $receipt->scope_object_id);
            }
            if ($communicationPreview) {
                AgentCommercialCommunication::authorizeReceipt($client, (int) $receipt->scope_object_id, $result['data']['id'], $request);
            }
            if ($ticketCost) {
                AgentTicketCosts::authorizeReceipt($operation, $client, (int) $receipt->scope_object_id, $request);
            }
            if ($taskClassification) {
                AgentTaskClassification::task($client, (int) $receipt->scope_object_id, $request->user());
            }
            if ($quoteTemplate) {
                AgentSalesQuoteDraftTools::authorize($name, $principal, $client, (int) $receipt->scope_object_id);
                AgentSalesQuoteDraftTools::version($client, (int) $receipt->scope_object_id);
            }
            if ($quoteConversion) {
                AgentSalesQuoteConversionPlans::authorize($name, $principal, $client, (int) $receipt->scope_object_id);
                AgentSalesQuoteConversionPlans::plan($client, (int) $receipt->scope_object_id);
            }

            return $result;
        }
        $actor = $request->user();
        $customer = Client::query()->findOrFail($client);
        if ($communicationPreview) {
            [$object, $deliveryState] = AgentCommercialCommunication::preview($args, $request);
        } elseif ($ticketReadState) {
            [$object, $readState] = AgentTicketReadState::execute($name, $args, $request, $readTicket);
        } elseif ($ticketDetails) {
            $object = AgentNativeOrganizationExecutor::updateTicketDetails($request, $principal, $args);
        } elseif ($ticketCost) {
            [$object, $costState] = AgentTicketCosts::execute($name, $args, $request);
        } elseif ($taskClassification) {
            $object = AgentTaskClassification::execute($args, $request);
        } elseif ($quoteTemplate) {
            $object = AgentSalesQuoteDraftTools::apply($args, $request, $principal);
        } elseif ($quoteConversion) {
            $object = AgentSalesQuoteConversionPlans::execute($args, $request, $principal);
        } elseif ($risk) {
            $object = AgentRiskTools::execute($name, $args, $request);
        } elseif ($calendar) {
            $object = AgentCalendarTools::execute($name, $args, $request);
        } elseif ($scheduleConfig) {
            $object = AgentTaskScheduleCommands::execute($name, $args, $request, $principal);
        } elseif ($mail) {
            [$object, $mailState] = AgentTicketMailbox::execute($name, $args, $request);
        } elseif ($asset) {
            $object = AgentManualAssets::execute($name, $args, $request);
        } elseif (isset(AgentSalesQuotes::commands()[$name])) {
            $object = AgentSalesQuotes::execute($name, $args, $request);
        } elseif (isset(AgentSalesOpportunityTools::commands()[$name])) {
            $object = AgentSalesOpportunityTools::execute($name, $args, $request);
        } elseif (isset(AgentSalesLeadTools::commands()[$name])) {
            $object = AgentSalesLeadTools::execute($name, $args, $request);
        } elseif (isset(AgentWorkflowCommands::definitions()[$name])) {
            $object = AgentWorkflowCommands::execute($name, $args, $request, $principal);
        } elseif ($documentation) {
            $object = AgentTicketDocumentation::request($args, $actor);
        } elseif ($economy) {
            $object = AgentEconomyOrders::execute($name, $args, $request);
        } elseif ($knowledge) {
            $object = AgentKnowledgeArticles::execute($name, $args, $request, $principal);
        } elseif ($document) {
            $object = AgentDocumentationRecords::execute($name, $args, $request, $principal);
        } elseif ($contact) {
            $object = AgentContacts::execute($name, $args, $request, $principal);
        } elseif ($ticketTime) {
            $object = AgentTicketTimeTools::execute($name, $args, $request);
        } elseif (isset(AgentTicketCommands::definitions()[$name])) {
            $object = AgentTicketCommands::execute($name, $args, $request, 'mcp:'.hash('sha256', $principal->id.':'.$key), $correlation);
        } elseif ($name === 'nexum.clients.update_notes') {
            $object = Client::query()->lockForUpdate()->findOrFail($client);
            abort_unless(hash_equals(ClientRevision::of($object), $args['expected_revision']), 409);
            app(UpdateClientNotes::class)->handle($object, $args['notes']);
        } elseif (in_array($name, ['nexum.sites.create', 'nexum.sites.update'], true)) {
            $customer = Client::query()->lockForUpdate()->findOrFail($client);
            $site = isset($args['site_id']) ? $customer->sites()->lockForUpdate()->findOrFail($args['site_id']) : null;
            if ($site instanceof ClientSite) {
                abort_unless(hash_equals(ClientRevision::of($site), $args['expected_revision']), 409);
            }
            $fields = Validator::make($args, SaveClientSite::rules($customer, $site))->validate();
            if ($site === null) {
                $fields['is_default'] = ! $customer->sites()->where('is_default', true)->exists();
            }
            $object = app(SaveClientSite::class)->handle($customer, $fields, $site);
        } elseif (isset($args['opportunity_id'])) {
            $opportunity = \App\Modules\Sales\Models\SalesOpportunity::query()->where('client_id', $client)->lockForUpdate()->findOrFail($args['opportunity_id']);
            abort_unless(hash_equals(\App\Modules\Sales\Support\SalesRevision::of($opportunity), $args['expected_revision']), 409);
            $object = match ($name) {
                'nexum.opportunities.mark_lost' => app(\App\Modules\Sales\Actions\MarkSalesOpportunityLost::class)->handle($opportunity, $args['lost_reason'], $args['internal_note'] ?? null, $actor),
                'nexum.opportunities.reopen' => app(\App\Modules\Sales\Actions\ReopenSalesOpportunity::class)->handle($opportunity, $args['status'], $actor),
            };
        } elseif ($name === 'nexum.tasks.create') {
            $payload = app(TaskApiPayload::class)->prepare($request, $args, $customer);
            Validator::make($payload, ['checklist.*.title' => ['string', 'max:255']])->validate();
            $object = app(StoreTask::class)->handle($payload, $actor, $customer);
        } elseif ($name === 'nexum.opportunities.create') {
            $object = app(StoreSalesOpportunity::class)->handle($args, $actor);
        } else {
            $payload = $args;
            $parameters = [];
            if (isset(self::TASK_ACTIONS[$name]) || $name === 'nexum.tasks.update_details') {
                $task = Task::query()->where('client_id', $client)->lockForUpdate()->findOrFail($args['task_id']);
                app(TaskApiScope::class)->assert($task, $actor);
                unset($payload['client_id'],$payload['task_id']);
                $parameters['task'] = $task;
                $handler = $name === 'nexum.tasks.update_details'
                    ? [app(TaskController::class), 'update']
                    : [app(TaskOperationController::class), self::TASK_ACTIONS[$name]];
                if ($name === 'nexum.tasks.update_details') {
                    abort_unless($task->owner instanceof Client, 403);
                    abort_if($payload === [], 422, 'Specify one or more task details to update.');
                } elseif ($name === 'nexum.tasks.complete') {
                    if (! $task->completed_at && $task->owner instanceof Ticket && (int) $task->timeEntries()->sum('minutes') === 0) {
                        $message = 'An active employee with ticket.register_time must record time before this Ticket task can be completed.';
                        throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                            'code' => 'ticket_task_time_required', 'message' => $message, 'errors' => ['task' => [$message]],
                        ], 422)->header('Cache-Control', 'no-store'));
                    }
                } elseif ($name === 'nexum.tasks.set_checklist_item') {
                    $parameters['item'] = $task->checklistItems()->findOrFail($args['item_id']);
                    unset($payload['item_id']);
                } elseif ($name === self::REGISTER_TASK_TIME) {
                    if ($task->owner instanceof Ticket) {
                        $ticketTimeParentId = (int) $task->owner->id;
                        AgentTicketTimeTools::assertScope($request, $principal, AgentTicketTimeTools::REGISTER, $client, $ticketTimeParentId);
                    }
                    $payload['idempotency_key'] = 'mcp:'.hash('sha256', $principal->id.':'.$key);
                }
            } else {
                abort_unless($name === 'nexum.tickets.create', 404);
                // Keep the selected references active through the native validation and creation transaction.
                foreach (['priority_id' => TicketPriority::class, 'ticket_type_id' => TicketType::class] as $field => $model) {
                    if (isset($payload[$field]) && ! $model::query()->where('is_active', true)->lockForUpdate()->find($payload[$field])) {
                        throw ValidationException::withMessages([$field => 'Select an active ticket option.']);
                    }
                }
                $handler = [app(TicketController::class), 'store'];
            }
            $sub = clone $request;
            $sub->setJson(new InputBag($payload));
            app()->instance('request', $sub);
            try {
                $response = app()->call($handler, $parameters + ['request' => $sub]);
                if ($response instanceof JsonResource) {
                    $response = $response->response($sub);
                }
                $id = data_get($response->getData(true), 'data.id');
                abort_unless($response->isSuccessful() && is_numeric($id), 500);
            } finally {
                app()->instance('request', $request);
            }
        }
        $result = ['status' => 'committed', 'receipt_id' => (string) Str::uuid(), 'client_id' => $client, 'object_id' => isset($object) ? (int) $object->getKey() : (int) $id,
            'tool' => $operation, 'correlation_id' => $correlation];
        if ($risk) {
            $result += AgentRiskTools::storedResult($operation, $object, $request);
        }
        if ($mail) {
            $result['data'] = $mailState;
        }
        if ($ticketReadState) {
            $result['data'] = $readState;
        }
        if ($ticketDetails) {
            $result['data'] = ['revision' => AgentTicketCommands::revision($object)];
        }
        if ($communicationPreview) {
            $result['data'] = $deliveryState;
        }
        if ($ticketCost) {
            $result['data'] = $costState;
        }
        if ($quoteConversion) {
            $result['data'] = AgentSalesQuoteConversionPlans::result($object);
        }
        if ($asset) {
            $result['data'] = AgentManualAssets::fields($object);
        }
        if ($knowledge) {
            $result['data'] = AgentKnowledgeArticles::result($object);
        }
        if ($document) {
            $result['data'] = AgentDocumentationRecords::result($object);
        }
        if ($scheduleConfig) {
            $result['data'] = AgentTaskScheduleCommands::result($operation, $object, $request);
        }
        $scope = match (true) {
            $quoteConversion => $args['plan_id'],
            $quoteTemplate => $args['version_id'],
            $contact => $args['contact_id'] ?? null,
            default => $args['ticket_id'] ?? $args['task_id'] ?? $args['opportunity_id'] ?? $args['site_id'] ?? $args['asset_id']
                ?? $args['risk_assessment_id'] ?? $args['risk_item_id'] ?? $args['risk_update_id'] ?? $args['order_id']
                ?? $args['calendar_event_id'] ?? $args['article_id'] ?? $args['documentation_id']
                ?? $args['template_schedule_id'] ?? $args['template_id'] ?? $args['contract_id'] ?? null,
        };
        $storedResult = isset($ticketTimeParentId) ? $result + ['ticket_time_parent_id' => $ticketTimeParentId] : $result;
        DB::table('mcp_operation_receipts')->insert(['id' => $result['receipt_id'], 'principal_id' => $principal->id, 'tool' => $operation,
            'idempotency_key' => $key, 'fingerprint' => $fingerprint, 'client_id' => $client, 'result' => json_encode($storedResult, JSON_THROW_ON_ERROR),
            'correlation_id' => $correlation, 'task_reference' => $taskReference, 'scope_object_id' => $scope, 'created_at' => now(), 'updated_at' => now()]);

        return $risk ? AgentRiskTools::publicResult($result) : $result;
    }

    private static function taskTimeReceipt(Request $request, stdClass $principal, stdClass $receipt, array $result): array
    {
        if (! isset($result['ticket_time_parent_id'])) {
            return $result;
        }

        $client = (int) $receipt->client_id;
        $taskId = (int) $receipt->scope_object_id;
        $ticket = (int) $result['ticket_time_parent_id'];
        abort_unless(AgentAccessIdentity::allows($principal, self::REGISTER_TASK_TIME, $client, $taskId), 403);
        $task = Task::query()->where('client_id', $client)->lockForUpdate()->findOrFail($taskId);
        app(TaskApiScope::class)->assert($task, $request->user());
        abort_unless($task->owner instanceof Ticket && (int) $task->owner->id === $ticket, 404);
        AgentTicketTimeTools::assertScope($request, $principal, AgentTicketTimeTools::REGISTER, $client, $ticket);
        unset($result['ticket_time_parent_id']);

        return $result;
    }
}
