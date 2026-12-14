<?php
/* SPDX-License-Identifier: CC0-1.0
 * hwfx.php - load a host of these hardware fixtures into a directory that looks like that host's / (sys, dev, run/udev,
 * and the files the manifest gives a "mount" path), for code that takes a root prefix (DRIVEMAP_ROOT and the like).
 * lib/hwfx.py does the same in Python; tests/loaders-test.sh checks that both build the same tree.
 *
 *   require 'lib/hwfx.php';
 *   $m = hwfx_load('hosts/16bay-sata-jbod', '/tmp/root');                       // every layer
 *   $m = hwfx_load('hosts/16bay-sata-jbod', '/tmp/root', ['layers' => ['hardware']]);
 *   $j = hwfx_json('hosts/16bay-sata-jbod', 'lsblk');                           // a file of the host by its kind
 *
 * Layers: "hardware" is the Linux host itself (sysfs, lsblk, blkid, smartctl, ...); a platform's own files live under
 * platforms/<platform>/ in the host directory, with "platform": "<platform>" and their own layer name (Unraid's state
 * files: "unraid-state"). The manifest format is "hwfx" version 2 (schema/manifest.schema.json).
 *
 * sys/ is built from the host's umockdev recording (the text format of umockdev-record, https://github.com/martinpitt/umockdev):
 *   P: device path under /sys      A: attribute=value (C escapes)  H: attribute=hex bytes   L: link=target
 *   E: udev property               N: device node under /dev       S: link to the node, under /dev
 * Besides the device directories, the loader makes what the kernel would: /sys/block/<disk>, /sys/bus/<bus>/devices/<dev>,
 * /sys/class/<class>/<dev> and the "subsystem" view of each, and /dev nodes (empty files) with their S: links. Properties
 * whose name starts with ID_ are udev's, not the kernel's: they go into udev's database file of the node,
 * /run/udev/data/b<major>:<minor> (c for a character device, "S:" and "E:" lines), and not into uevent. An H: attribute
 * is written byte for byte (binary, such as vpd_pg80); an A: attribute gets a final newline as sysfs prints it.
 * A host is untrusted input (hosts come from contributors): every path of the manifest and the umockdev file must be relative
 * (mounts: absolute below the root) without "." or ".." segments, SUBSYSTEM is one name, link targets are relative and must
 * resolve inside the root, and no file, directory or link is created through a symlink or outside realpath($root); anything
 * else throws before it is written. Files already in $root stay unless the host has the same path.
 * PHP 7.2+ (the oldest PHP of Unraid 6.7). */

const HWFX_FORMAT = 'hwfx';
const HWFX_FORMAT_VERSION = 2;
const HWFX_BUSES = ['pci', 'usb', 'scsi', 'nvme-subsystem', 'platform', 'virtio', 'acpi'];

/* a relative path of plain segments: no leading "/", no empty, "." or ".." segment, no NUL */
function hwfx_relpath(string $p, string $what): string {
  if ($p === '' || $p[0] === '/' || strpos($p, "\0") !== false) throw new RuntimeException("hwfx: $what: bad path " . json_encode($p));
  foreach (explode('/', $p) as $seg) if ($seg === '' || $seg === '.' || $seg === '..') throw new RuntimeException("hwfx: $what: bad path " . json_encode($p));
  return $p;
}

function hwfx_name(string $n, string $what): string {
  if (!preg_match('/^[A-Za-z0-9_.:+-]{1,64}$/', $n) || $n === '.' || $n === '..') throw new RuntimeException("hwfx: $what: bad name " . json_encode($n));
  return $n;
}

/* a file of the host: $host/$rel must be that very path after realpath(), so no component of it (a parent directory or the
 * file itself) may be a symlink and it must lie inside the host directory */
function hwfx_hostfile(string $host, string $rel): string {
  hwfx_relpath($rel, "$host file");
  $base = realpath($host);
  $f = $base === false ? false : realpath("$host/$rel");
  if ($base === false || $f !== "$base/$rel" || !is_file($f)) throw new RuntimeException("hwfx: $host/$rel is missing, a link, or reached through a link");
  return $f;
}

