#!/bin/bash
# Everything that runs without a server. Run in the test container (tools: php, shellcheck, node with jsdom).
set -uo pipefail
HERE=$(cd "$(dirname "$0")/.." && pwd); fail=0
mkdir -p "$HERE/tests/.work"
"$HERE/kit/bin/lint.sh" || fail=1
php -d display_errors=stderr "$HERE/tests/unit.php" 2>"$HERE/tests/.work/unit.err" || fail=1
# a PHP warning is a defect too (an undefined key in the kill list hid behind a passing run, 2026-12-13)
if [ -s "$HERE/tests/.work/unit.err" ]; then echo "FAIL unit.php wrote to stderr:"; head -5 "$HERE/tests/.work/unit.err"; fail=1; fi
php "$HERE/tests/pages-test.php" || fail=1
if node -e 'require("jsdom")' 2>/dev/null; then node "$HERE/tests/dom-test.js" || fail=1; else echo "FAIL dom-test.js: jsdom not installed"; fail=1; fi
bash "$HERE/tests/oomd-test.sh" || fail=1
timeout 170 bash "$HERE/tests/daemon-test.sh" || fail=1
bash "$HERE/tests/migrate-test.sh" || fail=1
# the move from Memshield runs before the daemon starts, and a failed move keeps Bulkhead from starting
PLG=$HERE/unraid-bulkhead.plg
if [ "$(grep -n -e 'scripts/migrate-memshield; then' -e '^/etc/rc.d/rc.bulkhead start' "$PLG" | cut -d: -f2 | tr '\n' ' ')" = 'if ! /usr/local/emhttp/plugins/&name;/scripts/migrate-memshield; then /etc/rc.d/rc.bulkhead start ' ]; then echo "ok   the .plg moves from Memshield before it starts the daemon"; else echo "FAIL .plg migration order"; fail=1; fi
I=$HERE/src/usr/local/emhttp/plugins/unraid-bulkhead/images/bulkhead.png
if [ -s "$I" ] && grep -q 'icon="bulkhead.png"' "$HERE/unraid-bulkhead.plg" && grep -q '^Icon="bulkhead.png"' "$HERE/src/usr/local/emhttp/plugins/unraid-bulkhead/Bulkhead.page"; then echo "ok   icon wired into the .plg and the page"; else echo "FAIL icon wiring"; fail=1; fi
if grep -q '^rm -f /var/log/bulkhead.log ' "$HERE/unraid-bulkhead.plg" && grep -q 'bulkhead stop' "$HERE/unraid-bulkhead.plg"; then echo "ok   remove stops (and so restores) and deletes the log"; else echo "FAIL remove block"; fail=1; fi
[ $fail = 0 ] && echo "ALL PASSED" || echo "FAILED"
exit $fail
