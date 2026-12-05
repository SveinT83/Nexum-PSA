<?php

namespace App\Modules\Integration\Support;

use App\Models\Knowledge\Article;
use App\Models\Knowledge\ArticleBookStackSyncState;
use App\Models\System\Integrations\Integration;
use App\Modules\Knowledge\Controllers\Api\V1\KnowledgeWorkspaceController;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as GrantQuery;
use Illuminate\Http\Request;
use stdClass;

final class AgentKnowledgeBookStackStatus
{
    public const PACKAGE = 'knowledge_bookstack_status';

    public const TOOL = 'nexum.knowledge.bookstack_status';

    private const PATH = '/api/v1/knowledge/articles/{article}/book-stack';

    public static function definitions(): array
    {
        return [self::TOOL => ['pack' => self::PACKAGE, 'permission' => 'knowledge.view', 'principal_kinds' => ['employee'],
            'nativeAuthorization' => true, 'fields' => ['client_id' => 'id', 'article_id' => 'id'],
            'description' => 'Read the BookStack sync status stored by Nexum for an explicitly granted customer article. The link is returned for a proven same-customer outbound sync on the configured BookStack server. Requires a Nexum API token with knowledge.read.']];
    }

    public static function operation(): array
    {
        return ['method' => 'GET', 'path' => self::PATH, 'routeName' => 'api.v1.knowledge.syncState',
            'action' => KnowledgeWorkspaceController::class.'@syncState', 'permission' => 'knowledge.view',
            'nativeAbilities' => ['knowledge.read'], 'principalKinds' => ['employee'],
            'parameters' => [['in' => 'path', 'name' => 'article', 'required' => true]]];
    }

    public static function nativeOperations(): array
    {
        return [self::TOOL => ['method' => 'GET', 'path' => self::PATH, 'parity' => ['status' => 'partial',
            'evidence' => 'Calls the original Knowledge sync-state route with the same employee’s native token. Only proven same-customer local or outbound state is exposed; revision IDs, conflict text, and unrelated provider data are omitted.']]];
    }

    public static function grants(stdClass $principal): GrantQuery
    {
        return AgentAccessIdentity::grants($principal)->where('tool', self::TOOL)->where('object_id', '>', 0);
    }

    /** Recheck the named grant and the sole current customer audience under lock. */
    public static function authorize(Request $request, array $args): Article
    {
        $principal = app(AgentAccessIdentity::class)->require($request, lock: true);
        $client = (int) $args['client_id'];
        $article = (int) $args['article_id'];
        abort_unless(AgentNativeOrganizationExecutor::canInvoke($request, $principal, self::operation())
            && self::grants($principal)->where('client_id', $client)->where('object_id', $article)->lockForUpdate()->first(), 403);

        return AgentKnowledgeArticles::article($client, $article, true);
    }

    public static function project(Article $article, array $body): array
    {
        $data = $body['data'] ?? [];
        abort_unless(($data['article_id'] ?? null) === $article->id, 404);
        $state = $article->bookStackSyncState;
        $externalId = $state?->external_id;
        $shared = $article->revisions()->where(function (Builder $revision) use ($article, $externalId): void {
            $revision->whereNull('client_scope_id')->orWhere('client_scope_id', '!=', $article->client_scope_id)
                ->orWhere('visibility', '!=', 'client-wide')->orWhereNotNull('ticket_id')->orWhereNotNull('documentation_request_id')
                ->orWhere('origin', 'book_stack')->orWhereNotIn('source_system', ['nexum', 'book_stack'])
                ->orWhere(fn (Builder $source) => $source->where('source_system', 'book_stack')
                    ->where(fn (Builder $page) => $page->whereNull('source_id')->orWhere('source_id', '!=', $externalId)
                        ->orWhereNull('source_type')->orWhere('source_type', '!=', 'page')));
        })->exists();
        abort_if($shared, 404);

        $syncStatus = $data['sync_status'] ?? null;
        if ($state === null) {
            abort_unless($article->source_system === null && $article->source_id === null && $article->source_url === null
                && ($data['state'] ?? null) === null && in_array($syncStatus, [null, 'local', 'pending_push'], true), 404);

            return ['data' => ['article_id' => $article->id, 'sync_status' => $syncStatus, 'state' => null]];
        }

        self::assertOutboundBinding($article, $state);
        $recorded = $data['state'] ?? [];
        abort_unless(($recorded['external_id'] ?? null) === $state->external_id && ($recorded['status'] ?? null) === $state->status
            && ($recorded['last_synced_revision_id'] ?? null) === $state->last_synced_revision_id
            && in_array($syncStatus, ['synced', 'pending_push', 'conflict'], true), 404);

        return ['data' => ['article_id' => $article->id, 'sync_status' => $syncStatus,
            'state' => ['status' => $state->status, 'last_direction' => $state->last_direction, 'last_synced_at' => $state->last_synced_at->toISOString(),
                'external_url' => self::bookStackLink($article, $state, $recorded['external_url'] ?? null)]]];
    }

