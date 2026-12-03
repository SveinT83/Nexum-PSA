<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Clients\ClientSite;
use App\Models\Core\User;
use App\Models\Tech\Work\Assets\Asset;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Contact\Models\Contact;
use App\Modules\Contact\Queries\ContactsForClient;
use App\Modules\Economy\Models\EconomyOrder;
use App\Modules\Sales\Models\SalesActivity;
use App\Modules\Sales\Models\SalesOpportunity;
use App\Modules\Sales\Models\SalesQuote;
use App\Modules\Task\Models\Task;
use App\Modules\Task\Models\TaskDependency;
use App\Modules\Task\Services\TaskApiScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use stdClass;

/** Explicit projections. Neither table names, relations, filters nor columns come from the client. */
final class AgentCustomerRecords
{
    private const RECORDS = [
        'sites' => [ClientSite::class, null, 'client.view', 'customers', 'customer locations', ['id', 'name', 'city', 'country', 'is_default']],
        'contacts' => [Contact::class, null, 'contact.view', 'customers', 'canonical contacts related to this customer or its sites', ['id', 'display_name', 'organization_name', 'job_title', 'status']],
        'opportunities' => [SalesOpportunity::class, null, 'sales.view', 'sales', 'sales opportunities', ['id', 'opportunity_key', 'title', 'status', 'expected_close_date', 'next_follow_up_at']],
        'sales_activities' => [SalesActivity::class, 'opportunity', 'sales.view', 'sales', 'sales activities', ['id', 'opportunity_id', 'type', 'direction', 'subject', 'created_at']],
        'quotes' => [SalesQuote::class, 'opportunity', 'sales.view', 'sales', 'sales quotes', ['id', 'opportunity_id', 'quote_key', 'status', 'updated_at']],
        'contracts' => [Contracts::class, null, 'commercial.contract_manage', 'customers', 'customer contracts', ['id', 'start_date', 'end_date', 'approval_status', 'accepted_at']],
        'tasks' => [Task::class, null, 'task.view', 'projects', 'visible tasks', ['id', 'title', 'status_id', 'priority_id', 'due_at', 'completed_at']],
        'assets' => [Asset::class, null, 'asset.view', 'operations', 'registered assets', ['id', 'name', 'type', 'status']],
        'orders' => [EconomyOrder::class, null, 'economy.order_manage', 'finance', 'economic orders', ['id', 'order_number', 'period_start', 'period_end', 'status', 'subtotal_ex_vat', 'vat_amount', 'total_inc_vat']],
    ];

    private const SEARCH = [
        'sites' => ['name', 'city'], 'contacts' => ['display_name'], 'opportunities' => ['title', 'opportunity_key'],
        'sales_activities' => ['subject'], 'quotes' => ['quote_key'], 'contracts' => ['approval_status'],
        'tasks' => ['title'], 'assets' => ['name', 'type'], 'orders' => ['order_number'],
    ];

    public static function definitions(): array
    {
        $definitions = [];
        foreach (self::RECORDS as $key => [$model,$relation,$permission,$pack,$label,$columns]) {
            $base = ['permission' => $permission, 'pack' => $pack];
            $definitions['nexum.'.$key.'.list'] = $base + [
                'description' => "List {$label} for one granted customer. Search literally in ".implode(', ', self::SEARCH[$key]).'. Sort by ID using direction. Keep the same filters and supply next_after as after on the next page.',
                'fields' => ['client_id' => 'id', 'after' => 'cursor?', 'limit' => 'limit?', 'q' => 'query?', 'direction' => 'direction?']];
            $definitions['nexum.'.$key.'.get'] = $base + [
                'description' => "Read a single record from {$label} by customer and record ID.",
                'fields' => ['client_id' => 'id', 'record_id' => 'id']];
        }

        return $definitions;
    }

    /** @param array{client_id: int, task_id: int, after?: int, limit?: int} $args */
    public static function relatedTasks(string $name, array $args, User $actor, stdClass $principal): array
    {
        $scope = app(TaskApiScope::class);
        $client = (int) $args['client_id'];
        $visible = $scope->visible(Task::query()->where('client_id', $client), $actor);
        $parent = (clone $visible)->findOrFail($args['task_id']);
        $scope->assert($parent, $actor);
        $grants = AgentAccessIdentity::grants($principal)->where('tool', $name)->where('client_id', $client);
        if (! (clone $grants)->where('object_id', 0)->exists()) {
            $visible->whereIn('id', $grants->select('object_id'));
        }
        if ($name === 'nexum.tasks.children') {
            return AgentRecordPage::read($visible->where('parent_id', $parent->id), [], $args, function (Task $child) use ($scope, $actor): array {
                $scope->assert($child, $actor);

                return $child->only(self::RECORDS['tasks'][5]);
            });
        }
        $dependencies = TaskDependency::query()->where('task_id', $parent->id)
            ->whereIn('depends_on_task_id', $visible->select('id'))->with('dependsOnTask');

        return AgentRecordPage::read($dependencies, [], $args, function (TaskDependency $edge) use ($scope, $actor): array {
            $scope->assert($edge->dependsOnTask, $actor);

            return $edge->only(['id', 'dependency_type', 'is_required']) + ['target' => $edge->dependsOnTask->only(['id', 'title'])];
        });
    }

    public static function read(string $name, array $args, User $actor): array
    {
        [, $key,$action] = explode('.', $name);
        [$model,$relation,,,$label,$columns] = self::RECORDS[$key];
        $client = (int) $args['client_id'];
        $query = $model::query();
        if ($model === Contact::class) {
            $query = app(ContactsForClient::class)->query(Client::findOrFail($client));
        } elseif ($relation !== null) {
            $query->whereHas($relation, fn (Builder $related): Builder => $related->where('client_id', $client));
        } else {
            $query->where('client_id', $client);
        }
        if ($model === Task::class) {
            $query = app(TaskApiScope::class)->visible($query, $actor);
        }
        if ($model === Asset::class) {
            $query->where(fn (Builder $asset) => $asset->whereNull('work_context_id')
                ->orWhereHas('workContext', fn (Builder $context) => $context->where('type', 'client')->where('client_id', $client)))
                ->where(fn (Builder $asset) => $asset->whereNull('site_id')
                    ->orWhereHas('site', fn (Builder $site) => $site->where('client_id', $client)))
                ->where(fn (Builder $asset) => $asset->whereNull('user_id')
                    ->orWhereHas('user.site', fn (Builder $site) => $site->where('client_id', $client)));
        }
        $project = function (Model $row) use ($actor, $columns, $action): array {
            if ($row instanceof Task) {
                app(TaskApiScope::class)->assert($row, $actor);
            }

            $record = $row->only($columns);
            if ($row instanceof SalesOpportunity && $action === 'get') {
                $record['revision'] = \App\Modules\Sales\Support\SalesRevision::of($row);
            }
            if ($row instanceof ClientSite && $action === 'get') {
                $record += $row->only(['address', 'co_address', 'zip', 'county']) + ['revision' => \App\Modules\Clients\Support\ClientRevision::of($row)];
            }

            return $record;
        };
        if ($action === 'get') {
            return $project($query->findOrFail((int) $args['record_id']));
        }

        return AgentRecordPage::read($query, self::SEARCH[$key], $args, $project);
    }
}
