# @vaulter/vue

Vue 3 + TypeScript client for [Vaulter](../../README.md): a typed API client for the REST v1 contract, composables and
headless components for the Drive UI (folders, files, uploads, sharing, trash, activity, comments, document nodes). The
editor engine itself (TipTap, Univer, …) is yours.

```bash
npm install @vaulter/vue
```

Peers: `vue@^3.4` and `@tiptap/pm@^3`. Node `>=26`. See [Frontend overview](../../docs/guides/vue.md) for the plugin and
the `createVaulterClient` setup, the composables and the components.

## Collaboration adapters

The public `VaulterCollaborationKey`, `CollaborationAdapter`, `CollaborationHandle` and
`CollaborationStatus` contracts let a host supply a protocol adapter. Without an adapter,
`VaulterDocumentNode` uses the REST autosave path. Realtime editing is available as a commercial add-on.

## Development in the monorepo

```bash
npm --prefix packages/vue run typecheck     # vue-tsc
npm --prefix packages/vue run api:check     # src/api/schema.d.ts matches openapi/vaulter-v1.yaml
npm --prefix packages/vue test              # vitest
```

`src/api` imports no Vue, editor or realtime packages (arch test `tests/arch/api-no-vue.test.ts`). Regenerate the types with
`npm --prefix packages/vue run api:generate` after the OpenAPI contract changes.

### Document history and layout

Pass a scoped client to `useRevisions(nodeId, client)` or use the provided client.
Fetch only the selected snapshot and its predecessor with `client.documents.revision`.
`compareDocumentRevisions(previous, current)` compares TipTap bodies by block, returning
plain before/after text and structural changes. Use null only for a known first revision.
The checkpoint creator is not necessarily the only editor.

Import `@vaulter/vue/theme.css`. Inside `.vaulter-document-desk`, mark the scroll area
with `.vaulter-document-canvas` and the presence attributes `data-start` and `data-end`
for open panels. Use `.vaulter-document-side[data-side=start|end]` with the Vue transition
name `vaulter-slide`. Put the page and sticky controls in one `.vaulter-document-lane`,
setting `--vaulter-margin-space` to the width of the annotation gutter including its gap.
The default breakpoints reserve space for an 818px page. Use `vaulter-fade` for cards.
