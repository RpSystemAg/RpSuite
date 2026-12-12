from __future__ import annotations
import argparse,json,os,re,signal,sys,time,webbrowser
from pathlib import Path
from .db import Database
from .path_policy import RootPolicy
from .fs_provider import FilesystemProvider
from .search_sessions import SearchSessions
from .process_provider import ProcessProvider
from .supervisor import DurableObjectiveSupervisor
from .task_store import LocalTaskStore
from .secret_store import SecretStore
from .wordpress_transport import WordPressTransport
from .browser_provider import BrowserProvider
from .browser_bridge import BrowserBridgeManager
from .browser_identity import BrowserIdentityBroker
from .native_auth import ensure_native_host_secret
from .desktop_provider import DesktopProvider
from .dispatcher import Dispatcher
from .analysis_provider import AnalysisProvider
from .registry_provider import SkillWorkflowRegistry
from .workflow_executor import WorkflowExecutor
from .worker import OutboundWorker
from .api import Api

PORT=18887

def app_state_dir():
    isolated=os.environ.get('RPSUITE_STATE_ROOT','').strip()
    if isolated:return Path(os.path.expandvars(os.path.expanduser(isolated))).resolve()
    if os.name=='nt': return Path(os.environ.get('LOCALAPPDATA',Path.home()/'AppData/Local'))/'RpSuite'/'RP-Local-Agent'
    return Path(os.environ.get('XDG_STATE_HOME',Path.home()/'.local/state'))/'rpsuite-local-agent'

def load_config(base:Path):
    p=base/'agent-config.json'; cfg={}
    if p.exists(): cfg=json.loads(p.read_text(encoding='utf-8'))
    return cfg

def resolve_loopback_port(cfg):
    # An ephemeral/invalid port would make the API and native bridge disagree.
    value=os.environ.get('RPSUITE_PORT') or cfg.get('port',PORT)
    if isinstance(value,int) and not isinstance(value,bool):
        port=value
    elif isinstance(value,str) and re.fullmatch(r'[0-9]{1,5}',value.strip()):
        port=int(value.strip())
    else:
        raise ValueError('invalid loopback port: expected decimal integer 1024..65535')
    if not 1024<=port<=65535:
        raise ValueError('invalid loopback port: expected range 1024..65535')
    return port

def config_flag(cfg, name):
    value=cfg.get(name,False)
    if type(value) is not bool:
        raise ValueError(f'invalid {name}: expected JSON boolean')
    return value

def build(base:Path):
    cfg=load_config(base);port=resolve_loopback_port(cfg)
    full_access=config_flag(cfg,'full_access')
    follow_symlinks=config_flag(cfg,'follow_symlinks')
    state=app_state_dir();state.mkdir(parents=True,exist_ok=True)
    env_root=os.environ.get('RPSUITE_ALLOWED_ROOT')
    if env_root:
        configured_roots=[env_root]
    elif 'roots' in cfg:
        configured_roots=cfg['roots']
    else:
        configured_roots=[str(Path.home())]
    if (not isinstance(configured_roots,list) or not configured_roots
        or any(not isinstance(x,str) or not x.strip() for x in configured_roots)):
        raise ValueError('invalid roots: expected a nonempty list of path strings')
    roots=[Path(os.path.expandvars(os.path.expanduser(x))) for x in configured_roots]
    policy=RootPolicy.from_paths(roots,full_access=full_access,follow_symlinks=follow_symlinks)
    db=Database(state/'agent.sqlite3'); fs=FilesystemProvider(policy,db); proc=ProcessProvider(db,state/'process-logs'); sup=DurableObjectiveSupervisor(db); tasks=LocalTaskStore(db); secrets=SecretStore(state/'wordpress-credentials.json');wp=WordPressTransport(secrets)
    search=SearchSessions(db,policy)
    bridge=BrowserBridgeManager('127.0.0.1',port);browser=BrowserProvider(state/'browser',bridge);desktop=DesktopProvider(state/'desktop');registry=SkillWorkflowRegistry(db);analysis=AnalysisProvider(fs);dispatcher=Dispatcher(fs,proc,browser,desktop,registry,analysis,search=search);workflow_executor=WorkflowExecutor(registry,sup,dispatcher);dispatcher.workflow_executor=workflow_executor;worker=OutboundWorker(wp,tasks,dispatcher,sup)
    native_secret=ensure_native_host_secret(state);browser_identity=BrowserIdentityBroker(tasks,wp,SecretStore(state/'browser-identities.json'),f'http://127.0.0.1:{port}')
    pair_cache={'code':None,'at':0}
    def pair_code():
        if not pair_cache['code'] or time.time()-pair_cache['at']>480:
            pair_cache['code']=tasks.issue_pairing_code(600);pair_cache['at']=time.time()
        return pair_cache['code']
    api=Api('127.0.0.1',port,tasks,browser,dispatcher,sup,wp,worker,pair_code,bridge=bridge,browser_identity=browser_identity,native_secret=native_secret)
    return locals()

def shutdown_runtime(ctx):
    # Clean up every resource even when an earlier provider raises.
    try:ctx['worker'].stop()
    finally:
        try:ctx['api'].stop()
        finally:
            try:ctx['browser'].shutdown()
            finally:
                try:
                    if 'search' in ctx: ctx['search'].shutdown()
                finally:ctx['db'].close_all()

def run():
    ap=argparse.ArgumentParser(prog='rp-local-agent');ap.add_argument('--setup',action='store_true');ap.add_argument('--print-pairing-code',action='store_true');ap.add_argument('--health-once',action='store_true');args=ap.parse_args()
    base=Path(__file__).resolve().parent.parent;ctx=build(base);api=ctx['api'];worker=ctx['worker'];browser=ctx['browser'];pair_code=ctx['pair_code'];wp=ctx['wp']
    if args.print_pairing_code:
        try:
            print(pair_code())
            return 0
        finally:shutdown_runtime(ctx)
    try:
        api.start()
        ctx['search'].start_worker()
        if wp.creds():worker.start()
    except BaseException:
        shutdown_runtime(ctx)
        raise
    if args.health_once:
        try:
            print(json.dumps({'ok':True,'port':api.port,'browser':browser.status(),'wordpress_paired':bool(wp.creds())},indent=2))
            return 0
        finally:shutdown_runtime(ctx)
    if args.setup:
        try:webbrowser.open(f'http://127.0.0.1:{api.port}/setup')
        except Exception:pass
    print(f'RP Local Agent 3.1.0.83 listening on http://127.0.0.1:{api.port}')
    print('Browser Extension: Native Messaging bootstrap (no second pairing code).')
    stopped=False
    def stop(*_):
        nonlocal stopped;stopped=True
    signal.signal(signal.SIGINT,stop)
    if hasattr(signal,'SIGTERM'):signal.signal(signal.SIGTERM,stop)
    shutdown_request=app_state_dir()/'controller-stop.request'
    try:
        while not stopped:
            if shutdown_request.is_file():
                try:shutdown_request.unlink()
                except OSError:pass
                stopped=True
                break
            time.sleep(.25)
    finally:shutdown_runtime(ctx)
    return 0

if __name__=='__main__':raise SystemExit(run())
