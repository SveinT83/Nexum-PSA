<?php

namespace App\Modules\Integration\Support;

use App\Modules\Integration\Controllers\Api\V1\AgentAccessRequestController;
use App\Modules\Integration\Controllers\Api\V1\AgentBootstrapOrderController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use stdClass;
use Symfony\Component\HttpFoundation\InputBag;

final class AgentManagementTools
{
    public const REQUEST_ORGANIZATION = 'nexum.access.request_organization';

    public const ORGANIZATION_ASSIGNMENTS = 'nexum.access.organization_assignments';

    public static function definitions(): array
    {
        $uuid = ['type' => 'string', 'format' => 'uuid'];

        return [
            'nexum.access.request_identity' => ['Record a request to create a new agent identity in your department. Requires integration.mcp.request. Reuse the request UUID on retry. The separate decision does not issue a token.',
                ['request_id' => $uuid, 'agent_id' => $uuid, 'display_name' => ['type' => 'string', 'maxLength' => 120],
                    'email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 254], 'task_reference' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9][A-Za-z0-9._-]{0,95}$']]],
            'nexum.access.identity_order' => ['Read a visible identity order, its expiry and its independent decision.', ['request_id' => $uuid]],
            'nexum.access.approve_identity' => ['Approve an identity order in your department with integration.mcp.approve. The separate provisioning service must execute account creation.', ['request_id' => $uuid]],
            'nexum.access.reject_identity' => ['Reject an undecided identity order in your department with integration.mcp.approve. The decision is final for this request.', ['request_id' => $uuid]],
            'nexum.access.packages' => ['Read available role packages and their tool permissions.', []],
            'nexum.access.request' => ['Request a grant or revocation on one customer. Specify tool_name to select an individual tool. Add object_id to restrict it to one supported record. A write includes its receipt. Reuse the same request UUID on retry.',
                ['request_id' => $uuid, 'target_id' => $uuid, 'package' => ['type' => 'string', 'maxLength' => 48], 'client_id' => ['type' => 'integer', 'minimum' => 1],
                    'operation' => ['type' => 'string', 'enum' => ['grant', 'revoke']], 'tool_name' => ['type' => 'string', 'maxLength' => 120], 'object_id' => ['type' => 'integer', 'minimum' => 1]]],
            self::REQUEST_ORGANIZATION => ['Request an organization-wide grant or revocation for one named tool in this organization and environment. The target’s identity expiry also bounds a grant. An independent approver and a provisioner apply the request. Reuse the UUID on retry.',
                ['request_id' => $uuid, 'target_id' => $uuid, 'tool_name' => ['type' => 'string', 'maxLength' => 120],
                    'operation' => ['type' => 'string', 'enum' => ['grant', 'revoke']], 'grant_expires_at' => ['type' => 'string', 'format' => 'date-time']]],
            'nexum.access.status' => ['Read an access request, its immutable tool snapshot and assignment receipt.', ['request_id' => $uuid]],
            'nexum.access.request_deactivation' => ['Request deactivation of a registered agent MCP identity in this organization and environment. The independent approver and provisioning service must approve and apply the request. Read status using the request UUID. Requires integration.mcp.request.', ['request_id' => $uuid, 'target_id' => $uuid]],
            'nexum.access.approve' => ['Approve the recorded target and scope as an independent authorized approver.', ['request_id' => $uuid]],
            'nexum.access.apply' => ['Execute an already approved assignment or revocation as the provisioning service.', ['request_id' => $uuid]],
            'nexum.access.identities' => ['List identity metadata within the provisioning service’s organization and environment. Page by UUID using after. Requires integration.mcp.provision.', ['after' => ['type' => 'string', 'format' => 'uuid']]],
            'nexum.access.assignments' => ['List current customer and tool grants for one identity in the provisioning service’s organization and environment. Page by grant ID using after. Requires integration.mcp.provision.', ['target_id' => $uuid, 'after' => ['type' => 'integer', 'minimum' => 0]]],
            self::ORGANIZATION_ASSIGNMENTS => ['List current organization tool grants and their expiration for one identity in this organization and environment. Page by grant ID using after. Requires integration.mcp.provision.',
                ['target_id' => $uuid, 'after' => ['type' => 'integer', 'minimum' => 0]]],
        ];
    }

    public static function contracts(Request $request, stdClass $principal): array
    {
        $result = [];
        foreach (self::definitions() as $name => [$description,$fields]) {
            $allowed = match ($name) {
                'nexum.access.request_identity' => filled($principal->department) && in_array($principal->kind, ['agent', 'employee'], true)
                    && $request->user()->checkPermissionTo('integration.mcp.request', 'web'),
                'nexum.access.approve_identity', 'nexum.access.reject_identity' => filled($principal->department) && $principal->kind === 'approver'
                    && $request->user()->checkPermissionTo('integration.mcp.approve', 'web'),
                'nexum.access.identity_order' => filled($principal->department) && in_array($principal->kind, ['agent', 'employee', 'approver'], true),
                'nexum.access.request', 'nexum.access.request_deactivation', self::REQUEST_ORGANIZATION => in_array($principal->kind, ['employee', 'agent'], true)
                    && $request->user()->checkPermissionTo('integration.mcp.request', 'web'),
                'nexum.access.approve' => $principal->kind === 'approver' && $request->user()->checkPermissionTo('integration.mcp.approve', 'web'),
                'nexum.access.apply', 'nexum.access.identities', 'nexum.access.assignments', self::ORGANIZATION_ASSIGNMENTS => $principal->kind === 'provisioner'
                    && $request->user()->checkPermissionTo('integration.mcp.provision', 'web'),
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
        $optional = $name === self::REQUEST_ORGANIZATION ? ['grant_expires_at'] : ['after', 'tool_name', 'object_id', 'email'];

        return ['name' => $name, 'description' => $description, 'inputSchema' => ['type' => 'object', 'properties' => (object) $fields,
            'required' => array_values(array_diff(array_keys($fields), $optional)), 'additionalProperties' => false],
            'annotations' => ['readOnlyHint' => in_array($name, ['nexum.access.identity_order', 'nexum.access.packages', 'nexum.access.status', 'nexum.access.identities', 'nexum.access.assignments', self::ORGANIZATION_ASSIGNMENTS], true),
                'destructiveHint' => in_array($name, ['nexum.access.apply', 'nexum.access.reject_identity'], true), 'idempotentHint' => true, 'openWorldHint' => false]];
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
        $sub->setJson(new InputBag(in_array($tool, ['nexum.access.request_identity', 'nexum.access.request', 'nexum.access.request_deactivation', self::REQUEST_ORGANIZATION], true) ? $args : []));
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
        if (in_array($tool, ['nexum.access.identities', 'nexum.access.assignments', self::ORGANIZATION_ASSIGNMENTS], true)) {
            $sub->setJson(new InputBag($args));

            return $controller->inventory($sub, $tool !== 'nexum.access.identities', $tool === self::ORGANIZATION_ASSIGNMENTS);
        }

        return match ($tool) {
            'nexum.access.request_identity' => app(AgentBootstrapOrderController::class)->store($sub),
            'nexum.access.identity_order' => app(AgentBootstrapOrderController::class)->show($sub, $args['request_id']),
            'nexum.access.approve_identity' => app(AgentBootstrapOrderController::class)->decide($sub, $args['request_id'], 'approve'),
            'nexum.access.reject_identity' => app(AgentBootstrapOrderController::class)->decide($sub, $args['request_id'], 'reject'),
            'nexum.access.packages' => $controller->packages($sub),
            'nexum.access.request' => $controller->store($sub),
            self::REQUEST_ORGANIZATION => $controller->storeOrganization($sub),
            'nexum.access.request_deactivation' => $controller->store($sub, true),
            'nexum.access.status' => $controller->show($sub, $args['request_id']),
            'nexum.access.approve' => $controller->transition($sub, $args['request_id'], 'approve'),
            'nexum.access.apply' => $controller->transition($sub, $args['request_id'], 'apply'),
        };
    }
}
