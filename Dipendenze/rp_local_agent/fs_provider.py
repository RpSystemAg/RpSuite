from __future__ import annotations
import base64, fnmatch, hashlib, json, mimetypes, os, re, shutil, stat, subprocess, sys, tarfile, tempfile, uuid, zipfile
from contextlib import nullcontext
from itertools import islice
from pathlib import Path
from typing import Iterable
from .db import WATCH_PAGE_RECEIPT
from . import sevenzip
import time
from .path_policy import RootPolicy, PathPolicyError
from .util import atomic_write, canonical_hash, sha256_file, utc_ts


def file_write_bytes(data, binary=False):
    return bytes.fromhex(data) if binary else str(data).encode('utf-8')


def patch_content(original,old,new,count):
    text = original.decode('utf-8')
    # LF-only search blocks also match the line endings returned by older text readers.
    newline = r'(?:\r\n|\r|\n)'
    pattern = re.escape(old) if '\r' in old else newline.join(re.escape(part) for part in old.split('\n'))
    matcher = re.compile(pattern)
    occurrences = sum(1 for _ in matcher.finditer(text))
    if occurrences < count: raise ValueError(f'patch_match_missing:{occurrences}<{count}')
    default_ending = re.search(newline, text)
    def replace(match):
        if old == new:
            return match.group()
        if '\r' in new or '\n' not in new:
            return new
        ending = re.search(newline, match.group()) or default_ending
        return new.replace('\n', ending.group() if ending else '\n')
    out = matcher.sub(replace, text, count=max(0, count)) if count else text
    return out.encode('utf-8'), occurrences


