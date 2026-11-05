#!/usr/bin/env python3
"""Build an installable customer ZIP. Never includes the signing key or owner tools."""
import argparse
import json
import base64
from pathlib import Path
from zipfile import ZipFile, ZIP_DEFLATED

p = argparse.ArgumentParser()
p.add_argument('--license', required=True, type=Path)
p.add_argument('--output', required=True, type=Path)
a = p.parse_args()
root = Path(__file__).resolve().parents[1] / 'plugin' / 'sz-logicom-bridge'
doc = json.loads(a.license.read_text())
payload = json.loads(base64.b64decode(doc['payload'], validate=True))
if payload.get('product_id') != 'sz-logicom-bridge' or not payload.get('domains'):
    raise SystemExit('Wrong product or missing domains; verify with verify-license.php before building.')
if a.output.exists():
    raise SystemExit('Output exists; choose a new output filename.')
a.output.parent.mkdir(parents=True, exist_ok=True)
with ZipFile(a.output, 'w', ZIP_DEFLATED) as z:
    for path in sorted(root.rglob('*')):
        if path.is_file() and path.name != 'license.json':
            if path.suffix == '.pem' or 'PRIVATE KEY' in path.read_text(errors='replace'):
                raise SystemExit('Private key detected in customer source.')
            z.write(path, 'sz-logicom-bridge/' + str(path.relative_to(root)))
    z.writestr('sz-logicom-bridge/license.json', a.license.read_bytes())
print(json.dumps({'file': str(a.output), 'domains': payload['domains'], 'private_key_included': False}))
