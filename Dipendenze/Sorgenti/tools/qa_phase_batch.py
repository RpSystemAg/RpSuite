"""Exact per-phase evidence for two reviewed native read families.
Each phase executes separately; shared signature only limits admission.
"""
from collections import Counter
import hashlib,json,re,sqlite3
from pathlib import Path
import qa_functional_plan as functional
import qa_inventory
GROUPS={f"phase-files-{i}":f"test-phase-files-shard-{i}.php" for i in range(4)}
FAMILIES={
 "legacy.content-seo.global-search.search-files":("55463b448d84d35f082159a863e52578f78e5c885c1bf7abbcbbf683275e7ad0",3501),
 "legacy.data-storage.files-manage.read":("d8bfd796b056fea70dbb50cdaf610ecf0431da6b0cbfaf1ebf8f0b20093a22d6",1825),
}
MARKER="QA_PHASE_BATCH "
SCOPE="isolated installed WordPress; exact compiled phase with explicit fixture arguments, actual positive and missing-file negative, independent expected bytes/matches and unchanged filesystem; not a whole workflow"
def need(ok,message):
    if not ok:raise ValueError(message)
def sha(raw):return hashlib.sha256(raw).hexdigest()
def digest(path):return sha(path.read_bytes())
def partitions(db):
    _,_,phases,_,_=functional.graph(db)
    chosen=sorted((p for p in phases if p["kind"]=="capability" and p["name"] in FAMILIES),key=lambda p:p["key"])
    need(Counter(p["name"] for p in chosen)=={k:n for k,(_,n) in FAMILIES.items()},"reviewed family inventory drift")
    need(len({p["key"] for p in chosen})==len(chosen),"duplicate phase identity")
    for p in chosen:
        need(p["scenario_signature"]==FAMILIES[p["name"]][0],"unreviewed phase signature "+p["key"])
        raw=db.execute("SELECT definition FROM phase WHERE workflow_id=? AND ordinal=?",(p["workflow"],p["ordinal"])).fetchone()
        need(raw is not None,"missing phase definition")
        d=json.loads(raw[0])
        need(d.get("arguments")=={} and d.get("read_only") is True and d.get("mutation") is False
             and d.get("destructive") is False and d.get("evidence_required") is True,"unreviewed phase semantics")
    return {group:chosen[i::len(GROUPS)] for i,group in enumerate(GROUPS)}
def write_plan(root,work,group,source):
    need(group in GROUPS and re.fullmatch(r"[a-f0-9]{40}",source),"invalid batch identity")
    dbpath=work/"phase-catalog.sqlite3";qa_inventory.create(root,dbpath)
    db=sqlite3.connect(dbpath)
    try: selected=partitions(db)[group]
    finally:db.close()
    dest=work/"phase-plan.json"
    with dest.open("x",encoding="utf-8") as f:json.dump({"source":source,"phases":selected},f,sort_keys=True)
    return dest
