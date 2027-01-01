---
title: Document Nodes
description: Create, edit and version document nodes — working state, immutable checkpoints, restore and prune — over the Documents REST surface.
outline: deep
---

# Document Nodes

A **document node** is a `kind=document` entry in the unified node tree (`v_nodes`) whose
payload lives in its **document aggregate**: a working state in `v_documents` and immutable
checkpoints in `v_document_revisions`. It lives in the same tree as folders and files, so the
Drive Actions (move / rename / trash / restore) and the quota + sibling-unique guards apply to
it unchanged — a document is a node with an attached aggregate.

This page covers creating document nodes, reading and autosaving their content, the
**working state vs checkpoints** model, restoring a prior checkpoint, and how the history is
**pruned** (with `keep_forever` pins). For the format-routing layer — which editor a node
opens in — see [Document Handlers](/extending/file-handlers). For rendering content out to
HTML/Markdown, see [Export](./export.md).

::: info Documents are enabled by installing the package
Install `axiomasoft/vaulter-documents`. Editing, revisions and document routes
are available without a `document_versions` flag. Real-time collaboration is provided by adapters implementing [collaboration protocols](/extending/collaboration-protocols).
:::

## The data model

A document has two parts (ADR-0022 and its working-state amendment):

- **The working state** — one `v_documents` row per `kind=document` node (`node_id` unique,
  cascade on node delete). It holds the content every editor sees right now and is rewritten by
  every save.
- **Checkpoints** — rows of `v_document_revisions`. A checkpoint is **immutable**: after INSERT
  only `keep_forever` changes, so a revision id always names the same bytes. Autosave
  checkpoints are taken on an interval, named ones on demand, and a restore copies an older
  checkpoint forward.

The head pointer lives on the aggregate (`v_documents.current_revision_id`), never on the node:
`v_nodes` has no `current_version_id`/`file_id` any more, so a file revision and a document
revision with the same id can never be confused. On PostgreSQL and MySQL a composite foreign
key `(current_revision_id, id) → v_document_revisions(id, document_id)` with `ON DELETE
RESTRICT` makes the head always one of the document's own checkpoints and keeps pruning from
deleting it (SQLite: see [Database compatibility](/reference/compatibility)).

`v_documents` columns:

| Column | Type | Meaning |
|---|---|---|
| `id` | id-strategy | Primary key. |
| `tenant_id` | host key, nullable | Present only when tenancy is enabled. |
| `node_id` | FK → `v_nodes`, unique | The owning `kind=document` node (cascade on delete). |
| `type` | string(64) | The document type key, e.g. `vaulter/rich-text` or `vaulter/markdown`. |
| `schema_version` | integer | Version of the content schema of the working state. |
| `current_revision_id` | ref, nullable | The head checkpoint. |
| `revision_count` | integer | Monotonic checkpoint counter; pruning never lowers it, so a number is never reused. |
| `collab_epoch` | BIGINT ≥ 0 | Collaboration generation; moves on every transition, restore and collaborative JSON reseed, including identical JSON and null bytes. |
| `state_version` | BIGINT ≥ 0 | Content validator; +1 on every effective write of the working state. |
| `checkpoint_state_version` | BIGINT ≥ 0 | The `state_version` the head captured. |
| `content`, `content_hash`, `content_size` | json, char(64), integer | The canonical JSON projection, its hash and byte size. |
| `collab_state`, `collab_state_size` | binary, integer | Protocol-specific checkpoint and byte size. Null is a Yjs pre-seed or a stateless protocol; it does not remove the binding. |
| `collab_protocol`, `collab_state_format` | string, nullable | Both absent for noncollaborative state, otherwise nonblank persisted protocol and format, independent of the wire version. |
| `pending_protocol`, `pending_state_format`, `pending_schema_version`, `pending_generation`, `pending_through_seq` | string/integer, nullable | The pending marker (all set or all null): saved collaboration edits of that generation through that log sequence are not in the checkpoint yet. Set and cleared only through the collaboration state contract; while set the content is neither read, exported nor replaced (`409 document_state_pending`). |
| `last_checkpoint_at` | timestamp | When the last checkpoint was taken. |
| `created_by`, `updated_by`, timestamps | | Audit. |

`v_document_revisions` columns: `id`, `tenant_id`, `document_id` (FK, cascade), `number`
(unique per document), source `type`, `write_mode`, `collab_protocol`, `collab_state_format`, `collab_epoch`, `schema_version`, `content`, `content_hash`, `content_size`, `collab_state`,
`collab_state_size`, `state_version` (the working state version captured), `label`, `is_autosave`,
`keep_forever`, `status` (`committed`), `restored_from_revision_id` (FK, set null) and
`created_by`/`created_at`.

The content validator is **independent of the node**: `v_nodes.sequence` moves on rename, move
and trash, `state_version` on content writes. Renaming a document never invalidates an open
editor, and saving it never invalidates a rename.
The full writer matrix and the ETag formats are in [Concurrency](../reference/concurrency.md).

