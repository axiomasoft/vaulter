# Abilities (frontend integration)

Vaulter computes per-node permissions server-side (from the actor's [roles and grants](/concepts/access-model#abilities-and-roles)) and ships them to the front-end, so
your Vue components render only the actions the user may perform. No extra API round-trips,
no permission logic duplicated in JavaScript.

## In API responses

Every node resource embeds an `abilities` object — one boolean per ability, resolved for the
authenticated actor:

```json
{
  "data": {
    "id": "01J...",
    "name": "Q3 Proposal",
    "abilities": {
      "view": true, "download": true, "comment": true, "edit": true, "create": true, "move": true,
      "copy": true, "trash": true, "restore": false, "share": true, "manage": false, "delete": false
    }
  }
}
```

`GET /nodes/{node}/abilities` returns the same object on its own. The Vue editor reads
`abilities.edit` to decide whether to mount in read-only mode.

## In PHP

<!-- recipe: packages/drive/tests/Recipes/DriveRecipeTest.php#abilities-read -->

```php
$abilities = $drive->nodes()->abilities($node);   // NodeAbilities
$canEdit = $abilities->flags['edit'];             // ability name => allowed

// One resolver pass for a whole listing instead of one call per row.
$byNode = $drive->nodes()->abilitiesMany([$node, $other]);   // node id => NodeAbilities
```

Without an acting user every flag is `false`: the client gets a read-only shell rather than
actions it may not run.

## Office profiles

A release profile lists the components an installer can supply. Determine what a particular user can do
after boot and again for each resource. The [example host catalogue](#example-host-catalogue) maps
the Office names to their owning modules, operations, registered document types and adapter checks.
It lives in the host so a base application can run without any private provider.

1. With the deployed versions and configuration, save `php artisan vaulter:operations --json` alongside
   the deployment's module fingerprint. This reference includes disabled modules. Rebuild the file,
   configuration and route caches after changing packages or module switches, restart long-lived workers
   and check `php artisan vaulter:doctor --json`. Discard a report from a different deployment.
2. Build the map of adapter checks for this request. Supply a boolean per supported adapter. Omit
   missing adapters and pass `false` for installed ones that are unavailable. Keep `status()` results
   in operator diagnostics. An invalid graph, unregistered type or missing command prevents activation.
3. Read the document as the acting user. Intersect the commands understood by this version of the view
   with the owner's current permissions, host policy and write mode. Send only `available()` to this view.
   An empty list leaves the authorized read surface intact. Repeat authorization and version checks
   when executing the command.

For a text editor with snapshot autosave, place the example class in `app/Office/OfficeCapabilities.php`.
Here `$drive` is the current user's handle, `$node` is the authorized target and `$report` is the
decoded operations report for the running deployment.

<!-- snippet: host -->

```php
use App\Office\OfficeCapabilities;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Documents\Types\DocumentTypeRegistry;
use Vaulter\Kernel;

$kernel = app(Kernel::class);
$host = new OfficeCapabilities(
    $kernel,
    $kernel->isActive('documents') ? app(DocumentTypeRegistry::class) : null,
    array_column($report['operations'], 'module', 'operation'),
);

$actions = [];
if ($host->status('documents.rich_text') === 'ready') {
    $documents = Documents::in($drive);
    $snapshot = $documents->content($node);
    $abilities = $drive->nodes()->abilities($node)->flags;
    $actions = $host->available(
        ['documents.rich_text'],
        static fn (string $key): bool => $key === 'documents.rich_text' && $abilities['edit'],
        $snapshot,
        $documents->metadata($node),
    );
}
```

The example checks `documents.documents.update_content` in `vaulter:operations`. The corresponding
HTTP route is `vaulter.v1.documents.content.update`, listed under the suffix `documents.content.update`.
The example suppresses snapshot writes for a journal document,
a historical or degraded snapshot, an unknown type or a changed head. On a head mismatch read again.
Keep an unsupported workbook as opaque content with the unsupported viewer. Never submit that payload
through the text editor. Sheets registers `vaulter/spreadsheet` and uses workbook commands.

| Adapter checks | Evidence to supply |
| --- | --- |
| Share links, comments | Feature switches and profile support, plus the actor's `share` or `comment` permission in the policy callback. |
| Collaboration | Negotiated protocol and compatible Hub for this document. Check client draft storage and checkpoint support separately. |
| Sheets | Registered workbook type and the corresponding enabled command, table, reference or reconciliation adapter for the workbook. |
| Review and Exchange | Review owns proposals, holds and approvals. Exchange owns releases and jobs. Validate DOCX converter availability and the recipient policy. |
| AI | Use the SDK's `OfficeCapabilities::forResource` for the actor, command version, source rights and write mode. Confirm MCP and Python client support separately. |

Do not reuse one edit check for every action. For example, a comment can be allowed on a document
whose text the actor cannot change. A release must check each source separately. The host can revert to
its previous catalogue without changing persisted data.

### Verify the catalogue

Run the base checks with the Vaulter development dependencies. The second command additionally
requires trusted sibling checkouts of `vaulter-collaboration`, `vaulter-sheets` and `vaulter-editor-pro`.

<!-- snippet: shell -->

```bash
scripts/t sqlite -p integration -j 1 --no-skips -- tests/Integration/Recipes/OfficeCapabilitiesTest.php
php scripts/ci/check-office-extensions.php
```

The second command boots the four extension modules enabled, disabled and enabled again. It checks
their command owners, Sheets routes and document types against `release/office-profiles.json`.
Supply the path to another profile file as the sole argument to test a candidate. Missing providers
or mismatches produce a non-zero exit. The JSON result includes module fingerprints and active
operation counts for all three boots. This source check leaves external runtime and AI adapters
absent and runs no migrations. Qualify actual services separately.

### Example host catalogue

<<< ./examples/OfficeCapabilities.php

## Inertia

Share the abilities of the current page's nodes as Inertia props and bind directly in Vue —
the booleans are already resolved server-side.
