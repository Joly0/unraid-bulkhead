#!/usr/bin/env python3
# SPDX-License-Identifier: CC0-1.0
"""hwfx.py - load a host of these hardware fixtures into a directory that looks like that host's / (sys, dev, run/udev,
and the files the manifest gives a "mount" path), for code that takes a root prefix. The same loader as lib/hwfx.php,
line for line: tests/loaders-test.sh builds every host with both and compares the trees, and tests/hostile-test.php
runs every hostile host against both.

    import sys; sys.path.insert(0, 'lib'); import hwfx
    m = hwfx.load('hosts/16bay-sata-jbod', '/tmp/root')                         # every layer
    m = hwfx.load('hosts/16bay-sata-jbod', '/tmp/root', layers=['hardware'])
    j = hwfx.json_file('hosts/16bay-sata-jbod', 'lsblk')                        # a file of the host by its kind

Command line (exit 1 and "hwfx: ..." on stderr when a host is refused):
    python3 lib/hwfx.py load HOST ROOT [--layers hardware,unraid-state]
    python3 lib/hwfx.py text HOST KIND
    python3 lib/hwfx.py json HOST KIND
    python3 lib/hwfx.py manifest HOST

A host is untrusted input: every path of the manifest and the umockdev file must be relative (mounts: absolute below
the root) without "." or ".." segments, SUBSYSTEM is one name, link targets are relative and must resolve inside the
root, and no file, directory or link is created through a symlink or outside realpath(root). Python 3.6+, stdlib only.
Content is handled as bytes, names as str (file system encoding, surrogateescape), as PHP handles both as bytes.
"""
import json
import os
import re
import sys

import typing
if typing.TYPE_CHECKING:   # annotations only; nothing of typing is needed at run time
    from typing import NoReturn
FORMAT = 'hwfx'
FORMAT_VERSION = 2
BUSES = ['pci', 'usb', 'scsi', 'nvme-subsystem', 'platform', 'virtio', 'acpi']


class HwfxError(RuntimeError):
    pass


def _fail(msg: str) -> 'NoReturn':
    raise HwfxError('hwfx: ' + msg)


def _q(s):
    """json_encode of a path in messages (only for the text of an error)"""
    return json.dumps(s)


def _realpath(p: str) -> 'typing.Optional[str]':
    """PHP realpath(): the resolved path, or None when it does not exist"""
    if not os.path.exists(p):
        return None
    return os.path.realpath(p)


def _dirname(p):
    d = os.path.dirname(p)
    return d if d != '' else '.'


def relpath(p, what):
    """a relative path of plain segments: no leading "/", no empty, "." or ".." segment, no NUL"""
    if p == '' or p[0] == '/' or '\0' in p:
        _fail('%s: bad path %s' % (what, _q(p)))
    for seg in p.split('/'):
        if seg in ('', '.', '..'):
            _fail('%s: bad path %s' % (what, _q(p)))
    return p


def name(n, what):
    if not re.match(r'^[A-Za-z0-9_.:+-]{1,64}$', n) or n in ('.', '..'):
        _fail('%s: bad name %s' % (what, _q(n)))
    return n


def hostfile(host: str, rel: str) -> str:
    """$host/$rel must be that very path after realpath(), so no component may be a symlink, and it lies in the host"""
    relpath(rel, '%s file' % host)
    base = _realpath(host)
    f = None if base is None else _realpath('%s/%s' % (host, rel))
    if base is None or f is None or f != '%s/%s' % (base, rel) or not os.path.isfile(f):
        _fail('%s/%s is missing, a link, or reached through a link' % (host, rel))
    return f


def read(host: str, rel: str) -> bytes:
    try:
        with open(hostfile(host, rel), 'rb') as fh:
            return fh.read()
    except OSError:
        _fail('cannot read %s/%s' % (host, rel))


def _php_str(v):
    if v is None or v is False:
        return ''
    if v is True:
        return '1'
    if isinstance(v, (dict, list)):
        return 'Array'
    return str(v)


def _items(a):
    return list(a.items()) if isinstance(a, dict) else list(enumerate(a))


def _json_decode(b):
    try:
        return json.loads(b.decode('utf-8'), parse_constant=_reject)
    except (ValueError, UnicodeDecodeError):
        return None


