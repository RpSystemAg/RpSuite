"""Prepare and independently read back exact Local task effects."""
import hashlib
import json
import os
import struct

from . import archive_effect, fs_effect
from .fs_provider import file_write_bytes, patch_content

SUPPORTED=frozenset(("local.fs.mkdir","local.fs.delete","local.fs.patch",
                     "local.process.terminate","local.fs.watch.start","local.fs.watch.stop",
                     "local.shell.exec","local.process.write")) | fs_effect.SUPPORTED | archive_effect.SUPPORTED

def prepare(dispatcher, action, args):
    if action not in SUPPORTED:return None
    fs=dispatcher.fs
    if action in fs_effect.SUPPORTED:
        return fs_effect.prepare(fs, action, args)
    if action in archive_effect.SUPPORTED:
        return archive_effect.prepare(fs, action, args)
    if action == "local.shell.exec":
        return {"action": action, "execution_request_sha256": _execution_request_hash(args)}
    if action == "local.process.write":
        process = dispatcher.proc.status(args["process_id"])
        identity = dispatcher.proc._meta(process["metadata"]).get("identity") or {}
        payload = args.get("data", "").encode("utf-8")
        return {"action": action, "process_id": args["process_id"], "pid": process["pid"],
                "creation_token": identity.get("creation_token"), "bytes": len(payload),
                "sha256": hashlib.sha256(payload).hexdigest()}
    if action in ("local.fs.mkdir","local.fs.delete","local.fs.patch","local.fs.watch.start"):
        p=fs._p(args["path"],action!="local.fs.watch.start")
        state={"action":action,"request_path":str(args["path"]),"path":str(p)}
        if action=="local.fs.delete":
            state["preexisting"]=True
            p.lstat()
        if action=="local.fs.patch":
            with p.open("rb") as stream:
                before=os.fstat(stream.fileno());original=stream.read()
                fs._confirm_file_version(p,stream,before)
            digest=hashlib.sha256(original).hexdigest()
            if args.get("expected_sha256") is not None and args["expected_sha256"]!=digest:
                raise RuntimeError("precondition_sha_mismatch")
            updated,matches=patch_content(original,args["old"],args["new"],int(args.get("count",1)))
            state.update(before_sha256=digest,expected_sha256=hashlib.sha256(updated).hexdigest(),
                         old_sha256=hashlib.sha256(args["old"].encode()).hexdigest(),
                         new_sha256=hashlib.sha256(args["new"].encode()).hexdigest(),
                         count=int(args.get("count",1)),matches_before=matches)
        return state
    if action=="local.process.terminate":
        previous=dispatcher.proc.status(args["process_id"])
        return {"action":action,"process_id":args["process_id"],"pid":previous["pid"],
                "started_at":previous["started_at"]}
    return {"action":action,"watch_id":args["watch_id"]}

def _execution_request_hash(args):
    # Hash only the invocation fields understood by Dispatcher/ProcessProvider.
    env = args.get("env") or {}
    request = [
        args.get("argv"), args.get("command"), args.get("shell_name"), args.get("shell"), args.get("cwd"),
        struct.pack(">d", float(args.get("timeout", 60))).hex(),
        sorted(env.items()),
    ]
    encoded = json.dumps(request, ensure_ascii=False, separators=(",", ":"), allow_nan=False)
    return hashlib.sha256(encoded.encode()).hexdigest()


def effective_args(action,args,prepared):
    if action=="local.fs.patch" and prepared:
        return {**args,"expected_sha256":prepared["before_sha256"]}
    return args

