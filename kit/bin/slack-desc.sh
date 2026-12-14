#!/bin/bash
# slack-desc.sh NAME PURPOSE TEXT [HOMEPAGE] - print a package's install/slack-desc in Slackware's format.
# installpkg shows these lines under "PACKAGE DESCRIPTION:" and keeps them in /var/lib/pkgtools/packages/<NAME>;
# without the file it prints the heading with nothing under it.
# Format: a ruler comment, then 11 lines that each start with "NAME:"; the first is "NAME: NAME (PURPOSE)", the second
# is empty, then TEXT wrapped at 70 columns, then "Homepage: HOMEPAGE" when it still fits, then empty lines up to 11.
# NAME must be the package name as installpkg sees it (the .txz file name without -version-arch-build), because
# installpkg only reads lines that start with it.
# ex. slack-desc.sh qnap-expansion "QNAP TL-D1600S enclosure support" "Card and link checks, ..." https://github.com/...
set -euo pipefail
[ $# -ge 3 ] || { echo "usage: $0 NAME PURPOSE TEXT [HOMEPAGE]" >&2; exit 2; }
N=$1; PURPOSE=$2; TEXT=$3; HOMEPAGE=${4:-}
W=70   # Slackware's handy ruler: 70 columns of text after "NAME: "
fail() { echo "FATAL: slack-desc: $*" >&2; exit 1; }
[[ $N =~ ^[A-Za-z0-9][A-Za-z0-9._+-]*$ ]] || fail "package name '$N' is not a plain package name"
[ -n "$PURPOSE" ] || fail "PURPOSE is empty"
[ -n "$TEXT" ] || fail "TEXT is empty"
# installpkg prints the lines on the console and in the update box: plain ASCII only
for v in "$PURPOSE" "$TEXT" "$HOMEPAGE"; do
  if LC_ALL=C grep -q '[^ -~]' <<<"$v"; then fail "not plain ASCII: $v"; fi
done
FIRST="$N ($PURPOSE)"
[ ${#FIRST} -le $W ] || fail "the first line has ${#FIRST} columns, at most $W fit (shorten PURPOSE): $FIRST"
mapfile -t BODY < <(fold -s -w $W <<<"$TEXT" | sed 's/ *$//')
[ ${#BODY[@]} -le 9 ] || fail "the text needs ${#BODY[@]} lines, at most 9 fit under the first line (shorten it)"
LINES=("$FIRST" "" "${BODY[@]}")
if [ -n "$HOMEPAGE" ] && [ ${#BODY[@]} -le 7 ] && [ $((${#HOMEPAGE} + 10)) -le $W ]; then
  LINES+=("" "Homepage: $HOMEPAGE")
fi
while [ ${#LINES[@]} -lt 11 ]; do LINES+=(""); done
printf '%*s|-----handy-ruler------------------------------------------------------|\n' ${#N} ''
for l in "${LINES[@]}"; do
  if [ -n "$l" ]; then printf '%s: %s\n' "$N" "$l"; else printf '%s:\n' "$N"; fi
done
