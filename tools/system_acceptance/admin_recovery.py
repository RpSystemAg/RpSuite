from pathlib import Path
import contextlib, hashlib, json, os, secrets, shutil, socket, subprocess, time, sys

import argparse
parser=argparse.ArgumentParser(description="Run isolated RpSuite administrator recovery integration")
for name in ('wordpress','woocommerce','php','mariadb','output'):
    parser.add_argument('--'+name,required=True,type=Path)
parser.add_argument('--plugin-archive',type=Path,help='Exact candidate RpSuite-WordPress ZIP; never rewrite its integrity manifest')
args=parser.parse_args()
root=Path(__file__).resolve().parents[2]
php_exe=args.php.resolve()
maria=args.mariadb.resolve()
candidate=root/'apps/wordpress/rpsuite-unified-control'
test_fixture=root/'tests/integration/test-admin-work-recovery-wordpress.php'
scratch=args.output.resolve()/('integration-'+secrets.token_hex(4))
scratch.mkdir(parents=True)
print("ISOLATED_ROOT="+str(scratch),flush=True)
wp=scratch/'wordpress'
db=scratch/'database'
shutil.copytree(args.wordpress.resolve(),wp)
plugins=wp/'wp-content/plugins'
shutil.copytree(args.woocommerce.resolve(),plugins/'woocommerce')
plugin=plugins/'rpsuite-unified-control'
if args.plugin_archive:
    from zipfile import ZipFile
    with ZipFile(args.plugin_archive) as z:
        names=z.namelist()
        assert len(names)==len(set(n.casefold() for n in names)), 'duplicate archive member'
        for name in names:
            assert name.startswith('rpsuite-unified-control/') and (plugins/name).resolve().is_relative_to(plugin.resolve()), 'unsafe archive path'
            assert '\\' not in name and '..' not in Path(name).parts, 'unsafe archive path'
        z.extractall(plugins)
    print('PACKAGE_SHA256='+hashlib.sha256(args.plugin_archive.read_bytes()).hexdigest(),flush=True)
else:
    shutil.copytree(candidate,plugin)
# Verify the exact candidate manifest; do not repair package integrity during a test.
manifest=json.loads((plugin/'MANIFEST.json').read_bytes())
rows=[]
for row in sorted(manifest['files'],key=lambda x:x['path']):
    p=plugin/row['path']
    b=p.read_bytes()
    rows.append({'path':row['path'],'bytes':len(b),'sha256':hashlib.sha256(b).hexdigest()})
present={p.relative_to(plugin).as_posix() for p in plugin.rglob('*') if p.is_file()}
assert present=={r['path'] for r in rows}|set(manifest['integrity_exclusions']), 'inventory mismatch'
assert rows==manifest['files'] and len(rows)==manifest['file_count'], 'manifest file mismatch'
assert hashlib.sha256(''.join(f"{r['path']}\0{r['bytes']}\0{r['sha256']}\n" for r in rows).encode()).hexdigest()==manifest['tree_digest'], 'manifest tree mismatch'
assert (plugin/'MANIFEST.json').read_bytes()==(candidate/'MANIFEST.json').read_bytes(), 'package differs from source candidate'
assert (plugin/'FILE-INTEGRITY.json').read_bytes()==(plugin/'MANIFEST.json').read_bytes(), 'integrity manifests differ'
print('STAGING_MANIFEST_FILES='+str(len(rows)),flush=True)
def port():
    with socket.socket() as s:
        s.bind(('127.0.0.1',0))
        return s.getsockname()[1]
