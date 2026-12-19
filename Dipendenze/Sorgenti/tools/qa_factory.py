"""Parallel, fail-closed QA campaign on disposable hosted runners.

Scope: exact canonical RpSuite package installed into an isolated real WP/Woo
fixture; not production OAuth, personal Chrome, providers, or product certification.
"""
import argparse
from collections import Counter
import hashlib
import http.cookiejar
import http.server
import json
import os
from pathlib import Path, PurePosixPath
import secrets
import socket
import stat
import subprocess as sp
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from zipfile import ZipFile

from check_delivery_layout import verify_archive
from qa_iteration import group_subset
import qa_phase_batch
from release import load_component

ROOT = Path(__file__).resolve().parents[1]
PACKAGE_ARCHIVE = ROOT.parents[1] / "RpSuite-WordPress.zip"
RELEASE_SOURCE = ROOT.parent / "RELEASE-SOURCE.txt"
PLUGIN_SOURCE = ROOT / "apps/wordpress/rpsuite-unified-control"
GROUPS = {
    "commerce": [("test-woocommerce-trade-lifecycle.php", ()), ("test-woocommerce-product-batch.php", ()), ("test-shadow-commerce-native.php", ()), ("test-shadow-commerce-wave2.php", ())],
    "data": [("test-shadow-data-wave4.php", ())],
    "persistence": [("test-shadow-persistence-wave3.php", ("setup", "verify", "cleanup"))],
    "records": [("test-shadow-durable-records-wave6.php", ("setup", "verify", "verify2", "cleanup"))],
    "native-rest": [("test-rest-response-wordpress.php", ()), ("test-oauth-registration-wordpress.php", ()), ("test-abilities-wordpress.php", ()), ("test-panel-editorial-wordpress.php", ())],
    "lease-recovery": [("test-crawl-lease-wordpress.php", ()), ("test-work-recovery-wordpress.php", ())],
    "routing": [("test-shadow-routing-wave9.php", ("setup", "verify", "cleanup"))],
    "contacts": [("test-shadow-contact-wave8.php", ("setup", "verify", "cleanup"))],
    "http-effects": [("test-shadow-http-wave5.php", ("setup", "verify", "remove", "cleanup"))],
    "http-reports": [("test-shadow-report-http-wave7.php", ())],
}
GROUPS.update({group:[(script, ())] for group,script in qa_phase_batch.GROUPS.items()})
WP_VERSION = "7.1.5"
WOO_VERSION = "11.3.1"
INPUTS = {
    "wordpress": {
        "url": "https://wordpress.org/wordpress-7.1.5.zip",
        "manifest": "https://api.wordpress.org/core/checksums/1.0/?version=7.1.5&locale=en_US",
        "key": "checksums", "manifest_sha256": "17ebd02895b3e640ceacff1557aa849855142ef98246014532f7a73a857d6d9c",
        "algorithm": "md5", "count": 3783,
    },
    "woocommerce": {
        "url": "https://downloads.wordpress.org/plugin/woocommerce.11.3.1.zip",
        "manifest": "https://downloads.wordpress.org/plugin-checksums/woocommerce/11.3.1.json",
        "key": "files", "manifest_sha256": "60018a1067d86f68c836b2aff043460737ef0f5e3927820f595b930b9529462f",
        "algorithm": "sha256", "count": 5454,
    },
}
SCOPE = "hosted isolated real WP/Woo with exact canonical RpSuite package installed; native MCP dispatcher synthetic auth; no production or external provider acceptance"
def require(condition, message):
    if not condition:
        raise ValueError(message)
def canonical(value):
    return json.dumps(value, sort_keys=True, separators=(",", ":"), ensure_ascii=False).encode()
def sha(path):
    with path.open("rb") as f:
        return hashlib.file_digest(f, "sha256").hexdigest()
