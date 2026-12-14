"""Explicit live replay check, scoped to the existing 20-photo manifest."""
import os
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'docker' / 'gallery'))
from gallery_common import load_manifest, r2_config, s3_client
from upload_photos import run


def main():
    manifest = Path(sys.argv[2]) if len(sys.argv) > 2 else Path(os.environ['TEMP']) / 'wedding-gallery-ga1-sample-20261212' / 'manifest.jsonl'
    settings = Path(sys.argv[1])
    rows = load_manifest(manifest)
    if len(rows) != 20:
        raise ValueError('sample scope')
    config = r2_config(settings)
    client = s3_client(config)
    expected = {item['key'] for row in rows for item in row['files'].values()}

    def snapshot():
        objects = {}
        pages = client.get_paginator('list_objects_v2').paginate(Bucket=config['bucket'], Prefix='family-gallery/')
        for page in pages:
            for item in page.get('Contents', []):
                if item['Key'] in expected:
                    objects[item['Key']] = (item['ETag'], item['Size'], item['LastModified'].isoformat())
        if set(objects) != expected:
            raise ValueError('missing sample objects')
        return objects

    before = snapshot()
    calls = {'put': 0}

    def put_called(**kwargs):
        calls['put'] += 1

    client.meta.events.register('before-call.s3.PutObject', put_called)
    run(manifest, settings, client=client)
    after = snapshot()
    if calls['put'] or before != after:
        raise ValueError('unexpected replay writes')
    print('PASS live replay: 20 photos / 60 unchanged objects, zero PUT requests')


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print('Live replay failed (' + type(error).__name__ + '); sensitive details suppressed', file=sys.stderr)
        sys.exit(1)
