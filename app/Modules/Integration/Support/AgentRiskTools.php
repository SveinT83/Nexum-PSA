<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Risk\RiskAssessment;
use App\Models\Risk\RiskItem;
use App\Models\Risk\RiskItemUpdate;
use App\Modules\Risk\Actions\ApproveRiskAssessment;
use App\Modules\Risk\Actions\RenderRiskPdf;
use App\Modules\Risk\Actions\StoreRiskAssessment;
use App\Modules\Risk\Actions\StoreRiskItem;
use App\Modules\Risk\Actions\StoreRiskItemUpdate;
use App\Modules\Risk\Actions\UpdateRiskAssessment;
use App\Modules\Risk\Actions\UpdateRiskItem;
use App\Modules\Risk\Resources\Api\V1\RiskAssessmentResource;
use App\Modules\Risk\Resources\Api\V1\RiskItemResource;
use App\Modules\Risk\Resources\Api\V1\RiskItemUpdateResource;
use App\Modules\Risk\Support\RiskMutex;
use App\Modules\Risk\Support\RiskPayload;
use App\Modules\Risk\Support\RiskPolicy;
use App\Modules\Risk\Support\RiskRead;
use App\Modules\Risk\Support\RiskRevision;
use App\Modules\Risk\Support\RiskSettings;
use App\Modules\Taxonomy\Models\Category;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\InputBag;

final class AgentRiskTools
{
    public const PACKAGE = 'risk';

    private const EMPLOYEE = ['pack' => self::PACKAGE, 'principal_kinds' => ['employee']];

    private const ASSESSMENT = ['risk_assessment_id' => 'id'];

    private const ITEM = ['risk_item_id' => 'id'];

    private const UPDATE = ['risk_update_id' => 'id'];

    private const PDF_SIZE_LIMIT = 192 * 1024;

    private const RESULT_TARGETS = [
        'nexum.risk.create_assessment' => 'risk_assessment_id',
        'nexum.risk.update_assessment' => 'risk_assessment_id',
        'nexum.risk.approve_assessment' => 'risk_assessment_id',
        'nexum.risk.create_item' => 'risk_item_id',
        'nexum.risk.update_item' => 'risk_item_id',
        'nexum.risk.add_item_update' => 'risk_update_id',
    ];

    public static function reads(): array
    {
        $base = ['permission' => 'risk.view'] + self::EMPLOYEE;
        $client = ['client_id' => 'id'];
        $page = ['after' => 'cursor?', 'limit' => 'limit?'];

        return [
            'nexum.risk.context' => $base + ['description' => 'Read native assessment and item defaults and allowed values for the granted customer.', 'fields' => $client],
            'nexum.risk.customer' => $base + ['description' => 'Verify the active customer and name for a granted risk assessment workflow.', 'fields' => $client],
            'nexum.risk.categories' => $base + ['description' => 'Find native risk category IDs for this granted customer. Use next_after to continue.', 'fields' => $client + $page + ['q' => 'query?']],
            'nexum.risk.assessments' => $base + ['description' => 'List assessments belonging to the granted customer. Use next_after to continue.', 'fields' => $client + $page + ['q' => 'query?', 'status' => 'risk_assessment_filter?']],
            'nexum.risk.assessment' => $base + ['description' => 'Read the full native assessment and current revision for a granted customer assessment.', 'fields' => $client + self::ASSESSMENT],
            'nexum.risk.assessment_context' => $base + ['description' => 'Read conditions and the current revision for a granted risk assessment.', 'fields' => $client + self::ASSESSMENT],
            'nexum.risk.assessment_pdf' => $base + ['description' => 'Download the native PDF for the granted assessment as base64. Returns the file size and SHA-256 digest. The direct transfer limit is 192 KiB.', 'fields' => $client + self::ASSESSMENT],
            'nexum.risk.items' => $base + ['description' => 'List items under the granted risk assessment. Use next_after to continue.', 'fields' => $client + self::ASSESSMENT + $page],
            'nexum.risk.item' => $base + ['description' => 'Read a granted risk item including its recorded history and revision.', 'fields' => $client + self::ITEM],
            'nexum.risk.item_context' => $base + ['description' => 'Read the revision and fields governed by history for a granted risk item.', 'fields' => $client + self::ITEM],
            'nexum.risk.item_updates' => $base + ['description' => 'Read the update history of the granted risk item in ID order. Use next_after to continue.', 'fields' => $client + self::ITEM + $page],
            'nexum.risk.item_update' => $base + ['description' => 'Read one granted update and revision from a risk item history.', 'fields' => $client + self::UPDATE],
        ];
    }

