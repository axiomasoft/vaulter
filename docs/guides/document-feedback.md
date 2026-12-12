# Save feedback and keyboard navigation

Install `VaulterPlugin` with `{ i18n: { locale: 'ru' } }` for Russian. English is the default.
Override individual strings under `i18n.messages[locale]`, for example `'document.dirty'`.
Use the document owner’s current response to decide which actions to show.

## Render a status once

`VaulterDocumentNode` supplies `saveState`, `dirty`, `lastSavedAt`, `readonly` and the localized
`message` to both the default and `#status` slots. `VaulterViewer` passes the slots through to
the `vaulter/tiptap` document viewer. Other viewer keys keep their own presentation.

| State | Meaning and response |
| --- | --- |
| `loading` | Opening a session or loading the head. Wait for `ready` to focus the editor. |
| `idle` | A loaded document is open for viewing. Respect `readonly` even if an earlier read allowed editing. |
| `dirty` | Local edits. Keep the editor mounted. The REST draft lives in this tab until it is saved or downloaded. |
| `saving` | Waiting for confirmation. Peer sync and pending local updates keep the UI in this state. |
| `saved` | A successful REST write or confirmation by the adapter. A timestamp belongs to the last save in the session and can predate the current head. |
| `conflict` | HTTP 412. Autosave pauses. Compare local `content` with `head.content` when available. |
| `error` | Loading, editing or confirmation failed. If the response was lost, check what the owner recorded before retrying. |

The default status has `role="status"`. When customizing `#status`, use its `announcement`
in one persistent, atomic live region. It stays empty when `#error` or `#conflict` already
announces an alert. Put the comparison outside the live region to avoid announcing document
contents. A slot can render `message` visually without adding another live region.

<!-- snippet: host -->

```vue
<template #status="{ announcement }">
  <p role="status" aria-atomic="true">{{ announcement }}</p>
</template>
```

With a fresh server head and permission to view, edit and download, the default conflict
UI lets the user download their local JSON as `draft.json`. A custom `#conflict` slot replaces
this UI. When `head` is null, keep the draft in memory and disable comparison and overwrite.
Calling `load()` explicitly discards the draft on a successful read. Never automatically invoke
`save()` on conflict. A save or flush queued before the conflict became visible rejects
without writing. Only a new explicit save after review uses the refreshed tag. While it runs, display
`saving`. If the response is lost or access is denied, the old comparison ends, `head`
becomes null and the draft stays in the tab. Check current access and read the server
version separately before replacing a draft. For collaboration, bind to the provided
shared document and use the adapter's own draft handling and persistence evidence.

## Keep the keyboard in the workspace

This running example edits a single plain paragraph on the snapshot path. Enter opens the focused
node. Escape returns focus through `focusNode(id)` after Vue renders the list. Keeping the editor
mounted preserves unconfirmed changes while the same user returns to the list. Pass the
latest node snapshot after permission changes. The example ends the session on a node ID
change or loss of view permission. The editor mounts after initial permissions are known.
Keep its editable setting in sync with subsequent `readonly` changes. Use a schema-aware
editor for rich documents.

<<< ../../packages/vue/tests/browser/DocumentWorkspace.vue

## Run the two-tab check

From the repository root with the workspace dependencies installed, run the following in a shell.
The temporary Playwright installation is separate from the published Vue package.

<!-- snippet: shell -->

```bash
npm run build --workspace @vaulter/vue
tools=$(mktemp -d)
npm install --prefix "$tools" --no-save playwright@1.65.1
"$tools/node_modules/.bin/playwright" install chromium
NODE_PATH="$tools/node_modules" node packages/vue/tests/browser/feedback.mjs
NODE_PATH="$tools/node_modules" node packages/vue/tests/browser/feedback.mjs --measure
```

Two Chromium tabs load the same ETag from a loopback HTTP fixture using the built ES package.
The check compares both versions, verifies the downloaded JSON, restores focus and drops an
HTTP response after the fixture accepted a write. English runs at 360 CSS pixels and Russian
uses a dark scheme with 200% CSS zoom at 640 pixels. The measurement mode reports p50 and
p95 for batches of 20 input events on a 2 KiB paragraph after warm-up. This fixture exercises
the browser and request contract. Verify the Laravel host and screen reader behavior separately.

## Upgrade and rollback

Existing props, events and `DocumentSaveState` values remain supported. Hosts with exhaustive
dictionaries should include the new `document.*` keys or use `VaulterMessages` for partial overrides.
To restore a custom presentation, supply the former status and conflict slots. No stored
draft format changes are needed.
