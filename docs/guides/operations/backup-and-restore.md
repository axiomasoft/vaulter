---
title: Backup and restore
---

# Backup and restore

Operational procedure for the host owner. This page documents actions; it does not authorize or execute them.

## Symptom

A database or object-store loss, an inconsistent restore, or a recovery rehearsal requires a coordinated recovery point. Missing bytes may produce `content_unavailable` (HTTP 423).

## Read-only diagnosis

Record the affected tenant and drive ids, release/lockfile, schema version and backup timestamp. Inspect the backup manifest and object versions without changing the live store. Start with:
<!-- snippet: shell -->

```bash
php artisan vaulter:doctor --json --check=core.schema
```
Doctor schema checks report tables and key types, not recoverability. Use the bounded sample below on an isolated restored copy; replace `TENANT_ID` with a validated actual tenant id. A sample cannot certify the whole store.
<!-- snippet: shell -->

```bash
php artisan vaulter:blobs:scrub --dry-run --scope='tenant:TENANT_ID' --limit=100 --max-bytes=104857600 --max-seconds=30
```


## Bounded action

Obtain explicit owner authorization and a verified backup before replacing any database, bytes or keys. Stop writers, workers and scheduled maintenance using the host deployment procedure. Back up the database (including references, outbox and receipts), all referenced blob disks/object versions, and the matching application encryption/signing secrets through the private secret manager. Keep the release, config and manifest alongside the recovery point; never put raw secrets in incident reports.

Restore into an isolated environment: matching release/config and keys first, database and object versions from the same recovery point next. Keep outbound delivery disabled while reconciling. Check tenant ownership of references as well as bytes; shared storage scope is not a tenant export. No built-in Vaulter backup/restore command exists.

## Postcondition

Repeat schema diagnosis and the bounded scrub; record checked count, bytes, failures, unreadable objects and stop reason. Compare manifest hashes and reference counts, then exercise authorized reads for the affected tenant and denied reads for another tenant. Explicitly assess change-journal cursor invalidation after a database restore before reconnecting clients. Only the owner may approve cutover after these checks; no runtime recovery is qualified by this document.

## Rollback

Keep the pre-cutover database/object/key set intact. If validation fails, keep writers stopped and return to that coordinated set under owner authorization. Restoring an older database alone can lose newer writes and break references; do not mix recovery points. See [CAS integrity](./cas-integrity-incident) for damaged objects.

## Office rehearsal on PostgreSQL

The release tools include a laboratory controller in
`scripts/release/office_recovery.py` and a host verifier in
`scripts/release/office_replay.php`. Use a trusted, disposable, single-tenant
application with the default `v_` prefix, one local Media disk, the same
encryption configuration and the PostgreSQL 18 tools. Run as the database
owner with a private Unix socket directory (0700), database name
`office_drill_source` and database comment `vaulter:isolated-office-drill`.
Keep the source laboratory online for comparison when available. Block outbound traffic,
stop all writers, maintenance, Hub and queues together before capture.
Only the local review consumer will be replayed. A production database,
S3 bucket or external webhook receiver is outside this rehearsal.

### Create an approved report

