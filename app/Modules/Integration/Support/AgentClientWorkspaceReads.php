<?php

namespace App\Modules\Integration\Support;

use App\Modules\Clients\Controllers\Api\V1\ClientRelatedController;
use App\Modules\Clients\Controllers\Api\V1\ClientWorkspaceController;
use Illuminate\Support\Arr;

final class AgentClientWorkspaceReads
{
    public const PACKAGE = 'native_client_workspace';

    private const WORKSPACE = 'nexum.clients.workspace';

    private const SECTIONS = [
        'contacts' => ['id', 'display_name', 'organization_name', 'job_title', 'status'],
        'tickets' => ['id', 'ticket_key', 'subject', 'status_id', 'priority_id', 'owner_id', 'updated_at'],
        'tasks' => ['id', 'title', 'status_id', 'assigned_to', 'completed_at', 'owner_type', 'owner_id'],
        'contracts' => ['id', 'name', 'approval_status', 'start_date', 'end_date'],
        'signals' => ['id', 'signal_type', 'severity', 'status', 'summary', 'occurred_at'],
        'risk' => ['id', 'name', 'title', 'status', 'updated_at'],
    ];

    public static function operations(): array
    {
        $base = ['method' => 'GET', 'nativeAbilities' => ['clients.read'], 'permission' => 'client.view', 'principalKinds' => ['employee']];
        $params = [['in' => 'path', 'name' => 'client', 'required' => true]];
        $ops = [self::WORKSPACE => $base + ['routeName' => 'api.v1.clients.workspace', 'path' => '/api/v1/clients/{client}/workspace',
            'action' => ClientWorkspaceController::class.'@workspace', 'parameters' => $params]];
        foreach (self::SECTIONS as $section => $fields) {
            [$ability, $permission] = ClientRelatedController::SECTIONS[$section];
            $ops['nexum.clients.related_'.$section] = array_replace($base, ['routeName' => 'api.v1.clients.related.index',
                'section' => $section, 'path' => '/api/v1/clients/{client}/related/{section}', 'action' => ClientRelatedController::class.'@index',
                'nativeAbilities' => ['clients.read', $ability], 'additionalPermissions' => [$permission], 'parameters' => [
                    ...$params, ['in' => 'path', 'name' => 'section', 'required' => true], ['in' => 'query', 'name' => 'page', 'required' => false],
                    ['in' => 'query', 'name' => 'per_page', 'required' => false]]]);
        }

        return $ops;
    }

    public static function definitions(): array
    {
        $out = [];
        foreach (self::operations() as $name => $op) {
            $out[$name] = ['pack' => self::PACKAGE, 'permission' => $op['permission'], 'principal_kinds' => $op['principalKinds'],
                'nativeAuthorization' => true, 'fields' => ['client_id' => 'id'] + (isset($op['section']) ? ['page' => 'id?', 'per_page' => 'limit?'] : []),
                'description' => isset($op['section']) ? 'List '.$op['section'].' for the granted customer with the original domain access and pagination.'
                    : 'Read the current customer profile and the workspace links available to this caller.'];
        }

        return $out;
    }

    public static function nativeOperations(): array
    {
        return array_map(static fn ($op) => ['method' => 'GET', 'path' => $op['path'], 'parity' => ['status' => 'partial',
            'evidence' => 'Uses the original Client workspace or related-record handler with the same user token and a per-customer grant. Returns selected record and pagination fields.']], self::operations());
    }

    public static function project(array $operation, array $body): array
    {
        if (isset($operation['section'])) {
            $fields = self::SECTIONS[$operation['section']];
            return ['data' => array_map(static fn ($record) => Arr::only($record, $fields), $body['data']),
                'meta' => Arr::only($body, ['current_page', 'per_page', 'total', 'last_page'])];
        }

        return ['data' => ['client' => Arr::only($body['data']['client'], ['id', 'name', 'client_number', 'org_no', 'active',
            'website', 'billing_email', 'client_format_id', 'revision']), 'links' => Arr::only($body['data']['links'],
                ['sites', 'contacts', 'assets', 'tickets', 'tasks', 'contracts', 'timebank', 'task_templates', 'signals', 'risk'])]];
    }
}
