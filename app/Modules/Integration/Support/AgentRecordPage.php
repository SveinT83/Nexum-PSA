<?php

namespace App\Modules\Integration\Support;

use Illuminate\Database\Eloquent\Builder;

final class AgentRecordPage
{
    /** @param list<string> $searchable Fixed, server-owned column names. */
    public static function read(Builder $query, array $searchable, array $args, callable $project): array
    {
        $limit = (int) ($args['limit'] ?? 25);
        $descending = ($args['direction'] ?? 'asc') === 'desc';
        if (isset($args['after'])) {
            $query->where('id', $descending ? '<' : '>', (int) $args['after']);
        }
        if (isset($args['q'])) {
            $needle = '%'.strtr($args['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $grammar = $query->getQuery()->getGrammar();
            $query->where(function (Builder $group) use ($searchable, $needle, $grammar): void {
                foreach ($searchable as $column) {
                    $group->orWhereRaw($grammar->wrap($column)." LIKE ? ESCAPE '!'", [$needle]);
                }
            });
        }
        $rows = $query->orderBy('id', $descending ? 'desc' : 'asc')->limit($limit + 1)->get();
        $page = $rows->take($limit);

        return ['items' => $page->map($project)->values()->all(), 'next_after' => $rows->count() > $limit ? $page->last()->id : null];
    }
}