Every generation has an immutable stored `(protocol, state_format, schema_version, generation)` binding. A newly installed type never relabels old bytes. Load and compaction lease return that exact descriptor; incompatible adapters refuse with `collaboration_unavailable`. Checkpoint publication compares the complete leased descriptor and state version, and clears pending only when the same binding covers its sequence.

`CollaborativeState` is the sole binary write port. Its immutable `lock()` object is a write token only in the exact connection and transaction attempt that issued it; constructed, cloned, expired, rolled-back and abandoned retry tokens are refused. A host authorizes the operation, drains the old journal and prepares a lossless conversion outside locks, then obtains a fresh T → N → D lock for `transition()`. The transition compares the source binding/version and pending marker, atomically writes content and metadata, advances state version and generation, and checkpoints even identical JSON. Caller-supplied actor and correlation identify every revision/event; they grant no authority.

Ordinary `Documents::update()` accepts JSON, never binary state. A supported settled collaborative document remains editable without an active driver: replacement preserves its protocol/format/schema and reseeds with null bytes in a new generation. Pending ACKed records must first drain; disabling the adapter never permits dropping them. Restore copies the immutable revision's source type/schema/format/bytes forward into a new current generation; copy creates an independent aggregate without pending records. Historical binding evaluation is nonmutating and refuses ambiguous provenance; server migrations/backfill and real races remain owner qualification.

## The PHP API

`Documents::in($drive)` and `Documents::comments($drive)` are the public PHP API. They take a drive
handle (`Vaulter::drive($owner)`, optionally `->actingAs($user)` or `->asSystem($reason)`) and return
`Vaulter\Documents\Operations\DocumentOperations` and `CommentOperations`. Every method locates the
node in that drive and authorizes it with the same guard as files: a trashed node, a node of another
drive or tenant, and a node the actor cannot see all throw `NodeNotFoundException`
(`404 node_not_found`); a visible node without the needed ability throws `PermissionDeniedException`
(`403 permission_denied`); a profile restriction throws `ProfileRestrictionException`.

| Method | Needs | Returns |
|---|---|---|
| `create($name, $type = 'vaulter/rich-text', ?array $content, $parent, ?CreateFolderOptions)` | `Create` on the parent, profile document types | `NodeSnapshot` |
| `content($document, $revision = null)` | `View` | `DocumentSnapshot` |
| `update($document, array $content, ?int $expectedStateVersion)` | `Edit` | `DocumentSnapshot` |
| `snapshot($document, ?string $label, bool $keepForever)` | `Edit` | `DocumentRevisionSnapshot` |
| `copyFromRevision($document, $revision, $destination = null, ?CopyOptions)` | `Copy` on source + `Create` on destination | `NodeSnapshot` |
| `revisions($document, ?ListOptions)` | `View` | `Page<DocumentRevisionSnapshot>`, newest first |
| `restore($document, $revision, ?int $expectedStateVersion)` | `Edit` | `DocumentSnapshot` |
| `setRetention($document, $revision, bool $keepForever)` | `Edit` | `DocumentRevisionSnapshot` |
| `export($document, string $format, $revision = null)` | `Download` | `DocumentExport` |
| `collaborationSession($document)` | `View` (read-write with `Edit`); a user, not the system | `CollaborationSession` |

Comments (any node kind, the drive profile must enable comments):

| Method | Needs | Returns |
|---|---|---|
| `list($node, ?ListOptions)` | `View` | `Page<CommentSnapshot>`, oldest first |
| `add($node, AddCommentInput $input)` | `Comment`; the author is the acting user | `CommentSnapshot` |
| `resolve($node, $comment)` | `Comment`, and authorship or `Edit` | `CommentSnapshot` |
| `delete($node, $comment)` | authorship or `Manage` | — |

Nodes, revisions and comments are passed as their id (string or int) or their snapshot. A revision or
comment of another node is "not found" (`document_revision_not_found`, `comment_not_found`). Export
needs `Download`, not `View`: a previewer reads a document in the app but cannot take a copy out.

<!-- recipe: packages/documents/tests/Recipes/DocumentsRecipeTest.php#documents-operations -->

```php
use Vaulter\Documents\Data\Comments\AddCommentInput;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Facades\Vaulter;

$drive = Vaulter::drive($project)->actingAs($user);
$documents = Documents::in($drive);

$node = $documents->create('Design notes', content: ['type' => 'doc', 'content' => []]);
$doc = $documents->content($node->id);            // DocumentSnapshot: content, stateVersion, epoch, …
$doc = $documents->update($node->id, $tipTapDoc, expectedStateVersion: $doc->stateVersion);
$named = $documents->snapshot($node->id, 'Before review', keepForever: true);
$html = $documents->export($node->id, 'html')->bytes;

Documents::comments($drive)->add($node->id, new AddCommentInput('Looks good', anchor: ['from' => 1, 'to' => 4]));
```

