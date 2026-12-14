#!/bin/bash
# SPDX-License-Identifier: CC0-1.0
# vendor-check.sh DEST [UPSTREAM-REPO] - a vendored copy (tools/vendor.sh) is unchanged: every file listed in
# DEST/HWFX-SHA256SUMS has that hash, no file was added, and, when the upstream repository is given, each file equals the
# upstream commit named in DEST/HWFX-VERSION.
# Exit 0 = equal, 1 = drift (listed), 2 = usage.
set -uo pipefail
DEST=${1:?usage: vendor-check.sh DEST [UPSTREAM-REPO]}; UP=${2:-}
DEST=$(cd "$DEST" && pwd) || exit 2
export LC_ALL=C
[ -s "$DEST/HWFX-SHA256SUMS" ] && [ -s "$DEST/HWFX-VERSION" ] || { echo "no HWFX-SHA256SUMS/HWFX-VERSION in $DEST" >&2; exit 2; }
fail=0
(cd "$DEST" && sha256sum --quiet -c HWFX-SHA256SUMS) || { echo "drift: a file differs from HWFX-SHA256SUMS"; fail=1; }
extra=$(cd "$DEST" && find . -type f ! -name HWFX-VERSION ! -name HWFX-SHA256SUMS | sed 's|^\./||' | sort | comm -23 - <(awk '{print $2}' "$DEST/HWFX-SHA256SUMS" | sort))
[ -z "$extra" ] || { echo "drift: files not in the vendored list: $extra"; fail=1; }
if [ -n "$UP" ]; then
  c=$(head -1 "$DEST/HWFX-VERSION" | cut -d' ' -f1)
  git -C "$UP" cat-file -e "$c^{commit}" || { echo "upstream $UP has no commit $c" >&2; exit 2; }
  while read -r sum f; do
    [ "$(git -C "$UP" show "$c:$f" | sha256sum | cut -d' ' -f1)" = "$sum" ] || { echo "drift: $f is not upstream $c:$f"; fail=1; }
  done <"$DEST/HWFX-SHA256SUMS"
  n=$(git -C "$UP" ls-tree -r --name-only "$c" -- lib LICENSE README.md tools/vendor-check.sh | wc -l); m=$(grep -c -E '  (lib/|LICENSE$|README.md$|tools/vendor-check.sh$)' "$DEST/HWFX-SHA256SUMS")
  [ "$n" = "$m" ] || { echo "drift: upstream $c has $n loader files, the copy $m"; fail=1; }
fi
[ $fail = 0 ] && echo "vendored copy equals $(head -1 "$DEST/HWFX-VERSION")${UP:+ (checked against $UP)}"
exit $fail
