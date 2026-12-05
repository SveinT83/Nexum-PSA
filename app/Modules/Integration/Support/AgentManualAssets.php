<?php

namespace App\Modules\Integration\Support;

use App\Models\Tech\Work\Assets\Asset;
use App\Modules\Asset\Actions\SaveManualAsset;
use App\Modules\Asset\Controllers\Api\V1\AssetWorkspaceController;
use App\Modules\Asset\Support\AssetApiAccess;
use App\Modules\Asset\Support\AssetInput;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use stdClass;

final class AgentManualAssets
{
    public const CREATE = 'nexum.assets.create';
    public const UPDATE = 'nexum.assets.update';
    public const FIELDS = 'nexum.assets.manual_fields';
    public const GUIDE = 'nexum.assets.guide';

    private const BASE = ['pack' => 'asset_maintenance', 'principal_kinds' => ['employee']];

    public static function reads(): array
    {
        return [
            self::FIELDS => self::BASE + ['permission' => 'asset.view', 'description' => 'Read editable inventory fields and current revision for one customer asset.',
                'fields' => ['client_id' => 'id', 'asset_id' => 'id']],
            self::GUIDE => self::BASE + ['permission' => 'asset.view', 'description' => 'Read the native Asset workflow guide for maintaining customer inventory.',
                'fields' => ['client_id' => 'id']],
        ];
    }

    public static function commands(): array
    {
        $fields = ['type' => 'site_text?', 'status' => 'nullable_quote_title?', 'location_id' => 'nullable_id?', 'owner_id' => 'nullable_id?',
            'ip_type' => 'site_text?', 'ip_address' => 'nullable_quote_title?', 'sensitivity_level' => 'nullable_quote_title?',
            'criticality_level' => 'nullable_quote_title?', 'vendor' => 'nullable_quote_title?', 'model' => 'nullable_quote_title?',
            'serial_number' => 'nullable_quote_title?', 'mac_address' => 'nullable_quote_title?', 'hostname' => 'nullable_quote_title?'];

        return [
            self::CREATE => self::BASE + ['permission' => 'asset.create', 'description' => 'Register a manual asset for the selected customer. Location and owner refer to that customer. Omitted classifications use the current Asset defaults.',
                'fields' => ['name' => 'site_text'] + $fields],
            self::UPDATE => self::BASE + ['permission' => 'asset.update', 'description' => 'Update the supplied inventory fields on an existing asset. Use its current revision. Null clears an optional field, and omitted values stay as recorded.',
                'fields' => ['asset_id' => 'id', 'expected_revision' => 'revision', 'name' => 'site_text?'] + $fields],
        ];
    }

    public static function nativeOperations(): array
    {
        $path = '/api/v1/assets';
        $scope = ['status' => 'partial', 'evidence' => 'Current employee and customer grant. Native manual inventory fields and ownership validation, without provider enrichment or customer transfers.'];
        return [
            self::CREATE => ['method' => 'POST', 'path' => $path, 'parity' => $scope],
            self::UPDATE => array_map(fn ($method) => ['method' => $method, 'path' => $path.'/{asset}', 'parity' => $scope], ['PUT', 'PATCH']),
            self::FIELDS => ['method' => 'GET', 'path' => $path.'/{asset}', 'parity' => $scope],
            self::GUIDE => ['method' => 'GET', 'path' => $path.'/docs', 'parity' => ['status' => 'verified',
                'evidence' => 'AgentManualAssetsTest compares the full native documentation response with the direct tool.']],
        ];
    }

    public static function read(string $name, array $args, Request $request): array
    {
        AssetApiAccess::actor('asset.view');
        if ($name === self::GUIDE) {
            $native = Request::create('/api/v1/assets/docs');
            $native->setUserResolver($request->getUserResolver());

            return app(AssetWorkspaceController::class)->docs($native);
        }

        return self::fields(AgentAssetRecords::asset($args['client_id'], $args['asset_id']));
    }

    public static function fields(Asset $asset): array
    {
        return $asset->only(['id', ...SaveManualAsset::FIELDS]) + ['revision' => trim(AssetInput::revision($asset->getAttributes()), '"')];
    }

    public static function execute(string $tool, array $args, Request $request): Asset
    {
        AssetApiAccess::actor(self::commands()[$tool]['permission']);
        DB::table('asset_api_mutex')->where('id', 1)->lockForUpdate()->firstOrFail();
        $updating = $tool === self::UPDATE;
        $asset = $updating ? AgentAssetRecords::scope(Asset::query(), $args['client_id'])->lockForUpdate()->findOrFail($args['asset_id']) : null;
        $input = Arr::except($args, ['client_id', 'asset_id', 'expected_revision']);
        abort_if($updating && $input === [], 422, 'Supply at least one inventory field.');
        foreach (['location_id' => 'site_id', 'owner_id' => 'user_id'] as $source => $destination) {
            if (array_key_exists($source, $input)) {
                $input[$destination] = $input[$source];
                unset($input[$source]);
            }
        }
        $input['client_id'] = $args['client_id'];
        $native = Request::create('/api/v1/assets', $updating ? 'PATCH' : 'POST', $input);
        $native->setUserResolver($request->getUserResolver());
        if ($updating) {
            $native->headers->set('If-Match', '"'.$args['expected_revision'].'"');
        }

        return app(SaveManualAsset::class)->handle($native, $asset, api: true);
    }

    public static function checkReceipt(stdClass $principal, stdClass $receipt, array $result): void
    {
        AssetApiAccess::actor(self::commands()[$receipt->tool]['permission']);
        abort_unless(AgentAccessIdentity::allows($principal, $receipt->tool, $receipt->client_id, $receipt->scope_object_id), 403);
        AgentAssetRecords::asset($receipt->client_id, $result['object_id']);
    }
}
