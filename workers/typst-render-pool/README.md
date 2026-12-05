# Typst 0.15.1 Hermetic Render Pool

Warm preview worker configuration and sandboxed CLI wrapper for deterministic `PDF/A-2u` and `PDF/A-3u` generation.

## Security Invariants

- **Pinned engine:** `Typst 0.15.1`.
- **Zero package downloads:** `PackagePolicy::deny_all()` with an empty read-only package path.
- **Zero network access:** executed with `--unshare-net` (`bwrap`) and cleared proxy environment variables.
- **Deterministic typography:** `--ignore-system-fonts` with explicit bundled font directory.
- **Supported archival standards:** `PDF/A-2u` (`a-2u`) and `PDF/A-3u` (`a-3u`).
