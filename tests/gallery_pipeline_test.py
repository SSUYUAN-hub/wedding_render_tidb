"""Offline integrity, EXIF, retries and immutable object contract tests."""
import copy
import json
import shutil
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'docker' / 'gallery'))
from PIL import Image
from botocore.exceptions import ClientError
from gallery_common import (PROFILE, LEGACY_PROFILE, digest, keys_for, load_manifest,
                            validate_local, validate_row, write_immutable)
from prepare_photos import prepare
from upload_photos import upload_one, run


class FakeS3:
    def __init__(self):
        self.objects = {}
        self.puts = 0
        self.fail_kind = None

    def head_object(self, Bucket, Key):
        if Key not in self.objects:
            raise ClientError({'Error': {'Code': '404'}}, 'HeadObject')
        return self.objects[Key]

    def put_object(self, **args):
        self.puts += 1
        if self.fail_kind and self.fail_kind in args['Key']:
            raise ConnectionError('simulated interruption')
        if args['Key'] in self.objects:
            raise ClientError({'Error': {'Code': 'PreconditionFailed'}}, 'PutObject')
        self.objects[args['Key']] = dict(ContentLength=len(args['Body']), ContentType=args['ContentType'], Metadata=args['Metadata'])


class PipelineTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='gallery-ga1-test-')
        self.root = Path(self.temp.name)
        self.source, self.build = self.root / 'input', self.root / 'output'
        (self.source / '儀式').mkdir(parents=True)
        exif = Image.Exif(); exif[274] = 6; exif[270] = 'private metadata'
        Image.new('RGB', (120, 80), 'red').save(self.source / '儀式' / '01.jpg', exif=exif)
        shutil.copy2(self.source / '儀式' / '01.jpg', self.source / '儀式' / '02-renamed.jpg')
        Image.new('RGBA', (30, 20), (0, 255, 0, 100)).save(self.source / '儀式' / '03.png')
        self.before = {p: digest(p) for p in self.source.rglob('*') if p.is_file()}
        self.result = prepare(self.source, self.build, 1)
        self.rows = load_manifest(self.build / 'manifest.jsonl')

    def tearDown(self):
        for p, expected in self.before.items():
            if p.exists() and p.name != '03.png':
                self.assertEqual(digest(p), expected)
        self.temp.cleanup()

    def test_duplicate_orientation_and_metadata(self):
        self.assertEqual(self.result['photos'], 2)
        self.assertEqual(self.result['duplicates_skipped'], 1)
        row = self.rows[0]
        self.assertEqual((row['width'], row['height']), (80, 120))
        with Image.open(row['files']['preview']['path']) as image:
            self.assertEqual(image.size, (80, 120))  # never upscale
            self.assertFalse(image.getexif())
        for p, sha in self.before.items():
            self.assertEqual(digest(p), sha)

    def test_stable_rerun_and_new_photo(self):
        manifest = (self.build / 'manifest.jsonl').read_bytes()
        prepare(self.source, self.build, 1)
        self.assertEqual((self.build / 'manifest.jsonl').read_bytes(), manifest)
        Image.new('RGB', (70, 90), 'blue').save(self.source / '儀式' / '04.jpg')
        self.assertEqual(prepare(self.source, self.build, 1)['photos'], 3)

    def test_interruption_resume_no_reupload(self):
        client = FakeS3(); row = self.rows[0]; client.fail_kind = '/preview/'
        with self.assertRaises(ConnectionError):
            upload_one(client, 'test', row)
        self.assertEqual(len(client.objects), 2)
        client.fail_kind = None
        upload_one(client, 'test', row)
        self.assertEqual(len(client.objects), 3)
        puts = client.puts
        upload_one(client, 'test', row)
        self.assertEqual(client.puts, puts)

    def test_conflict_and_changed_source(self):
        client = FakeS3(); row = self.rows[0]
        upload_one(client, 'test', row)
        client.objects[row['files']['original']['key']]['Metadata'] = {'sha256': '0' * 64}
        with self.assertRaises(ValueError):
            upload_one(client, 'test', row)
        self.source.joinpath('儀式', '03.png').write_bytes(b'changed')
        with self.assertRaises(ValueError):
            validate_local(self.rows[1])

    def test_failure_keeps_old_manifest_and_rejects_bad_key(self):
        old = self.build.joinpath('manifest.jsonl').read_bytes()
        self.source.joinpath('儀式', '00.heic').write_bytes(b'unsupported')
        with self.assertRaises(ValueError):
            prepare(self.source, self.build, 1)
        self.assertEqual(self.build.joinpath('manifest.jsonl').read_bytes(), old)
        bad = copy.deepcopy(self.rows[0]); bad['files']['original']['key'] = '../other'
        self.build.joinpath('bad.jsonl').write_text(json.dumps(bad), encoding='utf-8')
        with self.assertRaises(ValueError):
            load_manifest(self.build / 'bad.jsonl')

    def test_dry_run_without_credentials_or_network(self):
        result = run(self.build / 'manifest.jsonl', dry_run=True)
        self.assertTrue(result['dry_run']); self.assertEqual(result['objects'], 6)
        self.assertFalse((self.build / 'manifest.upload.json').exists())

    def test_atomic_derivative_never_overwrites_conflict(self):
        target = self.root / 'immutable.webp'
        write_immutable(target, b'first')
        write_immutable(target, b'first')
        with self.assertRaises(ValueError):
            write_immutable(target, b'changed')
        self.assertEqual(target.read_bytes(), b'first')

    def test_full_resolution_preview_exceeds_old_limit_and_matches_q95(self):
        source = self.source / '儀式' / '04-large.png'
        image = Image.new('RGB', (2501, 32), 'navy')
        image.putpixel((20, 20), (255, 127, 0))
        image.save(source)
        prepare(self.source, self.build, 1)
        row = next(r for r in load_manifest(self.build / 'manifest.jsonl') if r['original_name'] == source.name)
        self.assertEqual(row['profile'], PROFILE)
        with Image.open(row['files']['preview']['path']) as preview:
            self.assertEqual(preview.size, image.size)
        with Image.open(row['files']['thumbnail']['path']) as thumbnail:
            self.assertEqual(max(thumbnail.size), 400)
        import io
        expected = io.BytesIO()
        image.save(expected, format='WEBP', quality=95, method=6, exif=b'', icc_profile=b'')
        self.assertEqual(Path(row['files']['preview']['path']).read_bytes(), expected.getvalue())
        self.assertEqual(digest(source), row['sha256'])

    def test_profile_compatibility_and_size_contract(self):
        row = copy.deepcopy(self.rows[0])
        row['preview_width'] -= 1
        with self.assertRaises(ValueError):
            validate_row(row)
        row = copy.deepcopy(self.rows[0]); row['profile'] = LEGACY_PROFILE
        keys = keys_for(row['album_id'], row['photo_id'], 'jpg', LEGACY_PROFILE)
        for kind in keys:
            row['files'][kind]['key'] = keys[kind]
        validate_row(row)
        row['profile'] = 'webp-unknown'
        with self.assertRaises(ValueError):
            validate_row(row)


if __name__ == '__main__':
    unittest.main()