`DocumentSnapshot` carries `nodeId`, `documentId`, `type`, `schemaVersion`, `typeAvailable`,
`editable` (false for a historical revision, a type that is not installed, or content that reads
only partly under its type — see [Document Types](/extending/document-types)), `epoch`, `stateVersion`,
`dirty` (the working state runs ahead of the head checkpoint), `headRevisionId`, `content` (the
type's `DocumentContent`: `TipTapContent` for rich text and markdown, `OpaqueContent` for an
opaque or uninstalled type), `revision`
(the head, or the revision asked for), `contentHash`, `collabStateSize`, `updatedAt` and `updatedBy`.
Ids are strings. The Actions behind these methods are internal.

## Creating a document node

A document node is created under a folder (or the storage root) together with its first
checkpoint, atomically. Rich-text content is a TipTap document — the root node must be
`{"type":"doc", ...}`.

::: code-group

<!-- recipe: packages/documents/tests/Recipes/DocumentsRecipeTest.php#documents-create -->

```php [PHP]
use Vaulter\Drive\Data\CreateFolderOptions;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Enums\OnNameConflict;

$node = Documents::in($drive)->create(
    name: 'Design notes',
    type: 'vaulter/rich-text',              // or 'vaulter/markdown'
    content: [
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'Hello.'],
            ]],
        ],
    ],
    parent: $folder->id,                     // null = drive root
    options: new CreateFolderOptions(OnNameConflict::Rename),
);
```

<!-- snippet: shell -->

```bash [HTTP]
# POST {prefix}/v1/drives/{drive}/documents
curl -X POST https://app.test/api/vaulter/v1/drives/42/documents \
  -H 'Content-Type: application/json' \
  -d '{
        "name": "Design notes",
        "parent_id": null,
        "type": "vaulter/rich-text",
        "content": { "type": "doc", "content": [] }
      }'
# → 201, the Node of the new kind=document node (with its ETag)
```

<!-- recipe: packages/vue/tests/recipes/documents.recipe.test.ts#vue-documents-create -->

```ts [Vue — the client]
import { useVaulterClient } from '@vaulter/vue'

const client = useVaulterClient()

const node = await client.documents.create(driveId, {
  name: 'Design notes',
  parentId: null,             // null = drive root
  type: 'vaulter/rich-text',
  content: { type: 'doc', content: [] },
})
```

:::

What happens:

- The sibling-unique guard runs first — a name clash throws `NodeNameConflictException`, or picks
  `Name (2)` with `OnNameConflict::Rename`. A type that is not registered throws
  `UnknownDocumentTypeException`; the content is decoded by the type's codec.
- One transaction creates the node and its aggregate, writes the working state
  (`state_version = 1`) and takes checkpoint **#1** (`is_autosave = false`), then fires
  `DocumentCreated` after commit.
- The node is stamped with the Vaulter document mime
  (`application/vnd.vaulter.document+json`); it is presented by its
  [document type](/extending/document-types), never by a file handler.

The request validates `name`, an optional `parent_id`, the document type `type` (`vendor/name`;
the configured default when absent) and an optional `content`. The type's codec validates the
content (`422 invalid_document_content`; for a TipTap-based type the root must be `doc`) and a type
that is not registered answers `422 unknown_document_type`. The actor needs the `Create` ability on
the destination (and the workspace-create gate of the permission driver), and the drive profile
must allow the document type.

For JSON creation and full replacement, `content` is data. Empty strings, `null`
and padded text reach the codec as distinct values, including in extension types.
The name and other envelope fields still use the host's normal input rules. If host
middleware changes the content beyond Laravel's usual string normalization, its
edited tree takes precedence. Rich text retains the existing block-aware handling
of text runs on PUT. Codecs still enforce their own format and size limits.

When upgrading, refresh cached routes and workers together. Creation now uses the
preserved content when comparing an `Idempotency-Key`. A retry across the upgrade
can return `422 idempotency_key_reused` for a body previously trimmed by Laravel.
Reconcile the original creation before submitting another request with a new key.
Existing documents and receipts remain unchanged. Downgrading restores the previous
input normalization for new requests.

## Reading content

Fetch the document's **working state** — the latest content, including the full TipTap doc:

::: code-group

<!-- recipe: packages/vue/tests/recipes/documents.recipe.test.ts#vue-documents-read -->

```ts [Vue — composable]
import { useDocument } from '@vaulter/vue'

const { content, head, load, loading } = useDocument(nodeId)

await load()
// content.value → TipTapDocument | null
// head.value    → the head DocumentContent (its `etag` goes into the next save)
```

<!-- snippet: shell -->

```bash [HTTP]
# GET {prefix}/v1/documents/{node}/content
curl -i https://app.test/api/vaulter/v1/documents/77/content
# → ETag: "77.0.3"
# → { "data": { "type": "vaulter/rich-text", "schema_version": 1, "state_version": 3,
#               "collab_epoch": 0, "revision_id": "12", "content": { "type": "doc", ... } } }
```