function hwfx_read(string $host, string $rel): string {
  $t = file_get_contents(hwfx_hostfile($host, $rel));
  if ($t === false) throw new RuntimeException("hwfx: cannot read $host/$rel");
  return $t;
}

function hwfx_manifest(string $host): array {
  $f = "$host/manifest.json";
  $m = json_decode(hwfx_read($host, 'manifest.json'), true);
  if (!is_array($m)) throw new RuntimeException("hwfx: no readable manifest at $f");
  if (($m['format'] ?? null) !== HWFX_FORMAT || ($m['format_version'] ?? null) !== HWFX_FORMAT_VERSION)
    throw new RuntimeException("hwfx: $f is not format " . HWFX_FORMAT . " version " . HWFX_FORMAT_VERSION);
  if (!is_array($m['files'] ?? null)) throw new RuntimeException("hwfx: $f has no file list");
  foreach ($m['files'] as $i => $e) {
    if (!is_array($e)) hwfx_fail("$f files[$i] is not an object");
    foreach (['path', 'kind', 'layer', 'mount', 'platform'] as $k) if (isset($e[$k]) && !is_string($e[$k])) hwfx_fail("$f files[$i]: $k is not a string");
    $p = hwfx_relpath((string)($e['path'] ?? ''), "$f files[$i]");
    if (isset($e['mount'])) hwfx_relpath(ltrim((string)$e['mount'], '/'), "$f files[$i] mount") && ((string)$e['mount'])[0] === '/' || hwfx_fail("$f files[$i]: mount must be absolute");
    if (isset($e['layer'])) hwfx_name((string)$e['layer'], "$f files[$i] layer");
    // platforms/<name>/... belongs to that platform, and only such a file has a platform (never the hardware layer)
    $pl = preg_match('#^platforms/([^/]+)/#', $p, $pm) ? $pm[1] : null;
    if (($e['platform'] ?? null) !== $pl || $pl !== null && ($e['layer'] ?? 'hardware') === 'hardware') hwfx_fail("$f files[$i]: a file under platforms/<name>/ has \"platform\": \"<name>\" and a layer of its own, any other file no platform");
    hwfx_hostfile($host, $p);
  }
  return $m;
}

function hwfx_fail(string $msg): bool { throw new RuntimeException("hwfx: $msg"); }

/* the files of a kind ("umockdev", "lsblk", "blkid", "unraid-state", ...), as manifest entries */
function hwfx_files(string $host, string $kind): array {
  return array_values(array_filter(hwfx_manifest($host)['files'], function ($e) use ($kind) { return ($e['kind'] ?? '') === $kind; }));
}

function hwfx_text(string $host, string $kind): string {
  $f = hwfx_files($host, $kind);
  if (count($f) !== 1) throw new RuntimeException("hwfx: $host has " . count($f) . " files of kind $kind, want 1");
  return hwfx_read($host, $f[0]['path']);
}

function hwfx_json(string $host, string $kind): array {
  $j = json_decode(hwfx_text($host, $kind), true);
  if (!is_array($j)) throw new RuntimeException("hwfx: $host: the $kind file is not JSON");
  return $j;
}

/* blkid -p -o export output: [DEVNAME => [KEY => value]] */
function hwfx_blkid(string $host): array {
  $out = [];
  foreach (preg_split('/\n\s*\n/', trim(hwfx_text($host, 'blkid'))) as $blk) {
    $r = [];
    foreach (explode("\n", $blk) as $l) if (strpos($l, '=') !== false) { [$k, $v] = explode('=', $l, 2); $r[$k] = $v; }
    if (isset($r['DEVNAME'])) { $d = $r['DEVNAME']; unset($r['DEVNAME']); $out[$d] = $r; }
  }
  return $out;
}

/* umockdev text -> [path => ['A' => [name => bytes], 'L' => [name => target], 'E' => [k => v], 'N' => node|null, 'S' => [links],
 *                    'B' => [name => true for each attribute given as H: (binary)]]
 * Records of the same path (a parent recorded with each child) are merged. Every name and path is checked here. */
