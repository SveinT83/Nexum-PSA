<?php

namespace App\Modules\Integration\Support;

use App\Models\Core\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use stdClass;

final class AgentAccessIdentity
{
    public static function grants(stdClass $principal): \Illuminate\Database\Query\Builder
    {
        return DB::table('mcp_tool_grants')->where('principal_id', $principal->id)->where('department', $principal->department);
    }

    public static function allows(stdClass $principal, string $name, int $client, ?int $object): bool
    {
        return self::grants($principal)->where('tool', $name)->where('client_id', $client)
            ->whereIn('object_id', $object === null ? [0] : [0, $object])->exists();
    }

    public static function organizationGrants(stdClass $principal): \Illuminate\Database\Query\Builder
    {
        return DB::table('mcp_organization_tool_grants')->where('principal_id', $principal->id)
            ->where('user_id', $principal->user_id)->where('principal_kind', $principal->kind)->where('organization_id', $principal->organization_id)
            ->where('environment', $principal->environment)->where('department', $principal->department)
            ->where('expires_at', '>', now());
    }

    public static function allowsOrganizationTool(stdClass $principal, string $name): bool
    {
        return self::organizationGrants($principal)->where('tool', $name)->exists();
    }

    public function require(Request $request, bool $lock = false, bool $management = false): stdClass
    {
        $actor = $request->user();
        $token = $actor?->currentAccessToken();
        abort_unless($actor instanceof User && $token instanceof PersonalAccessToken, 403);
        $token = $token->fresh();
        $actor = $actor->fresh();
        abort_unless($actor instanceof User && $token instanceof PersonalAccessToken && $token->expires_at?->isFuture()
            && $token->tokenable_type === $actor->getMorphClass() && (int) $token->tokenable_id === (int) $actor->id, 403);
        $actor->withAccessToken($token);
        $request->setUserResolver(static fn () => $actor);
        $org = config('agent-access.organization_id');
        $env = config('agent-access.environment');
        abort_unless(Str::isUuid($org) && in_array($env, ['test', 'development', 'production'], true), 503);
        $query = DB::table('mcp_principals')->where('user_id', $actor->id)->where('personal_access_token_id', $token->id)
            ->where('organization_id', $org)->where('environment', $env)->whereNull('disabled_at')->where('expires_at', '>', now());
        $binding = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($binding && $request->header('X-Nexum-Principal') === $binding->id && $request->header('X-Nexum-Expected-Kind') === $binding->kind
            && $request->header('X-Nexum-Expected-User') === (string) $actor->id, 403);
        $employee = in_array($binding->kind, $management ? ['employee', 'approver'] : ['employee'], true)
            && $actor->isActive() && ! $actor->isSystemActor();
        $machine = in_array($binding->kind, $management ? ['agent', 'provisioner'] : ['agent'], true)
            && $actor->isSystemActor() && $actor->isDisabled() && $actor->system_actor_key === 'agentkontoret:'.$binding->id;
        abort_unless($employee || $machine, 403);
        $ability = match ($binding->kind) {
            'approver' => 'nexum.mcp.approve', 'provisioner' => 'nexum.mcp.provision', default => 'nexum.mcp.use',
        };
        abort_unless($token->abilities === [$ability], 403);

        return $binding;
    }
}
