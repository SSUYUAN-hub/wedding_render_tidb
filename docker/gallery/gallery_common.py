"""Shared manifest contract. No credentials or photo bytes belong in reports."""
import hashlib
import json
import os
import re
import tempfile
import uuid
from pathlib import Path

PROJECT_ROOT = Path(__file__).resolve().parents[2]
NAMESPACE = uuid.UUID('71bacde7-8ff5-4ab4-a51e-824d0353e068')
PROFILE = 'webp-v2-400q80-fullq95'
LEGACY_PROFILE = 'webp-v1-400q80-2400q90'
SUPPORTED_PROFILES = (PROFILE, LEGACY_PROFILE)
# GA37: optional grid-size derivative, independent of PROFILE so existing objects stay valid.
MEDIUM_SPEC = 'm2048q90'
MEDIUM_EDGE = 2048
MEDIUM_QUALITY = 90
HASH = re.compile(r'^[0-9a-f]{64}$')


def digest(path):
    h = hashlib.sha256()
    with Path(path).open('rb') as f:
        for block in iter(lambda: f.read(1024 * 1024), b''):
            h.update(block)
    return h.hexdigest()


def outside_project(path):
    resolved = Path(path).resolve()
    if resolved == PROJECT_ROOT or PROJECT_ROOT in resolved.parents:
        raise ValueError('照片、manifest、產物及金鑰須位於專案外')
    return resolved


def atomic_json(path, value, lines=False):
    path = Path(path)
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, name = tempfile.mkstemp(prefix='.gallery-', dir=path.parent)
    try:
        with os.fdopen(fd, 'w', encoding='utf-8', newline='\n') as f:
            if lines:
                for row in value:
                    f.write(json.dumps(row, ensure_ascii=False, sort_keys=True) + '\n')
            else:
                json.dump(value, f, ensure_ascii=False, sort_keys=True, indent=2)
            f.flush()
            os.fsync(f.fileno())
        os.replace(name, path)
    finally:
        if os.path.exists(name):
            os.unlink(name)


def write_immutable(path, content):
    """Publish complete bytes atomically without ever replacing an existing object."""
    path = Path(path)
    expected = hashlib.sha256(content).hexdigest()
    if path.exists():
        if digest(path) != expected:
            raise ValueError('既有衍生圖不同，禁止覆寫')
        return expected
    fd, temporary = tempfile.mkstemp(prefix='.gallery-image-', dir=path.parent)
    try:
        with os.fdopen(fd, 'wb') as f:
            f.write(content)
            f.flush()
            os.fsync(f.fileno())
        try:
            os.link(temporary, path)  # atomic no-replace publication on NTFS/Linux
        except FileExistsError:
            if digest(path) != expected:
                raise ValueError('同時處理產生不一致的衍生圖')
    finally:
        os.unlink(temporary)
    return expected


def valid_uuid(value):
    return str(uuid.UUID(value)) == value


def keys_for(album_id, photo_id, extension, profile=PROFILE):
    if profile not in SUPPORTED_PROFILES:
        raise ValueError('不支援的影像處理版本')
    return {
        'original': f'family-gallery/original/{album_id}/{photo_id}.{extension}',
        'thumbnail': f'family-gallery/thumbnail/{album_id}/{photo_id}-{profile}.webp',
        'preview': f'family-gallery/preview/{album_id}/{photo_id}-{profile}.webp',
    }


def medium_key(album_id, photo_id):
    return f'family-gallery/medium/{album_id}/{photo_id}-{MEDIUM_SPEC}.webp'


def load_manifest(path):
    path = outside_project(path)
    if path.stat().st_size > 64 * 1024 * 1024:
        raise ValueError('manifest 超過 64 MB 上限')
    rows = []
    seen = set()
    for line in path.read_text(encoding='utf-8-sig').splitlines():
        if not line.strip():
            continue
        row = json.loads(line)
        validate_row(row)
        identity = (row['album_id'], row['sha256'])
        if identity in seen:
            raise ValueError('manifest 含重複相簿與 SHA256')
        seen.add(identity)
        rows.append(row)
    if not rows or len(rows) > 10000:
        raise ValueError('manifest 須有 1–10000 張照片')
    return rows