function hwfx_parse_umockdev(string $text): array {
  $devs = []; $cur = null;
  foreach (explode("\n", $text) as $n => $line) {
    $line = rtrim($line, "\r"); $at = 'umockdev line ' . ($n + 1);
    if ($line === '' || $line[0] === '#') { if ($line === '') $cur = null; continue; }
    if (strlen($line) < 3 || $line[1] !== ':' || $line[2] !== ' ') throw new RuntimeException("hwfx: $at: no \"X: \" prefix");
    $t = $line[0]; $v = substr($line, 3);
    if ($t === 'P') {
      if (strpos($v, '/devices/') !== 0) throw new RuntimeException("hwfx: $at: path not under /devices/");
      hwfx_relpath(substr($v, 1), $at);
      $cur = $v; $devs[$cur] = $devs[$cur] ?? ['A' => [], 'L' => [], 'E' => [], 'N' => null, 'S' => [], 'B' => []];
      continue;
    }
    if ($cur === null) throw new RuntimeException("hwfx: $at: no P: line before it");
    switch ($t) {
      case 'A': case 'H': case 'L': case 'E':
        $eq = strpos($v, '=');
        if ($eq === false) throw new RuntimeException("hwfx: $at: no \"=\"");
        $k = substr($v, 0, $eq); $val = substr($v, $eq + 1);
        if ($t === 'E') {
          if (!preg_match('/^[A-Za-z0-9_]+$/', $k)) throw new RuntimeException("hwfx: $at: bad property name");
          if ($k === 'SUBSYSTEM') hwfx_name($val, "$at SUBSYSTEM");
          $devs[$cur]['E'][$k] = $val; break;
        }
        hwfx_relpath($k, $at);
        if (isset($devs[$cur]['A'][$k]) && $t === 'L' || isset($devs[$cur]['L'][$k]) && $t !== 'L') throw new RuntimeException("hwfx: $at: $k is both a file and a link");
        if ($t === 'A') { $devs[$cur]['A'][$k] = stripcslashes($val); unset($devs[$cur]['B'][$k]); }
        elseif ($t === 'H') { $b = @hex2bin(preg_replace('/\s+/', '', $val)); if ($b === false) throw new RuntimeException("hwfx: $at: bad hex"); $devs[$cur]['A'][$k] = $b; $devs[$cur]['B'][$k] = true; }
        else { if ($val === '' || $val[0] === '/') throw new RuntimeException("hwfx: $at: link target must be relative"); $devs[$cur]['L'][$k] = $val; }
        break;
      case 'N': $devs[$cur]['N'] = hwfx_relpath(explode('=', $v, 2)[0], $at); break;
      case 'S': $devs[$cur]['S'][] = hwfx_relpath($v, $at); break;
      default: throw new RuntimeException("hwfx: $at: unknown type $t");
    }
  }
  return $devs;
}

/* lexical normalisation of an absolute path ("a/b/../c" -> "a/c"); null when ".." climbs above "/" */
function hwfx_norm(string $p): ?string {
  $o = [];
  foreach (explode('/', $p) as $seg) {
    if ($seg === '' || $seg === '.') continue;
    if ($seg === '..') { if (!$o) return null; array_pop($o); continue; }
    $o[] = $seg;
  }
  return '/' . implode('/', $o);
}

/* the directory $root/$rel, created one segment at a time; refuses a segment that is a symlink or not a directory, and
 * checks the result against realpath($root). Returns the absolute path. */
function hwfx_dir(string $root, string $rel): string {
  $base = realpath($root);
  if ($base === false) throw new RuntimeException("hwfx: no root $root");
  $d = $base;
  if ($rel !== '') foreach (explode('/', hwfx_relpath($rel, 'directory')) as $seg) {
    $d .= "/$seg";
    if (is_link($d)) throw new RuntimeException("hwfx: refusing to go through the symlink $d");
    if (!file_exists($d) && !@mkdir($d, 0755) && !is_dir($d)) throw new RuntimeException("hwfx: cannot create $d");
    if (!is_dir($d)) throw new RuntimeException("hwfx: $d is not a directory");
  }
  $r = realpath($d);
  if ($r === false || ($r !== $base && strpos($r, "$base/") !== 0)) throw new RuntimeException("hwfx: $d is outside the root");
  return $d;
}

