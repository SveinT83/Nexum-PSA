<?php

namespace App\Modules\Integration\Resources\Api\V1;

use OpenApi\Attributes as OA;

#[OA\Tag(name: 'Agent Access', description: 'Service API for individually bound PSA credentials. Expected identity headers are compared with the validated Sanctum principal. The MCP adapter supplies tool contracts and correlation.')]
#[OA\Schema(schema: 'AgentAccessReadiness', type: 'object', required: ['ready'], properties: [
    new OA\Property(property: 'ready', type: 'boolean'),
])]
#[OA\Schema(schema: 'AgentAccessTool', type: 'object', required: ['name', 'description', 'inputSchema', 'annotations'], properties: [
    new OA\Property(property: 'name', type: 'string'),
    new OA\Property(property: 'description', type: 'string'),
    new OA\Property(property: 'scope', type: 'string', enum: ['customer', 'organization']),
    new OA\Property(property: 'nativeAuthorization', type: 'boolean', description: 'Requires a separately scoped native Nexum bearer for this same identity.'),
    new OA\Property(property: 'inputSchema', type: 'object', description: 'JSON Schema for the named tool'),
    new OA\Property(property: 'annotations', type: 'object', required: ['readOnlyHint', 'destructiveHint', 'idempotentHint', 'openWorldHint'], additionalProperties: new OA\AdditionalProperties(type: 'boolean')),
])]
#[OA\Schema(schema: 'AgentAccessCatalogue', type: 'object', required: ['principal', 'user_id', 'tools'], properties: [
    new OA\Property(property: 'principal', type: 'string', format: 'uuid'),
    new OA\Property(property: 'user_id', type: 'integer', minimum: 1),
    new OA\Property(property: 'tools', type: 'array', items: new OA\Items(ref: '#/components/schemas/AgentAccessTool')),
])]
#[OA\Schema(schema: 'AgentAccessPackageTool', type: 'object', required: ['name', 'permission'], properties: [
    new OA\Property(property: 'name', type: 'string'),
    new OA\Property(property: 'permission', type: 'string', nullable: true, description: 'Route-level permission, when configured. Native Report discovery checks per-report visibility.'),
    new OA\Property(property: 'additional_permissions', type: 'array', items: new OA\Items(type: 'string')),
    new OA\Property(property: 'scope', type: 'string', enum: ['customer', 'organization']),
])]
#[OA\Schema(schema: 'AgentAccessPackages', type: 'object', required: ['packages'], properties: [
    new OA\Property(property: 'packages', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'array', items: new OA\Items(ref: '#/components/schemas/AgentAccessPackageTool'))),
])]
#[OA\Schema(schema: 'AgentAccessRequestInput', type: 'object', required: ['request_id', 'target_id', 'client_id', 'package', 'operation'], properties: [
    new OA\Property(property: 'request_id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'target_id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'client_id', type: 'integer', minimum: 1),
    new OA\Property(property: 'package', type: 'string', maxLength: 48),
    new OA\Property(property: 'operation', type: 'string', enum: ['grant', 'revoke']),
    new OA\Property(property: 'tool_name', type: 'string', maxLength: 120, description: 'Required when object_id is supplied'),
    new OA\Property(property: 'object_id', type: 'integer', minimum: 1),
], additionalProperties: false)]
#[OA\Schema(schema: 'AgentAccessOrganizationRequestInput', type: 'object', required: ['request_id', 'target_id', 'tool_name', 'operation'], properties: [
    new OA\Property(property: 'request_id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'target_id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'tool_name', type: 'string', maxLength: 120),
    new OA\Property(property: 'operation', type: 'string', enum: ['grant', 'revoke']),
    new OA\Property(property: 'grant_expires_at', type: 'string', format: 'date-time', description: 'Optional bound for a grant. The target identity expiry is the maximum.'),
], additionalProperties: false)]
#[OA\Schema(schema: 'AgentAccessRequestRecord', type: 'object', required: ['id', 'requester_id', 'target_id', 'operation', 'status', 'tools'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'requester_id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'target_id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'approver_id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'executor_id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'client_id', type: 'integer', nullable: true),
    new OA\Property(property: 'scope', type: 'string', enum: ['customer', 'organization']),
    new OA\Property(property: 'organization_id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'environment', type: 'string', nullable: true),
    new OA\Property(property: 'target_tool', type: 'string', nullable: true),
    new OA\Property(property: 'grant_expires_at', type: 'string', nullable: true),
    new OA\Property(property: 'operation', type: 'string', enum: ['grant', 'revoke', 'deactivate']),
    new OA\Property(property: 'status', type: 'string'),
    new OA\Property(property: 'tools', type: 'array', items: new OA\Items(type: 'string')),
])]
#[OA\Schema(schema: 'AgentAccessToolCall', type: 'object', required: ['arguments'], properties: [
    new OA\Property(property: 'arguments', type: 'object', description: 'Must pass the exact named inputSchema in the effective catalogue.'),
    new OA\Property(property: 'task_reference', type: 'string', pattern: '^[A-Za-z0-9_.-]{1,96}$', description: 'Optional correlation metadata supplied by the runner'),
], additionalProperties: false)]
#[OA\Schema(schema: 'AgentAccessBootstrapInput', type: 'object', additionalProperties: false, required: ['request_id', 'agent_id', 'display_name', 'task_reference'], properties: [
    new OA\Property(property: 'request_id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'agent_id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'display_name', type: 'string', maxLength: 120),
    new OA\Property(property: 'email', type: 'string', format: 'email', nullable: true),
    new OA\Property(property: 'task_reference', type: 'string', maxLength: 96),
])]
#[OA\Schema(schema: 'AgentAccessBootstrapReceipt', type: 'object', properties: [
    new OA\Property(property: 'id', type: 'string'),
    new OA\Property(property: 'agent_id', type: 'string'),
    new OA\Property(property: 'display_name', type: 'string'),
    new OA\Property(property: 'department', type: 'string'),
    new OA\Property(property: 'email', type: 'string', nullable: true),
    new OA\Property(property: 'task_reference', type: 'string'),
    new OA\Property(property: 'requester_id', type: 'string'),
    new OA\Property(property: 'approver_id', type: 'string', nullable: true),
    new OA\Property(property: 'installation_id', type: 'string'),
    new OA\Property(property: 'organization_id', type: 'string'),
    new OA\Property(property: 'environment', type: 'string'),
    new OA\Property(property: 'decision', type: 'string', nullable: true),
    new OA\Property(property: 'decided_at', type: 'string', nullable: true),
    new OA\Property(property: 'expires_at', type: 'string'),
])]
final class AgentAccessOpenApi
{
    #[OA\Get(
        path: '/api/v1/agent-access/readiness', operationId: 'agentAccessReadiness', summary: 'Probe the native binding and receipt tables',
        security: [], tags: ['Agent Access'],
        responses: [
            new OA\Response(response: 200, description: 'Completed', content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessReadiness')),
            new OA\Response(response: 503, description: 'Configuration or schema unavailable', content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessReadiness')),
        ],
    )]
    public function readiness(): void {}

