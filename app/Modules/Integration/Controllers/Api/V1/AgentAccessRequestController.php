<?php

namespace App\Modules\Integration\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceTechRoutePermission;
use App\Models\Core\User;
use App\Modules\Integration\Support\AgentAccessIdentity;
use App\Modules\Integration\Support\AgentClientProfileTools;
use App\Modules\Integration\Support\AgentClientTimeUsage;
use App\Modules\Integration\Support\AgentContractDrafts;
use App\Modules\Integration\Support\AgentCommercialDeliveryReceipt;
use App\Modules\Integration\Support\AgentContractAttestationPreview;
use App\Modules\Integration\Support\AgentContacts;
use App\Modules\Integration\Support\AgentCustomerReportDiscovery;
use App\Modules\Integration\Support\AgentExternalTicketCommands;
use App\Modules\Integration\Support\AgentGrantObject;
use App\Modules\Integration\Support\AgentKnowledgeBookStackStatus;
use App\Modules\Integration\Support\AgentNativeReportDiscoveryPolicy;
use App\Modules\Integration\Support\AgentPublicDiscovery;
use App\Modules\Integration\Support\AgentQuickTimebankTools;
use App\Modules\Integration\Support\AgentTicketTimeTools;
use App\Modules\Integration\Support\AgentTicketTimeMaintenance;
use App\Modules\Integration\Support\AgentTicketPlannedLineTools;
use App\Modules\Integration\Support\AgentTicketReadState;
use App\Modules\Integration\Support\AgentTicketDetailUpdates;
use App\Modules\Integration\Support\AgentTicketReplyDraft;
use App\Modules\Integration\Support\AgentTaskScheduleCommands;
use App\Modules\Integration\Support\AgentMarketingRecords;
use App\Modules\Integration\Support\AgentSalesQuoteDraftTools;
use App\Modules\Integration\Support\AgentSalesQuoteConversionPlans;
use App\Modules\Integration\Support\AgentLicenceProviderTools;
use App\Modules\Integration\Support\AgentRelationshipRecords;
use App\Modules\Integration\Support\AgentSignalRecords;
use App\Modules\Integration\Support\AgentTimebankCommands;
use App\Modules\Integration\Support\AgentToolCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;

final class AgentAccessRequestController extends Controller
{
    public function __construct(private readonly AgentAccessIdentity $identities) {}

    public function packages(Request $request): JsonResponse
    {
        $this->identities->require($request, management: true);
        $packages = [];
        foreach (AgentToolCatalogue::definitions() as $name => $definition) {
            $packages[$definition['pack']][] = ['name' => $name, 'permission' => $definition['permission'],
                'additional_permissions' => $definition['additionalPermissions'] ?? [],
                'principal_kinds' => $definition['principal_kinds'] ?? ['employee', 'agent'],
                'scope' => $definition['scope'] ?? 'customer'];
        }

        return response()->json(['packages' => $packages])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, bool $deactivation = false): JsonResponse
    {
        $identity = $this->identities->require($request, management: true);
        abort_unless(in_array($identity->kind, ['employee', 'agent'], true) && $request->user()->checkPermissionTo('integration.mcp.request', 'web'), 403);

        return $this->storeRequest($request, $deactivation);
    }

    public function inventory(Request $request, bool $assignments, bool $organization = false): JsonResponse
    {
        $who = $this->identities->require($request, management: true);
        abort_unless($who->kind === 'provisioner' && $request->user()->checkPermissionTo('integration.mcp.provision', 'web'), 403);
        $query = DB::table('mcp_principals')->where('organization_id', $who->organization_id)->where('environment', $who->environment);
        if ($assignments) {
            $args = $request->validate(['target_id' => ['required', 'uuid'], 'after' => ['sometimes', 'integer', 'min:0']]);
            $target = $query->where('id', $args['target_id'])->first();
            abort_unless($target, 404);
            $query = $organization
                ? AgentAccessIdentity::organizationGrants($target)->select(['id', 'tool', 'department', 'expires_at', 'request_id'])
                : AgentAccessIdentity::grants($target)->select(['id', 'client_id', 'tool', 'department', 'object_id']);
        } else {
            $args = $request->validate(['after' => ['sometimes', 'uuid']]);
            $query->select(['id', 'user_id', 'kind', 'department', 'disabled_at', 'expires_at']);
        }
        if (isset($args['after'])) {
            $query->where('id', '>', $args['after']);
        }
        $rows = $query->orderBy('id')->limit(101)->get();
        $items = $rows->take(100);

        return response()->json(['items' => $items->values(), 'next_after' => $rows->count() > 100 ? $items->last()->id : null])->header('Cache-Control', 'no-store');
    }

