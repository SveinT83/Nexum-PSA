<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Models\Core\User;
use App\Modules\Email\Models\EmailLog;
use App\Modules\Email\Services\MailboxAccess;
use App\Modules\Email\Services\ResolveMailboxAccessDecision;
use App\Modules\Marketing\Models\MarketingCampaign;
use App\Modules\Marketing\Models\MarketingCampaignEvent;
use App\Modules\Marketing\Models\MarketingCampaignRecipient;
use App\Modules\Marketing\Models\MarketingList;
use App\Modules\Marketing\Models\MarketingListMember;
use App\Modules\Marketing\Support\MarketingApiAccess;
use Illuminate\Database\Eloquent\Builder;
use stdClass;

final class AgentMarketingRecords
{
    public const PACKAGE = 'marketing_records';

    public const LIST_DETAIL = 'nexum.marketing.list';

    public const MEMBERS = 'nexum.marketing.list_members';

    public const MEMBER = 'nexum.marketing.list_member';

    public const CAMPAIGN = 'nexum.marketing.campaign';

    public const RECIPIENTS = 'nexum.marketing.campaign_recipients';

    public const RECIPIENT = 'nexum.marketing.campaign_recipient';

    public const EVENTS = 'nexum.marketing.campaign_events';

    private const PERMISSION = 'marketing.view';

    private const LIST = ['client_id' => 'id', 'marketing_list_id' => 'id'];

    private const CAMPAIGN_FIELDS = ['client_id' => 'id', 'marketing_campaign_id' => 'id'];

    public static function definitions(): array
    {
        $read = ['pack' => self::PACKAGE, 'permission' => self::PERMISSION, 'principal_kinds' => ['employee']];
        $page = ['after' => 'cursor?', 'limit' => 'limit?'];

        return [
            self::LIST_DETAIL => $read + [
                'description' => 'Count the verified members of a granted marketing list for one customer.',
                'fields' => self::LIST,
            ],
            self::MEMBERS => $read + [
                'description' => 'List verified customer memberships and their status in a granted marketing list.',
                'fields' => self::LIST + $page,
            ],
            self::MEMBER => $read + [
                'description' => 'Read one verified membership and its status in a granted marketing list for this customer.',
                'fields' => self::LIST + ['member_id' => 'id'],
            ],
            self::CAMPAIGN => $read + [
                'description' => 'Read current state and counts for the customer’s verified recipients and events in a granted campaign.',
                'fields' => self::CAMPAIGN_FIELDS,
            ],
            self::RECIPIENTS => $read + [
                'description' => 'List verified campaign recipients for the granted customer and sender, with delivery state and dates.',
                'fields' => self::CAMPAIGN_FIELDS + $page,
            ],
            self::RECIPIENT => $read + [
                'description' => 'Read status and delivery dates for one verified recipient in the granted campaign, customer and sender scope.',
                'fields' => self::CAMPAIGN_FIELDS + ['recipient_id' => 'id'],
            ],
            self::EVENTS => $read + [
                'description' => 'List event types and times for verified recipients in a granted campaign. Optionally filter by recipient ID.',
                'fields' => self::CAMPAIGN_FIELDS + ['recipient_id' => 'id?'] + $page,
            ],
        ];
    }

    public static function nativeOperations(): array
    {
        $list = '/api/v1/marketing/lists/{list}';
        $campaign = '/api/v1/marketing/campaigns/{campaign}';
        $routes = [
            self::LIST_DETAIL => [$list, 'List identifier and verified member count within one customer.'],
            self::MEMBERS => [$list.'/members', 'Page verified customer membership identifiers and statuses.'],
            self::MEMBER => [$list.'/members', 'Retrieve one verified membership from the native member collection.'],
            self::CAMPAIGN => [$campaign, 'Campaign state and verified recipient and event counts for the granted customer and sender.'],
            self::RECIPIENTS => [$campaign.'/recipients', 'Page verified recipient identifiers, statuses and dates for the granted customer and sender.'],
            self::RECIPIENT => [$campaign.'/recipients', 'Retrieve one verified recipient from the native recipient collection.'],
            self::EVENTS => [$campaign.'/events', 'Page verified customer and sender event types, dates and recipient identifiers.'],
        ];

        return array_map(static fn (array $route): array => ['method' => 'GET', 'path' => $route[0],
            'parity' => ['status' => 'partial', 'evidence' => $route[1]]], $routes);
    }

