<?php

namespace App\Modules\Integration\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Integration\Support\AgentAccessIdentity;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use stdClass;

final class AgentBootstrapOrderController extends Controller
{
    public function __construct(private readonly AgentAccessIdentity $identities) {}

    public function store(Request $request): JsonResponse
    {
        $fields = $request->validate([
            'request_id' => ['required', 'uuid'],
            'agent_id' => ['required', 'uuid'],
            'display_name' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:254'],
            'task_reference' => ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]{0,95}$/D'],
        ]);
        abort_if(array_diff_key($request->all(), $fields), 422);

        return DB::transaction(function () use ($request, $fields): JsonResponse {
            $actor = $this->identities->require($request, lock: true, management: true);
            abort_unless(in_array($actor->kind, ['employee', 'agent'], true)
                && $request->user()->checkPermissionTo('integration.mcp.request', 'web'), 403);
            $agentId = strtolower($fields['agent_id']);
            abort_if(strtolower($actor->id) === $agentId, 403);
            $id = strtolower($fields['request_id']);
            $scope = $this->scope($actor);
            $details = [
                'requester_id' => $actor->id, 'agent_id' => $agentId,
                'display_name' => $fields['display_name'], 'email' => $fields['email'] ?? null,
                'task_reference' => $fields['task_reference'],
            ];

            $existing = $this->orders($scope)->where('id', $id)->lockForUpdate()->first();
            if ($existing) {
                abort_unless($this->inScope($existing, $scope) && $existing->requester_id === $actor->id, 404);
                foreach ($details as $field => $value) {
                    abort_unless($value === $existing->$field, 409);
                }

                return $this->receipt($existing);
            }

            abort_if(DB::table('mcp_principals')->where('id', $agentId)->exists(), 409);
            $created = now();
            $inserted = DB::table('mcp_agent_bootstrap_orders')->insertOrIgnore($scope + $details + [
                'id' => $id, 'created_at' => $created, 'updated_at' => $created,
                'expires_at' => $created->copy()->addDay(),
            ]);
            abort_unless($inserted === 1, 409);

            return $this->receipt($this->orders($scope)->where('id', $id)->firstOrFail());
        }, attempts: 3);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $actor = $this->identities->require($request, management: true);
        $scope = $this->scope($actor);
        $order = $this->orders($scope)->where('id', $id)->first();
        abort_unless($order && $this->inScope($order, $scope), 404);
        $canReview = $actor->kind === 'approver' && $request->user()->checkPermissionTo('integration.mcp.approve', 'web');
        abort_unless($order->requester_id === $actor->id || $canReview, 404);

        return $this->receipt($order);
    }

    public function decide(Request $request, string $id, string $decision): JsonResponse
    {
        abort_if($request->all(), 422);

        return DB::transaction(function () use ($request, $id, $decision): JsonResponse {
            $actor = $this->identities->require($request, lock: true, management: true);
            abort_unless($actor->kind === 'approver' && $request->user()->checkPermissionTo('integration.mcp.approve', 'web'), 403);
            $scope = $this->scope($actor);
            $query = $this->orders($scope)->where('id', $id);
            $order = $query->lockForUpdate()->first();
            abort_unless($order && $this->inScope($order, $scope), 404);
            abort_if(in_array($actor->id, [$order->requester_id, $order->agent_id], true), 403);
            if ($order->decision !== null) {
                abort_unless($order->decision === $decision && $order->approver_id === $actor->id, 409);

                return $this->receipt($order);
            }
            abort_unless(now()->lt($order->expires_at), 409);
            if ($decision === 'approve') {
                abort_if(DB::table('mcp_principals')->where('id', $order->agent_id)->exists(), 409);
            }
            $query->update(['decision' => $decision, 'approver_id' => $actor->id, 'decided_at' => now(), 'updated_at' => now()]);

            return $this->receipt($this->orders($scope)->where('id', $id)->firstOrFail());
        }, attempts: 3);
    }

    /** @return array{installation_id: string, organization_id: string, environment: string, department: string} */
    private function scope(stdClass $actor): array
    {
        abort_unless(is_string($actor->department) && trim($actor->department) !== '', 403);
        abort_unless(Schema::hasTable('vault_installations'), 503);
        $roots = DB::table('vault_installations')->limit(2)->pluck('installation_id');
        abort_unless($roots->count() === 1 && Str::isUuid($roots[0], 7), 503);

        return ['installation_id' => $roots[0], 'organization_id' => $actor->organization_id,
            'environment' => $actor->environment, 'department' => $actor->department];
    }

    /** @param array<string,string> $scope */
    private function orders(array $scope): Builder
    {
        return DB::table('mcp_agent_bootstrap_orders')->where($scope);
    }

    /** @param array<string,string> $scope */
    private function inScope(stdClass $order, array $scope): bool
    {
        foreach ($scope as $field => $value) {
            if ($value !== $order->$field) {
                return false;
            }
        }

        return true;
    }

    private function receipt(stdClass $order): JsonResponse
    {
        return response()->json([
            'id' => $order->id, 'agent_id' => $order->agent_id, 'display_name' => $order->display_name,
            'department' => $order->department, 'email' => $order->email, 'task_reference' => $order->task_reference,
            'requester_id' => $order->requester_id, 'approver_id' => $order->approver_id,
            'installation_id' => $order->installation_id, 'organization_id' => $order->organization_id,
            'environment' => $order->environment, 'decision' => $order->decision, 'decided_at' => $order->decided_at,
            'expires_at' => $order->expires_at,
        ])->header('Cache-Control', 'private, no-store');
    }
}
