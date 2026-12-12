"""Contain synchronous Windows executions, including descendants, in a Job Object."""
import ctypes as c
from ctypes import wintypes as w
import subprocess
import time

k = c.WinDLL("kernel32", use_last_error=True)

def api(name, result, *args):
    fn = getattr(k, name)
    fn.restype = result
    fn.argtypes = args
    return fn

close = api("CloseHandle", w.BOOL, w.HANDLE)
create = api("CreateJobObjectW", w.HANDLE, c.c_void_p, w.LPCWSTR)
assign = api("AssignProcessToJobObject", w.BOOL, w.HANDLE, w.HANDLE)
terminate = api("TerminateJobObject", w.BOOL, w.HANDLE, w.UINT)
query = api("QueryInformationJobObject", w.BOOL, w.HANDLE, c.c_int, c.c_void_p, w.DWORD, c.c_void_p)
set_info = api("SetInformationJobObject", w.BOOL, w.HANDLE, c.c_int, c.c_void_p, w.DWORD)
snapshot = api("CreateToolhelp32Snapshot", w.HANDLE, w.DWORD, w.DWORD)
open_thread = api("OpenThread", w.HANDLE, w.DWORD, w.BOOL, w.DWORD)
resume = api("ResumeThread", w.DWORD, w.HANDLE)
thread_owner = api("GetProcessIdOfThread", w.DWORD, w.HANDLE)

class BasicLimit(c.Structure):
    _fields_ = [("PerProcessUserTimeLimit", c.c_longlong), ("PerJobUserTimeLimit", c.c_longlong),
                ("LimitFlags", w.DWORD), ("MinimumWorkingSetSize", c.c_size_t),
                ("MaximumWorkingSetSize", c.c_size_t), ("ActiveProcessLimit", w.DWORD),
                ("Affinity", c.c_size_t), ("PriorityClass", w.DWORD), ("SchedulingClass", w.DWORD)]

class ExtendedLimit(c.Structure):
    _fields_ = [("BasicLimitInformation", BasicLimit), ("IoInfo", c.c_ulonglong * 6),
                ("ProcessMemoryLimit", c.c_size_t), ("JobMemoryLimit", c.c_size_t),
                ("PeakProcessMemoryUsed", c.c_size_t), ("PeakJobMemoryUsed", c.c_size_t)]

class Accounting(c.Structure):
    _fields_ = [("times", c.c_longlong * 4), ("TotalPageFaultCount", w.DWORD),
                ("TotalProcesses", w.DWORD), ("ActiveProcesses", w.DWORD),
                ("TotalTerminatedProcesses", w.DWORD)]

class ThreadEntry(c.Structure):
    _fields_ = [("dwSize", w.DWORD), ("cntUsage", w.DWORD), ("th32ThreadID", w.DWORD),
                ("th32OwnerProcessID", w.DWORD), ("tpBasePri", w.LONG),
                ("tpDeltaPri", w.LONG), ("dwFlags", w.DWORD)]

first = api("Thread32First", w.BOOL, w.HANDLE, c.POINTER(ThreadEntry))
next_thread = api("Thread32Next", w.BOOL, w.HANDLE, c.POINTER(ThreadEntry))

def check(ok):
    if not ok:
        raise c.WinError(c.get_last_error())

def resume_initial_thread(pid):
    # Popen closes the primary thread handle; the suspended process has not
    # executed any user code. Refuse an ambiguous snapshot instead of resuming
    # arbitrary threads. Verify ownership again after opening the thread.
    snap = snapshot(4, 0)
    if snap == c.c_void_p(-1).value:
        raise c.WinError(c.get_last_error())
    ids = []
    try:
        entry = ThreadEntry()
        entry.dwSize = c.sizeof(entry)
        check(first(snap, c.byref(entry)))
        while True:
            if entry.th32OwnerProcessID == pid:
                ids.append(entry.th32ThreadID)
            entry.dwSize = c.sizeof(entry)
            if not next_thread(snap, c.byref(entry)):
                if c.get_last_error() != 18:  # ERROR_NO_MORE_FILES
                    raise c.WinError(c.get_last_error())
                break
    finally:
        close(snap)
    if len(ids) != 1:
        raise RuntimeError("windows_exec_initial_thread_ambiguous")
    thread = open_thread(0x0002 | 0x0800, False, ids[0])
    check(thread)
    try:
        if thread_owner(thread) != pid or resume(thread) != 1:
            raise RuntimeError("windows_exec_initial_thread_resume_failed")
    finally:
        close(thread)

def active(job):
    info = Accounting()
    check(query(job, 1, c.byref(info), c.sizeof(info), None))
    return info.ActiveProcesses

def wait_empty(job, deadline):
    while active(job):
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            return False
        time.sleep(min(.01, remaining))
    return True

open_process = api("OpenProcess", w.HANDLE, w.DWORD, w.BOOL, w.DWORD)
is_in_job = api("IsProcessInJob", w.BOOL, w.HANDLE, w.HANDLE, c.POINTER(w.BOOL))
wait_handle = api("WaitForSingleObject", w.DWORD, w.HANDLE, w.DWORD)
open_file = api("CreateFileW", w.HANDLE, w.LPCWSTR, w.DWORD, w.DWORD,
                c.c_void_p, w.DWORD, w.DWORD, w.HANDLE)

