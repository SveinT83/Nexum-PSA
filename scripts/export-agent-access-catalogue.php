<?php

declare(strict_types=1);

use App\Modules\Integration\Support\AgentManagementTools;
use App\Modules\Integration\Support\AgentCalendarTools;
use App\Modules\Integration\Support\AgentPublicDiscovery;
use App\Modules\Integration\Support\AgentIntakeRecords;
use App\Modules\Integration\Support\AgentTicketCatalog;
use App\Modules\Integration\Support\AgentTicketHistory;
use App\Modules\Integration\Support\AgentCommercialCatalog;
use App\Modules\Integration\Support\AgentNativeOrganizationTools;
use App\Modules\Integration\Support\AgentQuickTimebankTools;
use App\Modules\Integration\Support\AgentEconomyOrders;
use App\Modules\Integration\Support\AgentDocumentationRecords;
use App\Modules\Integration\Support\AgentKnowledgeArticles;
use App\Modules\Integration\Support\AgentKnowledgeBookStackStatus;
use App\Modules\Integration\Support\AgentCommercialCommunication;
use App\Modules\Integration\Support\AgentCommercialDeliveryReceipt;
use App\Modules\Integration\Support\AgentContractAttestationPreview;
use App\Modules\Integration\Support\AgentCommercialRecords;
use App\Modules\Integration\Support\AgentClientProfileTools;
use App\Modules\Integration\Support\AgentClientWorkspaceReads;
use App\Modules\Integration\Support\AgentClientTimeReports;
use App\Modules\Integration\Support\AgentCustomerReportDiscovery;
use App\Modules\Integration\Support\AgentClientTimeUsage;
use App\Modules\Integration\Support\AgentManualAssets;
use App\Modules\Integration\Support\AgentContractDrafts;
use App\Modules\Integration\Support\AgentContacts;
use App\Modules\Integration\Support\AgentTicketTimeTools;
use App\Modules\Integration\Support\AgentTicketTimeMaintenance;
use App\Modules\Integration\Support\AgentTicketPlannedLineTools;
use App\Modules\Integration\Support\AgentTicketCosts;
use App\Modules\Integration\Support\AgentRiskTools;
use App\Modules\Integration\Support\AgentSignalRecords;
use App\Modules\Integration\Support\AgentStoragePurchases;
use App\Modules\Integration\Support\AgentTaskTemplates;
use App\Modules\Integration\Support\AgentTaskScheduleCommands;
use App\Modules\Integration\Support\AgentTaskClassification;
use App\Modules\Integration\Support\AgentMarketingRecords;
use App\Modules\Integration\Support\AgentRelationshipRecords;
use App\Modules\Integration\Support\AgentSalesLeadTools;
use App\Modules\Integration\Support\AgentSalesOpportunityTools;
use App\Modules\Integration\Support\AgentSalesQuoteDraftTools;
use App\Modules\Integration\Support\AgentSalesQuoteConversionPlans;
use App\Modules\Integration\Support\AgentLicenceProviderTools;
use App\Modules\Integration\Support\AgentSalesQuotePdf;
use App\Modules\Integration\Support\AgentToolCatalogue;
use App\Modules\Integration\Support\AgentTicketDocumentation;
use App\Modules\Integration\Support\AgentTicketLinkedRecords;
use App\Modules\Integration\Support\AgentTicketRelationshipRecords;
use App\Modules\Integration\Support\AgentTicketMailbox;
use App\Modules\Integration\Support\AgentTicketReplyDraft;
use App\Modules\Integration\Support\AgentTicketReadState;
use App\Modules\Integration\Support\AgentTicketDetailUpdates;
use App\Modules\Integration\Support\AgentExternalTicketCommands;
use App\Modules\Integration\Support\AgentTimebankCommands;
use App\Modules\Integration\Support\AgentWorkflowCommands;

require dirname(__DIR__).'/vendor/autoload.php';

