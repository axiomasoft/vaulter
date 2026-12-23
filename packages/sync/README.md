# Vaulter Sync

The application must bind `Http\SyncHost` to a session-aware implementation.
Resolve installation, tenant, actor and device binding from the authenticated
session. Include the workspace, drive and authority in the binding. Check
access to the requested resource and operation on every invocation. A missing
host returns 503 and conflicting caller-supplied scope returns 403.

Resolve the referenced payload and verify its digest before applying a
command. Use the same database connection and transaction as the ledger.
Publish external effects through a transactional outbox.

Merge requests additionally require `Merge\MergeOwner`. The host resolves
conflicting IDs from authorized revisions. The owner serializes access to
the document, validates the submitted decisions against the persisted plan
and records the revision within its transaction. A changed head returns 412.
