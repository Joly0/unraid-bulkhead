<?php
/* Shared by the Bulkhead pages: the data each tab embeds, and the asset version for cache busting. */
require_once __DIR__ . '/bulkhead.php';
function bh_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function bh_embed(string $id, $data): string {
  return '<script type="application/json" id="' . bh_h($id) . '">' . json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) . '</script>';
}
function bh_asset_v(): string {
  $d = __DIR__ . '/../assets';
  return substr(md5((string)@md5_file("$d/bulkhead.js") . @md5_file("$d/bulkhead.css")), 0, 10);
}
/* one read per page load: every tab of the page shares it */
function bh_page_data(): array {
  static $d = null;
  if ($d !== null) return $d;
  [$cfg, $err] = bh_config();
  $plan = bh_read_json(bh_state('plan.json')) ?? [];
  $lockFile = bh_run('bulkheadd.lock');
  $running = false;
  if (is_file($lockFile) && ($h = @fopen($lockFile, 'r')) !== false) { $running = !flock($h, LOCK_EX | LOCK_NB); if (!$running) flock($h, LOCK_UN); fclose($h); }
  $m = bh_meminfo();
  $d = ['cfg' => $cfg, 'cfg_errors' => $err, 'plan' => $plan, 'running' => $running, 'oomd' => bh_oomd_status(), 'mem' => $m,
        'plan_age' => isset($plan['time']) ? time() - (int)$plan['time'] : null, 'caps' => bh_caps()];
  $d['assess'] = bh_assessments($cfg, $plan, $err);
  $d['rec'] = bh_recommendations($cfg, $plan);
  return $d;
}