$tools = [];
$routes = [];
foreach ([AgentTicketRelationshipRecords::class, AgentWorkflowCommands::class, AgentCommercialRecords::class, AgentCommercialCommunication::class,
    AgentCommercialDeliveryReceipt::class, AgentContractAttestationPreview::class, AgentKnowledgeBookStackStatus::class,
    AgentSalesLeadTools::class, AgentSalesOpportunityTools::class, AgentSalesQuotePdf::class, AgentSalesQuoteDraftTools::class, AgentClientTimeReports::class, AgentManualAssets::class, AgentTicketMailbox::class,
    AgentCustomerReportDiscovery::class,
    AgentTicketReplyDraft::class, AgentTicketReadState::class, AgentTicketDetailUpdates::class,
    AgentSalesQuoteConversionPlans::class,
    AgentLicenceProviderTools::class,
    AgentExternalTicketCommands::class, AgentTimebankCommands::class, AgentRiskTools::class, AgentContractDrafts::class,
    AgentTicketDocumentation::class, AgentTicketLinkedRecords::class, AgentClientProfileTools::class, AgentEconomyOrders::class,
    AgentNativeOrganizationTools::class, AgentClientWorkspaceReads::class, AgentCommercialCatalog::class, AgentTicketHistory::class, AgentIntakeRecords::class, AgentTicketCatalog::class, AgentPublicDiscovery::class, AgentCalendarTools::class, AgentKnowledgeArticles::class, AgentStoragePurchases::class,
    AgentDocumentationRecords::class, AgentTaskTemplates::class, AgentTaskScheduleCommands::class, AgentSignalRecords::class, AgentClientTimeUsage::class,
    AgentMarketingRecords::class, AgentRelationshipRecords::class,
    AgentQuickTimebankTools::class, AgentContacts::class, AgentTicketTimeTools::class, AgentTicketCosts::class, AgentTaskClassification::class,
    AgentTicketTimeMaintenance::class, AgentTicketPlannedLineTools::class] as $group) {
    $declarations = $group::nativeOperations();
    if (array_intersect_key($routes, $declarations)) {
        throw new LogicException('Duplicate tool mapping in '.$group);
    }
    $routes += $declarations;
}
foreach (AgentToolCatalogue::definitions() as $name => $definition) {
    $tools[$name] = AgentToolCatalogue::contract($name, $definition) + [
        'package' => $definition['pack'], 'domainPermission' => $definition['permission'],
    ];
    if (isset($routes[$name])) {
        if ($routes[$name] === []) {
            throw new LogicException('Empty native operation declaration for '.$name);
        }
        $key = array_is_list($routes[$name]) ? 'nativeOperations' : 'nativeOperation';
        $tools[$name][$key] = $routes[$name];
        unset($routes[$name]);
    }
    if (isset($definition['principal_kinds']) && $definition['principal_kinds'] !== ['employee', 'agent']) {
        $tools[$name]['principalKinds'] = $definition['principal_kinds'];
    }
    if ($definition['additionalPermissions'] ?? []) {
        $tools[$name]['additionalDomainPermissions'] = $definition['additionalPermissions'];
    }
}
if ($routes) {
    throw new LogicException('Operations declared for unknown tools: '.implode(', ', array_keys($routes)));
}
foreach (AgentManagementTools::definitions() as $name => [$description, $fields]) {
    $tools[$name] = AgentManagementTools::contract($name, $description, $fields) + [
        'package' => 'access',
        'domainPermission' => match ($name) {
            'nexum.access.request', 'nexum.access.request_deactivation', AgentManagementTools::REQUEST_ORGANIZATION => 'integration.mcp.request',
            'nexum.access.approve' => 'integration.mcp.approve',
            'nexum.access.apply', 'nexum.access.assignments', 'nexum.access.identities', AgentManagementTools::ORGANIZATION_ASSIGNMENTS => 'integration.mcp.provision',
            default => 'Bound identity with request-level visibility checks',
        },
    ];
    if ($name === AgentManagementTools::REQUEST_ORGANIZATION) {
        $tools[$name]['scope'] = 'organization';
        $tools[$name]['nativeOperation'] = ['method' => 'POST', 'path' => '/api/v1/agent-access/organization-requests',
            'parity' => ['status' => 'partial', 'evidence' => 'AgentOrganizationAccessTest exercises organization requests through both entry points and verifies independent approval, activation and revocation. Full response equivalence has not been compared.']];
    }
}
ksort($tools);
echo json_encode(array_values($tools), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
