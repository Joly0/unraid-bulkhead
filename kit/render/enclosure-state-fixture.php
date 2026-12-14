<?php
/* enclosure-state-fixture.php <dir>: Unraid's state files for the drives of render/enclosure-fixture.php (run that first, same
 * dir), from the "unraid-state" layer of the host 16bay-sata-jbod (render/hwfx): every drive of the enclosure is
 * unassigned (devs.ini, dev1..), with the fields and the order Unraid 7.3.4 writes; sdj is in standby, sdo has a CRC error
 * count in its SMART report (attribute 199), sdh has none yet. /var/local/emhttp/smart/<name> is smartctl -A output in the
 * layout Unraid saves. Example data. */
$W = $argv[1] ?? ($ENCLOSURE_FIXTURE ?? '');
if ($W === '') { fwrite(STDERR, "usage: enclosure-state-fixture.php DIR\n"); exit(2); }
require_once __DIR__ . '/hwfx/lib/hwfx.php';
hwfx_load(__DIR__ . '/hwfx/hosts/16bay-sata-jbod', $W, ['layers' => ['unraid-state']]);