def _reject(c):
    raise ValueError(c)


def manifest(host: str) -> dict:
    f = '%s/manifest.json' % host
    m = _json_decode(read(host, 'manifest.json'))
    if not isinstance(m, (dict, list)):
        _fail('no readable manifest at %s' % f)
    fv = m.get('format_version') if isinstance(m, dict) else None
    if not isinstance(m, dict) or m.get('format') != FORMAT or not (type(fv) is int and fv == FORMAT_VERSION):
        _fail('%s is not format %s version %d' % (f, FORMAT, FORMAT_VERSION))
    if not isinstance(m.get('files'), (dict, list)):
        _fail('%s has no file list' % f)
    for i, e in _items(m['files']):
        if not isinstance(e, dict):
            _fail('%s files[%s] is not an object' % (f, i))
        for k in ('path', 'kind', 'layer', 'mount', 'platform'):
            if e.get(k) is not None and not isinstance(e[k], str):
                _fail('%s files[%s]: %s is not a string' % (f, i, k))
        p = relpath(_php_str(e.get('path', '')), '%s files[%s]' % (f, i))
        if e.get('mount') is not None:
            mt = _php_str(e['mount'])
            relpath(mt.lstrip('/'), '%s files[%s] mount' % (f, i))
            if mt[:1] != '/':
                _fail('%s files[%s]: mount must be absolute' % (f, i))
        if e.get('layer') is not None:
            name(_php_str(e['layer']), '%s files[%s] layer' % (f, i))
        pm = re.match(r'platforms/([^/]+)/', p)
        pl = pm.group(1) if pm else None
        if e.get('platform') != pl or (pl is not None and e.get('layer', 'hardware') == 'hardware'):
            _fail('%s files[%s]: a file under platforms/<name>/ has "platform": "<name>" and a layer of its own, '
                  'any other file no platform' % (f, i))
        hostfile(host, p)
    return m


def files(host, kind):
    """the files of a kind ("umockdev", "lsblk", "blkid", "unraid-state", ...), as manifest entries"""
    return [e for _, e in _items(manifest(host)['files']) if isinstance(e, dict) and e.get('kind', '') == kind]


def text(host: str, kind: str) -> bytes:
    fl = files(host, kind)
    if len(fl) != 1:
        _fail('%s has %d files of kind %s, want 1' % (host, len(fl), kind))
    return read(host, fl[0]['path'])


def json_file(host, kind):
    j = _json_decode(text(host, kind))
    if not isinstance(j, (dict, list)):
        _fail('%s: the %s file is not JSON' % (host, kind))
    return j


def blkid(host):
    """blkid -p -o export output: {DEVNAME: {KEY: value}} (bytes)"""
    out = {}
    for blk in re.split(rb'\n\s*\n', text(host, 'blkid').strip(b' \t\n\r\0\x0b')):
        r = {}
        for line in blk.split(b'\n'):
            if b'=' in line:
                k, v = line.split(b'=', 1)
                r[k] = v
        if b'DEVNAME' in r:
            d = r.pop(b'DEVNAME')
            out[d] = r
    return out


def stripcslashes(s):
    """PHP stripcslashes(): C escapes \\a \\b \\f \\n \\r \\t \\v, \\xHH (1-2 digits), octal (1-3 digits), else the char"""
    out = bytearray()
    i, n = 0, len(s)
    simple = {ord('n'): 10, ord('t'): 9, ord('r'): 13, ord('a'): 7, ord('v'): 11, ord('b'): 8, ord('f'): 12}
    while i < n:
        c = s[i]
        if c != 0x5c or i + 1 >= n:
            out.append(c)
            i += 1
            continue
        i += 1
        c = s[i]
        if c in simple:
            out.append(simple[c])
            i += 1
        elif c == ord('x') and i + 1 < n and chr(s[i + 1]) in '0123456789abcdefABCDEF':
            j = i + 1
            while j < n and j < i + 3 and chr(s[j]) in '0123456789abcdefABCDEF':
                j += 1
            out.append(int(s[i + 1:j], 16) & 0xff)
            i = j
        elif 0x30 <= c <= 0x37:
            j = i
            while j < n and j < i + 3 and 0x30 <= s[j] <= 0x37:
                j += 1
            out.append(int(s[i:j], 8) & 0xff)
            i = j
        else:
            out.append(c)
            i += 1
    return bytes(out)


