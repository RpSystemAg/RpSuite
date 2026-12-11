"""Actual filesystem confinement; all files are disposable synthetic data."""
import os
from pathlib import Path
import subprocess
import tempfile
import unittest
from rp_local_agent.fs_provider import FilesystemProvider
from rp_local_agent.path_policy import RootPolicy, PathPolicyError

class PathConfinementTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.base=Path(self.temp.name).resolve()
        self.root=self.base/'allowed';self.root.mkdir()
        self.outside=self.base/'outside';self.outside.mkdir()
        self.marker=self.outside/'marker.txt';self.marker.write_bytes(b'outside-original')
        self.fs=FilesystemProvider(RootPolicy.from_paths([self.root]))
    def test_copy_rejects_existing_destination_redirect_before_mutating(self):
        src=self.root/'source';src.mkdir()
        child=src/'nested';child.mkdir()
        (child/'marker.txt').write_bytes(b'fixture-copy')
        (src/'ordinary.txt').write_bytes(b'fixture-copy')
        dest=self.root/'destination';dest.mkdir()
        redirect=dest/'nested'
        if os.name=='nt':
            subprocess.run([os.environ['COMSPEC'],'/d','/c','mklink','/J',str(redirect),str(self.outside)],check=True,capture_output=True)
            self.addCleanup(redirect.rmdir)
        else:
            redirect.symlink_to(self.outside,target_is_directory=True)
            self.addCleanup(redirect.unlink)
        denied=False
        try:self.fs.copy(src,dest,overwrite=True)
        except PathPolicyError:denied=True
        self.assertEqual(self.marker.read_bytes(),b'outside-original','copy mutated a file outside the permitted root')
        self.assertFalse((dest/'ordinary.txt').exists(),'static invalid destination caused partial copy')
        self.assertTrue(denied,'destination redirect was not denied')

    def test_temp_workspace_rejects_path_prefix_before_mutating(self):
        before=set(self.outside.iterdir())
        for prefix in ('../outside/probe-',str(self.outside/'probe-'),'nested\\probe-','x:y','x\x00y',None,42,'x'*129):
            with self.subTest(prefix=prefix):
                denied=False
                try:self.fs.temp_workspace(prefix)
                except (PathPolicyError,ValueError):denied=True
                self.assertEqual(set(self.outside.iterdir()),before,'temporary workspace escaped permitted root')
                self.assertTrue(denied)
        from rp_local_agent.fs_effect import prepare,verify
        with self.assertRaises(ValueError):
            prepare(self.fs,'local.fs.temp_workspace',{'prefix':'../outside/probe-'})
        prepared=prepare(self.fs,'local.fs.temp_workspace',{'prefix':'qa-evidence-'})
        result=self.fs.temp_workspace('qa-evidence-')
        self.assertIsNotNone(verify(self.fs,'local.fs.temp_workspace',{'prefix':'qa-evidence-'},result,prepared))
        path=Path(result['path'])
        self.assertEqual(path.parent,self.root)
        self.assertTrue(path.is_dir() and path.name.startswith('qa-evidence-') and not any(path.iterdir()))

    def test_copy_valid_nested_directory_and_overwrite(self):
        src=self.root/'source';src.mkdir()
        (src/'nested').mkdir();(src/'nested/marker.txt').write_bytes(b'new')
        dest=self.root/'destination';dest.mkdir()
        (dest/'nested').mkdir();(dest/'nested/marker.txt').write_bytes(b'old')
        self.fs.copy(src,dest,overwrite=True)
        self.assertEqual((dest/'nested/marker.txt').read_bytes(),b'new')
        self.assertEqual((src/'nested/marker.txt').read_bytes(),b'new')
        self.assertEqual(self.marker.read_bytes(),b'outside-original')

if __name__=='__main__':unittest.main()
