<?php

namespace App\Modules\Integration\Support;

use App\Modules\Integration\Controllers\Api\V1\BookStackSyncController;
use Illuminate\Support\Arr;

final class AgentBookStackProjection
{
    public static function matches(array $operation): bool
    {
        $prefix = 'api.v1.integrations.book-stack.';
        $name = $operation['routeName'] ?? '';
        if (! str_starts_with($name, $prefix)) {
            return false;
        }
        $handler = substr($name, strlen($prefix));
        $read = $handler === 'status';

        return in_array($handler, ['status', 'test', 'pull', 'push'], true)
            && ($operation['method'] ?? null) === ($read ? 'GET' : 'POST')
            && ($operation['path'] ?? null) === '/api/v1/integrations/book-stack/'.$handler
            && ($operation['action'] ?? null) === BookStackSyncController::class.'@'.$handler
            && ($operation['nativeAbilities'] ?? null) === [$read ? 'integration.bookstack.read' : 'integration.bookstack.run']
            && ($operation['permission'] ?? null) === 'integration.bookstack_manage';
    }

    public static function body(array $operation, mixed $body): mixed
    {
        if (! self::matches($operation) || ! is_array($body['data'] ?? null)) {
            return $body;
        }
        $data = $body['data'];
        if (in_array($operation['routeName'], ['api.v1.integrations.book-stack.pull', 'api.v1.integrations.book-stack.push'], true)) {
            return ['data' => ['summary' => self::summary($data['summary'] ?? null),
                'status' => self::status(is_array($data['status'] ?? null) ? $data['status'] : [])]];
        }

        return ['data' => self::status($data)];
    }

    private static function status(array $data): array
    {
        return [
            'configured' => (bool) ($data['configured'] ?? false),
            'active' => (bool) ($data['active'] ?? false),
            'server' => self::serverOrigin($data['server'] ?? null),
            'is_healthy' => (bool) ($data['is_healthy'] ?? false),
            'last_error' => isset($data['last_error']) ? self::error($data['last_error']) : null,
            'last_error_at' => self::timestamp($data['last_error_at'] ?? null),
            'last_sync_at' => self::timestamp($data['last_sync_at'] ?? null),
            'last_pull_at' => self::timestamp($data['last_pull_at'] ?? null),
            'last_push_at' => self::timestamp($data['last_push_at'] ?? null),
            'sync_interval_minutes' => filter_var($data['sync_interval_minutes'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1440]]) ?: null,
            'two_way_sync_enabled' => (bool) ($data['two_way_sync_enabled'] ?? false),
            'automatic_inbound_sync_enabled' => (bool) ($data['automatic_inbound_sync_enabled'] ?? false),
            'sync_mode' => match ($data['sync_mode'] ?? null) {
                'two_way' => 'two_way',
                'pull_only' => 'pull_only',
                default => ($data['two_way_sync_enabled'] ?? false) ? 'two_way' : 'pull_only',
            },
            'last_pull_summary' => self::summary($data['last_pull_summary'] ?? null),
            'last_push_summary' => self::summary($data['last_push_summary'] ?? null),
        ];
    }

    private static function error(mixed $message): string
    {
        return app(BookStackSyncErrorSanitizer::class)->message(is_string($message) ? $message : '');
    }

    private static function summary(mixed $summary): ?array
    {
        if (! is_array($summary)) {
            return null;
        }

        $counts = array_filter(Arr::only($summary, ['created', 'updated', 'skipped', 'candidates', 'conflicts', 'remote_deleted',
            'failed', 'total', 'rate_limited', 'shelves', 'books', 'chapters', 'pages']), static fn ($count): bool => is_int($count) && $count >= 0);
        if (is_array($summary['errors'] ?? null)) {
            $counts['errors'] = array_map(self::error(...), array_values($summary['errors']));
        }

        return $counts;
    }

    private static function serverOrigin(mixed $server): ?string
    {
        $parts = is_string($server) ? parse_url($server) : false;
        if (! $parts || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }
        $host = $parts['host'];
        if (! preg_match('/\A[a-z0-9][a-z0-9.-]{0,252}\z/Di', $host) && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }

        return $parts['scheme'].'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    private static function timestamp(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/D', $value) ? $value : null;
    }
}
