<?php
/* enclosure-fixture.php <dir>: an example server (example data) with a 16-bay SATA JBOD of the QNAP TL-D1600S type, for
 * DRIVEMAP_ROOT=<dir>: the host 16bay-sata-jbod of render/hwfx (a copy of the storage-hardware-fixtures repository,
 * see render/hwfx/README.md). The card is a PCIe switch (1b21:2824) with four AHCI controllers (1b21:1164, subsystem
 * 1baa:c021), as the QXP-1600eS has; twelve drives, the empty bays are HDD3, HDD5, HDD7 and SSD4. Also a lone ASM1164 behind
 * no switch, which is not the enclosure.
 * Writes, besides the sysfs tree and /dev (nodes, by-id and by-path links) of the host: cmd/lsblk.json (the host's
 * lsblk --json --output-all) and cmd/blkid.json: blkid -p per node, with "btrfs" => [num_devices, devid] for the superblock
 * a test can synthesize, and per whole disk "_content" (btrfs | none | cleared) and "_part_start".
 * $ENCLOSURE_DISKS afterwards: [bay, kernel name, controller 1..4, port, model, sectors, content] per drive.
 * $ENCLOSURE_FIXTURE_LINKS (before): [path suffix => [cur speed, cur width, max speed, max width]] overrides PCIe links. */
$W = $argv[1] ?? ($ENCLOSURE_FIXTURE ?? '');
if ($W === '') { fwrite(STDERR, "usage: enclosure-fixture.php DIR\n"); exit(2); }
require_once __DIR__ . '/hwfx/lib/hwfx.php';
$encHost = __DIR__ . '/hwfx/hosts/16bay-sata-jbod';
$encM = hwfx_load($encHost, $W, ['layers' => ['hardware']]);
foreach ($ENCLOSURE_FIXTURE_LINKS ?? [] as $suf => $l)
  foreach (glob("$W/sys/bus/pci/devices/*") ?: [] as $d) {
    $real = realpath($d);
    if ($real === false || substr($real, -strlen($suf)) !== $suf) continue;
    file_put_contents("$real/current_link_speed", "{$l[0]} GT/s PCIe\n"); file_put_contents("$real/current_link_width", "{$l[1]}\n");
    file_put_contents("$real/max_link_speed", "{$l[2]} GT/s PCIe\n"); file_put_contents("$real/max_link_width", "{$l[3]}\n");
  }
$encLsblk = hwfx_json($encHost, 'lsblk');
hwfx_put("$W/cmd/lsblk.json", json_encode($encLsblk, JSON_UNESCAPED_SLASHES));
$encBlkid = hwfx_blkid($encHost);
$encCtl = [];   // controller PCI address -> 1..4, in the order of the switch's downstream ports
foreach ($encM['labels'] as $l) $encCtl[$l['controller']] = 0;
ksort($encCtl); $i = 0; foreach ($encCtl as $a => $_) $encCtl[$a] = ++$i;
$blkid = []; $ENCLOSURE_DISKS = [];
foreach ($encM['labels'] as $k => $l) {
  $model = '';
  foreach ($encLsblk['blockdevices'] as $b) if ($b['kname'] === $k) $model = (string)$b['model'];
  $ENCLOSURE_DISKS[] = [$l['bay'], $k, $encCtl[$l['controller']], $l['port'], $model, (int)trim((string)file_get_contents("$W/sys/block/$k/size")), $l['content']];
  $blkid["/dev/$k"] = ['PTTYPE' => $encBlkid["/dev/$k"]['PTTYPE'] ?? 'dos', '_content' => $l['content'], '_part_start' => 64];
  if (isset($encBlkid["/dev/{$k}1"])) {
    $p = $encBlkid["/dev/{$k}1"];
    $blkid["/dev/{$k}1"] = ($p['TYPE'] ?? '') === 'btrfs' ? ['TYPE' => 'btrfs', 'UUID' => $p['UUID'], 'UUID_SUB' => $p['UUID_SUB'], 'btrfs' => [1, 1]] : [];
  }
}
hwfx_put("$W/cmd/blkid.json", json_encode($blkid, JSON_UNESCAPED_SLASHES));