def canonical_package_record():
    source = RELEASE_SOURCE.read_text(encoding="ascii").strip()
    require(len(source) == 40 and all(c in "0123456789abcdef" for c in source),
        "canonical distribution source identity is invalid")
    plugin, _ = load_component(PLUGIN_SOURCE, "MANIFEST.json")
    verify_archive(PACKAGE_ARCHIVE, {
        "rpsuite-unified-control/" + name: data for name, data in plugin.items()
    })
    return {
        "path": "RpSuite-WordPress.zip",
        "source": source,
        "sha256": sha(PACKAGE_ARCHIVE),
    }
def save(path, data):
    with path.open("x", encoding="utf-8") as f:
        json.dump(data, f, indent=2, sort_keys=True)
def head():
    return sp.check_output(["git", "-C", str(ROOT), "rev-parse", "HEAD"], text=True).strip()
def clean():
    require(not sp.check_output(["git", "-C", str(ROOT), "status", "--porcelain", "--", "."]).strip(), "source worktree must be clean")
def fetch(url, path):
    with urllib.request.urlopen(url, timeout=90) as r, path.open("xb") as f:
        require(urllib.parse.urlsplit(r.url).scheme == "https", "non-HTTPS download")
        total = 0
        while chunk := r.read(1024 * 1024):
            total += len(chunk)
            require(total <= 150 * 1024 * 1024, "download exceeds limit")
            f.write(chunk)
def entries(z, prefix):
    found = {}
    seen = set()
    for entry in z.infolist():
        n = entry.filename
        p = PurePosixPath(n)
        require(n not in seen and n.startswith(prefix + "/") and not p.is_absolute() and ".." not in p.parts and "\\" not in n and ":" not in n, "unsafe or duplicate archive member")
        require(not stat.S_ISLNK(entry.external_attr >> 16), "archive symlink")
        seen.add(n)
        if not entry.is_dir():
            found[n[len(prefix)+1:]] = entry
    require(sum(i.file_size for i in found.values()) < 700 * 1024 * 1024, "archive expansion limit")
    require(z.testzip() is None, "archive CRC")
    return found
def verify_upstream(path, manifest, prefix, spec):
    files = json.loads(manifest.read_text(encoding="utf-8"))[spec["key"]]
    require(len(files) == spec["count"] and hashlib.sha256(canonical(files)).hexdigest() == spec["manifest_sha256"], "pinned upstream manifest mismatch: " + prefix)
    with ZipFile(path) as z:
        actual = entries(z, prefix)
        missing = set(files) - set(actual)
        extra = set(actual) - set(files)
        require(not missing and not extra, f"{prefix} inventory mismatch: missing={sorted(missing)[:10]} extra={sorted(extra)[:10]}")
        for name, info in actual.items():
            value = files[name]
            expected = value if isinstance(value, str) else value[spec["algorithm"]]
            require(hashlib.new(spec["algorithm"], z.read(info)).hexdigest() == expected, "upstream content mismatch: " + name)
    return len(files)
def extract(path, prefix, dest):
    with ZipFile(path) as z:
        for name, entry in entries(z, prefix).items():
            p = dest / name
            p.parent.mkdir(parents=True, exist_ok=True)
            with p.open("xb") as f, z.open(entry) as src:
                import shutil
                shutil.copyfileobj(src, f)
def prepare(out):
    clean()
    out.mkdir(parents=True)
    records = {}
    for kind, spec in INPUTS.items():
        archive = out / (kind + ".zip")
        checks = out / (kind + ".json")
        fetch(spec["manifest"], checks)
        fetch(spec["url"], archive)
        count = verify_upstream(archive, checks, kind, spec)
        records[kind] = {"files": count, "sha256": sha(archive), "manifest_sha256": sha(checks)}
    records["rpsuite"] = canonical_package_record()
    save(out / "inputs.json", {"source": head(), "inputs": records, "scope": SCOPE})
    print(json.dumps(records), flush=True)
