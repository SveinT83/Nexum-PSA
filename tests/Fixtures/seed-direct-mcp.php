<?php

declare(strict_types=1);

use App\Models\Clients\Client;
use App\Models\Core\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

$dir = realpath(getenv('NEXUM_E2E_DIR') ?: '');
if (! $dir || ! str_starts_with(basename($dir), 'nexum-mcp-e2e-') || ! is_file($dir.'/test-only')
    || getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== $dir.'/psa.sqlite' || getenv('DB_CONNECTION') !== 'sqlite') {
    throw new RuntimeException('A disposable test database is required.');
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== $dir.'/psa.sqlite'
    || ! DB::connection()->getSchemaBuilder()->hasTable('mcp_principals') || DB::table('mcp_principals')->exists()) {
    throw new RuntimeException('Unexpected database or existing principals.');
}
umask(0077);
$id = (string) Str::uuid();
$actor = User::factory()->create(['is_system_actor' => true, 'system_actor_key' => 'agentkontoret:'.$id, 'status' => User::STATUS_DISABLED]);
$actor->givePermissionTo(Permission::findOrCreate('task.create', 'web'));
$actor->givePermissionTo(Permission::findOrCreate('task.view', 'web'));
$actor->givePermissionTo(Permission::findOrCreate('client.view', 'web'));
$actor->givePermissionTo(Permission::findOrCreate('booking.view', 'web'));
$actor->givePermissionTo(Permission::findOrCreate('asset.create', 'web'));
$token = $actor->createToken('disposable-e2e', ['nexum.mcp.use'], now()->addMinutes(10));
$customer = Client::factory()->create();
$other = Client::factory()->create();
DB::table('mcp_principals')->insert(['id' => $id, 'user_id' => $actor->id, 'kind' => 'agent', 'personal_access_token_id' => $token->accessToken->id,
    'organization_id' => config('agent-access.organization_id'), 'environment' => 'test', 'expires_at' => now()->addMinutes(10)]);
foreach (['nexum.tasks.create', 'nexum.tasks.create_receipt', 'nexum.tasks.context', 'nexum.licenses.context', 'nexum.booking.public_services', 'nexum.assets.create'] as $name) {
    DB::table('mcp_tool_grants')->insert(['principal_id' => $id, 'client_id' => $customer->id, 'tool' => $name]);
}
file_put_contents($dir.'/native-bearer', $token->plainTextToken);
$actor->givePermissionTo(Permission::findOrCreate('taxonomy.view', 'web'));
$actor->givePermissionTo(Permission::findOrCreate('taxonomy.manage_categories', 'web'));
$actor->givePermissionTo(Permission::findOrCreate('taxonomy.manage_tags', 'web'));
$actor->givePermissionTo(Permission::findOrCreate('report.view', 'web'));
$native = $actor->createToken('disposable-native-reference', ['taxonomy.read', 'taxonomy.create', 'taxonomy.update',
    'taxonomy.delete', 'report.read'], now()->addMinutes(10));
$readOnly = $actor->createToken('disposable-native-taxonomy-read', ['taxonomy.read'], now()->addMinutes(10));
file_put_contents($dir.'/native-reference-bearer', $native->plainTextToken);
file_put_contents($dir.'/native-reference-readonly-bearer', $readOnly->plainTextToken);
$organizationTools = ['nexum.org.reports.index.get', 'nexum.org.reports.show.get'];
foreach (['categories', 'tags'] as $catalogue) {
    foreach (['index.get', 'show.get', 'store.post', 'update.patch', 'update.put', 'destroy.delete'] as $operation) {
        $organizationTools[] = 'nexum.org.taxonomy.'.$catalogue.'.'.$operation;
    }
}
$org = ['organization_id' => config('agent-access.organization_id'), 'environment' => 'test'];
foreach ($organizationTools as $name) {
    $approval = (string) Str::uuid();
    DB::table('mcp_access_requests')->insert($org + ['id' => $approval, 'requester_id' => $id, 'target_id' => $id,
        'target_user_id' => $actor->id, 'target_kind' => 'agent', 'scope' => 'organization', 'package' => 'native_organization',
        'target_tool' => $name, 'tools' => json_encode([$name], JSON_THROW_ON_ERROR), 'operation' => 'grant',
        'status' => 'applied', 'expires_at' => now()->addMinutes(10), 'grant_expires_at' => now()->addMinutes(10)]);
    DB::table('mcp_organization_tool_grants')->insert($org + ['principal_id' => $id, 'user_id' => $actor->id,
        'principal_kind' => 'agent', 'request_id' => $approval, 'tool' => $name, 'expires_at' => now()->addMinutes(10)]);
}
if (getenv('NEXUM_E2E_KEYCLOAK')) {
    $employeeId = (string) Str::uuid();
    $employee = User::factory()->create(['status' => User::STATUS_ACTIVE]);
    $employee->givePermissionTo(Permission::findOrCreate('client.view', 'web'));
    $personal = $employee->createToken('disposable-personal', ['nexum.mcp.use'], now()->addMinutes(10));
    DB::table('mcp_principals')->insert(['id' => $employeeId, 'user_id' => $employee->id, 'kind' => 'employee', 'personal_access_token_id' => $personal->accessToken->id,
        'organization_id' => config('agent-access.organization_id'), 'environment' => 'test', 'expires_at' => now()->addMinutes(10)]);
    DB::table('mcp_tool_grants')->insert(['principal_id' => $employeeId, 'client_id' => $customer->id, 'tool' => 'nexum.clients.get']);
    file_put_contents($dir.'/employee-bearer', $personal->plainTextToken);
    file_put_contents($dir.'/employee-fixture.json', json_encode(['id' => $employeeId, 'user' => $employee->id], JSON_THROW_ON_ERROR));
}
file_put_contents($dir.'/fixture.json', json_encode(['id' => $id, 'user' => $actor->id, 'client' => $customer->id, 'other' => $other->id], JSON_THROW_ON_ERROR));
