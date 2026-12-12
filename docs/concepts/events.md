# Change journal

The drive journal supports reader-specific incremental synchronization.
Webhooks wake a client; the journal supplies ordered changes. Bootstrap in this order:

## Starting

1. Take `C0 = $drive->changes()->startCursor()` outside a host transaction.
2. List the visible drive recursively and retain each node's `sync_key` with its local tree.
3. Read `$drive->changes()->list(C0)` and apply pages in order. Persist each returned cursor,
   including empty pages, and continue while `hasMore` is true.

Taking C0 before listing avoids losing writes made during the listing. Projection always
uses current authorization; a cursor grants no access. HTTP requires a visible node in the
drive (a nested grant or visible trash root suffices); an invisible drive returns 404.

## Applying a page

An upsert contains `operation`, `sync_key`, `node_id`, `subtree`, `node_sequence`, and `node`.
The node snapshot is the current authorized view. Store its reader-specific key alongside
its id. When `subtree` is true, re-list that folder's descendants. Ordinary node listings,
show responses and cached snapshots also project the current reader's key; it participates in
the reader-specific representation ETag. Anonymous upserts have a null key; anonymous readers receive no removes.

A remove contains exactly `operation: remove` and `sync_key`. It exposes no raw node id,
reason, snapshot, subtree flag or node sequence. Use the saved key to delete the local node
and its locally known descendants. An unknown key is harmless. Repeated upserts/removes
are safe; the last occurrence wins. This minimizes identities, but correlated activity and
timing are still observable; the feed does not promise anonymity.

## Cursors

The opaque signed format 2 feed cursor is authenticated, not encrypted. It binds tenant,
drive, typed principal (including system reason), key generation, epoch, position,
original issue time and a latched deadline. A malformed, foreign or format 1 token returns
`400 invalid_cursor`; discard the local mapping and bootstrap again. `app.key` rotation
without key overlap can also produce this response.

## Expired cursors

The deadline is the minimum of the prior deadline, original issue time plus the current
`cursor_max_age_seconds`, and the earliest non-null live grant expiry in the reader's
subject set for this drive. No expiry contributes no bound. Paging never renews the issue
time or lengthens the deadline. Deadline, generation and epoch/prune boundaries are checked
before and after projection. Expiry, generation changes, epoch reset or pruned history
return `410 cursor_expired`; bootstrap and replace the local mapping.

`vaulter-drive.changes.key_generation` defaults to 1; the owner must raise it on every
instance after journaling was disabled and re-enabled, or when rotating sync key material.
The generation changes every reader's sync keys. Feature-off HTTP requests return
`403 profile_restriction`; enabling the feature alone cannot repair the journal gap.
`cursor_max_age_seconds` defaults to 86400 and is bounded by 2592000 and retention.

Node/access writes record entries transactionally. Existing access invalidation bumps the
head epoch, including tenant/global invalidation, without a second permission framework.
Receipts retain reader-neutral snapshots; replay rechecks current authorization and projects
the current reader's key. Never persist a reader key in a shared receipt; representation ETags vary with the reader key.

## Lists and feed

List continuations are encrypted and authenticated, bound to endpoint, tenant,
typed subject, query and version. They hide scanned sort keys, retain progress over hidden
rows and may yield an empty page with a non-null continuation. Continue until it is null.
HTTP grants/shares use bounded pages; public PHP array `list()`/`grants()` remain available.
These confidential list cursors are a separate contract from the signed feed cursor above.

