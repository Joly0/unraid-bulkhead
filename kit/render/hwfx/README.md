# storage-hardware-fixtures

Storage hardware of Linux hosts as test fixtures. Each host is the sysfs tree of its drives and controllers with udev's database entries, the output of `lsblk`, `blkid`, `lspci`, `smartctl`, `nvme id-ctrl` and `dmidecode`, and, when the host runs a NAS system, that system's own files, with a manifest. A loader (PHP or Python) builds a directory that looks like the host's `/`, so code that takes a root prefix can be tested against hardware nobody has on their desk.

Written: 2026-12-05. Updated: 2026-12-05 (one layout for every Linux host, platform files under `platforms/`, manifest format version 2 with a schema, a Python loader and capture).

## Layout

One directory per host under `hosts/<id>/`. Each file keeps the format of the tool that made it, so people who know the tool can read it, and a capture on a real server gives the same files.

| File | What | Format |
|---|---|---|
| `manifest.json` | id, description, `source` (`example` or `captured`), OS and tool versions, what was anonymised, the file list with the command behind each file, free-form `labels` (for example the bay of a drive) | `hwfx` version 2, [schema](schema/manifest.schema.json) |
| `sysfs.umockdev` | every block device with all its parents (PCI bridges and functions, ata ports and links, SCSI hosts, targets and devices, NVMe controllers), DMI, and udev's properties and links of each device node | the text format of [umockdev](https://github.com/martinpitt/umockdev) |
| `lsblk.json` | `lsblk --json --output-all --bytes` | util-linux |
| `blkid.export` | `blkid -p -o export` of the drives and partitions | util-linux |
| `lspci.txt` | `lspci -nn -vmm -D` (captured hosts) | pciutils |
| `smartctl/<dev>.json` | `smartctl --json=o -x -n standby` (captured hosts, optional) | smartmontools |
| `nvme/<ctrl>.id-ctrl.json` | `nvme id-ctrl -o json` (captured hosts with nvme-cli) | nvme-cli |
| `dmidecode.txt` | `dmidecode -t 0 -t 1 -t 2`: firmware, system and board (captured hosts) | dmidecode |
| `cmd/...` | other command output a consumer reads (`btrfs filesystem show`, `zpool status -P`) | the tool's text |
| `platforms/<platform>/...` | files of the NAS system the host runs, see [Platforms](#platforms) | the system's own |

Every file outside `platforms/` is in the layer `hardware`: what any Linux host has. The lines of `sysfs.umockdev`:

| Line | Meaning |
|---|---|
| `P: /devices/...` | the device path under `/sys`; starts a record |
| `E: KEY=value` | a property; `ID_...` properties are udev's and go into udev's database, the others into `uevent` |
| `A: name=value` | a text attribute, with `\\` and `\n` escaped |
| `H: name=hex` | a binary attribute, written byte for byte (for example `vpd_pg80`) |
| `L: name=target` | a symlink in the device directory (`driver`, `device`, `holders/dm-0`) |
| `N: name` | the device node under `/dev` |
| `S: link` | a symlink to the node under `/dev` (`disk/by-id/...`) |

## Platforms

A platform's files go under `platforms/<platform>/` of the host. Their manifest entries carry `"platform": "<platform>"`, a layer of their own, and a `mount` path where the loader puts them. A host without a NAS system has no `platforms/` directory.

| Platform | Files | Layer | Loaded at |
|---|---|---|---|
| `unraid` | `disks.ini`, `devs.ini`, `smart/<slot>` (emhttpd's state files) | `unraid-state` | `/var/local/emhttp/` |

Another system's files go into a directory of their own the same way, `platforms/<name>/` with the layer `<name>-state`; the schema checks that pattern.

## Hosts

| Host | What it shows |
|---|---|
| `16bay-sata-jbod` | a 16-bay SATA JBOD behind a PCIe switch card with four 4-port AHCI controllers, 12 drives, four empty bays, and a second AHCI card that is not part of the JBOD; `labels` give each drive's bay |
| `sata-hba-nvme` | chipset SATA, an encrypted SAS disk behind a SAS HBA, a btrfs pool of two NVMe drives, an unassigned NVMe drive, a zfs mirror, the USB flash drive |
| `asustor-as6706t` | an Asustor AS6706T: six bays on an ASM1166, two NVMe drives |
| `nvme-mini` | a small box with two NVMe drives and no SATA |

All four are example data, written by `tools/examples/<host>.php`; no server was captured for them. Their serials, UUIDs and WWNs are invented. All four run Unraid, so each has a `platforms/unraid/` directory.

## Use

```php
require 'lib/hwfx.php';
$m = hwfx_load('hosts/16bay-sata-jbod', $root);
$lsblk = hwfx_json('hosts/16bay-sata-jbod', 'lsblk');
```

```python
import sys; sys.path.insert(0, 'lib'); import hwfx
m = hwfx.load('hosts/16bay-sata-jbod', root, layers=['hardware'])
```

Both build `sys/` and `dev/` under the root (with the `/sys/block`, `/sys/class` and `/sys/bus` links), udev's database under `run/udev/data/`, and every file whose manifest entry has a `mount` path, from the layers asked for (default: all). They build the same tree from every host. `python3 lib/hwfx.py load HOST ROOT` does the same from a shell. The PHP loader needs PHP 7.2 or later, the Python one Python 3.6 or later and nothing outside the standard library. A host is untrusted input: a path with a `..` segment, an absolute link target or a write through a symlink stops the loader before anything is written.

`tools/validate-manifest.py hosts/*/manifest.json` checks manifests against the schema.

To carry a copy in another repository, `tools/vendor.sh DEST HOST...` copies the loaders and the named hosts from the last commit, with `HWFX-VERSION` and a `HWFX-SHA256SUMS` hash list; `tools/vendor-check.sh DEST` in the consumer's tests reports a changed or added file.

## Add a host

Run the capture on the host, as root, with Python 3 or with PHP 7.4 or later:

```bash
python3 tools/capture.py /tmp/my-host --id my-host --smart
```

`php tools/capture.php` takes the same options and writes the same bytes from the same input. It reads, and writes only the new directory: every block device with its parents, every storage controller, the ports of each AHCI controller, DMI, udev's database, `lsblk`, `lspci`, `nvme id-ctrl` and `dmidecode` when they are installed, and Unraid's `disks.ini`, `devs.ini` and `smart/` when they are there. `--smart` adds `smartctl -n standby` per drive, so a drive in standby is skipped, not woken. `--probe` adds `blkid -p`, which reads every drive; leave it out on a server whose drives are spun down.

What it anonymises, in every file and in every form a value is printed in (raw, udev `\xNN`, blkid escapes, JSON, hex):

- drive serials: sysfs `serial`, `vpd_pg80`, udev, `lsblk`, `smartctl`, `nvme id-ctrl` and the ids in Unraid's files;
- WWNs, SAS addresses, NVMe EUI-64, NGUID and FGUID values, and the NVMe qualified names that carry a serial or UUID;
- file system, partition and partition table UUIDs, labels and partition names;
- the serial numbers, UUID and asset tags in `dmidecode.txt` (the sysfs DMI serials, UUID and asset tags are not read at all);
- the host name (the default names `Tower`, `localhost`, `truenas`, `openmediavault` and `pve` stay);
- MAC addresses, which become `02:00:00:00:00:00`, and IPv4 addresses, which become `192.0.2.1`.

What it refuses: after the replacement it searches every file again for each value it collected. If one is left, it writes nothing and exits with code 3. It also stops when the output directory already exists.

Then read the result before you share it. Model names, sizes, the PCI tree and the BIOS version stay, and together they can still point to one machine. Fill in `description` in `manifest.json`, move the directory to `hosts/<id>/`, run `tests/run.sh`, and open a pull request.

## Tests

`tests/run.sh` runs everything: lint, the manifests against both loaders and the schema, the example hosts against their generators, both loaders against each other and against hostile hosts, a load-and-capture round trip with each capture, the anonymisation with each capture, and both captures against each other byte for byte. The round trip, the vendoring check, the schema, the loader comparison and the anonymisation tests each include a control run that must fail. `tests/oldest-runtimes.sh` repeats the loaders and captures under the oldest Python and PHP releases they support, in Docker.

## Licence

CC0-1.0, see [LICENSE](LICENSE).
