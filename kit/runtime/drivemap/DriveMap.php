<?php
/* Drive map: every name a drive goes by on this server, joined into one record per drive.
 *
 * Logs and tools each name a drive their own way: the kernel says sdk, ata7 or 7:0:0:0, btrfs says devid 2 or the
 * device's uuid, zfs a vdev guid, Unraid says disk3 or cache2, a SMART report gives the serial. DriveMap reads what the
 * server already knows, read-only, and answers "which drive is this" for any of those names.
 *
 *   $map = DriveMap::shared();
 *   $map->drives();                 every drive, one record each (see record() for the fields)
 *   $map->lookup('ata7');           the record, or null when the name is unknown or names more than one drive
 *   $map->lookupAll('host0');       every record a name fits
 *   $map->resolve('devid 2 uuid cccc...');   the record with the aliases that matched, and every candidate when ambiguous
 *   $map->byUid('wwn:0x5000c500aaaaaaa1');   the record of a stable id (the key other plugins attach their data to)
 *   $map->btrfs($fsid, 2);          the member with devid 2 of that btrfs filesystem
 *   $map->scan($logLine);           the drive names found in a line of text, with their records
 *   $map->withPlaces($places);      add the bays of DriveEnclosures::place() as names ("HDD3")
 *   DriveMap::label($record);       "disk3 (sda, WDC WD80EFPX, serial ZA1B2C3D)"
 *
 * Every record carries "uid", the drive's own id that does not change when the drive moves to another port, slot or
 * boot: the WWN (NVMe: NGUID or EUI-64), else model and serial, else only the kernel name (then uid_stable is false).
 * "aliases" lists every name with the file or command it came from and what changes it (see aliasList()).
 *
 * Sources: /var/local/emhttp/disks.ini and devs.ini (Unraid's slots), /proc/mdstat (md_unraid's rdevName.N and
 * diskName.N), /sys/block and /dev/disk (kernel names, links, ports), udev's database /run/udev/data (WWN, serial,
 * partition and file system uuids, the btrfs device uuid), lsblk (serial, WWN, model, size), `btrfs filesystem show
 * --mounted` and `zpool status` (pool members). Nothing here opens a drive: sysfs, procfs and udev's database are the
 * kernel's and udev's memory, lsblk answers from udev when it is built with libudev, btrfs is asked about mounted file
 * systems only, and zpool status reads the kernel's pool state. No SMART, hdparm or blkid -p.
 *
 * PHP 7.2 and newer, no extensions beyond the defaults. Set DRIVEMAP_ROOT to read a captured tree instead of /;
 * the commands then read <root>/cmd/<name>. Results are cached for CACHE_SECONDS in /var/run/drivemap, and sooner when
 * disks.ini or devs.ini change. ['trace' => true] records every file read and command run (trace()). */