/* write $root/$rel; never through a symlink, never outside the root */
function hwfx_write(string $root, string $rel, string $v): void {
  $dir = hwfx_dir($root, dirname($rel) === '.' ? '' : dirname($rel));
  $f = $dir . '/' . basename($rel);
  if (is_link($f)) throw new RuntimeException("hwfx: refusing to write through the symlink $f");
  if (file_exists($f) && !is_file($f)) throw new RuntimeException("hwfx: $f is not a file");
  if (file_put_contents($f, $v) === false) throw new RuntimeException("hwfx: cannot write $f");
}

/* symlink $root/$rel -> $target (relative); the target must resolve (lexically) inside the root */
function hwfx_symlink(string $root, string $rel, string $target): void {
  if ($target === '' || $target[0] === '/') throw new RuntimeException("hwfx: link target must be relative: $rel");
  // as sysfs writes them: "../" segments first, then plain names; a ".." after a name could climb out through another link
  $segs = explode('/', $target); $i = 0;
  while ($i < count($segs) && $segs[$i] === '..') $i++;
  for (; $i < count($segs); $i++) if (in_array($segs[$i], ['', '.', '..'], true)) throw new RuntimeException("hwfx: link $rel: target must be ../ segments then plain names");
  $base = realpath($root);
  $dir = hwfx_dir($root, dirname($rel) === '.' ? '' : dirname($rel));
  $to = hwfx_norm(substr($dir, strlen($base)) . "/$target");
  if ($to === null) throw new RuntimeException("hwfx: link $rel points outside the root");
  $l = $dir . '/' . basename($rel);
  if (is_link($l)) { if (readlink($l) === $target) return; throw new RuntimeException("hwfx: link $l exists with another target"); }
  if (file_exists($l)) throw new RuntimeException("hwfx: $l exists and is not a link");
  if (!symlink($target, $l)) throw new RuntimeException("hwfx: cannot link $l");
}

/* for consumers that write their own extra files (absolute path, made for them): no write through a symlink */
function hwfx_put(string $f, string $v): void {
  if (!is_dir(dirname($f)) && !@mkdir(dirname($f), 0755, true) && !is_dir(dirname($f))) throw new RuntimeException("hwfx: cannot create " . dirname($f));
  if (is_link($f)) throw new RuntimeException("hwfx: refusing to write through the symlink $f");
  if (file_put_contents($f, $v) === false) throw new RuntimeException("hwfx: cannot write $f");
}

/* relative path from directory $from to $to (both absolute, below the same root) */
function hwfx_rel(string $from, string $to): string {
  $a = explode('/', trim($from, '/')); $b = explode('/', trim($to, '/'));
  while ($a && $b && $a[0] === $b[0]) { array_shift($a); array_shift($b); }
  return rtrim(str_repeat('../', count($a)) . implode('/', $b), '/');
}