def verified_inputs(source):
    receipt = json.loads((source / "inputs.json").read_text(encoding="utf-8"))
    require(receipt["source"] == head() and receipt["scope"] == SCOPE, "input commit or scope mismatch")
    require(set(receipt["inputs"]) == {"wordpress", "woocommerce", "rpsuite"}, "input identities")
    for kind in INPUTS:
        record = receipt["inputs"][kind]
        require(sha(source / (kind + ".zip")) == record["sha256"], "artifact hash mismatch: " + kind)
        require(sha(source / (kind + ".json")) == record["manifest_sha256"], "manifest artifact mismatch")
        verify_upstream(source / (kind + ".zip"), source / (kind + ".json"), kind, INPUTS[kind])
    require(receipt["inputs"]["rpsuite"] == canonical_package_record(),
        "canonical RpSuite package or source identity mismatch")
    return receipt
def wp_setup(source, work):
    wp = work / "wordpress"
    extract(source / "wordpress.zip", "wordpress", wp)
    extract(source / "woocommerce.zip", "woocommerce", wp / "wp-content/plugins/woocommerce")
    extract(PACKAGE_ARCHIVE, "rpsuite-unified-control",
        wp / "wp-content/plugins/rpsuite-unified-control")
    config = """<?php
define('DB_NAME','rpsuite_fixture');
define('DB_USER','rpsuite_fixture');
define('DB_PASSWORD','qa-disposable-fixture');
define('DB_HOST','127.0.0.1:39473');
define('DB_CHARSET','utf8mb4');
define('DB_COLLATE','');
$table_prefix='wp_';
define('WP_ENVIRONMENT_TYPE','local');
define('WP_HOME','http://127.0.0.1:39474');
define('WP_SITEURL',WP_HOME);
define('DISABLE_WP_CRON',true);
define('AUTOMATIC_UPDATER_DISABLED',true);
define('WP_HTTP_BLOCK_EXTERNAL',true);
define('WP_ACCESSIBLE_HOSTS','127.0.0.1,localhost');
define('WP_DEBUG',false);
$_SERVER['HTTP_HOST']??='127.0.0.1:39474';
$_SERVER['REQUEST_URI']??='/';
$_SERVER['SERVER_PROTOCOL']??='HTTP/1.1';
$_SERVER['REQUEST_METHOD']??='GET';
"""
    for key in ("AUTH_KEY","SECURE_AUTH_KEY","LOGGED_IN_KEY","NONCE_KEY","AUTH_SALT","SECURE_AUTH_SALT","LOGGED_IN_SALT","NONCE_SALT"):
        config += "define('%s','%s');\n" % (key, secrets.token_hex(32))
    config += "if(!defined('ABSPATH'))define('ABSPATH',__DIR__.'/');\nrequire_once ABSPATH.'wp-settings.php';\n"
    (wp / "wp-config.php").write_text(config, encoding="utf-8")
    mu = wp / "wp-content/mu-plugins"
    mu.mkdir(exist_ok=True)
    (mu / "qa-fence.php").write_text("""<?php
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_fixture'||DB_HOST!=='127.0.0.1:39473')throw new RuntimeException('fixture fence');
add_filter('pre_wp_mail',static fn()=>false,-1000);
add_filter('pre_http_request',static function($pre,$args,$url){
 $p=wp_parse_url($url);
 if(($p['scheme']??'')==='http'&&($p['host']??'')==='127.0.0.1'&&in_array($p['port']??0,[39474,39475],true))return $pre;
 return new WP_Error('qa_external_http_forbidden','Hosted fixture forbids external HTTP.');
},-1000,3);
""", encoding="utf-8")
    (work / "bootstrap.php").write_text("""<?php
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
define('WP_INSTALLING',true);
require __DIR__.'/wordpress/wp-load.php';
require_once ABSPATH.'wp-admin/includes/upgrade.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
if(is_blog_installed())throw new RuntimeException('database is not fresh');
wp_install('Synthetic QA','qaadmin','qa@example.invalid',false,'','qa-fixture-only-password');
wp_installing(false);
wp_set_current_user((int)get_user_by('login','qaadmin')->ID);
foreach(['woocommerce/woocommerce.php','rpsuite-unified-control/prstudio-unified-control.php'] as $plugin){
 $r=activate_plugin($plugin);if(is_wp_error($r))throw new RuntimeException($r->get_error_message());
}
echo 'PASS fresh synthetic database and both plugins activated'.PHP_EOL;
""", encoding="utf-8")
    (work / "guard.php").write_text("""<?php
require __DIR__.'/wordpress/wp-load.php';
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_fixture'||DB_HOST!=='127.0.0.1:39473'||!class_exists('WC_Product_Simple')||!defined('PRSTUDIO_UC_VERSION')||empty(PRSTUDIO_UC_Health::snapshot(['detail'=>'compact'])['integrity']['verified']))throw new RuntimeException('guard');
global $wpdb;
echo 'QA_RUNTIME '.json_encode(['wp'=>get_bloginfo('version'),'woo'=>WC_VERSION,'rpsuite'=>PRSTUDIO_UC_VERSION,'php'=>PHP_VERSION,'database'=>$wpdb->get_var('SELECT VERSION()')]).PHP_EOL;
echo 'PASS exact installed RpSuite plugin integrity'.PHP_EOL;
""", encoding="utf-8")
    return wp
