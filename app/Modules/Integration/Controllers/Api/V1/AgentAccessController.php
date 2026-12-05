<?php

namespace App\Modules\Integration\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Economy\Support\EconomyMutex;
use App\Modules\Email\Services\MailboxAccess;
use App\Modules\Integration\Support\AgentAccessIdentity;
use App\Modules\Integration\Support\AgentAssetRecords;
use App\Modules\Integration\Support\AgentManualAssets;
use App\Modules\Integration\Support\AgentBusinessCommands;
use App\Modules\Integration\Support\AgentCalendarTools;
use App\Modules\Integration\Support\AgentCommercialCommunication;
use App\Modules\Integration\Support\AgentCommercialDeliveryReceipt;
use App\Modules\Integration\Support\AgentCommercialRecords;
use App\Modules\Integration\Support\AgentClientProfileTools;
use App\Modules\Integration\Support\AgentClientWorkspaceReads;
use App\Modules\Integration\Support\AgentLicenceProviderTools;
use App\Modules\Integration\Support\AgentClientTimeReports;
use App\Modules\Integration\Support\AgentCustomerReportDiscovery;
use App\Modules\Integration\Support\AgentClientTimeUsage;
use App\Modules\Integration\Support\AgentContractDrafts;
use App\Modules\Integration\Support\AgentContractAttestationPreview;
use App\Modules\Integration\Support\AgentContacts;
use App\Modules\Integration\Support\AgentCustomerRecords;
use App\Modules\Integration\Support\AgentDocumentationRecords;
use App\Modules\Integration\Support\AgentEconomyOrders;
use App\Modules\Integration\Support\AgentExternalTicketCommands;
use App\Modules\Integration\Support\AgentGrantObject;
use App\Modules\Integration\Support\AgentKnowledgeArticles;
use App\Modules\Integration\Support\AgentKnowledgeBookStackStatus;
use App\Modules\Integration\Support\AgentLicenceRecords;
use App\Modules\Integration\Support\AgentManagementTools;
use App\Modules\Integration\Support\AgentPublicDiscovery;
use App\Modules\Integration\Support\AgentIntakeRecords;
use App\Modules\Integration\Support\AgentTicketCatalog;
use App\Modules\Integration\Support\AgentTicketHistory;
use App\Modules\Integration\Support\AgentCommercialCatalog;
use App\Modules\Integration\Support\AgentNativeOrganizationTools;
use App\Modules\Integration\Support\AgentNativeOrganizationExecutor;
use App\Modules\Integration\Support\AgentNativeReportDiscoveryPolicy;
use App\Modules\Integration\Support\AgentQuickTimebankTools;
use App\Modules\Integration\Support\AgentRecordPage;
use App\Modules\Integration\Support\AgentRiskTools;
use App\Modules\Integration\Support\AgentSignalRecords;
use App\Modules\Integration\Support\AgentStoragePurchases;
use App\Modules\Integration\Support\AgentTaskScheduleCommands;
use App\Modules\Integration\Support\AgentTaskClassification;
use App\Modules\Integration\Support\AgentTaskTemplates;
use App\Modules\Integration\Support\AgentMarketingRecords;
use App\Modules\Integration\Support\AgentRelationshipRecords;
use App\Modules\Integration\Support\AgentSalesLeadTools;
use App\Modules\Integration\Support\AgentSalesQuotePdf;
use App\Modules\Integration\Support\AgentSalesQuotes;
use App\Modules\Integration\Support\AgentSalesOpportunityTools;
use App\Modules\Integration\Support\AgentSalesQuoteDraftTools;
use App\Modules\Integration\Support\AgentSalesQuoteConversionPlans;
use App\Modules\Integration\Support\AgentTicketCommands;
use App\Modules\Integration\Support\AgentTicketDocumentation;
use App\Modules\Integration\Support\AgentTicketLinkedRecords;
use App\Modules\Integration\Support\AgentTicketMailbox;
use App\Modules\Integration\Support\AgentTicketReadState;
use App\Modules\Integration\Support\AgentTicketDetailUpdates;
use App\Modules\Integration\Support\AgentTicketRecords;
use App\Modules\Integration\Support\AgentTicketReplyDraft;
use App\Modules\Integration\Support\AgentTicketTimeTools;
use App\Modules\Integration\Support\AgentTicketTimeMaintenance;
use App\Modules\Integration\Support\AgentTicketPlannedLineTools;
use App\Modules\Integration\Support\AgentTicketCosts;
use App\Modules\Integration\Support\AgentTicketRelationshipRecords;
use App\Modules\Integration\Support\AgentTicketWorkflowRecords;
use App\Modules\Integration\Support\AgentTimebankCommands;
use App\Modules\Integration\Support\AgentToolCatalogue;
use App\Modules\Integration\Support\DomainApiAuthorization;
use App\Modules\Ticket\Actions\StoreIdempotentTicketInternalNote;
use App\Modules\Ticket\Controllers\Api\V1\TicketEmailDraftApiController;
use App\Modules\Ticket\Exceptions\TicketMessageIdempotencyConflict;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Services\TicketMutationScopeGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use stdClass;

final class AgentAccessController extends Controller
{
    public function readiness(): JsonResponse
    {
        $ready = false;
        if (Str::isUuid(config('agent-access.organization_id')) && in_array(config('agent-access.environment'), ['test', 'development', 'production'], true)) {
            try {
                foreach (['mcp_principals', 'mcp_tool_grants', 'mcp_organization_tool_grants', 'mcp_access_requests', 'mcp_operation_receipts', 'mcp_organization_operation_receipts'] as $table) {
                    DB::table($table)->select('id')->limit(1)->exists();
                }
                $ready = Schema::hasColumn('commercial_delivery_attempts', 'client_id');
            } catch (\Illuminate\Database\QueryException) {
                $ready = false;
            }
        }

        return response()->json(['ready' => $ready], $ready ? 200 : 503)->header('Cache-Control', 'no-store');
    }