def _new_dev():
    return {'A': {}, 'L': {}, 'E': {}, 'N': None, 'S': [], 'B': {}}


def _s(b):
    return b.decode('utf-8', 'surrogateescape')


def parse_umockdev(data):
    """umockdev text (bytes) -> {path: {'A': {name: bytes}, 'L': {name: target}, 'E': {k: v}, 'N': node|None,
    'S': [links], 'B': {name: True for H: attributes}}}; records of one path are merged; names checked here"""
    devs = {}
    cur = None
    for n, line in enumerate(data.split(b'\n')):
        line = line.rstrip(b'\r')
        at = 'umockdev line %d' % (n + 1)
        if line == b'' or line[:1] == b'#':
            if line == b'':
                cur = None
            continue
        if len(line) < 3 or line[1:2] != b':' or line[2:3] != b' ':
            _fail('%s: no "X: " prefix' % at)
        t = chr(line[0])
        v = line[3:]
        if t == 'P':
            if not v.startswith(b'/devices/'):
                _fail('%s: path not under /devices/' % at)
            relpath(_s(v[1:]), at)
            cur = _s(v)
            devs.setdefault(cur, _new_dev())
            continue
        if cur is None:
            _fail('%s: no P: line before it' % at)
        d = devs[cur]
        if t in 'AHLE' and len(t) == 1:
            eq = v.find(b'=')
            if eq < 0:
                _fail('%s: no "="' % at)
            k = _s(v[:eq])
            val = v[eq + 1:]
            if t == 'E':
                if not re.match(r'^[A-Za-z0-9_]+$', k):
                    _fail('%s: bad property name' % at)
                if k == 'SUBSYSTEM':
                    name(_s(val), '%s SUBSYSTEM' % at)
                d['E'][k] = _s(val)
                continue
            relpath(k, at)
            if (k in d['A'] and t == 'L') or (k in d['L'] and t != 'L'):
                _fail('%s: %s is both a file and a link' % (at, k))
            if t == 'A':
                d['A'][k] = stripcslashes(val)
                d['B'].pop(k, None)
            elif t == 'H':
                hx = re.sub(rb'\s+', b'', val)
                if len(hx) % 2 or not re.match(rb'^[0-9a-fA-F]*\Z', hx):
                    _fail('%s: bad hex' % at)
                d['A'][k] = bytes.fromhex(_s(hx))
                d['B'][k] = True
            else:
                if val == b'' or val[:1] == b'/':
                    _fail('%s: link target must be relative' % at)
                d['L'][k] = _s(val)
        elif t == 'N':
            d['N'] = relpath(_s(v.split(b'=', 1)[0]), at)
        elif t == 'S':
            d['S'].append(relpath(_s(v), at))
        else:
            _fail('%s: unknown type %s' % (at, t))
    return devs


def norm(p):
    """lexical normalisation of an absolute path; None when ".." climbs above "/" """
    o = []
    for seg in p.split('/'):
        if seg in ('', '.'):
            continue
        if seg == '..':
            if not o:
                return None
            o.pop()
            continue
        o.append(seg)
    return '/' + '/'.join(o)


def mkdir_in(root: str, rel: str) -> str:
    """the directory root/rel, created one segment at a time; refuses a segment that is a symlink or not a directory,
    and checks the result against realpath(root). Returns the absolute path."""
    base = _realpath(root)
    if base is None:
        _fail('no root %s' % root)
    d = base
    if rel != '':
        for seg in relpath(rel, 'directory').split('/'):
            d += '/' + seg
            if os.path.islink(d):
                _fail('refusing to go through the symlink %s' % d)
            if not os.path.exists(d):
                try:
                    os.mkdir(d, 0o755)
                except OSError:
                    if not os.path.isdir(d):
                        _fail('cannot create %s' % d)
            if not os.path.isdir(d):
                _fail('%s is not a directory' % d)
    r = _realpath(d)
    if r is None or (r != base and not r.startswith(base + '/')):
        _fail('%s is outside the root' % d)
    return d