:::

The body holds the document's `type`, the `schema_version` of the content, the generation it
belongs to (`collab_epoch` and `state_version`), the head `revision_id` and the `content`. Nothing
in it depends on who reads it, so a reader and an editor receive the same body and the same tag:
`ETag: "{node}.{collab_epoch}.{state_version}"`. Renaming or moving the document does not change
the tag. `If-None-Match` with the current tag answers `304` — after the document has been found
and authorized, so a reader whose access was revoked gets `404`. The history listing (below)
omits `content` to stay light.

## Working state and checkpoints

- **Autosave** — every save replaces the **working state** (no history row). An **autosave
  checkpoint** (`is_autosave = true`) is taken when the head is missing or
  `vaulter-documents.revisions.checkpoint_interval_seconds` (default 300) has passed since the
  last one; `0` checkpoints every effective save. Stored checkpoints are never rewritten.
- **Named** (`is_autosave = false`, `label` set) — a durable, human-meaningful checkpoint of the
  current working state, taken on demand even when nothing changed; with `keep_forever` it is
  pinned out of pruning.

### Autosaving content

Every content write goes through `DocumentStateWriter`, the only writer of the working state:

- an identical noncollaborative save is a **no-op**; a collaborative JSON save is an explicit reseed even with identical JSON or null bytes;
- otherwise `state_version` grows by exactly one; pass `expectedStateVersion` to refuse a save
  based on a stale read (`412 document_state_mismatch`);
- replacing collaborative JSON resets the checkpoint to null and moves
  `collab_epoch`, so open collaboration rooms reload instead of merging their old history back.

::: code-group

<!-- recipe: packages/vue/tests/recipes/documents.recipe.test.ts#vue-documents-autosave -->

```ts [Vue — debounced autosave]
import { useDocument } from '@vaulter/vue'

const { load, setContent, flush, save } = useDocument(nodeId, {
  debounceMs: 800,            // the CLIENT-side debounce before a save is sent
})

// Load first: a save carries the ETag of the content it is based on.
await load()

// As the editor emits changes, schedule a debounced save:
setContent(nextTipTapDoc)

// Force-flush a pending save (e.g. on blur / before navigation):
await flush()

// Save immediately, no debounce:
await save()
```

<!-- snippet: shell -->

```bash [HTTP]
# PUT {prefix}/v1/documents/{node}/content  — 200; If-Match is required
curl -X PUT https://app.test/api/vaulter/v1/documents/77/content \
  -H 'Content-Type: application/json' \
  -H 'If-Match: "77.0.3"' \
  -d '{ "content": { "type": "doc", "content": [] } }'
```

<!-- snippet: host -->

```php [PHP]
use Vaulter\Documents\Facades\Documents;

$doc = Documents::in($drive)->update(
    $node->id,
    $tipTapDoc,
    expectedStateVersion: 3,         // optional: 412 when another save landed first
);
```

:::

The PUT returns `200` with the new working state and its new `ETag`; `update()` returns the new
`DocumentSnapshot`. Over HTTP the write needs `If-Match` with the content tag you read: without it
`428 precondition_required` (so does `*`), with a stale or weak one `412 document_state_mismatch`
— for instance after an adapter published a newer checkpoint in between. Only the JSON
`content` travels; binary state is written only through CollaborativeState. When the save changed something the action fires `DocumentContentUpdated` after
commit: `version` is the head checkpoint after the save and `created` tells whether this save
took it. The event's `actorId` is the acting user (null for the system).

::: tip Client debounce vs checkpoint interval
`useDocument({ debounceMs })` is the **client** timer before a save is sent (default
800 ms). `revisions.checkpoint_interval_seconds` is the **server** interval between autosave
checkpoints (default 300 s). Tune the client for network chatter and the server for how
granular the history is. The 0.2 key `revisions.autosave_debounce_seconds` is deprecated and
ignored: it rewrote the head in place, which checkpoints never do.
:::

### Creating a named version

Snapshot the current head as a labelled checkpoint:

::: code-group

<!-- recipe: packages/vue/tests/recipes/documents.recipe.test.ts#vue-documents-snapshot -->

```ts [Vue]
import { useRevisions } from '@vaulter/vue'

const { snapshot } = useRevisions(nodeId)

// keepForever = true pins it out of the prune window
const version = await snapshot({ label: 'Before client review', keepForever: true })
```

<!-- snippet: shell -->

```bash [HTTP]
# POST {prefix}/v1/documents/{node}/revisions  → 201
curl -X POST https://app.test/api/vaulter/v1/documents/77/revisions \
  -H 'Content-Type: application/json' \
  -d '{ "label": "Before client review", "keep_forever": true }'
```

<!-- snippet: host -->

```php [PHP]
$revision = Documents::in($drive)->snapshot($node->id, 'Before client review', keepForever: true);
```

:::

