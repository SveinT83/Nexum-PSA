<?php

namespace App\Modules\Integration\Support;

use App\Modules\Integration\Controllers\Api\V1\AgentAccessRequestController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use stdClass;
use Symfony\Component\HttpFoundation\InputBag;

final class AgentManagementTools
{
    public static function definitions(): array
    {
        $uuid = ['type' => 'string', 'format' => 'uuid'];

        return [
            'nexum.access.packages' => ['Read available role packages and their tool permissions.', []],
            'nexum.access.request' => ['Request a grant or revocation on one customer. Specify tool_name to select an individual tool. Add object_id to restrict it to one supported record. A write includes its receipt. Reuse the same request UUID on retry.',
                ['request_id' => $uuid, 'target_id' => $uuid, 'package' => ['type' => 'string', 'maxLength' => 48], 'client_id' => ['type' => 'integer', 'minimum' => 1],
                    'operation' => ['type' => 'string', 'enum' => ['grant', 'revoke']], 'tool_name' => ['type' => 'string', 'maxLength' => 120], 'object_id' => ['type' => 'integer', 'minimum' => 1]]],
            'nexum.access.status' => ['Read an access request, its immutable tool snapshot and assignment receipt.', ['request_id' => $uuid]],
            'nexum.access.request_deactivation' => ['Request deactivation of a registered agent MCP identity in this organization and environment. The independent approver and provisioning service must approve and apply the request. Read status using the request UUID. Requires integration.mcp.request.', ['request_id' => $uuid, 'target_id' => $uuid]],
            'nexum.access.approve' => ['Approve the recorded target, customer and package as an independent authorized approver.', ['request_id' => $uuid]],
            'nexum.access.apply' => ['Execute an already approved assignment or revocation as the provisioning service.', ['request_id' => $uuid]],
            'nexum.access.identities' => ['List identity metadata within the provisioning service’s organization and environment. Page by UUID using after. Requires integration.mcp.provision.', ['after' => ['type' => 'string', 'format' => 'uuid']]],
            'nexum.access.assignments' => ['List current customer and tool grants for one identity in the provisioning service’s organization and environment. Page by grant ID using after. Requires integration.mcp.provision.', ['target_id' => $uuid, 'after' => ['type' => 'integer', 'minimum' => 0]]],
        ];
    }

    public static function contracts(Request $request, stdClass $principal): array
    {
        $result = [];
        foreach (self::definitions() as $name => [$description,$fields]) {
            $allowed = match ($name) {
                'nexum.access.request','nexum.access.request_deactivation' => in_array($principal->kind, ['employee', 'agent'], true) && $request->user()->checkPermissionTo('integration.mcp.request', 'web'),
                'nexum.access.approve' => $principal->kind === 'approver' && $request->user()->checkPermissionTo('integration.mcp.approve', 'web'),
                'nexum.access.apply','nexum.access.identities','nexum.access.assignments' => $principal->kind === 'provisioner' && $request->user()->checkPermissionTo('integration.mcp.provision', 'web'),
                default => true,
            };
            if ($allowed) {
                $result[$name] = self::contract($name, $description, $fields);
            }
        }

        return $result;
    }

    public static function contract(string $name, string $description, array $fields): array
    {
        return ['name' => $name, 'description' => $description, 'inputSchema' => ['type' => 'object', 'properties' => (object) $fields,
            'required' => array_values(array_diff(array_keys($fields), ['after', 'tool_name', 'object_id'])), 'additionalProperties' => false], 'annotations' => ['readOnlyHint' => in_array($name, ['nexum.access.packages', 'nexum.access.status', 'nexum.access.identities', 'nexum.access.assignments'], true),
                'destructiveHint' => $name === 'nexum.access.apply', 'idempotentHint' => true, 'openWorldHint' => false]];
    }

    public static function execute(Request $request, string $tool, stdClass $principal): JsonResponse
    {
        $contract = self::contracts($request, $principal)[$tool] ?? null;
        abort_unless($contract, 403);
        $args = $request->input('arguments');
        abort_unless(is_array($args) && ! array_diff(array_keys($request->all()), ['arguments', 'task_reference']), 422);
        $keys = $contract['inputSchema']['required'];
        abort_if(array_diff(array_keys($args), array_keys((array) $contract['inputSchema']['properties'])) || array_diff($keys, array_keys($args)), 422);
        $sub = clone $request;
        $sub->setJson(new InputBag(in_array($tool, ['nexum.access.request', 'nexum.access.request_deactivation'], true) ? $args : []));
        $correlation = $request->header('X-Correlation-ID');
        abort_unless(Str::isUuid($correlation), 422);
        $task = $request->input('task_reference');
        abort_unless($task === null || (is_string($task) && preg_match('/\A[A-Za-z0-9_.-]{1,96}\z/', $task)), 422);
        $sub->attributes->set('mcp_correlation', $correlation);
        $sub->attributes->set('mcp_task', $task);
        if (isset($args['request_id'])) {
            abort_unless(is_string($args['request_id']) && Str::isUuid($args['request_id']), 422);
        }
        $controller = app(AgentAccessRequestController::class);
        if (in_array($tool, ['nexum.access.identities', 'nexum.access.assignments'], true)) {
            $sub->setJson(new InputBag($args));

            return $controller->inventory($sub, $tool === 'nexum.access.assignments');
        }

        return match ($tool) {
            'nexum.access.packages' => $controller->packages($sub),
            'nexum.access.request' => $controller->store($sub),
            'nexum.access.request_deactivation' => $controller->store($sub, true),
            'nexum.access.status' => $controller->show($sub, $args['request_id']),
            'nexum.access.approve' => $controller->transition($sub, $args['request_id'], 'approve'),
            'nexum.access.apply' => $controller->transition($sub, $args['request_id'], 'apply'),
        };
    }
}