    public function catalogue(Request $request): JsonResponse
    {
        $principal = app(AgentAccessIdentity::class)->require($request, management: true);
        $allowed = array_fill_keys(AgentAccessIdentity::grants($principal)->distinct()->pluck('tool')->all(), true);
        $organization = array_fill_keys(AgentAccessIdentity::organizationGrants($principal)->pluck('tool')->all(), true);
        $clientWorkspace = AgentClientWorkspaceReads::operations();
        $nativeCustomerTools = $clientWorkspace + AgentTicketTimeMaintenance::definitions() + AgentTicketPlannedLineTools::definitions()
            + AgentLicenceProviderTools::definitions() + AgentTicketReplyDraft::definitions() + AgentTicketReadState::nativeFilterDefinitions()
            + AgentSignalRecords::contactDefinitions() + AgentKnowledgeBookStackStatus::definitions() + AgentTicketDetailUpdates::nativeFilterDefinitions();
        $nativeAllowed = $organization || array_intersect_key($nativeCustomerTools + AgentCommercialDeliveryReceipt::definitions()
            + AgentContractAttestationPreview::definitions(), $allowed)
            ? AgentNativeOrganizationExecutor::catalogueFilter($request, $principal) : null;
        $tools = array_values(AgentManagementTools::contracts($request, $principal));
        foreach (AgentToolCatalogue::definitions() as $name => $definition) {
            $granted = match ($definition['scope'] ?? 'customer') {
                'customer' => isset($allowed[$name]),
                'organization' => isset($organization[$name]),
                default => false,
            };
            if ($granted && AgentToolCatalogue::eligible($definition, $principal->kind) && $this->permittedTool($request, $principal, $name, $definition)
                && ($definition['pack'] !== AgentClientTimeReports::PACKAGE || AgentClientTimeReports::visible($request))
                && ($definition['pack'] !== AgentCustomerReportDiscovery::PACKAGE || AgentCustomerReportDiscovery::visible($request->user()))
                && ($definition['pack'] !== AgentExternalTicketCommands::PACKAGE || AgentExternalTicketCommands::visible($request, $principal, $name))
                && ($definition['pack'] !== AgentNativeOrganizationTools::PACKAGE
                    || ($nativeAllowed && $nativeAllowed(AgentNativeOrganizationTools::operations()[$name])))
                && ($definition['pack'] !== AgentTicketReplyDraft::PACKAGE
                    || ($nativeAllowed && $nativeAllowed(AgentTicketReplyDraft::operation()) && AgentTicketReplyDraft::grants($principal)->exists()))
                && ($definition['pack'] !== AgentCommercialDeliveryReceipt::PACKAGE
                    || ($nativeAllowed && $nativeAllowed(AgentCommercialDeliveryReceipt::operation()) && AgentCommercialDeliveryReceipt::grants($principal)->exists()))
                && ($definition['pack'] !== AgentKnowledgeBookStackStatus::PACKAGE
                    || ($nativeAllowed && $nativeAllowed(AgentKnowledgeBookStackStatus::operation()) && AgentKnowledgeBookStackStatus::grants($principal)->exists()))
                && ($definition['pack'] !== AgentContractAttestationPreview::PACKAGE
                    || ($nativeAllowed && $nativeAllowed(AgentContractAttestationPreview::operation()) && AgentContractAttestationPreview::grants($principal)->exists()))
                && ($definition['pack'] !== AgentClientWorkspaceReads::PACKAGE || ($nativeAllowed && $nativeAllowed($clientWorkspace[$name])))
                && ($definition['pack'] !== AgentLicenceProviderTools::PACKAGE
                    || ($nativeAllowed && $nativeAllowed($definition) && AgentLicenceProviderTools::visible($name, $allowed)))
                && ($definition['pack'] !== AgentContractDrafts::PACKAGE || AgentContractDrafts::visible($principal, $name, $definition))
                && ($definition['pack'] !== AgentClientProfileTools::PACKAGE || AgentClientProfileTools::visible($principal, $name))
                && ($definition['pack'] !== AgentTicketTimeTools::PACKAGE || AgentTicketTimeTools::visible($principal, $name))
                && ($definition['pack'] !== AgentTicketTimeMaintenance::PACKAGE
                    || ($nativeAllowed && $nativeAllowed($definition) && AgentTicketTimeMaintenance::grant($principal, $name)->exists()))
                && ($definition['pack'] !== AgentTicketPlannedLineTools::PACKAGE
                    || ($nativeAllowed && $nativeAllowed($definition) && AgentTicketPlannedLineTools::grants($principal, $name)->exists()))
                && ($definition['pack'] !== AgentTicketReadState::PACKAGE
                    || ($nativeAllowed && $nativeAllowed($definition) && AgentTicketReadState::visible($principal, $name)))
                && ($definition['pack'] !== AgentTicketDetailUpdates::PACKAGE
                    || ($nativeAllowed && $nativeAllowed($definition) && AgentTicketDetailUpdates::grants($principal, $name)->exists()))
                && ($definition['pack'] !== AgentSignalRecords::CONTACT_PACKAGE
                    || ($nativeAllowed && $nativeAllowed($definition) && AgentSignalRecords::contactGrants($principal, $name)->exists()))
                && ($definition['pack'] !== AgentTicketCosts::PACKAGE || AgentTicketCosts::permitted($request, $name))
                && ($definition['pack'] !== AgentTaskScheduleCommands::PACKAGE || AgentTaskScheduleCommands::visible($principal, $name))
                && ($definition['pack'] !== AgentMarketingRecords::PACKAGE || AgentMarketingRecords::visible($principal, $name))
                && ($definition['pack'] !== AgentSalesQuoteDraftTools::PACKAGE || AgentSalesQuoteDraftTools::visible($principal, $name))
                && ($definition['pack'] !== AgentSalesQuoteConversionPlans::PACKAGE || AgentSalesQuoteConversionPlans::visible($principal, $name))
                && ($definition['pack'] !== AgentRelationshipRecords::PACKAGE || AgentRelationshipRecords::visible($principal, $name))
                && ($definition['pack'] !== AgentPublicDiscovery::PACKAGE || AgentPublicDiscovery::visible($request, $principal))) {
                $tools[] = AgentToolCatalogue::contract($name, $definition);
            }
        }

        return response()->json(['principal' => $principal->id, 'user_id' => (int) $principal->user_id, 'tools' => $tools])->header('Cache-Control', 'no-store');
    }