class FilesystemProvider:
    def __init__(self, policy: RootPolicy, db=None): self.policy=policy; self.db=db
    def _p(self,path,write=False): return self.policy.resolve(path,for_write=write)
    def _directory(self, path):
        root = self._p(path)
        if not stat.S_ISDIR(root.stat().st_mode):
            raise NotADirectoryError(root)
        return root

    @staticmethod
    def _raise_walk_error(error):
        raise error

    @staticmethod
    def _file_version(snapshot):
        return (snapshot.st_dev, snapshot.st_ino, snapshot.st_size, snapshot.st_mtime_ns, snapshot.st_ctime_ns)

    def _confirm_file_version(self, path, stream, before):
        after = os.fstat(stream.fileno())
        try:
            current = path.stat()
        except FileNotFoundError as error:
            raise RuntimeError('local_file_changed_during_read') from error
        # Windows reports creation and change time differently on a path and
        # an open handle. Use ctime only to compare observations of one handle.
        original = self._file_version(before)
        if original != self._file_version(after) or original[:4] != self._file_version(current)[:4]:
            raise RuntimeError('local_file_changed_during_read')

    def read(self,path,offset=0,limit=1024*1024,encoding='utf-8',expected_sha256=None):
        p = self._p(path)
        offset = max(0, int(offset))
        limit = min(int(limit), 16 * 1024 * 1024)
        if encoding == 'base64':
            limit = min(limit, 32768)
        if limit <= 0:
            raise ValueError('file_read_requires_positive_byte_limit')
        if expected_sha256 is not None and (not isinstance(expected_sha256, str)
                or not re.fullmatch(r'[0-9a-fA-F]{64}', expected_sha256)):
            raise ValueError('file_snapshot_sha256_invalid')
        # Hash the same open file as the returned bytes, and reject concurrent
        # modification or replacement instead of certifying mismatched data.
        with p.open('rb') as stream:
            before = os.fstat(stream.fileno())
            size = before.st_size
            stream.seek(offset)
            data = stream.read(limit)
            text = None
            if encoding != 'base64':
                try:
                    text = data.decode(encoding)
                except UnicodeDecodeError as error:
                    incomplete = (offset + len(data) < size and error.end == len(data)
                                  and error.reason in ('unexpected end of data', 'truncated data'))
                    if incomplete and error.start > 0:
                        data = data[:error.start]
                        text = data.decode(encoding)
                    elif incomplete and error.start == 0:
                        # A one-byte page at the start of a multibyte character
                        # must advance by the whole character, not return hex.
                        # Read at most three additional bytes for UTF-8/UTF-16.
                        for _ in range(3):
                            following = stream.read(1)
                            if not following:
                                break
                            data += following
                            try:
                                text = data.decode(encoding)
                                break
                            except UnicodeDecodeError as retry:
                                if retry.end != len(data) or retry.reason not in ('unexpected end of data', 'truncated data'):
                                    break
                    if text is None:
                        data = data[:65536]
            stream.seek(0)
            digest = hashlib.file_digest(stream, 'sha256').hexdigest()
            self._confirm_file_version(p, stream, before)
        if expected_sha256 is not None and digest != expected_sha256.lower():
            raise RuntimeError('local_file_changed_during_read')
        end = offset + len(data)
        common = {'path': str(p), 'size': size, 'offset': offset, 'bytes': len(data),
                  'sha256': digest, 'page_sha256': hashlib.sha256(data).hexdigest(),
                  'truncated': end < size, 'next_offset': end if data and end < size else None}
        if common['next_offset'] is not None:
            common['next_arguments'] = {'path': str(p), 'offset': end, 'max_bytes': limit,
                                        'encoding': encoding, 'expected_sha256': digest}
        if encoding == 'base64':
            return {**common, 'binary': True, 'text': None, 'hex': None, 'encoding': 'base64',
                    'content': base64.b64encode(data).decode('ascii')}
        if text is not None and len(data) > limit:
            common['boundary_base64'] = base64.b64encode(data).decode('ascii')
        return {**common, 'binary': text is None, 'text': text, 'hex': data.hex() if text is None else None}

    def read_many(self, paths, start_index=0, max_bytes_per_file=4096, encoding='utf-8'):
        if (not isinstance(paths, list) or not 1 <= len(paths) <= 16
                or any(not isinstance(path, str) or not path.strip() or len(path) > 4096 for path in paths)):
            raise ValueError('read_many_requires_one_to_sixteen_paths')
        if type(start_index) is not int or not 0 <= start_index <= len(paths):
            raise ValueError('read_many_index_invalid')
        if type(max_bytes_per_file) is not int or not 1 <= max_bytes_per_file <= 8192:
            raise ValueError('read_many_byte_limit_invalid')
        if not isinstance(encoding, str) or not encoding:
            raise ValueError('read_many_encoding_invalid')
        budget = 48000
        items = []
        index = start_index
        while index < len(paths):
            path = paths[index]
            try:
                item = {'index': index, 'ok': True, 'file': self.read(path, limit=max_bytes_per_file, encoding=encoding)}
            except PathPolicyError:
                item = {'index': index, 'ok': False, 'error': 'path_denied'}
            except FileNotFoundError:
                item = {'index': index, 'ok': False, 'error': 'file_not_found'}
            except RuntimeError as error:
                if str(error) != 'local_file_changed_during_read':
                    raise
                item = {'index': index, 'ok': False, 'error': 'file_changed_during_read'}
            except (OSError, ValueError, LookupError):
                item = {'index': index, 'ok': False, 'error': 'file_read_failed'}
            encoded_size = len(json.dumps(item, ensure_ascii=False).encode('utf-8'))
            if encoded_size >= 48000:
                item = {'index': index, 'ok': False, 'error': 'result_exceeds_page_budget'}
                encoded_size = len(json.dumps(item))
            if encoded_size + 1 > budget:
                break
            items.append(item)
            budget -= encoded_size + 1
            index += 1
        return {'items': items, 'total': len(paths), 'complete': index == len(paths),
                'next_index': index if index < len(paths) else None}
    def write(self,path,data,binary=False,expected_sha256=None):
        p=self._p(path,True)
        if expected_sha256 is not None:
            current=sha256_file(p) if p.exists() else None
            if current!=expected_sha256: raise RuntimeError(f'precondition_sha_mismatch:{current}')
        b=file_write_bytes(data, binary)
        atomic_write(p,b); return self.stat(p)
    def append(self,path,data,binary=False):
        p=self._p(path,True); p.parent.mkdir(parents=True,exist_ok=True)
        b=bytes.fromhex(data) if binary else str(data).encode('utf-8')
        with open(p,'ab') as f: f.write(b); f.flush(); os.fsync(f.fileno())
        return self.stat(p)
    def patch(self,path,old,new,count=1,expected_sha256=None):
        p=self._p(path,True)
        original = p.read_bytes()
        if expected_sha256 is not None and hashlib.sha256(original).hexdigest() != expected_sha256:
            raise RuntimeError('precondition_sha_mismatch')
        updated, occurrences = patch_content(original,old,new,count)
        if updated != original:
            if expected_sha256 is not None and sha256_file(p) != expected_sha256:
                raise RuntimeError('precondition_sha_mismatch')
            atomic_write(p, updated)
        return {'matches_before': occurrences, **self.stat(p)}
    def _safe_walk(self,root,*,strict=False):
        root=self._p(root)
        for cur,dirs,files in os.walk(root,topdown=True,followlinks=False,onerror=self._raise_walk_error):
            cp=self._p(cur); safe_dirs=[]; safe_files=[]
            for name in dirs:
                q=cp/name
                if strict:self._p(q)
                if strict or self._safe(q): safe_dirs.append(name)
            dirs[:]=safe_dirs
            for name in files:
                q=cp/name
                if strict:self._p(q)
                if strict or self._safe(q): safe_files.append(name)
            yield cp,list(safe_dirs),safe_files
    def _copy_tree_safe_to(self,src,dst):
        src=self._p(src); dst=self._p(dst,True)
        # Reject any pre-existing unsafe destination before copying any file.
        # Validate all nested directories AND files, not just the root.
        for cp,dirs,files in self._safe_walk(src,strict=True):
            td=self._p(dst/cp.relative_to(src),True)
            for name in dirs+files:self._p(td/name,True)
        self._p(dst,True).mkdir(parents=True,exist_ok=True)
        for cp,dirs,files in self._safe_walk(src,strict=True):
            td=self._p(dst/cp.relative_to(src),True)
            td.mkdir(parents=True,exist_ok=True)
            for name in dirs:self._p(td/name,True).mkdir(parents=True,exist_ok=True)
            for name in files:
                shutil.copy2(self._p(cp/name),self._p(td/name,True))
        return dst
    @staticmethod
    def _within(child,parent):
        try:return os.path.commonpath([str(child),str(parent)])==str(parent)
        except ValueError:return False
    def copy(self,src,dst,overwrite=False):
        s=self._p(src); d=self._p(dst,True)
        if s.is_dir() and self._within(d,s): raise PathPolicyError('copy_destination_inside_source')
        if d.exists() and not overwrite: raise FileExistsError(d)
        d.parent.mkdir(parents=True,exist_ok=True)
        if s.is_dir():
            if d.exists() and not d.is_dir(): self.delete(d,recursive=True)
            self._copy_tree_safe_to(s,d)
        else:
            if d.exists() and d.is_dir(): raise IsADirectoryError(d)
            shutil.copy2(s,d)
        return self.stat(d)
    def move(self,src,dst,overwrite=False):
        s=self._p(src,True); d=self._p(dst,True)
        source_stat = s.stat()
        source_path = Path(os.path.realpath(s))
        destination_path = Path(os.path.realpath(d))
        destination_exists = d.exists()
        if source_path == destination_path or (destination_exists and d.samefile(s)):
            raise ValueError('move_destination_equals_source')
        if stat.S_ISDIR(source_stat.st_mode) and destination_path.is_relative_to(source_path):
            raise ValueError('move_destination_inside_source')
        if overwrite and source_path.is_relative_to(destination_path):
            raise ValueError('move_source_inside_destination')
        if destination_exists and not overwrite: raise FileExistsError(d)
        d.parent.mkdir(parents=True,exist_ok=True)
        if overwrite and d.exists(): self.delete(d,recursive=True)
        os.replace(s,d) if s.parent==d.parent else shutil.move(str(s),str(d))
        return self.stat(d)
    def delete(self,path,recursive=False):
        p=self._p(path,True)
        if p.is_dir():
            if recursive: shutil.rmtree(p)
            else: p.rmdir()
        else: p.unlink()
        return {'ok':True,'path':str(p)}
    def mkdir(self,path,parents=True):
        p=self._p(path,True); p.mkdir(parents=parents,exist_ok=True); return self.stat(p)
    def cleanup_empty(self,path,remove_zero_byte_files=True,remove_empty_dirs=True):
        root=self._p(path,True); removed_files=[]; removed_dirs=[]
        if not root.is_dir(): raise NotADirectoryError(root)
        for cur,dirs,files in os.walk(root,topdown=False,followlinks=False):
            cp=Path(cur)
            for name in files:
                q=cp/name
                try: rq=self._p(q,True)
                except PathPolicyError: continue
                if remove_zero_byte_files and rq.stat().st_size==0:
                    rq.unlink(); removed_files.append(str(rq))
            for name in dirs:
                q=cp/name
                try: rq=self._p(q,True)
                except PathPolicyError: continue
                if remove_empty_dirs:
                    try: rq.rmdir(); removed_dirs.append(str(rq))
                    except OSError: pass
        return {'ok':True,'root':str(root),'removed_zero_byte_files':removed_files,'removed_empty_directories':removed_dirs,'removed_count':len(removed_files)+len(removed_dirs)}
    def stat(self,path):
        p = self._p(path)
        snapshot = p.stat()
        kind = 'dir' if stat.S_ISDIR(snapshot.st_mode) else 'file'
        digest = mime = None
        if stat.S_ISREG(snapshot.st_mode):
            with p.open('rb') as stream:
                opened = os.fstat(stream.fileno())
                if self._file_version(snapshot)[:4] != self._file_version(opened)[:4]:
                    raise RuntimeError('local_file_changed_during_read')
                digest = hashlib.file_digest(stream, 'sha256').hexdigest()
                self._confirm_file_version(p, stream, opened)
            mime = mimetypes.guess_type(p.name)[0]
        return {'path': str(p), 'name': p.name, 'kind': kind, 'size': snapshot.st_size,
                'mtime_ns': snapshot.st_mtime_ns, 'sha256': digest, 'mime': mime}
    def tree(self,path,max_depth=4,max_entries=5000):
        max_depth=max(0,min(int(max_depth),64));max_entries=max(1,min(int(max_entries),50000))
        root=self._directory(path); out=[]; base_depth=len(root.parts)
        for cur,dirs,files in os.walk(root,followlinks=False,onerror=self._raise_walk_error):
            cp=self._p(cur); depth=len(cp.parts)-base_depth
            dirs[:]=[name for name in dirs if self._safe(cp/name)]
            if depth>=max_depth: dirs[:]=[]
            for name in sorted(dirs+files):
                q=cp/name
                try: rq=self._p(q)
                except PathPolicyError: continue
                if len(out)>=max_entries:return {'root':str(root),'entries':out,'truncated':True}
                out.append({'path':str(rq.relative_to(root)),'kind':'dir' if q.is_dir() else 'file'})
        return {'root':str(root),'entries':out,'truncated':False}
    def search(self,path,glob='*',content=None,max_results=1000,max_file_bytes=2*1024*1024,regex=False):
        max_results=max(1,min(int(max_results),10000));max_file_bytes=max(1,min(int(max_file_bytes),64*1024*1024))
        root=self._directory(path); out=[]
        rx=re.compile(content) if content and regex else None
        for cur,dirs,files in os.walk(root,followlinks=False,onerror=self._raise_walk_error):
            cp=Path(cur)
            # validate dirs before descending; reject symlink/reparse traversal.
            dirs[:]=[d for d in dirs if self._safe(cp/d)]
            for n in files:
                q=cp/n
                if not fnmatch.fnmatch(n,glob) or not self._safe(q): continue
                item={'path':str(q),'relative':str(q.relative_to(root))}
                if content is not None:
                    try:
                        if q.stat().st_size>max_file_bytes: continue
                        txt=q.read_text(errors='replace')
                    except Exception: continue
                    if rx:
                        m=rx.search(txt)
                        if not m: continue
                        item['match']={'start':m.start(),'end':m.end(),'text':m.group(0)[:500]}
                    else:
                        pos=txt.find(content)
                        if pos<0: continue
                        item['match']={'start':pos,'text':txt[pos:pos+500]}
                if len(out)>=max_results:return {'results':out,'truncated':True}
                out.append(item)
        return {'results':out,'truncated':False}
    def _safe(self,p):
        try:self._p(p);return True
        except PathPolicyError:return False
    def hash(self,path,algorithm='sha256'):
        p = self._p(path)
        with p.open('rb') as stream:
            before = os.fstat(stream.fileno())
            digest = hashlib.file_digest(stream, algorithm).hexdigest()
            self._confirm_file_version(p, stream, before)
        return {'path': str(p), 'algorithm': algorithm, 'digest': digest, 'size': before.st_size}
    def archive(self,paths,destination,format='zip'):
        dest=self._p(destination,True); dest.parent.mkdir(parents=True,exist_ok=True)
        srcs=[self._p(x) for x in paths]
        for src in srcs:
            if src.is_dir() and self._within(dest,src): raise PathPolicyError('archive_destination_inside_source')
        if format=='zip':
            with zipfile.ZipFile(dest,'w',zipfile.ZIP_DEFLATED) as z:
                for src in srcs:
                    if src.is_dir():
                        # Explicit validated walk: never serialize symlink/junction/reparse metadata.
                        for cp,dirs,files in self._safe_walk(src):
                            rel=cp.relative_to(src); arcdir=Path(src.name)/rel
                            if not dirs and not files:
                                z.writestr(arcdir.as_posix().rstrip('/')+'/',b'')
                            for name in files:
                                q=self._p(cp/name); z.write(q,arcname=str(Path(src.name)/q.relative_to(src)))
                    else:z.write(src,arcname=src.name)
        elif format in ('tar','tar.gz','tgz'):
            mode='w:gz' if format!='tar' else 'w'
            with tarfile.open(dest,mode) as t:
                for src in srcs:
                    if src.is_dir():
                        t.add(src,arcname=src.name,recursive=False)
                        for cp,dirs,files in self._safe_walk(src):
                            rel=cp.relative_to(src)
                            for name in dirs:
                                q=self._p(cp/name); t.add(q,arcname=str(Path(src.name)/q.relative_to(src)),recursive=False)
                            for name in files:
                                q=self._p(cp/name); t.add(q,arcname=str(Path(src.name)/q.relative_to(src)),recursive=False)
                    else:t.add(src,arcname=src.name,recursive=False)
        elif format=='7z':
            seven=self._seven_zip()
            if not seven: raise RuntimeError('7zip_tool_unavailable')
            names=[sevenzip.member_name(src.name) for src in srcs]
            if not names or len(names)!=len({name.casefold() for name in names}):
                raise ValueError('7z_duplicate_or_empty_sources')
            if dest in srcs: raise PathPolicyError('archive_source_destination_overlap')
            with tempfile.TemporaryDirectory(prefix='.rp-7z-stage-', dir=str(dest.parent)) as folder:
                stage=Path(folder)/'inputs'
                stage.mkdir()
                archive=Path(folder)/'archive.7z'
                for src in srcs:
                    td=stage/src.name
                    if src.is_dir():
                        for current, dirs, files in os.walk(src,followlinks=False,onerror=self._raise_walk_error):
                            cp=self._p(current)
                            target=td/cp.relative_to(src)
                            target.mkdir(parents=True,exist_ok=True)
                            for name in dirs:
                                sevenzip.member_name(name)
                                self._p(cp/name)
                            for name in files:
                                sevenzip.member_name(name)
                                source=self._p(cp/name)
                                if not stat.S_ISREG(source.stat().st_mode):
                                    raise PathPolicyError('unsupported_7z_source_item')
                                shutil.copy2(source,target/name)
                    else:
                        if not stat.S_ISREG(src.stat().st_mode):
                            raise PathPolicyError('unsupported_7z_source_item')
                        shutil.copy2(src,td)
                # Disable solid grouping for bounded independent member reads.
                r=subprocess.run([seven,'a','-t7z','-ms=off','-y','-spd','--',str(archive),*names],
                                 cwd=str(stage),stdin=subprocess.DEVNULL,stdout=subprocess.DEVNULL,
                                 stderr=subprocess.DEVNULL,timeout=sevenzip.TIME_BUDGET)
                if r.returncode != 0: raise RuntimeError('7z_create_failed')
                sevenzip.members(seven,archive,(200000,8*1024**3,2*1024**3))
                os.replace(archive,self._p(dest,True))
        else: raise ValueError('unsupported_archive_format')
        return self.stat(dest)
    def extract(self,archive,destination,max_entries=100000,max_total_bytes=2*1024*1024*1024,max_file_bytes=512*1024*1024):
        a=self._p(archive); d=self._p(destination,True); d.mkdir(parents=True,exist_ok=True)
        max_entries=max(1,min(int(max_entries),200000));max_total_bytes=max(1,min(int(max_total_bytes),8*1024*1024*1024));max_file_bytes=max(1,min(int(max_file_bytes),2*1024*1024*1024))
        def safe_target(name):
            name=self._validate_archive_member(name.rstrip('/')) if str(name).rstrip('/') else ''
            if not name:return d
            target=d/name; t=self._p(target,True)
            if os.path.commonpath([str(d),str(t)])!=str(d): raise PathPolicyError('archive_traversal')
            return t
        def check_budget(entries):
            total=0;count=0
            for name,size in entries:
                count+=1;size=max(0,int(size or 0))
                if count>max_entries: raise ValueError('archive_entry_budget_exceeded')
                if size>max_file_bytes: raise ValueError('archive_file_budget_exceeded')
                total+=size
                if total>max_total_bytes: raise ValueError('archive_total_size_budget_exceeded')
            return count,total
        if zipfile.is_zipfile(a):
            with zipfile.ZipFile(a) as z:
                infos=z.infolist(); check_budget((i.filename,i.file_size) for i in infos)
                for info in infos:
                    target=safe_target(info.filename)
                    mode=(info.external_attr>>16)&0o170000
                    if mode==0o120000: raise PathPolicyError('archive_symlink_forbidden')
                    if info.is_dir(): target.mkdir(parents=True,exist_ok=True); continue
                    target.parent.mkdir(parents=True,exist_ok=True)
                    with z.open(info) as src, open(target,'wb') as dst: shutil.copyfileobj(src,dst,1024*1024)
        elif tarfile.is_tarfile(a):
            with tarfile.open(a) as t:
                members=[];total=0
                for m in t:
                    if len(members)>=max_entries: raise ValueError('archive_entry_budget_exceeded')
                    if m.size>max_file_bytes: raise ValueError('archive_file_budget_exceeded')
                    total+=max(0,int(m.size or 0))
                    if total>max_total_bytes: raise ValueError('archive_total_size_budget_exceeded')
                    if m.issym() or m.islnk() or m.isdev(): raise PathPolicyError('archive_link_or_device_forbidden')
                    safe_target(m.name);members.append(m)
            with tarfile.open(a) as t:
                byname={m.name:m for m in t}
                for prior in members:
                    m=byname[prior.name];target=safe_target(m.name)
                    if m.isdir():target.mkdir(parents=True,exist_ok=True)
                    elif m.isfile():
                        target.parent.mkdir(parents=True,exist_ok=True);src=t.extractfile(m)
                        if src:
                            with src, open(target,'wb') as dst:shutil.copyfileobj(src,dst,1024*1024)
        elif sevenzip.is_7z(a):
            seven=self._seven_zip()
            deadline=time.monotonic()+sevenzip.TIME_BUDGET
            limits=(max_entries,max_total_bytes,max_file_bytes)
            with a.open('rb') as stream:
                snapshot=os.fstat(stream.fileno())
                entries=sevenzip.members(seven,a,limits,deadline=deadline)
                # Check all destinations before writing any archive member.
                for raw,name,is_dir,size in entries:
                    target=safe_target(name)
                    if target == a or (target.exists() and target.is_dir() != is_dir):
                        raise PathPolicyError('7z_destination_type_or_archive_conflict')
                    for parent in target.parents:
                        if parent == d:
                            break
                        if parent.exists() and not parent.is_dir():
                            raise PathPolicyError('7z_destination_parent_conflict')
                with tempfile.TemporaryDirectory(prefix='.rp-7z-extract-',dir=str(d)) as folder:
                    temp=Path(folder)
                    for raw,name,is_dir,size in entries:
                        target=temp/name
                        if is_dir:
                            target.mkdir(parents=True,exist_ok=True)
                        else:
                            target.parent.mkdir(parents=True,exist_ok=True)
                            with target.open('xb') as output:
                                sevenzip.read_member(seven,a,raw,size,target=output,deadline=deadline)
                    self._confirm_file_version(a,stream,snapshot)
                    for raw,name,is_dir,size in entries:
                        target=safe_target(name)
                        if is_dir: target.mkdir(parents=True,exist_ok=True)
                        else:
                            target.parent.mkdir(parents=True,exist_ok=True)
                            os.replace(temp/name,target)
        else:
            seven=self._seven_zip(prefer_external=True)
            if not seven: raise ValueError('unsupported_archive_no_7zip_tool')
            entries=self._seven_list(a,max_entries+1)
            if len(entries)>max_entries: raise ValueError('archive_entry_budget_exceeded')
            check_budget((item.get('path',''),int(item.get('size') or 0)) for item in entries)
            for item in entries:
                name=item.get('path','');self._validate_archive_member(name)
                if item.get('symbolic_link') or item.get('hard_links'): raise PathPolicyError('archive_link_forbidden')
            temp=Path(tempfile.mkdtemp(prefix='.rp-7z-extract-',dir=str(d.parent)))
            try:
                r=subprocess.run([seven,'x','-y',f'-o{temp}',str(a)],capture_output=True,text=True,timeout=3600)
                if r.returncode not in (0,1): raise RuntimeError('7z_extract_failed:'+r.stderr[-1000:]+r.stdout[-1000:])
                for cur,dirs,files in os.walk(temp,topdown=True,followlinks=False):
                    cp=Path(cur)
                    for name in list(dirs)+list(files):
                        q=cp/name
                        if q.is_symlink(): raise PathPolicyError('archive_symlink_forbidden')
                        try:
                            st=q.lstat()
                            if os.name=='nt' and getattr(st,'st_file_attributes',0)&0x400: raise PathPolicyError('archive_reparse_forbidden')
                        except FileNotFoundError: raise PathPolicyError('archive_entry_changed_during_extract')
                for q in sorted(temp.rglob('*'),key=lambda x:(len(x.parts),str(x))):
                    rel=q.relative_to(temp);target=safe_target(str(rel))
                    if q.is_dir():target.mkdir(parents=True,exist_ok=True)
                    elif q.is_file():target.parent.mkdir(parents=True,exist_ok=True);shutil.copy2(q,target)
            finally:shutil.rmtree(temp,ignore_errors=True)
        return self.tree(d,max_depth=8,max_entries=min(max_entries,10000))
    def temp_workspace_parameters(self,prefix='rp-'):
        # mkdtemp accepts arbitrary path fragments as prefix, not merely names.
        # Never pass path separators, drive/stream delimiters or control chars.
        if (not isinstance(prefix,str) or len(prefix)>128
                or any(c in '<>:"/\\|?*' or ord(c)<32 for c in prefix)):
            raise ValueError('workspace_prefix_invalid')
        base=self.policy.roots[0] if self.policy.roots and not self.policy.full_access else Path(tempfile.gettempdir())
        return self._p(base,True),prefix
    def temp_workspace(self,prefix='rp-'):
        base,prefix=self.temp_workspace_parameters(prefix)
        p=Path(tempfile.mkdtemp(prefix=prefix,dir=self._p(base,True)))
        p=self._p(p,True)
        if p.parent!=base: raise PathPolicyError('workspace_outside_base')
        return {'path':str(p)}
    def _watch_snapshot(self, path, recursive=True, glob='*', max_entries=20000, *, allow_missing=False):
        root = self._p(path)
        rows = {}
        try:
            root_stat = root.stat()
        except FileNotFoundError:
            if allow_missing:
                return rows, False
            raise
        root_is_dir = stat.S_ISDIR(root_stat.st_mode)

        def add(relative, name, metadata):
            is_dir = stat.S_ISDIR(metadata.st_mode)
            if not is_dir and not fnmatch.fnmatch(name, glob):
                return True
            if len(rows) >= max_entries:
                return False
            rows[relative] = {
                'kind': 'dir' if is_dir else 'file',
                'size': metadata.st_size,
                'mtime_ns': metadata.st_mtime_ns,
            }
            return True

        add('.', root.name, root_stat)
        if not root_is_dir:
            return rows, False

        def add_child(child):
            try:
                resolved = self._p(child)
            except PathPolicyError:
                return True
            if not resolved.is_relative_to(root):
                return True
            return add(child.relative_to(root).as_posix(), resolved.name, resolved.stat())

        if recursive:
            for current, dirs, files in os.walk(root, followlinks=False, onerror=self._raise_walk_error):
                directory = Path(current)
                dirs[:] = [name for name in dirs if self._safe(directory / name)]
                for name in sorted(dirs + files):
                    if not add_child(directory / name):
                        return rows, True
        else:
            for child in sorted(root.iterdir()):
                if not add_child(child):
                    return rows, True
        return rows, False

    def watch_start(self, path, recursive=True, glob='*', max_entries=20000):
        if self.db is None:
            raise RuntimeError('persistent_watch_requires_database')
        if max_entries < 1:
            raise ValueError('watch_invalid_scan_limit')
        root = self._p(path)
        snapshot, truncated = self._watch_snapshot(root, recursive, glob, max_entries)
        if truncated:
            raise ValueError('watch_baseline_incomplete_increase_max_entries')
        watch_id = str(uuid.uuid4())
        now = utc_ts()
        self.db.connect().execute(
            "INSERT INTO file_watches(watch_id,root_path,recursive,glob_pattern,snapshot,"
            "snapshot_verified,status,created_at,updated_at) VALUES(?,?,?,?,?,1,'active',?,?)",
            (watch_id, str(root), int(bool(recursive)), str(glob),
             json.dumps(snapshot, separators=(',', ':'), sort_keys=True), now, now),
        )
        return {'ok': True, 'watch_id': watch_id, 'path': str(root), 'recursive': bool(recursive),
                'glob': str(glob), 'entries': len(snapshot), 'truncated': False}

    def watch_list(self):
        if self.db is None:
            raise RuntimeError('persistent_watch_requires_database')
        watches = self.db.connect().execute(
            "SELECT watch_id,root_path,recursive,glob_pattern,status,created_at,updated_at,"
            "snapshot_verified FROM file_watches WHERE status='active' ORDER BY created_at"
        )
        return [dict(row) | {'recursive': bool(row['recursive']),
                             'snapshot_verified': bool(row['snapshot_verified'])} for row in watches]

    def watch_poll(self, watch_id, max_events=2000, max_entries=20000, *, receipt_lease=None, wordpress_page=False):
        if self.db is None:
            raise RuntimeError('persistent_watch_requires_database')
        if max_entries < 1:
            raise ValueError('watch_invalid_scan_limit')
        limit = max(1, min(int(max_events), 10000))
        conn = self.db.connect()
        if receipt_lease is not None:
            _, cached = self._watch_poll_receipt(conn, receipt_lease, watch_id)
            if cached is not None:
                return cached
        # Scan without a SQLite write lock. Publish only if the watch has not changed.
        for _ in range(8):
            row = conn.execute('SELECT * FROM file_watches WHERE watch_id=?', (watch_id,)).fetchone()
            if row is None:
                raise KeyError(watch_id)
            if row['status'] != 'active':
                return {'ok': False, 'watch_id': watch_id, 'status': row['status'], 'events': []}
            if not row['snapshot_verified']:
                raise ValueError('watch_legacy_baseline_incomplete_or_unverified_recreate_watch')

            events = json.loads(row['pending_events'])
            snapshot = row['snapshot']
            if not events:
                before = json.loads(snapshot)
                after, truncated = self._watch_snapshot(
                    row['root_path'], bool(row['recursive']), row['glob_pattern'], max_entries, allow_missing=True,
                )
                if truncated:
                    raise ValueError('watch_scan_incomplete_increase_max_entries')
                for key in sorted(before.keys() - after.keys()):
                    events.append({'kind': 'deleted', 'path': key, 'before': before[key]})
                for key in sorted(after.keys() - before.keys()):
                    events.append({'kind': 'created', 'path': key, 'after': after[key]})
                for key in sorted(before.keys() & after.keys()):
                    if before[key] != after[key]:
                        events.append({'kind': 'modified', 'path': key, 'before': before[key], 'after': after[key]})
                snapshot = json.dumps(after, separators=(',', ':'), sort_keys=True)

            if wordpress_page:
                page_size = min(limit, 128)
                remaining_bytes = 65536
                for index, event in enumerate(events[:page_size]):
                    encoded_size = len(json.dumps(event, ensure_ascii=True, separators=(',', ':'))) + 1
                    if encoded_size > remaining_bytes:
                        page_size = index
                        break
                    remaining_bytes -= encoded_size
                if events and not page_size:
                    raise RuntimeError('watch_event_exceeds_wordpress_budget')
            else:
                page_size = limit
            now = utc_ts()
            result = {'ok': True, 'watch_id': watch_id, 'events': events[:page_size], 'event_count': len(events),
                      'truncated': len(events) > page_size, 'updated_at': now}
            pending = json.dumps(events[page_size:], separators=(',', ':'), sort_keys=True)
            with (self.db.tx() if receipt_lease is not None else nullcontext(conn)) as writable:
                if receipt_lease is not None:
                    objective_id, cached = self._watch_poll_receipt(writable, receipt_lease, watch_id)
                    if cached is not None:
                        return cached
                update = writable.execute(
                    "UPDATE file_watches SET snapshot=?,pending_events=?,updated_at=?,revision=revision+1 "
                    "WHERE watch_id=? AND status='active' AND revision=?",
                    (snapshot, pending, now, watch_id, row['revision']),
                )
                if update.rowcount:
                    if receipt_lease is not None:
                        writable.execute(
                            'INSERT INTO receipts(receipt_id,operation_id,objective_id,kind,payload,sha256,created_at) '
                            'VALUES(?,?,?,?,?,?,?)',
                            (str(uuid.uuid4()), receipt_lease[0], objective_id, WATCH_PAGE_RECEIPT,
                             json.dumps(result, separators=(',', ':')), canonical_hash(result), now),
                        )
                    return result
        raise RuntimeError('watch_poll_conflict_retry')

    @staticmethod
    def _watch_poll_receipt(conn, receipt_lease, watch_id):
        operation_id, token, fence = receipt_lease
        operation = conn.execute(
            "SELECT objective_id FROM operations WHERE operation_id=? AND lease_token=? AND fence_version=? "
            "AND opcode='local.fs.watch.poll' AND status='running' AND lease_expires_at>?",
            (operation_id, token, fence, utc_ts()),
        ).fetchone()
        if operation is None:
            raise RuntimeError('watch_poll_operation_lease_lost')
        stored = conn.execute('SELECT payload,sha256 FROM receipts WHERE operation_id=? AND kind=?',
                              (operation_id, WATCH_PAGE_RECEIPT)).fetchone()
        if stored is None:
            return operation['objective_id'], None
        page = json.loads(stored['payload'])
        if page['watch_id'] != watch_id or canonical_hash(page) != stored['sha256']:
            raise RuntimeError('watch_poll_receipt_mismatch')
        return operation['objective_id'], page

    def watch_stop(self,watch_id):
        if self.db is None: raise RuntimeError('persistent_watch_requires_database')
        cur=self.db.connect().execute("UPDATE file_watches SET status='stopped',updated_at=? WHERE watch_id=? AND status='active'",(utc_ts(),watch_id)); return {'ok':True,'watch_id':watch_id,'stopped':cur.rowcount==1}
    def _seven_zip(self, *, prefer_external=False):
        bundled=Path(__file__).resolve().parent.parent/'runtime'/'tools'/'7zip'
        bundled_tools=[str(bundled/'7za.exe'),str(bundled/'7zr.exe')] if os.name=='nt' else []
        candidates=[shutil.which('7z'),shutil.which('7zz'),shutil.which('7za')]
        if os.name=='nt':
            for base in (os.environ.get('ProgramFiles'),os.environ.get('ProgramFiles(x86)')):
                if base: candidates.append(str(Path(base)/'7-Zip'/'7z.exe'))
        candidates = ([os.environ.get('RPSUITE_7ZIP')] +
                      (candidates + bundled_tools if prefer_external else bundled_tools + candidates))
        return next((x for x in candidates if x and Path(x).is_file()),None)
    def _validate_archive_member(self,name):
        n=str(name).replace('\\','/')
        if not n or n.startswith('/') or n.startswith('//') or re.match(r'^[A-Za-z]:',n): raise PathPolicyError('absolute_archive_member')
        if any(part in ('','..') for part in n.split('/')): raise PathPolicyError('archive_traversal')
        return n
    def _seven_list(self,archive,max_entries=10000,*,offset=0):
        seven=self._seven_zip(prefer_external=not sevenzip.is_7z(archive))
        if not seven: raise RuntimeError('7zip_tool_unavailable')
        rows=sevenzip.listing(seven,archive)
        return rows[offset:offset+max_entries]
    def inspect_archive(self, archive, max_entries=10000, *, offset=0):
        path = self._p(archive)
        offset = min(max(0, int(offset)), sys.maxsize - 10001)
        limit = max(1, min(int(max_entries), 10000))
        end = offset + limit + 1
        tool = None
        if zipfile.is_zipfile(path):
            kind = 'zip'
            with zipfile.ZipFile(path) as file:
                rows = [{'path':entry.filename, 'size':entry.file_size, 'compressed_size':entry.compress_size,
                         'dir':entry.is_dir()} for entry in file.infolist()[offset:end]]
        elif tarfile.is_tarfile(path):
            kind = 'tar'
            with tarfile.open(path) as file:
                rows = [{'path':entry.name, 'size':entry.size, 'dir':entry.isdir(), 'link':entry.issym() or entry.islnk()}
                        for entry in islice(file, offset, end)]
        else:
            kind = '7z-compatible'
            tool = self._seven_zip(prefer_external=not sevenzip.is_7z(path))
            if not tool:
                raise ValueError('unsupported_archive_no_7zip_tool')
            rows = sevenzip.listing(tool,path)
            if sevenzip.is_7z(path):
                sevenzip.members(tool,path,(200000,8*1024**3,2*1024**3),rows=rows)
            rows = rows[offset:end]
            for entry in rows:
                self._validate_archive_member(entry.get('path', ''))
        more = len(rows) > limit
        result = {'format':kind, 'entries':rows[:limit], 'offset':offset, 'truncated':more,
                  'next_offset':offset + limit if more else None}
        if tool:
            result['tool'] = tool
        return result
