"""Reproducible source-only inventory; no functional PASS inferred."""
from collections import Counter
import gzip
import hashlib
import json
from pathlib import Path
import sqlite3
import tempfile
import os

def require(ok, message):
    if not ok:
        raise ValueError(message)

def sha(data):
    return hashlib.sha256(data).hexdigest()

def encode(data):
    return json.dumps(data,ensure_ascii=False,sort_keys=True,separators=(",",":"))

def read_json(path):
    data=path.read_bytes()
    return json.loads(gzip.decompress(data) if path.suffix==".gz" else data)

def under(base, rel):
    path=(base/rel).resolve()
    require(path.is_relative_to(base.resolve()),"catalog path escape")
    return path

def merge_shards(base, entries):
    result={}
    for meta in entries.values():
        raw=under(base,meta["path"]).read_bytes()
        payload=gzip.decompress(raw)
        require(sha(raw)==meta["sha256"],"compressed shard hash")
        require(len(payload)==meta["uncompressed_bytes"],"shard size")
        if "raw_sha256" in meta:
            require(sha(payload)==meta["raw_sha256"],"raw shard hash")
        rows=json.loads(payload)
        require(isinstance(rows,dict) and len(rows)==meta["count"],"shard count")
        require(not result.keys() & rows.keys(),"duplicate shard key")
        result.update(rows)
    return result

def build(root, db):
    wp=root/"apps/wordpress/rpsuite-unified-control"
    u=wp/"contract/unified-operation-index-v1"
    c=wp/"contract/operation-contracts-v1"
    um,cm=read_json(u/"manifest.json"),read_json(c/"manifest.json")
    objects=merge_shards(u,um["object_store"]["shards"])
    exact=merge_shards(u,um["exact_index"]["shards"])
    docs=merge_shards(c,cm["doc_shards"])
    require(len(objects)==um["object_count"],"object count")
    require(len(docs)==cm["contract_count"],"contract count")
    require(dict(Counter(x["kind"] for x in objects.values()))==um["counts"],"kind counts")
    require(len(exact)==um["exact_index"]["key_count"],"alias count")
    caps={}
    for name in ("capability-registry.json","agency-capabilities.json"):
        for row in read_json(wp/"capabilities"/name)["capabilities"]:
            require(row["id"] not in caps,"duplicate capability")
            caps[row["id"]]=row
    db.executescript("""
    CREATE TABLE inventory(key TEXT PRIMARY KEY,kind TEXT,id TEXT,origin TEXT,role TEXT,contract_ref TEXT,definition TEXT);
    CREATE TABLE contract(key TEXT PRIMARY KEY,definition TEXT);
    CREATE TABLE alias(source TEXT,alias TEXT,target TEXT,PRIMARY KEY(source,alias,target));
    CREATE TABLE workflow(id TEXT PRIMARY KEY,definition TEXT);
    CREATE TABLE phase(workflow_id TEXT REFERENCES workflow(id),ordinal INTEGER,definition TEXT,PRIMARY KEY(workflow_id,ordinal));
    CREATE TABLE meta(key TEXT PRIMARY KEY,value TEXT);
    """)
    for key,row in objects.items():
        require(key==row["key"]==f"{row['kind']}|{row['id']}","object identity")
        ref=row.get("operation_contract_ref")
        require(not ref or ref in docs,f"missing contract: {key}")
        db.execute("INSERT INTO inventory VALUES(?,?,?,?,?,?,?)",(key,row["kind"],row["id"],"static_index",row.get("role"),ref,encode(row)))
    overlays=sorted(set(caps)-{x["id"] for x in objects.values() if x["kind"]=="capabilities"})
    for ident in overlays:
        db.execute("INSERT INTO inventory VALUES(?,?,?,?,?,?,?)",("capabilities|"+ident,"capabilities",ident,"capability_overlay","execute",None,encode(caps[ident])))
    db.executemany("INSERT INTO contract VALUES(?,?)",((k,encode(v)) for k,v in docs.items()))
    for alias,targets in exact.items():
        require(isinstance(targets,list) and len(set(targets))==len(targets),"duplicate alias")
        for target in targets:
            require(target in objects,"unknown alias target")
            db.execute("INSERT INTO alias VALUES(?,?,?)",("exact_index",alias,target))
    routes=read_json(wp/"contract/command-routes.json.gz")
    db.executemany("INSERT INTO alias VALUES(?,?,?)",(("compiler",a,t) for a,t in routes["aliases"].items()))
    wf=wp/"runtime/workflows"
    wm=read_json(wf/"manifest.json.gz")
    wi=read_json(wf/"index.json.gz")["items"]
    seen=set()
    phases=0
    for meta in wm["shards"]:
        compressed=under(wf,meta["path"]+".gz").read_bytes()
        raw=gzip.decompress(compressed)
        require(sha(compressed)==meta["runtime_gzip_sha256"],"workflow gzip hash")
        require(sha(raw)==meta["runtime_payload_sha256"] and len(raw)==meta["runtime_payload_bytes"],"workflow payload")
        items=json.loads(raw)["items"]
        require(len(items)==meta["workflow_count"],"workflow shard count")
        for ident,row in items.items():
            require(ident not in seen and ident in wi and ident==row["id"],"workflow identity")
            require("workflows|"+ident in objects,"workflow not indexed")
            seen.add(ident)
            db.execute("INSERT INTO workflow VALUES(?,?)",(ident,encode(row)))
            require(len(row["phases"])==wi[ident]["phase_count"],"phase count")
            db.executemany("INSERT INTO phase VALUES(?,?,?)",((ident,i,encode(ph)) for i,ph in enumerate(row["phases"])))
            phases+=len(row["phases"])
    require(seen==set(wi) and len(seen)==wm["workflow_count"] and phases==wm["phase_count"],"workflow totals")
    summary={"objects":len(objects),"overlays":len(overlays),"records":len(objects)+len(overlays),
             "contracts":len(docs),"alias_edges":db.execute("SELECT COUNT(*) FROM alias").fetchone()[0],
             "workflows":len(seen),"phases":phases,"functional_pass":0,"scope":"static inventory only"}
    db.executemany("INSERT INTO meta VALUES(?,?)",((k,encode(v)) for k,v in summary.items()))
    return summary

def create(root,destination):
    destination=destination.resolve()
    require(not destination.is_relative_to(root.resolve()),"database must be outside source")
    require(not destination.exists(),"database already exists")
    destination.parent.mkdir(parents=True,exist_ok=True)
    with tempfile.TemporaryDirectory(dir=destination.parent) as temp:
        partial=Path(temp)/"inventory.sqlite3"
        db=sqlite3.connect(partial)
        try:
            db.execute("PRAGMA foreign_keys=ON")
            summary=build(root,db)
            db.commit()
            require(db.execute("PRAGMA integrity_check").fetchone()[0]=="ok","SQLite integrity")
            require(not db.execute("PRAGMA foreign_key_check").fetchall(),"foreign keys")
        finally:
            db.close()
        # Publish only a completed database; hard-link creation is atomic and
        # refuses an existing destination. Temp and destination are same volume.
        os.link(partial,destination)
    return summary