Install the regulated profile and repeat with the AI profile. Use
[the review consumer and migration](/concepts/events#repair-a-review-task-after-missed-delivery),
copy OfficeReport and OfficeReportDesk into the app, install the host
report migration on the Vaulter connection and register both the host
projection module and the Editor Pro workbook source resolver. Bind the
resolver with the actual origin and path used by the document link.
A report in this example contains one approved workbook range.

<!-- snippet: host -->

```php
use Vaulter\EditorPro\Contracts\EmbeddedSourceResolver;
use Vaulter\EditorPro\Exchange\Policies\WorkbookReleaseSources;
use Vaulter\Sheets\Operations\WorkbookReviewSource;

$this->app->bind(EmbeddedSourceResolver::class, fn ($app) => new WorkbookReleaseSources(
    $app->make(WorkbookReviewSource::class)->freeze(...), 'https://office.example', '/office/workbooks',
));
```

1. Edit and calculate the workbook. Keep its immutable revision and selected
   row and column IDs. Call `OfficeReport::select` under the author's identity.
   Embed the pinned semantic link in the memo. For example, the path
   `/office/workbooks/42/tables/budget?rows=total&cols=amount&sheet=summary&rev=89`
   belongs to the configured origin. Use actual node and revision IDs.
2. With two strict clients, capture the committed update ID, digest, generation
   and sequence as a `ReviewTarget`. Present the memo from
   `ReviewCheckpoints::prepare` and the selected calculation together. Keep
   these values and a unique request ID on the server. In the assisted run
   have a person approve the proposed comment and keep its run receipt.
   The manual path does not require the AI SDK.
3. Authorize the stored request, actor, drive, memo, checkpoint, source,
   reviewer and retention deadline in the `assign-office-report` gate.
   Pass that exact selection to `OfficeReport::assign`. A status other than
   `accepted` requires a fresh read and explicit selection. On a lost response
   look up the Review binding by external request before attempting a new
   assignment. Use the same assignment ID for that request.
4. `OfficeReportDesk::register` records the accepted ACK, covered position,
   immutable revision, state version and approval in the same transaction.
   Use the actor's exact morph type and ID joined by a colon as reviewer.
   Call `reassign` with the current assignment version. Show the reviewer
   the values and memo from `preview`. Pass its proof back to `vote` when
   they choose Approved or Rejected. The desk reopens both sources and
   checks the assignment version under a lock before projecting the vote.
   The host records the human voter separately from the service actor
   applying the event. A lost response requires reading the owner record.
   Block direct decision routes outside that service. In `issue-office-report`
   authorize the publisher against the terminal host decision and snapshot
   digest. Persist the returned release ID and SHA-256 with that decision.
   Call `issue` from a worker outside a transaction. The worker locks one
   host decision through bounded conversion. The Exchange record and host
   receipt commit together on the Vaulter connection. A rollback leaves
   neither visible. After a lost response, repeat `issue` with the same
   request and decision digest. It can only reopen the linked release or
   publish if the first transaction did not commit. Test this by racing
   two publishers, denying the final gate and repeating after a lost reply.
   This example issues ordinary DOCX reports. Use separate host decisions
   for named deliveries or PDF.
5. Change the working workbook and verify the downloaded DOCX still contains
   the previous amount and phrase. Revoke a reader's workbook access while
   preserving Download on the memo. Stage two pending file events for files
   with active host assignments. Pause the relay before it delivers them.
   Every pending file event in this dedicated lab must belong to an enrolled
   assignment. Use a separate lab for files outside the review workflow.

The example requires host gates for `review-office-report` (current human
reviewer), `reassign-office-report` (project manager and allowed next
reviewer) and `project-office-vote` (the trusted projector for this drive).
Resolve both viewer and projector on the server. Keep the projector's Edit
permission out of the viewer's session. On a lost response compare the
host's release ID and artifact digest before retrying issuance. Preserve
the host table and approval history when disabling these routes.

::: details Record the accepted checkpoint and decision
<<< @/guides/examples/OfficeReportMigration.php

<<< @/guides/examples/OfficeReportDesk.php
:::

::: details Bind a Collaboration checkpoint and a Sheets selection to Review
<<< @/guides/examples/OfficeReport.php
:::

### Capture and replay

Keep a private `case.json` with the actual owner facts below. Use strings for
IDs and integer positions. Include no application keys, user content or tokens.

<!-- snippet: data -->

```json
{
  "publisher": "1", "revoked_reader": "3", "drive": "5", "memo": "12",
  "request": "host-request-id", "snapshot_digest": "review-snapshot-sha256",
  "release": "release-uuid", "artifact_sha256": "docx-sha256",
  "memo_hash": "reviewed-memo-content-hash",
  "ack": {"generation": 2, "seq": 17, "update_id": "update-uuid", "sha256": "update-sha256"}
}
```

For the full AI profile also include an `agent` object in `case.json`.
Record an actual run and a human-approved `text.add_comment@1` from
`EstimateComment::prepare` on this memo. Select the same workbook checkpoint
as Review. Keep the initiator's access to both documents. Preserve the
host's single-tenant configuration and `ApprovedCommandContextResolver`
binding in the clean app. It must reconstruct the initiator's ordinary
current context from the proposal without a delegated run or a provider
call. Keep tenant IDs and policy settings in the drill host configuration,
as the controller supplies a minimal process environment.

<!-- snippet: data -->

```json
{
  "agent": {
    "run_id": "recorded-run-uuid",
    "step_id": 2,
    "step_resource": "resource-id-in-that-run",
    "step_receipt": "confirmed-run-step-receipt",
    "proposal": "approved-proposal-uuid",
    "command": "accepted-command-id",
    "receipt": "owner-receipt-id",
    "comment": "comment-id",
    "anchor_sha256": "anchor_digest-from-the-comment",
    "value_sha256": "citation.value_digest-from-the-comment",
    "current": "failed"
  }
}
```

For `run_id` and the three `step_` fields choose an accepted
`office.commit` step, for example the first write in F07. The restored
run must have that exact receipt, resource and scoped owner route. A
standalone estimate proposal can be independent of that run.

Record `current` using `office.verify` immediately before capture. The
example expects `failed` after the price changed again, with an intact
comment. Use `passed` for an unchanged source. `at_commit` must always
pass. The comparison can cover different cells from the report total, so
retain both digests. Restore before the comment proof expires (24 hours
with the stock owner). A missing or expired proof leaves the assisted
drill unverified. The controller checks the route, human decision, owner
receipt, one matching comment, its citation and both verification modes.
It compares new AI receipts by scope fingerprint. No AI request is sent
to a model. Omit the entire `agent` object for the manual rehearsal.

Supply the installation report from the same build. The controller records
table and sequence fingerprints, the outbox boundary, confirmed operations,
per-room positions and every Media hash. A change during capture invalidates
the run. Keep the printed manifest digest independently. Protect the entire
snapshot like the database. Only a trusted backup may be restored.

<!-- snippet: shell -->

```bash
python3 scripts/release/office_recovery.py --socket "$socket" capture \
    --media "$media" --case "$case" --installation "$installation"
```

Restore with an isolated clone of the same host, matching lockfiles, no
environment files or cached configuration and the laboratory key provided
through `OFFICE_DRILL_APP_KEY`. The rehearsal uses a fresh database and a
private copy of the Media directory. The host must load the same providers
and the CLI runtime must be on PATH. The optional newer source writes in
the scenario stay on the original laboratory and outside the restored set.

<!-- snippet: shell -->

```bash
python3 scripts/release/office_recovery.py --socket "$socket" restore \
    --point "$snapshot" --sha256 "$recorded_digest" --host "$clean_host"
```

If the original laboratory has been lost, pass `--offline` to restore to
a different isolated PostgreSQL cluster. The controller records null for
the source comparison and later operations. Recover that information from
the external receipt log before deciding on cutover.

Inspect `recovery.json` for elapsed time, the restored boundary, later
operations and receipts now absent on the source. The controller compares
all rows and Media before replay. It requires the approved revision, ACK,
source digest, original DOCX bytes and a denial specifically on the workbook.
It drains the local consumer, redelivers the queued events in reverse, then
rebuilds the host index on the restored database. A changed receipt, second
notice or changed owner record fails the run. The controller retains the
new database and directories for investigation. Keep external delivery
stopped until later operations and downstream effects are reconciled.
The rehearsal does not authorize cutover.