def listening(port):
    with socket.socket() as sock:
        sock.settimeout(.2)
        return sock.connect_ex(("127.0.0.1", port)) == 0
def observations(path):
    counts = Counter()
    failures = []
    subjects = set()
    for line in path.read_text(encoding="utf-8", errors="replace").splitlines():
        if line.startswith("PASS "):
            counts["PASS"] += 1
        for marker in ("OBSERVATION", "SHADOW", "SHADOW_SUMMARY", "QA_RUNTIME", "QA_HTTP", "QA_PHASE_BATCH", "QA_AUDIT_PAIR", "QA_STATUS_PILOT"):
            if not line.startswith(marker + " "):
                continue
            counts[marker] += 1
            obj = json.loads(line[len(marker)+1:])
            if marker in ("OBSERVATION", "SHADOW", "QA_HTTP", "QA_PHASE_BATCH"):
                if obj.get("pass") is not True:
                    failures.append(obj.get("op", obj.get("test", marker)))
                if isinstance(obj.get("op"), str):
                    subjects.add(obj["op"])
            if marker in ("QA_AUDIT_PAIR", "QA_STATUS_PILOT") and isinstance(obj.get("op"), str):
                subjects.add(obj["op"])
            if marker == "SHADOW_SUMMARY" and (obj.get("failed") != 0 or obj.get("passed") != obj.get("total") or not obj.get("total")):
                failures.append(marker)
    return dict(counts), failures, sorted(subjects)
def expected_phases(group):
    expected = ["bootstrap", "guard"]
    for name, phases in GROUPS[group]:
        stem = name.removesuffix(".php")
        if phases:
            expected.extend(stem + "-" + p for p in phases)
        else:
            expected.append(stem)
    if group in ("http-effects", "http-reports"):
        expected.append("http-oracle")
    return set(expected)
