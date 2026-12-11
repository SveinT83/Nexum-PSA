<?php

namespace App\Modules\Integration\Controllers\Admin;

use App\Modules\Integration\Controllers\Api\V1\AgentAccessRequestController;
use App\Modules\Integration\Support\AgentToolCatalogue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class McpConnectionController
{
    public function index(Request $request): Response
    {
        $connections = DB::table('mcp_admin_connections')->where('owner_id', $request->user()->getKey())
            ->orderBy('name')->get(['id', 'name']);

        $customerTools = array_keys(array_filter(AgentToolCatalogue::definitions(), static fn (array $tool): bool => ($tool['scope'] ?? 'customer') === 'customer' && AgentToolCatalogue::eligible($tool, 'agent')));
        sort($customerTools);

        return response()->view('integration::Tech.Admin.System.Integrations.mcp.connections', compact('connections', 'customerTools'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): RedirectResponse
    {
        $fields = $request->validate(['name' => ['required', 'string', 'max:120'], 'password' => ['required', 'string', 'max:1024']]);
        $user = $request->user();
        $token = PersonalAccessToken::findToken($fields['password']);
        $maxAge = config('sanctum.expiration');
        abort_unless($token && $token->tokenable_type === $user->getMorphClass()
            && (string) $token->tokenable_id === (string) $user->getKey()
            && ! $token->expires_at?->isPast()
            && (! $maxAge || $token->created_at->gt(now()->subMinutes($maxAge))), 403);

        DB::transaction(function () use ($user, $fields, $token): void {
            $current = $user->tokens()->whereKey($token->getKey())->lockForUpdate()->first();
            abort_unless($current && hash_equals($token->token, $current->token) && ! $current->expires_at?->isPast(), 403);
            $match = ['owner_id' => $user->getKey(), 'personal_access_token_id' => $current->getKey()];
            $values = ['name' => $fields['name'], 'encrypted_credential' => Crypt::encryptString($fields['password']), 'updated_at' => now()];
            $existing = DB::table('mcp_admin_connections')->where($match);
            if ($existing->exists()) {
                $existing->update($values);
            } else {
                DB::table('mcp_admin_connections')->insert($match + $values + ['id' => (string) Str::uuid(), 'created_at' => now()]);
            }
        });

        return redirect()->route('tech.admin.system.integrations.api.mcp.connections');
    }

    public function requestCustomerAccess(Request $request, string $connection, AgentAccessRequestController $access): RedirectResponse
    {
        $fields = $request->validate([
            'request_id' => ['required', 'uuid'], 'target_id' => ['required', 'uuid'],
            'client_id' => ['required', 'integer', 'min:1'], 'tool_name' => ['required', 'string', 'max:120'],
            'operation' => ['required', 'in:grant,revoke'], 'object_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $tool = AgentToolCatalogue::definitions()[$fields['tool_name']] ?? null;
        abort_unless($tool && ($tool['scope'] ?? 'customer') === 'customer' && AgentToolCatalogue::eligible($tool, 'agent'), 422);
        $fields['package'] = $tool['pack'];
        if (! isset($fields['object_id'])) {
            unset($fields['object_id']);
        }
        $owner = $request->user();
        $receipt = DB::transaction(function () use ($connection, $owner, $access, $fields): string {
            $saved = DB::table('mcp_admin_connections')->where('id', $connection)->where('owner_id', $owner->getKey())->lockForUpdate()->first();
            abort_unless($saved, 404);
            $token = PersonalAccessToken::findToken(Crypt::decryptString($saved->encrypted_credential));
            $maxAge = config('sanctum.expiration');
            abort_unless($token && (int) $saved->personal_access_token_id === (int) $token->getKey()
                && $token->tokenable_type === $owner->getMorphClass() && (int) $token->tokenable_id === (int) $owner->getKey()
                && $token->expires_at?->isFuture() && (! $maxAge || $token->created_at->gt(now()->subMinutes($maxAge))), 403);
            $binding = DB::table('mcp_principals')->where('user_id', $owner->getKey())
                ->where('personal_access_token_id', $token->getKey())->where('kind', 'employee')->lockForUpdate()->first();
            abort_unless($binding && $binding->disabled_at === null && now()->lt($binding->expires_at)
                && $binding->organization_id === config('agent-access.organization_id')
                && $binding->environment === config('agent-access.environment')
                && $owner->isActive() && ! $owner->isSystemActor() && $owner->checkPermissionTo('integration.mcp.request', 'web'), 403);
            $target = DB::table('mcp_principals')->where('id', $fields['target_id'])->where('kind', 'agent')
                ->where('organization_id', $binding->organization_id)->where('environment', $binding->environment)
                ->where('department', $binding->department)->lockForUpdate()->first();
            abort_unless($target, 404);

            $command = Request::create('/', 'POST', $fields);
            $command->setUserResolver(static fn () => (clone $owner)->withAccessToken($token));
            $command->headers->set('X-Nexum-Principal', $binding->id);
            $command->headers->set('X-Nexum-Expected-Kind', $binding->kind);
            $command->headers->set('X-Nexum-Expected-User', (string) $owner->getKey());

            return $access->store($command)->getData()->id;
        }, attempts: 3);

        return redirect()->route('tech.admin.system.integrations.api.mcp.connections')->with('mcp_access_request', $receipt);
    }

    public function destroy(Request $request, string $connection): RedirectResponse
    {
        abort_unless(DB::table('mcp_admin_connections')->where('owner_id', $request->user()->getKey())->where('id', $connection)->delete(), 404);

        return redirect()->route('tech.admin.system.integrations.api.mcp.connections');
    }
}
