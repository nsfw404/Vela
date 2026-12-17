#!/usr/bin/env python3
"""Constrain migration-only audit debt to the exact frozen plugin bytes."""
import hashlib
import pathlib
import json
import platform
import re
import sys
import zipfile

if platform.system() != 'Linux':
    raise SystemExit('Migration baseline checks are supported on Linux only')

root = pathlib.Path(__file__).resolve().parents[1]
archive = root / 'releases' / 'vela-0.30.38.zip'
if not archive.exists():
    archive = root / '.release-seed' / 'vela-0.30.38.zip'
expected = '97b86c9307157e75a6220b8ce67dc193f3e98d893257e7da81522054879804bc'
if hashlib.sha256(archive.read_bytes()).hexdigest() != expected:
    raise SystemExit('Frozen migration artifact changed')
with zipfile.ZipFile(archive) as source:
    files = {name: source.read(name) for name in source.namelist() if not name.endswith('/')}
if len(files) != 103 or len(files) != len(set(files)) or any(not name.startswith('vela/') for name in files):
    raise SystemExit('Frozen migration artifact file list changed')
entry = (root / 'vela' / 'vela.php').read_text()
version_match = re.search(r"define\('VELA_VERSION', '([^']+)'\)", entry)
if not version_match:
    raise SystemExit('Unable to read current plugin version')
version = version_match.group(1)
if version == '0.30.38':
    current = {str(path.relative_to(root)): path.read_bytes() for path in (root / 'vela').rglob('*') if path.is_file()}
    if current != files:
        raise SystemExit('Frozen 0.30.38 plugin bytes changed')
    message = 'Frozen migration baseline verified: 103 exact plugin files'
else:
    message = f'Frozen migration baseline verified: immutable 0.30.38 ZIP (103 files); current plugin {version} is independent'
print(json.dumps({'ok': True, 'message': message,
                  'summary': {'blocker': 0, 'warning': 0, 'notice': 0, 'total': 0}})
      if '--json' in sys.argv else message)
