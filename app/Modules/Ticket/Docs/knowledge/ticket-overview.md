The Ticket domain is the operational work engine in Nexum PSA. A ticket represents work that needs attention from technicians, whether it was created manually, generated from inbound email, or created by future automation.

Tickets are used for support requests, lead-style requests from unknown senders, service work, internal follow-up, and other work that needs ownership, lifecycle, communication, SLA tracking, time registration, cost registration, and audit history.

The Ticket domain is module-owned and lives under `app/Modules/Ticket`. Routes are defined in `app/Modules/Ticket/routes.php`, controllers live in `app/Modules/Ticket/Controllers`, and views live in `app/Modules/Ticket/Views`.

## Create a Ticket from a client, contact or asset (Dev)

Available on Dev from 2 December 2026. Production availability is pending.

1. Open **Clients** and select a client. Choose **New Ticket** in the header or on the **Tickets** tab, including when the list is empty. To start with a specific contact or device, choose **New Ticket** on its row in **Contacts** or **Assets**, or open its detail page and choose **New Ticket** there. You need permission to create Tickets.
2. Check **Client**, **Site**, **Contact** and **Asset**. A contact with multiple valid links asks you to choose the client and site. If no active link is available, check the client and decide whether to continue without that contact. An internal asset opens without a client. On a customer asset, **Use assigned contact** selects the suggested person only when you click it.
3. Enter **Subject**. With Ticket read access, check **Open client tickets** for an existing case. Review **Customer portal** before saving. **Published** makes a client ticket available in the portal and requires Ticket update permission.
4. Choose **Create ticket**. With Ticket read access, the saved ticket opens. **Cancel** returns to the card or client tab you came from. If validation highlights a field, correct it and submit again. Changing the client clears dependent selections while retaining the subject and description.

## Main Workflows

Technicians work from the Ticket list, open a ticket, read activity, reply to customers, add internal notes, register time, reserve stock items, change workflow state, update assignment, and close the ticket when resolution requirements are met.

Administrators configure the ticket system from Ticket Settings. The current settings area controls queues, types, statuses, priorities, ticket rules, workflows, assignment rules, ticket assignment settings, outbound email account selection, and merge behavior.

Inbound email can create new tickets or link messages to existing tickets. Ticket Rules and Assignment Rules then classify, route, and assign the work.

Trusted API coordinators can complete the same customer-facing flow: publish an eligible Ticket,
send one idempotent public technician reply, inspect workflow decisions, transition to Resolved,
and close. Dedicated token abilities and the signed-in user's normal Ticket permissions both apply.
Retries return the original reply without sending another customer email or rerunning workflow and
portal side effects.

## Core Concepts

Ticket Type:

High-level classification for the ticket, such as Support or Lead. Ticket Types are configurable in Ticket Settings and can be used by Ticket Rules.

Queue:

Operational work bucket. Queues can be selected manually and can be set by Ticket Rules or inbound email routing.

Status:

Lifecycle label for where the ticket is in the process. Statuses also carry state information such as open, resolved, or closed.

Priority:

Urgency signal used by technicians, sorting, SLA risk visibility, and Ticket Rules.

Category:

Shared Taxonomy category used to classify the ticket. Categories are also used by assignment scoring and ticket assignment matching.

Tags:

Shared tags stored through the `taggables` table. Tags can be added manually and inherited from Email when inbound messages create or update tickets.

Workflow:

The versioned lifecycle model that controls operational states, grouped requirements, available actions, assignment, review gates, escalation, Sales approval, Storage fulfilment, and close outcomes.

SLA:

Service policy applied to the ticket. SLA can come from a Ticket Rule, active contract, or global default SLA.

Work Context:

Tickets store `work_context_id` in addition to the existing `client_id`. When a new Ticket is
created with a Client, the Ticket uses that Client's Work Context and keeps `client_id`, site,
contact, and asset behavior unchanged. When a new Ticket is created without a Client, the Ticket is
internal work for the owning organization.

Historical Tickets that already had a real `client_id` are backfilled to the matching Client Work
Context. Historical Tickets with `client_id = null` remain unscoped until they are edited or handled
by a later cleanup slice.

Assignment:

Ownership can be set explicitly by assignment rules or scored from ticket assignment settings plus User Management profile availability.

Activity:

The human-readable ticket timeline. It includes customer replies, internal notes, time entries, cost entries, and relevant system events.

## What A Ticket Stores

The main `tickets` table stores:

- Ticket key.
- Type and ticket type.
- Queue, status, priority, category, workflow, and SLA.
- Client, site, contact, and asset links.
- Work Context.
- Owner and creator/updater user references.
- Channel.
- Subject and description.
- Impact and urgency.
- Unread state.
- First response and resolve due timestamps.
- First response, resolved, and closed timestamps.
- Merge metadata.
- Metadata JSON.

Related tables store messages, attachments, events, time entries, actual and planned cost lines, Sales context, workflow versions/history/reviews/evidence, assignment rules, ticket assignment settings, rules, merge suggestion dismissals, and time allocation records.

## User-Facing Surfaces

Client workspace Tickets tab:

Technicians with both Client access and `ticket.view` can open a Client profile and use its Tickets
tab to see all non-deleted Tickets linked directly to that Client. The compact list includes Ticket
key, subject, status, priority, queue, owner, and last update. Its count badge uses the same result
set as the rows, and every Ticket key opens the existing Ticket show page. Open and closed Tickets
are both included; soft-deleted Tickets and Tickets from other Clients are never included.

Ticket list:

The list supports search, filters, sorting, unread and unassigned views, lifecycle filtering, SLA risk badges, owner display, bulk selection, merge controls, and merge suggestions.

The right-side **Mine**, **Unread**, and **Unassigned** counters and shortcuts include only Tickets whose current status is open. Closed Tickets remain available through explicit lifecycle filters.

Ticket show:

The show page is the primary work surface. It contains ticket details, conversation/activity, a workflow cockpit, missing requirements, next steps, escalation, reviews and evidence, planned commercial scope, linked Sales quote, Storage/purchase conversion, replies, notes, time and actual cost registration, assignment, SLA details, customer contact cards, and Knowledge suggestions. Buttons are shown, disabled, or hidden from the current workflow decision.

An always-visible context strip below the Ticket header shows **Assigned to**, **Customer**, and
**Contact** before any sidebar accordion is opened. It reads only the Ticket's existing owner,
Client, Contact, and Work Context relations; uses explicit **Unassigned**, **Internal work**,
**No customer**, and **No contact** states; and never infers identity from the subject or imported
text. Customer, Contact, and Site names link to their existing detail pages only when the technician
has `client.view`; the existing Customer and Details accordions remain available.

When an active Nexum relationship is available, the show page also displays a
Nexum relationship panel. The panel shows existing remote sync links and allows
authorized technicians to escalate a Published ticket to a real configured
relationship. Unpublished client tickets cannot be escalated to a Nexum
relationship because they are still externally silent. The panel is hidden when
there is no existing link and no active relationship target, so the UI does not
imply unfinished sync behavior.

Ticket create/edit:

Create and edit forms handle manual ticket creation, client/contact/site/asset scope, lifecycle fields, tags, and core ticket metadata.

Recurring Tickets may select an active Task Template in the Schedule card. Each future Ticket
occurrence receives a new Task group from the template definition that is current when that
occurrence is generated. The recurring parent does not receive or clone those Tasks. Task Template
generation remains atomic and duplicate-safe through the Task domain.

Ticket API:

External systems can sync ticket conversation entries through `POST /api/v1/tickets/{ticket}/external-messages`. The endpoint is idempotent by external source and external message ID, stores the message as `author_type = external`, and avoids sending outbound customer email for imported replies. Free-form external metadata is kept for audit context, but workflow-driving fields such as reply intent and solution markers are ignored.

Workflow API routes expose the same decisions and operations as the Ticket page, including transitions, escalation, close outcome, planned scope, quotes, acceptance evidence, review, Storage conversion, purchase need, workflow definition publishing, and explicit version migration. API calls pass through the same permission and workflow guards as browser actions.

Timer start, time registration, and actual-cost registration also have API routes. They use the same
Ticket actions as the browser and therefore evaluate the same specific or **Any technician
activity** automatic transition after the business record has been saved.