A named snapshot checkpoints the current **working state** into a fresh
`is_autosave = false` revision, makes it the head, prunes, and fires `DocumentRevisionCreated`
(`restored = false`). It changes neither `state_version` nor `collab_epoch`, so it needs no
precondition.

## Listing the version history

`GET {prefix}/v1/documents/{node}/revisions`, and one revision with its content at
`GET {prefix}/v1/documents/{node}/revisions/{revision}`. A revision can be pinned or released with
`PATCH {prefix}/v1/documents/{node}/revisions/{revision}` (`{ "keep_forever": true }`), or branched into a
new document node with `POST {prefix}/v1/documents/{node}/revisions/{revision}/copy` (`destination_id`,
`name`, `on_conflict`). A pinned revision's label is immutable.
set when it is created and not changed afterwards.

::: code-group

<!-- recipe: packages/vue/tests/recipes/documents.recipe.test.ts#vue-documents-revisions -->

```ts [Vue]
import { useRevisions } from '@vaulter/vue'

const { revisions, list } = useRevisions(nodeId)

await list()
// revisions.value → DocumentRevision[] (newest first; `content` omitted)
```

<!-- snippet: shell -->

```bash [HTTP — cursor-paginated]
# GET {prefix}/v1/documents/{node}/revisions?per_page=50
curl 'https://app.test/api/vaulter/v1/documents/77/revisions?per_page=50'
```

<!-- recipe: packages/documents/tests/Recipes/DocumentsRecipeTest.php#documents-revisions -->

```php [PHP]
use Vaulter\Drive\Data\ListOptions;

$page = Documents::in($drive)->revisions($node->id, new ListOptions(perPage: 50));
$next = Documents::in($drive)->revisions($node->id, new ListOptions(perPage: 50, cursor: $page->nextCursor));
```

:::

The listing is cursor-paginated (`per_page` clamped to 1–200, default 50), newest first (by
revision number, which follows creation order), and omits `content`. Each item is a `DocumentRevision`; ids are strings:

<!-- snippet: host -->

```ts
interface DocumentRevision {
  id: string
  number: number
  schema_version: number
  label: string | null             // set on named revisions
  is_autosave: boolean
  keep_forever: boolean
  content_hash: string | null
  is_head: boolean
  created_by: string | null
  created_at: string
  content?: object                 // only in `GET documents/{node}/revisions/{revision}`
}
```

## Restoring a prior version

A restore is **copy-forward**: it never mutates the source checkpoint — its content and Yjs
state become the working state and a fresh checkpoint records `restored_from_revision_id`, so
the history stays an immutable, auditable log.

New checkpoints record the write mode. Restoring a snapshot checkpoint permits content PUT again
for types that support snapshot writes. Types that require document commands keep that requirement.
Opening its first write session starts a new journal generation. Restoring a journal checkpoint
continues to require document commands. For checkpoints saved before the mode was recorded,
restore keeps the current mode when the checkpoint has a protocol binding and uses snapshot mode
when it has none.

::: code-group

<!-- recipe: packages/vue/tests/recipes/documents.recipe.test.ts#vue-documents-restore -->

```ts [Vue]
import { useDocument, useRevisions } from '@vaulter/vue'

const { head, load } = useDocument(nodeId)
const { restore } = useRevisions(nodeId)

await load()
const restored = await restore(versionId, { etag: head.value!.etag! })
// the new head is a copy of versionId, labelled "Restored from #N"
```

<!-- snippet: shell -->

```bash [HTTP]
# POST {prefix}/v1/documents/{node}/revisions/{revision}/restore  → 200; If-Match is required
curl -X POST https://app.test/api/vaulter/v1/documents/77/revisions/12/restore \
  -H 'If-Match: "77.0.3"'
```

<!-- snippet: host -->

```php [PHP]
$doc = Documents::in($drive)->restore($node->id, '12', expectedStateVersion: $doc->stateVersion);
// $doc->revision is the new head; $doc->revision->restoredFromRevisionId === '12'
```

:::

Over HTTP a restore is a content write, so it needs `If-Match` with the content tag, answers
`200` with the new working state and its tag, and moves the `collab_epoch`.

A restore resolves the source checkpoint **within the node's own document** (a revision id of another document, or a file revision with the same id, never
restores here), writes its payload as the working state (`state_version` +1, `collab_epoch` +1;
optional `expectedStateVersion`), takes a checkpoint labelled `Restored from #N` with
`restored_from_revision_id`, prunes, and fires `DocumentRevisionCreated` with `restored = true`.

### Recovering a lost response

Persist the host intent and the exact operation **before** sending a write. Keep the tenant, actor,
target and request preconditions together. Retry under the same authorization scope and check access
again on every read. A timeout leaves the outcome unknown. A later GET shows the state someone can
read now, which may already include work by another author.

