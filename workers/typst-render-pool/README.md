# Typst 0.15.1 Hermetic Render Pool

Warm preview worker configuration and sandboxed CLI wrapper for deterministic `PDF/A-2u` and `PDF/A-3u` generation.

## Security Invariants

- **Pinned engine:** `Typst 0.15.1`.
- **Zero package downloads:** `PackagePolicy::deny_all()` with an empty read-only package path.
- **Zero network access:** mandatory `bwrap --unshare-net` network namespace isolation with cleared proxy environment variables; fails closed (`exit 69`, `ERR_TYPST_SANDBOX_UNAVAILABLE`) if `bwrap` is unavailable — never falls back to host network execution.
- **Deterministic typography:** `--ignore-system-fonts` with explicit bundled font directory.
- **Supported archival standards:** `PDF/A-2u` (`a-2u`) and `PDF/A-3u` (`a-3u`).