    private static function assertOutboundBinding(Article $article, ArticleBookStackSyncState $state): void
    {
        abort_unless($article->source_system === 'book_stack' && $article->source_type === 'page' && $state->external_type === 'page'
            && is_string($state->external_id) && preg_match('/\A[1-9][0-9]{0,18}\z/D', $state->external_id)
            && $article->source_id === $state->external_id && $state->origin === 'nexum' && $state->last_direction === 'outbound'
            && is_string($article->source_checksum) && is_string($state->last_synced_remote_hash)
            && preg_match('/\A[a-f0-9]{64}\z/D', $state->last_synced_remote_hash)
            && hash_equals($state->last_synced_remote_hash, $article->source_checksum)
            && $state->last_synced_at && $state->last_synced_revision_id > 0
            && in_array($state->status, [ArticleBookStackSyncState::STATUS_SYNCED, ArticleBookStackSyncState::STATUS_PENDING_OUTBOUND,
                ArticleBookStackSyncState::STATUS_RESOLVING_OUTBOUND, ArticleBookStackSyncState::STATUS_CONFLICT], true), 404);

        $revisions = $article->revisions();
        // A native local revision predates the remote binding. An imported BookStack baseline is insufficient.
        abort_unless((clone $revisions)->where('revision_number', 1)->whereNull('source_system')->whereNull('source_id')->exists(), 404);
        $tracked = array_values(array_unique(array_filter([$state->last_synced_revision_id, $state->pending_revision_id, $state->candidate_revision_id])));
        abort_unless((clone $revisions)->whereIn('id', $tracked)->count() === count($tracked), 404);
        $synced = $revisions->findOrFail($state->last_synced_revision_id, ['id', 'content_hash']);
        abort_unless(is_string($state->last_synced_local_hash) && hash_equals($synced->content_hash, $state->last_synced_local_hash), 404);
    }

    private static function bookStackLink(Article $article, ArticleBookStackSyncState $state, mixed $link): ?string
    {
        if (! is_string($link) || $link !== $article->source_url || $link !== $state->external_url) {
            return null;
        }
        $server = Integration::query()->where('type', 'book_stack')->value('server');
        if (! is_string($server) || ! filter_var($server, FILTER_VALIDATE_URL)) {
            return null;
        }
        $base = rtrim($server, '/');
        $origin = parse_url($base);
        if (($origin['scheme'] ?? null) !== 'https' || empty($origin['host']) || isset($origin['user']) || isset($origin['pass'])
            || isset($origin['query']) || isset($origin['fragment']) || ! str_starts_with($link, $base.'/')) {
            return null;
        }
        $path = substr($link, strlen($base));
        if ($path === '/link/'.$state->external_id) {
            return $link;
        }
        $snapshot = $state->remote_snapshot ?? [];
        if ((string) ($snapshot['id'] ?? '') !== $state->external_id) {
            return null;
        }
        $bookSlug = data_get($snapshot, 'book.slug');
        if (! is_string($bookSlug) && isset($snapshot['book_id'])) {
            $book = $article->knowledgeBook()->where('source_system', 'book_stack')->where('source_id', (string) $snapshot['book_id'])
                ->first(['source_payload']);
            $bookSlug = data_get($book?->source_payload, 'slug');
        }
        $pageSlug = $snapshot['slug'] ?? null;

        return is_string($bookSlug) && is_string($pageSlug) && $path === '/books/'.$bookSlug.'/page/'.$pageSlug
            && preg_match('~\A/books/[A-Za-z0-9_-]+/page/[A-Za-z0-9_-]+\z~D', $path)
            ? $link : null;
    }
}
