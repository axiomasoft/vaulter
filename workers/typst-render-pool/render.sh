#!/usr/bin/env bash
set -euo pipefail

# Hermetic networkless Typst 0.15.1 render worker wrapper for PDF/A-2u and PDF/A-3u.
# Enforces PackagePolicy::deny_all(), zero system fonts, and zero outbound network access.

if [ "$#" -lt 3 ]; then
  echo "Usage: $0 <a-2u|a-3u> <input.typ> <output.pdf> [font_dir] [root_dir]" >&2
  exit 64
fi

PDF_STANDARD="$1"
INPUT_FILE="$2"
OUTPUT_FILE="$3"
FONT_DIR="${4:-/var/lib/vaulter/typst/fonts}"
ROOT_DIR="${5:-$(dirname "$INPUT_FILE")}"
TYPST_BIN="${TYPST_BIN:-typst}"

case "$PDF_STANDARD" in
  a-2u|a-3u) ;;
  *)
    echo "Unsupported PDF/A standard: $PDF_STANDARD (allowed: a-2u, a-3u)" >&2
    exit 64
    ;;
esac

# Strip all network/proxy and remote package download environment variables.
unset HTTP_PROXY HTTPS_PROXY ALL_PROXY http_proxy https_proxy all_proxy
export NO_PROXY="*"
export TYPST_PACKAGE_POLICY="deny_all"

EMPTY_PKG_DIR="$(mktemp -d)"
trap 'rm -rf "$EMPTY_PKG_DIR"' EXIT

CMD=(
  "$TYPST_BIN" compile
  --pdf-standard "$PDF_STANDARD"
  --ignore-system-fonts
  --font-path "$FONT_DIR"
  --root "$ROOT_DIR"
  --package-path "$EMPTY_PKG_DIR"
  --package-cache-path "$EMPTY_PKG_DIR"
  "$INPUT_FILE"
  "$OUTPUT_FILE"
)

if ! command -v bwrap >/dev/null 2>&1; then
  echo "ERR_TYPST_SANDBOX_UNAVAILABLE: bubblewrap (bwrap --unshare-net) is required for networkless Typst rendering; refusing to execute without network namespace isolation." >&2
  exit 69
fi

bwrap \
  --unshare-net \
  --die-with-parent \
  --ro-bind / / \
  --bind "$(dirname "$OUTPUT_FILE")" "$(dirname "$OUTPUT_FILE")" \
  --ro-bind "$EMPTY_PKG_DIR" "$EMPTY_PKG_DIR" \
  -- "${CMD[@]}"