def write(root, rel, v):
    """write root/rel; never through a symlink, never outside the root"""
    dn = _dirname(rel)
    d = mkdir_in(root, '' if dn == '.' else dn)
    f = d + '/' + os.path.basename(rel)
    if os.path.islink(f):
        _fail('refusing to write through the symlink %s' % f)
    if os.path.exists(f) and not os.path.isfile(f):
        _fail('%s is not a file' % f)
    try:
        with open(f, 'wb') as fh:
            fh.write(v)
    except OSError:
        _fail('cannot write %s' % f)


def symlink(root, rel, target):
    """symlink root/rel -> target (relative); the target must resolve (lexically) inside the root"""
    if target == '' or target[0] == '/':
        _fail('link target must be relative: %s' % rel)
    segs = target.split('/')
    i = 0
    while i < len(segs) and segs[i] == '..':
        i += 1
    for s in segs[i:]:
        if s in ('', '.', '..'):
            _fail('link %s: target must be ../ segments then plain names' % rel)
    base = _realpath(root)
    dn = _dirname(rel)
    d = mkdir_in(root, '' if dn == '.' else dn)
    if base is None:   # mkdir_in has refused a missing root already; kept for the reader
        _fail('no root %s' % root)
    to = norm(d[len(base):] + '/' + target)
    if to is None:
        _fail('link %s points outside the root' % rel)
    lk = d + '/' + os.path.basename(rel)
    if os.path.islink(lk):
        if os.readlink(lk) == target:
            return
        _fail('link %s exists with another target' % lk)
    if os.path.exists(lk):
        _fail('%s exists and is not a link' % lk)
    try:
        os.symlink(target, lk)
    except OSError:
        _fail('cannot link %s' % lk)


def put(f, v):
    """for consumers that write their own extra files (absolute path, made for them): no write through a symlink"""
    dn = os.path.dirname(f)
    if not os.path.isdir(dn):
        try:
            os.makedirs(dn, 0o755)
        except OSError:
            if not os.path.isdir(dn):
                _fail('cannot create %s' % dn)
    if os.path.islink(f):
        _fail('refusing to write through the symlink %s' % f)
    with open(f, 'wb') as fh:
        fh.write(v)


def rel(frm, to):
    """relative path from directory frm to to (both absolute, below the same root)"""
    a = frm.strip('/').split('/')
    b = to.strip('/').split('/')
    while a and b and a[0] == b[0]:
        a.pop(0)
        b.pop(0)
    return ('../' * len(a) + '/'.join(b)).rstrip('/')


def build_sys(devs, root):
    for p, d in devs.items():
        r = 'sys' + p
        mkdir_in(root, r)
        for k, v in d['A'].items():
            write(root, '%s/%s' % (r, k), v if k in d['B'] or v[-1:] == b'\n' else v + b'\n')
        for k, t in d['L'].items():
            symlink(root, '%s/%s' % (r, k), t)
            if k == 'driver':
                to = norm('/%s/%s/%s' % (r, _dirname(k), t))
                if to is not None:
                    mkdir_in(root, to.lstrip('/'))
        # uevent as the kernel writes it: no SUBSYSTEM line (that is the "subsystem" link), DEVNAME without /dev/
        ue = ''
        for k, v in d['E'].items():
            if k != 'SUBSYSTEM' and not k.startswith('ID_'):
                ue += '%s=%s\n' % (k, v[5:] if k == 'DEVNAME' and v.startswith('/dev/') else v)
        if d['E']:
            write(root, r + '/uevent', ue.encode('utf-8', 'surrogateescape'))
        sub = d['E'].get('SUBSYSTEM', '')
        if sub == '':
            continue
        nm = os.path.basename(p)
        view = ('sys/bus/' if sub in BUSES else 'sys/class/') + sub
        mkdir_in(root, view)
        symlink(root, r + '/subsystem', rel('/' + r, '/' + view))
        if sub == 'block':
            if d['E'].get('DEVTYPE', '') == 'disk':
                symlink(root, 'sys/block/' + nm, rel('/sys/block', '/' + r))
            symlink(root, 'sys/class/block/' + nm, rel('/sys/class/block', '/' + r))
        elif sub in BUSES:
            symlink(root, 'sys/bus/%s/devices/%s' % (sub, nm), rel('/sys/bus/%s/devices' % sub, '/' + r))
        else:
            symlink(root, 'sys/class/%s/%s' % (sub, nm), rel('/sys/class/' + sub, '/' + r))


