from pathlib import Path
import tempfile,hashlib,sys,unittest
from unittest.mock import patch
from rp_local_agent.fs_provider import FilesystemProvider
from rp_local_agent.path_policy import RootPolicy

class FileReadTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root=Path(self.temp.name)
        self.fs=FilesystemProvider(RootPolicy((self.root,)))
        self.file=self.root/'fixture.txt'

    def test_small_pages_keep_unicode_and_progress(self):
        text='\U0001f642\u00e8A\U0001f642B'
        raw=text.encode()
        self.file.write_bytes(raw)
        for limit in range(1,8):
            out=[];offset=0
            while offset is not None:
                page=self.fs.read(self.file,offset,limit)
                self.assertFalse(page['binary'])
                self.assertEqual(page['sha256'],hashlib.sha256(raw).hexdigest())
                self.assertEqual(page['bytes'],len(page['text'].encode()))
                out.append(page['text'])
                if page['next_offset'] is not None:
                    self.assertGreater(page['next_offset'],offset)
                offset=page['next_offset']
            self.assertEqual(''.join(out),text)

    def test_zero_page_rejected_not_silently_truncated(self):
        self.file.write_text('abc')
        with self.assertRaises(ValueError):
            self.fs.read(self.file,limit=0)

    def test_returned_cursor_cannot_follow_a_replaced_snapshot(self):
        self.file.write_bytes(b'old-page')
        first = self.fs.read(self.file, limit=4)
        cursor = dict(first['next_arguments'])
        cursor['limit'] = cursor.pop('max_bytes')
        self.assertEqual(self.fs.read(**cursor)['text'], 'page')
        self.file.write_bytes(b'new-page')
        with self.assertRaisesRegex(RuntimeError, 'local_file_changed_during_read'):
            self.fs.read(**cursor)

    def test_change_during_read_rejected_instead_of_wrong_hash(self):
        self.file.write_bytes(b'old')
        digest=hashlib.file_digest
        def changed(stream,algorithm):
            self.file.write_bytes(b'new long value')
            return digest(stream,algorithm)
        with patch('rp_local_agent.fs_provider.hashlib.file_digest',side_effect=changed):
            with self.assertRaisesRegex(RuntimeError,'local_file_changed_during_read'):
                self.fs.read(self.file,limit=1)

    def test_hash_rejects_file_changed_between_digest_and_path_observation(self):
        self.file.write_bytes(b'old')
        original_stat = Path.stat

        def changed(path, *args, **kwargs):
            if path == self.file:
                self.file.write_bytes(b'replacement bytes')
            return original_stat(path, *args, **kwargs)

        with patch.object(self.fs,'_p',return_value=self.file), patch.object(Path,'stat',changed):
            with self.assertRaisesRegex(RuntimeError,'local_file_changed_during_read'):
                self.fs.hash(self.file)

    def test_stat_rejects_file_changed_before_digest(self):
        self.file.write_bytes(b'old')
        original_stat = Path.stat
        observations = []

        def changed(path, *args, **kwargs):
            result = original_stat(path, *args, **kwargs)
            if path == self.file and not observations:
                observations.append(result)
                self.file.write_bytes(b'replacement bytes')
            return result

        with patch.object(self.fs,'_p',return_value=self.file), patch.object(Path,'stat',changed):
            with self.assertRaisesRegex(RuntimeError,'local_file_changed_during_read'):
                self.fs.stat(self.file)

    def test_utf16_boundary_retains_original_bytes(self):
        original = '🙂X'.encode('utf-16-le')
        self.file.write_bytes(original)
        first = self.fs.read(self.file, limit=1, encoding='utf-16-le')
        import base64
        self.assertEqual(first['text'], '🙂')
        self.assertEqual(first['next_offset'], 4)
        self.assertEqual(base64.b64decode(first['boundary_base64'], validate=True), original[:4])

    def test_batch_keeps_other_results_when_file_changes(self):
        self.file.write_text('one')
        second=self.root/'second.txt'
        second.write_text('two')
        actual=self.fs.read
        def read(path,*args,**kwargs):
            if Path(path)==self.file:
                raise RuntimeError('local_file_changed_during_read')
            return actual(path,*args,**kwargs)
        with patch.object(self.fs,'read',side_effect=read):
            page=self.fs.read_many([str(self.file),str(second)])
        self.assertTrue(page['complete'])
        self.assertEqual(page['items'][0]['error'],'file_changed_during_read')
        self.assertEqual(page['items'][1]['file']['text'],'two')

    def test_path_ctime_difference_is_not_a_file_change(self):
        from types import SimpleNamespace
        self.file.write_bytes(b'abc')
        actual=Path.stat
        def stat(path,*args,**kwargs):
            result=actual(path,*args,**kwargs)
            if path==self.file:
                return SimpleNamespace(st_dev=result.st_dev,st_ino=result.st_ino,
                    st_size=result.st_size,st_mtime_ns=result.st_mtime_ns,
                    st_ctime_ns=result.st_ctime_ns-100)
            return result
        with patch.object(Path,'stat',stat), patch.object(self.fs,'_p',return_value=self.file):
            self.assertEqual(self.fs.read(self.file,limit=1)['text'],'a')
