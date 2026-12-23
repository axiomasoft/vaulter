# Upgrade Guide

This file documents breaking changes and how to migrate through them. Entries are ordered
newest-first. See `CHANGELOG.md` for the full list of changes per release; this file only covers
changes that require action from consumers of the package.

## 1.0

The first release: install it on an empty database (`php artisan vaulter:install`); there is nothing
to migrate from.

From 1.0 on, each breaking change of a stable surface is listed here under the release that makes it.

### Office-next baseline (`release/office-next/versions.json`)

- **Database target:** The `office-next` program uses **PostgreSQL 18 only** for development, integration checks, and deliveries.
- **Legacy installations:** Removing legacy SQLite/MySQL support from already-published public packages requires a separate compatibility and data-migration check before upgrading production installations.
- **Pin alignment:** Compare your consumer lockfiles and `architecture/manifests/private-packages.json` against `release/office-next/versions.json` before switching profiles (`minimal`, `files-full`, `local`). To roll back, restore the previous version set as a whole.