    public function execute(Request $request, string $tool): JsonResponse
    {
        if (str_starts_with($tool, 'nexum.access.')) {
            return AgentManagementTools::execute($request, $tool, app(AgentAccessIdentity::class)->require($request, management: true));
        }
        $definition = AgentToolCatalogue::definitions()[$tool] ?? null;
        $caller = app(AgentAccessIdentity::class)->require($request);
        abort_unless($definition && AgentToolCatalogue::eligible($definition, $caller->kind) && $this->permittedTool($request, $caller, $tool, $definition)
            && match ($definition['scope'] ?? 'customer') {
                'customer' => AgentAccessIdentity::grants($caller)->where('tool', $tool)->exists(),
                'organization' => AgentAccessIdentity::allowsOrganizationTool($caller, $tool),
                default => false,
            }, 403);
        if ($definition['pack'] === AgentExternalTicketCommands::PACKAGE) {
            abort_unless(AgentExternalTicketCommands::visible($request, $caller, $tool), 403);
        }
        if ($definition['pack'] === AgentSalesQuoteDraftTools::PACKAGE) {
            abort_unless(AgentSalesQuoteDraftTools::visible($caller, $tool), 403);
        }
        if ($definition['pack'] === AgentSalesQuoteConversionPlans::PACKAGE) {
            abort_unless(AgentSalesQuoteConversionPlans::visible($caller, $tool), 403);
        }
        if ($definition['pack'] === AgentNativeOrganizationTools::PACKAGE) {
            abort_unless(AgentNativeOrganizationExecutor::canInvoke($request, $caller, AgentNativeOrganizationTools::operations()[$tool]), 403);
            return AgentNativeOrganizationTools::dispatch($request, $tool);
        }
        $data = $request->validate(['arguments' => ['present', 'array:'.implode(',', array_keys($definition['fields']))],
            'task_reference' => ['sometimes', 'string', 'regex:/\A[A-Za-z0-9_.-]{1,96}\z/']]);
        abort_if(array_diff(array_keys($request->all()), ['arguments', 'task_reference']), 422);
        $args = $data['arguments'];
        $rules = [];
        foreach ($definition['fields'] as $field => $kind) {
            $presence = in_array($kind, ['nullable_id', 'client_time_note'], true) ? 'present' : (str_ends_with($kind, '?') ? 'sometimes' : 'required');
            $rules[$field] = [$presence, ...match (rtrim($kind, '?')) {
                'id' => ['integer', 'min:1'], 'cursor' => ['integer', 'min:0'],
                'nullable_id' => ['nullable', 'integer', 'min:1'],
                'task_estimate' => ['nullable', 'integer', 'min:1', 'max:4294967295'],
                'nullable_note' => ['nullable', 'string', 'max:10000'],
                'sales_nullable_note' => ['nullable', 'string', 'max:4000'],
                'sales_count' => ['nullable', 'integer', 'min:0', 'max:1000000'],
                'sales_value' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
                'sales_probability' => ['nullable', 'integer', 'min:0', 'max:100'],
                'quote_text' => ['nullable', 'string', 'max:20000'],
                'markdown' => ['string', 'min:1', 'max:20000'],
                'quote_line_slot' => ['string', 'max:100'],
                'quote_quantity' => ['numeric', 'min:0.01', 'max:100000'],
                'quote_amount' => ['numeric', 'min:0', 'max:9999999'],
                'quote_vat' => ['numeric', 'min:0', 'max:100'],
                'quote_discount_type' => ['in:amount,percent'],
                'quote_conversion_status' => [\Illuminate\Validation\Rule::in(AgentSalesQuoteConversionPlans::STATUSES)],
                'licence_issue_quantity' => ['integer', 'between:1,100000'],
                'licence_quantity' => ['integer', 'between:0,100000'],
                'licence_provider_status' => ['in:activate,suspend'],
                'quote_cadence' => [\Illuminate\Validation\Rule::in(array_keys(\App\Modules\Sales\Support\SalesQuotePresentation::CADENCES))],
                'sales_local_activity_type' => [\Illuminate\Validation\Rule::in(AgentSalesOpportunityTools::LOCAL_ACTIVITY_TYPES)],
                'contract_communication_kind' => [\Illuminate\Validation\Rule::in(AgentCommercialCommunication::KINDS)],
                'legacy_document_type' => [\Illuminate\Validation\Rule::in(AgentContractAttestationPreview::DOCUMENT_TYPES)],
                'lead_type' => [\Illuminate\Validation\Rule::in(array_keys(\App\Modules\Sales\Actions\EnsureSalesDefaults::TYPES))],
                'lead_temperature' => ['integer', 'between:1,5'],
                'lead_estimate' => ['integer', 'between:0,1000000'],
                'stakeholder_note' => ['nullable', 'string', 'max:1000'],
                'risk_initial_status' => [\Illuminate\Validation\Rule::in(array_keys(\App\Modules\Risk\Support\RiskSettings::ASSESSMENT_STATUS_OPTIONS))],
                'risk_assessment_filter' => [\Illuminate\Validation\Rule::in([...array_keys(\App\Modules\Risk\Support\RiskSettings::ASSESSMENT_STATUS_OPTIONS), 'approved'])],
                'risk_item_status' => [\Illuminate\Validation\Rule::in(array_keys(\App\Modules\Risk\Support\RiskSettings::ITEM_STATUS_OPTIONS))],
                'risk_score' => ['integer', 'between:1,5'],
                'risk_nullable_score' => ['nullable', 'integer', 'between:1,5'],
                'nullable_location' => ['nullable', 'string', 'max:255'],
                'calendar_instant' => ['date', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/'],
                'calendar_timezone' => ['timezone', 'max:64'],
                'calendar_status' => [\Illuminate\Validation\Rule::in(AgentCalendarTools::STATUSES)],
                'calendar_transparency' => [\Illuminate\Validation\Rule::in(AgentCalendarTools::TRANSPARENCIES)],
                'calendar_visibility' => [\Illuminate\Validation\Rule::in(AgentCalendarTools::VISIBILITIES)],
                'task_schedule_interval' => [\Illuminate\Validation\Rule::in(AgentTaskScheduleCommands::INTERVALS)],
                'task_schedule_offset' => ['nullable', 'integer', 'between:-525600,525600'],
                'storage_purchase_status' => [\Illuminate\Validation\Rule::in(\App\Modules\Storage\Models\PurchaseOrder::statuses())],
                'nullable_website' => ['nullable', 'url:http,https', 'regex:/\Ahttps?:\/\//', 'max:255'],
                'nullable_billing_email' => ['nullable', 'email', 'max:255'],
                'public_form_slug' => ['string', 'regex:/\A[A-Za-z0-9_-]{1,120}\z/'],
                'contact_phone' => ['nullable', 'string', 'max:100'],
                'contact_language' => ['nullable', 'string', 'max:10'],
                'contact_lookup' => ['in:clients,sites,titles'],
                'contact_status' => [\Illuminate\Validation\Rule::in(array_keys(\App\Modules\Contact\Support\ContactSettings::STATUS_OPTIONS))],
                'contact_type' => [\Illuminate\Validation\Rule::in(array_keys(\App\Modules\Contact\Support\ContactSettings::CONTACT_TYPE_OPTIONS))],
                'contact_relation' => [\Illuminate\Validation\Rule::in(array_keys(\App\Modules\Contact\Support\ContactSettings::RELATION_OPTIONS))],
                'client_time_note' => ['nullable', 'string', 'max:2000'],
                'client_time_rate' => ['string', 'max:50', 'regex:/\A(?:(?:contract|global):[1-9][0-9]{0,17}|contract-fallback:[1-9][0-9]{0,17}:[1-9][0-9]{0,17})\z/'],
                'nullable_quote_title' => ['nullable', 'string', 'max:255'],
                'nullable_boolean' => ['nullable', 'boolean'],
                'nullable_date' => ['nullable', 'date_format:Y-m-d'],
                'timebank_history_source' => ['in:quick,ticket,adjustment,reversal'],
                'timebank_adjustment_mode' => ['in:restore,zero,custom'],
                'timebank_minutes' => ['integer', 'between:0,52560000'],
                'preview_proof' => ['string', 'max:20000', 'regex:/\A[A-Za-z0-9+\/]+={0,2}\z/'],
                'ticket_rate_key' => ['string', 'max:100'],
                'ticket_invoice_text' => ['string', 'max:2000'],
                'nullable_ticket_invoice_text' => ['nullable', 'string', 'max:2000'],
                'nullable_ticket_rate_key' => ['nullable', 'string', 'max:100'],
                'ticket_time_delete_preview' => ['string', 'max:8192'],
                'ticket_time_delete_key' => ['string', 'regex:/\A[A-Za-z0-9_.:-]{8,100}\z/'],
                'ticket_cost_quantity' => ['integer', 'min:1', 'max:100000'],
                'ticket_cost_amount' => ['numeric', 'min:0', 'max:9999999999.99'],
                'ticket_cost_currency' => ['string', 'regex:/\A[A-Za-z]{3}\z/'],
                'task_form_catalog' => [\Illuminate\Validation\Rule::in(AgentCustomerRecords::TASK_FORM_CATALOGS)],
                'ticket_mail_reply_mode' => [\Illuminate\Validation\Rule::in(AgentTicketReplyDraft::MODES)],
                'boolean' => ['boolean'],
                'query' => ['string', 'min:1', 'max:180'],'direction' => ['in:asc,desc'],
                'limit' => ['integer', 'between:1,100'], 'note' => ['string', 'max:10000'], 'uuid' => ['uuid'], 'date' => ['date_format:Y-m-d'],
                'title' => ['string', 'max:180'],'minutes' => ['integer', 'between:1,1440'],
                'site_text' => ['string', 'min:1', 'max:255'], 'locality' => ['string', 'min:1', 'max:100'], 'postcode' => ['string', 'min:1', 'max:20'],
                'revision' => ['string', 'regex:/\A[0-9a-f]{64}\z/'],'transition' => ['string', 'max:100'],'reason' => ['string', 'max:2000'],
                'short_reason' => ['string', 'max:1000'], 'time_report_format' => ['in:pdf,xlsx'],
                'outcome' => ['in:completed,customer_declined,cancelled,no_sale'],
                default => AgentContractDrafts::argumentRules()[rtrim($kind, '?')],
                'sales_note' => ['string', 'max:4000'], 'reopen_status' => [\Illuminate\Validation\Rule::in(\App\Modules\Sales\Actions\ReopenSalesOpportunity::REOPEN_STATUSES)],
            }];
        }
        Validator::make($args, $rules)->validate();
        $correlation = $request->header('X-Correlation-ID');
        abort_unless(Str::isUuid($correlation), 422);
        if ($definition['pack'] === AgentClientWorkspaceReads::PACKAGE) {
            return response()->json(AgentNativeOrganizationExecutor::readClientWorkspace($request, $tool, $args))->header('Cache-Control', 'no-store');
        }
        if ($tool === AgentTicketReplyDraft::TOOL) {
            return response()->json(AgentNativeOrganizationExecutor::prepareTicketReplyDraft($request, $args))->header('Cache-Control', 'no-store');
        }
        if ($tool === AgentCommercialDeliveryReceipt::TOOL) {
            return response()->json(AgentNativeOrganizationExecutor::readCommercialDeliveryReceipt($request, $args))->header('Cache-Control', 'no-store');
        }
        if ($tool === AgentKnowledgeBookStackStatus::TOOL) {
            return response()->json(AgentNativeOrganizationExecutor::readKnowledgeBookStackStatus($request, $args))->header('Cache-Control', 'no-store');
        }
        if ($tool === AgentContractAttestationPreview::TOOL) {
            return response()->json(AgentNativeOrganizationExecutor::readContractAttestationPreviewStatus($request, $args))->header('Cache-Control', 'no-store');
        }
        if ($definition['pack'] === AgentLicenceProviderTools::PACKAGE) {
            if (! ($definition['write'] ?? false)) {
                return response()->json(AgentLicenceProviderTools::receipt($request, $tool, $args))->header('Cache-Control', 'no-store');
            }
            $result = AgentNativeOrganizationExecutor::writeClientLicence($request, $tool, $args);

            return response()->json($result['body'], $result['status'])->header('Cache-Control', 'no-store');
        }
        if ($tool === AgentExternalTicketCommands::ESCALATE) {
            abort_unless(AgentToolCatalogue::eligible($definition, $caller->kind), 403);

            return response()->json(AgentExternalTicketCommands::dispatch($request, $args, $correlation))
                ->header('Cache-Control', 'no-store');
        }
        if (AgentTimebankCommands::isWrite($tool)) {
            return response()->json(AgentTimebankCommands::apply($request, $tool, $args, $correlation, $data['task_reference'] ?? null))
                ->header('Cache-Control', 'no-store');
        }
        if ($definition['pack'] === AgentClientTimeUsage::PACKAGE && ($definition['write'] ?? false)) {
            return response()->json(AgentClientTimeUsage::execute($request, $tool, $args, $correlation, $data['task_reference'] ?? null))
                ->header('Cache-Control', 'no-store');
        }
        if ($tool === AgentQuickTimebankTools::REGISTER) {
            return response()->json(AgentQuickTimebankTools::execute($request, $args, $correlation, $data['task_reference'] ?? null))
                ->header('Cache-Control', 'no-store');
        }
        if (AgentContacts::handlesWrite($tool)) {
            return response()->json(AgentContacts::dispatch($request, $tool, $args, $correlation, $data['task_reference'] ?? null))
                ->header('Cache-Control', 'no-store');
        }
        if (isset(AgentTicketTimeTools::commands()[$tool])) {
            return response()->json(AgentTicketTimeTools::dispatch($request, $tool, $args, $correlation, $data['task_reference'] ?? null))
                ->header('Cache-Control', 'no-store');
        }
        if ($definition['pack'] === AgentTicketTimeMaintenance::PACKAGE) {
            return response()->json(AgentTicketTimeMaintenance::dispatch($request, $tool, $args, $correlation, $data['task_reference'] ?? null))
                ->header('Cache-Control', 'no-store');
        }
        if ($definition['pack'] === AgentTicketPlannedLineTools::PACKAGE) {
            return response()->json(AgentTicketPlannedLineTools::dispatch($request, $tool, $args, $correlation, $data['task_reference'] ?? null))
                ->header('Cache-Control', 'no-store');
        }
        if ($definition['pack'] === AgentContractDrafts::PACKAGE && ($definition['write'] ?? false)) {
            return response()->json(AgentContractDrafts::execute($request, $tool, $args, $correlation, $data['task_reference'] ?? null))
                ->header('Cache-Control', 'no-store');
        }
        if ($definition['pack'] === AgentClientProfileTools::PACKAGE && ($definition['write'] ?? false)) {
            return response()->json(AgentClientProfileTools::execute($request, $tool, $args, $correlation, $data['task_reference'] ?? null))
                ->header('Cache-Control', 'no-store');
        }
        if (in_array($tool, [AgentTaskTemplates::APPLY, AgentTaskTemplates::RUN_SCHEDULE], true)) {
            return response()->json(AgentTaskTemplates::dispatch($tool, $request, $args, $correlation, $data['task_reference'] ?? null))
                ->header('Cache-Control', 'no-store');
        }
        $execute = function () use ($request, $tool, $definition, $args, $data, $correlation): array {
            $principal = app(AgentAccessIdentity::class)->require($request, true);
            abort_unless(AgentToolCatalogue::eligible($definition, $principal->kind) && $this->permitted($request, $principal, $definition['permission']), 403);
            $client = isset($args['client_id']) ? (int) $args['client_id'] : null;
            $field = AgentGrantObject::field($definition);
            $object = $field !== null && isset($args[$field]) ? (int) $args[$field] : null;
            if (($definition['scope'] ?? 'customer') === 'organization') {
                abort_unless($client === null && AgentAccessIdentity::allowsOrganizationTool($principal, $tool), 403);
            } elseif (! in_array($tool, ['nexum.clients.list', 'nexum.leads.list'], true)) {
                abort_unless($client !== null && AgentAccessIdentity::allows($principal, $tool, $client, $object), 403);
            }
            $ticketId = isset($args['ticket_id']) ? (int) $args['ticket_id'] : null;
            $result = match ($tool) {
                AgentExternalTicketCommands::DESTINATION => AgentExternalTicketCommands::readDestination($principal, $args),
                AgentExternalTicketCommands::RECEIPT => AgentExternalTicketCommands::readReceipt($request, $args),
                'nexum.tasks.create_context', 'nexum.tasks.form_options', 'nexum.tasks.guide' => AgentCustomerRecords::taskReferences($tool, $args),
                'nexum.tasks.capabilities' => $this->taskCapabilities($request, $principal, $client, (int) $args['task_id']),
                AgentTaskClassification::READ => AgentTaskClassification::read($args, $request),
                'nexum.tasks.children', 'nexum.tasks.dependencies', 'nexum.tasks.checklist',
                'nexum.tasks.status_options', 'nexum.tasks.assignee_options', 'nexum.tasks.context',
                'nexum.tasks.activities', 'nexum.tasks.time_entries' => AgentCustomerRecords::relatedTasks($tool, $args, $request->user(), $principal),
                'nexum.clients.list','nexum.leads.list' => $this->clients($principal, $args, $tool),
                'nexum.leads.get' => app(\App\Modules\Sales\Actions\SalesLeadWorkflow::class)->leadCandidateQuery()->findOrFail($client)->only(['id', 'name', 'client_number', 'lead_temperature', 'sales_category_id']),
                'nexum.clients.get' => Client::query()->select(['id', 'name', 'client_number'])->findOrFail($client)->only(['id', 'name', 'client_number']),
                'nexum.clients.notes' => $this->clientNotes($client),
                'nexum.tickets.list' => $this->tickets($client, $args),
                'nexum.tickets.get' => $this->ticketDetail($this->ticket($client, $ticketId)),
                'nexum.tickets.add_internal_note' => $this->note($principal, $request->user(), $this->ticket($client, $ticketId, true), $args, $correlation, $data['task_reference'] ?? null),
                'nexum.tickets.note_receipt' => $this->receipt($principal->id, $client, $args['idempotency_key'], $object),
                'nexum.mail.ticket_delivery_status' => $this->mailStatus($request, $this->ticket($client, $ticketId), (int) $args['communication_id']),
                'nexum.reports.ticket_status_counts' => $this->ticketReport($client, $args['from'], $args['through']),
                default => match (true) {
                    in_array($definition['pack'], [AgentTimebankCommands::PACKAGE, AgentTimebankCommands::REVERSAL_PACKAGE], true) => AgentTimebankCommands::read($request, $principal, $tool, $args),
                    $definition['pack'] === AgentContractDrafts::PACKAGE => AgentContractDrafts::read($request, $principal, $tool, $args),
                    $definition['pack'] === AgentClientProfileTools::PACKAGE => AgentClientProfileTools::read($request, $principal, $tool, $args),
                    $definition['pack'] === AgentPublicDiscovery::PACKAGE => AgentPublicDiscovery::read($request, $principal, $tool, $args),
                    $definition['pack'] === 'intake_records' => AgentIntakeRecords::read($tool, $args, $request),
                    $definition['pack'] === 'ticket_catalog_reads' => AgentTicketCatalog::read($tool, $args, $request, $principal),
                    $definition['pack'] === 'ticket_history' => AgentTicketHistory::read($tool, $args, $request, $principal),
                    $definition['pack'] === 'commercial_catalog' => AgentCommercialCatalog::read($tool, $args, $request, $principal),
                    $definition['pack'] === AgentClientTimeUsage::PACKAGE => AgentClientTimeUsage::read($request, $principal, $tool, $args),
                    $definition['pack'] === AgentQuickTimebankTools::PACKAGE => AgentQuickTimebankTools::read($request, $principal, $tool, $args),
                    isset(AgentContacts::reads()[$tool]) => AgentContacts::read($request, $principal, $tool, $args),
                    isset(AgentAssetRecords::definitions()[$tool]) => AgentAssetRecords::read($tool, $args, $request->user()),
                    isset(AgentManualAssets::reads()[$tool]) => AgentManualAssets::read($tool, $args, $request),
                    isset(AgentLicenceRecords::definitions()[$tool]) => AgentLicenceRecords::read($tool, $args),
                    $tool === AgentSalesQuotePdf::TOOL => AgentSalesQuotePdf::read($args, $request, $principal),
                    isset(AgentSalesQuotes::reads()[$tool]) => AgentSalesQuotes::read($tool, $args),
                    isset(AgentSalesOpportunityTools::reads()[$tool]) => AgentSalesOpportunityTools::read($tool, $args, $request),
                    isset(AgentSalesQuoteDraftTools::reads()[$tool]) => AgentSalesQuoteDraftTools::read($tool, $args, $principal),
                    $tool === AgentSalesQuoteConversionPlans::READ => AgentSalesQuoteConversionPlans::read($args, $principal),
                    isset(AgentSalesLeadTools::reads()[$tool]) => AgentSalesLeadTools::read($tool, $args),
                    isset(AgentRiskTools::reads()[$tool]) => AgentRiskTools::read($tool, $args, $request, $principal),
                    isset(AgentCalendarTools::reads()[$tool]) => AgentCalendarTools::read($tool, $args, $request),
                    isset(AgentStoragePurchases::definitions()[$tool]) => AgentStoragePurchases::read($tool, $args, $request),
                    isset(AgentTaskTemplates::definitions()[$tool]) => AgentTaskTemplates::read($tool, $args, $request, $principal),
                    $definition['pack'] === AgentMarketingRecords::PACKAGE => AgentMarketingRecords::read($tool, $args, $request->user(), $principal),
                    $definition['pack'] === AgentRelationshipRecords::PACKAGE => AgentRelationshipRecords::read($tool, $args, $request->user(), $principal),
                    isset(AgentCommercialCommunication::reads()[$tool]) => AgentCommercialCommunication::read($tool, $args, $request),
                    isset(AgentCommercialRecords::definitions()[$tool]) => AgentCommercialRecords::read($tool, $args, $request),
                    $definition['pack'] === AgentClientTimeReports::PACKAGE => AgentClientTimeReports::read($tool, $args, $request),
                    isset(AgentCustomerReportDiscovery::definitions()[$tool]) => AgentCustomerReportDiscovery::read($tool, $args, $request->user()),
                    isset(AgentBusinessCommands::definitions()[$tool]) => AgentBusinessCommands::execute($request, $principal, $tool, $args, $correlation, $data['task_reference'] ?? null),
                    isset(AgentTicketRecords::definitions()[$tool]) => AgentTicketRecords::read($tool, $this->ticket($client, $ticketId), $args, $request),
                    $tool === AgentTicketCosts::PICK_PREVIEW => AgentTicketCosts::read($args, $request),
                    isset(AgentTicketWorkflowRecords::definitions()[$tool]) => AgentTicketWorkflowRecords::read($tool, $this->ticket($client, $ticketId), $args),
                    isset(AgentTicketDocumentation::reads()[$tool]) => AgentTicketDocumentation::read($tool, $this->ticket($client, $ticketId), $args),
                    isset(AgentTicketLinkedRecords::definitions()[$tool]) => AgentTicketLinkedRecords::read($tool, $this->ticket($client, $ticketId), $args, $request, $principal),
                    isset(AgentEconomyOrders::reads()[$tool]) => AgentEconomyOrders::read($tool, $args, $request),
                    isset(AgentKnowledgeArticles::reads()[$tool]) => AgentKnowledgeArticles::read($tool, $args, $request, $principal),
                    isset(AgentDocumentationRecords::reads()[$tool]) => AgentDocumentationRecords::read($tool, $args, $request, $principal),
                    isset(AgentSignalRecords::definitions()[$tool]) => AgentSignalRecords::read($tool, $args, $request, $principal),
                    isset(AgentTicketMailbox::definitions()[$tool]) => AgentTicketMailbox::read($tool, $this->ticket($client, $ticketId), $args, $request),
                    isset(AgentTicketRelationshipRecords::definitions()[$tool]) => AgentTicketRelationshipRecords::read($tool, $this->ticket($client, $ticketId), $args, $request),
                    default => AgentCustomerRecords::read($tool, $args, $request->user()),
                },
            };
            DB::afterCommit(fn () => Log::info('agent_access.tool', ['principal' => $principal->id, 'user_id' => $principal->user_id,
                'organization' => $principal->organization_id, 'environment' => $principal->environment, 'tool' => $tool,
                'scope' => $definition['scope'] ?? 'customer', 'client_id' => $client,
                'ticket_id' => $ticketId, 'correlation_id' => $correlation, 'task_reference' => $data['task_reference'] ?? null, 'result' => 'success']));

            return $result;
        };

        // Native time registration takes the Economy lock before locking its Task.
        $result = $tool === AgentBusinessCommands::REGISTER_TASK_TIME
            ? app(EconomyMutex::class)->run($execute, advance: false)
            : DB::transaction($execute);

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    private function clientNotes(int $id): array
    {
        $client = Client::query()->findOrFail($id);

        return $client->only(['id', 'notes']) + ['revision' => \App\Modules\Clients\Support\ClientRevision::of($client)];
    }

    private function permittedTool(Request $request, stdClass $principal, string $tool, array $definition): bool
    {
        if (AgentNativeReportDiscoveryPolicy::tool($tool)) {
            return true;
        }
        $permission = $definition['permission'] ?? null;

        return is_string($permission) && $permission !== '' && $this->permitted($request, $principal, $permission);
    }

    private function permitted(Request $request, stdClass $principal, string $permission): bool
    {
        if ($principal->kind === 'agent') {
            return collect(explode('|', $permission))->contains(fn (string $right) => $request->user()->checkPermissionTo($right, 'web'));
        }

        return app(DomainApiAuthorization::class)->permits($request, $permission);
    }

    private function taskCapabilities(Request $request, stdClass $principal, int $client, int $taskId): array
    {
        $task = \App\Modules\Task\Models\Task::query()->where('client_id', $client)->findOrFail($taskId);
        app(\App\Modules\Task\Services\TaskApiScope::class)->assert($task, $request->user());
        $granted = AgentAccessIdentity::grants($principal)->where('client_id', $client)
            ->whereIn('object_id', [0, $taskId])->get(['tool', 'object_id'])->groupBy('tool');
        $tools = [];
        foreach (AgentToolCatalogue::definitions() as $name => $definition) {
            if (! str_starts_with($name, 'nexum.tasks.') || ! isset($granted[$name])) {
                continue;
            }
            if (AgentGrantObject::field($definition) === null && ! $granted[$name]->contains(fn ($grant) => (int) $grant->object_id === 0)) {
                continue;
            }
            if ($this->permitted($request, $principal, $definition['permission'])) {
                $tools[] = $name;
            }
        }
        sort($tools, SORT_STRING);

        return ['client_id' => $client, 'task_id' => $taskId, 'tools' => $tools, 'runtime_checks_required' => true];
    }

    private function ticket(int $client, int $id, bool $lock = false): Ticket
    {
        $query = Ticket::query()->where('client_id', $client);
        $ticket = ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
        app(TicketMutationScopeGuard::class)->assert($ticket);

        return $ticket;
    }

    private function clients(stdClass $principal, array $args, string $tool): array
    {
        $grantedCustomers = AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('object_id', 0)->select('client_id');
        $query = $tool === 'nexum.leads.list' ? app(\App\Modules\Sales\Actions\SalesLeadWorkflow::class)->leadCandidateQuery() : Client::query();
        $query->select(['id', 'name', 'client_number'])->whereIn('id', $grantedCustomers);

        return AgentRecordPage::read($query, ['name', 'client_number'], $args, static fn (Client $client): array => $client->only(['id', 'name', 'client_number']));
    }

    private function ticketDetail(Ticket $ticket): array
    {
        $summary = $this->summary($ticket) + $ticket->only(['ticket_type_id']);
        if (array_key_exists('transfer_message_cutoff', $ticket->metadata ?? [])) {
            return $summary + ['sla' => ['available' => false, 'reason' => 'customer_transfer']];
        }

        return $summary + ['sla' => ['available' => true] + $ticket->only([
            'first_response_due_at', 'first_responded_at', 'resolve_due_at', 'resolved_at',
        ])];
    }

    private function summary(Ticket $ticket): array
    {
        return $ticket->only(['id', 'ticket_key', 'client_id', 'subject', 'status_id', 'priority_id', 'updated_at']) + ['revision' => AgentTicketCommands::revision($ticket)];
    }

    private function mailStatus(Request $request, Ticket $ticket, int $communication): array
    {
        AgentTicketRecords::assertMailOwnership($ticket);
        $resource = app(TicketEmailDraftApiController::class)->show($request, $ticket, $communication, app(MailboxAccess::class));

        return collect($resource->resolve($request))->only(['id', 'public_id', 'state', 'accepted_at', 'reconciled_at'])->all();
    }

    private function ticketReport(int $client, string $from, string $through): array
    {
        $start = \Illuminate\Support\Carbon::createFromFormat('!Y-m-d', $from);
        $end = \Illuminate\Support\Carbon::createFromFormat('!Y-m-d', $through);
        abort_if($start->gt($end) || $start->diffInDays($end) > 366, 422);
        $counts = Ticket::query()->where('client_id', $client)->whereHas('workContext', fn ($q) => $q->where('client_id', $client)->where('type', 'client'))
            ->where('created_at', '>=', $start)->where('created_at', '<', $end->addDay())
            ->selectRaw('status_id, count(*) as total')->groupBy('status_id')->orderBy('status_id')->get();

        return ['client_id' => $client, 'from' => $from, 'through' => $through, 'counts' => $counts->map(fn (Ticket $row): array => ['status_id' => $row->status_id, 'count' => (int) $row->total])->all()];
    }

    private function tickets(int $client, array $args): array
    {
        $query = Ticket::query()->where('client_id', $client)->whereHas('workContext', fn ($q) => $q->where('client_id', $client)->where('type', 'client'));
        if (isset($args['status_id'])) {
            $query->where('status_id', $args['status_id']);
        }

        return AgentRecordPage::read($query, ['subject', 'ticket_key'], $args, function (Ticket $ticket): array {
            app(TicketMutationScopeGuard::class)->assertReadable($ticket);

            return $this->summary($ticket);
        });
    }

    private function receipt(string $principal, int $client, string $key, ?int $scope): array
    {
        $record = DB::table('mcp_operation_receipts')->where('principal_id', $principal)
            ->where('tool', 'nexum.tickets.add_internal_note')->where('client_id', $client)->where('idempotency_key', strtolower($key))
            ->when($scope !== null, fn ($query) => $query->where('scope_object_id', $scope))->first();

        return $record ? json_decode($record->result, true, flags: JSON_THROW_ON_ERROR) : ['status' => 'not_found'];
    }

    private function note(stdClass $principal, User $actor, Ticket $ticket, array $args, string $correlation, ?string $task): array
    {
        $key = strtolower($args['idempotency_key']);
        $fingerprint = hash('sha256', json_encode([$ticket->client_id, $ticket->id, $args['body']], JSON_THROW_ON_ERROR));
        $original = DB::table('mcp_operation_receipts')->where('principal_id', $principal->id)
            ->where('tool', 'nexum.tickets.add_internal_note')->where('idempotency_key', strtolower($key))->first();
        if ($original) {
            abort_unless(hash_equals($original->fingerprint, $fingerprint), 409);

            return json_decode($original->result, true, flags: JSON_THROW_ON_ERROR);
        }
        try {
            $stored = app(StoreIdempotentTicketInternalNote::class)->handle($ticket, ['body' => $args['body'],
                'idempotency_key' => 'mcp:'.hash('sha256', $principal->id.':'.$key), 'suppress_notifications' => true], $actor);
        } catch (TicketMessageIdempotencyConflict) {
            abort(409);
        }
        $result = ['status' => 'committed', 'receipt_id' => (string) Str::uuid(), 'ticket_id' => $ticket->id,
            'note_id' => $stored['message']->id, 'client_id' => $ticket->client_id, 'correlation_id' => $correlation];
        DB::table('mcp_operation_receipts')->insert(['id' => $result['receipt_id'], 'principal_id' => $principal->id,
            'tool' => 'nexum.tickets.add_internal_note', 'idempotency_key' => $key, 'fingerprint' => $fingerprint, 'client_id' => $ticket->client_id,
            'result' => json_encode($result, JSON_THROW_ON_ERROR), 'correlation_id' => $correlation, 'task_reference' => $task, 'scope_object_id' => $ticket->id,
            'created_at' => now(), 'updated_at' => now()]);

        return $result;
    }
}
