<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

class EnforceTechRoutePermission
{
    /**
     * Route names that are user-owned surfaces rather than domain permission surfaces.
     */
    private const EXEMPT_ROUTE_PATTERNS = [
        'tech.invite.*',
        'tech.profile.*',
        // Mailbox owners and audit operators use controller-level account scope instead of one
        // broad route permission; neither account administration nor inbox access may substitute.
        'tech.mail.index',
        'tech.mail.attachments.download',
        'tech.mail.raw-source.show',
        'tech.mail.broadcast.auth',
        'tech.mail.access.*',
        'tech.mail.unread-handover.*',
        'tech.mail.signature.*',
        'tech.inbox.index',
        'tech.inbox.show',
        'tech.inbox.download',
        // Exact-object checks allow a Ticket technician to review only the linked AI revision.
        'tech.knowledge.revisions.show',
        'tech.knowledge.revisions.approve',

        'tech.context.set',
    ];

    /**
     * Map tech route names to the permission required to open or mutate that surface.
     * More specific patterns must stay before broader domain fallbacks.
     */
    private const ROUTE_PERMISSION_PATTERNS = [
        'tech.absences.create' => 'workday.absence_manage_own',
        'tech.absences.store' => 'workday.absence_manage_own',
        'tech.absences.update' => 'workday.absence_manage_own',
        'tech.absences.cancel' => 'workday.absence_manage_own',
        'tech.absences.*' => 'workday.absence_view_own',
        'tech.admin.settings.workday*' => 'workday.manage_settings',
        'tech.workday-reminders.*' => 'workday.view_own',
        'tech.workdays.overview*' => 'workday.view_all',
        'tech.workdays.create' => 'workday.manage_own',
        'tech.workdays.allocations' => 'workday.manage_own',
        'tech.workdays.task-conversions.*' => 'workday.manage_own',
        'tech.workdays.draft' => 'workday.manage_own',
        'tech.workdays.save' => 'workday.manage_own',
        'tech.workdays.correction' => 'workday.manage_own',
        'tech.workdays.confirm' => 'workday.confirm_own',
        'tech.workdays.*' => 'workday.view_own',
        'tech.dashboard' => 'warroom.view',
        'tech.my-day.*' => 'warroom.view',
        'tech.reports.*' => 'report.view',
        'tech.admin.system.signals.settings.*' => 'signal.rule.manage',
        'tech.admin.system.signals.rules.create' => 'signal.rule.manage',
        'tech.admin.system.signals.rules.store' => 'signal.rule.manage',
        'tech.admin.system.signals.rules.update' => 'signal.rule.manage',
        'tech.admin.system.signals.executions.retry' => 'signal.action.execute',
        'tech.admin.system.signals.rules.*' => 'signal.view',
        'tech.admin.system.signals.*' => 'signal.view',
        'tech.signals.rules.create' => 'signal.rule.manage',
        'tech.signals.rules.store' => 'signal.rule.manage',
        'tech.signals.rules.update' => 'signal.rule.manage',
        'tech.signals.executions.retry' => 'signal.action.execute',
        'tech.signals.rules.*' => 'signal.view',
        'tech.signals.*' => 'signal.view',
        'tech.admin.settings.marketing*' => 'marketing.settings.manage',
        'tech.admin.settings.lead-intelligence*' => 'sales.lead_manage',
        'tech.lead-intelligence.*' => 'sales.lead_manage',
        'tech.marketing.lists.create' => 'marketing.list.manage',
        'tech.marketing.lists.store' => 'marketing.list.manage',
        'tech.marketing.lists.edit' => 'marketing.list.manage',
        'tech.marketing.lists.update' => 'marketing.list.manage',
        'tech.marketing.lists.destroy' => 'marketing.list.manage',
        'tech.marketing.lists.refresh' => 'marketing.list.manage',
        'tech.marketing.lists.contacts.*' => 'marketing.list.manage',
        'tech.marketing.campaigns.create' => 'marketing.campaign.create',
        'tech.marketing.campaigns.store' => 'marketing.campaign.create',
        'tech.marketing.campaigns.ai-plan' => 'marketing.campaign.edit',
        'tech.marketing.campaigns.content-sources.*' => 'marketing.campaign.edit',
        'tech.marketing.campaigns.schedule.*' => 'marketing.campaign.edit',
        'tech.marketing.campaigns.emails.*' => 'marketing.campaign.edit',
        'tech.marketing.campaigns.approve' => 'marketing.campaign.approve',
        'tech.marketing.campaigns.send-due' => 'marketing.campaign.send',
        'tech.marketing.*' => 'marketing.view',

        'tech.admin.system.version-status' => 'system.view',
        'tech.admin.index' => 'system.view',
        'tech.admin.notification-channels.*' => 'notification.manage_channels',

        'tech.admin.user_management.roles.*' => 'user.manage_roles',
        'tech.admin.user_management.permissions.*' => 'user.manage_permissions',
        'tech.admin.user_management.2fa-settings*' => 'user.manage_2fa',
        'tech.admin.user_management.sso*' => 'user.manage_2fa',
        'tech.admin.user_management.invite.*' => 'user.invite',
        'tech.admin.user_management.create' => 'user.create',
        'tech.admin.user_management.store' => 'user.create',
        'tech.admin.user_management.status.*' => 'user.update',
        'tech.admin.user_management.profile.update' => 'user.update',
        'tech.admin.user_management.roles.update-user' => 'user.manage_roles',
        'tech.admin.user_management.show' => 'user.view',
        'tech.admin.user_management.*' => 'user.view',

        'tech.admin.settings.clients.*' => 'client.manage_settings',
        'tech.admin.settings.custom-fields.*' => 'customfield.manage_settings',
        'tech.admin.settings.calendar' => 'calendar.manage_settings',
        'tech.admin.settings.calendar.*' => 'calendar.manage_settings',
        'tech.admin.settings.economy' => 'economy.manage_settings',
        'tech.admin.settings.economy.rates.*' => 'commercial.rate_manage',
        'tech.admin.settings.economy.units.*' => 'economy.manage_settings',
        'tech.admin.settings.economy.*' => 'economy.manage_settings',
        'tech.admin.settings.email.accounts' => 'email.account_manage',
        'tech.admin.settings.email.accounts.*' => 'email.account_manage',
        'tech.admin.settings.email.canonical-cutover.*' => 'email.canonical_cutover_manage',
        'tech.admin.settings.email.correlation.*' => 'email.mailbox_sync_manage',
        'tech.admin.settings.email.ticket-correlation-conflicts.*' => 'email.account_manage',
        'tech.admin.settings.email.emergency-access.*' => 'email.break_glass_activate',
        'tech.admin.settings.email.config' => 'email.account_manage',
        'tech.admin.settings.email.config.*' => 'email.account_manage',
        'tech.admin.settings.email.rules' => 'email.rule_manage',
        'tech.admin.settings.email.rules.*' => 'email.rule_manage',
        'tech.admin.settings.assets' => 'asset.manage_settings',
        'tech.admin.settings.assets.*' => 'asset.manage_settings',
        'tech.admin.settings.contacts' => 'contact.manage_settings',
        'tech.admin.settings.contacts.*' => 'contact.manage_settings',
        'tech.admin.settings.warroom' => 'warroom.manage_settings',
        'tech.admin.settings.warroom.*' => 'warroom.manage_settings',
        'tech.admin.settings.sales.*' => 'sales.manage_settings',
        'tech.admin.settings.storage.purchase-order-automation.*' => 'storage.purchase_import_policy_manage',
        'tech.admin.settings.storage.supplier-order-profiles.*' => 'storage.purchase_import_profile_manage',
        'tech.admin.settings.storage.*' => 'storage.manage_settings',
        'tech.admin.settings.tickets' => 'ticket.manage_settings',
        'tech.admin.settings.tickets.rules.store' => 'ticket.rule_publish',
        'tech.admin.settings.tickets.rules.update' => 'ticket.rule_publish',
        'tech.admin.settings.tickets.rules.toggle' => 'ticket.rule_publish',
        'tech.admin.settings.tickets.rules.destroy' => 'ticket.rule_publish',
        'tech.admin.settings.tickets.rules' => 'ticket.manage_rules',
        'tech.admin.settings.tickets.rules.executions.actions.retry' => 'ticket.rule_retry',
        'tech.admin.settings.tickets.rules.executions.rerun.preview' => 'ticket.rule_full_rerun',
        'tech.admin.settings.tickets.rules.executions.rerun.store' => 'ticket.rule_full_rerun',
        'tech.admin.settings.tickets.rules.executions.index' => 'ticket.rule_execution_view',
        'tech.admin.settings.tickets.rules.executions.show' => 'ticket.rule_execution_view',
        'tech.admin.settings.tickets.rules.show' => 'ticket.manage_rules',
        'tech.admin.settings.tickets.rules.*' => 'ticket.manage_rules',
        'tech.admin.settings.tickets.workflows.*' => 'ticket.manage_workflows',
        'tech.admin.settings.tickets.assignment-rules.*' => 'ticket.manage_rules',
        'tech.admin.settings.tickets.*' => 'ticket.manage_settings',
        'tech.admin.settings.tasks' => 'task.manage_settings',
        'tech.admin.settings.tasks.*' => 'task.manage_settings',
        'tech.admin.task-templates.*' => 'task.manage_templates',
        'tech.admin.settings.knowledge' => 'knowledge.manage_settings',
        'tech.admin.settings.knowledge.*' => 'knowledge.manage_settings',
        'tech.admin.settings.risk' => 'risk.manage_settings',
        'tech.admin.settings.risk.*' => 'risk.manage_settings',
        'tech.admin.settings.cs.timebank-policy*' => 'commercial.contract_manage',
        'tech.admin.settings.cs.*' => 'commercial.view',

        'tech.admin.system.category.*' => 'taxonomy.manage_categories',
        'tech.admin.system.tag.*' => 'taxonomy.manage_tags',
        'tech.admin.system.integrations.cloudfactory.connect' => 'integration.cloudfactory_manage',
        'tech.admin.system.integrations.cloudfactory.update' => 'integration.cloudfactory_manage',
        'tech.admin.system.integrations.cloudfactory.revoke' => 'integration.cloudfactory_manage',
        'tech.admin.system.integrations.cloudfactory.sync' => 'integration.cloudfactory_manage',
        'tech.admin.system.integrations.cloudfactory.validation' => 'integration.cloudfactory_manage',
        'tech.admin.system.integrations.cloudfactory.catalogue.update' => 'integration.cloudfactory_manage',
        'tech.admin.system.integrations.cloudfactory.conflicts.*' => 'integration.cloudfactory_manage',
        'tech.admin.system.integrations.cloudfactory.*' => 'integration.cloudfactory_view',
        'tech.admin.system.integrations.ai.privacy.policy.*' => 'integration.ai_policy_manage',
        'tech.admin.system.integrations.ai.privacy.providers.*' => 'integration.ai_governance_manage',
        'tech.admin.system.integrations.ai.privacy.models.*' => 'integration.ai_governance_manage',
        'tech.admin.system.integrations.ai.privacy.agents.*' => 'integration.ai_governance_manage',
        'tech.admin.system.integrations.ai.privacy.workloads.*' => 'integration.ai_workload_manage',
        'tech.admin.system.integrations.ai.privacy.bindings.*' => 'integration.ai_workload_manage',
        'tech.admin.system.integrations.ai.privacy.*' => 'integration.ai_audit_view',
        'tech.admin.system.integrations.ai.*' => 'integration.ai_manage',
        'tech.admin.system.integrations.api.*' => 'integration.api_manage',
        'tech.admin.system.integrations.email-providers.*' => 'integration.email_provider_manage',
        'tech.admin.system.integrations.book-stack.*' => 'integration.bookstack_manage',
        'tech.admin.system.integrations.rmm-alert-rules.*' => 'integration.rmm_manage',
        'tech.admin.system.integrations.nable_rmm.*' => 'integration.rmm_manage',
        'tech.admin.system.integrations.tactical_rmm.*' => 'integration.rmm_manage',
        'tech.admin.system.integrations.*' => 'integration.view',
        'tech.admin.system.customer-portal.invitations.store' => 'customer_portal.invite',
        'tech.admin.system.customer-portal.invitations.revoke' => 'customer_portal.manage',
        'tech.admin.system.customer-portal.memberships.disable' => 'customer_portal.manage',
        'tech.admin.system.customer-portal.*' => 'customer_portal.view',
        'tech.admin.system.intake.forms.create' => 'intake.manage',
        'tech.admin.system.intake.forms.store' => 'intake.manage',
        'tech.admin.system.intake.forms.edit' => 'intake.manage',
        'tech.admin.system.intake.forms.update' => 'intake.manage',
        'tech.admin.system.intake.forms.toggle' => 'intake.manage',
        'tech.admin.system.intake.submissions.reviewed' => 'intake.submission_review',
        'tech.admin.system.intake.submissions.route-task' => 'intake.submission_review',
        'tech.admin.system.intake.submissions.route-ticket' => 'intake.submission_review',
        'tech.admin.system.intake.submissions.link-existing' => 'intake.submission_review',
        'tech.admin.system.intake.submissions.outcome' => 'intake.submission_review',
        'tech.admin.system.intake.submissions.route-sales' => 'intake.submission_review',
        'tech.admin.system.intake.attachments.download' => 'intake.view',
        'tech.admin.system.intake.*' => 'intake.view',
        'tech.admin.system.booking.settings.create' => 'booking.manage',
        'tech.admin.system.booking.settings.store' => 'booking.manage',
        'tech.admin.system.booking.settings.edit' => 'booking.manage',
        'tech.admin.system.booking.settings.update' => 'booking.manage',
        'tech.admin.system.booking.settings.toggle' => 'booking.manage',
        'tech.admin.system.booking.requests.confirm' => 'booking.request_review',
        'tech.admin.system.booking.requests.decline' => 'booking.request_review',
        'tech.admin.system.booking.*' => 'booking.view',
        'tech.admin.system.data-exchange.profiles.create' => 'data_exchange.manage',
        'tech.admin.system.data-exchange.profiles.edit' => 'data_exchange.manage',
        'tech.admin.system.data-exchange.runs.store' => 'data_exchange.run',
        'tech.admin.system.data-exchange.files.download' => 'data_exchange.download',
        'tech.admin.system.data-exchange.imports.dry-run' => 'data_exchange.import',
        'tech.admin.system.data-exchange.imports.commit' => 'data_exchange.approve_import',
        'tech.admin.system.data-exchange.schedules.*' => 'data_exchange.schedule',
        'tech.admin.system.data-exchange.delivery-targets.*' => 'data_exchange.delivery',
        'tech.admin.system.data-exchange.*' => 'data_exchange.view',
        'tech.admin.system.relationships.create' => 'relationships.manage',
        'tech.admin.system.relationships.store' => 'relationships.manage',
        'tech.admin.system.relationships.edit' => 'relationships.manage',
        'tech.admin.system.relationships.update' => 'relationships.manage',
        'tech.admin.system.relationships.rotate-secrets' => 'relationships.manage',
        'tech.admin.system.relationships.documentations.push' => 'relationships.sync',
        'tech.admin.system.relationships.knowledge.push' => 'relationships.sync',
        'tech.admin.system.relationships.*' => 'relationships.view',
        'tech.admin.system.company-profile.*' => 'system.settings_manage',
        'tech.admin.system.branding.*' => 'system.settings_manage',
        'tech.admin.nextcloud.connections.sync' => 'nextcloud.sync',
        'tech.admin.nextcloud.connections.test-talk-bot' => 'nextcloud.talk_manage',
        'tech.admin.nextcloud.connections.users' => 'nextcloud.user_mapping_manage',
        'tech.admin.nextcloud.connections.groups' => 'nextcloud.user_mapping_manage',
        'tech.admin.nextcloud.connections.calendars' => 'nextcloud.sync',
        'tech.admin.nextcloud.connections.folders*' => 'nextcloud.folder_manage',
        'tech.admin.nextcloud.user-mappings.*' => 'nextcloud.user_mapping_manage',
        'tech.admin.nextcloud.group-mappings.*' => 'nextcloud.user_mapping_manage',
        'tech.admin.nextcloud.calendar-mappings.*' => 'nextcloud.sync',
        'tech.admin.nextcloud.folder-mappings.*' => 'nextcloud.folder_manage',
        'tech.admin.nextcloud.*' => 'nextcloud.connection_manage',
        'tech.admin.system.queues-workers.*' => 'system.queue_manage',
        'tech.admin.system.templatesManagement.email.*' => 'email.template_manage',
        'tech.admin.system.templatesManagement.doc.*' => 'documentation.manage_templates',
        'tech.admin.system.templatesManagement.*' => 'system.settings_manage',

        'tech.clients.licenses.issue' => 'integration.cloudfactory_write',
        'tech.clients.licenses.quantity' => 'integration.cloudfactory_write',
        'tech.clients.licenses.renewal' => 'integration.cloudfactory_write',
        'tech.clients.licenses.status' => 'integration.cloudfactory_write',
        'tech.clients.licenses.*' => 'client.view',
        'tech.clients.assets.*' => 'asset.view',
        'tech.clients.contracts.timebank-consumptions.store' => 'commercial.timebank.quick-consume',
        'tech.clients.time-usage.update' => 'client.view',
        'tech.clients.timebank-corrections.*' => 'commercial.timebank.view',
        'tech.clients.settings.*' => 'client.manage_settings',
        'tech.clients.users.index' => 'contact.view',
        'tech.clients.user_management.index' => 'contact.view',
        'tech.clients.user.show' => 'contact.view',
        'tech.clients.user.create' => 'contact.create',
        'tech.clients.user.store' => 'contact.create',
        'tech.clients.user.edit' => 'contact.update',
        'tech.clients.user.update' => 'contact.update',
        'tech.clients.user.delete' => 'contact.delete',
        'tech.clients.create' => 'client.create',
        'tech.clients.store' => 'client.create',
        'tech.clients.tripletex.review' => 'client.update',
        'tech.clients.tripletex.link' => 'client.update',
        'tech.clients.edit' => 'client.update',
        'tech.clients.update' => 'client.update',
        'tech.clients.delete' => 'client.delete',
        'tech.clients.destroy' => 'client.delete',
        'tech.clients.*.delete' => 'client.delete',
        'tech.clients.*.destroy' => 'client.delete',
        'tech.clients.*.create' => 'client.create',
        'tech.clients.*.store' => 'client.create',
        'tech.clients.*.edit' => 'client.update',
        'tech.clients.*.update' => 'client.update',
        'tech.clients.*' => 'client.view',
        'tech.client.*' => 'client.view',
        'tech.contacts.context.clear' => 'contact.view',
        'tech.contacts.create' => 'contact.create',
        'tech.contacts.store' => 'contact.create',
        'tech.contacts.edit' => 'contact.update',
        'tech.contacts.update' => 'contact.update',
        'tech.contacts.destroy' => 'contact.delete',
        'tech.contacts.*' => 'contact.view',

        'tech.telephony.*' => 'telephony.view',

        'tech.assets.create' => 'asset.create',
        'tech.assets.store' => 'asset.create',
        'tech.assets.edit' => 'asset.update',
        'tech.assets.update' => 'asset.update',
        'tech.assets.delete' => 'asset.delete',
        'tech.assets.destroy' => 'asset.delete',
        'tech.assets.*.create' => 'asset.create',
        'tech.assets.*.store' => 'asset.create',
        'tech.assets.*.edit' => 'asset.update',
        'tech.assets.*.update' => 'asset.update',
        'tech.assets.*.delete' => 'asset.delete',
        'tech.assets.*.destroy' => 'asset.delete',
        'tech.assets.*' => 'asset.view',

        'tech.tickets.assign' => 'ticket.assign',
        'tech.tickets.close' => 'ticket.close',
        'tech.tickets.messages.store' => 'ticket.reply_customer',
        'tech.tickets.time-entries.*' => 'ticket.register_time',
        'tech.tickets.create' => 'ticket.create',
        'tech.tickets.create.context' => 'ticket.create',
        'tech.tickets.store' => 'ticket.create',
        'tech.tickets.edit' => 'ticket.update',
        'tech.tickets.update' => 'ticket.update',
        'tech.tickets.merge' => 'ticket.update',
        'tech.tickets.relationships.escalate' => 'relationships.escalate',
        'tech.tickets.documentation-request' => 'ticket.update',
        'tech.tickets.not-ticket' => 'ticket.delete',
        'tech.tickets.destroy' => 'ticket.delete',
        'tech.tickets.workflow.*' => 'ticket.update',
        'tech.tickets.portal-visibility.update' => 'ticket.update',
        'tech.tickets.cost-entries.*' => 'ticket.update',
        'tech.tickets.sales-quote.send' => 'sales.email_send',
        'tech.tickets.sales-quote.accept-message' => 'ticket.approval_record',
        'tech.tickets.sales-quote.void' => 'sales.quote_manage',
        'tech.tickets.sales-quote.*' => 'sales.quote_manage',
        'tech.tickets.*' => 'ticket.view',

        'tech.tasks.assign' => 'task.assign',
        'tech.tasks.complete' => 'task.complete',
        'tech.tasks.create' => 'task.create',
        'tech.tasks.store' => 'task.create',
        'tech.tasks.edit' => 'task.update',
        'tech.tasks.update' => 'task.update',
        'tech.tasks.time-entries.*' => 'task.update',
        'tech.tasks.status.*' => 'task.update',
        'tech.tasks.checklist.*' => 'task.update',
        'tech.tasks.*' => 'task.view',
        'tech.task-templates.*' => 'task.create',

        'tech.calendar.events.store' => 'calendar.create',
        'tech.calendar.events.update' => 'calendar.update',
        'tech.calendar.events.destroy' => 'calendar.delete',
        'tech.calendar.*' => 'calendar.view',

        'tech.knowledge.create' => 'knowledge.manage_drafts',
        'tech.knowledge.revisions.reject' => 'knowledge.approve',
        'tech.knowledge.revisions.publish' => 'knowledge.publish',
        'tech.knowledge.revisions.retry' => 'knowledge.publish',
        'tech.knowledge.revisions.rollback' => 'knowledge.rollback',
        'tech.knowledge.store' => 'knowledge.manage_drafts',
        'tech.knowledge.edit' => 'knowledge.manage_drafts',
        'tech.knowledge.update' => 'knowledge.manage_drafts',
        'tech.knowledge.destroy' => 'knowledge.delete',
        'tech.knowledge.book-stack.accept-remote' => 'knowledge.manage_drafts',
        'tech.knowledge.book-stack.keep-nexum' => 'knowledge.update',
        'tech.knowledge.*.create' => 'knowledge.create',
        'tech.knowledge.*.store' => 'knowledge.create',
        'tech.knowledge.*.edit' => 'knowledge.update',
        'tech.knowledge.*.update' => 'knowledge.update',
        'tech.knowledge.*.destroy' => 'knowledge.delete',
        'tech.knowledge.*' => 'knowledge.view',
        'tech.ai.chats.*' => 'integration.ai_manage',

        'tech.documentations.shipping-carriers.create' => 'documentation.carrier_manage',
        'tech.documentations.shipping-carriers.store' => 'documentation.carrier_manage',
        'tech.documentations.shipping-carriers.edit' => 'documentation.carrier_manage',
        'tech.documentations.shipping-carriers.update' => 'documentation.carrier_manage',
        'tech.documentations.shipping-carriers.*' => 'documentation.view',
        'tech.documentations.create' => 'documentation.create',
        'tech.documentations.store' => 'documentation.create',
        'tech.documentations.edit' => 'documentation.update',
        'tech.documentations.update' => 'documentation.update',
        'tech.documentations.destroy' => 'documentation.delete',
        'tech.documentations.*.create' => 'documentation.create',
        'tech.documentations.*.store' => 'documentation.create',
        'tech.documentations.*.edit' => 'documentation.update',
        'tech.documentations.*.update' => 'documentation.update',
        'tech.documentations.*.destroy' => 'documentation.delete',
        'tech.documentations.*' => 'documentation.view',

        'tech.contracts.*' => 'commercial.contract_manage',
        'tech.packages.*' => 'commercial.package_manage',
        'tech.services.*' => 'commercial.service_manage',
        'tech.rates.*' => 'commercial.rate_manage',
        'tech.costs.*' => 'commercial.cost_manage',
        'tech.legal.*' => 'commercial.contract_manage',
        'tech.sla.*' => 'commercial.sla_manage',

        'tech.economy.orders.generate' => 'economy.generate_orders',
        'tech.economy.orders.export' => 'data_exchange.run',
        'tech.economy.orders.portal-visibility.update' => 'economy.order_manage',
        'tech.economy.orders.destroy' => 'economy.delete_orders',
        'tech.economy.orders.lines.destroy' => 'economy.delete_orders',
        'tech.economy.orders.*' => 'economy.order_manage',

        'tech.inbox.delete' => 'email.inbox_manage',
        'tech.inbox.spam' => 'email.inbox_manage',
        'tech.inbox.poll' => 'email.inbox_manage',
        'tech.inbox.*' => 'email.inbox_view',
        'tech.mail.*' => 'email.inbox_view',

        'tech.risk.create' => 'risk.create',
        'tech.risk.store' => 'risk.create',
        'tech.risk.edit' => 'risk.update',
        'tech.risk.update' => 'risk.update',
        'tech.risk.destroy' => 'risk.delete',
        'tech.risk.items.store' => 'risk.update',
        'tech.risk.items.update' => 'risk.update',
        'tech.risk.items.destroy' => 'risk.delete',
        'tech.risk.updates.destroy' => 'risk.delete',
        'tech.risk.*' => 'risk.view',

        'tech.sales.quote.approval.approve' => 'sales.quote.approve',
        'tech.sales.quote.approval.reject' => 'sales.quote.approve',
        'tech.sales.quote.approval.changes' => 'sales.quote.approve',
        'tech.sales.quote.*' => 'sales.quote_manage',
        'tech.sales.leads.*' => 'sales.lead_manage',
        'tech.sales.create' => 'sales.opportunity_manage',
        'tech.sales.store' => 'sales.opportunity_manage',
        'tech.sales.update' => 'sales.opportunity_manage',
        'tech.sales.lost' => 'sales.opportunity_manage',
        'tech.sales.reopen' => 'sales.opportunity_manage',
        'tech.sales.*' => 'sales.view',

        'tech.storage.purchase-order-imports.lines.map' => 'storage.purchase_import_resolve',
        'tech.storage.purchase-order-imports.correct-manually' => 'storage.purchase_import_resolve',
        'tech.storage.purchase-order-imports.lines.create-item' => 'storage.purchase_import_execute',
        'tech.storage.purchase-order-imports.retry' => 'storage.purchase_import_execute',
        'tech.storage.purchase-order-imports.finalize' => 'storage.purchase_import_execute',
        'tech.storage.purchase-order-imports.reject' => 'storage.purchase_import_execute',
        'tech.storage.purchase-order-imports.repair' => 'storage.purchase_import_execute',
        'tech.storage.purchase-order-imports.*' => 'storage.purchase_import_view',
        'tech.storage.receipts.reverse' => 'storage.purchase_reverse',
        'tech.storage.purchase-orders.receipts.store' => 'storage.purchase_receive',
        'tech.storage.purchase-orders.receive' => 'storage.purchase_receive',
        'tech.storage.receiving.*' => 'storage.purchase_receive',
        'tech.storage.purchase-orders.create' => 'storage.purchase_manage',
        'tech.storage.purchase-orders.store' => 'storage.purchase_manage',
        'tech.storage.purchase-orders.edit' => 'storage.purchase_manage',
        'tech.storage.purchase-orders.update' => 'storage.purchase_manage',
        'tech.storage.purchase-orders.lines.cancel' => 'storage.purchase_manage',
        'tech.storage.purchase-orders.close' => 'storage.purchase_manage',
        'tech.storage.purchase-orders.cancel' => 'storage.purchase_manage',
        'tech.storage.purchase-orders.shipments.status.update' => 'storage.purchase_manage',
        'tech.storage.purchase-orders.shipments.trackings.store' => 'storage.purchase_manage',
        'tech.storage.purchase-orders.shipments.*' => 'storage.purchase_manage',
        'tech.storage.purchase-orders.*' => 'storage.purchase_view',
        'tech.storage.picking.pick' => 'storage.pick',
        'tech.storage.picking*' => 'storage.pick',
        'tech.storage.items.adjust' => 'storage.stock_adjust',
        'tech.storage.items.create' => 'storage.item_manage',
        'tech.storage.items.store' => 'storage.item_manage',
        'tech.storage.items.edit' => 'storage.item_manage',
        'tech.storage.items.update' => 'storage.item_manage',
        'tech.storage.items.destroy' => 'storage.item_manage',
        'tech.storage.boxes.*' => 'storage.item_manage',
        'tech.storage.*' => 'storage.view',
    ];

