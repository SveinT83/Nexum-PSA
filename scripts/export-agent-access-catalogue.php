<?php

declare(strict_types=1);

use App\Modules\Integration\Support\AgentManagementTools;
use App\Modules\Integration\Support\AgentCommercialRecords;
use App\Modules\Integration\Support\AgentSalesLeadTools;
use App\Modules\Integration\Support\AgentSalesOpportunityTools;
use App\Modules\Integration\Support\AgentToolCatalogue;
use App\Modules\Integration\Support\AgentTicketRelationshipRecords;
use App\Modules\Integration\Support\AgentTicketMailbox;
use App\Modules\Integration\Support\AgentExternalTicketCommands;
use App\Modules\Integration\Support\AgentTimebankCommands;
use App\Modules\Integration\Support\AgentWorkflowCommands;

require dirname(__DIR__).'/vendor/autoload.php';

$tools = [];
$routes = AgentTicketRelationshipRecords::nativeOperations() + AgentWorkflowCommands::nativeOperations() + AgentCommercialRecords::nativeOperations()
    + AgentSalesLeadTools::nativeOperations() + AgentSalesOpportunityTools::nativeOperations()
    + AgentTicketMailbox::nativeOperations() + AgentExternalTicketCommands::nativeOperations()
    + AgentTimebankCommands::nativeOperations();
foreach (AgentToolCatalogue::definitions() as $name => $definition) {
    $tools[$name] = AgentToolCatalogue::contract($name, $definition) + [
        'package' => $definition['pack'], 'domainPermission' => $definition['permission'],
    ];
    if (isset($routes[$name])) {
        $tools[$name]['nativeOperation'] = $routes[$name];
    }
    if (isset($definition['principal_kinds']) && $definition['principal_kinds'] !== ['employee', 'agent']) {
        $tools[$name]['principalKinds'] = $definition['principal_kinds'];
    }
}
foreach (AgentManagementTools::definitions() as $name => [$description, $fields]) {
    $tools[$name] = AgentManagementTools::contract($name, $description, $fields) + [
        'package' => 'access',
        'domainPermission' => match ($name) {
            'nexum.access.request', 'nexum.access.request_deactivation' => 'integration.mcp.request',
            'nexum.access.approve' => 'integration.mcp.approve',
            'nexum.access.apply', 'nexum.access.assignments', 'nexum.access.identities' => 'integration.mcp.provision',
            default => 'Bound identity with request-level visibility checks',
        },
    ];
}
ksort($tools);
echo json_encode(array_values($tools), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