def build_dev(devs, root):
    for p, d in devs.items():
        if d['N'] is None:
            continue
        node = 'dev/' + d['N']
        if not os.path.isfile('%s/%s' % (root, node)):
            write(root, node, b'')
        for s in d['S']:
            symlink(root, 'dev/' + s, rel(os.path.dirname('/dev/' + s), '/' + node))
        # udev's database entry of the node: its links and the ID_ properties (what udevadm info and libudev read)
        ids = [(k, v) for k, v in d['E'].items() if k.startswith('ID_')]
        maj = d['E'].get('MAJOR', '')
        mnr = d['E'].get('MINOR', '')
        if (not ids and not d['S']) or not re.match(r'^[0-9]+\Z', maj) or not re.match(r'^[0-9]+\Z', mnr):
            continue
        db = ''.join('S:%s\n' % s for s in d['S']) + ''.join('E:%s=%s\n' % kv for kv in ids)
        write(root, 'run/udev/data/%s%s:%s' % ('b' if d['E'].get('SUBSYSTEM', '') == 'block' else 'c', maj, mnr),
              db.encode('utf-8', 'surrogateescape'))


def _replace_recursive(a: typing.Any, b: typing.Any) -> typing.Any:
    """PHP array_replace_recursive for the parsed records (dicts; the S lists replace by index)"""
    if isinstance(a, list) and isinstance(b, list):
        out = list(a)
        for i, v in enumerate(b):
            if i < len(out):
                out[i] = v
            else:
                out.append(v)
        return out
    out = dict(a)
    for k, v in b.items():
        out[k] = _replace_recursive(out[k], v) if k in out and isinstance(out[k], (dict, list)) and isinstance(v, (dict, list)) else v
    return out


def load(host, root, layers=None):
    """build root from host; returns the manifest. Layers: "hardware" (sys, dev, run/udev) and the layer names of the
    manifest's files that have a "mount" path (e.g. "unraid-state"); default: every layer."""
    m = manifest(host)
    if os.path.islink(root) or (os.path.exists(root) and not os.path.isdir(root)):
        _fail('%s is not a directory' % root)
    if not os.path.isdir(root):
        try:
            os.makedirs(root, 0o755)
        except OSError:
            _fail('cannot create %s' % root)

    def want(layer):
        return layers is None or layer in layers
    if want('hardware'):
        devs = {}
        for e in files(host, 'umockdev'):
            devs = _replace_recursive(devs, parse_umockdev(read(host, e['path'])))
        devs = dict(sorted(devs.items(), key=lambda kv: kv[0].encode('utf-8', 'surrogateescape')))   # parents first
        build_sys(devs, root)
        build_dev(devs, root)
    for _, e in _items(m['files']):
        if not isinstance(e, dict) or e.get('mount') is None or not want(_php_str(e.get('layer', 'hardware'))):
            continue
        write(root, _php_str(e['mount']).lstrip('/'), read(host, e['path']))
    return m


def main(argv):
    try:
        if len(argv) >= 3 and argv[0] == 'load':
            lay = None
            if len(argv) == 5 and argv[3] == '--layers':
                lay = [x for x in argv[4].split(',') if x != '']
            elif len(argv) != 3:
                raise IndexError
            load(argv[1], argv[2], lay)
        elif len(argv) == 3 and argv[0] == 'json':
            sys.stdout.write(json.dumps(json_file(argv[1], argv[2])) + '\n')
        elif len(argv) == 3 and argv[0] == 'text':
            sys.stdout.buffer.write(text(argv[1], argv[2]))
        elif len(argv) == 2 and argv[0] == 'manifest':
            sys.stdout.write(json.dumps(manifest(argv[1]), indent=4) + '\n')
        else:
            raise IndexError
    except HwfxError as e:
        sys.stderr.write('%s\n' % e)
        return 1
    except IndexError:
        sys.stderr.write('usage: hwfx.py load HOST ROOT [--layers a,b] | text HOST KIND | json HOST KIND | manifest HOST\n')
        return 2
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
