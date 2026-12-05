<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Clients\Actions\BuildClientTimeUsageEntries;
use App\Modules\Clients\Controllers\Api\V1\ClientTimeController;
use App\Modules\Clients\Http\Middleware\ClientApiErrors;
use App\Modules\Commercial\Actions\TimebankCorrectionWorkflow;
use App\Modules\Commercial\Models\Contracts\ClientContractTimeConsumption;
use App\Modules\Commercial\Support\ClientTimebankQuickPolicy;
use App\Modules\Economy\Support\EconomyMutex;
use App\Modules\Task\Models\Task;
use App\Modules\Task\Models\TaskTimeEntry;
use App\Modules\Task\Services\TaskApiScope;
use App\Modules\Ticket\Models\Ticket;
use App\Modules\Ticket\Models\TicketTimeEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class AgentClientTimeUsage
{
    public const PACKAGE = 'client_time_usage';

    private const LISTING = 'nexum.clients.time_usage';

    private const SOURCES = [
        'quick' => ['commercial.timebank.view', 'consumption_id', 'quick timebank usage'],
        'ticket' => ['ticket.view', 'time_entry_id', 'Ticket time and billing'],
        'task' => ['task.view', 'task_time_entry_id', 'actual Task time'],
    ];

    private const FIELDS = ['id', 'source', 'work_date', 'minutes', 'billing_status', 'timebank_status', 'contract_id', 'contract_item_id',
        'time_rate_id', 'rate_name', 'rate_currency', 'overused_minutes', 'revision'];

    public static function definitions(): array
    {
        $base = ['pack' => self::PACKAGE, 'principal_kinds' => ['employee']];
        $client = ['client_id' => 'id'];
        $definitions = [self::LISTING => $base + ['permission' => 'client.view', 'description' => 'List authorized quick timebank, Ticket billing and tracked Task time for the granted customer.',
            'fields' => $client + ['page' => 'id?', 'per_page' => 'limit?']]];
        foreach (self::SOURCES as $source => [$permission, $field, $label]) {
            $scope = $client + [$field => 'id'];
            $extra = match ($source) {
                'quick' => ['time_rate_source' => 'client_time_rate?'],
                'ticket' => ['time_rate_source' => 'client_time_rate?', 'invoice_text' => 'nullable_note?'],
                'task' => [],
            };
            $definitions[self::name($source)] = $base + ['permission' => $permission,
                'description' => "Read one granted record of {$label}, including its revision and the existing note for a reviewable correction.", 'fields' => $scope];
            $definitions[self::name($source, true)] = $base + ['permission' => $permission, 'write' => true,
                'description' => "Correct one granted record of {$label} using its current revision. Include the existing note to keep it, or null to clear it. Nexum retains its owner checks and blocks independently changing Task time tied to Ticket billing.",
                'fields' => $scope + ['work_date' => 'date', 'minutes' => 'minutes', 'note' => 'client_time_note',
                    'expected_revision' => 'revision', 'idempotency_key' => 'uuid'] + $extra];
        }

        return $definitions;
    }

    public static function nativeOperations(): array
    {
        $base = '/api/v1/clients/{client}/time-usage';
        $mapping = [self::LISTING => ['method' => 'GET', 'path' => $base, 'parity' => ['status' => 'partial',
            'evidence' => 'Native list sources filtered by exact customer and private Task/Ticket visibility before pagination; retains native rate choices and omits employee notes and identity.']]];
        foreach (self::SOURCES as $source => [,, $label]) {
            foreach ([false, true] as $write) {
                $mapping[self::name($source, $write)] = ['method' => $write ? 'PATCH' : 'GET', 'path' => $base.'/{source}/{entry}',
                    'parity' => ['status' => 'partial', 'evidence' => ($write ? 'Native revision and idempotent correction' : 'Native detail projection')
                        ." restricted to an exact granted record of {$label}; excludes internal employee identity."]];
            }
        }

        return $mapping;
    }

    public static function read(Request $request, stdClass $principal, string $tool, array $args): array
    {
        $source = self::source($tool);
        self::authorize($request, $principal, $tool, $args, $source);
        $client = Client::query()->findOrFail($args['client_id']);
        if ($source === null) {
            return self::listing($request, $client, $args);
        }
        $id = self::object($source, $args);
        self::record($request, $client, $source, $id);
        $result = app(ClientTimeController::class)->show($request, $client, $source, $id)->getData(true);

        return ['data' => Arr::only($result['data'], [...self::FIELDS, 'note', 'invoice_text'])];
    }

    public static function execute(Request $request, string $tool, array $args, string $correlation, ?string $taskReference): array
    {
        $source = self::source($tool);
        abort_unless($source && $tool === self::name($source, true), 403);
        self::authorize($request, app(AgentAccessIdentity::class)->require($request), $tool, $args, $source);
        abort_unless(Schema::hasTable('client_api_mutex'), 503, 'Apply the Client command migration before using this tool.');

        return app(EconomyMutex::class)->run(function () use ($request, $source, $tool, $args, $correlation, $taskReference): array {
            // Match the native Economy -> Client command order before acquiring the named grant and source locks.
            DB::table('client_api_mutex')->where('id', 1)->lockForUpdate()->firstOrFail();
            $principal = app(AgentAccessIdentity::class)->require($request, true);
            self::authorize($request, $principal, $tool, $args, $source);
            $client = Client::query()->findOrFail($args['client_id']);
            $id = self::object($source, $args);
            $before = self::record($request, $client, $source, $id, lock: true);
            $native = self::nativeUpdate($request, $principal, $client, $source, $id, $args);
            $result = app(ClientApiErrors::class)->handle($native, fn () => app(ClientTimeController::class)->update($native, $client, $source, $id))->getData(true);
            if ($source === 'quick' && ! $result['replayed']) {
                self::requireOveruseAuthority($request, $before, $result['data']);
            }
            DB::afterCommit(fn () => Log::info('agent_access.client_time_usage', ['principal' => $principal->id, 'user_id' => $principal->user_id,
                'client_id' => $client->id, 'source' => $source, 'entry_id' => $id, 'operation_id' => $result['operation_id'], 'replayed' => $result['replayed'],
                'correlation_id' => $correlation, 'task_reference' => $taskReference]));

            return Arr::only($result, ['operation_id', 'replayed']) + ['data' => Arr::only($result['data'], [...self::FIELDS, 'note', 'invoice_text'])];
        }, advance: false);
    }

    public static function validateTaskTimeGrant(int $client, int $id, User $actor): void
    {
        $request = Request::create('/api/v1/clients/'.$client.'/time-usage/task/'.$id);
        $request->setUserResolver(static fn () => $actor);
        self::record($request, Client::query()->findOrFail($client), 'task', $id, lock: true);
    }

    private static function listing(Request $request, Client $client, array $args): array
    {
        $accepted = [];
        foreach (self::SOURCES as $source => [$permission]) {
            if (app(DomainApiAuthorization::class)->permits($request, $permission)) {
                $accepted[$source] = true;
            }
        }
        $rows = app(BuildClientTimeUsageEntries::class)->handle($client, $request->user())->filter(function (array $row) use ($request, $client, $accepted): bool {
            if (! isset($accepted[$row['source']])) {
                return false;
            }
            try {
                self::record($request, $client, $row['source'], $row['id']);

                return true;
            } catch (ModelNotFoundException|ValidationException) {
                return false;
            } catch (HttpExceptionInterface $error) {
                if (in_array($error->getStatusCode(), [403, 404, 409], true)) {
                    return false;
                }
                throw $error;
            }
        })->values();
        $page = (int) ($args['page'] ?? 1);
        $size = (int) ($args['per_page'] ?? 25);
        $items = $rows->forPage($page, $size)->map(static fn (array $row) => Arr::only($row, ['id', 'source', 'label', 'context', 'work_date',
            'minutes', 'can_edit', 'customer_charge_reversed', 'current_rate_source', 'rate_options']))->values()->all();

        return ['data' => $items, 'current_page' => $page, 'per_page' => $size, 'total' => $rows->count()];
    }

    private static function record(Request $request, Client $client, string $source, int $id, bool $lock = false): Model
    {
        app(DomainApiAuthorization::class)->authorize($request, self::SOURCES[$source][0]);
        if ($source === 'quick') {
            if ($lock) {
                AgentCommercialRecords::consumptionScope($client->id, $id);
            }
            $row = app(TimebankCorrectionWorkflow::class)->source($request, $client, $source, $id);
            abort_unless((int) $row->contractItem?->contract_id === (int) $row->contract_id, 409);

            return $row;
        }
        if ($source === 'ticket') {
            return $lock ? AgentTimebankCommands::ticketSource($request, $client, $id)
                : app(TimebankCorrectionWorkflow::class)->source($request, $client, $source, $id);
        }
        $taskId = TaskTimeEntry::query()->whereKey($id)->value('task_id');
        $task = Task::query()->where('client_id', $client->id)->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($taskId);
        app(TaskApiScope::class)->assert($task, $request->user());
        abort_unless(($task->owner_type === $client->getMorphClass() && (int) $task->owner_id === $client->id)
            || ($task->owner instanceof Ticket && (int) $task->owner->client_id === $client->id), 404);
        if ($task->owner instanceof Ticket) {
            app(DomainApiAuthorization::class)->authorize($request, 'ticket.view');
        }

        return TaskTimeEntry::query()->where('task_id', $task->id)->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($id);
    }

    private static function nativeUpdate(Request $original, stdClass $principal, Client $client, string $source, int $id, array $args): Request
    {
        $route = Route::getRoutes()->getByName('api.v1.clients.time.update');
        abort_unless($route, 503);
        $route = clone $route;
        $path = '/api/v1/clients/'.$client->id.'/time-usage/'.$source.'/'.$id;
        $request = Request::create($path, 'PATCH', Arr::only($args, ['work_date', 'minutes', 'note', 'invoice_text', 'time_rate_source']), server: ['HTTP_ACCEPT' => 'application/json']);
        $request->setUserResolver($original->getUserResolver());
        $route->bind($request);
        $route->setParameter('client', $client);
        $request->setRouteResolver(static fn () => $route);
        $request->headers->set('If-Match', $args['expected_revision']);
        $key = hash('sha256', implode(':', [$principal->id, $client->id, $source, $id, strtolower($args['idempotency_key'])]));
        $request->headers->set('Idempotency-Key', 'mcp:'.$key);

        return $request;
    }

    private static function requireOveruseAuthority(Request $request, ClientContractTimeConsumption $before, array $after): void
    {
        $overused = (int) $after['overused_minutes'];
        if ($overused > 0 && ($overused > $before->overused_minutes || $before->work_date->toDateString() !== substr($after['work_date'], 0, 10))) {
            $policy = app(ClientTimebankQuickPolicy::class)->get();
            abort_unless($policy['quick_timebank_allow_overuse'] && $request->user()->can('commercial.timebank.overconsume'), 403);
        }
    }

    private static function authorize(Request $request, stdClass $principal, string $tool, array $args, ?string $source): void
    {
        abort_unless($principal->kind === 'employee', 403);
        app(DomainApiAuthorization::class)->authorize($request, 'client.view');
        abort_unless(AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('client_id', (int) $args['client_id'])
            ->where('object_id', $source === null ? 0 : self::object($source, $args))->exists(), 403);
    }

    private static function source(string $tool): ?string
    {
        foreach (array_keys(self::SOURCES) as $source) {
            if ($tool === self::name($source) || $tool === self::name($source, true)) {
                return $source;
            }
        }

        return null;
    }

    private static function name(string $source, bool $write = false): string
    {
        return 'nexum.clients.'.($write ? 'update_' : '').$source.'_time_usage';
    }

    private static function object(string $source, array $args): int
    {
        return (int) $args[self::SOURCES[$source][1]];
    }
}
