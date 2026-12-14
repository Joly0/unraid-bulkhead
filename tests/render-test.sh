#!/bin/bash
# shellcheck disable=SC2015
# The built package's tabs with Unraid's real stylesheets in headless Chrome, all four themes, on the fake server that
# unit.php and pages-test.php leave (observe mode, a hostile kill line). OUT=<dir> keeps the screenshots.
set -uo pipefail
HERE=$(cd "$(dirname "$0")/.." && pwd); NAME=unraid-bulkhead
OUT=${OUT:-$HERE/tests/.work/shots}; mkdir -p "$OUT"
# shellcheck disable=SC1091
. "$HERE/kit/render/render-lib.sh"
PLUGIN_ROOT=$HERE "$HERE/kit/render/fetch-webgui.sh"
php "$HERE/tests/unit.php" >/dev/null && php "$HERE/tests/pages-test.php" >/dev/null || { echo "FAIL fixture"; exit 1; }
export BH_ROOT=$HERE/tests/.work/unit-root
W=$HERE/tests/.work/render; rm -rf "$W"; mkdir -p "$W"
fail=0; ok() { echo "ok   $*"; }; bad() { echo "FAIL $*"; fail=1; }
TABS="Status=BulkheadStatus,Caps=BulkheadCaps,Kill log=BulkheadKills,Settings=BulkheadSettings,About=BulkheadAbout"
for theme in black white gray azure; do
  web=$W/web-$theme; stage_web "$web" || exit 1
  port=$(free_port); start_harness "$web" "$port" "$theme" "$TABS"
  for tab in 1 2 3 4 5; do
    shot "http://127.0.0.1:$port/?tab=$tab" "$OUT/bulkhead-$theme-$tab.png"
    [ -s "$OUT/bulkhead-$theme-$tab.png" ] || bad "no screenshot $theme tab $tab"
  done
  dom "http://127.0.0.1:$port/?tab=1" "$W/dom-$theme.html"
  [ "$(grep -c 'class="bh-lvl-' "$W/dom-$theme.html")" -ge 3 ] && ok "$theme: assessments rendered" || bad "$theme: assessments"
  grep -q '<img src="x"\|<img src=x' "$W/dom-$theme.html" && bad "$theme: kill text became markup" || ok "$theme: kill text stays text"
  grep -q '>web<' "$W/dom-$theme.html" && ok "$theme: Caps lists the container" || bad "$theme: Caps container"
  [ "$(grep -c 'ex\. ' "$W/dom-$theme.html")" -ge 21 ] && ok "$theme: settings carry ex. values" || bad "$theme: ex. values"
  grep -q 'General Public License' "$W/dom-$theme.html" && ok "$theme: About" || bad "$theme: About"
  grep -q "keep one leak from sinking the whole ship" "$W/dom-$theme.html" && ok "$theme: About says where the name comes from" || bad "$theme: About naming line"
  if grep -m 5 -E "PHP (Warning|Fatal|Parse|Deprecated)" "$web.log"; then bad "$theme: PHP errors"; fi
done
[ $fail = 0 ] && echo "RENDER PASSED" || echo "RENDER FAILED"
exit $fail