    public static function commands(): array
    {
        $revision = ['expected_revision' => 'revision'];
        $classification = ['description' => 'nullable_note?', 'recommended_actions' => 'nullable_note?', 'conclusion' => 'nullable_note?',
            'category_id' => 'nullable_id?', 'next_review_at' => 'nullable_date?'];
        $scoring = ['likelihood' => 'risk_score?', 'impact' => 'risk_score?', 'status' => 'risk_item_status?'];

        return [
            'nexum.risk.create_assessment' => ['permission' => 'risk.create'] + self::EMPLOYEE + [
                'description' => 'Start a customer risk assessment under the granted customer. Use the native initial states and keep the key for the committed receipt.',
                'fields' => ['title' => 'site_text', 'description' => 'nullable_note?', 'status' => 'risk_initial_status?'],
            ],
            'nexum.risk.update_assessment' => ['permission' => 'risk.update'] + self::EMPLOYEE + [
                'description' => 'Update title or description on a granted assessment using its current revision. It stays with the same customer.',
                'fields' => self::ASSESSMENT + $revision + ['title' => 'site_text?', 'description' => 'nullable_note?'],
            ],
            'nexum.risk.approve_assessment' => ['permission' => 'risk.view'] + self::EMPLOYEE + [
                'description' => 'Approve the current risk assessment as the requesting employee. Nexum requires at least one item, with each item mitigated or accepted.',
                'fields' => self::ASSESSMENT + $revision,
            ],
            'nexum.risk.create_item' => ['permission' => 'risk.update'] + self::EMPLOYEE + [
                'description' => 'Add an item and its initial history row to the granted assessment using the current assessment revision.',
                'fields' => self::ASSESSMENT + $revision + ['title' => 'site_text'] + $classification + $scoring,
            ],
            'nexum.risk.update_item' => ['permission' => 'risk.update'] + self::EMPLOYEE + [
                'description' => 'Edit item details using the current revision. Nexum checks the original creator or Superuser. Record score or status changes as an update.',
                'fields' => self::ITEM + $revision + ['title' => 'site_text?'] + $classification + $scoring,
            ],
            'nexum.risk.add_item_update' => ['permission' => 'risk.view'] + self::EMPLOYEE + [
                'description' => 'Record an update on the granted item using its current revision. The native action preserves prior history and recalculates the current score.',
                'fields' => self::ITEM + $revision + ['note' => 'note', 'status' => 'risk_item_status', 'likelihood' => 'risk_nullable_score?',
                    'impact' => 'risk_nullable_score?', 'next_review_at' => 'nullable_date?'],
            ],
        ];
    }

    public static function nativeOperations(): array
    {
        $base = '/api/v1/risk';
        $assessment = $base.'/assessments/{assessment}';
        $item = $base.'/items/{item}';
        $routes = [
            'nexum.risk.context' => ['GET', $base.'/context', 'Customer-bound defaults, valid values and constraints.'],
            'nexum.risk.customer' => ['GET', $base.'/context/clients', 'Matches only the granted customer.'],
            'nexum.risk.categories' => ['GET', $base.'/context/categories', 'Native category lookup with a customer grant and cursor paging.'],
            'nexum.risk.assessments' => ['GET', $base.'/assessments', 'Full Risk assessment row projection, bounded to one customer and using cursor paging.'],
            'nexum.risk.assessment' => ['GET', $assessment, 'Native assessment projection with explicit same-customer context and employee permission.'],
            'nexum.risk.assessment_context' => ['GET', $assessment.'/context', 'Native defaults, record revision and current sign-off conditions under employee and customer grants.'],
            'nexum.risk.assessment_pdf' => ['GET', $assessment.'/pdf', 'Native PDF bound to the granted customer in the fresh snapshot, with bounded direct base64 transfer and no remote asset loading.'],
            'nexum.risk.items' => ['GET', $assessment.'/items', 'Native item projections under the granted assessment with cursor paging.'],
            'nexum.risk.item' => ['GET', $item, 'Native item projection with same-customer and employee scope.'],
            'nexum.risk.item_context' => ['GET', $item.'/context', 'Native defaults, item revision and history-locked fields.'],
            'nexum.risk.item_updates' => ['GET', $item.'/updates', 'Native update projections under the granted item with cursor paging.'],
            'nexum.risk.item_update' => ['GET', $base.'/updates/{update}', 'Native update readback follows the current parent back to the granted customer.'],
            'nexum.risk.create_assessment' => ['POST', $base.'/assessments', 'Native creation and projection limited to the granted active customer.'],
            'nexum.risk.update_assessment' => ['PATCH', $assessment, 'Native metadata edits and saved projection with customer/work context fixed.'],
            'nexum.risk.approve_assessment' => ['POST', $assessment.'/approve', 'Active employee sign-off with native completeness checks, required revision and operation grant.'],
            'nexum.risk.create_item' => ['POST', $assessment.'/items', 'Native item and history creation under a granted assessment, with immediate readback.'],
            'nexum.risk.update_item' => ['PATCH', $item, 'Native creator and historical-scoring checks with immediate readback.'],
            'nexum.risk.add_item_update' => ['POST', $item.'/updates', 'Native actor-attributed history and revised item state with immediate readback.'],
        ];

        $operations = array_map(static fn (array $route): array => ['method' => $route[0], 'path' => $route[1],
            'parity' => ['status' => 'partial', 'evidence' => $route[2]]], $routes);
        foreach (['nexum.risk.update_assessment', 'nexum.risk.update_item'] as $tool) {
            $patch = $operations[$tool];
            $operations[$tool] = [$patch, array_replace($patch, ['method' => 'PUT'])];
        }

        return $operations;
    }