    public function storeOrganization(Request $request): JsonResponse
    {
        $identity = $this->identities->require($request, management: true);
        abort_unless(in_array($identity->kind, ['employee', 'agent'], true)
            && $request->user()->checkPermissionTo('integration.mcp.request', 'web'), 403);
        $input = $request->validate(['request_id' => ['required', 'uuid'], 'target_id' => ['required', 'uuid'],
            'tool_name' => ['required', 'string', 'max:120'], 'operation' => ['required', 'in:grant,revoke'],
            'grant_expires_at' => ['sometimes', 'string', 'max:40', 'date', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})\z/']]);
        abort_if(array_diff(array_keys($request->all()), array_keys($input))
            || ($input['operation'] === 'revoke' && isset($input['grant_expires_at'])), 422);
        $expiry = isset($input['grant_expires_at']) ? CarbonImmutable::parse($input['grant_expires_at'])->setTimezone(config('app.timezone')) : null;

        $result = DB::transaction(function () use ($request, $input, $expiry): stdClass {
            $who = $this->identities->require($request, true, true);
            abort_unless(in_array($who->kind, ['employee', 'agent'], true)
                && $request->user()->checkPermissionTo('integration.mcp.request', 'web'), 403);
            $tool = $input['tool_name'];
            $definition = AgentToolCatalogue::definitions()[$tool] ?? [];
            abort_unless(($definition['scope'] ?? null) === 'organization', 422);
            abort_unless(is_string($definition['permission'] ?? null) || AgentNativeReportDiscoveryPolicy::tool($tool), 422);
            $target = DB::table('mcp_principals')->where('id', $input['target_id'])->where('organization_id', $who->organization_id)
                ->where('environment', $who->environment)->whereIn('kind', ['employee', 'agent'])->first();
            abort_unless($target, 404);
            $values = ['scope' => 'organization', 'organization_id' => $who->organization_id, 'environment' => $who->environment,
                'requester_id' => $who->id, 'target_id' => $target->id, 'target_department' => $target->department,
                'target_user_id' => $target->user_id, 'target_kind' => $target->kind, 'target_tool' => $tool,
                'package' => $definition['pack'], 'client_id' => null, 'object_id' => 0, 'operation' => $input['operation'],
                'grant_expires_at' => $expiry?->toDateTimeString()];
            if ($existing = $this->replay($input['request_id'], $values)) {
                return $existing;
            }
            if ($input['operation'] === 'grant') {
                abort_unless($target->disabled_at === null && now()->lt($target->expires_at), 404);
                abort_unless(AgentToolCatalogue::eligible($definition, $target->kind), 422);
                abort_if($expiry && ($expiry->isPast() || $expiry->gt($target->expires_at)), 422);
            }

            return $this->persist($input['request_id'], $values, [$tool]);
        });

        return $this->view($result);
    }

    private function storeRequest(Request $request, bool $deactivation): JsonResponse
    {
        $identityFields = ['request_id' => ['required', 'uuid'], 'target_id' => ['required', 'uuid']];
        $input = $request->validate($identityFields + ($deactivation ? [] : ['package' => ['required', 'string', 'max:48'],
            'client_id' => ['required', 'integer', 'min:1'], 'operation' => ['required', 'in:grant,revoke'],
            'tool_name' => ['required_with:object_id', 'string', 'max:120'], 'object_id' => ['sometimes', 'integer', 'min:1']]));
        abort_if(array_diff(array_keys($request->all()), array_keys($input)), 422);
        abort_if(in_array($input['package'] ?? null, [AgentExternalTicketCommands::PACKAGE, AgentTimebankCommands::PACKAGE,
            AgentTimebankCommands::REVERSAL_PACKAGE, AgentTaskScheduleCommands::PACKAGE, AgentMarketingRecords::PACKAGE, AgentTicketTimeTools::PACKAGE,
            AgentTicketTimeMaintenance::PACKAGE, AgentTicketPlannedLineTools::PACKAGE, AgentSalesQuoteDraftTools::PACKAGE,
            AgentSalesQuoteConversionPlans::PACKAGE, AgentTicketReadState::PACKAGE, AgentTicketReplyDraft::PACKAGE,
            AgentCommercialDeliveryReceipt::PACKAGE, AgentContractAttestationPreview::PACKAGE, AgentSignalRecords::CONTACT_PACKAGE,
            AgentKnowledgeBookStackStatus::PACKAGE, AgentTicketDetailUpdates::PACKAGE], true)
            && ! isset($input['object_id']), 422);
        abort_if(in_array($input['package'] ?? null, [AgentContractDrafts::PACKAGE, AgentClientProfileTools::PACKAGE, AgentPublicDiscovery::PACKAGE,
            AgentClientTimeUsage::PACKAGE, AgentQuickTimebankTools::PACKAGE, AgentContacts::PACKAGE, AgentRelationshipRecords::PACKAGE,
            AgentCustomerReportDiscovery::PACKAGE], true)
            && ! isset($input['tool_name']), 422);
        abort_if(($input['package'] ?? null) === AgentLicenceProviderTools::PACKAGE
            && ! isset(AgentLicenceProviderTools::operations()[$input['tool_name'] ?? '']), 422);
        if ($deactivation) {
            $input += ['package' => 'access', 'operation' => 'deactivate', 'client_id' => null];
        }
        $result = DB::transaction(function () use ($request, $input, $deactivation): stdClass {
            $who = $this->identities->require($request, true, true);
            abort_unless(in_array($who->kind, ['employee', 'agent'], true) && $request->user()->checkPermissionTo('integration.mcp.request', 'web'), 403);
            $tools = array_keys(array_filter(AgentToolCatalogue::definitions(), fn (array $tool): bool => $tool['pack'] === $input['package']
                && ($tool['scope'] ?? 'customer') === 'customer'));
            if (isset($input['tool_name'])) {
                $name = $input['tool_name'];
                abort_unless(in_array($name, $tools, true), 422);
                $definition = AgentToolCatalogue::definitions()[$name];
                abort_if(isset($input['object_id']) && in_array(AgentGrantObject::field($definition), [null, 'scope_id'], true), 422);
                abort_if($definition['pack'] === AgentContractDrafts::PACKAGE
                    && AgentContractDrafts::requiresContract($definition) !== isset($input['object_id']), 422);
                abort_if($definition['pack'] === AgentClientProfileTools::PACKAGE && AgentClientProfileTools::requiresSiteGrant($name)
                    && ! isset($input['object_id']), 422);
                abort_if(in_array($definition['pack'], [AgentClientTimeUsage::PACKAGE, AgentQuickTimebankTools::PACKAGE,
                    AgentContacts::PACKAGE, AgentRelationshipRecords::PACKAGE], true)
                    && (AgentGrantObject::field($definition) !== null) !== isset($input['object_id']), 422);
                $tools = [$name];
                $receipt = AgentGrantObject::receipt($name);
                if ((AgentToolCatalogue::definitions()[$receipt]['scope'] ?? 'customer') === 'customer'
                    && isset(AgentToolCatalogue::definitions()[$receipt])) {
                    $tools[] = $receipt;
                }
            }
            sort($tools);
            abort_unless($tools || $deactivation, 422);
            $target = DB::table('mcp_principals')->where('id', $input['target_id'])->where('organization_id', $who->organization_id)
                ->where('environment', $who->environment)->whereIn('kind', $deactivation ? ['agent'] : ['employee', 'agent'])->first();
            abort_unless($target, 404);
            $values = ['scope' => 'customer', 'requester_id' => $who->id, 'target_id' => $target->id,
                'target_department' => $target->department, 'target_tool' => $input['tool_name'] ?? null,
                'object_id' => (int) ($input['object_id'] ?? 0), 'package' => $input['package'],
                'client_id' => $deactivation ? null : (int) $input['client_id'], 'operation' => $input['operation']];
            if ($existing = $this->replay($input['request_id'], $values)) {
                return $existing;
            }
            abort_unless($target->disabled_at === null && now()->lt($target->expires_at), 404);
            if ($input['operation'] === 'grant') {
                $definitions = AgentToolCatalogue::definitions();
                $tools = array_values(array_filter($tools, fn ($name) => AgentToolCatalogue::eligible($definitions[$name], $target->kind)));
                abort_unless($tools && (! isset($input['tool_name']) || in_array($input['tool_name'], $tools, true)), 422);
            }
            abort_unless($deactivation || DB::table('clients')->where('id', $input['client_id'])->exists(), 422);
            return $this->persist($input['request_id'], $values, $tools);
        });

        return $this->view($result);
    }

    private function replay(string $id, array $values): ?stdClass
    {
        $existing = DB::table('mcp_access_requests')->where('id', $id)->first();
        if ($existing) {
            abort_unless($existing->requester_id === $values['requester_id'], 404);
            foreach ($values as $field => $value) {
                abort_unless((string) $existing->$field === (string) $value, 409);
            }
        }

        return $existing;
    }

    private function persist(string $id, array $values, array $tools): stdClass
    {
        DB::table('mcp_access_requests')->insert($values + ['id' => $id, 'tools' => json_encode($tools, JSON_THROW_ON_ERROR),
            'status' => 'requested', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('mcp_access_requests')->where('id', $id)->first();
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $who = $this->identities->require($request, management: true);
        $row = $this->find($who, $id);
        $manager = ($who->kind === 'approver' && $request->user()->checkPermissionTo('integration.mcp.approve', 'web'))
            || ($who->kind === 'provisioner' && $request->user()->checkPermissionTo('integration.mcp.provision', 'web'));
        abort_unless($manager || in_array($who->id, [$row->requester_id, $row->target_id], true), 404);

        return $this->view($row);
    }

    public function transition(Request $request, string $id, string $action): JsonResponse
    {
        abort_if($request->all(), 422);
        $result = DB::transaction(function () use ($request, $id, $action): stdClass {
            $who = $this->identities->require($request, true, true);
            $approving = $action === 'approve';
            abort_unless($who->kind === ($approving ? 'approver' : 'provisioner') &&
                $request->user()->checkPermissionTo('integration.mcp.'.($approving ? 'approve' : 'provision'), 'web'), 403);
            $row = $this->find($who, $id, true);
            abort_if(in_array($who->id, [$row->requester_id, $row->target_id], true), 403);
            if (($approving && $row->approver_id === $who->id && in_array($row->status, ['approved', 'applied'], true))
                || (! $approving && $row->status === 'applied' && $row->executor_id === $who->id)) {
                return $row;
            }
            abort_unless($row->status === ($approving ? 'requested' : 'approved') && now()->lt($row->expires_at), 409);
            $target = DB::table('mcp_principals')->where('id', $row->target_id)->where('organization_id', $who->organization_id)
                ->where('environment', $who->environment)
                ->when($row->scope !== 'organization' || $row->operation !== 'revoke',
                    fn ($identity) => $identity->whereNull('disabled_at')->where('expires_at', '>', now()))
                ->lockForUpdate()->first();
            abort_unless($target && $target->department === $row->target_department && in_array($target->kind, ['employee', 'agent'], true), 409);
            $update = ['status' => 'approved', 'approver_id' => $who->id];
            $snapshot = json_decode($row->tools, true, flags: JSON_THROW_ON_ERROR);
            if ($row->scope === 'organization') {
                $this->validateOrganizationSnapshot($row, $snapshot, $who, $target);
            }
            if (! $approving) {
                abort_if($who->id === $row->approver_id, 403);
                if ($row->scope === 'organization') {
                    $this->applyOrganization($row, $target);
                } elseif ($row->operation === 'deactivate') {
                    abort_unless($target->kind === 'agent' && $row->client_id === null && $row->package === 'access', 409);
                    DB::table('mcp_principals')->where('id', $target->id)->update(['disabled_at' => now(), 'updated_at' => now()]);
                } else {
                    $this->applyCustomer($row, $target, $snapshot);
                }
                $update = ['status' => 'applied', 'executor_id' => $who->id];
            }
            DB::table('mcp_access_requests')->where('id', $id)->update($update + ['updated_at' => now()]);
            DB::afterCommit(fn () => Log::info('agent_access.assignment', ['request_id' => $id, 'operation' => $row->operation, 'action' => $action, 'actor' => $who->id,
                'target' => $target->id, 'client_id' => $row->client_id, 'scope' => $row->scope, 'tool' => $row->target_tool,
                'organization_id' => $row->organization_id, 'environment' => $row->environment,
                'correlation_id' => $request->attributes->get('mcp_correlation'),
                'task_reference' => $request->attributes->get('mcp_task')]));

            return $this->find($who, $id);
        });

        return $this->view($result);
    }

    private function applyCustomer(stdClass $row, stdClass $target, array $snapshot): void
    {
        abort_unless($row->scope === 'customer' && $row->client_id !== null && in_array($row->operation, ['grant', 'revoke'], true), 409);
        abort_if($row->package === AgentSignalRecords::CONTACT_PACKAGE && ($row->object_id < 1 || $snapshot !== [$row->target_tool]), 409);
        if ($row->target_tool && $row->object_id > 0 && $row->operation === 'grant') {
            AgentGrantObject::validate($row->target_tool, (int) $row->client_id, (int) $row->object_id, User::query()->findOrFail($target->user_id));
        }
        $definitions = AgentToolCatalogue::definitions();
        foreach ($snapshot as $tool) {
            abort_unless(($definitions[$tool]['pack'] ?? null) === $row->package && ($definitions[$tool]['scope'] ?? 'customer') === 'customer', 409);
            if ($row->operation === 'grant') {
                abort_unless(AgentToolCatalogue::eligible($definitions[$tool], $target->kind), 409);
            }
            $where = ['principal_id' => $target->id, 'client_id' => $row->client_id, 'tool' => $tool, 'object_id' => $row->object_id];
            if ($row->operation === 'grant') {
                DB::table('mcp_tool_grants')->updateOrInsert($where, ['department' => $target->department]);
            } else {
                DB::table('mcp_tool_grants')->where($where)->delete();
            }
        }
    }

    private function validateOrganizationSnapshot(stdClass $row, array $snapshot, stdClass $who, stdClass $target): void
    {
        $definition = AgentToolCatalogue::definitions()[$row->target_tool] ?? [];
        abort_unless($row->organization_id === $who->organization_id && $row->environment === $who->environment
            && (int) $row->target_user_id === (int) $target->user_id && $row->target_kind === $target->kind
            && $row->client_id === null && (int) $row->object_id === 0 && $snapshot === [$row->target_tool]
            && in_array($row->operation, ['grant', 'revoke'], true)
            && ($definition['scope'] ?? null) === 'organization' && $definition['pack'] === $row->package, 409);
        if ($row->operation === 'revoke') {
            return;
        }

        $expiry = CarbonImmutable::parse($row->grant_expires_at ?? $target->expires_at);
        abort_unless($expiry->isFuture() && $expiry->lte($target->expires_at) && AgentToolCatalogue::eligible($definition, $target->kind), 409);
        $actor = User::query()->findOrFail($target->user_id);
        $agent = $target->kind === 'agent';
        abort_unless($agent
            ? $actor->isSystemActor() && $actor->isDisabled() && $actor->system_actor_key === 'agentkontoret:'.$target->id
            : $actor->isActive() && ! $actor->isSystemActor(), 409);
        if (AgentNativeReportDiscoveryPolicy::tool($row->target_tool)) {
            return;
        }
        $required = [$definition['permission'], ...($definition['additionalPermissions'] ?? [])];
        abort_unless(collect($required)->every(fn ($group) => is_string($group) && $group !== '' && collect(explode('|', $group))->contains(fn (string $right) => $agent
            ? $actor->checkPermissionTo($right, 'web')
            : app(EnforceTechRoutePermission::class)->allowsActor($actor, $right))), 403);
    }

    private function applyOrganization(stdClass $row, stdClass $target): void
    {
        $key = ['principal_id' => $target->id, 'organization_id' => $row->organization_id,
            'environment' => $row->environment, 'tool' => $row->target_tool];
        if ($row->operation === 'grant') {
            DB::table('mcp_organization_tool_grants')->updateOrInsert($key, [
                'user_id' => $target->user_id, 'principal_kind' => $target->kind, 'department' => $target->department,
                'expires_at' => $row->grant_expires_at ?? $target->expires_at, 'request_id' => $row->id,
            ]);
        } else {
            DB::table('mcp_organization_tool_grants')->where($key)->where('user_id', $target->user_id)->delete();
        }
    }

    private function find(stdClass $who, string $id, bool $lock = false): stdClass
    {
        $query = DB::table('mcp_access_requests')->where('id', $id)->whereIn('target_id',
            DB::table('mcp_principals')->select('id')->where('organization_id', $who->organization_id)->where('environment', $who->environment))
            ->where(fn ($scope) => $scope->where('scope', 'customer')->orWhere(fn ($organization) => $organization
                ->where('scope', 'organization')->where('organization_id', $who->organization_id)->where('environment', $who->environment)));
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row, 404);

        return $row;
    }

    private function view(stdClass $request): JsonResponse
    {
        $request->tools = json_decode($request->tools, true, flags: JSON_THROW_ON_ERROR);
        if ($request->scope === 'customer') {
            unset($request->organization_id, $request->environment, $request->target_user_id, $request->target_kind, $request->grant_expires_at);
        }

        return response()->json($request)->header('Cache-Control', 'no-store');
    }
}