db_port=port();web_port=port()
password=secrets.token_hex(24)
site=f'http://127.0.0.1:{web_port}'
values={'DB_NAME':'rpsuite_acceptance','DB_USER':'root','DB_PASSWORD':password,'DB_HOST':f'127.0.0.1:{db_port}','DB_CHARSET':'utf8mb4','DB_COLLATE':'','WP_ENVIRONMENT_TYPE':'local','WP_HOME':site,'WP_SITEURL':site}
# No external traffic or mail. Do not set DISALLOW_FILE_MODS: WordPress maps
# update_plugins to do_not_allow with that setting, a separate test case.
cfg=['<?php',*(f"define('{k}','{v}');" for k,v in values.items()),"define('DISABLE_WP_CRON',true); define('WP_HTTP_BLOCK_EXTERNAL',true); define('AUTOMATIC_UPDATER_DISABLED',true);","define('WP_DEBUG',true); define('WP_DEBUG_DISPLAY',false);","define('AUTH_KEY','"+secrets.token_hex(32)+"'); define('AUTH_SALT','"+secrets.token_hex(32)+"');","$_SERVER['HTTP_HOST'] ??= '127.0.0.1:"+str(web_port)+"';","$_SERVER['REQUEST_URI'] ??= '/'; $table_prefix='qa_';","if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/'); require ABSPATH . 'wp-settings.php';"]
(wp/'wp-config.php').write_text('\n'.join(cfg),encoding='utf-8')
mu=wp/'wp-content/mu-plugins';mu.mkdir(exist_ok=True)
(mu/'qa-isolation.php').write_text("<?php\nadd_filter('pre_wp_mail',static fn()=>true);\nadd_filter('pre_http_request',static function($pre,$args,$url){return in_array(parse_url($url,PHP_URL_HOST),['127.0.0.1','localhost'],true)?$pre:new WP_Error('qa_external_disabled','QA external traffic disabled');},10,3);\n",encoding='utf-8')
php=[str(php_exe),'-n','-d',f'extension_dir={php_exe.parent/"ext"}','-d','memory_limit=512M','-d','display_errors=stderr','-d','log_errors=1','-d','error_reporting=-1']
for ext in ('mysqli','curl','mbstring','openssl','fileinfo','gd','zip','intl'):
    if (php_exe.parent/'ext'/f'php_{ext}.dll').is_file():php+=['-d',f'extension={ext}']
env=dict(os.environ,MYSQL_PWD=password,PYTHONUTF8='1',NO_PROXY='localhost,127.0.0.1')
def run(args,name,timeout=180,expected_exit=0):
    p=subprocess.run([str(x) for x in args],cwd=scratch,env=env,stdout=subprocess.PIPE,stderr=subprocess.STDOUT,timeout=timeout)
    data=p.stdout.decode('utf-8',errors='replace').replace(password,'[fixture password]')
    (scratch/(name+'.log')).write_text(data,encoding='utf-8')
    for line in data.splitlines():
        if line.startswith(('PASS ','FAIL ','VERSIONS ','TOTAL ','PHP Fatal','PHP Warning','PHP Parse','RPSUITE ')):print(line[:1000],flush=True)
    if p.returncode!=expected_exit:raise RuntimeError(f'{name} exit {p.returncode}; expected {expected_exit}; see {name}.log')
    print(name+' EXIT='+str(p.returncode),flush=True)
    return data