    public static function read(string $tool, array $args, Request $request): array
    {
        self::actor($request, 'risk.view');
        $client = (int) $args['client_id'];
        $assessment = isset($args['risk_assessment_id']) ? self::scope('risk_assessment_id', $client, (int) $args['risk_assessment_id']) : null;
        $item = isset($args['risk_item_id']) ? self::scope('risk_item_id', $client, (int) $args['risk_item_id']) : null;

        return match ($tool) {
            'nexum.risk.context' => self::context(),
            'nexum.risk.customer' => ['data' => Client::query()->where('active', true)->findOrFail($client)->only(['id', 'name'])],
            'nexum.risk.categories' => AgentRecordPage::read(self::categories(), ['name'], $args,
                static fn (Category $category): array => $category->only(['id', 'name', 'type'])),
            'nexum.risk.assessments' => AgentRecordPage::read(
                RiskAssessment::query()->forCustomer($client)->with(['client', 'workContext', 'items'])
                    ->when(isset($args['status']), fn (Builder $query) => $query->where('status', $args['status'])),
                ['title', 'description'], $args, static fn (RiskAssessment $record): array => (new RiskAssessmentResource($record))->resolve($request)),
            'nexum.risk.assessment' => ['data' => self::readback($assessment, $request)],
            'nexum.risk.assessment_context' => self::context($assessment),
            'nexum.risk.assessment_pdf' => self::pdf($assessment, $client),
            'nexum.risk.items' => AgentRecordPage::read($assessment->items()->getQuery()->with(['category', 'assessment']), [], $args,
                static fn (RiskItem $record): array => (new RiskItemResource($record))->resolve($request)),
            'nexum.risk.item' => ['data' => self::readback($item, $request)],
            'nexum.risk.item_context' => self::context($item),
            'nexum.risk.item_updates' => AgentRecordPage::read($item->updates()->getQuery()->reorder(), [], $args,
                static fn (RiskItemUpdate $update): array => (new RiskItemUpdateResource($update))->resolve($request)),
            'nexum.risk.item_update' => ['data' => self::readback(self::scope('risk_update_id', $client, (int) $args['risk_update_id']), $request)],
        };
    }

    public static function execute(string $tool, array $args, Request $request): Model
    {
        self::actor($request, self::commands()[$tool]['permission']);

        return app(RiskMutex::class)->run(function () use ($tool, $args, $request): Model {
            $client = (int) $args['client_id'];
            $payload = Arr::except($args, ['client_id', 'expected_revision', 'risk_assessment_id', 'risk_item_id']);
            $sub = clone $request;
            $sub->query = new InputBag();
            $sub->setJson(new InputBag($payload));
            if ($tool === 'nexum.risk.create_assessment') {
                $sub->merge(['scope' => 'client', 'client_id' => $client]);

                return app(StoreRiskAssessment::class)->handle(RiskPayload::assessment($sub, true));
            }
            $field = isset($args['risk_assessment_id']) ? 'risk_assessment_id' : 'risk_item_id';
            $target = self::scope($field, $client, (int) $args[$field]);
            $sub->headers->set('If-Match', $args['expected_revision']);
            RiskRevision::check($sub, $target, true);
            if ($tool === 'nexum.risk.approve_assessment') {
                abort_unless(app(ApproveRiskAssessment::class)->handle($target), 409, 'Every item must be mitigated or accepted, and at least one item is required.');

                return $target->refresh();
            }

            return match ($tool) {
                'nexum.risk.update_assessment' => app(UpdateRiskAssessment::class)->handle($target, RiskPayload::assessment($sub, false, $target)),
                'nexum.risk.create_item' => app(StoreRiskItem::class)->handle($target, RiskPayload::item($sub, true)),
                'nexum.risk.update_item' => app(UpdateRiskItem::class)->handle($target, RiskPayload::item($sub, false), $target->updates()->exists()),
                'nexum.risk.add_item_update' => app(StoreRiskItemUpdate::class)->handle($target, RiskPayload::history($sub)),
            };
        });
    }

