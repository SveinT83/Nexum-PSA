<?php

namespace App\Modules\Report\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Route;
use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ReportApiEndpointMetadata', type: 'object', required: ['method', 'uri_template', 'abilities', 'permissions'], properties: [
    new OA\Property(property: 'method', type: 'string'),
    new OA\Property(property: 'uri_template', type: 'string'),
    new OA\Property(property: 'abilities', type: 'array', items: new OA\Items(type: 'string')),
    new OA\Property(property: 'permissions', type: 'array', items: new OA\Items(type: 'string')),
    new OA\Property(property: 'parameters', type: 'array', items: new OA\Items(type: 'string')),
    new OA\Property(property: 'runtime', type: 'string'),
], additionalProperties: false)]
#[OA\Schema(schema: 'ReportMetadata', type: 'object', required: ['key', 'api_endpoints', 'title', 'description', 'domain', 'permission', 'icon', 'tags', 'ui_route_name', 'ui_url', 'links'], properties: [
    new OA\Property(property: 'key', type: 'string'),
    new OA\Property(property: 'api_endpoints', type: 'array', items: new OA\Items(ref: '#/components/schemas/ReportApiEndpointMetadata')),
    new OA\Property(property: 'title', type: 'string'),
    new OA\Property(property: 'description', type: 'string'),
    new OA\Property(property: 'domain', type: 'string'),
    new OA\Property(property: 'permission', type: 'string'),
    new OA\Property(property: 'icon', type: 'string'),
    new OA\Property(property: 'tags', type: 'array', items: new OA\Items(type: 'string')),
    new OA\Property(property: 'ui_route_name', type: 'string'),
    new OA\Property(property: 'ui_url', type: 'string', nullable: true),
    new OA\Property(property: 'links', type: 'object', required: ['self'], properties: [new OA\Property(property: 'self', type: 'string')], additionalProperties: false),
], additionalProperties: false)]
class ReportResource extends JsonResource
{
    /*
    |--------------------------------------------------------------------------
    | Report discovery payload
    |--------------------------------------------------------------------------
    |
    | Report entries describe available reports and their owning domain. The
    | detail calculation is deliberately not embedded here because each domain
    | owns its own query rules and filters.
    |
    */
    public function toArray(Request $request): array
    {
        return [
            'key' => $this->key,
            'api_endpoints' => $this->apiEndpoints,
            'title' => $this->title,
            'description' => $this->description,
            'domain' => $this->domain,
            'permission' => $this->permission,
            'icon' => $this->icon,
            'tags' => $this->tags,
            'ui_route_name' => $this->routeName,
            'ui_url' => Route::has($this->routeName) ? route($this->routeName) : null,
            'links' => [
                'self' => route('api.v1.reports.show', ['reportKey' => $this->key]),
            ],
        ];
    }
}