def campaign(source, work, out, group, php):
    require(os.environ.get("GITHUB_ACTIONS") == "true" and os.environ.get("RUNNER_OS") == "Linux", "hosted Linux fixture only; no local database mutation")
    require(work.is_relative_to(Path(os.environ["RUNNER_TEMP"]).resolve()), "fixture outside runner temporary directory")
    clean()
    work.mkdir(parents=True)
    out.mkdir(parents=True)
    receipt = verified_inputs(source)
    result = {"source": head(), "group": group, "scope": SCOPE, "input_sha256": sha(source / "inputs.json"),
              "package_source_sha": receipt["inputs"]["rpsuite"]["source"],
              "package_sha256": receipt["inputs"]["rpsuite"]["sha256"], "phases": {}, "status": "BLOCKED"}
    def record(label, log, code):
        marks, failed, subjects = observations(log)
        result["phases"][label] = {"exit": code, "log": log.name, "sha256": sha(log), "markers": marks, "failed_observations": failed, "subjects": subjects}
        print(group, label, code, marks, "failures", failed, flush=True)
        return code == 0 and not failed and bool(marks)
    def php_args():
        return [php,"-d","auto_prepend_file="+str(ROOT/"tools/qa_xdebug.php")] if os.environ.get("RPSUITE_PHP_COVERAGE_DIR") else [php]
    def run(label, script, *args):
        log = out / (label + ".log")
        with log.open("xb") as f:
            try:
                cp = sp.run([*php_args(), "-d", "memory_limit=768M", str(script), *map(str,args)], cwd=work, stdout=f, stderr=sp.STDOUT, timeout=900 if group in qa_phase_batch.AUDIT_GROUPS or group in qa_phase_batch.STATUS_GROUPS else (600 if group in qa_phase_batch.GROUPS else 180))
                code = cp.returncode
            except sp.TimeoutExpired:
                code = 124
        return record(label, log, code)
    def http_log(checks):
        p = out / "http-oracle.log"
        with p.open("x", encoding="utf-8") as f:
            for name, ok in checks:
                f.write("QA_HTTP " + json.dumps({"test": name, "pass": bool(ok)}) + "\n")
        return record("http-oracle", p, int(not all(x[1] for x in checks)))
    try:
        require(not listening(39474) and not listening(39475) and listening(39473), "unexpected fixture port")
        wp = wp_setup(source, work)
        if os.environ.get("RPSUITE_PHP_COVERAGE_DIR"):
            os.environ["RPSUITE_COVERAGE_ROOT"]=str(wp/"wp-content/plugins/rpsuite-unified-control")
            os.environ["RPSUITE_COVERAGE_SOURCE"]=head()
        require(run("bootstrap", work / "bootstrap.php"), "bootstrap failed")
        require(run("guard", work / "guard.php"), "installed source guard failed")
        runtime = [json.loads(x[11:]) for x in (out / "guard.log").read_text(encoding="utf-8").splitlines() if x.startswith("QA_RUNTIME ")]
        require(len(runtime) == 1 and runtime[0]["wp"] == WP_VERSION and runtime[0]["woo"] == WOO_VERSION, "runtime version mismatch")
        result["runtime"] = runtime[0]
        for name, phases in GROUPS[group]:
            script = ROOT / "tests/integration" / name
            stem = script.stem
            state = work / (stem + ".json")
            if group in qa_phase_batch.GROUPS:
                plan=qa_phase_batch.write_plan(ROOT,work,group,head())
                if group in qa_phase_batch.STATUS_GROUPS:
                    require(run(stem,script,wp/"wp-load.php",plan),"audit status execution failed")
                    qa_phase_batch.verify_status_log(json.loads(plan.read_text())["phases"],out/(stem+".log"),head())
                elif group in qa_phase_batch.AUDIT_GROUPS:
                    require(run(stem,script,wp/"wp-load.php",plan),"paired audit execution failed")
                    qa_phase_batch.verify_audit_log(json.loads(plan.read_text())["phases"],out/(stem+".log"),head())
                else:
                    run(stem,script,wp/"wp-load.php",plan)
            elif group == "http-reports":
                hits = []
                class Handler(http.server.BaseHTTPRequestHandler):
                    def do_GET(self):
                        path = urllib.parse.urlsplit(self.path).path
                        body = {
                            "/a": b'<html><head><title>Fixture A</title><script type="application/ld+json">{"price":"12.50"}</script></head><body>Fixturemark orchard orchard rating 4.5</body></html>',
                            "/b": b'<html><head><title>Fixture B</title><script type="application/ld+json">{"price":"27.50"}</script></head><body>orchard rating 3.5</body></html>',
                            "/missing": b'<html><body>Fixture not found</body></html>',
                        }.get(path,b"not found")
                        status = 200 if path in ("/a","/b") else 404
                        hits.append(path)
                        self.send_response(status)
                        self.send_header("Content-Type","text/html; charset=utf-8")
                        self.send_header("Content-Length",str(len(body)))
                        self.end_headers()
                        self.wfile.write(body)
                    def log_message(self,*args):
                        pass
                server = http.server.HTTPServer(("127.0.0.1",39475),Handler)
                thread = threading.Thread(target=server.serve_forever,daemon=True)
                thread.start()
                try:
                    run(stem, script, wp / "wp-load.php")
                finally:
                    server.shutdown()
                    thread.join(5)
                    server.server_close()
                    http_log([("exact_http_requests",Counter(hits)=={"/a":8,"/b":6,"/missing":1}),("http_stopped",not thread.is_alive() and not listening(39475))])
            elif group == "http-effects":
                server = None
                checks = []
                try:
                    if not run(stem+"-setup", script, wp/"wp-load.php", "setup", state):
                        raise ValueError("HTTP setup failed")
                    data = json.loads(state.read_text(encoding="utf-8"))
                    router = work / "router.php"
                    router.write_text("<?php require __DIR__.'/wordpress/index.php';",encoding="utf-8")
                    with (out/"http-server.log").open("xb") as f:
                        server = sp.Popen([*php_args(),"-S","127.0.0.1:39474","-t",str(wp),str(router)],cwd=wp,stdout=f,stderr=sp.STDOUT)
                        for _ in range(80):
                            if server.poll() is not None: raise ValueError("HTTP server exited")
                            if listening(39474): break
                            time.sleep(.25)
                        else: raise TimeoutError("HTTP server")
                        class NoRedirect(urllib.request.HTTPRedirectHandler):
                            def redirect_request(self,*args,**kwargs): return None
                        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}),NoRedirect(),urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
                        def request(path):
                            require(path.startswith("/") and not path.startswith("//"),"unsafe fixture path")
                            try: response=opener.open("http://127.0.0.1:39474"+path,timeout=20)
                            except urllib.error.HTTPError as ex: response=ex
                            with response: return response.code,response.headers.get("Location"),response.read(256)
                        code,_,body=request(data["waf"]);checks.append(("waf_denial",code==403 and body==b"Forbidden"))
                        code,_,_=request("/");checks.append(("unrelated_allowed",code==200))
                        code,loc,_=request(data["target"]);u=urllib.parse.urlsplit(loc or "")
                        good=code==302 and u.netloc=="127.0.0.1:39474" and u.path in (data["a"],data["b"])
                        checks.append(("ab_redirect",good));require(good,"unexpected redirect")
                        code,loc2,_=request(data["target"]);checks.append(("sticky_variant",code==302 and loc==loc2))
                        query=urllib.parse.urlencode({"prstudio_ab_conversion":data["tag"]})
                        request(u.path+"?"+query);request(u.path+"?"+query)
                        run(stem+"-verify",script,wp/"wp-load.php","verify",state)
                        if run(stem+"-remove",script,wp/"wp-load.php","remove",state):
                            code,_,_=request(data["waf"]);checks.append(("waf_removed",code!=403 and code<500))
                        else: checks.append(("waf_removed",False))
                finally:
                    if server and server.poll() is None:
                        server.terminate()
                        try: server.wait(timeout=10)
                        except sp.TimeoutExpired: server.kill();server.wait()
                    if state.exists():run(stem+"-cleanup",script,wp/"wp-load.php","cleanup",state)
                    checks.append(("http_stopped",not listening(39474)))
                    http_log(checks)
            elif phases:
                try:
                    for phase in phases[:-1]:
                        if not run(stem+"-"+phase,script,wp/"wp-load.php",phase,state):
                            break
                finally:
                    if state.exists():run(stem+"-cleanup",script,wp/"wp-load.php","cleanup",state)
            else:
                run(stem,script,wp/"wp-load.php")
        result["status"] = "SCOPED_PASS" if set(result["phases"]) == expected_phases(group) and all(v["exit"]==0 and not v["failed_observations"] and v["markers"] for v in result["phases"].values()) else "FAIL"
    except Exception as exc:
        result["error"] = f"{type(exc).__name__}: {exc}"
        result["status"] = "FAIL"
    finally:
        result["http_ports_closed"] = not listening(39474) and not listening(39475)
        if not result["http_ports_closed"]:result["status"]="FAIL"
        save(out/"report.json",result)
        print(json.dumps({"group":group,"status":result["status"],"error":result.get("error"),"phases":len(result["phases"])}),flush=True)
    return int(result["status"]!="SCOPED_PASS")
