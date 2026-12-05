<?php

namespace App\Modules\Integration\Resources\Api\V1;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'BookStackIntegrationSyncSummary', type: 'object', properties: [
    new OA\Property(property: 'created', type: 'integer', minimum: 0),
    new OA\Property(property: 'updated', type: 'integer', minimum: 0),
    new OA\Property(property: 'skipped', type: 'integer', minimum: 0),
    new OA\Property(property: 'candidates', type: 'integer', minimum: 0),
    new OA\Property(property: 'conflicts', type: 'integer', minimum: 0),
    new OA\Property(property: 'remote_deleted', type: 'integer', minimum: 0),
    new OA\Property(property: 'failed', type: 'integer', minimum: 0),
    new OA\Property(property: 'total', type: 'integer', minimum: 0),
    new OA\Property(property: 'rate_limited', type: 'integer', minimum: 0),
    new OA\Property(property: 'shelves', type: 'integer', minimum: 0),
    new OA\Property(property: 'books', type: 'integer', minimum: 0),
    new OA\Property(property: 'chapters', type: 'integer', minimum: 0),
    new OA\Property(property: 'pages', type: 'integer', minimum: 0),
    new OA\Property(property: 'errors', type: 'array', items: new OA\Items(type: 'string')),
], additionalProperties: false)]
#[OA\Schema(schema: 'BookStackIntegrationStatus', type: 'object', required: ['configured', 'active', 'server', 'is_healthy',
    'last_error', 'last_error_at', 'last_sync_at', 'last_pull_at', 'last_push_at', 'sync_interval_minutes',
    'two_way_sync_enabled', 'automatic_inbound_sync_enabled', 'sync_mode', 'last_pull_summary', 'last_push_summary'], properties: [
    new OA\Property(property: 'configured', type: 'boolean'),
    new OA\Property(property: 'active', type: 'boolean'),
    new OA\Property(property: 'server', description: 'Configured provider base URL.', type: 'string', nullable: true),
    new OA\Property(property: 'is_healthy', type: 'boolean'),
    new OA\Property(property: 'last_error', type: 'string', nullable: true),
    new OA\Property(property: 'last_error_at', type: 'string', format: 'date-time', nullable: true),
    new OA\Property(property: 'last_sync_at', type: 'string', format: 'date-time', nullable: true),
    new OA\Property(property: 'last_pull_at', type: 'string', format: 'date-time', nullable: true),
    new OA\Property(property: 'last_push_at', type: 'string', format: 'date-time', nullable: true),
    new OA\Property(property: 'sync_interval_minutes', type: 'integer', nullable: true, minimum: 1, maximum: 1440),
    new OA\Property(property: 'two_way_sync_enabled', type: 'boolean'),
    new OA\Property(property: 'automatic_inbound_sync_enabled', type: 'boolean'),
    new OA\Property(property: 'sync_mode', type: 'string', enum: ['pull_only', 'two_way']),
    new OA\Property(property: 'last_pull_summary', ref: '#/components/schemas/BookStackIntegrationSyncSummary', nullable: true),
    new OA\Property(property: 'last_push_summary', ref: '#/components/schemas/BookStackIntegrationSyncSummary', nullable: true),
], additionalProperties: false)]
#[OA\Schema(schema: 'BookStackIntegrationStatusResponse', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', ref: '#/components/schemas/BookStackIntegrationStatus'),
], additionalProperties: false)]
#[OA\Schema(schema: 'BookStackIntegrationSyncResponse', type: 'object', required: ['data'], properties: [
    new OA\Property(property: 'data', type: 'object', required: ['summary', 'status'], properties: [
        new OA\Property(property: 'summary', ref: '#/components/schemas/BookStackIntegrationSyncSummary'),
        new OA\Property(property: 'status', ref: '#/components/schemas/BookStackIntegrationStatus'),
    ], additionalProperties: false),
], additionalProperties: false)]
final class BookStackSyncOpenApi {}
