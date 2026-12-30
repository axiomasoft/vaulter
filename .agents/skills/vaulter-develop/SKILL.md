---
name: vaulter-develop
description: Develop, test, and maintain packages inside the Vaulter monorepo while respecting package boundaries, Packman attributes, snapshots, and CI checks.
---

# Developing the Vaulter monorepo

## Package map (strict ownership in `packman.json`)

| Package | Namespace | Layer | Role |
| --- | --- | --- | --- |
| `packages/core` | `Vaulter\` | L1 | Kernel: modules, operations, outbox, idempotency, errors, `VaulterDatabase`, `KeyColumnInspector` |
| `packages/media` | `Vaulter\Media\` | L2 | CAS (`v_blobs`, `v_blob_references`), attachments (`v_media_attachments`), conversions (`v_media_conversions`), URL resolver, `Media` facade. **No dependency on `vaulter-drive`.** |
| `packages/drive` | `Vaulter\Drive\` | L3 | Unified node tree, uploads, ACL, sharing, activity, `Vaulter` facade |
| `packages/documents` | `Vaulter\Documents\` | L4 | Rich-text documents, revisions, comments, export |
| `packages/webhooks` | `Vaulter\Webhooks\` | L4 | Outbound webhooks |
| `packages/azguard` | `Vaulter\AzGuard\` | L4 | AzGuard permission bridge |
| `packages/filament` | `Vaulter\Filament\` | L4 | Filament 5 resources + `VaulterFileUpload` / `VaulterMediaPicker` (reads only public `Vaulter`/`Media` APIs) |
| `packages/vue` | `@vaulter/vue` | — | Vue 3 / TypeScript client & components |

## Non-negotiable invariants

1. **No Eloquent model leaks** across `#[Api]` boundaries — return immutable snapshot DTOs.
2. **Packman attributes:** mark every public contract `#[Api(since: '1.0')]`, `#[Spi(...)]`, or `#[Internal]`.
3. **Database access:** route through `VaulterDatabase` (not raw `DB` facade). On MySQL, DDL causes implicit commit — put tests that run `Schema::create`/`drop` in `DatabaseMigrations` (in both `Pest.php` and `tests/suites.json`).
4. **OpenAPI & Vue sync:** whenever `openapi/vaulter-v1.yaml` changes, regenerate `packages/vue/src/api/schema.d.ts`.
5. **Key columns:** adding entries to `Schema::keyColumns()` updates the total asserted in `packages/documents/tests/Schema/DocumentsKeyColumnsTest.php`.
6. **Doc snippets:** every fenced code block in `docs/{getting-started,guides,extending}` must be preceded by a marker comment (`<!-- snippet: host|config|shell|signature -->` or `<!-- recipe: ... -->`).
7. **Heavy generated files:** never read `Schema/expected/**`, `surface.json`, `php-api.json`, `error-codes.json`, or `tests/Repo/Arch/Fixtures/*.json` whole — regenerate with tools and inspect only targeted diffs via `grep`.

## Verification commands

Use PHP 8.5+ (if system `php` is 8.4, prefix with `PHP84_BIN=/usr/bin/php8.5 ./scripts/php84`):

```bash
# Targeted Pest test through scripts/t (uses tests/suites.json partitions)
PHP84_BIN=/usr/bin/php8.5 ./scripts/t sqlite -p media tests/Feature/MediaAttachmentsTest.php
PHP84_BIN=/usr/bin/php8.5 ./scripts/t sqlite -p documents tests/Schema/DocumentsKeyColumnsTest.php
PHP84_BIN=/usr/bin/php8.5 ./scripts/t sqlite -p repo tests/Repo/ZonesMapTest.php tests/Repo/TestRunnerTest.php

# Static analysis, style & Packman gates
composer lint:check          # Pint
composer phpstan             # PHPStan level max
composer gate                # Packman architecture gates
composer php-api             # Check resources/contracts/php-api.json
composer error-codes         # Check resources/contracts/error-codes.json
composer config-schema       # Check resources/schemas/config.schema.json

# @vaulter/vue & OpenAPI types
npm --workspace=@vaulter/vue run api:generate
npm --workspace=@vaulter/vue run api:check
npm --workspace=@vaulter/vue run api:surface:check
npm --workspace=@vaulter/vue run typecheck
npm --workspace=@vaulter/vue test
npm --workspace=@vaulter/vue run build
npm --workspace=@vaulter/vue run budget:check

# Documentation checks (required for any docs/ or README.md change)
PHP84_BIN=/usr/bin/php8.5 ./scripts/php84 php scripts/check-doc-links.php docs README.md packages/media/README.md packages/filament/README.md
PHP84_BIN=/usr/bin/php8.5 ./scripts/php84 php scripts/check-doc-snippets.php docs
```

## Notes

- PR titles and commit messages must follow Conventional Commits (`feat(...)`, `fix(...)`, `test(...)`, `docs(...)`, `chore(...)`).
- Do **not** commit personal agent state (`.claude/`, `.codex/`, `.cursor/`, `.gemini/`, `CLAUDE.md`, `.agents/.swissknifeman-codex-links.json`). Only `AGENTS.md` and `.agents/skills/` are tracked.
