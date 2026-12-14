<?php
/* Renders every tab's PHP on the fake server that unit.php leaves (tests/.work/unit-root) plus one hostile kill line,
 * and writes the HTML for dom-test.js. A PHP warning or notice fails the test. */
$HERE = dirname(__DIR__);
$R = "$HERE/tests/.work/unit-root";
if (!is_dir($R)) { echo "FAIL pages: run unit.php first\n"; exit(1); }
putenv("BH_ROOT=$R");
$docroot = "$HERE/src/usr/local/emhttp";
require_once "$docroot/plugins/unraid-bulkhead/include/bulkhead.php";
[$cfg0] = bh_config();
bh_apply($cfg0, bh_caps());   // the plan the tabs show, in observe
$fail = 0;
/* an error silenced with @ (an optional file that is missing) is not one; the rest go to stderr, not into the page */
set_error_handler(function ($no, $str, $file, $line) { global $fail; if (!(error_reporting() & $no)) return true; fwrite(STDERR, "FAIL php: $str at $file:$line\n"); $fail++; return true; });
@mkdir("$R/var/lib/unraid-bulkhead/kills", 0755, true);
file_put_contents("$R/var/lib/unraid-bulkhead/kills.csv", "time,action,pid,comm,exe,rss_kB,oom_score,cgroup,container_id,available_kB,threshold_kB,MemAvailable_kB,Shmem_kB,snapshot,note\n" .
  "2026-12-13T10:01:00+0200,kill,800,<img src=x onerror=alert(1)>,</script><b>x,204800,900,/docker/" . str_repeat('a', 64) . ',' . str_repeat('a', 64) . ",100,200,90,10,20261213-100100-kill-800.txt,\n");
file_put_contents("$R/var/lib/unraid-bulkhead/kills/20261213-100100-kill-800.txt", "snapshot text\n");
$html = '';
foreach (['Bulkhead', 'BulkheadStatus', 'BulkheadCaps', 'BulkheadKills', 'BulkheadSettings'] as $p) {
  $src = file_get_contents("$docroot/plugins/unraid-bulkhead/$p.page");
  $parts = explode("\n---\n", $src, 2);
  if (!preg_match('/^Menu="/m', $parts[0]) || !preg_match('/^Title="/m', $parts[0])) { echo "FAIL $p: header\n"; $fail++; }
  $body = $parts[1] ?? '';
  $tmp = "$HERE/tests/.work/page-$p.php";
  file_put_contents($tmp, $body);
  ob_start();
  include $tmp;
  $out = ob_get_clean();
  $html .= "<!-- $p -->\n$out\n";
  echo "ok   $p renders (" . strlen($out) . " bytes)\n";
}
file_put_contents("$HERE/tests/.work/pages.html", $html);
if (strpos($html, '<img src=x') !== false || strpos($html, '</script><b>') !== false) { echo "FAIL hostile kill line reached the HTML unescaped\n"; $fail++; }
else echo "ok   hostile values are escaped in the embedded JSON\n";
exit($fail ? 1 : 0);
