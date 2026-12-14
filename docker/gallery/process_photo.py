"""Shared v2 photo encoder for the local importer and the private upload worker."""
import io
import json
import sys
import uuid
import warnings
from pathlib import Path
from PIL import Image, ImageCms, ImageOps
from gallery_common import (MEDIUM_EDGE, MEDIUM_QUALITY, MEDIUM_SPEC, PROFILE, atomic_json, digest, keys_for, medium_key,
                            outside_project, validate_row, write_immutable)

Image.MAX_IMAGE_PIXELS = 80_000_000
warnings.simplefilter('error', Image.DecompressionBombWarning)
FORMATS = {'JPEG': ('jpg', 'image/jpeg'), 'PNG': ('png', 'image/png'), 'WEBP': ('webp', 'image/webp')}


def process_photo(path, build, wedding_id, album_id, album_title, original_name=None, sort_order=0):
    path, build = outside_project(path), outside_project(build)
    if path.stat().st_size > 256 * 1024 * 1024:
        raise ValueError('來源過大')
    sha = digest(path)
    photo_id = str(uuid.uuid5(uuid.UUID(album_id), sha))
    with Image.open(path) as probe:
        if probe.format not in FORMATS or getattr(probe, 'n_frames', 1) != 1:
            raise ValueError('不支援格式或動畫')
        extension, mime = FORMATS[probe.format]
        probe.verify()
    with Image.open(path) as original:
        orientation = int(original.getexif().get(274, 1))
        stored_width, stored_height = original.size
        image = ImageOps.exif_transpose(original)
        image.load()
    # Release the decoded source before WebP encoding to bound worker memory.
    try:
        icc = image.info.get('icc_profile')
        if icc:
            converted = ImageCms.profileToProfile(image, ImageCms.ImageCmsProfile(io.BytesIO(icc)),
                ImageCms.createProfile('sRGB'), outputMode='RGBA' if 'A' in image.getbands() else 'RGB')
            image.close(); image = converted
        elif image.mode not in ('RGB', 'RGBA'):
            converted = image.convert('RGBA' if 'transparency' in image.info else 'RGB')
            image.close(); image = converted
        width, height = image.size
        keys = keys_for(album_id, photo_id, extension)
        keys['medium'] = medium_key(album_id, photo_id)
        files = {'original': dict(path=str(path), key=keys['original'], sha256=sha, size=path.stat().st_size, mime=mime)}
        sizes = {}
        for kind, edge, quality in [('thumbnail', 400, 80), ('medium', MEDIUM_EDGE, MEDIUM_QUALITY), ('preview', None, 95)]:
            derivative = image.copy() if edge else image
            if edge:
                derivative.thumbnail((edge, edge), Image.Resampling.LANCZOS)
            derivative.info.clear()
            sizes[kind] = derivative.size
            target = build / 'objects' / album_id / (f'{photo_id}-{MEDIUM_SPEC}-medium.webp' if kind == 'medium' else f'{photo_id}-{PROFILE}-{kind}.webp')
            if build not in target.resolve().parents:
                raise ValueError('產物目錄含外部連結')
            target.parent.mkdir(parents=True, exist_ok=True)
            data = io.BytesIO()
            derivative.save(data, format='WEBP', quality=quality, method=6, exif=b'', icc_profile=b'')
            content = data.getvalue()
            sha_derived = write_immutable(target, content)
            files[kind] = dict(path=str(target.resolve()), key=keys[kind], sha256=sha_derived, size=len(content), mime='image/webp')
            if derivative is not image:
                derivative.close()
        row = dict(version=1, profile=PROFILE, wedding_id=wedding_id, album_id=album_id, album_title=album_title,
            photo_id=photo_id, original_name=original_name or path.name, sha256=sha, mime_type=mime,
            width=width, height=height, stored_width=stored_width, stored_height=stored_height, source_orientation=orientation,
            thumbnail_width=sizes['thumbnail'][0], thumbnail_height=sizes['thumbnail'][1],
            preview_width=sizes['preview'][0], preview_height=sizes['preview'][1],
            medium_width=sizes['medium'][0], medium_height=sizes['medium'][1], taken_at=None, sort_order=sort_order, files=files)
        validate_row(row)
        if digest(path) != sha:
            raise ValueError('處理期間來源已改變')
        return row
    finally:
        image.close()


def make_medium(path, build, album_id, photo_id):
    """GA37 backfill: the same normalisation as process_photo, producing only the medium derivative."""
    path, build = outside_project(path), outside_project(build)
    with Image.open(path) as probe:
        if probe.format not in FORMATS or getattr(probe, 'n_frames', 1) != 1:
            raise ValueError('不支援格式或動畫')
        probe.verify()
    with Image.open(path) as original:
        image = ImageOps.exif_transpose(original)
        image.load()
    try:
        icc = image.info.get('icc_profile')
        if icc:
            converted = ImageCms.profileToProfile(image, ImageCms.ImageCmsProfile(io.BytesIO(icc)),
                ImageCms.createProfile('sRGB'), outputMode='RGBA' if 'A' in image.getbands() else 'RGB')
            image.close(); image = converted
        elif image.mode not in ('RGB', 'RGBA'):
            converted = image.convert('RGBA' if 'transparency' in image.info else 'RGB')
            image.close(); image = converted
        image.thumbnail((MEDIUM_EDGE, MEDIUM_EDGE), Image.Resampling.LANCZOS)
        image.info.clear()
        target = build / f'{photo_id}-{MEDIUM_SPEC}-medium.webp'
        build.mkdir(parents=True, exist_ok=True)
        data = io.BytesIO()
        image.save(data, format='WEBP', quality=MEDIUM_QUALITY, method=6, exif=b'', icc_profile=b'')
        content = data.getvalue()
        sha = write_immutable(target, content)
        return dict(path=str(target.resolve()), key=medium_key(album_id, photo_id), sha256=sha, size=len(content),
                    mime='image/webp', width=image.size[0], height=image.size[1])
    finally:
        image.close()


if __name__ == '__main__':
    if len(sys.argv) == 3 and sys.argv[1] == '--medium':
        try:
            request = json.loads(Path(sys.argv[2]).read_text(encoding='utf-8'))
            Image.MAX_IMAGE_PIXELS = 40_000_000
            result = make_medium(request['source'], request['output'], request['album_id'], request['photo_id'])
            atomic_json(Path(request['output']) / 'medium.json', result)
            print('OK')
        except Exception as error:
            print('Medium processing failed (' + type(error).__name__ + ')', file=sys.stderr)
            sys.exit(1)
        sys.exit(0)
    try:
        request = json.loads(Path(sys.argv[1]).read_text(encoding='utf-8'))
        Image.MAX_IMAGE_PIXELS = 40_000_000
        result = process_photo(request['source'], request['output'], request['wedding_id'], request['album_id'], request['album_title'], request['original_name'])
        if result['sha256'] != request['sha256']:
            raise ValueError('來源雜湊不一致')
        atomic_json(Path(request['output']) / 'manifest.jsonl', [result], lines=True)
        print('OK')
    except Exception as error:
        print('Photo processing failed (' + type(error).__name__ + ')', file=sys.stderr)
        sys.exit(1)
