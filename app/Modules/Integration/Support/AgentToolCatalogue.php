<?php

namespace App\Modules\Integration\Support;

final class AgentToolCatalogue
{
    public static function eligible(array $definition, string $kind): bool
    {
        return in_array($kind, $definition['principal_kinds'] ?? ['employee', 'agent'], true);
    }

    /** @return array<string, array{permission: string, pack: string, description: string, fields: array<string,string>}> */
    public static function definitions(): array
    {
        return [
            'nexum.tasks.dependencies' => ['permission' => 'task.view', 'pack' => 'projects', 'description' => 'List dependencies of one customer task. Both tasks must be visible and granted for this operation. Use next_after to page by dependency ID.', 'fields' => ['client_id' => 'id', 'task_id' => 'id', 'after' => 'cursor?', 'limit' => 'limit?']],
            'nexum.tasks.children' => ['permission' => 'task.view', 'pack' => 'projects', 'description' => 'List visible and granted child tasks under one customer task. Use next_after to page by child task ID.', 'fields' => ['client_id' => 'id', 'task_id' => 'id', 'after' => 'cursor?', 'limit' => 'limit?']],
            'nexum.clients.notes' => ['permission' => 'client.view', 'pack' => 'customers', 'description' => 'Read one granted customer’s internal notes and their current PSA revision for a conditional update.', 'fields' => ['client_id' => 'id']],
            'nexum.leads.list' => ['permission' => 'sales.lead_manage', 'pack' => 'sales', 'description' => 'Find eligible leads using the native Sales lead criteria and the active listing grants for this identity. Search the name or customer number. Use next_after for the next page.', 'fields' => ['after' => 'cursor?', 'limit' => 'limit?', 'q' => 'query?', 'direction' => 'direction?']],
            'nexum.leads.get' => ['permission' => 'sales.lead_manage', 'pack' => 'sales', 'description' => 'Read the granted customer as an eligible lead, including the current sales category and lead temperature.', 'fields' => ['client_id' => 'id']],
            'nexum.clients.list' => ['permission' => 'client.view', 'pack' => 'customers', 'description' => 'Find customers where this identity has a current grant for this listing. Search literally in the customer name or number. Use next_after for the next page with the same filters and sort direction.', 'fields' => ['after' => 'cursor?', 'limit' => 'limit?', 'q' => 'query?', 'direction' => 'direction?']],
            'nexum.clients.get' => ['permission' => 'client.view', 'pack' => 'customers', 'description' => 'Read the named customer and customer number for one granted customer.', 'fields' => ['client_id' => 'id']],
            'nexum.tickets.list' => ['permission' => 'ticket.view', 'pack' => 'service', 'description' => 'Search by literal subject or ticket key within a granted customer. Optionally filter by status and order by ID. Keep filters and direction and use next_after as after for the next page.', 'fields' => ['client_id' => 'id', 'after' => 'cursor?', 'limit' => 'limit?', 'q' => 'query?', 'direction' => 'direction?', 'status_id' => 'id?']],
            'nexum.tickets.get' => ['permission' => 'ticket.view', 'pack' => 'service', 'description' => 'Read the subject, status, key and recorded SLA response and resolution dates for a granted ticket. Unset dates are null. After customer transfer the SLA section reports unavailable.', 'fields' => ['client_id' => 'id', 'ticket_id' => 'id']],
            'nexum.tickets.add_internal_note' => ['permission' => 'ticket.note_internal', 'pack' => 'service', 'description' => 'Add an internal automation note to the indicated ticket. No customer message or notification is sent. Use a UUID idempotency key and keep it for read-back.', 'fields' => ['client_id' => 'id', 'ticket_id' => 'id', 'body' => 'note', 'idempotency_key' => 'uuid']],
            'nexum.tickets.note_receipt' => ['permission' => 'ticket.note_internal', 'pack' => 'service', 'description' => 'Check whether this principal committed a note under this key. With an object-specific grant include the ticket ID in scope_id.', 'fields' => ['client_id' => 'id', 'idempotency_key' => 'uuid', 'scope_id' => 'id?']],
            'nexum.mail.ticket_delivery_status' => ['permission' => 'ticket.view', 'pack' => 'mail', 'principal_kinds' => ['employee'], 'description' => 'Read the persisted state, provider acceptance and Sent reconciliation of one accessible Ticket communication. Mailbox membership and private draft ownership are checked by Nexum Mail.', 'fields' => ['client_id' => 'id', 'ticket_id' => 'id', 'communication_id' => 'id']],
            'nexum.reports.ticket_status_counts' => ['permission' => 'ticket.view', 'pack' => 'management', 'description' => 'Count tickets by status in the specified creation-date range for one granted customer.', 'fields' => ['client_id' => 'id', 'from' => 'date', 'through' => 'date']],
        ] + AgentCustomerRecords::definitions() + AgentAssetRecords::definitions() + AgentManualAssets::reads() + AgentSalesQuotes::reads() + AgentSalesOpportunityTools::reads()
            + AgentSalesLeadTools::reads() + AgentRiskTools::reads() + AgentClientTimeReports::definitions() + AgentEconomyOrders::reads()
            + AgentCalendarTools::reads() + AgentStoragePurchases::definitions() + AgentTaskTemplates::definitions() + AgentSignalRecords::definitions()
            + AgentMarketingRecords::definitions() + AgentRelationshipRecords::definitions()
            + AgentTicketRecords::definitions() + AgentTicketMailbox::definitions() + AgentTicketReplyDraft::definitions()
            + AgentTicketWorkflowRecords::definitions() + AgentTicketRelationshipRecords::definitions()
            + AgentTicketTimeMaintenance::definitions() + AgentTicketPlannedLineTools::definitions()
            + AgentIntakeRecords::definitions() + AgentTicketCatalog::definitions() + AgentTicketHistory::definitions()
            + AgentCommercialCatalog::definitions() + AgentNativeOrganizationTools::definitions() + AgentClientWorkspaceReads::definitions()
            + AgentTicketDocumentation::reads() + AgentTicketLinkedRecords::definitions() + AgentKnowledgeArticles::reads() + AgentDocumentationRecords::reads()
            + AgentKnowledgeBookStackStatus::definitions()
            + AgentExternalTicketCommands::definitions() + AgentCommercialRecords::definitions() + AgentCommercialCommunication::reads()
            + AgentCommercialDeliveryReceipt::definitions() + AgentContractAttestationPreview::definitions() + AgentLicenceRecords::definitions()
            + AgentTimebankCommands::definitions() + AgentContractDrafts::definitions() + AgentClientProfileTools::definitions()
            + AgentPublicDiscovery::definitions() + AgentClientTimeUsage::definitions() + AgentQuickTimebankTools::definitions()
            + AgentContacts::reads() + AgentTicketCosts::reads() + AgentTaskClassification::definitions() + AgentSalesQuoteDraftTools::reads()
            + AgentCustomerReportDiscovery::definitions()
            + AgentSalesQuoteConversionPlans::reads() + AgentLicenceProviderTools::definitions()
            + AgentBusinessCommands::definitions();
    }

