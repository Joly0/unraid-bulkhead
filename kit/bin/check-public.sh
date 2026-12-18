#!/bin/bash
# check-public.sh <plugin-repo> [ref] - readiness of a repository for a public push. Read-only.
# Patterns of private names, and of attribution, live outside any repository (~/.config/git-privacy/blocklist), never in
# this file: a tracked list of what to hide is itself the leak.
set -uo pipefail
# Fail closed: a check passes only when its command ran and found nothing. Every grep and git status is read (0 = found,
# 1 = nothing found, anything else = the command failed), and so is what git wrote to stderr: git grep answers 1, like
# "nothing found", for a tree it could not read. A scan that failed is a FAIL, never "no match".
# Nothing a command wrote to stderr is printed, and no pattern: the patterns are the private names, and what this script
# prints ends up in logs. A bad pattern is named by its file and line number.
fail=0; ok() { echo "ok   $*"; }; bad() { echo "FAIL $*"; fail=1; }
[ $# -ge 1 ] || { echo "FAIL usage: check-public.sh <plugin-repo> [ref]"; exit 1; }
D=$(cd "$1" 2>/dev/null && pwd) || { echo "FAIL no such directory: $1"; exit 1; }
REF=${2:-HEAD}; cd "$D" || { echo "FAIL cannot enter $D"; exit 1; }
git rev-parse -q --verify "$REF^{commit}" >/dev/null 2>&1 || { echo "FAIL $REF is not a commit of a git repository at $D"; exit 1; }
ERR=$(mktemp) || { echo "FAIL no temporary file"; exit 1; }
NAMES=$(mktemp) || { rm -f "$ERR"; echo "FAIL no temporary file"; exit 1; }
trap 'rm -f "$ERR" "$NAMES"' EXIT
BL=$HOME/.config/git-privacy/blocklist
PATS=(-e '192\.168\.' -e '/home/[a-z]')
for f in "$BL" "$HOME/.config/git-privacy/attribution"; do
  if [ ! -f "$f" ] || [ ! -r "$f" ]; then bad "no pattern file $f"; continue; fi
  lines=(); mapfile -t lines <"$f" || { bad "cannot read $f"; continue; }   # mapfile also takes a last line without a newline
  n=0; i=0; invalid=0
  for p in "${lines[@]}"; do
    i=$((i + 1)); p=${p%$'\r'}; [ -n "$p" ] || continue
    # both programs that will use the pattern have to accept it (nothing to search here: 1 = accepted)
    grep -q -i -E -e "$p" </dev/null 2>/dev/null; a=$?
    git grep -q -I -i -E -e "$p" "$REF" -- ':(literal)no such path' >/dev/null 2>&1; b=$?
    if [ $a != 1 ] || [ $b != 1 ]; then bad "$f line $i is not a valid pattern (not shown here; fix that line)"; invalid=1; continue; fi
    PATS+=(-e "$p"); n=$((n + 1))
  done
  if [ $n = 0 ]; then bad "no pattern in $f"; elif [ $invalid = 0 ]; then ok "read $f"; fi
done
EXCL=(':!packages' ':!*.png' ':!*.txz')
hits=$(git grep -n -I -i -E "${PATS[@]}" "$REF" -- . "${EXCL[@]}" 2>"$ERR"); r1=$?; e1=$(wc -c <"$ERR")
own=$(git grep -n -I -w -E 'OWNER' "$REF" -- . ':!kit' "${EXCL[@]}" 2>"$ERR"); r2=$?; e2=$(wc -c <"$ERR")
if [ $r1 -gt 1 ] || [ $r2 -gt 1 ] || [ "$e1" != 0 ] || [ "$e2" != 0 ]; then
  bad "tree: the scan itself failed (git grep status $r1 and $r2, errors from git: $([ "$e1$e2" = 00 ] && echo no || echo yes)), so nothing is known about the tree at $REF"
elif [ $r1 = 0 ] || [ $r2 = 0 ]; then bad "tree:"; printf '%s\n' "$hits" "$own" | grep . | cut -c1-160 | head -20
else ok "no private names, addresses or attribution in the tree at $REF"; fi
log=$(git log --format='%h %B' "$REF" 2>"$ERR"); r=$?
if [ $r != 0 ] || [ -s "$ERR" ]; then bad "messages: git log failed (status $r)"
else
  msgs=$(grep -i -E "${PATS[@]}" <<<"$log" 2>/dev/null); r=$?
  case $r in
    0) bad "messages:"; cut -c1-160 <<<"$msgs" | head ;;
    1) ok "no private names in commit messages" ;;
    *) bad "messages: the scan itself failed (grep status $r)" ;;
  esac