Nexum-to-Nexum ticket exchange is owned by the Relationship module. Relationship
sync uses signed endpoints under `/api/v1/nexum/relationships/*`, stores local
and remote ticket identities in `nexum_sync_links`, and records audit events in
`nexum_sync_events`.

Ticket API create, list, and show responses expose `work_context_id` and `work_context`. Existing
`client_id` filters remain client-only. The list endpoint also supports `work_context_id` and
`context_type` filters for `internal` and `client`.

Customer Portal:

Existing Tickets remain hidden from the Customer Portal until they are explicitly Published, and
Tickets created from the portal are visible automatically. Portal users can list, create, view, and
reply to visible tickets for their active Client/Site membership. The portal shows customer-safe
status labels and public ticket messages only. Internal notes, internal attachments, assignment
details, time entries, cost entries, SLA internals, workflow internals, and technician audit details
stay inside the technician workspace.

Ticket Settings controls whether manually created client tickets default to Published or
Unpublished. Published is the clean-install and missing-setting fallback, while a valid saved
administrator choice remains authoritative. The create form visibly shows both options, preselects
the configured default, retains the selection after validation errors, and lets the technician
override it for one Ticket. Tickets without a Client remain internal regardless of the submitted
visibility.

A new Published client Ticket records `portal_visible_at` and the publishing technician, emits the
existing Customer Portal notification, and becomes available for customer replies. Its initial
description remains an internal note and does not queue a customer-reply email. Unpublished client
Tickets stay silent externally: they are not visible in the Customer Portal, do not emit portal
notifications, do not allow `Reply to contact`, and cannot be escalated to a Nexum relationship.
Internal notes and reporting remain available.

## Internal Web Push

An internal technician may independently opt in to Web Push for assignment, status change, comment,
customer reply, and SLA warning events under Profile > Notifications. Web Push remains default-off
and best effort; the in-app notification stays authoritative.

Before an ordinary Ticket push is sent, Nexum rechecks the active non-system recipient, the current
event preference, `ticket.view`, and visibility of the exact Ticket. The lock-screen payload uses a
generic Ticket summary and an authorized same-origin Ticket route. It does not expose the Ticket
subject, comment text, Client/customer identity, Email content, or other record detail. Customer
reply delivery retains the stricter inbound Email notification outbox.

Technicians can publish an Unpublished Ticket from the Ticket show page. Published Tickets cannot be
unpublished from the normal Ticket page. Portal replies are stored as public customer messages and
trigger the customer-reply workflow without sending the customer's own reply back to the customer as
an outbound email.

Ticket settings:

Admin surface for queues, types, statuses, priorities, rules, workflows, assignment rules, ticket assignment settings, email defaults, customer portal defaults, solution policy, and merge settings.

## Important Design Rules

Tickets are for actionable work. Not every inbound email should become a ticket. Email Rules, not-ticket behavior, future Operational Signals, and future custom fields should keep noise out of the ticket queue.

Operational events that affect service delivery, customer environments, internal production systems,
security posture, availability, billing readiness, or required follow-up must be traceable as an
internal Ticket or Task. Use a Ticket when the event needs ownership, lifecycle, communication,
time/cost, billing, or reporting history. Use a Task for smaller internal follow-up that does not
need a full Ticket lifecycle.

Ticket state changes should go through shared actions and workflow runtime checks. Avoid bypassing `ChangeTicketStatus`, `TicketActionGuard`, `TicketWorkflowRuntime`, or the existing action classes.

Relationship status sync also uses `ChangeTicketStatus`. Inbound remote statuses
are mapped through relationship policy and do not receive arbitrary access to
local workflow transitions.

Ticket UI must not expose unfinished controls. If a setting or button is visible, the underlying behavior must be implemented, tested, and honest about what it does.

## Markdown In Descriptions And Conversations

Availability: Issue #328 is verified on Dev and merged to Main in PR #366 (65c5d249). Production
is unchanged. HR-2026-10-28-TASK-TICKET-MARKDOWN remains Pending before production.

1. In **New Ticket** or **Edit Ticket**, write normal text or Markdown in **Description**.
2. In the Ticket conversation composer, use the existing reply/internal-note selection and write
   the message. Use **bold**, *emphasis*, lists, code and safe links as needed.