server=None
try:
    run([maria/'mariadb-install-db.exe',f'--datadir={db}',f'--port={db_port}',f'--password={password}','--silent'],'db-init')
    with (scratch/'mariadb.log').open('wb') as log:
        server=subprocess.Popen([str(maria/'mariadbd.exe'),'--no-defaults',f'--basedir={maria.parent}',f'--datadir={db}','--bind-address=127.0.0.1',f'--port={db_port}','--skip-log-bin'],cwd=scratch,env=env,stdout=log,stderr=subprocess.STDOUT)
        for _ in range(150):
            if server.poll() is not None:raise RuntimeError('MariaDB stopped')
            try:
                with socket.create_connection(('127.0.0.1',db_port),timeout=.2):break
            except OSError:time.sleep(.2)
        else:raise RuntimeError('MariaDB startup timed out')
        run([maria/'mariadb.exe','--no-defaults','-h','127.0.0.1','-P',str(db_port),'-u','root','--execute=CREATE DATABASE rpsuite_acceptance CHARACTER SET utf8mb4'],'db-create')
        run([*php,test_fixture,wp,'install'],'wp-install',240)
        import urllib.request, concurrent.futures
        with (scratch/'wordpress-http.log').open('wb') as http_log:
            http=subprocess.Popen([*php,'-S',f'127.0.0.1:{web_port}','-t',str(wp)],cwd=scratch,env=env,stdout=http_log,stderr=subprocess.STDOUT)
            try:
                for _ in range(100):
                    try:
                        with socket.create_connection(('127.0.0.1',web_port),timeout=.2):break
                    except OSError:time.sleep(.2)
                else:raise RuntimeError('WordPress HTTP startup timed out')
                run([*php,test_fixture,wp,'verify'],'recovery-integration')
                with concurrent.futures.ThreadPoolExecutor(max_workers=1) as pool:
                    holder=pool.submit(run,[*php,test_fixture,wp,'hold'],'lifecycle-lock-holder')
                    deadline=time.monotonic()+25
                    while not (scratch/'holder-ready').exists():
                        if holder.done():holder.result();raise RuntimeError('Lock holder exited before barrier')
                        if time.monotonic()>deadline:raise RuntimeError('Lock holder did not start')
                        time.sleep(.05)
                    run([*php,test_fixture,wp,'owner-attempt'],'concurrent-original-owner')
                    holder.result()
                def attempt(i):
                    output=run([*php,test_fixture,wp,'attempt'],f'concurrent-{i}')
                    return json.loads(next(l[8:] for l in output.splitlines() if l.startswith('RPSUITE ')))['outcome']
                with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
                    outcomes=list(pool.map(attempt,(1,2)))
                print('RACE_OUTCOMES='+json.dumps(outcomes),flush=True)
                assert sum(x in ('completed','completed_with_unverified_public_check') for x in outcomes)==1,'Expected exactly one successful finalization'
                assert sum(x in ('prstudio_admin_recovery_busy','prstudio_admin_recovery_not_stale','prstudio_admin_recovery_changed') for x in outcomes)==1,'Unexpected concurrent result'
                run([*php,test_fixture,wp,'readback'],'independent-readback')
                nonfile_fixture=root/'tests/integration/test-admin-nonfile-recovery-wordpress.php'
                run([*php,nonfile_fixture,wp,'normal','ordinary'],'nonfile-normal')
                def reserve(i):
                    result=run([*php,nonfile_fixture,wp,'reserve',str(i)],f'reserve-{i}')
                    return json.loads(next(l[8:] for l in result.splitlines() if l.startswith('RPSUITE ')))['outcome']
                with concurrent.futures.ThreadPoolExecutor(max_workers=4) as pool:
                    reservations=list(pool.map(reserve,range(1,21)))
                assert len(set(reservations))==20 and all(w.startswith('work_') for w in reservations)
                run([*php,nonfile_fixture,wp,'release','probe'],'reservations-readback')
                for case in ('commerce','settings','taxonomy','order','meta','term-delete','before','product'):
                    run([*php,nonfile_fixture,wp,'seed',case],f'nonfile-{case}-seed')
                    run([*php,nonfile_fixture,wp,'crash',case],f'nonfile-{case}-crash',expected_exit=77)
                    run([*php,nonfile_fixture,wp,'recover',case],f'nonfile-{case}-recover')
                with urllib.request.urlopen(site+'/',timeout=20) as response:
                    assert response.status==200
                    assert b'RpSuite recovery fixture' in response.read(2*1024*1024)
                print('PASS independent anonymous HTTP homepage',flush=True)
                print('INTEGRATION_PASS',flush=True)
            finally:
                http.terminate()
                try:http.wait(timeout=10)
                except subprocess.TimeoutExpired:http.kill();http.wait()
finally:
    if server is not None and server.poll() is None:
        try:
            subprocess.run([str(maria/'mariadb-admin.exe'),'--no-defaults','-h','127.0.0.1','-P',str(db_port),'-u','root','shutdown'],cwd=scratch,env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,timeout=15)
            server.wait(timeout=15)
        except Exception:
            server.terminate()
            try:server.wait(timeout=10)
            except subprocess.TimeoutExpired:server.kill();server.wait()
    # Remove the disposable database credentials from the preserved fixture.
    cfgpath=wp/'wp-config.php'
    if cfgpath.is_file():cfgpath.unlink()
    print('FIXTURE_SERVER_STOPPED='+str(server is None or server.poll() is not None),flush=True)
