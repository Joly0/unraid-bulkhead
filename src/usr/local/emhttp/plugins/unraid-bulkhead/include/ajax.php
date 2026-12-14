<?php
/* Page requests. Unraid's own POST check (csrf_token) runs before this file, on POST only, so GET is refused here. */
header('Content-Type: application/json');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo '{"ok":false,"error":"POST only"}'; exit; }
require_once __DIR__ . '/bulkhead.php';
$bin = bh_p('/usr/local/bin/bulkhead');

function bh_exec(array $cmd): array {
  $p = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
  if (!is_resource($p)) return [false, ''];
  $out = stream_get_contents($pipes[1]);
  fclose($pipes[1]);
  return [proc_close($p) === 0, trim((string)$out)];
}
function bh_answer(bool $ok, string $msg): void { echo json_encode(['ok' => $ok, ($ok ? 'message' : 'error') => $msg], JSON_INVALID_UTF8_SUBSTITUTE); }

switch ((string)($_POST['action'] ?? '')) {
  case 'saveConfig':
    $in = json_decode((string)($_POST['config'] ?? ''), true);
    if (!is_array($in)) { bh_answer(false, 'Invalid settings'); break; }
    [$cur] = bh_config();
    $bad = [];
    foreach ($in as $k => $v) {
      if (!is_string($k) || !array_key_exists($k, bh_schema()) || !is_string($v)) { $bad[] = is_string($k) ? $k : '?'; continue; }
      $n = bh_validate($k, $v);
      if ($n === null) $bad[] = $k; else $cur[$k] = $n;
    }
    if ($bad) { bh_answer(false, 'Not valid: ' . implode(', ', array_slice($bad, 0, 10)) . '. Nothing was saved.'); break; }
    if (!bh_config_write($cur)) { bh_answer(false, 'Cannot write the settings file'); break; }
    [$ok] = bh_exec([$bin, 'reload']);
    bh_answer(true, $ok ? 'Saved and applied.' : 'Saved. The daemon is not running, so nothing was applied.');
    break;
  case 'saveCaps':
    $in = json_decode((string)($_POST['caps'] ?? ''), true);
    if (!is_array($in)) { bh_answer(false, 'Invalid caps'); break; }
    $out = ['containers' => [], 'plugins' => []];
    $bad = [];
    foreach (['containers', 'plugins'] as $kind) {
      foreach ((array)($in[$kind] ?? []) as $name => $v) {
        if (!is_string($name) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $name) !== 1 || !is_string($v)) { $bad[] = '?'; continue; }
        if (trim($v) === '') continue;
        $n = bh_validate_size_value($v);
        if ($n === null) $bad[] = "$name ($v)"; else $out[$kind][$name] = $n;
      }
    }
    if ($bad) { bh_answer(false, 'Not a size from 128M to 1024G: ' . implode(', ', array_slice($bad, 0, 10)) . '. Nothing was saved.'); break; }
    if (!bh_caps_write($out)) { bh_answer(false, 'Cannot write caps.json'); break; }
    [$ok] = bh_exec([$bin, 'reload']);
    bh_answer(true, ($ok ? 'Saved.' : 'Saved; the daemon is not running.') . ' Caps take effect only where the mode is enforce.');
    break;
  case 'snapshot':
    $s = bh_kill_snapshot((string)($_POST['name'] ?? ''));
    echo json_encode($s === null ? ['ok' => false, 'error' => 'No such snapshot'] : ['ok' => true, 'text' => $s], JSON_INVALID_UTF8_SUBSTITUTE);
    break;
  case 'control':
    $c = (string)($_POST['cmd'] ?? '');
    if (!in_array($c, ['restart', 'flush'], true)) { bh_answer(false, 'Unknown command'); break; }
    [$ok, $out] = bh_exec([$bin, $c]);
    bh_answer($ok, $out !== '' ? $out : ($ok ? 'Done.' : 'Failed.'));
    break;
  default:
    http_response_code(400);
    bh_answer(false, 'Unknown action');
}
