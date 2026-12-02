# Create a Ticket from its working context

Status: Approved for Dev. Date: 2026-12-02. Owner: Nexum PSA.

## Context and goals

Technicians working with a customer, contact or device need to start a Ticket without looking up the same records again. The existing manual form supports client and client-user preselection, while the Client workspace lists canonical Contacts and their related Assets.

## Proposed change

Open the normal Ticket form from the Client header, Tickets tab, Contact and Asset detail pages and their rows on the Client card. Resolve active client-user links against current canonical Contact ownership. Ask for a choice when several apply and explain missing links. Select the Asset and its recorded site, and offer its eligible assigned person as an explicit choice. Internal assets retain internal context. Keep edits and valid selections on retry, return Cancel to the originating surface, and show open Tickets only with Ticket read permission.

## Impact and non-goals

Clients, Contact and Asset render links. Ticket owns resolution, validation and the existing POST. Current ticket defaults, SLA, visibility, audit and notification behavior apply. Public API, database schema, queues and scheduler are outside this UI change. Rollback removes these links and the associated form changes together.

## Verification and documentation

Exercise the originating pages, scope validation, permission boundaries, empty/ambiguous context, navigation and persisted IDs in Dev tests and a browser. Update the Ticket Overview and record staff acceptance in HR-2026-12-02-TICKET-CONTEXT.

## Approval

Svein Tore selected the existing form and opt-in asset contact, then requested implementation of the full plan on 2 December 2026. Dev working copy only. No unresolved product decisions.