def validate_row(row):
    if row.get('version') != 1 or row.get('profile') not in SUPPORTED_PROFILES:
        raise ValueError('不支援的 manifest 或影像處理版本')
    for name in ('album_id', 'photo_id'):
        if not isinstance(row.get(name), str) or not valid_uuid(row[name]):
            raise ValueError('UUID 格式錯誤')
    for name in ('wedding_id', 'width', 'height', 'preview_width', 'preview_height',
                 'thumbnail_width', 'thumbnail_height'):
        if type(row.get(name)) is not int or row[name] < 1 or row[name] > 100000:
            raise ValueError('婚禮 ID 或尺寸格式錯誤')
    if type(row.get('sort_order')) is not int or not 0 <= row['sort_order'] <= 2147483647:
        raise ValueError('排序格式錯誤')
    if row['profile'] == PROFILE and (row['preview_width'], row['preview_height']) != (row['width'], row['height']):
        raise ValueError('原尺寸預覽必須與轉正後原圖尺寸一致')
    if not HASH.fullmatch(row.get('sha256', '')):
        raise ValueError('SHA256 格式錯誤')
    for name, limit in (('album_title', 150), ('original_name', 255)):
        value = row.get(name)
        if not isinstance(value, str) or not 1 <= len(value) <= limit or any(ord(c) < 32 for c in value):
            raise ValueError('相簿名稱或檔名格式錯誤')
    if row['mime_type'] not in ('image/jpeg', 'image/png', 'image/webp'):
        raise ValueError('不支援的原圖 MIME')
    ext = {'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp'}[row['mime_type']]
    expected = keys_for(row['album_id'], row['photo_id'], ext, row['profile'])
    if 'medium' in row['files']:
        expected['medium'] = medium_key(row['album_id'], row['photo_id'])
        for name in ('medium_width', 'medium_height'):
            if type(row.get(name)) is not int or row[name] < 1 or row[name] > MEDIUM_EDGE:
                raise ValueError('中尺寸格式錯誤')
    if set(row['files']) != set(expected):
        raise ValueError('物件種類不符合規格')
    for kind in expected:
        item = row['files'][kind]
        if item['key'] != expected[kind] or not HASH.fullmatch(item['sha256']):
            raise ValueError('物件路徑或雜湊不符合規格')
        if type(item['size']) is not int or not 0 < item['size'] <= 256 * 1024 * 1024:
            raise ValueError('檔案大小不符合規格')
        if item['mime'] != (row['mime_type'] if kind == 'original' else 'image/webp'):
            raise ValueError('物件 MIME 不符合規格')
        outside_project(item['path'])
    if row['files']['original']['sha256'] != row['sha256']:
        raise ValueError('原圖雜湊不一致')


def validate_local(row):
    for item in row['files'].values():
        path = Path(item['path'])
        if path.stat().st_size != item['size'] or digest(path) != item['sha256']:
            raise ValueError('本機檔案與 manifest 不一致，停止上傳')


def r2_config(env_file):
    from dotenv import dotenv_values
    values = dotenv_values(outside_project(env_file), interpolate=False)
    # Explicit config only: never fall back to AWS ambient credentials or localhost.
    def required(key):
        value = os.environ.get(key, values.get(key))
        if not value or not value.strip():
            raise ValueError('缺少設定：' + key)
        return value.strip()
    account = required('R2_ACCOUNT_ID')
    bucket = required('R2_BUCKET')
    if not re.fullmatch(r'[a-f0-9]{32}', account):
        raise ValueError('R2_ACCOUNT_ID 格式錯誤')
    if not re.fullmatch(r'[a-z0-9][a-z0-9-]{1,61}[a-z0-9]', bucket):
        raise ValueError('R2_BUCKET 格式錯誤')
    config = dict(account_id=account, bucket=bucket, key=required('R2_ACCESS_KEY_ID'),
                  secret=required('R2_SECRET_ACCESS_KEY'))
    ca = os.environ.get('R2_CA_BUNDLE', values.get('R2_CA_BUNDLE'))
    if ca:
        ca = outside_project(ca)
        if not ca.is_file():
            raise ValueError('R2_CA_BUNDLE 憑證檔不存在')
        config['ca_bundle'] = str(ca)
    return config


def s3_client(config):
    import boto3
    from botocore.config import Config
    return boto3.client('s3', endpoint_url=f"https://{config['account_id']}.r2.cloudflarestorage.com",
                        region_name='auto', aws_access_key_id=config['key'],
                        aws_secret_access_key=config['secret'],
                        verify=config.get('ca_bundle', True),
                        config=Config(signature_version='s3v4', connect_timeout=10, read_timeout=60,
                                      retries={'mode': 'standard', 'total_max_attempts': 4},
                                      request_checksum_calculation='when_required',
                                      response_checksum_validation='when_required'))