For a keyed restore, keep the same node, revision, request body, `If-Match` and `Idempotency-Key`
throughout the [replay window](/adr/0029-idempotency). Read the current content separately using a
fresh GET on that node. The following example tracks one restore of checkpoint 12 on document 77.

| What happened | Evidence observed by the caller | What to do |
| --- | --- | --- |
| The response was lost | No receipt, even if a GET shows the expected text | Keep the intent pending. Retry the identical request within its window. |
| Restore committed | HTTP 200, `data.revision_id` = 19, `collab_epoch` = 1, `state_version` = 4 | Save the result. Check the current content tag separately. |
| A colleague saved before the retry | The replay still returns revision 19 and version 4 with `Idempotent-Replayed: true`. GET now returns version 5 | Confirm the original restore. Keep the colleague's edit and the newer ETag. |
| The document was restored again | GET returns epoch 2 | Reopen the current generation. Preserve any local draft for comparison. |
| The key was reused with a changed request | 422 `idempotency_key_reused` | Stop. Inspect the original request and receipt. |
| A new write has a stale tag | 412 `document_state_mismatch` | Read the new head and compare changes before a new decision. |
| The receipt expired | 410 `idempotency_key_expired` | Reconcile against history. Never automatically mint a new key or retry past the window. |
| Access ended | 401, 403 or 404 | Clear local views and derived data. Only resume with a newly authorized read. |

For a Laravel host, pass the restore response and the optional content response for the **same**
actor, node and intent to `OfficeRestoreResult::observe`. Use `null` for a missing response.
The return values describe the caller's view. The HTTP responses retain their original format.
`current` describes version equality at the time of the read. A different tag alone cannot prove
that a particular sentence changed.

<<< ./examples/OfficeRestoreResult.php

For snapshot autosave, `PUT .../content` uses only the content tag. Repeating the same successful PUT
returns 412 even with an idempotency key. A client that lost the first response should compare its
draft with a fresh read before offering another save. In journal mode, use the authorized command
writer. A disconnected room cannot authorize a switch to snapshot writes.

### Matching results across owners

A host can associate several commands with one intent. Store the following references per step.
Compare positions only within their owner, resource and generation. A confirmation from one step
cannot complete a second step that is still waiting for its own receipt.

| Owner | Request identity and basis | Evidence and subsequent read |
| --- | --- | --- |
| Documents | Keyed checkpoint or restore, original `If-Match` for restore | Checkpoint `data.id` or restored `data.revision_id`. Read `collab_epoch`, `state_version` and `etag` from current content. |
| Collaboration | Hub append `update_id`, generation and identical payload | A persisted ACK binds the update to `generation` and `seq`. Checkpoint coverage and delivery to a peer are separate observations. |
| Sheets | `command_id`, `expected_generation`, policy and original preconditions | Read `data.receipt_id` and `data.marker` from the command status. Compare the workbook's current marker by generation and position. |
| Review | `external_system` and `external_assignment_id` bind the assignment to a revision. The outcome carries `source_version` and `event_hash`. | Read the approval ID, assigned revision, state and source version. Keep the delivery key separate from the assignment. |
| AI | Proposal ID and digest, authorized resource and `command_id` | Poll `office.status` for the same command. Verify `receipt_id` with `at_commit` and `current` separately. |

Each owner controls its replay window and error codes. For example, Sheets and AI use
`idempotency_conflict` and `idempotency_window_expired`. Preserve the owner's code and inspect its
recovery instructions. On the Core outbox, `event_id` identifies an occurrence and
`(event_id, consumer_id)` tracks delivery. A delivery retry may trigger another authorized read.
It must never trigger a new restore. Keep request bodies, tokens and document text out of telemetry.

Run the host examples from the Vaulter checkout. The second command checks restoration of journal
checkpoints and rejection of an edit using the previous session.

<!-- snippet: shell -->

```bash
scripts/t sqlite -p integration -j 1 --no-skips -- tests/Integration/Recipes/OfficeWriteResultsTest.php
scripts/t sqlite -p documents -j 1 --no-skips -- tests/Http/CollaborationSessionV1Test.php tests/Collaboration/SecondProtocolTest.php
```

## Pruning & retention

The history is bounded by `config('vaulter-documents.revisions.limit')` — the number of most-recent
checkpoints kept (`0` = unlimited). Pruning runs **inside** the write transaction right after
each checkpoint (`DocumentRevisionStoreRepository::prune`).

<!-- snippet: config -->

```php
// config/vaulter-documents.php
'revisions' => [
    'limit' => 50,                          // stored checkpoints per document before pruning (0 = ∞)
    'checkpoint_interval_seconds' => 300,   // autosave checkpoint interval described above
],
```

The prune **never** deletes:

- a **`keep_forever`** version — these are excluded before the window is counted, so they
  never count against `max` and are never deleted; and
- the **current head** and checkpoints protected by an active `RevisionPruneProtection` contribution.

The newest `max` of the remaining (prunable) rows are kept; everything past that window is
deleted. `versions.max` falls back to the legacy `max_versions` key if unset. The head is also
protected by the head foreign key on PostgreSQL/MySQL.