def readback(dispatcher,action,args,result,prepared):
    if action not in SUPPORTED or not prepared or not isinstance(result,dict) or result.get("ok") is False:
        return None
    fs=dispatcher.fs
    if action in fs_effect.SUPPORTED:
        try:
            evidence = fs_effect.verify(fs, action, args, result, prepared)
        except (OSError, ValueError, RuntimeError, KeyError, TypeError):
            return None
        return {"method": "local_exact_effect_v1", "action": action, **evidence} if evidence else None
    if action in archive_effect.SUPPORTED:
        return archive_effect.verify(fs, action, args, result, prepared)
    proof = {"method": "local_exact_effect_v1", **prepared}
    if action == "local.shell.exec":
        observed = result.get("process_effect")
        if (not isinstance(observed, dict) or observed.get("kind") != "process_exit_and_logs"
                or observed.get("return_code") != 0 or observed.get("timeout") is not False
                or any(result.get(key) != observed.get(key) for key in ("stdout_bytes", "stderr_bytes"))):
            return None
        return {**proof, **observed}
    if action == "local.process.write":
        observed = result.get("process_effect")
        if (not isinstance(observed, dict) or observed.get("kind") != "stdin_pipe_write"
                or not prepared["creation_token"]
                or any(observed.get(key) != prepared[key]
                       for key in ("process_id", "pid", "creation_token", "bytes", "sha256"))
                or any(result.get(key) != prepared[key] for key in ("process_id", "bytes", "sha256"))):
            return None
        return {**proof, "kind": observed["kind"]}
    try:
        if action=="local.fs.mkdir":
            observed=dispatcher.execute("local.fs.stat",{"path":args["path"]})
            if observed["kind"]!="dir" or result.get("kind")!="dir" or observed["path"]!=prepared["path"] or result.get("path")!=observed["path"]:return None
            return {**proof,"kind":"dir","present":True}
        if action=="local.fs.delete":
            if result.get("path")!=prepared["path"] or result.get("ok") is not True:return None
            try:fs._p(args["path"],True).lstat()
            except FileNotFoundError:return {**proof,"present":False}
            return None
        if action=="local.fs.patch":
            observed=dispatcher.execute("local.fs.hash",{"path":args["path"]})
            if observed["path"]!=prepared["path"] or result.get("path")!=prepared["path"] or result.get("matches_before")!=prepared["matches_before"]:return None
            if observed["digest"]!=prepared["expected_sha256"] or result.get("sha256")!=observed["digest"]:return None
            return {**proof,"observed_sha256":observed["digest"]}
        if action=="local.process.terminate":
            observed=dispatcher.proc.status(args["process_id"])
            if any(observed[k]!=prepared[k] for k in ("process_id","pid","started_at")):return None
            if observed["status"] not in ("completed","crashed") or dispatcher.proc._pid_alive(observed["pid"]):return None
            if result.get("process_id")!=prepared["process_id"] or result.get("status")!=observed["status"]:return None
            return {**proof,"status":observed["status"],"alive":False}
        wid=result.get("watch_id")
        if not isinstance(wid,str) or not wid:return None
        row=fs.db.connect().execute("SELECT * FROM file_watches WHERE watch_id=?",(wid,)).fetchone()
        if row is None:return None
        if action=="local.fs.watch.start":
            if row["status"]!="active" or not row["snapshot_verified"] or row["root_path"]!=prepared["path"]:return None
            if row["glob_pattern"]!=args.get("glob","*") or bool(row["recursive"])!=bool(args.get("recursive",True)):return None
            if result.get("path")!=prepared["path"] or result.get("truncated") is not False:return None
            if result.get("entries")!=len(json.loads(row["snapshot"])):return None
            return {**proof,"watch_id":wid,"status":"active","snapshot_verified":True,
                    "recursive":bool(row["recursive"]),"glob":row["glob_pattern"],"entries":result["entries"]}
        if wid!=prepared["watch_id"] or row["status"]!="stopped" or not isinstance(result.get("stopped"),bool):return None
        return {**proof,"status":"stopped","stopped":result["stopped"]}
    except (OSError,ValueError,RuntimeError,KeyError,TypeError):
        return None

def write_readback(dispatcher,args,result):
    if not isinstance(result,dict):return None
    try:
        expected=hashlib.sha256(file_write_bytes(args.get("data",""),args.get("binary",False))).hexdigest()
        observed=dispatcher.execute("local.fs.hash",{"path":args["path"]})
        if observed["digest"]!=expected or result.get("sha256")!=expected:return None
        return {"method":"sha256","expected_sha256":expected,"observed_sha256":observed["digest"]}
    except (OSError,ValueError,RuntimeError,KeyError,TypeError):return None
