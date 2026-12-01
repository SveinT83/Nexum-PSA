<?php

declare(strict_types=1);

use App\Modules\Integration\Support\AgentManagementTools;
use App\Modules\Integration\Support\AgentToolCatalogue;

require dirname(__DIR__).'/vendor/autoload.php';

$tools = [];
foreach (AgentToolCatalogue::definitions() as $name => $definition) {
    $tools[$name] = AgentToolCatalogue::contract($name, $definition) + [
        'package' => $definition['pack'], 'domainPermission' => $definition['permission'],
    ];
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