[Rebuild a reader's tree after a team change](/guides/grants#recovery-after-a-team-change)
shows how to include shared descendants when the root is hidden, discard partial
listings and compute counts only from authorized material.

## Retention and qualification

Schedule `vaulter:changes:prune` daily; entries live `retention_days` (default 30).
`vaulter:changes:reset` starts a new epoch. See [Commands](/reference/commands) and
[Configuration](/reference/config). PostgreSQL/MySQL isolation, concurrent invalidation,
Redis/relay races, process kills and actual consumer qualification remain pending in the
owner's runbook; SQLite and structural evidence do not qualify those environments.

For independently pinned or shared roots, a parent remove invalidates the known branch,
then the client reauthorizes already known affected ids with existing find/list calls. Keep
roots still visible through direct nested grants and re-list their subtrees. A root listing
does not enumerate every independently granted descendant. Hide stale records during
reconciliation; commit the page and checkpoint atomically only after reconciliation succeeds.
Viewer-null/domain events, outbox, webhook, activity, exports and ShareSession carry no user
sync key. With the feature disabled, cached records need a full bootstrap before feed reuse.
Host external-role/profile/tenant changes call `AccessInvalidation::changed()` after host
commit with durable retry. Failure is not successful revocation; the integration window
before notification is bounded by current authorization and the finite cursor horizon.

## Repair a review task after missed delivery

This host owns one assignment per tenant, drive and file. Register the example as a
durable `OutboxConsumer` with contribution id `office.reviews` in the
[host module](/concepts/modules). Run the host migration on the Vaulter connection.
When enrolling a file, insert the authoritative assignment with
`OfficeProjection::key($tenant, $driveId, $nodeId)`, a typed reviewer identity
and generation 1. Call `refresh($key)` in the same transaction. On reassignment
or closure lock that row, increase its generation, update its reviewer (null for
closure) and refresh again. Keep the key and generation on closure.

The owner row serializes each file's updates. Even a recorded event refreshes the
task from that row. Receipts and pending notices survive a projection rebuild.
After a gap, pause the consumer, walk **all** assignment keys including closed
ones, refresh each without an event and then resume the retained queue. Do not
advance the delivery cursor on a failed transaction.

A notice is a pending intent. Before sending, compare its reviewer and generation
with the owner and check the recipient's current access. Drop obsolete intents and
send only an opaque link. Use the review key and generation as the mail provider's
idempotency key and mark `sent_at` after acknowledgement. Without provider support,
a worker crash after delivery still requires reconciliation. Never use a task row
or a notice as authority to disclose the file.

::: details Host projection and migration
<<< @/guides/examples/OfficeProjectionModule.php

<<< @/guides/examples/OfficeProjection.php

<<< @/guides/examples/OfficeProjectionMigration.php
:::

## Verified file delivery

Resume an interrupted tus upload at the offset returned by HEAD. Keep it pending
until completion returns a node and file revision. Save the revision and its
plaintext SHA-256 from the trusted owner when attaching the file. A completed
outbox delivery says nothing about the health of the stored bytes.

For each download call `OfficeFileDelivery::open` with the current viewer and
those pinned values. On null, show unavailable for this viewer and return a
generic missing response before sending file headers. Never mark the file
globally corrupt based on a viewer's failure. On success stream the temporary
file once and close it in a finally block. The example uses private temporary
storage and a 64 MiB plaintext ceiling. Budget disk space per concurrent read
and use a protected temporary volume. Large exhibits need a separate bounded
verification policy. No partial ranges are served.

<<< @/guides/examples/OfficeFileDelivery.php

## Check optional integrations separately

Start with a permitted reader, a denied reader and one pinned file. Record both
outcomes again after each change and restart workers with the new module registry.

| Integration | Enable and exercise | Disable and repeat |
| --- | --- | --- |
| [Webhooks](/guides/webhooks) | Enable the module and use an isolated receiver. Re-send one event ID and compare receipts. | Pause delivery, preserve pending rows and turn off the module. Confirm the local consumer still repairs tasks without an HTTP call. |
| [Filament](/guides/filament) | Register the panel plugin. Compare the panel's visible rows with the same actor's Drive listing. | Remove panel registration. Check panel routes disappear and authorized Drive reads still work. |
| [AzGuard](/guides/recipes) | Install the bridge, select its driver, validate the user adapter and compare allowed and denied reads. | Keep that profile closed if the driver is absent. Exercise a separate database profile with explicit grants before switching users to it. Never fall back on a driver lookup failure. |
