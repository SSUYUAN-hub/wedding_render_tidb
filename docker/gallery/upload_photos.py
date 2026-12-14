"""Verify immutable objects, upload missing objects, checkpoint only complete photos."""
import argparse
import base64
import hashlib
import sys
from concurrent.futures import ThreadPoolExecutor, as_completed
from pathlib import Path

from gallery_common import (atomic_json, digest, load_manifest, outside_project,
                            r2_config, s3_client, validate_local)


def matches(head, item):
    return (head.get('ContentLength') == item['size']
            and head.get('Metadata', {}).get('sha256') == item['sha256']
            and head.get('ContentType') == item['mime'])


def head_or_none(client, bucket, key):
    from botocore.exceptions import ClientError
    try:
        return client.head_object(Bucket=bucket, Key=key)
    except ClientError as exc:
        if str(exc.response.get('Error', {}).get('Code')) in ('404', 'NoSuchKey', 'NotFound'):
            return None
        raise


def upload_one(client, bucket, row):
    validate_local(row)
    for kind in [k for k in ('original', 'thumbnail', 'preview', 'medium') if k in row['files']]:
        item = row['files'][kind]
        head = head_or_none(client, bucket, item['key'])
        if head is not None:
            if not matches(head, item):
                raise ValueError('遠端物件不一致，禁止覆寫')
            continue
        path = Path(item['path'])
        # At most 256 MB per original: single PUT, no multipart ETag assumptions.
        with path.open('rb') as f:
            data = f.read()
        if hashlib.sha256(data).hexdigest() != item['sha256']:
            raise ValueError('上傳前內容已改變')
        disposition = 'attachment' if kind == 'original' else 'inline'
        try:
            client.put_object(Bucket=bucket, Key=item['key'], Body=data,
                              ContentLength=len(data), ContentType=item['mime'],
                              ContentMD5=base64.b64encode(hashlib.md5(data).digest()).decode('ascii'),
                              Metadata={'sha256': item['sha256'], 'gallery-version': '1'},
                              ContentDisposition=disposition, CacheControl='private, max-age=300',
                              IfNoneMatch='*')
        except Exception:
            # A lost response or another uploader may already have committed this exact key.
            if not matches(head_or_none(client, bucket, item['key']) or {}, item):
                raise
        if not matches(client.head_object(Bucket=bucket, Key=item['key']), item):
            raise ValueError('上傳後物件核對失敗')
    return row['photo_id']


def run(manifest, config_path=None, dry_run=False, workers=4, client=None):
    manifest = outside_project(manifest)
    rows = load_manifest(manifest)
    for row in rows:
        validate_local(row)
    if dry_run:
        return {'photos': len(rows), 'objects': len(rows) * 3, 'dry_run': True}
    if not 1 <= workers <= 8:
        raise ValueError('並行數須為 1–8')
    config = r2_config(config_path)
    client = client or s3_client(config)
    receipt = dict(version=1, account_id=config['account_id'], bucket=config['bucket'],
                   manifest_sha256=digest(manifest), photos=[], failures=[])
    receipt_path = manifest.with_suffix('.upload.json')
    # Receipt never grants import by itself; PHP independently rechecks R2.
    with ThreadPoolExecutor(max_workers=workers) as executor:
        jobs = {executor.submit(upload_one, client, config['bucket'], row): row for row in rows}
        for job in as_completed(jobs):
            row = jobs[job]
            try:
                receipt['photos'].append(job.result())
            except Exception as exc:
                receipt['failures'].append(dict(photo_id=row['photo_id'], code=type(exc).__name__))
            receipt['photos'].sort()
            atomic_json(receipt_path, receipt)
    if receipt['failures']:
        raise ValueError('部分照片失敗，重跑相同命令可續傳；請查看 manifest.upload.json')
    return {'photos': len(rows), 'objects': len(rows) * 3, 'dry_run': False}


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--manifest', required=True)
    p.add_argument('--env-file')
    p.add_argument('--workers', type=int, default=4)
    p.add_argument('--dry-run', action='store_true')
    args = p.parse_args()
    try:
        result = run(args.manifest, args.env_file, args.dry_run, args.workers)
        print(f"{'DRY RUN：未連線／未上傳' if args.dry_run else '上傳核對完成'}：{result['photos']} 張／{result['objects']} 個物件")
    except Exception as exc:
        # AWS exceptions may include credentials, endpoints or signed requests.
        print(f'上傳未完成（{type(exc).__name__}）；不輸出機密或原始例外', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