    public static function visible(stdClass $principal, string $tool): bool
    {
        return AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('object_id', '>', 0)->exists();
    }

    public static function validateGrant(string $field, int $client, int $id, User $actor): void
    {
        MarketingApiAccess::authorize($actor, [self::PERMISSION]);
        if ($field === 'marketing_list_id') {
            self::list($client, $id);

            return;
        }
        self::campaign($client, $id, $actor);
    }

    public static function read(string $tool, array $args, User $actor, stdClass $principal): array
    {
        MarketingApiAccess::authorize($actor, [self::PERMISSION]);
        $client = (int) $args['client_id'];
        $isList = isset($args['marketing_list_id']);
        $object = (int) ($isList ? $args['marketing_list_id'] : $args['marketing_campaign_id']);
        abort_unless(AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('client_id', $client)
            ->where('object_id', $object)->exists(), 403);

        if ($isList) {
            $list = self::list($client, $object);
            $members = self::customerRows($list->members()->getQuery(), $client);

            return match ($tool) {
                self::LIST_DETAIL => ['data' => ['id' => $list->id, 'member_count' => $members->count()]],
                self::MEMBERS => AgentRecordPage::read($members, [], $args, self::member(...)),
                self::MEMBER => ['data' => self::member($members->findOrFail($args['member_id']))],
            };
        }

        $campaign = self::campaign($client, $object, $actor);
        $recipients = self::recipients($campaign, $client);

        return match ($tool) {
            self::CAMPAIGN => ['data' => ['id' => $campaign->id, 'status' => $campaign->status,
                'recipient_count' => $recipients->count(), 'event_count' => self::events($campaign, $client)->count()]],
            self::RECIPIENTS => AgentRecordPage::read($recipients, [], $args, self::recipient(...)),
            self::RECIPIENT => ['data' => self::recipient($recipients->findOrFail($args['recipient_id']))],
            self::EVENTS => AgentRecordPage::read(self::events($campaign, $client)
                ->when(isset($args['recipient_id']), fn (Builder $rows) => $rows->where('marketing_campaign_recipient_id', $args['recipient_id'])),
                [], $args, self::event(...)),
        };
    }

    private static function list(int $client, int $id): MarketingList
    {
        return MarketingList::query()->whereHas('members', fn (Builder $rows) => self::customerRows($rows, $client))
            ->findOrFail($id);
    }

    private static function campaign(int $client, int $id, User $actor): MarketingCampaign
    {
        $campaign = MarketingCampaign::query()->with('emailAccount')->findOrFail($id);
        abort_unless($campaign->emailAccount
            && app(ResolveMailboxAccessDecision::class)->resolve($actor, $campaign->emailAccount, MailboxAccess::VIEW)->allowed, 404);
        abort_unless(self::recipients($campaign, $client)->exists(), 404);

        return $campaign;
    }