def verify_event(event,phase,source,used):
    key=phase["key"]
    need(event.get("op")==key and event.get("source")==source,"wrong source or key")
    need(event.get("definition_sha256")==phase["definition_sha256"] and event.get("scenario_signature")==phase["scenario_signature"]
         and event.get("phase_id")==phase["phase_id"] and event.get("capability")==phase["name"],"phase identity drift")
    need(event.get("pass") is True,"phase failed")
    token=sha(key.encode())[:24];content=f"line-one\nneedle-{token}\nline-three\n";expected=sha(content.encode())
    need(event.get("fixture_sha256")==expected and event.get("after_sha256")==expected,"fixture byte identity")
    path=event.get("path")
    need(isinstance(path,str) and re.fullmatch(r"wp-content/qa-phase-pilot-[0-9a-f-]{36}/"+token+r"\.txt",path) is not None,"fixture path")
    search=phase["name"].endswith(".search-files")
    args={"path":path,"search":"needle-"+token,"extensions":["txt"],"limit":5} if search else {"path":path,"offset":0,"length":len(content.encode())}
    need(event.get("arguments")==args and event.get("negative_arguments")==dict(args,path=path+".missing"),"fixture argument identity")
    positive=event.get("positive");negative=event.get("negative")
    need(isinstance(positive,dict) and isinstance(negative,dict),"missing actual flow receipts")
    for flow,wanted in ((positive,True),(negative,False)):
        need(flow.get("ok") is wanted and flow.get("terminal") is True and flow.get("steps_executed")==1,"flow execution outcome")
        need(flow.get("status")==("completed_verified" if wanted else "failed"),"flow terminal state")
        need(isinstance(flow.get("results"),list) and len(flow["results"])==1,"one actual phase required")
        row=flow["results"][0]
        need(row.get("ok") is wanted and row.get("execution_contract_id")==phase["workflow"]+":"+phase["phase_id"]
             and row.get("phase_id")==phase["phase_id"] and row.get("name")==phase["name"],"returned phase identity")
        ident=row.get("execution_id")
        need(isinstance(ident,str) and re.fullmatch(r"flow_[0-9a-f-]{36}:"+re.escape(phase["phase_id"]),ident) is not None
             and ident not in used,"missing/reused execution identity")
        used.add(ident)
    row=positive["results"][0]
    need(row.get("outcome",{}).get("evidence_present") is True and row.get("outcome",{}).get("evidence_required") is True,"workflow evidence contract")
    v=row["result"];receipt=v["result"];data=receipt["result"]
    need(v.get("ok") is True and v.get("terminal") is True and v.get("status")=="completed"
         and v.get("fast_path") is True and v.get("verification",{}).get("ok") is True,"gateway receipt")
    need(receipt.get("route")==("/global-search" if search else "/files-manage")
         and receipt.get("action")==("search_files" if search else "read")
         and receipt.get("provider") in ("wordpress_native","prstudio_complete_native")
         and receipt.get("executed") is True and receipt.get("mutated") is False and receipt.get("verified") is True,"native receipt")
    need(not any(n.get(k) for n in (v,receipt,data) for k in ("simulation","dry_run","degraded","error","continuation_required","client_continuation")),"simulated or incomplete receipt")
    if search:
        need(data.get("query")=="needle-"+token and "next_cursor" in data and data["next_cursor"] is None
             and data.get("matches")==[{"path":path,"line":2,"excerpt":"needle-"+token}],"search oracle mismatch")
    else:
        need(data.get("path")==path and data.get("content")==content and data.get("complete") is True
             and data.get("consistent") is True and data.get("redacted") is False
             and data.get("offset")==0 and data.get("size")==len(content.encode()) and data.get("bytes")==len(content.encode())
             and all(data.get(k)==expected for k in ("sha256","page_sha256","delivered_sha256")),"read oracle mismatch")
    neg=negative["results"][0]
    need(neg.get("error",{}).get("code")=="wpaib_file_missing" and neg.get("outcome",{}).get("ok") is False,"missing-file negative was not actually rejected")
    return {"scope":SCOPE,"proofs":[{"check":"execution","execution_id":row["execution_id"],
        "negative_execution_id":neg["execution_id"]},{"check":"independent-oracle","fixture_sha256":expected,
        "after_sha256":event["after_sha256"]}],"definition_sha256":phase["definition_sha256"],
        "scenario_signature":phase["scenario_signature"]}
def verify_all(db,wp,artifacts,source):
    need(wp.get("source")==source and wp.get("status")=="SCOPED_PASS","factory not complete")
    batches=partitions(db);out={};used=set()
    for group,expected in batches.items():
        name=GROUPS[group].removesuffix(".php");group_report=wp["results"][group]
        need(group_report["source"]==source and group_report["group"]==group and group_report["status"]=="SCOPED_PASS","group identity or state")
        row=group_report["phases"][name]
        need(row["exit"]==0 and not row["failed_observations"] and row["markers"].get("QA_PHASE_BATCH")==len(expected)
             and row["log"]==name+".log","batch receipt count")
        path=artifacts/("coverage-wordpress-"+group)/"proof-logs"/row["log"]
        need(path.is_file() and digest(path)==row["sha256"],"batch log digest")
        wanted={p["key"]:p for p in expected}
        for line in path.read_text(encoding="utf-8").splitlines():
            if not line.startswith(MARKER):continue
            event=json.loads(line[len(MARKER):]);key=event["op"];phase=wanted.pop(key,None)
            need(phase is not None and key not in out,"unexpected or duplicate phase receipt")
            rule=verify_event(event,phase,source,used);rule.update(group=group,log_sha256=row["sha256"],source=source);out[key]=rule
        need(not wanted,"missing per-phase receipts")
    need(len(out)==sum(n for _,n in FAMILIES.values()) and len(used)==2*len(out),"incomplete batch evidence")
    return out