3. One newline remains a line break; a blank line starts a separate paragraph. For example,
   `- Check service` starts a list, `**Important**` emphasizes a word, and
   `[documentation](https://example.com)` creates a safe link.
4. Save or send through the existing workflow. Ticket detail shows formatted description and
   conversation text; editing and API description/body fields retain the original Markdown.
5. Customer Portal public conversations support the same formatting. Existing visibility rules
   still control which messages appear; internal notes do not become public through formatting.

Raw HTML is displayed as text. Unsafe link targets are disabled, and Markdown image syntax
displays alt text without loading remote images. Use the existing attachment workflow for files.
Ticket-generated HTML replies/internal notifications preserve the same formatting; their plain-text
versions retain readable source. See **Ticket Email And Communication** for delivery boundaries.
No schema, audience, recipient or role changes are part of this feature. Historical text remains
stored exactly as before; escape Markdown punctuation or use a code block for literal syntax.

## Local timestamp display - production update, 30 October 2026

Merged to main in PR #387 and installed as a scoped production patch on 30 October 2026.
Production source/hash and formatter checks passed. Employee browser acceptance remains Pending.

Ticket scheduled time, Created, Updated, Resolved, Closed, documentation-request timestamps,
quote/workflow evidence and SLA deadlines use the viewing employee's existing profile timezone.
This also covers scheduled Ticket-list tooltips and the Ticket SLA report. **Timezone** in the Ticket
details identifies it. With Europe/Oslo, 19:58 UTC displays as 20:58 in winter or 21:58 in summer.
Legacy preferences are the fallback when no profile timezone exists; the application timezone
is used last. Check **Profile > Work plan** if those settings disagree.

The stored UTC instant and SLA deadline stay unchanged. Relative age, date-only work dates,
registered minutes and billing totals retain their existing meanings. API timestamps keep
their explicit offset. Workday uses its own saved record timezone and does not reinterpret
existing days when profile settings change.

## Creator and last editor (Production, 12 November 2026)

Availability: merged to Main in PR #403 and installed and verified in production
on 12 November 2026. Ticket and Task pages and API read-back passed authorized
server checks. Svein Tore approved HR-2026-11-12-TICKET-TASK-ATTRIBUTION and the
production rollout. Retrieval through an employee assistant is a separate check.

You need ordinary permission to view the Ticket or Task. This adds no new access
to records or another user's private Tasks.

1. Open **Tickets** or **Tasks** and open the record.
2. Read the small **Created by** and **Updated by** line below the subject/title.
3. **Created by** identifies the original creator. Assignment changes do not
   replace the creator.
4. **Updated by** identifies the verified actor for the last recorded domain
   change, such as an edit, status/assignment change, tag/custom-field update,
   or a change to the Task's own checklist. The displayed time uses your Nexum
   date/time preferences.
5. Reading, marking a Ticket read, unchanged submissions and technical timestamp
   touches do not replace the last editor. Comments and time entries retain
   their own authors; a parent workflow/field change is attributed separately.

**Unknown** means attribution is absent or the user reference is unavailable.
Existing history is not guessed from the assignee or email sender. An older
record may have a known name but no verified edit time. Automation with a
verified managed actor shows that actor's name; unattributed background changes
do not impersonate the previous employee.

### API read-back

Authorized list, detail and record mutation responses include:

- `created_by` and `updated_by`: nullable user IDs, set by the server.
- `creator` and `updater`: nullable objects containing only `id` and `name`.
- `created_at`: the original creation time.
- `actor_updated_at`: the last tracked domain change time; null for older
  records without that evidence.
- `updated_at`: the existing general timestamp, which may also change for
  technical touches. Use `actor_updated_at` with `updater` for last-editor display.

Do not send actor IDs or actor timestamps as write inputs. The authenticated
operation supplies the actor, and unsupported attribution inputs are rejected.
A null actor reference is an unknown/unavailable identity, not an authorization
to assume a particular employee. Existing token scopes, record permissions and
private Task restrictions still apply.

If the line is absent, check which environment/version you are using. If an old
record shows Unknown, that is expected until a real supported change supplies
new evidence. Do not rewrite historical creator identities to make the line
look complete.
