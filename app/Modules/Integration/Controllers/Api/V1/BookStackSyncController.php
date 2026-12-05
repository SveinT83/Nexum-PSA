<?php

namespace App\Modules\Integration\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\System\Integrations\Integration;
use App\Modules\Integration\Actions\PushKnowledgeToBookStack;
use App\Modules\Integration\Actions\SyncBookStackToKnowledge;
use App\Modules\Integration\Services\BookStack\BookStackClient;
use App\Modules\Integration\Support\BookStackSyncErrorSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class BookStackSyncController extends Controller
{
    #[OA\Get(path: '/api/v1/integrations/book-stack/status', operationId: 'getBookStackIntegrationStatus',
        summary: 'Read the locally recorded BookStack installation status without contacting the provider', tags: ['Integration'],
        security: [['bearerAuth' => []]], x: ['required-scopes' => ['integration.bookstack.read']], responses: [
            new OA\Response(response: 200, description: 'BookStack installation status', content: new OA\JsonContent(ref: '#/components/schemas/BookStackIntegrationStatusResponse')),
            new OA\Response(response: 401, description: 'Nexum authentication required'), new OA\Response(response: 403, description: 'Missing Nexum API scope'),
        ])]
    public function status()
    {
        $integration = Integration::where('type', 'book_stack')->first();

        return response()->json([
            'data' => $this->statusPayload($integration),
        ]);
    }

    #[OA\Post(path: '/api/v1/integrations/book-stack/test', operationId: 'testBookStackIntegration',
        summary: 'Probe the configured BookStack service and record its health result', tags: ['Integration'],
        security: [['bearerAuth' => []]], x: ['required-scopes' => ['integration.bookstack.run']], responses: [
            new OA\Response(response: 200, description: 'Persisted healthy status', content: new OA\JsonContent(ref: '#/components/schemas/BookStackIntegrationStatusResponse')),
            new OA\Response(response: 422, description: 'Persisted unhealthy status or installation configuration validation', content: new OA\JsonContent(oneOf: [
                new OA\Schema(ref: '#/components/schemas/BookStackIntegrationStatusResponse'), new OA\Schema(ref: '#/components/schemas/ParityReadError'),
            ])),
            new OA\Response(response: 401, description: 'Nexum authentication required'), new OA\Response(response: 403, description: 'Missing Nexum API scope'),
        ])]
    public function test()
    {
        $integration = $this->configuredIntegration();
        $client = $this->client($integration);
        $test = $client->testConnection();

        $config = $integration->config ?? [];
        $config['last_error_at'] = $test['success'] ? null : now()->toIso8601String();

        $message = is_string($test['message'] ?? null) ? $test['message'] : '';
        $integration->forceFill([
            'config' => $config,
            'is_healthy' => $test['success'],
            'last_error' => $test['success'] ? null : app(BookStackSyncErrorSanitizer::class)->message($message),
        ])->save();

        return response()->json([
            'data' => $this->statusPayload($integration->refresh()),
        ], $test['success'] ? 200 : 422);
    }

    #[OA\Post(path: '/api/v1/integrations/book-stack/pull', operationId: 'pullBookStackIntegration',
        summary: 'Import from the configured BookStack service using the native sync workflow', tags: ['Integration'],
        security: [['bearerAuth' => []]], x: ['required-scopes' => ['integration.bookstack.run']], responses: [
            new OA\Response(response: 200, description: 'Pull outcome and current status', content: new OA\JsonContent(ref: '#/components/schemas/BookStackIntegrationSyncResponse')),
            new OA\Response(response: 422, description: 'Pull completed with failures or did not pass installation configuration validation', content: new OA\JsonContent(oneOf: [
                new OA\Schema(ref: '#/components/schemas/BookStackIntegrationSyncResponse'), new OA\Schema(ref: '#/components/schemas/ParityReadError'),
            ])),
            new OA\Response(response: 401, description: 'Nexum authentication required'), new OA\Response(response: 403, description: 'Missing Nexum API scope'),
        ])]
    public function pull(Request $request)
    {
        $integration = $this->configuredIntegration();
        $client = $this->client($integration);

        try {
            $summary = (new SyncBookStackToKnowledge($integration, $client, $request->user()))->execute();
        } catch (\Throwable $exception) {
            $safeError = app(BookStackSyncErrorSanitizer::class)->message($exception);
            Log::warning('BookStack API pull failed safely.', [
                'integration_id' => $integration->id,
                'exception_class' => $exception::class,
            ]);

            $summary = [
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'failed' => 1,
                'total' => 0,
                'errors' => [$safeError],
            ];

            $config = $integration->config ?? [];
            $config['last_sync_summary'] = $summary;
            $config['last_pull_at'] = now()->toIso8601String();
            $config['last_error_at'] = now()->toIso8601String();

            $integration->forceFill([
                'config' => $config,
                'last_sync_at' => now(),
                'is_healthy' => false,
                'last_error' => $safeError,
            ])->save();
        }

        return response()->json([
            'data' => [
                'summary' => $summary,
                'status' => $this->statusPayload($integration->refresh()),
            ],
        ], ($summary['failed'] ?? 0) > 0 ? 422 : 200);
    }

    #[OA\Post(path: '/api/v1/integrations/book-stack/push', operationId: 'pushBookStackIntegration',
        summary: 'Publish previously selected Knowledge content through the configured two-way sync', tags: ['Integration'],
        security: [['bearerAuth' => []]], x: ['required-scopes' => ['integration.bookstack.run']], responses: [
            new OA\Response(response: 200, description: 'Push outcome and current status', content: new OA\JsonContent(ref: '#/components/schemas/BookStackIntegrationSyncResponse')),
            new OA\Response(response: 422, description: 'Push completed with failed or skipped records, or did not pass configuration validation', content: new OA\JsonContent(oneOf: [
                new OA\Schema(ref: '#/components/schemas/BookStackIntegrationSyncResponse'), new OA\Schema(ref: '#/components/schemas/ParityReadError'),
            ])),
            new OA\Response(response: 401, description: 'Nexum authentication required'), new OA\Response(response: 403, description: 'Missing Nexum API scope'),
        ])]
    public function push()
    {
        $integration = $this->configuredIntegration();
        $config = $integration->config ?? [];

        if (! ($config['two_way_sync_enabled'] ?? false)) {
            throw ValidationException::withMessages([
                'book_stack' => 'Enable two-way sync before pushing local Knowledge content to BookStack.',
            ]);
        }

        $summary = (new PushKnowledgeToBookStack($integration, $this->client($integration)))->execute();
        $statusCode = ($summary['failed'] ?? 0) > 0 || ($summary['skipped'] ?? 0) > 0 ? 422 : 200;

        return response()->json([
            'data' => [
                'summary' => $summary,
                'status' => $this->statusPayload($integration->refresh()),
            ],
        ], $statusCode);
    }

    private function configuredIntegration(): Integration
    {
        $integration = Integration::where('type', 'book_stack')->first();

        if (! $integration || $integration->status !== 'active') {
            throw ValidationException::withMessages([
                'book_stack' => 'The BookStack integration must be active before running sync operations.',
            ]);
        }

        if (! $integration->server || ! $integration->getSecret('token_id') || ! $integration->getSecret('token_secret')) {
            throw ValidationException::withMessages([
                'book_stack' => 'BookStack URL, token ID, and token secret must be configured before running sync operations.',
            ]);
        }

        return $integration;
    }

    private function client(Integration $integration): BookStackClient
    {
        return new BookStackClient(
            $integration->server,
            (string) $integration->getSecret('token_id'),
            (string) $integration->getSecret('token_secret'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function statusPayload(?Integration $integration): array
    {
        $config = $integration?->config ?? [];

        return [
            'configured' => (bool) $integration,
            'active' => $integration?->status === 'active',
            'server' => $integration?->server,
            'is_healthy' => (bool) ($integration?->is_healthy ?? false),
            'last_error' => $integration?->last_error,
            'last_error_at' => $config['last_error_at'] ?? null,
            'last_sync_at' => $integration?->last_sync_at,
            'last_pull_at' => $config['last_pull_at'] ?? null,
            'last_push_at' => $config['last_push_at'] ?? null,
            'sync_interval_minutes' => $config['sync_interval_minutes'] ?? null,
            'two_way_sync_enabled' => (bool) ($config['two_way_sync_enabled'] ?? false),
            'automatic_inbound_sync_enabled' => (bool) ($config['automatic_inbound_sync_enabled'] ?? false),
            'sync_mode' => $config['sync_mode'] ?? (($config['two_way_sync_enabled'] ?? false) ? 'two_way' : 'pull_only'),
            'last_pull_summary' => $config['last_sync_summary'] ?? null,
            'last_push_summary' => $config['last_push_summary'] ?? null,
        ];
    }
}