::: warning Pruning is permanent
A pruned checkpoint is hard-deleted. Pin anything you must keep with a named,
`keep_forever` checkpoint **before** it falls out of the `max` window.
:::

## Publish one checkpoint to a reader {#reader-edition}

A reader can receive a host edition without gaining access to the working tree.
The example supports rich text and one optional file revision. It uses
`copyFromRevision` even if the working state has already changed. Ordinary
node copy would carry the latest working text. Use a private destination
in the same drive, accessible only to the publisher. Keep that folder out of
public listings, share links and draft search.

Copy the classes to `app/Office` and install the migration on the Vaulter
connection. Register the module from a host provider using `OffersModules`
and `$this->offerModule(OfficePublicationModule::class)` in `register()`.
Keep the module active on workers that prune revisions. Configure these
Laravel gates in the host before enabling the endpoints.

| Gate | Checks on each call |
| --- | --- |
| `publish-edition` | Publisher, tenant, drive, source, approved revision, private destination and authorized attachment pair. Check any embedded links and media against the audience policy. |
| `read-edition` | Current viewer, tenant, drive, host edition ID and current audience. A revoked membership must take effect on the next request. |
| `read-edition-report` | For a report edition, check the exact release, its expiry and the viewer's live workbook access on every channel, including AI. A missing gate denies the report. |
| `download-edition-report` | Separately authorize the current viewer to download the issued DOCX for this drive and edition. |
| `withdraw-edition` | Current publisher, tenant, drive and right to withdraw this edition. |

Resolve the publisher from trusted host records in the current tenant. Use a
fresh acting user handle for this drive on every request. Never pass a system
handle or a client-selected identity. Keep both source and copy private.
Use a stable absolute Unix timestamp for retries. A different expiry or file
for the same revision requires a new release decision.

<!-- snippet: host -->

```php
use App\Office\OfficePublications;

$editions = app(OfficePublications::class);
$id = $editions->publish($publisher, $sourceId, $approvedRevisionId, $folderId, $until, [
    'node' => $fileId,
    'revision' => $fileRevisionId,
]);
```

For a workbook-dependent edition resolve the approved report from the host
decision and pass its ID as `reportRelease:`. The publish gate must require
this link for every dependent memo and verify the release belongs to that
decision, memo and revision. Never trust a client-supplied classification.
An optional file may disappear while an ordinary edition remains readable.
Losing access to a required workbook instead hides the entire edition.

