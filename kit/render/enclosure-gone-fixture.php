<?php
/* enclosure-gone-fixture.php <dir>: the example server of render/enclosure-fixture.php (run that first, same dir; the state
 * fixture may run before or after) in the state of a TL-D1600S four of whose drives were taken out while the server ran.
 * Example data, after a real case: the kernel saw link errors on four ports, read the identity again, got the enclosure's
 * port bridge ("ASMT109x- Config") instead of the drive, and let go of the drive; the links stayed up, as on the empty ports.
 *  - HDD1, HDD6, HDD9, HDD10: no block device; the port's link is still up at 6.0 Gbps; its error record (ata_device ering)
 *    holds the boot probe ("Unknown") and a BusError 47 h 49 min after boot, then the probes after it
 *  - the empty bays: their ports exist too and show a link at 6.0 Gbps (the port bridge answers), with only the boot probe
 *  - every port of the four controllers: hw_sata_spd_limit "<unknown>" (SControl leaves the speed open)
 *  - /proc/stat btime and /proc/uptime of that boot (booted 2026-11-21 21:39:51 UTC, read 19 days 18 h later)
 * $ENCLOSURE_GONE afterwards: [bay => kernel name the drive had]. */
$W = $argv[1] ?? ($ENCLOSURE_FIXTURE ?? '');
if ($W === '') { fwrite(STDERR, "usage: enclosure-gone-fixture.php DIR\n"); exit(2); }
$encDrop = ['HDD1', 'HDD6', 'HDD9', 'HDD10'];
$encMan = json_decode((string)file_get_contents(__DIR__ . '/hwfx/hosts/16bay-sata-jbod/manifest.json'), true);
$encPut = function (string $f, string $v) { if (!is_dir(dirname($f))) mkdir(dirname($f), 0755, true); file_put_contents($f, $v); };
$encBoot = 4294667.296;                 // jiffies start, in seconds, at HZ=1000
$encDropAt = $encBoot + 172141.670;     // 47 h 49 min 2 s after boot
$encBase = [];                          // controller => ata number of its port 0, from the ports the fixture has
foreach (glob("$W/sys/class/ata_port/ata*") ?: [] as $ap) {
  $real = (string)realpath("$ap/device");
  if (!preg_match('#/(0000:[0-9a-f]{2}:[0-9a-f]{2}\.[0-9a-f])/ata(\d+)$#', $real, $m)) continue;
  $encBase[$m[1]] = (int)$m[2] - (int)trim((string)file_get_contents("$ap/port_no"));
}
$ENCLOSURE_GONE = [];
$encUsed = [];
foreach ($encMan['labels'] as $k => $l) {
  $n = $encBase[$l['controller']] + $l['port'];
  $encUsed[$l['controller']][$l['port']] = true;
  $ering = sprintf("[%.9f]Unknown\n", $encBoot + 1 + $n / 100);
  if (in_array($l['bay'], $encDrop, true)) {
    $ENCLOSURE_GONE[$l['bay']] = $k;
    $blk = (string)realpath("$W/sys/block/$k");
    if ($blk !== '' && strpos($blk, realpath($W)) === 0) exec('rm -rf ' . escapeshellarg($blk));
    @unlink("$W/sys/block/$k");
    $t = $encDropAt + $n / 10;
    $ering = sprintf("[%.9f]Unknown\n[%.9f]BusError\n", $t + 19.1, $t) . $ering;
  }
  $encPut("$W/sys/class/ata_device/dev$n.0/ering", $ering);
}
// the empty bays: a port with a link, the bridge answering, nothing in the error record but the boot probe
foreach ($encBase as $c => $base) {
  $ctlDir = dirname((string)realpath("$W/sys/class/ata_port/ata" . ($base + array_key_first($encUsed[$c])) . '/device'));
  for ($p = 1; $p <= 4; $p++) {
    if (isset($encUsed[$c][$p])) continue;
    $n = $base + $p; $d = "$ctlDir/ata$n";
    $encPut("$d/ata_port/ata$n/port_no", "$p\n");
    $encPut("$d/link$n/ata_link/link$n/sata_spd", "6.0 Gbps\n");
    $encPut("$d/link$n/dev$n.0/ata_device/dev$n.0/ering", sprintf("[%.9f]Unknown\n", $encBoot + 1 + $n / 100));
    @symlink("../../../ata$n", "$d/ata_port/ata$n/device");
    @symlink("../../devices" . substr($d, strlen(realpath("$W/sys/devices"))) . "/ata_port/ata$n", "$W/sys/class/ata_port/ata$n");
    @symlink("../../devices" . substr($d, strlen(realpath("$W/sys/devices"))) . "/link$n/ata_link/link$n", "$W/sys/class/ata_link/link$n");
    @symlink("../../devices" . substr($d, strlen(realpath("$W/sys/devices"))) . "/link$n/dev$n.0/ata_device/dev$n.0", "$W/sys/class/ata_device/dev$n.0");
  }
}
foreach (glob("$W/sys/class/ata_link/link*") ?: [] as $lk) file_put_contents("$lk/hw_sata_spd_limit", "<unknown>\n");
$encPut("$W/proc/stat", "cpu  1 0 1 1 0 0 0 0 0 0\nbtime 1795297191\n");
$encPut("$W/proc/uptime", "1709649.74 25538474.65\n");