    private static function customerRows(Builder $rows, int $client): Builder
    {
        $table = $rows->getModel()->getTable();

        return $rows->where($table.'.client_id', $client)
            ->where(fn (Builder $row) => $row->whereNull($table.'.contact_id')->orWhereHas('contact',
                fn (Builder $contact) => $contact->where('status', 'active')))
            ->where(function (Builder $row) use ($table, $client): void {
                $row->whereHas('clientUser', fn (Builder $user) => $user->where('active', true)
                    ->whereHas('site', fn (Builder $site) => $site->where('client_id', $client))
                    ->where(fn (Builder $bridge) => $bridge->whereColumn('client_users.contact_id', $table.'.contact_id')
                        ->orWhere(fn (Builder $legacy) => $legacy->whereNull('client_users.contact_id')->whereNull($table.'.contact_id'))))
                    ->orWhere(fn (Builder $canonical) => $canonical->whereNull($table.'.client_user_id')
                        ->whereHas('contact.relations', fn (Builder $relation) => $relation
                            ->where('related_type', (new Client)->getMorphClass())->where('related_id', $client)
                            ->where(fn (Builder $dates) => $dates->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                            ->where(fn (Builder $dates) => $dates->whereNull('ends_at')->orWhere('ends_at', '>', now()))));
            });
    }

    private static function recipients(MarketingCampaign $campaign, int $client): Builder
    {
        return self::customerRows($campaign->recipients()->getQuery(), $client)
            ->whereHas('campaignEmail', fn (Builder $email) => $email->where('marketing_campaign_id', $campaign->id))
            ->where(function (Builder $rows) use ($campaign, $client): void {
                $rows->where(function (Builder $pending) use ($campaign, $client): void {
                    $pending->where('status', 'pending')->where('attempts', 0)->whereNull('sent_at')->whereNull('rfc_message_id')
                        ->whereHas('listMember', fn (Builder $member) => self::customerRows($member, $client)
                            ->whereIn('marketing_list_id', $campaign->audienceLists()->modelKeys())
                            ->whereColumn('marketing_list_members.email', 'marketing_campaign_recipients.email')
                            ->where(fn (Builder $same) => self::sameIdentityField($same, 'contact_id'))
                            ->where(fn (Builder $same) => self::sameIdentityField($same, 'client_user_id')));
                })->orWhere(fn (Builder $sent) => $sent->whereNotNull('sent_at')->whereExists(self::sendEvidence($campaign)));
            });
    }

    private static function sameIdentityField(Builder $members, string $field): Builder
    {
        $member = 'marketing_list_members.'.$field;
        $recipient = 'marketing_campaign_recipients.'.$field;

        return $members->whereColumn($member, $recipient)
            ->orWhere(fn (Builder $legacy) => $legacy->whereNull($member)->whereNull($recipient));
    }

    private static function sendEvidence(MarketingCampaign $campaign): Builder
    {
        // A campaign can change sender after a delivery. The native send log ties the
        // original sender to this exact message, campaign, sequence step and recipient.
        $evidence = EmailLog::query()->selectRaw('1')->where('direction', 'outbound')->where('scope', 'marketing')
            ->where('code', 'MARKETING_EMAIL_SENT')->where('account_id', $campaign->email_account_id)
            ->whereColumn('email_logs.rfc_message_id', 'marketing_campaign_recipients.rfc_message_id');
        $connection = $evidence->getConnection();
        $cast = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true) ? 'char' : 'text';
        $grammar = $connection->getQueryGrammar();

        foreach (['marketing_campaign_id' => 'marketing_campaign_id', 'marketing_campaign_email_id' => 'marketing_campaign_email_id',
            'marketing_campaign_recipient_id' => 'id'] as $key => $column) {
            $context = $grammar->wrap('email_logs.context_json->'.$key);
            $recipient = $grammar->wrap('marketing_campaign_recipients.'.$column);
            $evidence->whereRaw("cast($context as $cast) = cast($recipient as $cast)");
        }

        return $evidence;
    }

    private static function events(MarketingCampaign $campaign, int $client): Builder
    {
        return $campaign->events()->getQuery()->where('client_id', $client)
            ->whereIn('marketing_campaign_recipient_id', self::recipients($campaign, $client)->whereNotNull('sent_at')
                ->select('marketing_campaign_recipients.id')
                ->whereColumn('marketing_campaign_recipients.marketing_campaign_email_id', 'marketing_campaign_events.marketing_campaign_email_id')
                ->where(fn (Builder $recipient) => $recipient->whereColumn('marketing_campaign_recipients.contact_id', 'marketing_campaign_events.contact_id')
                    ->orWhere(fn (Builder $legacy) => $legacy->whereNull('marketing_campaign_recipients.contact_id')
                        ->whereNull('marketing_campaign_events.contact_id'))));
    }

    private static function member(MarketingListMember $member): array
    {
        return ['id' => $member->id, 'status' => $member->status];
    }

    private static function recipient(MarketingCampaignRecipient $recipient): array
    {
        return ['id' => $recipient->id, 'status' => $recipient->status,
            'due_at' => $recipient->due_at?->toISOString(), 'sent_at' => $recipient->sent_at?->toISOString()];
    }

    private static function event(MarketingCampaignEvent $event): array
    {
        return ['id' => $event->id, 'recipient_id' => (int) $event->marketing_campaign_recipient_id,
            'type' => $event->type, 'occurred_at' => $event->occurred_at?->toISOString()];
    }
}