For the [single-range report example](/guides/operations/backup-and-restore#create-an-approved-report),
bind `read-edition-report` to the following check. Resolve the publisher again
in the current tenant. Keep the independent audience gate enabled.
For an earlier installation add nullable `report_release` before deploying
and suspend dependent addresses until the host has backfilled the binding.

<!-- snippet: host -->

```php
use App\Office\OfficeReport;
use Illuminate\Support\Facades\Gate;

Gate::define('read-edition-report', function ($viewer, $driveId, $memo, $revision, $release) use ($publishers) {
    $actor = $publishers->forCurrentTenant($driveId);

    return $actor !== null && app(OfficeReport::class)->allowsEdition($actor, $viewer, $memo, $revision, $release);
});
```

Store the opaque ID against the host address. The unique key keeps the
drive, original node and revision together. Only the publisher should have
a link back to that original. For the address, preview and every entry of
the host's publication history, use the same authorized read. List only
successful results, then count them. Never expose the working timeline,
private folder, original title or revision metadata through the reader URL.

<!-- snippet: host -->

```php
$edition = $editions->read($publisher, $request->user(), $id);
abort_if($edition === null, 404);

return response()->json($edition)->header('Cache-Control', 'private, no-store');
```

For the DOCX route accept only the opaque edition ID. Supply the trusted
reader on the server. It uses the approved release and a private publisher
handle. The viewer needs the audience grant, the live workbook grant and
the host's explicit permission to download the edition. Both audience and
source checks run again after staging up to 64 MiB. Keep
`OfficeReport::openIssued` internal to the host. A direct route to that
method would bypass the edition gates.

<!-- snippet: host -->

```php
$stream = $editions->report($publisher, $request->user(), $id, app(OfficeReport::class)->openIssued(...));
abort_if($stream === null, 404);

return response()->streamDownload(static function () use ($stream) {
    try {
        fpassthru($stream);
    } finally {
        fclose($stream);
    }
}, 'report.docx', ['Cache-Control' => 'private, no-store']);
```

Render JSON with the host's read-only schema. Resolve attachments separately
through `attachment($publisher, $viewer, $id)`. A missing stream means 404.
Use a neutral download name, stream the bytes and close the handle in
`finally`. This checks the reader's current Download permission on the
exact file revision. Include [OfficeFileDelivery](/concepts/events#verified-file-delivery)
in the host. Both the attachment badge and download verify up to 64 MiB
before returning, so avoid this call in unbounded listings. For existing
editions add the nullable `attachment_digest` column first, then backfill
from each authorized original revision. Missing digests hide attachments.
If its retention ends sooner, the attachment becomes
unavailable. The publishing host must arrange matching file retention for
required exhibits or refuse publication.

Trashing the original suspends every reader path. Restoration permits a
fresh read only after rechecking the audience, original and copy. A purge
makes the edition unavailable even if the copy survives. Call
`withdraw($publisher, $id)` to stop reader access independently of storage.
Withdrawal is terminal for this address. Neither a retry nor restoration
reactivates a withdrawn edition.

The host contributes a `RevisionPruneProtection` for both checkpoints until
the exclusive expiry. It leaves all independent holds and `keep_forever`
flags intact. At expiry the normal pruning window applies again. The copy
itself remains private until the host reconciles all retention reasons and
removes it under its own policy. Disable the routes first on rollback.
Preserve the mapping and protection module until all obligations end.

::: details Host migration
<<< @/guides/examples/OfficePublicationMigration.php
:::

::: details Publication module
<<< @/guides/examples/OfficePublicationModule.php
:::

::: details Publication service
<<< @/guides/examples/OfficePublications.php
:::

## Copying and deleting

Copying a document node — alone or inside a copied folder — creates a **new document** holding the
source's working state as its only checkpoint: same type and schema version, the JSON content and
Yjs state of the source, `state_version` 1, `collab_epoch` 0, a non-autosave first checkpoint. The
history, the open collaboration rooms and the **comments are not copied**; the source is not
changed. A document whose type is no longer registered is copied as opaque content with its type
kept. A copy charges the working JSON payload and its first checkpoint to the drive.
Each retained checkpoint counts separately, even when identical to the working payload.
The node's `size_bytes` shows only the working payload. Collaboration sync state is excluded.
Trashing keeps these bytes charged until purge. The upgrade migration corrects existing node
sizes and recounts affected drives, which can put a drive above its limit.

As with files, the whole copy is refused with `permission_denied` before any row is created when the
copier lacks `View`, `Copy` or `Download` on any document in the subtree.

Purging a trashed document deletes its checkpoints in batches of 500, then the document row, before
the node itself goes. Without the documents package, drive purges documents by the foreign-key
cascade and refuses to copy them (`unsupported_node_kind`); shortcuts still cannot be copied.

## Events

Every document-node write fires an after-commit event (`ShouldDispatchAfterCommit`) — wire
listeners, the activity feed or [webhooks](./recipes.md#webhooks) to them:

| Event | Fired by | Payload |
|---|---|---|
| `Vaulter\Documents\Events\Documents\DocumentCreated` | create | `node`, `version` (checkpoint #1), `stateVersion`, `epoch`, `actorId` |
| `Vaulter\Documents\Events\Documents\DocumentContentUpdated` | autosave / collaboration checkpoint (only when something changed) | `node`, `version` (the head checkpoint after the save), `created` (bool — this save took a checkpoint), `stateVersion`, `epoch` (after the save), `actorId` |
| `Vaulter\Documents\Events\Revisions\DocumentRevisionCreated` | named / restore | `node`, `version`, `stateVersion`, `epoch`, `restored` (bool), `actorId` |

## Errors

| Exception | When |
|---|---|
| `Documents\Exceptions\NotADocumentException` | A content/version operation targets a node that is not `kind=document`. |
| `Exceptions\Nodes\NodeNotFoundException` | The node is missing, trashed, in another drive or tenant, or the actor cannot see it (`404 node_not_found`). |
| `Exceptions\Access\PermissionDeniedException` | The actor sees the node but lacks the ability (`403 permission_denied`), e.g. export without `Download`. |
| `Documents\Exceptions\UnknownDocumentTypeException` | `create()` names a type that is unknown or not enabled (`422 unknown_document_type`). |
| `Documents\Exceptions\CommentNotFoundException` | A comment id that does not belong to the addressed node (`404 comment_not_found`). |
| `Documents\Exceptions\InvalidDocumentContentException` | The root content node is not `{"type":"doc"}`, or it exceeds `max_document_size_kb`. |
| `Documents\Exceptions\DocumentRevisionNotFoundException` | A revision id that does not belong to the node's document. |
| `Documents\Exceptions\StaleDocumentStateException` | `expectedStateVersion` no longer matches (`412 document_state_mismatch`). |
| `Documents\Exceptions\DocumentStatePendingException` | Saved collaboration edits are not in the content yet; the read, export, replace or restore was refused untouched (`409 document_state_pending`, retry later). |
| `Exceptions\Drive\NodeNameConflictException` | A create collides with a sibling name. |

## Next

- [Document Handlers](/extending/file-handlers) — which editor / preview / download surface a
  node opens in, and adding a **new format with no migration**.
- [Export](./export.md) — render a document's content to HTML / Markdown, and register your
  own PDF/DOCX exporter.
