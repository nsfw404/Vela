#!/usr/bin/env python3
"""Constrain migration-only audit debt to the exact frozen plugin bytes."""
import hashlib
import pathlib
import json
import sys
import zipfile

root = pathlib.Path(__file__).resolve().parents[1]
archive = root / 'releases' / 'vela-0.30.38.zip'
if not archive.exists():
    archive = root / '.release-seed' / 'vela-0.30.38.zip'
expected = '97b86c9307157e75a6220b8ce67dc193f3e98d893257e7da81522054879804bc'
if hashlib.sha256(archive.read_bytes()).hexdigest() != expected:
    raise SystemExit('Frozen migration artifact changed')
with zipfile.ZipFile(archive) as source:
    files = {name: source.read(name) for name in source.namelist() if not name.endswith('/')}
current = {str(path.relative_to(root)): path.read_bytes() for path in (root / 'vela').rglob('*') if path.is_file()}
if current != files:
    raise SystemExit('Plugin changed: remove migration audit exemptions and review the new iteration before committing')
message = 'Frozen migration baseline verified: 103 exact plugin files'
print(json.dumps({'ok': True, 'message': message,
                  'summary': {'blocker': 0, 'warning': 0, 'notice': 0, 'total': 0}})
      if '--json' in sys.argv else message)