    /** Admin discovery uses the same ordered route table as browser authorization. */
    public function allowsRoute(\App\Models\Core\User $actor, string $routeName): bool
    {
        $permission = $this->permissionForRoute($routeName);

        return $permission !== null && $this->allowsActor($actor, $permission);
    }

    /** Reuse the browser permission decision from typed domain APIs without a session bridge. */
    public function allowsPermission(Request $request, string $permission): bool
    {
        $actor = $request->user();

        return $actor instanceof \App\Models\Core\User && $this->allowsActor($actor, $permission);
    }

    /** Jobs use the same current actor policy without fabricating an HTTP request. */
    public function allowsActor(\App\Models\Core\User $actor, string $permission): bool
    {
        if (! Permission::query()->where('name', $permission)->where('guard_name', 'web')->exists()) {
            return false;
        }
        if ($actor->hasRole('Superuser')) {
            return true;
        }
        $admin = $actor->roles()->where('name', 'Admin')->first();

        return ($admin && ! $admin->permissions()->exists()) || $actor->can($permission);
    }

    public function handle(Request $request, Closure $next)
    {
        $routeName = $request->route()?->getName();

        if (! $routeName || $this->isExempt($routeName)) {
            return $next($request);
        }

        $permission = $this->permissionForRoute($routeName);

        if (! $permission) {
            abort(403, 'No permission rule is defined for this route.');
        }

        if (! Permission::query()->where('name', $permission)->where('guard_name', 'web')->exists()) {
            abort(403, 'Required permission is not configured.');
        }

        if ($this->hasPrivilegedFallbackAccess($request)) {
            return $next($request);
        }

        if ($request->user()?->can($permission)) {
            return $next($request);
        }

        abort(403, 'Missing permission: '.$permission);
    }

    private function isExempt(string $routeName): bool
    {
        foreach (self::EXEMPT_ROUTE_PATTERNS as $pattern) {
            if (Str::is($pattern, $routeName)) {
                return true;
            }
        }

        return false;
    }

    private function permissionForRoute(string $routeName): ?string
    {
        foreach (self::ROUTE_PERMISSION_PATTERNS as $pattern => $permission) {
            if (Str::is($pattern, $routeName)) {
                return $permission;
            }
        }

        return null;
    }

    private function hasPrivilegedFallbackAccess(Request $request): bool
    {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        if ($user->hasRole('Superuser')) {
            return true;
        }

        $adminRole = $user->roles()->where('name', 'Admin')->first();

        if (! $adminRole) {
            return false;
        }

        return ! $adminRole->permissions()->exists();
    }
}