    #[OA\Get(
        path: '/api/v1/agent-access/catalogue', operationId: 'agentAccessCatalogue', summary: 'List the effective named tools, schemas and native identity',
        security: [['bearerAuth' => []]], tags: ['Agent Access'],
        parameters: [
            new OA\Parameter(name: 'X-Nexum-Native-Bearer', in: 'header', required: false, description: 'Adapter-managed native bearer for tools requiring native API authorization.', schema: new OA\Schema(type: 'string', writeOnly: true)),
            new OA\Parameter(name: 'X-Nexum-Principal', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'X-Nexum-Expected-User', in: 'header', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'X-Nexum-Expected-Kind', in: 'header', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Completed', content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessCatalogue')),
            new OA\Response(response: 401, description: 'Bearer authentication required'),
            new OA\Response(response: 403, description: 'Identity, native right or grant denied'),
            new OA\Response(response: 404, description: 'Target unavailable'),
            new OA\Response(response: 409, description: 'Revision, request or key conflict'),
            new OA\Response(response: 422, description: 'Invalid input'),
            new OA\Response(response: 429, description: 'Rate limited'),
            new OA\Response(response: 503, description: 'Binding or dependency unavailable'),
        ],
    )]
    public function catalogue(): void {}

    #[OA\Get(
        path: '/api/v1/agent-access/packages', operationId: 'agentAccessPackages', summary: 'List supported role packages and native permission requirements',
        security: [['bearerAuth' => []]], tags: ['Agent Access'],
        parameters: [
            new OA\Parameter(name: 'X-Nexum-Principal', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'X-Nexum-Expected-User', in: 'header', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'X-Nexum-Expected-Kind', in: 'header', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Completed', content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessPackages')),
            new OA\Response(response: 401, description: 'Bearer authentication required'),
            new OA\Response(response: 403, description: 'Identity, native right or grant denied'),
            new OA\Response(response: 404, description: 'Target unavailable'),
            new OA\Response(response: 409, description: 'Revision, request or key conflict'),
            new OA\Response(response: 422, description: 'Invalid input'),
            new OA\Response(response: 429, description: 'Rate limited'),
            new OA\Response(response: 503, description: 'Binding or dependency unavailable'),
        ],
    )]
    public function packages(): void {}

    #[OA\Post(
        path: '/api/v1/agent-access/requests', operationId: 'agentAccessRequestGrant', summary: 'Propose one assignment or revocation using the original request UUID on retry',
        security: [['bearerAuth' => []]], tags: ['Agent Access'],
        parameters: [
            new OA\Parameter(name: 'X-Nexum-Principal', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'X-Nexum-Expected-User', in: 'header', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'X-Nexum-Expected-Kind', in: 'header', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessRequestInput')),
        responses: [
            new OA\Response(response: 200, description: 'Completed', content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessRequestRecord')),
            new OA\Response(response: 401, description: 'Bearer authentication required'),
            new OA\Response(response: 403, description: 'Identity, native right or grant denied'),
            new OA\Response(response: 404, description: 'Target unavailable'),
            new OA\Response(response: 409, description: 'Revision, request or key conflict'),
            new OA\Response(response: 422, description: 'Invalid input'),
            new OA\Response(response: 429, description: 'Rate limited'),
            new OA\Response(response: 503, description: 'Binding or dependency unavailable'),
        ],
    )]
    public function requestGrant(): void {}

    #[OA\Post(
        path: '/api/v1/agent-access/organization-requests', operationId: 'agentAccessOrganizationGrant',
        summary: 'Propose an organization-wide grant or revocation for one named tool',
        description: 'The server derives organization and environment from the authenticated binding. Approval and provisioning use the request UUID.',
        security: [['bearerAuth' => []]], tags: ['Agent Access'],
        parameters: [
            new OA\Parameter(name: 'X-Nexum-Principal', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'X-Nexum-Expected-User', in: 'header', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'X-Nexum-Expected-Kind', in: 'header', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessOrganizationRequestInput')),
        responses: [
            new OA\Response(response: 200, description: 'Request recorded', content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessRequestRecord')),
            new OA\Response(response: 401, description: 'Bearer authentication required'),
            new OA\Response(response: 403, description: 'Identity or request authority denied'),
            new OA\Response(response: 404, description: 'Target unavailable in this organization and environment'),
            new OA\Response(response: 409, description: 'Request UUID conflicts with the recorded request'),
            new OA\Response(response: 422, description: 'Invalid tool, expiry or input'),
            new OA\Response(response: 429, description: 'Rate limited'),
            new OA\Response(response: 503, description: 'Binding or dependency unavailable'),
        ],
    )]
    public function requestOrganizationGrant(): void {}

    #[OA\Get(
        path: '/api/v1/agent-access/requests/{id}', operationId: 'agentAccessRequestStatus', summary: 'Read a request visible to the authenticated identity',
        security: [['bearerAuth' => []]], tags: ['Agent Access'],
        parameters: [
            new OA\Parameter(name: 'X-Nexum-Principal', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'X-Nexum-Expected-User', in: 'header', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'X-Nexum-Expected-Kind', in: 'header', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Completed', content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessRequestRecord')),
            new OA\Response(response: 401, description: 'Bearer authentication required'),
            new OA\Response(response: 403, description: 'Identity, native right or grant denied'),
            new OA\Response(response: 404, description: 'Target unavailable'),
            new OA\Response(response: 409, description: 'Revision, request or key conflict'),
            new OA\Response(response: 422, description: 'Invalid input'),
            new OA\Response(response: 429, description: 'Rate limited'),
            new OA\Response(response: 503, description: 'Binding or dependency unavailable'),
        ],
    )]
    public function requestStatus(): void {}

    #[OA\Post(
        path: '/api/v1/agent-access/requests/{id}/{action}', operationId: 'agentAccessTransition', summary: 'Approve as an independent approver or apply as a provisioner',
        security: [['bearerAuth' => []]], tags: ['Agent Access'],
        parameters: [
            new OA\Parameter(name: 'X-Nexum-Principal', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'X-Nexum-Expected-User', in: 'header', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'X-Nexum-Expected-Kind', in: 'header', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'action', in: 'path', required: true, schema: new OA\Schema(type: 'string', enum: ['approve', 'apply'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Completed', content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessRequestRecord')),
            new OA\Response(response: 401, description: 'Bearer authentication required'),
            new OA\Response(response: 403, description: 'Identity, native right or grant denied'),
            new OA\Response(response: 404, description: 'Target unavailable'),
            new OA\Response(response: 409, description: 'Revision, request or key conflict'),
            new OA\Response(response: 422, description: 'Invalid input'),
            new OA\Response(response: 429, description: 'Rate limited'),
            new OA\Response(response: 503, description: 'Binding or dependency unavailable'),
        ],
    )]
    public function transition(): void {}

    #[OA\Post(
        path: '/api/v1/agent-access/bootstrap-orders', operationId: 'agentBootstrapOrder', summary: 'Record a department-scoped request for a new agent identity',
        security: [['bearerAuth' => []]], tags: ['Agent Access'],
        parameters: [
            new OA\Parameter(name: 'X-Nexum-Principal', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'X-Nexum-Expected-User', in: 'header', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'X-Nexum-Expected-Kind', in: 'header', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessBootstrapInput')),
        responses: [
            new OA\Response(response: 200, description: 'Completed', content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessBootstrapReceipt')),
            new OA\Response(response: 401, description: 'Bearer authentication required'),
            new OA\Response(response: 403, description: 'Identity, native right or grant denied'),
            new OA\Response(response: 404, description: 'Target unavailable'),
            new OA\Response(response: 409, description: 'Revision, request or key conflict'),
            new OA\Response(response: 422, description: 'Invalid input'),
            new OA\Response(response: 429, description: 'Rate limited'),
            new OA\Response(response: 503, description: 'Binding or dependency unavailable'),
        ],
    )]
    public function bootstrapOrder(): void {}

    #[OA\Get(
        path: '/api/v1/agent-access/bootstrap-orders/{id}', operationId: 'agentBootstrapOrderStatus', summary: 'Read the identity order and its independent decision',
        security: [['bearerAuth' => []]], tags: ['Agent Access'],
        parameters: [
            new OA\Parameter(name: 'X-Nexum-Principal', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'X-Nexum-Expected-User', in: 'header', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'X-Nexum-Expected-Kind', in: 'header', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Completed', content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessBootstrapReceipt')),
            new OA\Response(response: 401, description: 'Bearer authentication required'),
            new OA\Response(response: 403, description: 'Identity, native right or grant denied'),
            new OA\Response(response: 404, description: 'Target unavailable'),
            new OA\Response(response: 409, description: 'Revision, request or key conflict'),
            new OA\Response(response: 422, description: 'Invalid input'),
            new OA\Response(response: 429, description: 'Rate limited'),
            new OA\Response(response: 503, description: 'Binding or dependency unavailable'),
        ],
    )]
    public function bootstrapOrderStatus(): void {}

    #[OA\Post(
        path: '/api/v1/agent-access/bootstrap-orders/{id}/{decision}', operationId: 'agentBootstrapDecision', summary: 'Record an independent approval or rejection without issuing credentials',
        security: [['bearerAuth' => []]], tags: ['Agent Access'],
        parameters: [
            new OA\Parameter(name: 'X-Nexum-Principal', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'X-Nexum-Expected-User', in: 'header', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'X-Nexum-Expected-Kind', in: 'header', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'decision', in: 'path', required: true, schema: new OA\Schema(type: 'string', enum: ['approve', 'reject'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Completed', content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessBootstrapReceipt')),
            new OA\Response(response: 401, description: 'Bearer authentication required'),
            new OA\Response(response: 403, description: 'Identity, native right or grant denied'),
            new OA\Response(response: 404, description: 'Target unavailable'),
            new OA\Response(response: 409, description: 'Revision, request or key conflict'),
            new OA\Response(response: 422, description: 'Invalid input'),
            new OA\Response(response: 429, description: 'Rate limited'),
            new OA\Response(response: 503, description: 'Binding or dependency unavailable'),
        ],
    )]
    public function bootstrapDecision(): void {}

    #[OA\Post(
        path: '/api/v1/agent-access/tools/{tool}', operationId: 'agentAccessExecute', summary: 'Execute one named operation from the current catalogue using its declared arguments',
        security: [['bearerAuth' => []]], tags: ['Agent Access'],
        parameters: [
            new OA\Parameter(name: 'X-Nexum-Native-Bearer', in: 'header', required: false, description: 'Required when the selected tool declares nativeAuthorization.', schema: new OA\Schema(type: 'string', writeOnly: true)),
            new OA\Parameter(name: 'X-Nexum-Principal', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'X-Nexum-Expected-User', in: 'header', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'X-Nexum-Expected-Kind', in: 'header', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'X-Correlation-ID', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'tool', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[A-Za-z0-9_.-]+$')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AgentAccessToolCall')),
        responses: [
            new OA\Response(response: 200, description: 'Completed', content: new OA\JsonContent(type: 'object', description: 'Named PSA result or persisted command receipt')),
            new OA\Response(response: 401, description: 'Bearer authentication required'),
            new OA\Response(response: 403, description: 'Identity, native right or grant denied'),
            new OA\Response(response: 404, description: 'Target unavailable'),
            new OA\Response(response: 409, description: 'Revision, request or key conflict'),
            new OA\Response(response: 422, description: 'Invalid input'),
            new OA\Response(response: 429, description: 'Rate limited'),
            new OA\Response(response: 503, description: 'Binding or dependency unavailable'),
        ],
    )]
    public function execute(): void {}
}