function hwfx_build_sys(array $devs, string $root): void {
  foreach ($devs as $p => $d) {
    $rel = 'sys' . $p;
    hwfx_dir($root, $rel);
    foreach ($d['A'] as $k => $v) hwfx_write($root, "$rel/$k", isset($d['B'][$k]) || substr($v, -1) === "\n" ? $v : "$v\n");
    foreach ($d['L'] as $k => $t) {
      hwfx_symlink($root, "$rel/$k", $t);
      if ($k === 'driver') { $to = hwfx_norm("/$rel/" . dirname($k) . "/$t"); if ($to !== null) hwfx_dir($root, ltrim($to, '/')); }
    }
    // uevent as the kernel writes it: no SUBSYSTEM line (that is the "subsystem" link), DEVNAME without /dev/
    $ue = '';
    foreach ($d['E'] as $k => $v) if ($k !== 'SUBSYSTEM' && strpos($k, 'ID_') !== 0) $ue .= "$k=" . ($k === 'DEVNAME' && strpos($v, '/dev/') === 0 ? substr($v, 5) : $v) . "\n";
    if ($d['E']) hwfx_write($root, "$rel/uevent", $ue);
    $sub = $d['E']['SUBSYSTEM'] ?? '';
    if ($sub === '') continue;
    $name = basename($p);
    $view = in_array($sub, HWFX_BUSES, true) ? "sys/bus/$sub" : "sys/class/$sub";
    hwfx_dir($root, $view);
    hwfx_symlink($root, "$rel/subsystem", hwfx_rel("/$rel", "/$view"));
    if ($sub === 'block') {
      if (($d['E']['DEVTYPE'] ?? '') === 'disk') hwfx_symlink($root, "sys/block/$name", hwfx_rel('/sys/block', "/$rel"));
      hwfx_symlink($root, "sys/class/block/$name", hwfx_rel('/sys/class/block', "/$rel"));
    } elseif (in_array($sub, HWFX_BUSES, true)) {
      hwfx_symlink($root, "sys/bus/$sub/devices/$name", hwfx_rel("/sys/bus/$sub/devices", "/$rel"));
    } else {
      hwfx_symlink($root, "sys/class/$sub/$name", hwfx_rel("/sys/class/$sub", "/$rel"));
    }
  }
}

function hwfx_build_dev(array $devs, string $root): void {
  foreach ($devs as $p => $d) {
    if ($d['N'] === null) continue;
    $node = "dev/{$d['N']}";
    if (!is_file("$root/$node")) hwfx_write($root, $node, '');
    foreach ($d['S'] as $s) hwfx_symlink($root, "dev/$s", hwfx_rel(dirname("/dev/$s"), "/$node"));
    // udev's database entry of the node: its links and the ID_ properties (what udevadm info and libudev read)
    $id = array_filter($d['E'], function ($k) { return strpos($k, 'ID_') === 0; }, ARRAY_FILTER_USE_KEY);
    $maj = $d['E']['MAJOR'] ?? ''; $min = $d['E']['MINOR'] ?? '';
    if ((!$id && !$d['S']) || !ctype_digit((string)$maj) || !ctype_digit((string)$min)) continue;
    $db = '';
    foreach ($d['S'] as $s) $db .= "S:$s\n";
    foreach ($id as $k => $v) $db .= "E:$k=$v\n";
    hwfx_write($root, 'run/udev/data/' . (($d['E']['SUBSYSTEM'] ?? '') === 'block' ? 'b' : 'c') . "$maj:$min", $db);
  }
}

/* hwfx_load(host dir, root dir, ['layers' => [...]]): returns the manifest. Layers: "hardware" (sys, dev) and the layer
 * names of the manifest's files that have a "mount" path (e.g. "unraid-state"); default: every layer. */
function hwfx_load(string $host, string $root, array $opt = []): array {
  $m = hwfx_manifest($host);
  if (is_link($root) || (file_exists($root) && !is_dir($root))) throw new RuntimeException("hwfx: $root is not a directory");
  if (!is_dir($root) && !mkdir($root, 0755, true)) throw new RuntimeException("hwfx: cannot create $root");
  $layers = $opt['layers'] ?? null;
  $want = function (string $l) use ($layers) { return $layers === null || in_array($l, $layers, true); };
  if ($want('hardware')) {
    $devs = [];
    foreach (hwfx_files($host, 'umockdev') as $e) $devs = array_replace_recursive($devs, hwfx_parse_umockdev(hwfx_read($host, $e['path'])));
    ksort($devs);   // parents before children
    hwfx_build_sys($devs, $root);
    hwfx_build_dev($devs, $root);
  }
  foreach ($m['files'] as $e) {
    if (!isset($e['mount']) || !$want((string)($e['layer'] ?? 'hardware'))) continue;
    hwfx_write($root, ltrim((string)$e['mount'], '/'), hwfx_read($host, $e['path']));
  }
  return $m;
}
