# Native Agent Access release on VM169

## Public production target checked on 11 December 2026

Public DNS for `portal.tronderdata.no` resolved to `159.69.247.119`. The Plesk hosting record on that machine identifies `/mnt/HC_Volume_107811493/vhosts/portal.tronderdata.no/app/public` as the document root. Its parent `app` is a directory. The VM169 switch procedure below records the 5 December release and applies to that installation only.

Read-only Laravel checks on both Plesk and VM169 found the production organization and environment configured, zero active agent or provisioner bindings in that scope, and no operator connection route or bootstrap order table. The public HTTPS MCP resource returned 401 anonymously and its OAuth metadata returned 200. No production release or identity issuance took place during this check.

For the next release, verify public DNS, the Plesk hosting record and the backend actually serving the direct MCP resource again. Prepare and verify the code and database backups on the installation receiving the change. Rehearse recovery against an isolated copy, preserve encrypted connections and their existing encryption key, and check the release manifest against the deployed files. Use that target's verified backup for rollback. A successful switch or restore on VM169 alone does not establish rollback for the Plesk document root.

The current production installation is `portal.tronderdata.no`. On 5 December 2026 the active release was `20261202-new-ticket-bd420741`. A read through the pinned VM169 operator connection found exactly one internal default WorkContext with no customer, ID 1. The native MCP organization UUID is a newly reserved installation namespace in the [binding script](../../scripts/stage-agent-access-binding.py). The database stores it on individually issued MCP principals. Existing customer IDs and external platform identifiers have separate meanings. The environment is `production`.

## Prepare an inactive release

1. Use the ordinary Dev-first, independently reviewed Main release process. Start from the verified active production installation and apply the approved release delta. Preserve production-only application files, the current environment, permissions, shared storage and existing personal connections. Record the old pointer, new pointer and approved Git revisions in the protected change record.
2. Verify the protected database and release backups, then check the recorded migration and schema state. Run each pending migration by its exact filename with `php8.3 artisan migrate --force --no-interaction --path=database/migrations/<filename>`, in this order.

   - `2026_12_01_202216_create_mcp_principal_grants_and_operation_receipts.php` creates the original four MCP identity, customer grant, access request and receipt tables.
   - `2026_12_05_100000_bind_commercial_delivery_attempts_to_client.php` adds the nullable original customer and the `commercial_delivery_client_actor_history` index to commercial delivery attempts. Keep historical attempts with unknown customer unassigned.
   - `2026_12_05_103000_add_mcp_organization_tool_grants.php` adds the organization grant table and the six request fields for scope, organization, environment, target user, target kind and grant expiry. Verify existing requests retain the customer scope.
   - `2026_12_05_104000_create_mcp_organization_operation_receipts.php` adds the separate organization operation receipt table and its idempotency constraint.

   Verify all four migration records, the six MCP tables, request scopes and delivery ownership column/index before enabling the native API. After an uncertain migration outcome, reconcile its recorded state and schema before retrying.

3. From the checked-out release tools, run the following on VM169 through the existing pinned deployment connection. Set `release_stage` to the absolute inactive release directory. The binding script verifies the selected database matches the active application and rechecks the target installation and WorkContext. It writes only the release-local environment file. Its root-private backup and reservation receipt are under `/var/backups/nexumpsa/native-mcp-20261205`. Run the customary PHP-owner cache build and read effective values back.

```sh
python3 scripts/stage-agent-access-binding.py
python3 scripts/stage-agent-access-binding.py --stage "$release_stage"
(cd "$release_stage" && php8.3 artisan config:cache --no-interaction)
python3 scripts/stage-agent-access-binding.py --verify "$release_stage"
```

4. Prepare the public OpenAPI descriptor outside served storage. The deployed hosting intake has optional quote-signature headers, a hosting-status operation and its own schemas. The active descriptor resides in shared storage across releases. Use a protected copy from the live host. For the 684-tool release, extract both the reviewed 395-tool Git descriptor and the approved new descriptor. The helper installs the eight native operations, nine schemas and Agent Access tag. With `--previous` it also applies the reviewed changes to Lead Intelligence, Reports, Storage and Ticket Workflows. It verifies the referenced security schemes, retains unrelated installed fields and stops on conflicting changes. Record the two Git revisions and the file checksums in the release manifest. [Intake release record](https://github.com/SveinT83/Nexum-PSA/issues/425)

```sh
umask 077
cp --preserve=all "$served_descriptor" "$change_dir/api-before.json"
git show "$reviewed_395_commit:storage/api-docs/api-docs.json" > "$change_dir/api-previous.json"
git show "$native_commit:storage/api-docs/api-docs.json" > "$change_dir/api-native.json"
python3 scripts/prepare-agent-access-openapi.py \
    --installed "$change_dir/api-before.json" \
    --previous "$change_dir/api-previous.json" \
    --candidate "$change_dir/api-native.json" \
    --output "$change_dir/api-after.json"
sha256sum "$change_dir/api-before.json" "$change_dir/api-previous.json" "$change_dir/api-native.json" "$change_dir/api-after.json"
```

5. Immediately before activation compare the live descriptor to the before-copy. A changed hash requires repeating preparation with the new baseline. Use the existing release activation to switch the application pointer, install the prepared descriptor by same-filesystem atomic rename with the original mode and ownership, reload PHP-FPM and run the normal health checks. Keep the change record and both descriptors in protected storage. Keep the original application release available.

## Verify and recover

Read the published descriptor over validated HTTPS. Compare it to the prepared descriptor, including the existing public hosting-status operation and the optional quote-signature headers on submission. Read `GET /api/v1/agent-access/readiness` and require `{"ready":true}`. Verify an unauthenticated catalogue request is denied. Establish separate evidence for a permitted and denied operation using each approved client identity and an audited synthetic business action. [Human review register](../human-review.md)

For rollback, check the active pointer and published descriptor still match this change. Use the previous application pointer and restore the exact backed-up descriptor by atomic rename. Reload PHP-FPM and verify the original public routes, descriptor and personal access. Preserve all six MCP tables, including customer and organization grants and both receipt histories. Retain access-request scope and target information, the frozen commercial customer column and its index, and the audit references needed to reconcile completed writes after a disconnect. A database restore is a separate data-recovery operation and may require reconciliation of newer business writes.

Protected provisioning and rotation are tracked in [PSA #417](https://github.com/SveinT83/Nexum-PSA/issues/417). Installing this release creates no machine identity, native token, customer grant or PaperClip assignment. Synthetic release-tool tests run with `python3 scripts/test-agent-access-release.py` on Linux.