if (!class_exists('DriveMap')) {

class DriveMap {
  const VERSION = '2026.12.12b';   // names the cache file: changes whenever a record of the same server would come out different
  const CACHE_SECONDS = 30;
  const SKIP = '/^(loop|ram|zram|nbd|sr|fd)\d/';

  private $root;
  private $cacheDir;
  private $drives = null;
  private $index = [];
  private $btrfs = [];
  private $uids = [];
  private $btrfsParts = [];   // member partition => fsid
  private $placed = [];       // the index entries withPlaces() added
  private $places = [];
  private $traceOn = false;
  private $trace = [];
  private static $shared = null;

  public function __construct(array $opt = []) {
    $this->root = rtrim((string)($opt['root'] ?? (getenv('DRIVEMAP_ROOT') ?: '')), '/');
    $this->cacheDir = array_key_exists('cache', $opt) ? $opt['cache'] : ($this->root === '' ? '/var/run/drivemap' : null);
    $this->traceOn = !empty($opt['trace']);
  }

  public static function shared(): self {
    if (self::$shared === null) self::$shared = new self();
    return self::$shared;
  }

  /* Forget what was read, so the next call reads the server again. A long-running process calls this now and then. */
  public function refresh(): void { $this->drives = null; $this->index = []; $this->btrfs = []; $this->uids = []; $this->btrfsParts = []; $this->placed = []; }

  public function drives(): array { $this->load(); return $this->drives; }

  /* Every file read (['read', path]), directory listed or link followed (['stat', path]) and command run (['cmd', name]). */
  public function trace(): array { return $this->trace; }

  /* $prefer, 'kernel', 'unraid' or 'id', settles a name that two kinds of name share; see names(). */
  public function lookup(string $name, string $prefer = ''): ?array {
    $all = $this->lookupAll($name, $prefer);
    return count($all) === 1 ? $all[0] : null;
  }

  public function lookupAll(string $name, string $prefer = ''): array {
    $this->load();
    $hits = $this->index[self::key($name)] ?? [];
    $seen = [];
    foreach ($hits as $h) $seen[$h[0]][] = $h[1];
    if ($prefer !== '' && count($seen) > 1) {
      $pick = array_filter($seen, function ($kinds) use ($prefer) { return in_array($prefer, $kinds, true); });
      if ($pick) $seen = $pick;
    }
    $out = [];
    foreach (array_keys($seen) as $i) $out[] = $this->drives[$i];
    return $out;
  }

  /* Any name, as a person or a log writes it, to its drive:
   *   ['query' => as given, 'name' => the name looked up, 'drive' => record|null, 'uid' => ''|uid,
   *    'matched' => [the record's aliases with that name], 'candidates' => [uid, ...] (more than one: ambiguous)]
   * Besides every alias it takes "devid 2 uuid <uuid>" and "devid 2 of <fsid>" (btrfs), "btrfs:<fsid>:<devid>",
   * a zfs guid in decimal or 0x hex, "ata5.00", "[sdc]", "/dev/disk/by-*\/...", "sd 7:0:2:0". Returns null for an empty
   * query. $prefer as in lookup(). */
  public function resolve(string $query, string $prefer = ''): ?array {
    $q = trim($query);
    if ($q === '') return null;
    $this->load();
    $name = $q;
    if (preg_match('/^\[(\S+)\]$/', $q, $m)) $name = $m[1];
    elseif (preg_match('/^sd (\d+:\d+:\d+:\d+)$/', $q, $m)) $name = $m[1];
    elseif (preg_match('/\bdevid\s+(\d+)\s+(?:of\s+|fsid\s+)([0-9a-f]{8}-[0-9a-f-]{27})/i', $q, $m)) $name = 'btrfs:' . strtolower($m[2]) . ':' . $m[1];
    elseif (preg_match('/\buuid\s+([0-9a-f]{8}-[0-9a-f-]{27})/i', $q, $m)) $name = $m[1];
    elseif (preg_match('/^(?:vdev_guid=|guid\s+)?(0x[0-9a-f]{1,16})$/i', $q, $m)) $name = strtolower($m[1]);
    $all = $this->lookupAll($name, $prefer);
    $k = self::key($name);
    $one = count($all) === 1 ? $all[0] : null;
    $matched = [];
    if ($one !== null) foreach ($one['aliases'] as $a) if (self::key($a['name']) === $k) $matched[] = $a;
    return ['query' => $query, 'name' => $name, 'drive' => $one, 'uid' => $one['uid'] ?? '', 'matched' => $matched,
            'candidates' => array_map(function ($d) { return $d['uid']; }, $all)];
  }

  public function byUid(string $uid): ?array {
    $this->load();
    $i = $this->uids[strtolower($uid)] ?? null;
    return $i === null ? null : $this->drives[$i];
  }

  public function btrfs(string $fsid, int $devid): ?array {
    $this->load();
    $i = $this->btrfs[strtolower($fsid)][$devid] ?? null;
    return $i === null ? null : $this->drives[$i];
  }

  /* Bays from DriveEnclosures::place() ([drive key => place]) become names of their drives: the bay ("HDD3") when the
   * profile knows it, and the place's label. Bays are names of a position, so they follow the slot in the case. The
   * bays of an earlier call are dropped first: a bay names the drive that is in it now. */
  public function withPlaces(array $places): self {
    $this->load();
    foreach ($this->placed as $e) {
      $left = array_values(array_filter($this->index[$e[0]] ?? [], function ($x) use ($e) { return $x !== [$e[1], 'unraid']; }));
      if ($left) $this->index[$e[0]] = $left; else unset($this->index[$e[0]]);
    }
    $this->placed = [];
    foreach ($this->drives as $i => &$d) {
      $d['aliases'] = array_values(array_filter($d['aliases'], function ($a) { return !in_array($a['type'], ['bay', 'bay_label'], true); }));
      $d['bay'] = '';
      $p = $places[$d['key']] ?? null;
      if ($p === null) continue;
      $src = 'enclosure profile ' . ($p['profile'] ?? '?') . (empty($p['confirmed']) ? ' (cabling not confirmed)' : '');
      foreach (array_filter([(string)($p['bay'] ?? ''), (string)($p['label'] ?? '')]) as $n => $name) {
        $d['aliases'][] = ['name' => $name, 'type' => $n === 0 && ($p['bay'] ?? '') !== '' ? 'bay' : 'bay_label', 'source' => $src, 'changes' => 'port'];
        $k = self::key($name);
        if (!in_array([$i, 'unraid'], $this->index[$k] ?? [], true)) { $this->index[$k][] = [$i, 'unraid']; $this->placed[] = [$k, $i]; }
      }
      $d['bay'] = (string)($p['bay'] ?? '');
    }
    unset($d);
    return $this;
  }

  /* The drive names in a line of text. Kernel names, ports, md and mapper devices, serials, WWNs, Unraid's ids and
   * numbered slot names (disk3, cache2) count; bare words such as "parity" or "cache" do not, because they are also
   * ordinary words in log text. A btrfs devid counts when the line names the file system, by "(device sdk1)" or by
   * its fsid, or names the device by its uuid ("devid 2 uuid <uuid>"). Returns [['name' => as written, 'drive' =>
   * record], ...], one entry per drive, in order of appearance. */
  public function scan(string $text): array {
    $this->load();
    $hits = []; $seen = [];
    $add = function (string $name, $d) use (&$hits, &$seen) {
      if ($d === null || isset($seen[$d['key']])) return;
      $seen[$d['key']] = true;
      $hits[] = ['name' => $name, 'drive' => $d];
    };
    $fs = null;
    if (preg_match('/\(device ([a-z0-9]+)\)/', $text, $m)) { $d = $this->lookup($m[1]); $fs = $this->btrfsParts[$m[1]] ?? ($d['btrfs']['fsid'] ?? null); }
    if (preg_match('/\bfsid[ =:]+([0-9a-f]{8}-[0-9a-f-]{27})/i', $text, $m)) $fs = strtolower($m[1]);
    preg_match_all('#[A-Za-z0-9_./:+-]+#', $text, $tok, PREG_OFFSET_CAPTURE);
    $words = $tok[0];
    foreach ($words as $n => $wo) {
      $w = $wo[0];
      if (strtolower($w) === 'devid' && isset($words[$n + 1]) && ctype_digit($words[$n + 1][0])) {
        $id = $words[$n + 1][0];
        $byUuid = (isset($words[$n + 2], $words[$n + 3]) && strtolower($words[$n + 2][0]) === 'uuid') ? $this->lookup($words[$n + 3][0], 'id') : null;
        if ($byUuid !== null) { $add("devid $id", $byUuid); continue; }
        if ($fs !== null) { $add("devid $id", $this->btrfs($fs, (int)$id)); continue; }
      }
      $w = rtrim($w, ':.,;');
      $kind = $w === '' ? '' : $this->scannable($w);
      if ($kind === '') continue;
      $add($w, $this->lookup($w, $kind));
    }
    return $hits;
  }

  /* One line that names a drive the way a person finds it: the Unraid slot first, then the kernel name, model, serial.
   * ['serial' => 'tail'] gives only the serial's last 4 letters and digits ("serial …G2P1"), for text that leaves the
   * server (a notification mail): enough to match the label on the drive, not the whole id. A drive in Unraid's
   * unassigned list (devs.ini, slot devN) says "unassigned" after its slot, since devN is only Unraid's counter. */
  public static function label(array $d, array $opt = []): string {
    $first = $d['slot'] !== '' ? $d['slot'] : $d['device'];
    $serial = ($opt['serial'] ?? 'full') === 'tail' ? self::serialTail((string)$d['serial']) : (string)$d['serial'];
    $more = array_values(array_filter([($d['slot_type'] ?? '') === 'Unassigned' ? 'unassigned' : '', $d['slot'] !== '' ? $d['device'] : '', $d['model'], $serial !== '' ? "serial $serial" : '']));
    return $more ? "$first (" . implode(', ', $more) . ')' : $first;
  }

  /* The last 4 letters and digits of a serial behind an ellipsis, "…G2P1"; empty for a serial of fewer than 8, where 4
   * would be half of it. */
  public static function serialTail(string $serial): string {
    $s = preg_replace('/[^A-Za-z0-9]/', '', $serial) ?? '';
    return strlen($s) < 8 ? '' : "\u{2026}" . substr($s, -4);
  }

  /* ---- reading ---- */

  private function load(): void {
    if ($this->drives !== null) return;
    $cached = $this->readCache();
    if ($cached === null) {
      $stamp = $this->stamp();   // before the reading: what changes while the map is read makes this cache stale, not current
      $cached = $this->build();
      $this->writeCache($cached, $stamp);
    }
    $this->drives = $cached['drives']; $this->index = $cached['index']; $this->btrfs = $cached['btrfs']; $this->uids = $cached['uids'];
    $this->btrfsParts = $cached['btrfs_parts'] ?? []; $this->placed = [];
  }

  private function build(): array {
    $drives = [];
    $byDev = [];
    $lsblk = $this->lsblk();
    foreach ($this->blockDevices() as $kname) {
      $d = self::record();
      $d['device'] = $kname;
      $this->fromSysfs($d, $kname);
      $this->fromUdev($d, $kname);
      if (isset($lsblk[$kname])) $this->fromLsblk($d, $lsblk[$kname]);
      $byDev[$kname] = count($drives);
      $drives[] = $d;
    }
    $this->fromDiskLinks($drives, $byDev);
    $this->fromUnraid($drives, $byDev);
    $this->fromMdstat($drives, $byDev);
    $this->fromDeviceMapper($drives, $byDev);
    $parts = [];
    $btrfs = $this->fromBtrfs($drives, $byDev, $parts);
    $this->fromZfs($drives, $byDev);
    foreach ($drives as &$d) $d['key'] = $d['unraid_id'] !== '' ? $d['unraid_id'] : ($d['serial'] !== '' ? $d['serial'] : $d['device']);
    unset($d);
    // Clones and some USB bridges report one id for two drives: those drives are keyed by their kernel name. A kernel name
    // can in turn be another drive's serial; that drive then takes its own kernel name too, until no key is shared
    // (kernel names are unique, so each round leaves one drive fewer to move).
    for ($round = 0; $round <= count($drives); $round++) {
      $shared = array_count_values(array_map('strval', array_column($drives, 'key')));
      $moved = false;
      foreach ($drives as &$d) if ($shared[(string)$d['key']] > 1 && $d['key'] !== $d['device']) { $d['key'] = $d['device']; $moved = true; }
      unset($d);
      if (!$moved) break;
    }
    $before = self::uids($drives);
    $index = []; $uids = [];
    foreach ($drives as $i => &$d) {
      $d['aliases'] = self::aliasList($d);
      $uids[strtolower($d['uid'])] = $i;
      if (isset($before[$i])) {   // what a plugin stored under the earlier id is still this drive's
        $uids[strtolower($before[$i])] = $i;
        $d['aliases'][] = ['name' => $before[$i], 'type' => 'uid_before', 'source' => 'DriveMap: the uid of earlier versions', 'changes' => strpos($before[$i], 'dev:') === 0 ? 'boot' : 'drive', 'own' => true];   // a kernel name can change at boot
        $index[self::key($before[$i])][] = [$i, 'id'];
      }
      foreach (self::names($d) as $nk) {
        $k = self::key($nk[0]);
        if ($k !== '' && !in_array([$i, $nk[1]], $index[$k] ?? [], true)) $index[$k][] = [$i, $nk[1]];
      }
    }
    unset($d);
    foreach ($btrfs as $fsid => $ids) foreach ($ids as $devid => $i) {   // a drive in more than one btrfs: the record holds one, each is a name
      if (($drives[$i]['btrfs']['fsid'] ?? '') === (string)$fsid) continue;
      $name = "btrfs:$fsid:$devid";
      $drives[$i]['aliases'][] = ['name' => $name, 'type' => 'btrfs_devid', 'source' => 'btrfs filesystem show --mounted --raw', 'changes' => 'format', 'own' => true];
      if (!in_array([$i, 'id'], $index[self::key($name)] ?? [], true)) $index[self::key($name)][] = [$i, 'id'];
    }
    return ['version' => self::VERSION, 'built' => time(), 'drives' => $drives, 'index' => $index, 'btrfs' => $btrfs, 'uids' => $uids, 'btrfs_parts' => $parts];
  }

  /* The fields of a drive record. Empty string or empty list when unknown. */
  public static function record(): array {
    return [
      'key' => '',            // id of the record within one server: Unraid's id, else the serial, else the kernel name (also when two drives share the id)
      'uid' => '',            // the drive's own id, the same on every port, slot and boot: wwn:0x..., nguid:..., eui:..., ms:MODEL_SERIAL, else dev:sdX
      'uid_stable' => false,  // false when uid is only the kernel name (no WWN, no serial, or one shared by two drives)
      'slot' => '',           // Unraid slot: parity, parity2, disk1, cache, cache2, flash, or devN for unassigned
      'slot_type' => '',      // Parity, Data, Cache, Flash, Unassigned
      'pool' => '',           // array, the pool's name, or flash
      'unraid_id' => '',      // Unraid's identification, model_serial, as on the Main page
      'md_slot' => null,      // the slot number in md_unraid (/proc/mdstat rdevName.N): 0 parity, 1.. data, 29 parity2
      'device' => '',         // kernel name: sda, nvme0n1
      'dev_t' => '',          // major:minor, the name of its entry in udev's database (/run/udev/data/b8:16)
      'partitions' => [],     // sda1
      'parts' => [],          // per partition: name, dev_t, fs, fs_uuid, fs_uuid_sub (btrfs device uuid), part_uuid, label
      'pt_uuid' => '',        // the partition table's uuid (GPT disk GUID or the MBR id)
      'md' => [],             // Unraid's md device for an array slot: md1p1, and md1 as older releases name it
      'mapper' => [],         // encrypted: /dev/mapper/md1p1 and dm-3
      'transport' => '',      // sata, sas, nvme, usb, scsi, virtio
      'ata' => '',            // ata5
      'hctl' => '',           // 5:0:0:0
      'scsi_host' => '',      // host5
      'sas_port' => '',       // port-0:3
      'nvme' => '',           // nvme0, the controller
      'nvme_ids' => [],       // the namespace's wwid, nguid and eui from sysfs, where the drive reports them
      'usb' => '',            // 2-2, the USB port path
      'pci' => '',            // 0000:00:17.0, the controller's PCI address
      'pci_path' => [],       // every PCI address from the root port down to the controller (bridges, switch ports)
      'port_no' => null,      // the drive's port on its SATA/AHCI controller, counted from 1 (ata port_no)
      'model' => '', 'serial' => '', 'wwn' => '', 'size' => 0, 'rotational' => null,
      'by_id' => [], 'by_path' => [], // the drive's own links in /dev/disk
      'part_links' => [],     // the links of its partitions: ata-..._SERIAL-part1, by-uuid and by-partuuid ids
      'fs' => '', 'fs_uuid' => '', 'fs_label' => '',   // fs: Unraid's file system of the slot, else what lsblk sees
      'encrypted' => false,
      'btrfs' => null,        // ['fsid' => ..., 'devid' => 2, 'label' => ..., 'dev_uuid' => ...]; partitions in two btrfs: the one listed last
      'zfs' => null,          // ['pool' => ..., 'guid' => decimal, 'guid_hex' => 0x...]
      'bay' => '',            // set by withPlaces()
      'sources' => [],        // where model, serial and wwn came from: field => source
      'aliases' => [],        // every name: [['name', 'type', 'source', 'changes'], ...], see aliasList()
    ];
  }

  /* Every name a record answers to, with its kind: kernel (the kernel's names and ports), unraid (slot and Unraid's
   * id) or id (serial, WWN, links, uuids). A name can mean two drives only across kinds: on a server with a pool
   * called "nvme", nvme3 is the slot of one drive and the NVMe controller of another. */
  private static function names(array $d): array {
    $n = [];
    $put = function ($kind, $names) use (&$n) { foreach ((array)$names as $x) if ($x !== '' && $x !== null) $n[] = [$x, $kind]; };
    $put('kernel', array_merge([$d['device'], $d['ata'], $d['hctl'], $d['scsi_host'], $d['sas_port'], $d['nvme'], $d['usb']], $d['partitions'], $d['md'], $d['mapper']));
    if ($d['sas_port'] !== '') $put('kernel', 'end_device-' . substr($d['sas_port'], 5));
    $put('unraid', [$d['slot'], $d['unraid_id']]);
    $put('id', array_merge([$d['serial'], $d['wwn'], $d['fs_uuid'], $d['pt_uuid'], $d['uid']], $d['by_id'], $d['by_path'], $d['part_links'], array_values($d['nvme_ids'])));
    if (preg_match('/^0x(.+)$/', $d['wwn'], $m)) $put('id', $m[1]);
    foreach ($d['parts'] as $p) $put('id', [$p['fs_uuid'], $p['fs_uuid_sub'], $p['part_uuid']]);
    if ($d['zfs']) $put('id', [$d['zfs']['guid'], $d['zfs']['guid_hex']]);
    if ($d['btrfs']) $put('id', "btrfs:{$d['btrfs']['fsid']}:{$d['btrfs']['devid']}");
    return $n;
  }

  /* Every name of a record with where it came from and what changes it:
   *   changes: boot   the kernel numbers it as it finds devices (sdk, ata7, host5, nvme0, dm-3, 7:0:2:0)
   *            port   it names the place the drive is plugged into (by-path, PCI address, USB port, bay)
   *            config it names Unraid's slot or md device, which follows a new assignment
   *            format it is written when the drive is partitioned or formatted (uuids, btrfs devid, zfs guid)
   *            drive  the drive's own (WWN, serial, model_serial, by-id): the same wherever it is plugged in
   * own: false for a name the drive shares with others (its controller's PCI address); resolve() does not take those. */
  public static function aliasList(array $d): array {
    $out = [];
    $add = function ($names, string $type, string $source, string $changes, bool $own = true) use (&$out) {
      foreach ((array)$names as $n) if ($n !== '' && $n !== null) $out[] = ['name' => (string)$n, 'type' => $type, 'source' => $source, 'changes' => $changes, 'own' => $own];
    };
    $udev = $d['dev_t'] !== '' ? "/run/udev/data/b{$d['dev_t']}" : 'udev';
    $add($d['uid'], 'uid', 'DriveMap: ' . ($d['sources']['uid'] ?? ''), $d['uid_stable'] ? 'drive' : 'boot');
    $ini = $d['slot_type'] === 'Unassigned' ? 'devs.ini' : 'disks.ini';
    $add($d['slot'], 'slot', "/var/local/emhttp/$ini [{$d['slot']}] name", 'config');
    $add($d['unraid_id'], 'unraid_id', "/var/local/emhttp/$ini [{$d['slot']}] id", 'drive');
    $add($d['md'], 'md', $d['sources']['md'] ?? '/var/local/emhttp/disks.ini deviceSb', 'config');
    $add($d['device'], 'kernel', '/sys/block', 'boot');
    $add($d['partitions'], 'partition', "/sys/block/{$d['device']}/<partition>", 'boot');
    $add($d['mapper'], 'mapper', '/sys/block/dm-N/dm/name, slaves', 'boot');
    $add($d['ata'], 'ata_port', "/sys/block/{$d['device']} -> .../ataN/", 'boot');
    $add($d['hctl'], 'scsi_hctl', "/sys/block/{$d['device']} -> .../H:C:T:L/", 'boot');
    $add($d['scsi_host'], 'scsi_host', "/sys/block/{$d['device']} -> .../hostN/", 'boot');
    $add($d['sas_port'], 'sas_port', "/sys/block/{$d['device']} -> .../port-H:N/", 'boot');
    if ($d['sas_port'] !== '') $add('end_device-' . substr($d['sas_port'], 5), 'sas_end_device', "/sys/block/{$d['device']} -> .../end_device-H:N/", 'boot');
    $add($d['nvme'], 'nvme_controller', "/sys/block/{$d['device']} -> .../nvme/nvmeN/", 'boot');
    $add($d['usb'], 'usb_port', "/sys/block/{$d['device']} -> .../usbN/<port>/", 'port');
    $add($d['pci'], 'pci', "/sys/block/{$d['device']} -> .../<PCI address>/", 'port', false);   // the controller's: shared by its drives
    $add($d['wwn'], 'wwn', $d['sources']['wwn'] ?? '', 'drive');
    $add($d['serial'], 'serial', $d['sources']['serial'] ?? '', 'drive');
    foreach ($d['nvme_ids'] as $k => $v) $add($v, "nvme_$k", "/sys/block/{$d['device']}/$k", 'drive');
    $add($d['by_id'], 'by_id', '/dev/disk/by-id', 'drive');
    $add($d['by_path'], 'by_path', '/dev/disk/by-path', 'port');
    $add($d['pt_uuid'], 'pt_uuid', "$udev ID_PART_TABLE_UUID", 'format');
    foreach ($d['parts'] as $p) {
      $pu = $p['dev_t'] !== '' ? "/run/udev/data/b{$p['dev_t']}" : $udev;
      $add($p['fs_uuid'], 'fs_uuid', ($p['src'] ?? $pu) . " ID_FS_UUID ({$p['name']}, " . ($p['fs'] !== '' ? $p['fs'] : 'fs') . ')', 'format');
      $add($p['fs_uuid_sub'], 'btrfs_dev_uuid', "$pu ID_FS_UUID_SUB ({$p['name']})", 'format');
      $add($p['part_uuid'], 'part_uuid', "$pu ID_PART_ENTRY_UUID ({$p['name']})", 'format');
    }
    $add($d['part_links'], 'part_link', '/dev/disk/by-{id,uuid,partuuid}', 'format');
    if ($d['btrfs']) $add("btrfs:{$d['btrfs']['fsid']}:{$d['btrfs']['devid']}", 'btrfs_devid', 'btrfs filesystem show --mounted --raw', 'format');
    if ($d['zfs']) { $add($d['zfs']['guid'], 'zfs_vdev_guid', "zpool status -gP (pool {$d['zfs']['pool']})", 'format'); $add($d['zfs']['guid_hex'], 'zfs_vdev_guid_hex', 'the same guid in hex, as zed and zpool events print it', 'format'); }
    return $out;
  }

  /* The drive's own id. A WWN (NAA, 16 or 32 hex digits) is written into the drive and is the same behind every
   * controller; an NVMe namespace has NGUID or EUI-64 instead. Without one: model and serial, the model as udev or lsblk
   * report it in full (sysfs's SCSI model is cut to 16 characters). An id that is all zeros, or that two drives of this
   * server share (cheap USB bridges and clones report one for all), is not used. An NVMe drive reports its EUI-64 in
   * two places (sysfs and, as eui.<id>, the WWN): that is one id of one drive. Earlier versions counted it twice and
   * passed it over; the id such a drive had then is returned ([drive index => id]) and still answers. */
  private static function uids(array &$drives): array {
    $cand = [];
    foreach ($drives as $i => $d) {
      $c = [];
      foreach (['nguid', 'eui'] as $k) {
        $v = strtolower(preg_replace('/[^0-9a-f]/i', '', $d['nvme_ids'][$k] ?? '') ?? '');
        if ($v !== '' && trim($v, '0') !== '') $c[] = ["$k:$v", "/sys/block/{$d['device']}/$k"];
      }
      $w = strtolower($d['wwn']);
      if (preg_match('/^eui\.([0-9a-f]+)$/', $w, $m) && trim($m[1], '0') !== '') $c[] = ["eui:{$m[1]}", 'wwn ' . ($d['sources']['wwn'] ?? '')];
      elseif (preg_match('/^(?:0x)?([0-9a-f]{16}|[0-9a-f]{32})$/', $w, $m) && trim($m[1], '0') !== '') $c[] = ["wwn:0x{$m[1]}", 'wwn ' . ($d['sources']['wwn'] ?? '')];
      if ($d['serial'] !== '' && $d['model'] !== '')
        $c[] = ['ms:' . preg_replace('/\s+/', '_', trim($d['model'])) . '_' . preg_replace('/\s+/', '_', trim($d['serial'])), 'model ' . ($d['sources']['model'] ?? '') . ' + serial ' . ($d['sources']['serial'] ?? '')];
      $cand[$i] = $c;
    }
    $count = []; $listed = [];
    foreach ($cand as $c) {
      foreach ($c as $x) $listed[strtolower($x[0])] = ($listed[strtolower($x[0])] ?? 0) + 1;
      foreach (array_unique(array_map(function ($x) { return strtolower($x[0]); }, $c)) as $k) $count[$k] = ($count[$k] ?? 0) + 1;
    }
    $before = [];
    foreach ($drives as $i => &$d) {
      $d['uid'] = 'dev:' . $d['device']; $d['uid_stable'] = false; $d['sources']['uid'] = 'kernel name (no unique WWN or serial)';
      foreach ($cand[$i] as $x) {
        if ($count[strtolower($x[0])] !== 1) continue;
        $d['uid'] = $x[0]; $d['uid_stable'] = true; $d['sources']['uid'] = $x[1];
        break;
      }
      $was = 'dev:' . $d['device'];   // the earlier choice: the first id listed once over all drives, else the kernel name
      foreach ($cand[$i] as $x) if ($listed[strtolower($x[0])] === 1) { $was = $x[0]; break; }
      if (strtolower($was) !== strtolower($d['uid'])) $before[$i] = $was;
    }
    unset($d);
    return $before;
  }

  /* How names compare: no /dev/ or /dev/disk/by-*\/ in front, no case. */
  public static function key(string $name): string {
    $n = strtolower(trim($name));
    $n = preg_replace('#^/dev/(disk/by-[a-z]+/|mapper/(?=.))?#', '', $n) ?? $n;
    $n = preg_replace('/^(ata\d+)\.\d+$/', '$1', $n) ?? $n;            // ata5.00, the device on port ata5
    $n = preg_replace('/^(nvme\d+)c\d+(n\d+(p\d+)?)$/', '$1$2', $n) ?? $n;  // nvme0c0n1, a path of nvme0n1
    return $n;
  }

  /* Whether scan() looks a token up, and as which kind of name: a kernel name in log text means the kernel's device
   * even where a slot has the same name. Plain words are never looked up. */
  private function scannable(string $w): string {
    if (preg_match('#^(/dev/\S+|sd[a-z]{1,3}\d*|nvme\d+(n\d+(p\d+)?)?|nvme\d+c\d+n\d+(p\d+)?|md\d+(p\d+)?|dm-\d+|ata\d+(\.\d+)?|\d+:\d+:\d+:\d+|host\d+|port-\d+:\d+|end_device-\d+:\d+)$#', $w)) return 'kernel';
    if (preg_match('/^[a-z]+\d+$/', $w)) return 'unraid';                                 // numbered slots: disk3, cache2, parity2
    if (strlen($w) >= 8 && preg_match('/\d/', $w) && preg_match('/^[A-Za-z0-9_.:-]+$/', $w)) return 'id'; // serials, WWNs, ids, uuids
    return '';
  }

  private function path(string $p): string { return $this->root . $p; }

  private function note(string $op, string $p): void { if ($this->traceOn) $this->trace[] = [$op, $p]; }

  /* A file's content, at most $max bytes; every read goes through here (trace). */
  private function raw(string $p, int $max = -1) {
    $this->note('read', $p);
    return $max < 0 ? @file_get_contents($this->path($p)) : @file_get_contents($this->path($p), false, null, 0, $max);
  }

  private function read(string $p): string {
    $v = $this->raw($p);
    return $v === false ? '' : trim($v);
  }

  private function ls(string $p): array { $this->note('stat', $p); return @scandir($this->path($p)) ?: []; }

  private function ini(string $p): array {
    $v = $this->raw($p);
    return $v === false ? [] : (@parse_ini_string($v, true, INI_SCANNER_RAW) ?: []);
  }

  /* A command's output, or in a captured tree the file <root>/cmd/<name>. */
  private function command(string $name, array $argv): string {
    $this->note('cmd', $name);
    if ($this->root !== '') return (string)@file_get_contents("{$this->root}/cmd/$name");
    $p = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($p)) return '';
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($p);
    return (string)$out;
  }

  private function blockDevices(): array {
    $out = [];
    foreach ($this->ls('/sys/block') as $n) {
      if ($n[0] === '.' || preg_match(self::SKIP, $n) || preg_match('/^(md|dm-)/', $n)) continue;   // md and dm sit on drives; they are names of one, not drives
      $out[] = $n;
    }
    return $out;
  }

  /* Where the kernel hangs the device: ata port, SCSI address, SAS port, NVMe controller, USB port, PCI address. */
  private function fromSysfs(array &$d, string $kname): void {
    $this->note('stat', "/sys/block/$kname");
    $real = @realpath($this->path("/sys/block/$kname"));
    $p = $real === false ? '' : substr($real, strlen($this->root));
    if (preg_match('#/(ata\d+)/#', $p, $m)) $d['ata'] = $m[1];
    if (preg_match('#/(host\d+)/#', $p, $m)) $d['scsi_host'] = $m[1];
    if (preg_match('#/(\d+:\d+:\d+:\d+)/block/#', $p, $m)) $d['hctl'] = $m[1];
    if (preg_match('#/(port-\d+:\d+)/#', $p, $m)) $d['sas_port'] = $m[1];
    if (preg_match('#/nvme/(nvme\d+)/#', $p, $m)) $d['nvme'] = $m[1];
    if (preg_match('#/usb\d+/(?:[\d.-]+/)*?(\d+-[\d.]+)/\d+-[\d.]+:\d#', $p, $m)) $d['usb'] = $m[1];
    if (preg_match_all('#/([0-9a-f]{4}:[0-9a-f]{2}:[0-9a-f]{2}\.[0-9a-f])(?=/)#', $p, $m)) { $d['pci'] = end($m[1]); $d['pci_path'] = $m[1]; }
    if ($d['ata'] !== '') { $n = $this->read("/sys/class/ata_port/{$d['ata']}/port_no"); if (ctype_digit($n)) $d['port_no'] = (int)$n; }
    $d['transport'] = $d['nvme'] !== '' ? 'nvme' : ($d['usb'] !== '' ? 'usb' : ($d['ata'] !== '' ? 'sata' : ($d['sas_port'] !== '' ? 'sas' : (strpos($p, '/virtio') !== false ? 'virtio' : ($d['hctl'] !== '' ? 'scsi' : '')))));
    $d['model'] = $this->read("/sys/block/$kname/device/model");
    if ($d['model'] !== '') $d['sources']['model'] = "/sys/block/$kname/device/model";
    $d['serial'] = $this->serial($kname, $d['sources']);
    $d['size'] = (int)$this->read("/sys/block/$kname/size") * 512;
    $d['dev_t'] = $this->read("/sys/block/$kname/dev");
    $rot = $this->read("/sys/block/$kname/queue/rotational");
    $d['rotational'] = $rot === '' ? null : $rot === '1';
    if ($d['nvme'] !== '') foreach (['wwid', 'nguid', 'eui'] as $k) { $v = $this->read("/sys/block/$kname/$k"); if ($v !== '') $d['nvme_ids'][$k] = $v; }
    foreach ($this->ls("/sys/block/$kname") as $c) {
      if (strpos($c, $kname) === 0 && $c !== $kname) {
        $d['partitions'][] = $c;
        foreach ($this->ls("/sys/block/$kname/$c/holders") as $h) if (strpos($h, 'dm-') === 0) $d['mapper'][] = $h;
      }
    }
    foreach ($this->ls("/sys/block/$kname/holders") as $h) if (strpos($h, 'dm-') === 0) $d['mapper'][] = $h;
  }

  /* The drive's serial from sysfs: NVMe has device/serial; SATA and SAS drives have none, the kernel gives the serial in
   * SCSI VPD page 0x80 (device/vpd_pg80: page code 0x80, a 2-byte length, the serial padded with blanks); else udev's
   * database (/run/udev/data/b<maj>:<min>: ID_SCSI_SERIAL for SAS, ID_SERIAL_SHORT). lsblk, read after this, wins. */
  private function serial(string $kname, array &$src): string {
    $s = $this->read("/sys/block/$kname/device/serial");
    if ($s !== '') { $src['serial'] = "/sys/block/$kname/device/serial"; return $s; }
    $v = $this->raw("/sys/block/$kname/device/vpd_pg80", 512);
    if (is_string($v) && strlen($v) > 4 && ord($v[1]) === 0x80) {
      $s = trim(substr($v, 4, unpack('n', substr($v, 2, 2))[1]), " \0\t\r\n");
      if ($s !== '' && preg_match('/^[\x21-\x7e]+$/', $s)) { $src['serial'] = "/sys/block/$kname/device/vpd_pg80"; return $s; }
    }
    $dev = $this->read("/sys/block/$kname/dev");
    if (!preg_match('/^\d+:\d+$/', $dev)) return '';
    $e = $this->udev($dev);
    foreach (['ID_SCSI_SERIAL', 'ID_SERIAL_SHORT'] as $k) if (($e[$k] ?? '') !== '') { $src['serial'] = "/run/udev/data/b$dev $k"; return $e[$k]; }
    return '';
  }

  /* udev's database entry of a block device: its E: properties. */
  private function udev(string $devt): array {
    $e = [];
    if (!preg_match('/^\d+:\d+$/', $devt)) return $e;
    $v = $this->raw("/run/udev/data/b$devt");
    foreach (explode("\n", (string)$v) as $l) if (preg_match('/^E:([A-Z0-9_]+)=(.*)$/', $l, $m)) $e[$m[1]] = trim($m[2]);
    return $e;
  }

  /* What udev stored when the device appeared (its blkid builtin probed it then, so reading this opens no drive):
   * WWN, the full model, and per partition the file system uuid, btrfs device uuid (UUID_SUB) and partition uuid. */
  private function fromUdev(array &$d, string $kname): void {
    $e = $this->udev($d['dev_t']);
    $f = "/run/udev/data/b{$d['dev_t']}";
    if (($e['ID_WWN'] ?? '') !== '' && $d['wwn'] === '') { $d['wwn'] = $e['ID_WWN']; $d['sources']['wwn'] = "$f ID_WWN"; }
    // sysfs's SCSI model is the 16-character INQUIRY field ("TOSHIBA MG10ACA2"); udev keeps the whole ATA model, with
    // blanks as underscores (ID_MODEL) or \x20 (ID_MODEL_ENC). Taken only when sysfs's is a cut-off start of it.
    $full = isset($e['ID_MODEL_ENC']) ? trim(preg_replace_callback('/\\\\x([0-9a-f]{2})/i', function ($m) { return chr(hexdec($m[1])); }, $e['ID_MODEL_ENC'])) : str_replace('_', ' ', (string)($e['ID_MODEL'] ?? ''));
    if ($full !== '' && strlen($full) > strlen($d['model']) && ($d['model'] === '' || strpos($full, rtrim($d['model'])) === 0)) { $d['model'] = $full; $d['sources']['model'] = "$f " . (isset($e['ID_MODEL_ENC']) ? 'ID_MODEL_ENC' : 'ID_MODEL'); }
    $d['pt_uuid'] = (string)($e['ID_PART_TABLE_UUID'] ?? '');
    foreach ($d['partitions'] as $part) {
      $pt = $this->read("/sys/block/$kname/$part/dev");
      $pe = $this->udev($pt);
      $d['parts'][] = ['name' => $part, 'dev_t' => $pt, 'fs' => (string)($pe['ID_FS_TYPE'] ?? ''), 'fs_uuid' => (string)($pe['ID_FS_UUID'] ?? ''),
                       'fs_uuid_sub' => (string)($pe['ID_FS_UUID_SUB'] ?? ''), 'part_uuid' => (string)($pe['ID_PART_ENTRY_UUID'] ?? ''), 'label' => (string)($pe['ID_FS_LABEL'] ?? '')];
    }
  }

  private function lsblk(): array {
    $j = json_decode($this->command('lsblk.json', ['lsblk', '-J', '-b', '-o', 'NAME,KNAME,TYPE,SIZE,MODEL,SERIAL,WWN,TRAN,HCTL,FSTYPE,UUID,LABEL,PKNAME']), true);
    $out = [];
    foreach ($j['blockdevices'] ?? [] as $b) $out[$b['kname'] ?? $b['name']] = $b;
    return $out;
  }

  private function fromLsblk(array &$d, array $b): void {
    foreach (['model' => 'model', 'serial' => 'serial', 'wwn' => 'wwn'] as $f => $k) {
      $v = trim((string)($b[$k] ?? ''));
      if ($v !== '') { $d[$f] = $v; $d['sources'][$f] = 'lsblk ' . strtoupper($k); }
    }
    if (!empty($b['size'])) $d['size'] = (int)$b['size'];
    $tran = (string)($b['tran'] ?? '');
    if ($tran !== '' && $d['transport'] === '') $d['transport'] = $tran;
    if ($d['hctl'] === '' && !empty($b['hctl'])) $d['hctl'] = $b['hctl'];
    // the file system: on the disk itself, else on its first partition that has one
    foreach (array_merge([$b], $b['children'] ?? []) as $c) {
      if (empty($c['fstype'])) continue;
      $d['fs'] = $c['fstype']; $d['fs_uuid'] = (string)($c['uuid'] ?? ''); $d['fs_label'] = (string)($c['label'] ?? '');
      if ($c['fstype'] === 'crypto_LUKS') $d['encrypted'] = true;
      break;
    }
    // per partition, where udev's database had nothing (a tree without it)
    foreach ($b['children'] ?? [] as $c) {
      foreach ($d['parts'] as &$p) {
        if ($p['name'] !== ($c['kname'] ?? $c['name'] ?? '')) continue;
        if ($p['fs'] === '' && !empty($c['fstype'])) $p['fs'] = (string)$c['fstype'];
        if ($p['fs_uuid'] === '' && !empty($c['uuid'])) { $p['fs_uuid'] = (string)$c['uuid']; $p['src'] = 'lsblk UUID'; }
      }
      unset($p);
    }
  }

  /* /dev/disk/by-id, by-path, by-uuid and by-partuuid: the links name the disk or one of its partitions. by-label is
   * left out: labels are not unique (every btrfs pool member and the flash drive can share one). */
  private function fromDiskLinks(array &$drives, array $byDev): void {
    foreach (['by-id' => 'by_id', 'by-path' => 'by_path', 'by-uuid' => '', 'by-partuuid' => ''] as $dir => $field) {
      foreach ($this->ls("/dev/disk/$dir") as $l) {
        if ($l[0] === '.') continue;
        $t = @readlink($this->path("/dev/disk/$dir/$l"));
        if ($t === false) continue;
        $dev = basename($t);
        $disk = $this->owner($dev, $byDev);
        if ($disk === null) continue;
        $f = ($dev === $disk && $field !== '') ? $field : 'part_links';   // a partition's link names the drive too
        if (!in_array($l, $drives[$byDev[$disk]][$f], true)) $drives[$byDev[$disk]][$f][] = $l;
      }
    }
  }

  /* The disk a kernel name belongs to: sda1 -> sda, nvme0n1p1 -> nvme0n1. */
  private function owner(string $dev, array $byDev): ?string {
    if (isset($byDev[$dev])) return $dev;
    if (preg_match('/^(nvme\d+n\d+|mmcblk\d+)p\d+$/', $dev, $m) && isset($byDev[$m[1]])) return $m[1];
    if (preg_match('/^(sd[a-z]+|vd[a-z]+|xvd[a-z]+|hd[a-z]+)\d+$/', $dev, $m) && isset($byDev[$m[1]])) return $m[1];
    return null;
  }

  /* Unraid's slots: disks.ini for the array, pools and flash; devs.ini for the unassigned. The pool of a slot is its name
   * without the trailing number or ~subpool, as webgui's pool_name() has it. */
  private function fromUnraid(array &$drives, array $byDev): void {
    foreach ($this->ini('/var/local/emhttp/disks.ini') as $slot => $s) {
      $dev = (string)($s['device'] ?? '');
      if ($dev === '' || !isset($byDev[$dev])) continue;
      $d = &$drives[$byDev[$dev]];
      $type = (string)($s['type'] ?? '');
      $d['slot'] = (string)($s['name'] ?? $slot);
      $d['slot_type'] = $type;
      $d['unraid_id'] = (string)($s['id'] ?? '');
      $d['pool'] = ($type === 'Parity' || $type === 'Data') ? 'array' : ($type === 'Flash' ? 'flash' : (preg_replace('/(\d+$|~.*$)/', '', $d['slot']) ?? $d['slot']));
      $sb = (string)($s['deviceSb'] ?? '');
      if (preg_match('/^md(\d+)p\d+$/', $sb, $m)) { $d['md'][] = $sb; $d['md'][] = "md{$m[1]}"; }
      elseif ($type === 'Data' && preg_match('/^disk(\d+)$/', $d['slot'], $m)) $d['md'][] = "md{$m[1]}";
      if ((int)($s['luksState'] ?? 0) > 0) { $d['encrypted'] = true; if ($sb !== '') $d['mapper'][] = "/dev/mapper/$sb"; }
      if (($s['fsType'] ?? '') !== '' && $s['fsType'] !== 'auto') $d['fs'] = (string)$s['fsType'];
      elseif ($d['fs'] === 'crypto_LUKS') $d['fs'] = '';
      unset($d);
    }
    foreach ($this->ini('/var/local/emhttp/devs.ini') as $slot => $s) {
      $dev = (string)($s['device'] ?? '');
      if ($dev === '' || !isset($byDev[$dev]) || $drives[$byDev[$dev]]['slot'] !== '') continue;
      $drives[$byDev[$dev]]['slot'] = (string)($s['name'] ?? $slot);
      $drives[$byDev[$dev]]['slot_type'] = 'Unassigned';
      $drives[$byDev[$dev]]['unraid_id'] = (string)($s['id'] ?? '');
    }
  }

  /* md_unraid's own view of the array (/proc/mdstat, world-readable, from memory): rdevName.N is the drive in slot N,
   * diskName.N its md device (data slots only). It names the slot number and confirms the md device. */
  private function fromMdstat(array &$drives, array $byDev): void {
    $v = $this->raw('/proc/mdstat');
    if ($v === false || $v === '') return;
    $rdev = []; $disk = [];
    foreach (explode("\n", $v) as $l) {
      if (preg_match('/^rdevName\.(\d+)=(\S+)$/', trim($l), $m)) $rdev[(int)$m[1]] = $m[2];
      if (preg_match('/^diskName\.(\d+)=(\S+)$/', trim($l), $m)) $disk[(int)$m[1]] = $m[2];
    }
    foreach ($rdev as $n => $dev) {
      if (!isset($byDev[$dev])) continue;
      $d = &$drives[$byDev[$dev]];
      $d['md_slot'] = $n;
      if (isset($disk[$n]) && !in_array($disk[$n], $d['md'], true)) $d['md'][] = $disk[$n];
      $d['sources']['md'] = '/var/local/emhttp/disks.ini deviceSb; /proc/mdstat diskName.' . $n;
      unset($d);
    }
  }

  /* dm-N devices (encryption): /sys/block/dm-N/dm/name and slaves name the mapper and what it sits on, an md device for
   * an array slot or a partition for a pool. */
  private function fromDeviceMapper(array &$drives, array $byDev): void {
    foreach ($this->ls('/sys/block') as $dm) {
      if (strpos($dm, 'dm-') !== 0) continue;
      $name = $this->read("/sys/block/$dm/dm/name");
      foreach ($this->ls("/sys/block/$dm/slaves") as $sl) {
        if ($sl[0] === '.') continue;
        $disk = preg_match('/^md\d+(p\d+)?$/', $sl) ? $this->mdOwner($drives, $sl) : $this->owner($sl, $byDev);
        if ($disk === null) continue;
        $d = &$drives[$byDev[$disk]];
        foreach ([$dm, $name !== '' ? "/dev/mapper/$name" : ''] as $n) if ($n !== '' && !in_array($n, $d['mapper'], true)) $d['mapper'][] = $n;
        unset($d);
      }
    }
  }

  /* btrfs members by devid, mounted file systems only: --mounted asks the kernel, so no drive is read or woken. The
   * device uuid (what "devid 2 uuid ... is missing" prints) is udev's ID_FS_UUID_SUB of the member partition. */
  private function fromBtrfs(array &$drives, array $byDev, array &$parts = []): array {
    $map = []; $fsid = null; $label = '';
    foreach (explode("\n", $this->command('btrfs-show', ['btrfs', 'filesystem', 'show', '--mounted', '--raw'])) as $line) {
      if (preg_match("/^Label: (?:'(.*)'|none)\s+uuid: ([0-9a-f-]{36})/", $line, $m)) { $label = $m[1] ?? ''; $fsid = $m[2]; continue; }
      if ($fsid === null || !preg_match('#^\s+devid\s+(\d+)\s.*\spath\s+(\S+)#', $line, $m)) continue;
      $part = $this->devOf($m[2]);
      $dev = $part;
      if (preg_match('#^/dev/mapper/(.+)$#', $m[2], $mm)) $dev = $this->mapperOwner($drives, $mm[1]) ?? $dev;
      if (preg_match('/^md(\d+)(p\d+)?$/', $dev)) $dev = $this->mdOwner($drives, $dev) ?? $dev;
      $disk = $this->owner($dev, $byDev);
      if ($disk === null) continue;
      $i = $byDev[$disk];
      $sub = '';
      foreach ($drives[$i]['parts'] as $p) if ($p['fs_uuid_sub'] !== '' && ($p['name'] === $part || count($drives[$i]['parts']) === 1)) $sub = $p['fs_uuid_sub'];
      $drives[$i]['btrfs'] = ['fsid' => $fsid, 'devid' => (int)$m[1], 'label' => $label, 'dev_uuid' => $sub];
      $map[$fsid][(int)$m[1]] = $i;
      $parts[$part] = $fsid;
    }
    return $map;
  }

  /* The kernel name behind a path as btrfs and zpool print it: /dev/sde1 is sde1; a path under /dev/disk (a pool
   * imported by id lists its members so) is the link's target. Reading a link opens no drive. */
  private function devOf(string $path): string {
    if (strpos($path, '/dev/disk/') !== 0) return basename($path);
    $this->note('stat', $path);
    $t = @readlink($this->path($path));
    return $t === false ? basename($path) : basename($t);
  }

  private function mdOwner(array $drives, string $md): ?string {
    foreach ($drives as $d) if (in_array($md, $d['md'], true)) return $d['device'];
    return null;
  }

  private function mapperOwner(array $drives, string $name): ?string {
    foreach ($drives as $d) if (in_array("/dev/mapper/$name", $d['mapper'], true)) return $d['device'];
    if (preg_match('/^(md\d+p\d+)$/', $name)) return $this->mdOwner($drives, $name);
    return null;
  }

  /* zfs vdev guids: `zpool status -P` and `-gP` print the same tree, one with paths, one with guids. */
  private function fromZfs(array &$drives, array $byDev): void {
    $paths = $this->zpoolTree($this->command('zpool-status-P', ['zpool', 'status', '-P']));
    $guids = $this->zpoolTree($this->command('zpool-status-gP', ['zpool', 'status', '-gP']));
    foreach ($paths as $k => $pp) {
      $pool = $pp[0]; $path = $pp[1];
      if (!isset($guids[$k]) || strpos($path, '/dev/') !== 0) continue;
      $dev = $this->devOf($path);
      if (preg_match('#^/dev/mapper/(.+)$#', $path, $m)) $dev = $this->mapperOwner($drives, $m[1]) ?? $dev;
      $disk = $this->owner($dev, $byDev);
      if ($disk !== null) $drives[$byDev[$disk]]['zfs'] = ['pool' => $pool, 'guid' => $guids[$k][1], 'guid_hex' => self::decToHex($guids[$k][1])];
    }
  }

  /* A decimal string of any length (a zfs guid is an unsigned 64-bit number, past PHP's int) as 0x hex. */
  public static function decToHex(string $dec): string {
    if (!ctype_digit($dec)) return '';
    $hex = '';
    while ($dec !== '0' && $dec !== '') {
      $q = ''; $r = 0;
      for ($i = 0, $n = strlen($dec); $i < $n; $i++) {
        $r = $r * 10 + (int)$dec[$i];
        $q .= (string)intdiv($r, 16);
        $r %= 16;
      }
      $hex = dechex($r) . $hex;
      $dec = ltrim($q, '0');
    }
    return '0x' . ($hex === '' ? '0' : $hex);
  }

  /* The config lines of each pool, keyed by pool and position: [pool, first column]. */
  private function zpoolTree(string $out): array {
    $rows = []; $pool = null; $in = false; $n = 0;
    foreach (explode("\n", $out) as $line) {
      if (preg_match('/^\s*pool:\s+(\S+)/', $line, $m)) { $pool = $m[1]; $in = false; $n = 0; continue; }
      if (preg_match('/^\s*config:/', $line)) { $in = true; continue; }
      if (preg_match('/^\s*errors:/', $line)) { $in = false; continue; }
      if (!$in || $pool === null || !preg_match('/^\t\s*(\S+)\s+[A-Z]+/', $line, $m) || $m[1] === 'NAME') continue;
      $rows["$pool#" . $n++] = [$pool, $m[1]];
    }
    return $rows;
  }

  /* ---- cache ---- */

  private function cacheFile(): ?string {
    return $this->cacheDir === null ? null : "{$this->cacheDir}/drivemap-" . self::VERSION . '.json';
  }

  private function stamp(): string {
    $s = '';
    foreach (['/var/local/emhttp/disks.ini', '/var/local/emhttp/devs.ini', '/sys/block'] as $f) $s .= @filemtime($this->path($f)) . ':';
    return $s;
  }

  private function readCache(): ?array {
    $f = $this->cacheFile();
    if ($f === null) return null;
    $c = json_decode((string)@file_get_contents($f), true);
    if (!is_array($c) || ($c['version'] ?? '') !== self::VERSION || ($c['stamp'] ?? '') !== $this->stamp()) return null;
    if (time() - (int)($c['built'] ?? 0) > self::CACHE_SECONDS) return null;
    return $c;
  }

  private function writeCache(array $c, string $stamp): void {
    $f = $this->cacheFile();
    if ($f === null) return;
    if (!is_dir($this->cacheDir)) @mkdir($this->cacheDir, 0755, true);
    $c['stamp'] = $stamp;
    $json = json_encode($c);
    if ($json === false) return;   // a text with a byte that is not UTF-8: no cache this time, rather than an empty file
    $tmp = "$f." . getmypid();
    if (@file_put_contents($tmp, $json) !== false) @rename($tmp, $f);
  }
}

}
