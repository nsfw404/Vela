#!/usr/bin/env python3
"""Build an installable ZIP, or verify the frozen initial 0.30.38 artifact."""
import hashlib
import pathlib
import re
import shutil
import stat
import zipfile

root = pathlib.Path(__file__).resolve().parents[1]
plugin = root / 'vela'
entry = (plugin / 'vela.php').read_text()
version = re.search(r"define\('VELA_VERSION', '([^']+)'\)", entry).group(1)
if not re.fullmatch(r'\d+\.\d+\.\d+(?:-[A-Za-z0-9.]+)?', version):
    raise SystemExit('Invalid plugin version')
if re.search(r'^ \* Version:\s*(\S+)', entry, re.M).group(1) != version:
    raise SystemExit('Plugin header and constant disagree')
out = root / 'dist'
out.mkdir(exist_ok=True)
archive = out / f'vela-{version}.zip'
files = {str(path.relative_to(root)): path for path in plugin.rglob('*') if path.is_file()}
frozen = version == '0.30.38'
if frozen:
    # This one preexisting artifact predates the public builder. Keep its bytes
    # available on the initial tag without a network/bootstrap dependency.
    seed = root / '.release-seed' / archive.name
    payload = seed.read_bytes()
    expected = '97b86c9307157e75a6220b8ce67dc193f3e98d893257e7da81522054879804bc'
    if hashlib.sha256(payload).hexdigest() != expected:
        raise SystemExit('Frozen initial artifact checksum mismatch')
    shutil.copyfile(seed, archive)
else:
    with zipfile.ZipFile(archive, 'w', zipfile.ZIP_DEFLATED, compresslevel=6) as output:
        for name, path in sorted(files.items()):
            info = zipfile.ZipInfo(name, (2000, 1, 1, 0, 0, 0))
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = (stat.S_IFREG | 0o644) << 16
            output.writestr(info, path.read_bytes())
with zipfile.ZipFile(archive) as source:
    names = [name for name in source.namelist() if not name.endswith('/')]
    if len(names) != len(set(names)) or set(names) != set(files):
        raise SystemExit('Package file list mismatch')
    if any(source.read(name) != files[name].read_bytes() for name in names):
        raise SystemExit('Package bytes mismatch')
sha = hashlib.sha256(archive.read_bytes()).hexdigest().upper()
(out / 'SHA256SUMS.txt').write_text(f'{sha}  {archive.name}\n')
print(f'{archive.name}: {len(files)} files; SHA256 {sha}')