def merge(artifacts, output, groups=None):
    groups = tuple(GROUPS) if groups is None else groups
    results = {}
    errors = []
    identities = set()
    for group in groups:
        path = artifacts / ("factory-" + group)
        try:
            r = json.loads((path/"report.json").read_text(encoding="utf-8"))
            require(r["source"]==head() and r["group"]==group and r["scope"]==SCOPE,"report identity")
            identities.add((r["input_sha256"],r["package_source_sha"],r["package_sha256"]))
            for label,row in r["phases"].items():
                require(row["log"]==label+".log","log identity")
                log = path / row["log"]
                require(sha(log)==row["sha256"],"log hash mismatch")
                marks,failed,subjects=observations(log)
                require(marks==row["markers"] and failed==row["failed_observations"] and subjects==row["subjects"],"log evidence mismatch")
            require(r["status"]=="SCOPED_PASS" and r["http_ports_closed"] and set(r["phases"])==expected_phases(group) and all(x["exit"]==0 and not x["failed_observations"] and x["markers"] for x in r["phases"].values()),"group failed: "+str(r.get("error","check phase results")))
            results[group] = r
        except Exception as exc:
            errors.append({"group":group,"error":str(exc)})
    if len(identities)!=1: errors.append({"group":"all","error":"inconsistent or missing exact input identity"})
    identity=next(iter(identities)) if len(identities)==1 else None
    summary={"source":head(),"scope":SCOPE,"product_gate":"BLOCKED","status":"FAIL" if errors else "SCOPED_PASS",
             "package_source_sha":identity[1] if identity else None,"package_sha256":identity[2] if identity else None,
             "groups_passed":len(results),"groups_required":len(groups),"phases_passed":sum(len(r["phases"]) for r in results.values()),
             "markers":dict(sum((Counter(v["markers"]) for r in results.values() for v in r["phases"].values()),Counter())),
             "errors":errors,"results":results}
    output.parent.mkdir(parents=True,exist_ok=True)
    save(output,summary)
    print(json.dumps({k:v for k,v in summary.items() if k!="results"}),flush=True)
    return int(bool(errors))
def main():
    parser=argparse.ArgumentParser(description=__doc__)
    subs=parser.add_subparsers(dest="action",required=True)
    p=subs.add_parser("prepare");p.add_argument("--out",type=Path,required=True)
    p=subs.add_parser("run");p.add_argument("--inputs",type=Path,required=True);p.add_argument("--work",type=Path,required=True);p.add_argument("--out",type=Path,required=True);p.add_argument("--group",choices=GROUPS,required=True);p.add_argument("--php",default="php")
    p=subs.add_parser("merge");p.add_argument("--artifacts",type=Path,required=True);p.add_argument("--out",type=Path,required=True);p.add_argument("--groups-json")
    args=parser.parse_args()
    if args.action=="prepare":prepare(args.out.resolve());return 0
    if args.action=="run":return campaign(args.inputs.resolve(),args.work.resolve(),args.out.resolve(),args.group,args.php)
    return merge(args.artifacts.resolve(),args.out.resolve(),group_subset(args.groups_json,GROUPS))
if __name__=="__main__":
    raise SystemExit(main())
