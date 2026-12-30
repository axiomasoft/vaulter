# Vaulter — Agent Guide

Compact router for AI agents. Human docs live in `docs/` (VitePress). Agent skills live in `.agents/skills/` (excluded from release archives via `.gitattributes`).

## Pick your workflow

| If you are… | Read first |
| --- | --- |
| **Integrating** `vaulter-*` or `@vaulter/vue` into a host app | `.agents/skills/vaulter-integrate/SKILL.md` |
| **Developing / fixing** packages inside this monorepo | `.agents/skills/vaulter-develop/SKILL.md` |

## Never read these files whole (token traps)

Query with `grep`/targeted ranges, or regenerate with scripts:

- `packages/core/tests/Fixtures/Schema/expected/**/*.json` (144 DB matrix snapshots, ~68k lines)
- `packages/*/tests/Arch/__snapshots__/surface.json` (~11k lines)
- `packages/*/resources/contracts/*.json` (`php-api.json` / `error-codes.json`, ~7.5k lines)
- `tests/Repo/Arch/Fixtures/**/*.json` (~3.5k lines)
- `openapi/vaulter-v1.yaml` and `packages/vue/src/api/schema.d.ts` (search by path/operationId)
- `composer.lock`, `package-lock.json`

## Key entry points

- **Drive (folders, files, ACL, sharing, activity):** `Vaulter\Drive\Facades\Vaulter` → `docs/reference/php-api.md`
- **Media (model attachments, collections, conversions, URLs, asset library):** `Vaulter\Media\Facades\Media`, `HasMedia` + `InteractsWithMedia` → `docs/guides/media-collections.md`
- **Filament 5 (admin resources + `VaulterFileUpload` / `VaulterMediaPicker`):** → `docs/guides/filament.md`
- **Vue 3 client (`@vaulter/vue`):** → `docs/guides/vue.md`
- **Config keys / errors / REST API:** → `docs/reference/config.md`, `docs/reference/errors.md`, `docs/reference/rest-api.md`