def member_handles(job):
    # JobObjectBasicProcessIdList uses pointer-sized process IDs. Hold handles
    # to the actual processes, rather than later killing/waiting reused PIDs.
    capacity = max(8, active(job) + 8)
    while True:
        class Pids(c.Structure):
            _fields_ = [("assigned", w.DWORD), ("listed", w.DWORD),
                        ("pids", c.c_size_t * capacity)]
        info = Pids()
        if query(job, 3, c.byref(info), c.sizeof(info), None):
            break
        if c.get_last_error() not in (122, 234):
            raise c.WinError(c.get_last_error())
        capacity = max(capacity * 2, info.assigned)
        if capacity > 65536:
            raise RuntimeError("windows_exec_job_member_limit")
    handles = []
    try:
        for pid in info.pids[:info.listed]:
            handle = open_process(0x00100000 | 0x1000, False, pid)
            if not handle:
                if c.get_last_error() == 87:
                    continue
                raise c.WinError(c.get_last_error())
            member = w.BOOL()
            try:
                check(is_in_job(handle, job, c.byref(member)))
                if member.value:
                    handles.append(handle)
                    handle = None
            finally:
                if handle:
                    close(handle)
        return handles
    except BaseException:
        for handle in handles:
            close(handle)
        raise

def terminate_and_wait(job, process):
    handles = member_handles(job)
    try:
        if active(job):
            check(terminate(job, 1))
        deadline = time.monotonic() + 10
        process.wait(timeout=max(0, deadline - time.monotonic()))
        for handle in handles:
            rc = wait_handle(handle, max(0, int((deadline - time.monotonic()) * 1000)))
            if rc == 0x102:
                raise RuntimeError("windows_exec_member_not_terminated")
            if rc != 0:
                raise c.WinError(c.get_last_error())
        if not wait_empty(job, deadline):
            raise RuntimeError("windows_exec_job_not_empty")
    finally:
        for handle in handles:
            close(handle)

def wait_logs_released(paths, timeout=10):
    # A signalled process/accounting count is not sufficient proof that
    # redirected file handles are released. Probe DELETE access and exclude
    # concurrent writers without deleting or modifying the evidence file.
    deadline = time.monotonic() + timeout
    for path in paths:
        while True:
            handle = open_file(str(path), 0x00010000, 0x1 | 0x4,
                               None, 3, 0x80, None)
            if handle != c.c_void_p(-1).value:
                close(handle)
                break
            error = c.get_last_error()
            if error not in (32, 33):
                raise c.WinError(error)
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                raise RuntimeError("windows_exec_log_handle_not_released") from c.WinError(error)
            time.sleep(min(.01, remaining))

def start(command, *, kill_on_close, **kwargs):
    job = create(None, None)
    check(job)
    process = None
    attached = False
    try:
        if kill_on_close:
            limits = ExtendedLimit()
            limits.BasicLimitInformation.LimitFlags = 0x2000
            check(set_info(job, 9, c.byref(limits), c.sizeof(limits)))
        flags = kwargs.pop("creationflags", 0) | 0x4
        process = subprocess.Popen(command, creationflags=flags, **kwargs)
        check(assign(job, int(process._handle)))
        attached = True
        resume_initial_thread(process.pid)
        return process, job
    except BaseException:
        try:
            if process is not None:
                if attached:
                    terminate_and_wait(job, process)
                elif process.poll() is None:
                    process.kill()
                    process.wait(timeout=10)
                if process.stdin:
                    process.stdin.close()
        finally:
            close(job)
        raise


def execute(command, *, timeout, **kwargs):
    process, job = start(command, kill_on_close=True, **kwargs)
    try:
        deadline = time.monotonic() + timeout
        timed_out = False
        try:
            process.wait(timeout=max(0, deadline - time.monotonic()))
            timed_out = not wait_empty(job, deadline)
        except subprocess.TimeoutExpired:
            timed_out = True
        if timed_out:
            terminate_and_wait(job, process)
        return process, process.returncode, timed_out
    except BaseException:
        terminate_and_wait(job, process)
        raise
    finally:
        close(job)


class SpawnJob:
    """Track an attached process tree without killing it on agent shutdown."""

    def __init__(self, handle):
        import threading
        self.handle = handle
        self.lock = threading.RLock()

    def finish(self):
        # The watcher must not publish terminal status while any descendant
        # can still write the logs. Release the mutex between checks so kill
        # can terminate the tree even if its original process already exited.
        while True:
            with self.lock:
                if self.handle is None:
                    return
                if not active(self.handle):
                    self.close()
                    return
            time.sleep(.025)

    def kill(self, process):
        with self.lock:
            if self.handle is not None:
                terminate_and_wait(self.handle, process)
            else:
                process.wait(timeout=10)

    def close(self):
        with self.lock:
            if self.handle is not None:
                close(self.handle)
                self.handle = None


def spawn(command, **kwargs):
    process, handle = start(command, kill_on_close=False, **kwargs)
    return process, SpawnJob(handle)
