<?php

namespace App\Modules\Integration\Controllers\Admin;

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

        return response()->view('integration::Tech.Admin.System.Integrations.mcp.connections', compact('connections'))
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

    public function destroy(Request $request, string $connection): RedirectResponse
    {
        abort_unless(DB::table('mcp_admin_connections')->where('owner_id', $request->user()->getKey())->where('id', $connection)->delete(), 404);

        return redirect()->route('tech.admin.system.integrations.api.mcp.connections');
    }
}