fi
who=$(git log --format='%an <%ae> | %cn <%ce>' "$REF" 2>"$ERR"); r=$?
if [ $r != 0 ] || [ -s "$ERR" ] || [ -z "$who" ]; then bad "identity: git log failed (status $r)"
else
  who=$(sort -u <<<"$who" | grep -v '^dev <dev@localhost> | dev <dev@localhost>$'); r=$?
  case $r in
    0) bad "identity:"; head <<<"$who" ;;
    1) ok "every commit is dev <dev@localhost>" ;;
    *) bad "identity: the check itself failed (status $r)" ;;
  esac
fi
# the names as they are, one per NUL: without -z git quotes a name with a tab, a newline, a double quote or (unless
# core.quotePath=false) a letter outside ASCII, and a pattern anchored with ^ would then miss it
git ls-tree -r -z --name-only "$REF" >"$NAMES" 2>"$ERR"; r=$?
if [ $r != 0 ] || [ -s "$ERR" ]; then bad "tracked: git ls-tree failed (status $r)"
else
  # git grep above reads what the files hold; what they are called is searched here, name by name (grep -z)
  named=$(grep -z -i -E "${PATS[@]}" <"$NAMES" 2>/dev/null | tr '\n\t\0' '??\n'; exit "${PIPESTATUS[0]}"); r=$?
  case $r in
    0) bad "names:"; cut -c1-160 <<<"$named" | head -20 ;;
    1) ok "no private names in the names of tracked files" ;;
    *) bad "names: the scan itself failed (grep status $r)" ;;
  esac
  tracked=$(grep -z -E '(^|/)(\.cl[a]ude|CL[A]UDE\.md|\.githooks|__pycache__)(/|$)|\.pyc$' <"$NAMES" | tr '\n\t\0' '??\n'; exit "${PIPESTATUS[0]}"); r=$?
  case $r in
    0) bad "tracked:"; echo "$tracked" ;;
    1) ok "no tooling or bytecode tracked" ;;
    *) bad "tracked: the check itself failed (grep status $r)" ;;
  esac
fi
for f in README.md LICENSE CHANGELOG.md plugin.conf icon.png kit/LICENSE; do git cat-file -e "$REF:$f" 2>/dev/null && ok "$f present" || bad "$f missing"; done
for f in LICENSE kit/LICENSE; do   # text first: grep -q closes the pipe early, git show gets SIGPIPE and pipefail made this FAIL now and then (1 of 6 runs, 2026-12-07)
  txt=$(git show "$REF:$f" 2>/dev/null)
  grep -q 'GNU GENERAL PUBLIC LICENSE' <<<"$txt" && grep -q 'Version 2, June 1991' <<<"$txt" && ok "$f is the GPL, version 2" || bad "$f is not the GPL, version 2"; done
pk=$(git ls-tree --name-only "$REF" packages/ 2>"$ERR"); r=$?
if [ $r != 0 ] || [ -s "$ERR" ]; then bad "packages: git ls-tree failed (status $r)"; pk=; fi
for f in $(grep '\.txz$' <<<"$pk"); do
  list=$(git show "$REF:$f" | tar -tJ 2>/dev/null)   # the whole list first: grep -q would stop the pipe, and pipefail reports that as a failure
  grep -q '/LICENSE$' <<<"$list" && ok "$f carries the licence" || bad "$f has no licence"
done
git grep -q -i -E 'GPL|General Public License' "$REF" -- README.md && ok "README names the licence" || bad "README does not name the licence"
exit $fail
