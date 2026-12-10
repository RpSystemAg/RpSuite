from __future__ import annotations
import codecs
import ctypes, ctypes.wintypes, json, os, signal, subprocess, threading, time, uuid
import hashlib
from pathlib import Path
from .db import Database
from .util import utc_ts

class ProcessProvider:
    EXEC_PREVIEW_BYTES=1024*1024
    def __init__(self,db:Database,state_dir:Path):
        self.db=db; self.state_dir=Path(state_dir); self.state_dir.mkdir(parents=True,exist_ok=True)
        self._live={};self._jobs={};self._watchers={};self._lock=threading.RLock();self._adopt_existing()
    def _pid_alive(self,pid):
        try:
            if os.name=='nt':
                SYNCHRONIZE=0x00100000;h=ctypes.windll.kernel32.OpenProcess(SYNCHRONIZE,False,int(pid))
                if not h:return False
                rc=ctypes.windll.kernel32.WaitForSingleObject(h,0);ctypes.windll.kernel32.CloseHandle(h);return rc==0x102
            os.kill(int(pid),0);return True
        except Exception:return False
    def _process_identity(self,pid):
        pid=int(pid)
        try:
            if os.name=='nt':
                PROCESS_QUERY_LIMITED_INFORMATION=0x1000
                h=ctypes.windll.kernel32.OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION,False,pid)
                if not h:return None
                try:
                    creation=ctypes.wintypes.FILETIME();exitft=ctypes.wintypes.FILETIME();kernel=ctypes.wintypes.FILETIME();user=ctypes.wintypes.FILETIME()
                    if not ctypes.windll.kernel32.GetProcessTimes(h,ctypes.byref(creation),ctypes.byref(exitft),ctypes.byref(kernel),ctypes.byref(user)):return None
                    token=(int(creation.dwHighDateTime)<<32)|int(creation.dwLowDateTime)
                    size=ctypes.wintypes.DWORD(32768);buf=ctypes.create_unicode_buffer(size.value)
                    exe=None
                    if ctypes.windll.kernel32.QueryFullProcessImageNameW(h,0,buf,ctypes.byref(size)):exe=os.path.normcase(os.path.abspath(buf.value))
                    return {'pid':pid,'creation_token':str(token),'executable':exe}
                finally:ctypes.windll.kernel32.CloseHandle(h)
            statp=Path(f'/proc/{pid}/stat')
            if statp.exists():
                raw=statp.read_text(errors='replace');end=raw.rfind(')');rest=raw[end+2:].split()
                start=rest[19] if len(rest)>19 else None
                try:exe=os.path.realpath(f'/proc/{pid}/exe')
                except Exception:exe=None
                return {'pid':pid,'creation_token':str(start) if start is not None else None,'executable':exe}
            # Fallback cannot safely distinguish PID reuse.
            return None
        except Exception:return None
    def _identity_matches(self,pid,metadata):
        expected=(metadata or {}).get('identity') if isinstance(metadata,dict) else None
        current=self._process_identity(pid)
        if not expected or not current:return False
        if str(expected.get('creation_token'))!=str(current.get('creation_token')):return False
        ee,ce=expected.get('executable'),current.get('executable')
        if ee and ce and os.path.normcase(os.path.abspath(ee))!=os.path.normcase(os.path.abspath(ce)):return False
        return True
    @staticmethod
    def _meta(raw):
        try:return json.loads(raw or '{}')
        except Exception:return {}
    def _adopt_existing(self):
        c=self.db.connect()
        for r in c.execute("SELECT * FROM processes WHERE status IN ('running','waiting_input','adopted')"):
            pid=int(r['pid'] or 0);meta=self._meta(r['metadata'])
            if not pid or not self._pid_alive(pid):c.execute("UPDATE processes SET status='crashed',ended_at=? WHERE process_id=?",(utc_ts(),r['process_id']))
            elif self._identity_matches(pid,meta):c.execute("UPDATE processes SET status='adopted',adopted=1 WHERE process_id=?",(r['process_id'],))
            else:c.execute("UPDATE processes SET status='orphaned_unverified',ended_at=? WHERE process_id=?",(utc_ts(),r['process_id']))
    def _popen_group_kwargs(self):
        if os.name=='nt':return {'creationflags':getattr(subprocess,'CREATE_NEW_PROCESS_GROUP',0)}
        return {'start_new_session':True}
    def spawn(self,command,cwd=None,env=None,shell=False,interactive=True):
        pid_id=str(uuid.uuid4());out=self.state_dir/f'{pid_id}.stdout.log';err=self.state_dir/f'{pid_id}.stderr.log'
        job=None
        p=None
        try:
            # Popen duplicates the redirected file handles into the child.
            # The agent does not need to retain separate writer handles.
            with out.open('ab',buffering=0) as fout, err.open('ab',buffering=0) as ferr:
                kwargs=dict(cwd=cwd,env={**os.environ,**(env or {})},shell=shell,stdin=subprocess.PIPE if interactive else subprocess.DEVNULL,stdout=fout,stderr=ferr,bufsize=0,**self._popen_group_kwargs())
                if os.name=='nt':
                    from .windows_exec_job import spawn
                    p,job=spawn(command,**kwargs)
                else:
                    p=subprocess.Popen(command,**kwargs)
            now=utc_ts();meta={'identity':self._process_identity(p.pid),'process_group':p.pid if os.name!='nt' else None}
            self.db.connect().execute("INSERT INTO processes(process_id,pid,command,cwd,status,started_at,stdin_capable,stdout_path,stderr_path,metadata) VALUES(?,?,?,?,?,?,?,?,?,?)",(pid_id,p.pid,json.dumps(command),cwd,'running',now,1 if interactive else 0,str(out),str(err),json.dumps(meta,separators=(',',':'))))
            stdin_lock=threading.Lock()
            t=threading.Thread(target=self._watch,args=(pid_id,p,out,err,stdin_lock,job),daemon=True,name='rp-process-'+pid_id[:8])
            with self._lock:
                self._live[pid_id]=(p,stdin_lock)
                if job:self._jobs[pid_id]=job
                self._watchers[pid_id]=t
            t.start()
        except BaseException:
            with self._lock:
                self._live.pop(pid_id,None);self._jobs.pop(pid_id,None);self._watchers.pop(pid_id,None)
            if p is not None:
                try:
                    if job:job.kill(p)
                    else:self._terminate_popen(p,True)
                finally:
                    if job:job.close()
                    if p.stdin:p.stdin.close()
            raise
        return self.status(pid_id)
    def _terminate_popen(self,p,force=False):
        if p.poll() is not None:return p.returncode
        try:
            if os.name=='nt':p.kill() if force else p.terminate()
            else:os.killpg(p.pid,signal.SIGKILL if force else signal.SIGTERM)
        except ProcessLookupError:pass
        try:return p.wait(timeout=10)
        except subprocess.TimeoutExpired:
            try:
                if os.name=='nt':p.kill()
                else:os.killpg(p.pid,signal.SIGKILL)
            except Exception:pass
            return p.wait(timeout=10)
    def _observe_exec_log(self, path, original):
        try:
            if not os.path.samestat(original, path.lstat()):
                return '', 0, False, None
            with path.open('rb') as log:
                before = os.fstat(log.fileno())
                if not os.path.samestat(original, before):
                    return '', 0, False, None
                # Read only the observed file size. A descendant may still
                # have an inherited output handle after the launched child exits.
                preview = log.read(min(self.EXEC_PREVIEW_BYTES, before.st_size))
                digest = hashlib.sha256(preview)
                remaining = before.st_size - len(preview)
                while remaining:
                    chunk = log.read(min(remaining, 256 * 1024))
                    if not chunk:
                        break
                    digest.update(chunk)
                    remaining -= len(chunk)
                after = os.fstat(log.fileno())
                current = path.lstat()
        except OSError:
            return '', 0, False, None

        size = before.st_size
        # Windows can report different ctimes for the open handle and path.
        # Check ctime on the handle and compare the remaining fields to the path.
        stable = (not remaining and bool(original.st_ino) and os.path.samestat(before, current)
                  and original.st_size == size == after.st_size == current.st_size
                  and before.st_mtime_ns == after.st_mtime_ns == current.st_mtime_ns
                  and before.st_ctime_ns == after.st_ctime_ns)
        return preview.decode(errors='replace'), size, size > len(preview), digest.hexdigest() if stable else None

    def exec(self,command,cwd=None,timeout=60,shell=False,env=None):
        started = time.monotonic()
        exec_id = f'exec-{uuid.uuid4()}'
        out = self.state_dir / f'{exec_id}.stdout.log'
        err = self.state_dir / f'{exec_id}.stderr.log'
        with out.open('wb', buffering=0) as fo, err.open('wb', buffering=0) as fe:
            kwargs = dict(cwd=cwd, env={**os.environ, **(env or {})}, shell=shell,
                          stdin=subprocess.DEVNULL, stdout=fo, stderr=fe, **self._popen_group_kwargs())
            if os.name == 'nt':
                from .windows_exec_job import execute
                process, return_code, timed_out = execute(command, timeout=max(.1, float(timeout)), **kwargs)
            else:
                process = subprocess.Popen(command, **kwargs)
                timed_out = False
                try:
                    return_code = process.wait(timeout=max(.1, float(timeout)))
                except subprocess.TimeoutExpired:
                    timed_out = True
                    return_code = self._terminate_popen(process, True)
            stdout_handle = os.fstat(fo.fileno())
            stderr_handle = os.fstat(fe.fileno())
        if os.name == 'nt':
            from .windows_exec_job import wait_logs_released
            wait_logs_released((out, err))
        stdout, stdout_bytes, stdout_truncated, stdout_sha256 = self._observe_exec_log(out, stdout_handle)
        stderr, stderr_bytes, stderr_truncated, stderr_sha256 = self._observe_exec_log(err, stderr_handle)
        effect = None
        if stdout_sha256 is not None and stderr_sha256 is not None:
            effect = {
                'kind': 'process_exit_and_logs', 'pid': process.pid,
                'return_code': return_code, 'timeout': timed_out,
                'stdout_bytes': stdout_bytes, 'stdout_sha256': stdout_sha256,
                'stderr_bytes': stderr_bytes, 'stderr_sha256': stderr_sha256,
            }
        return {
            'ok': not timed_out and return_code == 0, 'timeout': timed_out, 'return_code': return_code,
            'stdout': stdout, 'stdout_path': str(out), 'stdout_bytes': stdout_bytes, 'stdout_truncated': stdout_truncated,
            'stderr': stderr, 'stderr_path': str(err), 'stderr_bytes': stderr_bytes, 'stderr_truncated': stderr_truncated,
            'duration_ms': int((time.monotonic() - started) * 1000), 'process_effect': effect,
        }

    def _watch(self,id,p,out,err,stdin_lock,job):
        rc=None
        status='cleanup_failed'
        try:
            rc=p.wait()
            # Release stdin before waiting for descendants that may inherit it.
            with stdin_lock:
                if p.stdin:p.stdin.close()
            if job:
                job.finish()
                from .windows_exec_job import wait_logs_released
                wait_logs_released((out,err))
            status='completed' if rc==0 else 'crashed'
        finally:
            try:
                self.db.connect().execute("UPDATE processes SET status=?,ended_at=?,return_code=? WHERE process_id=?",(status,utc_ts(),rc,id))
            finally:
                # The watcher owns its thread-local SQLite connection.
                try:self.db.close_thread()
                finally:
                    if job:job.close()
                    with self._lock:self._live.pop(id,None);self._jobs.pop(id,None);self._watchers.pop(id,None)
    def stdin(self,id,data):
        with self._lock:
            item = self._live.get(id)
        if not item or item[0].stdin is None:
            raise RuntimeError('process_stdin_unavailable_after_restart_or_noninteractive')
        process, stdin_lock = item
        data_bytes = memoryview(data.encode('utf-8'))
        with stdin_lock:
            identity = self._process_identity(process.pid)
            pipe = process.stdin
            if pipe.closed or process.poll() is not None:
                raise RuntimeError('process_stdin_unavailable_after_restart_or_noninteractive')
            accepted = 0
            # The pipe is unbuffered. Each returned count reports the bytes
            # accepted by the OS, and short writes advance only that prefix.
            while accepted < len(data_bytes):
                remaining = data_bytes[accepted:]
                written = pipe.write(remaining)
                if written is None or not 0 < written <= len(remaining):
                    raise RuntimeError('process_stdin_incomplete_write')
                accepted += written
            pipe.flush()

        digest = hashlib.sha256(data_bytes[:accepted]).hexdigest()
        token = identity.get('creation_token') if identity else None
        effect = None
        if isinstance(token, str) and token:
            effect = {
                'kind': 'stdin_pipe_write', 'process_id': id, 'pid': process.pid,
                'creation_token': token, 'bytes': accepted, 'sha256': digest,
            }
        return {'ok': True, 'bytes': accepted, 'process_id': id, 'sha256': digest, 'process_effect': effect}
    def read(self,id,stream='stdout',offset=0,limit=1024*1024):
        r=self.db.connect().execute("SELECT * FROM processes WHERE process_id=?",(id,)).fetchone()
        if not r:raise KeyError(id)
        if stream not in ('stdout', 'stderr'):
            raise ValueError('invalid_process_stream')
        path = Path(r[f'{stream}_path'])
        offset = max(0, int(offset))
        limit = max(1, min(int(limit), 8 * 1024 * 1024))
        with path.open('rb') as log:
            log.seek(offset)
            data = log.read(limit)
            size = os.fstat(log.fileno()).st_size
            unread = offset + len(data) < size
            live = (r['status'] in ('running', 'adopted', 'waiting_input')
                    and self.status(id)['status'] in ('running', 'adopted', 'waiting_input'))
            decoder = codecs.getincrementaldecoder('utf-8')(errors='replace')
            text = decoder.decode(data, final=not (unread or live))
            pending = decoder.getstate()[0]
            consumed = len(data) - len(pending)
            if pending and not consumed and unread:
                # A byte limit smaller than one character must still advance
                # the cursor. Inspect at most three continuation bytes.
                while consumed == 0 and len(data) < 4:
                    following = log.read(1)
                    if not following:
                        break
                    data += following
                    text += decoder.decode(following, final=False)
                    consumed = len(data) - len(decoder.getstate()[0])
                if not live and consumed == 0 and offset + len(data) >= size:
                    text += decoder.decode(b'', final=True)
                    consumed = len(data)
        next_offset = offset + consumed
        return {'stream':stream,'offset':offset,'bytes':consumed,'text':text,'next_offset':next_offset,
                'total_bytes':size,'truncated':next_offset<size}
    def status(self,id):
        r=self.db.connect().execute("SELECT * FROM processes WHERE process_id=?",(id,)).fetchone()
        if not r:raise KeyError(id)
        d=dict(r);pid=int(d.get('pid') or 0);meta=self._meta(d.get('metadata'))
        with self._lock:live=self._live.get(id);job=self._jobs.get(id)
        attached = False
        if live:
            rc=live[0].poll()
            attached = live[0].stdin is not None and rc is None
            if rc is not None and job is None:d['status']='completed' if rc==0 else 'crashed'
        elif d['status'] in ('running','adopted','waiting_input') and pid:
            if not self._pid_alive(pid):
                self.db.connect().execute("UPDATE processes SET status='crashed',ended_at=? WHERE process_id=?",(utc_ts(),id));d['status']='crashed'
            elif not self._identity_matches(pid,meta):
                self.db.connect().execute("UPDATE processes SET status='pid_reused',ended_at=? WHERE process_id=?",(utc_ts(),id));d['status']='pid_reused'
        d['interactive_attached'] = attached
        return d
    def list(self):
        # A completed child may still have a watcher updating SQLite and holding
        # output handles. Reap that watcher before returning a terminal status.
        ids=[r['process_id'] for r in self.db.connect().execute('SELECT process_id FROM processes ORDER BY started_at DESC')]
        rows=[]
        for process_id in ids:
            state=self.status(process_id)
            if state['status'] in ('completed','crashed'):
                with self._lock:watcher=self._watchers.get(process_id)
                if watcher and watcher is not threading.current_thread():
                    watcher.join(timeout=12)
                state=self.status(process_id)
            rows.append(state)
        return rows
    def kill(self,id,force=False):
        st=self.status(id);pid=int(st.get('pid') or 0)
        with self._lock:item=self._live.get(id);job=self._jobs.get(id);watcher=self._watchers.get(id)
        if item:
            if job:job.kill(item[0])
            else:self._terminate_popen(item[0],force)
            if watcher and watcher is not threading.current_thread():
                watcher.join(timeout=12)
                if watcher.is_alive():raise RuntimeError('process_cleanup_not_completed')
            if self.status(id)['status']=='cleanup_failed':raise RuntimeError('process_cleanup_failed')
        elif st['status']=='adopted' and pid:
            meta=self._meta(st.get('metadata'))
            if not self._identity_matches(pid,meta):raise RuntimeError('process_identity_mismatch_pid_reuse')
            if os.name=='nt':subprocess.run(['taskkill','/PID',str(pid),'/T']+(['/F'] if force else []),capture_output=True,timeout=20)
            else:os.killpg(pid,signal.SIGKILL if force else signal.SIGTERM)
        elif st['status']=='cleanup_failed':
            raise RuntimeError('process_cleanup_failed')
        elif st['status'] in ('pid_reused','orphaned_unverified'):
            raise RuntimeError('process_identity_mismatch_pid_reuse')
        elif st['status'] in ('running','waiting_input'):
            raise RuntimeError('process_not_attached_or_identity_unverified')
        return {'ok':True,'process_id':id,'status':self.status(id)['status']}
