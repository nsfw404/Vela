#!/usr/bin/env python3
"""Build a reproducible installable ZIP, or verify frozen 0.30.38 bytes."""
import argparse
import hashlib
import pathlib
import platform
import re
import shutil
import stat
import tempfile
import zipfile

script_dir = pathlib.Path(__file__).resolve().parent
root = script_dir if (script_dir / 'vela').is_dir() else script_dir.parent
if not (root / 'vela').is_dir() and script_dir.name == 'public':
    root = script_dir.parent.parent
if platform.system() != 'Linux':
    raise SystemExit('Package builds are supported on Linux only')
parser = argparse.ArgumentParser()
parser.add_argument('--output-dir', type=pathlib.Path, default=root / 'dist')
args = parser.parse_args()
plugin = root / 'vela'
entry = (plugin / 'vela.php').read_text()
version = re.search(r"define\('VELA_VERSION', '([^']+)'\)", entry).group(1)
if not re.fullmatch(r'\d+\.\d+\.\d+(?:-[A-Za-z0-9.]+)?', version):
    raise SystemExit('Invalid plugin version')
if re.search(r'^ \* Version:\s*(\S+)', entry, re.M).group(1) != version:
    raise SystemExit('Plugin header and constant disagree')
out = args.output_dir.resolve()
out.mkdir(parents=True, exist_ok=True)
archive = out / f'vela-{version}.zip'
staging = tempfile.TemporaryDirectory(prefix='vela-package-')
candidate = pathlib.Path(staging.name) / archive.name
files = {str(path.relative_to(root)): path for path in plugin.rglob('*') if path.is_file()}
frozen = version == '0.30.38'
if frozen:
    # This one preexisting artifact predates the public builder. Keep its bytes
    # available on the initial tag without a network/bootstrap dependency.
    seed_candidates = [root / '.release-seed' / archive.name, root / 'releases' / archive.name]
    seed = next((path for path in seed_candidates if path.is_file()), seed_candidates[0])
    payload = seed.read_bytes()
    expected = '97b86c9307157e75a6220b8ce67dc193f3e98d893257e7da81522054879804bc'
    if hashlib.sha256(payload).hexdigest() != expected:
        raise SystemExit('Frozen initial artifact checksum mismatch')
    shutil.copyfile(seed, candidate)
else:
    with zipfile.ZipFile(candidate, 'w', zipfile.ZIP_DEFLATED, compresslevel=6) as output:
        for name, path in sorted(files.items()):
            info = zipfile.ZipInfo(name, (2000, 1, 1, 0, 0, 0))
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = (stat.S_IFREG | 0o644) << 16
            output.writestr(info, path.read_bytes())
with zipfile.ZipFile(candidate) as source:
    names = [name for name in source.namelist() if not name.endswith('/')]
    if len(names) != len(set(names)) or set(names) != set(files):
        raise SystemExit('Package file list mismatch')
    if any(source.read(name) != files[name].read_bytes() for name in names):
        raise SystemExit('Package bytes mismatch')
payload = candidate.read_bytes()
if archive.exists():
    if archive.read_bytes() != payload:
        raise SystemExit('Frozen archive differs; use a new plugin version')
else:
    with archive.open('xb') as output:
        output.write(payload)
staging.cleanup()
sha = hashlib.sha256(payload).hexdigest().upper()
checksums = out / 'SHA256SUMS.txt'
lines = checksums.read_text().splitlines() if checksums.exists() else []
lines = [line for line in lines if line.strip() and line.split()[-1] != archive.name]
lines.append(f'{sha}  {archive.name}')
temporary = checksums.with_suffix('.txt.tmp')
temporary.write_text('\n'.join(sorted(lines)) + '\n')
temporary.replace(checksums)
print(f'{archive.name}: {len(files)} files; SHA256 {sha}')