    /** @param array{permission: string, pack: string, description: string, fields: array<string,string>} $definition */
    public static function contract(string $name, array $definition): array
    {
        if ($definition['pack'] === AgentNativeOrganizationTools::PACKAGE) {
            return AgentNativeOrganizationTools::contract($name);
        }
        $properties = [];
        $required = [];
        foreach ($definition['fields'] as $field => $kind) {
            if (! str_ends_with($kind, '?')) {
                $required[] = $field;
            }
            $properties[$field] = match (rtrim($kind, '?')) {
                'id' => ['type' => 'integer', 'minimum' => 1],
                'nullable_id' => ['type' => ['integer', 'null'], 'minimum' => 1],
                'task_estimate' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 4294967295],
                'nullable_note' => ['type' => ['string', 'null'], 'maxLength' => 10000],
                'sales_nullable_note' => ['type' => ['string', 'null'], 'maxLength' => 4000],
                'sales_count' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 1000000],
                'sales_value' => ['type' => ['number', 'null'], 'minimum' => 0, 'maximum' => 999999999],
                'sales_probability' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 100],
                'quote_text' => ['type' => ['string', 'null'], 'maxLength' => 20000],
                'markdown' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 20000],
                'quote_line_slot' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                'quote_quantity' => ['type' => 'number', 'minimum' => 0.01, 'maximum' => 100000],
                'quote_amount' => ['type' => 'number', 'minimum' => 0, 'maximum' => 9999999],
                'quote_vat' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                'quote_discount_type' => ['type' => 'string', 'enum' => ['amount', 'percent']],
                'quote_conversion_status' => ['type' => 'string', 'enum' => AgentSalesQuoteConversionPlans::STATUSES],
                'licence_issue_quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100000],
                'licence_quantity' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000],
                'licence_provider_status' => ['type' => 'string', 'enum' => ['activate', 'suspend']],
                'quote_cadence' => ['type' => 'string', 'enum' => array_keys(\App\Modules\Sales\Support\SalesQuotePresentation::CADENCES)],
                'sales_local_activity_type' => ['type' => 'string', 'enum' => AgentSalesOpportunityTools::LOCAL_ACTIVITY_TYPES],
                'contract_communication_kind' => ['type' => 'string', 'enum' => AgentCommercialCommunication::KINDS],
                'legacy_document_type' => ['type' => 'string', 'enum' => AgentContractAttestationPreview::DOCUMENT_TYPES],
                'lead_type' => ['type' => 'string', 'enum' => array_keys(\App\Modules\Sales\Actions\EnsureSalesDefaults::TYPES)],
                'lead_temperature' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5],
                'lead_estimate' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000000],
                'nullable_website' => ['type' => ['string', 'null'], 'format' => 'uri', 'pattern' => '^https?://', 'maxLength' => 255],
                'nullable_billing_email' => ['type' => ['string', 'null'], 'format' => 'email', 'maxLength' => 255],
                'public_form_slug' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{1,120}$'],
                'contact_phone' => ['type' => ['string', 'null'], 'maxLength' => 100],
                'contact_language' => ['type' => ['string', 'null'], 'maxLength' => 10],
                'contact_lookup' => ['type' => 'string', 'enum' => ['clients', 'sites', 'titles']],
                'contact_status' => ['type' => 'string', 'enum' => array_keys(\App\Modules\Contact\Support\ContactSettings::STATUS_OPTIONS)],
                'contact_type' => ['type' => 'string', 'enum' => array_keys(\App\Modules\Contact\Support\ContactSettings::CONTACT_TYPE_OPTIONS)],
                'contact_relation' => ['type' => 'string', 'enum' => array_keys(\App\Modules\Contact\Support\ContactSettings::RELATION_OPTIONS)],
                'client_time_note' => ['type' => ['string', 'null'], 'maxLength' => 2000],
                'ticket_rate_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                'ticket_invoice_text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000],
                'nullable_ticket_invoice_text' => ['type' => ['string', 'null'], 'maxLength' => 2000],
                'nullable_ticket_rate_key' => ['type' => ['string', 'null'], 'maxLength' => 100],
                'ticket_time_delete_preview' => ['type' => 'string', 'maxLength' => 8192],
                'ticket_time_delete_key' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_.:-]{8,100}$'],
                'ticket_cost_quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100000],
                'ticket_cost_amount' => ['type' => 'number', 'minimum' => 0, 'maximum' => 9999999999.99],
                'ticket_cost_currency' => ['type' => 'string', 'pattern' => '^[A-Za-z]{3}$'],
                'ticket_mail_reply_mode' => ['type' => 'string', 'enum' => AgentTicketReplyDraft::MODES],
                'client_time_rate' => ['type' => 'string', 'maxLength' => 50,
                    'pattern' => '^(?:(?:contract|global):[1-9][0-9]{0,17}|contract-fallback:[1-9][0-9]{0,17}:[1-9][0-9]{0,17})$'],
                'stakeholder_note' => ['type' => ['string', 'null'], 'maxLength' => 1000],
                'risk_initial_status' => ['type' => 'string', 'enum' => array_keys(\App\Modules\Risk\Support\RiskSettings::ASSESSMENT_STATUS_OPTIONS)],
                'risk_assessment_filter' => ['type' => 'string', 'enum' => [...array_keys(\App\Modules\Risk\Support\RiskSettings::ASSESSMENT_STATUS_OPTIONS), 'approved']],
                'risk_item_status' => ['type' => 'string', 'enum' => array_keys(\App\Modules\Risk\Support\RiskSettings::ITEM_STATUS_OPTIONS)],
                'risk_score' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5],
                'risk_nullable_score' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 5],
                'nullable_location' => ['type' => ['string', 'null'], 'maxLength' => 255],
                'calendar_instant' => ['type' => 'string', 'format' => 'date-time'],
                'calendar_timezone' => ['type' => 'string', 'maxLength' => 64],
                'calendar_status' => ['type' => 'string', 'enum' => AgentCalendarTools::STATUSES],
                'calendar_transparency' => ['type' => 'string', 'enum' => AgentCalendarTools::TRANSPARENCIES],
                'calendar_visibility' => ['type' => 'string', 'enum' => AgentCalendarTools::VISIBILITIES],
                'task_schedule_interval' => ['type' => 'string', 'enum' => AgentTaskScheduleCommands::INTERVALS],
                'task_schedule_offset' => ['type' => ['integer', 'null'], 'minimum' => -525600, 'maximum' => 525600],
                'storage_purchase_status' => ['type' => 'string', 'enum' => \App\Modules\Storage\Models\PurchaseOrder::statuses()],
                'nullable_quote_title' => ['type' => ['string', 'null'], 'maxLength' => 255],
                'nullable_boolean' => ['type' => ['boolean', 'null']],
                'nullable_date' => ['type' => ['string', 'null'], 'format' => 'date'],
                'time_report_format' => ['type' => 'string', 'enum' => ['xlsx', 'pdf']],
                'timebank_history_source' => ['type' => 'string', 'enum' => ['quick', 'ticket', 'adjustment', 'reversal']],
                'timebank_adjustment_mode' => ['type' => 'string', 'enum' => ['restore', 'zero', 'custom']],
                'timebank_minutes' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 52560000],
                'preview_proof' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 20000, 'pattern' => '^[A-Za-z0-9+/]+={0,2}$'],
                'task_form_catalog' => ['type' => 'string', 'enum' => AgentCustomerRecords::TASK_FORM_CATALOGS],
                'boolean' => ['type' => 'boolean'],
                'cursor' => ['type' => 'integer', 'minimum' => 0],
                'query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 180],
                'direction' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'note' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 10000],
                'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 180],
                'site_text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'locality' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                'postcode' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 20],
                'minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440],
                'uuid' => ['type' => 'string', 'format' => 'uuid'],
                'date' => ['type' => 'string', 'format' => 'date'],
                'revision' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$'],
                'transition' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                'reason' => ['type' => 'string', 'maxLength' => 2000],
                'short_reason' => ['type' => 'string', 'maxLength' => 1000],
                'sales_note' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000],
                'reopen_status' => ['type' => 'string', 'enum' => \App\Modules\Sales\Actions\ReopenSalesOpportunity::REOPEN_STATUSES],
                'outcome' => ['type' => 'string', 'enum' => ['completed', 'customer_declined', 'cancelled', 'no_sale']],
                default => AgentContractDrafts::argumentSchemas()[rtrim($kind, '?')],
            };
        }
        $write = $name === 'nexum.tickets.add_internal_note' || ($definition['write'] ?? false);

        $scope = $definition['scope'] ?? 'customer';

        return ['name' => $name, 'scope' => $scope, ...(($definition['nativeAuthorization'] ?? false) ? ['nativeAuthorization' => true] : []),
            'description' => $definition['description'].' Requires '.$definition['permission'].' and an explicit '.$scope.' grant.',
            'inputSchema' => ['type' => 'object', 'properties' => $properties ?: new \stdClass, 'required' => $required, 'additionalProperties' => false],
            'annotations' => ['readOnlyHint' => ! $write, 'destructiveHint' => ($definition['destructive'] ?? false) || in_array($name, ['nexum.tickets.assign', 'nexum.tickets.close', 'nexum.tickets.transition', 'nexum.opportunities.mark_lost', 'nexum.quotes.delete_line', 'nexum.leads.classify', AgentTimebankCommands::APPLY], true),
                'idempotentHint' => $definition['idempotent'] ?? true,
                'openWorldHint' => ($definition['openWorld'] ?? false) || in_array($name, ['nexum.tickets.assign', 'nexum.tickets.reply', AgentExternalTicketCommands::ESCALATE], true)]];
    }
}
