#!/usr/bin/env bash
# Build the installable plugin zip: dist/tw-divi-builder-<version>.zip containing only the tw-divi-builder/
# folder. Development files listed in .distignore (tests, reports, CI, this script) are left out.
#
#   bin/build-zip.sh            build from the last commit (HEAD); refuses to overwrite an existing zip
#   bin/build-zip.sh --force    replace an existing zip of the same version
#   bin/build-zip.sh --ref v1.4.6   build from a tag or another commit
#
# The zip is built from git (not from the working tree), so uncommitted changes are never shipped.
set -euo pipefail
cd "$(dirname "$0")/.."
SLUG="tw-divi-builder"
REF="HEAD"
FORCE=0
while [ $# -gt 0 ]; do
  case "$1" in
    --force) FORCE=1 ;;
    --ref) REF="$2"; shift ;;
    *) echo "Unknown option: $1" >&2; exit 2 ;;
  esac
  shift
done

file_at_ref() { git show "$REF:$1"; }
HEADER_VERSION="$(file_at_ref tw-divi-builder.php | sed -n 's/^[ *]*Version:[[:space:]]*\([0-9][0-9.]*\).*/\1/p' | head -1)"
CONST_VERSION="$(file_at_ref tw-divi-builder.php | sed -n "s/.*define( 'TWDB_VERSION', '\([0-9.]*\)' );.*/\1/p" | head -1)"
STABLE_TAG="$(file_at_ref readme.txt | sed -n 's/^Stable tag:[[:space:]]*\([0-9.]*\).*/\1/p' | head -1)"
if [ -z "$HEADER_VERSION" ] || [ "$HEADER_VERSION" != "$CONST_VERSION" ] || [ "$HEADER_VERSION" != "$STABLE_TAG" ]; then
  echo "Version mismatch: header '$HEADER_VERSION', TWDB_VERSION '$CONST_VERSION', readme Stable tag '$STABLE_TAG'." >&2
  exit 1
fi

OUT_DIR="dist"
ZIP="$OUT_DIR/$SLUG-$HEADER_VERSION.zip"
if [ -e "$ZIP" ] && [ "$FORCE" -ne 1 ]; then
  echo "$ZIP already exists. Use --force to replace it." >&2
  exit 1
fi
mkdir -p "$OUT_DIR"

WORK="$(mktemp -d)"
trap 'rm -rf -- "$WORK"' EXIT
mkdir "$WORK/$SLUG"
git archive "$REF" | tar -x -C "$WORK/$SLUG"

# Apply .distignore (one path per line, relative to the plugin root, leading slash optional).
if file_at_ref .distignore > "$WORK/distignore" 2>/dev/null; then
  while IFS= read -r line || [ -n "$line" ]; do
    line="${line%%#*}"
    line="$(echo "$line" | sed 's/^[[:space:]]*//; s/[[:space:]]*$//; s#^/##')"
    [ -z "$line" ] && continue
    case "$line" in *..*) echo "Skipping unsafe .distignore entry: $line" >&2; continue ;; esac
    rm -rf -- "${WORK:?}/$SLUG/$line"
  done < "$WORK/distignore"
fi

# Safety checks on the package contents.
if find "$WORK/$SLUG" -name '.*' -not -name '.' | grep -q .; then
  echo "Refusing to build: hidden files in the package:" >&2
  find "$WORK/$SLUG" -name '.*' -not -name '.' >&2
  exit 1
fi
for p in tests bin dist .github phpcs.xml.dist; do
  if [ -e "$WORK/$SLUG/$p" ]; then
    echo "Refusing to build: $p is in the package (check .distignore)." >&2
    exit 1
  fi
done
while IFS= read -r f; do
  php -l "$f" > /dev/null || { echo "PHP syntax error in $f" >&2; exit 1; }
done < <(find "$WORK/$SLUG" -name '*.php')

rm -f -- "$ZIP"
( cd "$WORK" && zip -qrX "$OLDPWD/$ZIP" "$SLUG" )
COUNT="$(unzip -Z1 "$ZIP" | grep -vc '/$')"
if command -v sha256sum > /dev/null; then
  SUM="$(sha256sum "$ZIP" | cut -d' ' -f1)"
else
  SUM="$(shasum -a 256 "$ZIP" | cut -d' ' -f1)"
fi
echo "Built $ZIP ($COUNT files) from $REF"
echo "SHA-256 $SUM"
