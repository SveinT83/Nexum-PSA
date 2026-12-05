<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\ClientSite;
use App\Models\Clients\ClientUser;
use App\Models\Core\User;
use App\Models\Tech\Work\Assets\Asset;
use App\Modules\Asset\Support\AssetSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class AgentAssetRecords
{
    public static function definitions(): array
    {
        $base = ['permission' => 'asset.view', 'pack' => 'operations'];
        $lookup = ['client_id' => 'id', 'after' => 'cursor?', 'limit' => 'limit?', 'q' => 'query?'];

        return [
            'nexum.assets.context' => $base + [
                'description' => 'Read the current asset type, status and classification choices for one granted customer asset.',
                'fields' => ['client_id' => 'id', 'record_id' => 'id'],
            ],
            'nexum.assets.site_options' => $base + [
                'description' => 'Find site names and IDs for this customer before assigning an asset to a site. Use next_after for the next page.',
                'fields' => $lookup,
            ],
            'nexum.assets.owner_options' => $base + [
                'description' => 'Find customer owner names and IDs for this customer before assigning an asset. Use next_after for the next page.',
                'fields' => $lookup,
            ],
        ];
    }

    public static function scope(Builder $query, int $client): Builder
    {
        return $query->where('assets.client_id', $client)
            ->where(fn (Builder $asset) => $asset->whereNull('work_context_id')
                ->orWhereHas('workContext', fn (Builder $context) => $context->where('type', 'client')->where('client_id', $client)))
            ->where(fn (Builder $asset) => $asset->whereNull('site_id')
                ->orWhereHas('site', fn (Builder $site) => $site->where('client_id', $client)))
            ->where(fn (Builder $asset) => $asset->whereNull('user_id')
                ->orWhereHas('user.site', fn (Builder $site) => $site->where('client_id', $client)));
    }

    public static function asset(int $client, int $id): Asset
    {
        return self::scope(Asset::query(), $client)->findOrFail($id);
    }

    public static function read(string $name, array $args, User $actor): array
    {
        $client = (int) $args['client_id'];
        if ($name === 'nexum.assets.context') {
            $asset = self::asset($client, (int) $args['record_id']);
            $settings = app(AssetSettings::class);

            return [
                'asset_id' => $asset->id,
                'client_id' => $asset->client_id,
                'site_id' => $asset->site_id,
                'type' => $asset->type,
                'status' => $asset->status,
                'types' => $settings->typeOptions($asset->type),
                'statuses' => $settings->statusOptions($asset->status),
                'ip_types' => $settings->ipTypeOptions(),
                'sensitivity_levels' => Asset::SENSITIVITY_LEVELS,
                'criticality_levels' => Asset::CRITICALITY_LEVELS,
            ];
        }

        $query = match ($name) {
            'nexum.assets.site_options' => ClientSite::query()->where('client_id', $client),
            'nexum.assets.owner_options' => ClientUser::query()->whereHas('site', fn (Builder $site) => $site->where('client_id', $client)),
            default => abort(404),
        };

        return AgentRecordPage::read($query, ['name'], $args, static fn (Model $record): array => $record->only(['id', 'name']));
    }
}
