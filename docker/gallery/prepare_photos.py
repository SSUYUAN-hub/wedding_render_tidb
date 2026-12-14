"""Create immutable derivatives and a deterministic JSONL manifest. Never write sources."""
import argparse
import io
import sys
import uuid
import warnings
from pathlib import Path

from PIL import Image, ImageCms, ImageOps
from gallery_common import (NAMESPACE, PROFILE, atomic_json, digest, keys_for,
                            outside_project, validate_row, write_immutable)
from process_photo import process_photo

Image.MAX_IMAGE_PIXELS = 80_000_000
warnings.simplefilter('error', Image.DecompressionBombWarning)
FORMATS = {'JPEG': ('jpg', 'image/jpeg'), 'PNG': ('png', 'image/png'), 'WEBP': ('webp', 'image/webp')}


def prepare(input_dir, output_dir, wedding_id, per_album=0):
    source, build = outside_project(input_dir), outside_project(output_dir)
    if not source.is_dir() or build == source or source in build.parents or build in source.parents:
        raise ValueError('來源及產物須為不互相包含的不同資料夾')
    if not 1 <= wedding_id <= 100000 or not 0 <= per_album <= 10000:
        raise ValueError('婚禮 ID 或樣本數不正確')
    build.mkdir(parents=True, exist_ok=True)
    records, skipped, errors, counts, seen = [], 0, [], {}, set()
    paths = sorted(source.rglob('*'), key=lambda p: p.as_posix().casefold())
    for path in paths:
        if not path.is_file() or path.suffix.lower() not in ('.jpg', '.jpeg', '.png', '.webp', '.heic', '.heif'):
            continue
        resolved = path.resolve()
        if source not in resolved.parents:
            errors.append({'source': str(path.relative_to(source)), 'code': 'OUTSIDE_SOURCE'})
            continue
        relative = path.relative_to(source)
        # Nested folders belong to their first source folder; root files form one album.
        title = relative.parts[0] if len(relative.parts) > 1 else source.name
        if per_album and counts.get(title, 0) >= per_album:
            continue
        try:
            if path.stat().st_size > 256 * 1024 * 1024:
                raise ValueError('來源超過 256 MB')
            sha = digest(path)
            aid = str(uuid.uuid5(NAMESPACE, f'{wedding_id}/{title}'))
            pid = str(uuid.uuid5(uuid.UUID(aid), sha))
            if (aid, sha) in seen:
                skipped += 1
                continue
            row=process_photo(resolved,build,wedding_id,aid,title,sort_order=counts.get(title,0))
            records.append(row)
            counts[title] = counts.get(title, 0) + 1
            seen.add((aid, sha))
        except Exception as exc:
            # Local report contains relative file names, never keys or exception details.
            errors.append({'source': str(relative), 'code': type(exc).__name__})
    atomic_json(build / 'prepare-failures.json', errors)
    # Do not replace a prior successful manifest with an incomplete run.
    if errors or not records:
        raise ValueError(f'準備未完成：失敗 {len(errors)} 張，請查看 prepare-failures.json；既有 manifest 未更動')
    atomic_json(build / 'manifest.jsonl', records, lines=True)
    return dict(photos=len(records), albums=len(counts), duplicates_skipped=skipped)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--input', required=True)
    parser.add_argument('--output', required=True)
    parser.add_argument('--wedding-id', type=int, default=1)
    parser.add_argument('--per-album', type=int, default=0, help='0=全部；樣本建議10')
    args = parser.parse_args()
    try:
        result = prepare(args.input, args.output, args.wedding_id, args.per_album)
        print(f"準備完成：{result['photos']} 張、{result['albums']} 本；略過同相簿重複 {result['duplicates_skipped']} 張")
    except Exception as exc:
        print(f'準備失敗（{type(exc).__name__}）；查看產物目錄的 prepare-failures.json', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
