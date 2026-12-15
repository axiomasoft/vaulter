# Roadmap — future ideas (not scheduled)

This is a parking lot for features that are **architecturally scoped but deliberately not
scheduled**: each was deferred by the maintainer or marked optional in the original working plan.
A future owner decision is needed to schedule an idea.

The [virtual office strategy](OFFICE-STRATEGY.md) and [platform roadmap](OFFICE-ROADMAP.md)
cover the proposed cross-package milestones and their acceptance criteria.

Each entry records the extension seam. Check it against the current code
and ADRs before reviving an item; the older seam description is not execution approval.

## Content ingestion & editing

### `vaulter-medialibrary-bridge`
An additive **input-only** import bridge: `spatie/laravel-medialibrary` media → `v_nodes` /
`v_blobs`. Not a dependency of core (not even `suggest`) — a separate, optional package a host
installs only if it needs to migrate existing MediaLibrary collections into Drive.
- Seam: none needed beyond the existing `Contracts\Cas\*` / node-tree write path — a bridge
  package would just call into `Vaulter::for()` / the CAS commit path like any other consumer.
- Explicitly **not** related to the legacy DocVault excision (ADR-0014) — different data source
  entirely.

### XLSX / spreadsheet collaboration (Univer)
The Sheets add-on owns the workbook type, mounted Univer editor, exchange and multi-user
workbook room. Public Documents provides the document and collaboration contracts. The next
office milestone links a report to a stable budget item and its approved revision.
[Document contracts](docs/adr/0034-document-spi-v2-and-collaboration-protocols.md) · [Office strategy](OFFICE-STRATEGY.md)

### OnlyOffice / Collabora (WOPI) handlers
High-fidelity OOXML editing via WOPI, as an opt-in `FileHandler` implementation. BYO-licence
(OnlyOffice Developer / Collabora are not bundled dependencies).
- An adapter can use the existing [file handler contract](docs/extending/file-handlers.md).

### PDF / DOCX exporters
Public Documents supplies HTML and Markdown exporters. Editor Pro provides DOCX exchange.
The office roadmap proposes producing a report from an approved revision and assessing
PDF with a consumer that needs print fidelity.
[Public exporter contract](packages/documents/src/Contracts/DocumentExporter.php) · [Office strategy](OFFICE-STRATEGY.md)

## Performance / scale (build when profiling demands it)

### ACL cache / materialized effective-grants read-model (H.4)
Today access resolution is an on-read CTE walk over ancestors. At scale, add a
version-stamped cache (`acl_version`/`tree_version`/`subject_version`/`model_version`,
length-prefixed cache key — **not** `:`-joined, per CVE-2026-48096) plus a materialized
effective-grants or ltree-closure read-model.
- Explicitly deferred in the plan as "when profiling requires it" — not a known bottleneck
  today.

### Activity hash-chaining / partitioning
The append-only `v_activity` feed is flat today (one row per event, §2.9). Hash-chaining
(tamper-evidence) and time-based partitioning are noted as future, not needed at current
scale.

## Admin UI

### `vaulter-filament` — engine-aware resources
The Filament panel's `Node`/`Document` resources are unaware of the pluggable-engine model
(`Contracts\Handlers\FileHandler`, `Vaulter\Engines\DocumentHandlerRegistry` — see
[Document handlers](/extending/file-handlers)): they don't surface which handler resolved a node,
let an admin browse registered handlers, or route a row action through a handler-specific
preview/export. Deliberately deferred — VLT-CANON scoped the engine canon itself and excluded
Filament from its scope (D6); this is the follow-up once a real consumer needs it.
- Seam: same `HandlerRegistry`/`NodeHandlerResolver` core seam the Vue client already consumes —
  a Filament resource would call `Vaulter::handlers()` / `app(NodeHandlerResolver::class)` like
  any other consumer, no core changes needed.

### `vaulter-livewire` (native Livewire components)
An alternative to the Vue client for hosts that want native Livewire/Blade components instead
of a Vue SPA island. Not started — Filament (admin) and Vue (end-user Drive UI) cover the
current product surface.

## Docs

### Granular docs IA (`/concepts/ /usage/ /api/` split)
The docs site is currently a flat `docs/guide/*` + `docs/reference/*`, and it builds fine.
Splitting into a deeper information architecture is optional — only worth doing if the flat
structure becomes hard to navigate as content grows.

### Full ru translation
The core path (introduction/quick-start/installation/configuration + concepts)
is translated. `reference/*`, recipes, filament, vue and internals guides remain English-only.
Large, mechanical, not release-blocking.

## Infra

## After 1.0 — extension points

These are future extensions, not implemented 1.0 contracts. A concrete second consumer or
customer request must justify the scope and a separate ADR before introducing a new SPI.

| Candidate | Trigger and owner boundary |
|---|---|
| DocumentImporter | A requested file-to-document workflow; documents/add-on stages results with a loss report and sandboxed parsing before committing through existing writes. |
| DocumentTranscoder | Two concrete format conversion consumers; adapter-owned conversion, no implicit state migration. |
| DocumentIndexer / DocumentThumbnailer | A second search or preview consumer; asynchronous add-on using authorized document reads. |
| SchemaMigrationPlan / extension descriptors | A real cross-version consumer requiring a declared conversion; reuse explicit state transitions and keep unknown source state intact. |
| WOPI / OnlyOffice / Collabora | A customer requiring external office editing; host adapter owns transport, authorization and licensing. |
| Additional export formats | A consumer with a specific print or interchange requirement supplies a reference document to the format owner. |
| Additional workbook protocols | A consumer needs a protocol beyond the workbook room provided by Sheets. Qualify its wire and persisted state independently. |
| React / Livewire clients | A real non-Vue consumer; neutral public REST/session contracts and host-owned UI. |

Long-running import/export jobs belong to their domain/add-on when a bounded request no longer
suffices: stable job identity, typed result/error, authorized polling and best-effort cancellation.
Reuse receipt/outbox mechanisms for retry and recovery. Retention/legal hold, offline replication,
generic batch and update masks need concrete consumers; no generic resource/IAM/operation
framework is reserved in core in anticipation of them.
