<?php
/* as6706t-fixture.php <dir>: an example Asustor AS6706T (Lockerstor 6 Gen2) running Unraid (example data), for
 * DRIVEMAP_ROOT=<dir>: the host asustor-as6706t of render/hwfx (a copy of the storage-hardware-fixtures repository, see
 * render/hwfx/README.md), every layer. Facts of the type it follows: the board's DMI names and the ASMedia ASM1166 SATA
 * controller [1b21:1166], by which the asustor-platform-driver tells an AS6706T apart; the six bays on ata1..ata6 of the
 * ASM1166 (sdb..sdg, the USB flash drive is sda); two NVMe drives in M.2 slots as the pool cache/cache2. Example values:
 * BIOS version and date, PCI addresses and links, models, serials, sizes, temperatures. Also Unraid's state files
 * (disks.ini with array and pool slots, smart/), so the drawing has states. Writes cmd/lsblk.json too. */
$W = $argv[1] ?? ($AS6706T_FIXTURE ?? '');
if ($W === '') { fwrite(STDERR, "usage: as6706t-fixture.php DIR\n"); exit(2); }
require_once __DIR__ . '/hwfx/lib/hwfx.php';
$asHost = __DIR__ . '/hwfx/hosts/asustor-as6706t';
hwfx_load($asHost, $W);
hwfx_put("$W/cmd/lsblk.json", json_encode(hwfx_json($asHost, 'lsblk'), JSON_UNESCAPED_SLASHES));
