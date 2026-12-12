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

    def test_hardlink_cannot_alias_file_outside_restricted_root(self):
        alias=self.root/'alias.txt';os.link(self.marker,alias)
        # Read and in-place mutation both require confinement, not just a
        # lexical name under the permitted root.
        for method,args in ((self.fs.read,(alias,)),(self.fs.append,(alias,'changed'))):
            with self.subTest(method=method.__name__):
                with self.assertRaises(PathPolicyError):method(*args)
        self.assertEqual(self.marker.read_bytes(),b'outside-original')

    def test_desktop_output_root_cannot_be_redirected(self):
        from rp_local_agent.desktop_provider import DesktopProvider
        state=self.root/'desktop';state.mkdir()
        provider=DesktopProvider(state)
        redirect=state/'screenshots'
        if os.name=='nt':
            subprocess.run([os.environ['COMSPEC'],'/d','/c','mklink','/J',str(redirect),str(self.outside)],check=True,capture_output=True)
            self.addCleanup(redirect.rmdir)
        else:
            redirect.symlink_to(self.outside,target_is_directory=True)
            self.addCleanup(redirect.unlink)
        with self.assertRaises(PermissionError):provider._artifact_output('screenshots',None,'.png')
        self.assertEqual(set(self.outside.iterdir()),{self.marker})

    def test_full_access_roots_are_not_selected_by_request(self):
        from unittest.mock import patch
        with patch('rp_local_agent.path_policy._local_volume_roots',return_value=(self.root,)):
            policy=RootPolicy.from_paths([],full_access=True)
        allowed=self.root/'normal.txt';allowed.write_text('fixture')
        self.assertEqual(policy.resolve(allowed),allowed)
        with self.assertRaises(PathPolicyError):policy.resolve(self.marker)
        alias=self.root/'permitted-alias.txt';os.link(allowed,alias)
        # Explicit full access still permits ordinary hard links within
        # the configured local volume, unlike restricted mode.
        self.assertEqual(policy.resolve(alias).read_text(),'fixture')

    def test_create_missing_configured_root_without_expanding_scope(self):
        missing=self.root/'new-root'
        policy=RootPolicy.from_paths([missing])
        path=policy.resolve(missing/'nested'/'file.txt',for_write=True)
        self.assertEqual(path,missing/'nested'/'file.txt')
        path.parent.mkdir(parents=True)
        path.write_text('fixture')
        self.assertEqual(policy.resolve(path).read_text(),'fixture')
        with self.assertRaises(PathPolicyError):policy.resolve(self.root)
        with self.assertRaises(PathPolicyError):policy.resolve(self.outside)

    def test_desktop_output_ordinary_and_outside(self):
        from rp_local_agent.desktop_provider import DesktopProvider
        provider=DesktopProvider(self.root/'desktop')
        out=provider._artifact_output('screenshots',None,'.png')
        self.assertEqual(out.parent,self.root/'desktop'/'screenshots')
        self.assertEqual(out.suffix,'.png')
        self.assertTrue(out.parent.is_dir())
        with self.assertRaises(PermissionError):provider._artifact_output('screenshots',self.outside/'bad.png','.png')

    @unittest.skipUnless(os.name=='nt','Windows namespace semantics')
    def test_windows_special_names_are_rejected_before_io(self):
        # No access to devices or network shares is performed by this test.
        for name in ('ordinary.txt:alternate','ordinary.txt.','ordinary.txt ',
                     'NUL.txt','COM1.txt','LPT1.txt'):
            with self.subTest(name=name):
                with self.assertRaises(PathPolicyError):self.fs.policy.resolve(self.root/name,for_write=True)

    def test_copy_refuses_partial_source_with_blocked_child(self):
        src=self.root/'source';src.mkdir()
        (src/'ordinary.txt').write_bytes(b'copy')
        alias=src/'alias.txt';os.link(self.marker,alias)
        dest=self.root/'destination'
        with self.assertRaises(PathPolicyError):self.fs.copy(src,dest)
        self.assertFalse(dest.exists())
        self.assertEqual(self.marker.read_bytes(),b'outside-original')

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