    public static function readback(Model $record, Request $request): array
    {
        return match (true) {
            $record instanceof RiskAssessment => (new RiskAssessmentResource(RiskRead::assessment($record)))->resolve($request),
            $record instanceof RiskItem => (new RiskItemResource(RiskRead::item($record)))->resolve($request),
            $record instanceof RiskItemUpdate => (new RiskItemUpdateResource($record))->resolve($request),
        };
    }

    public static function authorizeReplay(string $tool, int $client, array $result, Request $request): void
    {
        self::actor($request, self::commands()[$tool]['permission']);
        $record = self::scope(self::RESULT_TARGETS[$tool], $client, (int) $result['object_id']);
        if ($tool === 'nexum.risk.update_item') {
            RiskPolicy::editItem($record);
        }
    }

    public static function scope(string $field, int $client, int $id): Model
    {
        return match ($field) {
            'risk_assessment_id' => RiskAssessment::query()->forCustomer($client)->findOrFail($id),
            'risk_item_id' => RiskItem::query()->whereHas('assessment', fn (Builder $query) => $query->forCustomer($client))->findOrFail($id),
            'risk_update_id' => RiskItemUpdate::query()->whereHas('riskItem.assessment', fn (Builder $query) => $query->forCustomer($client))->findOrFail($id),
        };
    }

    private static function actor(Request $request, string $permission): void
    {
        $actor = $request->user();
        abort_unless($actor?->isActive() && ! $actor->isSystemActor() && (int) Auth::id() === (int) $actor->id, 403);
        RiskPolicy::actor($permission);
    }

    private static function categories(): Builder
    {
        $query = Category::query();
        $riskTypes = ['risk', 'risk_item'];

        return $query->when(Category::query()->whereIn('type', $riskTypes)->exists(), fn (Builder $query) => $query->whereIn('type', $riskTypes));
    }

    private static function pdf(RiskAssessment $assessment, int $client): array
    {
        $response = app(RenderRiskPdf::class)->handle($assessment, forClient: $client);
        $content = $response->getContent();
        abort_unless(is_string($content) && str_starts_with($content, '%PDF-'), 503);
        $size = strlen($content);
        abort_if($size > self::PDF_SIZE_LIMIT, 422, 'The assessment PDF exceeds the direct MCP size limit.');

        return ['assessment_id' => $assessment->id, 'filename' => 'risk-assessment-'.$assessment->id.'.pdf', 'media_type' => 'application/pdf',
            'size_bytes' => $size, 'sha256' => hash('sha256', $content), 'content_base64' => base64_encode($content)];
    }

    private static function context(RiskAssessment|RiskItem|null $record = null): array
    {
        $settings = app(RiskSettings::class);
        $data = [
            'defaults' => ['assessment' => $settings->assessmentDefaults(['scope' => 'client']), 'item' => $settings->itemDefaults()],
            'options' => ['scope' => ['client' => RiskSettings::ASSESSMENT_SCOPE_OPTIONS['client']],
                'assessment_status' => RiskSettings::ASSESSMENT_STATUS_OPTIONS, 'item_status' => RiskSettings::ITEM_STATUS_OPTIONS],
            'constraints' => ['minimum_score_component' => 1, 'maximum_score_component' => 5, 'maximum_per_page' => 100,
                'maximum_title_length' => 255, 'revision_required' => true, 'idempotency_key_required' => true],
        ];
        if ($record) {
            $data += ['resource_type' => $record instanceof RiskAssessment ? 'assessment' : 'item', 'resource_id' => $record->id,
                'revision' => RiskRevision::of($record)];
            $data += $record instanceof RiskAssessment ? ['is_approvable' => $record->is_approvable]
                : ['locked_fields' => $record->updates()->exists() ? ['likelihood', 'impact', 'status'] : []];
        }

        return ['data' => $data];
    }
}
