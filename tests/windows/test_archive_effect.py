import hashlib
import os
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest.mock import patch
import tarfile
import unittest
import zipfile

from rp_local_agent import archive_effect, sevenzip
from rp_local_agent.fs_provider import FilesystemProvider
from rp_local_agent.path_policy import RootPolicy


class ArchiveEffectTests(unittest.TestCase):
    def setUp(self):
        temporary = TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        self.fs = FilesystemProvider(RootPolicy((self.root,)))
        self.source = self.root / 'sorgentè'
        self.source.mkdir()
        (self.source / 'nested').mkdir()
        (self.source / 'nested' / 'hello.txt').write_bytes(b'original')
        (self.source / 'empty').mkdir()
        self.archive = self.root / 'fixture.archive'
        self.destination = self.root / 'out'

    def archive_args(self, format='zip'):
        return {'paths': [str(self.source)], 'destination': str(self.archive), 'format': format}

    def extract_args(self, **limits):
        return {'archive': str(self.archive), 'destination': str(self.destination), **limits}

    def test_receipts_for_zip_and_tar_round_trip(self):
        for format, extracted_format, count in (
            ('zip', 'zip', 2), ('tar', 'tar', 4),
            ('tar.gz', 'tar.gz', 4), ('tgz', 'tar.gz', 4),
        ):
            with self.subTest(format=format):
                args = self.archive_args(format)
                state = archive_effect.prepare(self.fs, 'local.fs.archive', args)
                result = self.fs.archive(**args)
                proof = archive_effect.verify(self.fs, 'local.fs.archive', args, result, state)
                self.assertIsNotNone(proof)
                self.assertEqual(proof['method'], 'local_exact_effect_v1')
                self.assertEqual(proof['format'], format)
                self.assertEqual(proof['request_destination'], args['destination'])
                self.assertEqual(proof['destination'], result['path'])
                self.assertEqual(proof['entry_count'], count)
                self.assertEqual(proof['expected_sha256'], proof['observed_sha256'])
                self.assertEqual(proof['archive_sha256'], hashlib.sha256(self.archive.read_bytes()).hexdigest())

                self.destination = self.root / ('out-' + format)
                args = self.extract_args(max_entries=20, max_total_bytes=1024, max_file_bytes=128)
                state = archive_effect.prepare(self.fs, 'local.fs.extract', args)
                result = self.fs.extract(**args)
                proof = archive_effect.verify(self.fs, 'local.fs.extract', args, result, state)
                self.assertIsNotNone(proof)
                self.assertEqual(proof['format'], extracted_format)
                self.assertEqual(proof['request_archive'], args['archive'])
                self.assertEqual(proof['archive_path'], str(self.archive))
                self.assertEqual(proof['archive_sha256'], hashlib.sha256(self.archive.read_bytes()).hexdigest())
                self.assertEqual(proof['destination'], result['root'])
                self.assertEqual(proof['entry_count'], count)
                self.assertEqual(proof['expected_sha256'], proof['observed_sha256'])
                self.assertEqual((proof['max_entries'], proof['max_total_bytes'], proof['max_file_bytes']), (20, 1024, 128))
                self.assertEqual((self.destination / self.source.name / 'nested' / 'hello.txt').read_bytes(), b'original')
                self.assertTrue((self.destination / self.source.name / 'empty').is_dir())

    def test_real_7z_receipts_and_member_named_like_archive(self):
        if not self.fs._seven_zip():
            self.skipTest('7-Zip executable unavailable')
        (self.source / self.archive.name).write_bytes(b'same basename')
        (self.source / 'zero.txt').touch()
        (self.source / 'nested' / 'aè.txt').write_bytes(b'unicode filename')
        args = self.archive_args('7z')
        state = archive_effect.prepare(self.fs, 'local.fs.archive', args)
        self.assertIsNotNone(state)
        result = self.fs.archive(**args)
        proof = archive_effect.verify(self.fs, 'local.fs.archive', args, result, state)
        self.assertIsNotNone(proof)
        self.assertEqual(proof['format'], '7z')
        self.assertEqual(proof['entry_count'], 7)
        pages = []
        offset = 0
        while offset is not None:
            page = self.fs.inspect_archive(self.archive, 2, offset=offset)
            pages.extend(page['entries'])
            offset = page['next_offset']
        self.assertEqual(len(pages), 7)
        self.assertIn(self.source.name+'/'+self.archive.name,
                      [row['path'].replace(chr(92), '/') for row in pages])
        args = self.extract_args(max_entries=20, max_total_bytes=1024, max_file_bytes=128)
        state = archive_effect.prepare(self.fs, 'local.fs.extract', args)
        self.assertIsNotNone(state)
        result = self.fs.extract(**args)
        proof = archive_effect.verify(self.fs, 'local.fs.extract', args, result, state)
        self.assertIsNotNone(proof)
        self.assertEqual(proof['format'], '7z')
        self.assertEqual((self.destination / self.source.name / self.archive.name).read_bytes(), b'same basename')
        self.assertEqual((self.destination / self.source.name / 'nested' / 'aè.txt').read_bytes(), b'unicode filename')
        self.assertTrue((self.destination / self.source.name / 'empty').is_dir())
        self.assertEqual((self.destination / self.source.name / 'zero.txt').read_bytes(), b'')
        (self.destination / self.source.name / 'nested' / 'hello.txt').write_bytes(b'changed!')
        self.assertIsNone(archive_effect.verify(self.fs, 'local.fs.extract', args, result, state))
        self.assertIsNone(archive_effect.prepare(self.fs, 'local.fs.extract', {**args, 'max_file_bytes': 3}))

    def test_7z_unsafe_member_names_and_case_colliding_parents(self):
        for name in ('../escape', '/absolute', 'x:stream', 'a/CON.txt', 'x/../y',
                     'x//y', 'x/dir.', '@listfile', 'x\x00z'):
            with self.subTest(name=name), self.assertRaises(ValueError):
                sevenzip.member_name(name)
        self.archive.write_bytes(sevenzip.MAGIC)
        rows = [{'path':'Folder/a', 'size':'1'}, {'path':'folder/b', 'size':'1'}]
        with self.assertRaisesRegex(ValueError, 'ambiguous_7z_parent'):
            sevenzip.members('unused', self.archive, (10,100,100), rows=rows)

    def test_real_7z_missing_empty_member_and_budget_do_not_overwrite(self):
        tool = self.fs._seven_zip()
        if not tool:
            self.skipTest('7-Zip executable unavailable')
        self.fs.archive(**self.archive_args('7z'))
        import time
        with self.assertRaisesRegex(ValueError, '7zip_empty_member_not_found'):
            sevenzip.read_member(tool, self.archive, 'not-present.txt', 0,
                                 deadline=time.monotonic()+10)
        self.destination.mkdir()
        sentinel = self.destination / 'sentinel.txt'
        sentinel.write_bytes(b'unchanged')
        with self.assertRaises(ValueError):
            self.fs.extract(str(self.archive), str(self.destination), max_file_bytes=1)
        self.assertEqual(list(self.destination.iterdir()), [sentinel])
        self.assertEqual(sentinel.read_bytes(), b'unchanged')

    def test_real_7z_corruption_fails_closed(self):
        if not self.fs._seven_zip():
            self.skipTest('7-Zip executable unavailable')
        self.fs.archive(**self.archive_args('7z'))
        raw = self.archive.read_bytes()
        self.archive.write_bytes(raw[:-8])
        self.assertIsNone(archive_effect.prepare(self.fs, 'local.fs.extract', self.extract_args()))

    def test_archive_rejects_changed_source_and_replacement(self):
        args = self.archive_args()
        state = archive_effect.prepare(self.fs, 'local.fs.archive', args)
        source_file = self.source / 'nested' / 'hello.txt'
        source_file.write_bytes(b'altered!')
        result = self.fs.archive(**args)
        self.assertIsNone(archive_effect.verify(self.fs, 'local.fs.archive', args, result, state))

        source_file.write_bytes(b'original')
        state = archive_effect.prepare(self.fs, 'local.fs.archive', args)
        result = self.fs.archive(**args)
        with zipfile.ZipFile(self.archive, 'w') as archive:
            archive.write(source_file, 'wrong.txt')
        result = self.fs.stat(self.archive)  # A current stat cannot substitute for manifest equality.
        self.assertIsNone(archive_effect.verify(self.fs, 'local.fs.archive', args, result, state))

    def test_archive_rejects_changed_request(self):
        other = self.root / self.source.name / 'second.txt'
        other.write_bytes(b'extra')
        args = {**self.archive_args(), 'paths': [str(self.source), str(other)]}
        state = archive_effect.prepare(self.fs, 'local.fs.archive', args)
        result = self.fs.archive(**args)
        self.assertIsNotNone(archive_effect.verify(self.fs, 'local.fs.archive', args, result, state))
        self.assertIsNone(archive_effect.verify(
            self.fs, 'local.fs.archive', {**args, 'paths': list(reversed(args['paths']))}, result, state,
        ))

    def test_extract_rejects_changed_output_even_at_same_size(self):
        self.fs.archive(**self.archive_args('tar'))
        args = self.extract_args()
        state = archive_effect.prepare(self.fs, 'local.fs.extract', args)
        result = self.fs.extract(**args)
        target = self.destination / self.source.name / 'nested' / 'hello.txt'
        target.write_bytes(b'changed!')
        self.assertIsNone(archive_effect.verify(self.fs, 'local.fs.extract', args, result, state))

    def test_extract_rejects_changed_input_even_with_identical_members(self):
        self.fs.archive(**self.archive_args())
        args = self.extract_args()
        state = archive_effect.prepare(self.fs, 'local.fs.extract', args)
        result = self.fs.extract(**args)
        with zipfile.ZipFile(self.archive, 'a') as archive:
            archive.comment = b'changed archive identity'
        self.assertIsNone(archive_effect.verify(self.fs, 'local.fs.extract', args, result, state))

    def test_extract_verifies_contents_independently_of_the_listing_limit(self):
        with zipfile.ZipFile(self.archive, 'w') as archive:
            archive.writestr('folder/a.txt', b'content')
        args = self.extract_args(max_entries=1)
        state = archive_effect.prepare(self.fs, 'local.fs.extract', args)
        self.assertIsNotNone(state)
        result = self.fs.extract(**args)
        self.assertTrue(result['truncated'])
        self.assertIsNotNone(archive_effect.verify(self.fs, 'local.fs.extract', args, result, state))
        self.assertIsNone(archive_effect.prepare(
            self.fs, 'local.fs.extract', {**args, 'max_file_bytes': 3},
        ))

    def test_preparation_refuses_truncated_tar_and_gzip(self):
        for format in ('tar', 'tar.gz'):
            with self.subTest(format=format):
                self.fs.archive(**self.archive_args(format))
                raw = self.archive.read_bytes()
                if format == 'tar':
                    # Leave all members and remove the two end-of-archive records.
                    raw = raw[:len(raw.rstrip(b'\x00'))]
                    end_of_member = (len(raw) + 511) // 512 * 512
                    raw = raw.ljust(end_of_member, b'\x00')
                else:
                    raw = raw[:-8]
                self.archive.write_bytes(raw)
                self.assertIsNone(archive_effect.prepare(self.fs, 'local.fs.extract', self.extract_args()))

    def test_empty_zip_creation_has_a_verified_manifest(self):
        empty = self.source / 'empty'
        args = {**self.archive_args(), 'paths': [str(empty)]}
        state = archive_effect.prepare(self.fs, 'local.fs.archive', args)
        result = self.fs.archive(**args)
        proof = archive_effect.verify(self.fs, 'local.fs.archive', args, result, state)
        self.assertIsNotNone(proof)
        self.assertEqual(proof['entry_count'], 1)
        with zipfile.ZipFile(self.archive) as content:
            self.assertEqual(content.namelist(), ['empty/'])
        self.fs.extract(str(self.archive), str(self.destination))
        self.assertTrue((self.destination / 'empty').is_dir())
        self.assertEqual(proof['observed_sha256'], proof['expected_sha256'])

    def test_bounded_reader_negative_zip64_probe_uses_file_seek_error(self):
        # Python 3.12 ZIP64 probing catches OSError for files too small
        # to contain the locator. A bounded reader must have that contract.
        with zipfile.ZipFile(self.archive, 'w'):
            pass
        with self.archive.open('rb') as stream:
            reader = archive_effect._BoundedArchiveReader(stream, self.archive.stat().st_size, known_size=True)
            with self.assertRaises(OSError):
                reader.seek(-42, os.SEEK_END)
            self.assertEqual(reader.tell(), 0)
            reader.seek(0)
            self.assertTrue(zipfile.is_zipfile(reader))
            with self.assertRaises((ValueError, OSError)):
                reader.seek(reader.end + 1)

    def test_empty_zip_and_tar_extraction_have_verified_manifests(self):
        for format, archive_writer in (('zip', zipfile.ZipFile), ('tar', tarfile.open)):
            with self.subTest(format=format):
                with archive_writer(self.archive, 'w'):
                    pass
                self.destination = self.root / format
                args = self.extract_args()
                state = archive_effect.prepare(self.fs, 'local.fs.extract', args)
                result = self.fs.extract(**args)
                proof = archive_effect.verify(self.fs, 'local.fs.extract', args, result, state)
                self.assertIsNotNone(proof)
                self.assertEqual(proof['entry_count'], 0)
                self.assertEqual(proof['format'], format)
                self.assertEqual(proof['expected_sha256'], hashlib.sha256(b'[]').hexdigest())
                self.assertEqual(proof['observed_sha256'], proof['expected_sha256'])
                self.assertTrue(self.destination.is_dir())

    def test_commented_empty_zip_binds_container_and_extracted_manifest(self):
        # A ZIP with a comment follows the end-record search path instead of
        # the no-comment shortcut, but both must prove the same empty output.
        proofs = []
        for comment in (b"customer fixture A", b"customer fixture B"):
            with zipfile.ZipFile(self.archive, 'w') as archive:
                archive.comment = comment
            self.destination = self.root / str(len(proofs))
            args = self.extract_args()
            state = archive_effect.prepare(self.fs, 'local.fs.extract', args)
            result = self.fs.extract(**args)
            proof = archive_effect.verify(self.fs, 'local.fs.extract', args, result, state)
            self.assertIsNotNone(proof)
            self.assertEqual(proof['entry_count'], 0)
            self.assertEqual(proof['archive_sha256'], hashlib.sha256(self.archive.read_bytes()).hexdigest())
            self.assertEqual(proof['observed_sha256'], hashlib.sha256(b'[]').hexdigest())
            self.assertEqual(list(self.destination.iterdir()), [])
            proofs.append(proof)
        self.assertNotEqual(proofs[0]['archive_sha256'], proofs[1]['archive_sha256'])
        self.assertEqual(proofs[0]['observed_sha256'], proofs[1]['observed_sha256'])

    def test_extract_allows_existing_entries_and_rejects_new_unexpected_entries(self):
        self.fs.archive(**self.archive_args())
        self.destination.mkdir()
        (self.destination / 'existing.txt').write_bytes(b'keep')
        args = self.extract_args()
        state = archive_effect.prepare(self.fs, 'local.fs.extract', args)
        result = self.fs.extract(**args)
        self.assertIsNotNone(archive_effect.verify(self.fs, 'local.fs.extract', args, result, state))
        (self.destination / 'unexpected.txt').write_bytes(b'extra')
        self.assertIsNone(archive_effect.verify(self.fs, 'local.fs.extract', args, result, state))

    def test_unsupported_format_and_unauthorized_destination_have_no_proof(self):
        with patch.object(self.fs, '_seven_zip', return_value=None):
            self.assertIsNone(archive_effect.prepare(self.fs, 'local.fs.archive', self.archive_args('7z')))
        args = {**self.archive_args(), 'destination': str(self.root.parent / self.archive.name)}
        self.assertIsNone(archive_effect.prepare(self.fs, 'local.fs.archive', args))


if __name__ == '__main__':
    unittest.main()
