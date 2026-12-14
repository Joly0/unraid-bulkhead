<?php
/* drivemap-fixture.php <dir>: write an example server (example data) that the drive map can read with DRIVEMAP_ROOT=<dir>:
 * the host sata-hba-nvme of render/hwfx (a copy of the storage-hardware-fixtures repository, see render/hwfx/README.md):
 * a tree like /sys, /dev/disk and /var/local/emhttp, and the outputs of lsblk, btrfs and zpool under <dir>/cmd. The shapes
 * are those real servers have: SATA on an AHCI controller, SAS behind an HBA with an encrypted array disk, two NVMe in a
 * btrfs pool called "nvme", an unassigned NVMe whose controller name equals a slot name, a zfs mirror, USB flash.
 * Used by the kit's tests and by a plugin's render test for the Drives tab. <dir> is replaced. */
$W = $argv[1] ?? ($DRIVEMAP_FIXTURE ?? '');
if ($W === '') { fwrite(STDERR, "usage: drivemap-fixture.php DIR\n"); exit(2); }
require_once __DIR__ . '/hwfx/lib/hwfx.php';
exec('rm -rf ' . escapeshellarg($W)); mkdir("$W/cmd", 0755, true);
$dmHost = __DIR__ . '/hwfx/hosts/sata-hba-nvme';
hwfx_load($dmHost, $W);
hwfx_put("$W/cmd/lsblk.json", json_encode(hwfx_json($dmHost, 'lsblk'), JSON_UNESCAPED_SLASHES));
foreach (['btrfs-show' => 'btrfs-show', 'zpool-status-P' => 'zpool-status-P', 'zpool-status-gP' => 'zpool-status-gP'] as $kind => $cmd)
  hwfx_put("$W/cmd/$cmd", hwfx_text($dmHost, $kind));
