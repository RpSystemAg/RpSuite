from __future__ import annotations
import os, queue, shutil, subprocess, sys, threading, time, uuid
from hmac import compare_digest
from hashlib import sha256
from pathlib import Path
from re import fullmatch
from urllib.parse import urlsplit
from .util import playwright_version, sha256_file

class BrowserProvider:
    def __init__(self,state_dir:Path,bridge_manager=None):
        self.state_dir=Path(state_dir);self.state_dir.mkdir(parents=True,exist_ok=True)
        self.bridge=bridge_manager
        self._pw=None;self._browser=None;self._contexts={};self._pages={};self._events={};self._lock=threading.RLock();self._extension_sessions={};self._bound_event_pages=set()
        self._calls=queue.Queue();self._owner_thread=None;self._owner_ident=None;self._owner_lock=threading.Lock();self._owner_ready=threading.Event()
        # Browser calls must never hang the Local API forever. A timeout
        # while in-flight means UNKNOWN EFFECT, not permission to retry.
        self._owner_call_timeout_seconds=180.0
        # One launch attempt per eligible browser profile within the recovery window.
        self._recent_extension_launches={}
        self._extension_launch_retry_seconds=120.0
        self._standalone_owners = {}
    def _owner_loop(self):
        self._owner_ident=threading.get_ident();self._owner_ready.set()
        while True:
            item=self._calls.get()
            if item is None:break
            fn,args,kwargs,response,cancelled,started,gate=item
            with gate:
                if cancelled.is_set():
                    response.put((False,TimeoutError('browser_owner_queue_cancelled_before_dispatch')))
                    continue
                started.set()
            try:response.put((True,fn(*args,**kwargs)))
            except BaseException as exc:response.put((False,exc))
        self._owner_ident=None
    def _ensure_owner(self):
        if self._owner_thread and self._owner_thread.is_alive():return
        with self._owner_lock:
            if self._owner_thread and self._owner_thread.is_alive():return
            self._owner_ready.clear();self._owner_thread=threading.Thread(target=self._owner_loop,daemon=True,name='rp-playwright-owner');self._owner_thread.start()
            if not self._owner_ready.wait(5):raise RuntimeError('playwright_owner_thread_start_timeout')
    def _call(self,fn,*args,**kwargs):
        if threading.get_ident()==self._owner_ident:return fn(*args,**kwargs)
        self._ensure_owner()
        response=queue.Queue(maxsize=1)
        cancelled=threading.Event();started=threading.Event();gate=threading.Lock()
        self._calls.put((fn,args,kwargs,response,cancelled,started,gate))
        try:
            ok,value=response.get(timeout=float(self._owner_call_timeout_seconds))
        except queue.Empty:
            # Synchronize with the owner so a timeout before dispatch cannot
            # become a late execution of a command after the caller gave up.
            with gate:
                cancelled.set()
                in_flight=started.is_set()
            if in_flight:
                raise TimeoutError('browser_owner_execution_outcome_unverified:readback_required:do_not_replay')
            raise TimeoutError('browser_owner_queue_timeout_before_dispatch:not_executed')
        if ok:return value
        raise value
    def _ensure(self):
        if self._pw:return
        from playwright.sync_api import sync_playwright
        self._pw=sync_playwright().start()
    def _status_impl(self):
        try:
            from playwright.sync_api import sync_playwright
            installed=callable(sync_playwright)
        except Exception:
            installed=False
        exe=self._find_browser();managed=None
        if installed and not exe:
            try:
                self._ensure();candidate=Path(self._pw.chromium.executable_path)
                if candidate.exists():managed=str(candidate)
            except Exception:managed=None
        chosen=exe or managed
        bridge=self.bridge.status() if self.bridge else {'ready':False,'available':False,'exact_extension_tab_binding':False}
        return {'configured':installed,'available':bool(installed and (chosen or bridge.get('available'))),'running':bool(self._browser) or bool(bridge.get('running')),'ready':bool(installed and (chosen or bridge.get('ready'))),'browser_executable':chosen,'browser_source':'system' if exe else ('playwright-managed' if managed else None),'engine':'microsoft/playwright-python','playwright_version':playwright_version(),'exact_extension_tab_binding':bool(bridge.get('exact_extension_tab_binding')),'standalone_browser_ready':bool(installed and chosen),'extension_bridge_ready':bool(bridge.get('ready')),'extension_connected_sessions':int(bridge.get('connected_sessions') or 0),'existing_browser_bridge':bridge}
    def status(self):return self._call(self._status_impl)
    def launch(self,headless=True,persistent_profile=None,viewport=None,dpr=1.0,record_video=False):return self._call(self._launch_impl,headless,persistent_profile,viewport,dpr,record_video)
    def connect_cdp(self,endpoint_url):return self._call(self._connect_cdp_impl,endpoint_url)
    def ensure_real_browser(self,browser_family='chrome',timeout=20.0):return self._call(self._ensure_real_browser_impl,browser_family,timeout)
    def act(self,sid,action,args=None):return self._call(self._act_impl,sid,action) if args is None else self._call(self._act_impl,sid,action,args)
    def close(self,sid):return self._call(self._close_impl,sid)
    def standalone_operation(self, operation, args):
        return self._call(self._standalone_operation, operation, args)

    def standalone_lifecycle_readback(self, operation, args, result):
        return self._call(self._standalone_lifecycle_readback, operation, args, result)

    def _standalone_lifecycle_readback(self, operation, args, result):
        sid = result.get('session_id') if operation == 'launch' else args.get('session_id')
        if (not isinstance(sid, str) or result.get('session_id') != sid
                or result.get('applicationAccepted') is not True):
            return None
        if operation == 'close':
            if sid in self._pages or sid in self._contexts or sid in self._standalone_owners:
                return None
            return {'method': 'playwright_session_state', 'action': operation,
                    'session_id': sid, 'present': False}
        page = self._pages.get(sid)
        owner = self._standalone_owners.get(sid)
        if (page is None or page.is_closed() or owner is None
                or not compare_digest(owner, args['_prstudio_owner_hash'])):
            return None
        if operation in ('click', 'fill', 'press'):
            return self._standalone_input_readback(page, operation, args, result, sid)
        observed_url = page.url
        if operation == 'launch' and observed_url != 'about:blank':
            return None
        if operation == 'navigate':
            requested = urlsplit(args['url'])
            observed = urlsplit(observed_url)
            if (observed.scheme, observed.netloc, observed.path or '/', observed.query, observed.fragment) != (
                requested.scheme, requested.netloc, requested.path or '/', requested.query, requested.fragment
            ):
                return None
        if observed_url != result.get('url'):
            return None
        return {'method': 'playwright_session_state', 'action': operation,
                'session_id': sid, 'present': True, 'url': observed_url}

    def _standalone_operation(self, operation, args):
        owner = args.get('_prstudio_owner_hash')
        if not isinstance(owner, str) or not fullmatch('[a-f0-9]{64}', owner):
            raise PermissionError('standalone_browser_owner_required')
        if operation == 'launch':
            if len(self._standalone_owners) >= 8:
                raise RuntimeError('standalone_browser_session_limit')
            result = self._launch_impl(headless=True, viewport={'width': 1280, 'height': 800})
            self._standalone_owners[result['session_id']] = owner
            return {**result, 'provider': 'playwright_local', 'applicationAccepted': True}

        sid = str(args.get('session_id', ''))
        bound = self._standalone_owners.get(sid)
        if bound is None or not compare_digest(bound, owner):
            raise PermissionError('standalone_browser_session_not_owned')
        timeout_ms = min(max(int(args.get('timeout_ms', 15000)), 500), 25000)
        if operation == 'navigate':
            url = str(args.get('url', ''))
            parsed = urlsplit(url)
            if parsed.scheme != 'https' or not parsed.hostname or parsed.username is not None or parsed.password is not None:
                raise ValueError('standalone_browser_https_url_required')
            result = self._act_impl(sid, 'navigate', {'url': url, 'wait_until': 'domcontentloaded', 'timeout_ms': timeout_ms})
            return {**result, 'session_id': sid, 'provider': 'playwright_local',
                    'applicationAccepted': isinstance(result.get('status'), int) and 200 <= result['status'] < 400}
        locator = {key: args[key] for key in ('selector', 'role', 'name', 'text', 'exact') if key in args}
        if operation == 'observe':
            return self._act_impl(sid, 'observe', {**locator, 'timeout_ms': timeout_ms, 'max_chars': args.get('max_chars', 6000)})
        if operation in ('click', 'fill', 'press'):
            return self._standalone_input(sid, operation, args, locator, timeout_ms)
        if operation == 'close':
            result = self._close_impl(sid)
            self._standalone_owners.pop(sid, None)
            return {**result, 'session_id': sid, 'provider': 'playwright_local', 'applicationAccepted': True}
        raise ValueError('standalone_browser_operation_unknown')

    @staticmethod
    def _input_digest(value):
        return sha256(value.encode('utf-8')).hexdigest()

    @staticmethod
    def _input_target(operation, args):
        target = {key: args[key] for key in ('selector', 'role', 'name', 'text', 'exact') if key in args}
        if operation == 'press' and not any(k in target for k in ('selector','role','text')):
            target = {'selector':'body'}
        return target

    @staticmethod
    def _input_postcondition(args):
        condition = args.get('postcondition')
        if condition is None:
            return None
        if (not isinstance(condition, dict) or set(condition) != {'selector','text'}
                or not isinstance(condition['selector'], str) or not 1 <= len(condition['selector']) <= 1000
                or not isinstance(condition['text'], str) or len(condition['text']) > 4000):
            raise ValueError('standalone_browser_invalid_postcondition')
        return condition

    def _input_text_state(self, page, condition, timeout):
        loc = page.locator(condition['selector'])
        count = loc.count()
        return count, self._input_digest(loc.inner_text(timeout=timeout)) if count == 1 else None

    def _standalone_input(self, sid, operation, args, locator, timeout):
        page = self._page(sid)
        target = self._input_target(operation,args)
        loc = self._locator(page,target)
        condition = self._input_postcondition(args) if operation != 'fill' else None
        result = {'ok':True,'session_id':sid,'provider':'playwright_local','target':target,
                  'applicationAccepted':False}
        if operation in ('fill','press'):
            field = 'value' if operation == 'fill' else 'key'
            value = args.get(field)
            if not isinstance(value,str) or len(value) > (4000 if operation=='fill' else 80):
                raise ValueError('standalone_browser_invalid_input')
        # A fill is proven by the exact input value, without returning plaintext.
        if operation == 'fill':
            loc.fill(value,timeout=timeout)
            if loc.count()==1:
                result['observed_sha256']=self._input_digest(loc.input_value(timeout=timeout))
                result['applicationAccepted']=result['observed_sha256']==self._input_digest(value)
            return result
        # A click/keypress dispatch is not proof of an application effect.
        # The caller can name an exact visible text postcondition; it must
        # become true rather than merely have been true before the action.
        before_count,before_digest=(self._input_text_state(page,condition,timeout) if condition else (0,None))
        if operation=='click':
            loc.click(timeout=timeout)
        else:
            loc.press(value,timeout=timeout)
        if condition:
            expected=self._input_digest(condition['text'])
            result.update(before_count=before_count,before_sha256=before_digest)
            deadline=time.monotonic()+min(timeout/1000,3.0)
            while True:
                count,digest=self._input_text_state(page,condition,timeout)
                if (count==1 and digest==expected) or time.monotonic()>=deadline:
                    break
                page.wait_for_timeout(50)
            result['observed_sha256']=digest
            result['applicationAccepted']=(before_count in (0,1) and before_digest!=expected
                and count==1 and digest==expected)
        return result

    def _standalone_input_readback(self,page,operation,args,result,sid):
        target=self._input_target(operation,args)
        if result.get('target')!=target:
            return None
        timeout=min(max(int(args.get('timeout_ms',15000)),500),25000)
        evidence={'method':'playwright_input_postcondition','action':operation,
                  'session_id':sid,'target':target,'present':True}
        if operation=='fill':
            loc=self._locator(page,target)
            if loc.count()!=1:return None
            expected=self._input_digest(args['value'])
            observed=self._input_digest(loc.input_value(timeout=timeout))
        else:
            condition=self._input_postcondition(args)
            if condition is None:return None
            expected=self._input_digest(condition['text'])
            count,observed=self._input_text_state(page,condition,timeout)
            before_count=result.get('before_count')
            before_digest=result.get('before_sha256')
            if count!=1 or before_count not in (0,1) or before_digest==expected:return None
            evidence.update(postcondition_selector_sha256=self._input_digest(condition['selector']),
                            before_count=before_count,before_sha256=before_digest)
            if operation=='press':evidence['key_sha256']=self._input_digest(args['key'])
        if expected!=observed or result.get('observed_sha256')!=observed:return None
        evidence.update(expected_sha256=expected,observed_sha256=observed)
        return evidence

    def shutdown(self):
        if not (self._owner_thread and self._owner_thread.is_alive()):return {'ok':True}
        result=self._call(self._shutdown_impl);t=self._owner_thread;self._calls.put(None)
        if t and t is not threading.current_thread():t.join(timeout=10)
        self._owner_thread=None;return result if result is not None else {'ok':True}
    def official_extension_status(self):
        if not self.bridge:return {'configured':False,'available':False,'running':False,'ready':False,'engine':'microsoft/playwright-python','reason':'browser_bridge_not_configured'}
        return self.bridge.status()
    def execute_extension(self,action,args=None,binding=None,profile_instance_id=None,browser_family=None):
        return self._call(self._execute_extension_impl,action,args or {},binding or {},profile_instance_id,browser_family)
    @staticmethod
    def _extension_action(action):
        mapping={
            'playwright_goto':'navigate','playwright_navigate':'navigate','playwright_reload':'reload',
            'playwright_go_back':'go_back','playwright_go_forward':'go_forward','playwright_click':'click',
            'playwright_double_click':'double_click','playwright_hover':'hover','playwright_focus':'focus','playwright_blur':'blur',
            'playwright_fill':'fill','playwright_type':'type','playwright_press':'press','playwright_select_option':'select',
            'playwright_check':'check','playwright_uncheck':'uncheck','playwright_content':'content','playwright_drag_and_drop':'drag',
            'playwright_upload_file':'upload','playwright_set_input_files':'upload','playwright_evaluate':'evaluate',
            'playwright_dom_snapshot':'dom_snapshot','playwright_accessibility_snapshot':'accessibility_snapshot',
            'playwright_locator_snapshot':'locator_snapshot','playwright_find_elements':'find',
            'playwright_screenshot':'screenshot','playwright_screenshot_page':'screenshot','playwright_screenshot_element':'screenshot','playwright_set_viewport':'viewport',
            'playwright_scroll':'scroll','playwright_wait_for_selector':'wait_for_selector','playwright_wait_for_url':'wait_for_url','playwright_wait_for_load_state':'wait_for_load_state',
            'playwright_console_report':'console_report','playwright_network_report':'network_report','playwright_network_idle_report':'network_report',
            'playwright_cookies':'cookies','playwright_get_cookies':'cookies','playwright_set_cookies':'set_cookies','playwright_clear_cookies':'clear_cookies','playwright_storage':'storage','playwright_start_trace':'trace_start','playwright_trace_start':'trace_start','playwright_stop_trace':'trace_stop','playwright_export_trace':'trace_stop',
            'playwright_download':'download','playwright_close_page':'close_tab','playwright_keyboard_sequence':'keyboard_sequence','playwright_pointer_sequence':'pointer_sequence',
        }
        return mapping.get(str(action or ''))
    def _ensure_extension_playwright(self,bridge_session):
        self._ensure();key=bridge_session.session_id;rec=self._extension_sessions.get(key)
        endpoint=self.bridge.cdp_endpoint(bridge_session)
        model=bridge_session.model
        if rec:
            browser=rec.get('browser')
            # A stable profile/session UUID is not a stable transport. The
            # old Playwright connection can report connected until its event
            # loop processes EOF. Never reuse it across a replaced model/token.
            try:
                if (browser and rec.get('model') is model
                        and rec.get('endpoint')==endpoint and browser.is_connected()):
                    return rec
            except Exception:pass
            self._extension_sessions.pop(key,None)
            sid=rec['sid']
            self._contexts.pop(sid,None)
            if browser:
                try:browser.close()
                except Exception:pass
        browser=self._pw.chromium.connect_over_cdp(endpoint,timeout=15000,no_defaults=True)
        contexts=browser.contexts
        if not contexts:raise RuntimeError('extension_bridge_has_no_context')
        ctx=contexts[0];sid='extension:'+key
        rec={'browser':browser,'context':ctx,'sid':sid,'endpoint':endpoint,'model':model};self._extension_sessions[key]=rec;self._contexts[sid]=ctx;self._event_state(sid)
        for page in ctx.pages:self._bind_extension_page_once(sid,page)
        ctx.on('page',lambda page:self._bind_extension_page_once(sid,page))
        return rec
    def _bind_extension_page_once(self,sid,page):
        key=(sid,id(page))
        if key not in self._bound_event_pages:
            self._bound_event_pages.add(key);self._bind_page(sid,page)
        return page
    def _page_target_id(self,ctx,page):
        session=None
        try:
            session=ctx.new_cdp_session(page);info=session.send('Target.getTargetInfo') or {};return str((info.get('targetInfo') or {}).get('targetId') or '')
        finally:
            if session:
                try:session.detach()
                except Exception:pass
    def _exact_extension_page(self,bridge_session,rec,tab_id,timeout=5.0):
        deadline=time.time()+timeout;target=''
        while time.time()<deadline and not target:
            info=bridge_session.model.target_info_for_tab(int(tab_id))
            target=str((info or {}).get('targetId') or '')
            if not target:time.sleep(.03)
        if not target:raise RuntimeError('extension_target_id_unavailable')
        ctx=rec['context']
        observed_target_ids=set()
        observed_failures=set()
        while time.time()<deadline:
            for page in list(ctx.pages):
                try:
                    observed=self._page_target_id(ctx,page)
                    if observed==target:return self._bind_extension_page_once(rec['sid'],page)
                    if observed:observed_target_ids.add(observed[:64])
                except Exception as exc:
                    observed_failures.add((type(exc).__name__+':'+str(exc))[:160])
            time.sleep(.05)
        # Diagnostics are limited to CDP IDs and error codes: no tab URLs,
        # user page contents, identity tokens, cookies or personal metadata.
        raise RuntimeError('playwright_exact_tab_mapping_failed:expected='+target[:64]+
            ':observed='+','.join(sorted(observed_target_ids)[:3])+
            ':errors='+','.join(sorted(observed_failures)[:3]))
    def _execute_extension_impl(self,action,args,binding,profile_instance_id,browser_family):
        if not self.bridge:raise RuntimeError('browser_extension_required')
        family=str(browser_family or args.get('browser_family') or args.get('browser') or '').lower() or None
        if family in ('real_chrome','google_chrome'):family='chrome'
        if family in ('msedge','microsoft_edge'):family='edge'
        session=self.bridge.resolve(profile_instance_id=profile_instance_id,browser_family=family)
        # Extension-owned lifecycle path. Chrome is the source of truth for its
        # tab IDs; Playwright's Target.attachToBrowserTarget is unavailable via
        # chrome.debugger, so do not infer a page mapping from matching URLs.
        if action=='playwright_bridge_create_owned_tab':
            from urllib.parse import urlsplit
            if str((binding or {}).get('mode') or '')!='new':
                raise PermissionError('browser_new_tab_binding_required')
            requested_url=str((args or {}).get('url') or 'about:blank').strip()
            parsed=urlsplit(requested_url)
            if requested_url!='about:blank' and (parsed.scheme not in ('http','https') or not parsed.hostname):
                raise ValueError('browser_bridge_tab_url_not_allowed')
            tab=session.bind({'mode':'new','url':requested_url},
                action='playwright_new_page',arguments={'url':requested_url,'active':False})['tab']
            tid=int(tab['id'])
            session.bridge_created_tab_ids.add(tid)
            return {'ok':True,'handled':True,'engine':'rpsuite-chrome-extension',
                'transport':'authenticated_native_websocket','tab_id':tid,
                'created':True,'created_tab_url':requested_url,
                'ownership':'bridge_created_exact_tab_id','browser_session_id':session.session_id}
        if action=='playwright_bridge_close_owned_tab':
            try:tid=int((binding or {}).get('tab_id'))
            except (ValueError,TypeError):raise ValueError('browser_exact_tab_id_required')
            if tid not in session.bridge_created_tab_ids or tid not in session.bound_tabs:
                raise PermissionError('browser_tab_not_created_by_this_bridge_session')
            visible=[t for t in session.list_tabs() if int(t.get('id') or 0)==tid]
            if len(visible)!=1:raise PermissionError('browser_created_tab_readback_required')
            expected_url=str((args or {}).get('expected_url') or '')
            actual_url=str(visible[0].get('url') or '')
            if not expected_url or actual_url!=expected_url:
                raise PermissionError('browser_created_tab_url_scope_changed')
            # The MV3 bridge independently verifies ownedTabs AND live scope;
            # a stale or manually adopted tab cannot be removed by this path.
            session.send_extension('chrome.tabs.remove',[tid],timeout=10.0)
            if any(int(t.get('id') or 0)==tid for t in session.list_tabs()):
                raise RuntimeError('browser_tab_close_readback_not_verified')
            session.bridge_created_tab_ids.discard(tid)
            session.bound_tabs.pop(tid,None)
            session.model.remove_tab(tid)
            return {'ok':True,'handled':True,'engine':'rpsuite-chrome-extension',
                'transport':'authenticated_native_websocket','tab_id':tid,
                'removed':True,'verified':True,'ownership':'bridge_created_exact_tab_id'}
        direct_args=dict(args or {})
        raw_tab=(binding or {}).get('chrome_tab_id',(binding or {}).get('tab_id'))
        if raw_tab is not None and not direct_args.get('tab_id') and not direct_args.get('tabId'):direct_args['tab_id']=int(raw_tab)
        mode=str((binding or {}).get('mode') or '').lower()
        if mode=='new':direct_args['new_tab']=True
        if (binding or {}).get('window_id') is not None and not direct_args.get('window_id'):direct_args['window_id']=int((binding or {})['window_id'])
        # Fast path: execute the already-compiled action inside the resident Browser Extension.
        # This avoids a second queue, CDP re-binding, and Playwright postcondition wrappers for ordinary UI work.
        if str(direct_args.get('_execution_engine') or direct_args.get('execution_engine') or 'resident').lower()!='official_playwright':
            timeout=max(5.0,min(float(direct_args.get('timeout_ms',direct_args.get('timeout',60000)) or 60000)/1000.0+5.0,130.0))
            result=session.send_extension('rpsuite.executeAction',[{'action':str(action),'arguments':direct_args}],timeout=timeout)
            # Model-oriented evidence is an additive view of the exact extension
            # result. Transport success must not be mistaken for a verified UI effect.
            turn=result.get('turnReceipt') if isinstance(result,dict) else None
            feedback=result.get('modelFeedback') if isinstance(result,dict) else None
            observation=result.get('turnObservation') if isinstance(result,dict) else None
            verdict=turn.get('verified') if isinstance(turn,dict) and isinstance(turn.get('verified'),bool) else None
            if verdict is None and isinstance(feedback,dict):
                verified=feedback.get('action',{}).get('verified')
                if isinstance(verified,bool):verdict=verified
            readback=bool(isinstance(feedback,dict) and isinstance(feedback.get('continuation'),dict)
                and feedback['continuation'].get('readback_required_before_retry') is True)
            tid=result.get('tabId') if isinstance(result,dict) else None
            if tid is None and isinstance(turn,dict):tid=turn.get('tab_id')
            lane=str(direct_args.get('_prstudio_lane_id') or direct_args.get('lane_id') or '')
            return {'ok':True,'handled':True,'direct':True,'engine':'rpsuite-resident-browser',
                'transport':'native-messaging-websocket','browser_session_id':session.session_id,
                'target_binding':'resident_owned_tab','tab_id':tid,'lane_id':lane or None,
                'verified':verdict,'model_feedback':feedback,'turn_receipt':turn,
                'turn_observation':observation,'readback_required_before_retry':readback,
                'result':result}
        if str(action)=='playwright_list_pages':
            tabs=session.list_tabs();return {'ok':True,'handled':True,'engine':'microsoft/playwright-python','transport':'rp-extension-protocol-v2','browser_session_id':session.session_id,'pages':[{'tab_id':t.get('id'),'window_id':t.get('windowId'),'url':t.get('url',''),'title':t.get('title',''),'active':bool(t.get('active'))} for t in tabs]}
        bind=session.bind(binding,action=str(action),arguments=args);tab=bind['tab'];tab_id=int(tab['id'])
        rec=self._ensure_extension_playwright(session);page=self._exact_extension_page(session,rec,tab_id)
        sid=rec['sid'];self._pages[sid]=page
        if str(action)=='playwright_new_page':
            if args.get('url') and page.url!=str(args.get('url')):
                page.goto(str(args['url']),wait_until=args.get('wait_until','load'),timeout=min(max(int(args.get('timeout_ms',15000)),500),120000))
            dom=page.evaluate("() => ({readyState: document.readyState, hasDocumentElement: !!document.documentElement})")
            result={'ok':True,'url':page.url,'title':page.title(),'created':True,'ownedBeforeNavigation':True,'domEvidence':dom}
        else:
            mapped=self._extension_action(action)
            if not mapped:raise ValueError('unsupported_extension_playwright_action:'+str(action))
            result=self._act_impl(sid,mapped,args)
        return {'ok':True,'handled':True,'engine':'microsoft/playwright-python','playwright_version':playwright_version(),'transport':'rp-extension-protocol-v2','protocol_version':2,'browser_session_id':session.session_id,'tab_id':tab_id,'window_id':tab.get('windowId'),'target_binding':'exact_tab_id','result':result}
    def _find_real_browser(self,browser_family='chrome'):
        family=str(browser_family or 'chrome').lower()
        if family in ('real_chrome','google_chrome'):family='chrome'
        if family in ('msedge','microsoft_edge'):family='edge'
        env_name='RPSUITE_EDGE_EXECUTABLE' if family=='edge' else 'RPSUITE_CHROME_EXECUTABLE'
        env=os.environ.get(env_name,'').strip()
        if env and Path(env).is_file():return env
        if os.name=='nt':
            names=['msedge.exe'] if family=='edge' else ['chrome.exe']
            rels=[r'Microsoft\Edge\Application\msedge.exe'] if family=='edge' else [r'Google\Chrome\Application\chrome.exe']
            for n in names:
                found=shutil.which(n)
                if found:return found
            for base in [os.environ.get('PROGRAMFILES',''),os.environ.get('PROGRAMFILES(X86)',''),os.environ.get('LOCALAPPDATA','')]:
                for rel in rels:
                    candidate=Path(base)/rel
                    if base and candidate.is_file():return str(candidate)
            return None
        names=['microsoft-edge','microsoft-edge-stable'] if family=='edge' else ['google-chrome','google-chrome-stable','chromium','chrome']
        for name in names:
            found=shutil.which(name)
            if found:return found
        return None
    @staticmethod
    def _native_extension_id():
        path=Path(__file__).resolve().parents[1]/'native-extension-id.txt'
        extension_id=path.read_text(encoding='ascii').strip()
        if len(extension_id)!=32 or not all('a'<=x<='p' for x in extension_id):
            raise RuntimeError('rpsuite_native_extension_id_invalid')
        return extension_id

    @classmethod
    def _installed_extension_profile(cls,browser_family='chrome'):
        # Browser profiles are isolated identities. Only an already-installed
        # RpSuite extension identifies a valid, launchable profile.
        if os.name!='nt':return None
        import json
        root=Path(os.environ.get('LOCALAPPDATA') or '')
        if not root.is_absolute():raise RuntimeError('localappdata_unavailable')
        family=str(browser_family or 'chrome').lower()
        vendor=Path('Microsoft/Edge/User Data') if family=='edge' else Path('Google/Chrome/User Data')
        folder=root/vendor
        try:
            cache=json.loads((folder/'Local State').read_text(encoding='utf-8')).get('profile',{}).get('info_cache',{})
        except (OSError,ValueError,UnicodeError) as e:
            raise RuntimeError('browser_profile_inventory_unavailable') from e
        if not isinstance(cache,dict):raise RuntimeError('browser_profile_inventory_invalid')
        extension_id=cls._native_extension_id()
        eligible=[]
        for profile in sorted(cache):
            if not isinstance(profile,str) or not profile or profile in ('.','..') or chr(92) in profile or '/' in profile:continue
            prefs=folder/profile/'Secure Preferences'
            try:
                row=json.loads(prefs.read_text(encoding='utf-8')).get('extensions',{}).get('settings',{}).get(extension_id)
            except (OSError,ValueError,UnicodeError):
                continue
            if not isinstance(row,dict) or not row:continue
            if row.get('state') == 0 or row.get('disable_reasons') not in (None,0,[],{}):
                continue
            eligible.append(profile)
        if not eligible:raise RuntimeError('rpsuite_browser_profile_not_found')
        if len(eligible)>1:raise RuntimeError('rpsuite_browser_profile_selection_required')
        return eligible[0]

    def _ensure_real_browser_impl(self,browser_family='chrome',timeout=20.0):
        if not self.bridge:raise RuntimeError('browser_extension_required')
        family=str(browser_family or 'chrome').lower()
        if family in ('real_chrome','google_chrome'):family='chrome'
        if family in ('msedge','microsoft_edge'):family='edge'
        if family not in ('chrome','edge'):raise ValueError('real_browser_family_must_be_chrome_or_edge')
        try:
            session=self.bridge.resolve(browser_family=family)
            return {'ok':True,'already_connected':True,'browser_family':family,'browser_session_id':session.session_id,'launch_flags':[]}
        except Exception as exc:
            if 'multiple_browser_profiles' in str(exc):raise
        exe=self._find_real_browser(family)
        if not exe:raise RuntimeError(f'{family}_executable_not_found')
        # Reuse the sole extension-enabled profile; never select by user name,
        # force a new window, or navigate to the side panel as a recovery trick.
        flags=[]
        profile=None
        if os.name=='nt':
            profile=self._installed_extension_profile(family)
            flags=[f'--profile-directory={profile}']
        launch_key=(family,profile)
        last=self._recent_extension_launches.get(launch_key)
        now=time.monotonic()
        if last is not None and now-last < self._extension_launch_retry_seconds:
            raise RuntimeError('browser_extension_launch_recently_attempted:verify_profile_and_connection_before_retry')
        self._recent_extension_launches[launch_key]=now
        try:
            subprocess.Popen([exe,*flags],stdin=subprocess.DEVNULL,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,
                close_fds=(os.name!='nt'),creationflags=(getattr(subprocess,'CREATE_NO_WINDOW',0) if os.name=='nt' else 0))
        except Exception:
            self._recent_extension_launches.pop(launch_key,None)
            raise
        deadline=time.time()+max(1.0,min(float(timeout),60.0))
        last='browser_extension_required'
        while time.time()<deadline:
            try:
                session=self.bridge.resolve(browser_family=family)
                return {'ok':True,'launched':True,'browser_family':family,'browser_session_id':session.session_id,'executable':exe,'launch_flags':flags,'extension_connected':True}
            except Exception as exc:
                last=str(exc)
                if 'multiple_browser_profiles' in last:raise
                time.sleep(.2)
        raise RuntimeError(f'browser_extension_required:{family}:launched_but_extension_not_connected:{last}')

    def _find_browser(self):
        env=os.environ.get('RPSUITE_BROWSER_EXECUTABLE','').strip()
        if env and Path(env).exists():return env
        names=['msedge.exe','chrome.exe','chromium.exe'] if os.name=='nt' else ['chromium','google-chrome','chrome','microsoft-edge']
        for n in names:
            p=shutil.which(n)
            if p:return p
        if os.name=='nt':
            envs=[os.environ.get('PROGRAMFILES',''),os.environ.get('PROGRAMFILES(X86)',''),os.environ.get('LOCALAPPDATA','')]
            rels=[r'Microsoft\Edge\Application\msedge.exe',r'Google\Chrome\Application\chrome.exe']
            for base in envs:
                for rel in rels:
                    p=Path(base)/rel
                    if base and p.exists():return str(p)
        return None
    def _install_managed_chromium(self):
        cp=subprocess.run([sys.executable,'-m','playwright','install','chromium'],capture_output=True,text=True,timeout=600)
        if cp.returncode!=0:raise RuntimeError('playwright_chromium_install_failed:'+((cp.stderr or cp.stdout)[-4000:]))
        return True
    def _playwright_ffmpeg_location(self):
        # `install --dry-run` is local-only and reports the exact cache location
        # selected by the installed Playwright version. This avoids needless
        # network access on every video session and keeps the provider aligned
        # with Playwright's pinned FFmpeg revision.
        cp=subprocess.run([sys.executable,'-m','playwright','install','--dry-run','ffmpeg'],capture_output=True,text=True,timeout=30)
        text=(cp.stdout or '')+'\n'+(cp.stderr or '')
        if cp.returncode!=0:return None
        for line in text.splitlines():
            if line.strip().lower().startswith('install location:'):
                raw=line.split(':',1)[1].strip()
                if raw:return Path(os.path.expandvars(os.path.expanduser(raw)))
        return None
    def _video_encoder_ready(self):
        loc=self._playwright_ffmpeg_location()
        if not loc:return False
        names=('ffmpeg-win64.exe','ffmpeg-linux','ffmpeg-mac')
        return any((loc/name).is_file() for name in names)
    def _ensure_video_encoder(self):
        # Playwright video uses its pinned FFmpeg helper even when Chrome/Edge is
        # the browser. Do not hit the network when that helper is already present.
        if self._video_encoder_ready():return True
        cp=subprocess.run([sys.executable,'-m','playwright','install','ffmpeg'],capture_output=True,text=True,timeout=600)
        if cp.returncode!=0:raise RuntimeError('playwright_ffmpeg_install_failed:'+((cp.stderr or cp.stdout)[-4000:]))
        if not self._video_encoder_ready():raise RuntimeError('playwright_ffmpeg_install_incomplete')
        return True
    def _event_state(self,sid):
        return self._events.setdefault(sid,{'console':[],'network':[],'dialogs':[]})
    def _bind_page(self,sid,page):
        ev=self._event_state(sid)
        def bounded(bucket,item,limit=1000):
            bucket.append(item)
            if len(bucket)>limit:del bucket[:-limit]
        page.on('console',lambda msg:bounded(ev['console'],{'type':msg.type,'text':msg.text,'location':msg.location}))
        page.on('request',lambda req:bounded(ev['network'],{'event':'request','method':req.method,'url':req.url,'resource_type':req.resource_type}))
        page.on('response',lambda res:bounded(ev['network'],{'event':'response','status':res.status,'url':res.url}))
        def dialog(d):
            bounded(ev['dialogs'],{'type':d.type,'message':d.message,'default_value':d.default_value})
            # Do not leave a modal dialog wedged if caller did not preconfigure handling.
            try:d.dismiss()
            except Exception:pass
        page.on('dialog',dialog)
        return page
    def _launch_impl(self,headless=True,persistent_profile=None,viewport=None,dpr=1.0,record_video=False):
        self._ensure();exe=self._find_browser();kwargs={'headless':bool(headless)}
        if record_video:self._ensure_video_encoder()
        if exe:kwargs['executable_path']=exe
        sid=str(uuid.uuid4());video_dir=str(self.state_dir/'video'/sid) if record_video else None
        if persistent_profile:
            pk=dict(kwargs);pk['user_data_dir']=str(persistent_profile)
            if viewport:pk['viewport']=viewport
            if dpr:pk['device_scale_factor']=float(dpr)
            if video_dir:pk['record_video_dir']=video_dir
            ctx=self._pw.chromium.launch_persistent_context(**pk);browser=None
        else:
            if self._browser and not self._browser.is_connected(): self._browser=None
            if not self._browser:
                try:self._browser=self._pw.chromium.launch(**kwargs)
                except Exception as e:
                    if not exe and ('Executable doesn' in str(e) or 'executable' in str(e).lower()):
                        self._install_managed_chromium();self._browser=self._pw.chromium.launch(**kwargs)
                    else:raise
            browser=self._browser;ck={}
            if viewport:ck['viewport']=viewport
            if dpr:ck['device_scale_factor']=float(dpr)
            if video_dir:ck['record_video_dir']=video_dir
            ctx=browser.new_context(**ck)
        self._contexts[sid]=ctx;self._event_state(sid)
        for q in ctx.pages:self._bind_page(sid,q)
        page=ctx.pages[0] if ctx.pages else self._bind_page(sid,ctx.new_page());self._pages[sid]=page
        return {'session_id':sid,'url':page.url,'viewport':page.viewport_size,'dpr':page.evaluate('window.devicePixelRatio'),'video_dir':video_dir,'persistent_profile':str(persistent_profile) if persistent_profile else None}
    def _connect_cdp_impl(self,endpoint_url):
        self._ensure();browser=self._pw.chromium.connect_over_cdp(endpoint_url);sid=str(uuid.uuid4())
        contexts=browser.contexts
        if not contexts:raise RuntimeError('cdp_browser_has_no_context')
        ctx=contexts[0];page=ctx.pages[0] if ctx.pages else ctx.new_page();self._contexts[sid]=ctx;self._bind_page(sid,page);self._pages[sid]=page
        return {'session_id':sid,'url':page.url,'pages':len(ctx.pages),'transport':'cdp'}
    def _page(self,sid):
        p=self._pages.get(sid)
        if not p:raise KeyError('browser_session_not_found')
        return p
    def _locator(self,p,args):
        if args.get('selector'):return p.locator(args['selector'])
        if args.get('role'):
            kw={}
            if args.get('name') is not None:
                kw['name']=args['name']
                if 'exact' in args:
                    kw['exact']=bool(args['exact'])
            return p.get_by_role(args['role'],**kw)
        if args.get('text') is not None:return p.get_by_text(str(args['text']),exact=bool(args.get('exact',False)))
        raise ValueError('selector_role_or_text_required')
    @staticmethod
    def _element_effect_state(locator):
        if locator is None:return None
        try:
            return locator.evaluate("""(el) => ({
              tag: String(el.tagName || ''), id: String(el.id || ''),
              value: ('value' in el) ? String(el.value ?? '') : null,
              checked: ('checked' in el) ? Boolean(el.checked) : null,
              selectedIndex: ('selectedIndex' in el) ? Number(el.selectedIndex) : null,
              ariaExpanded: el.getAttribute?.('aria-expanded') ?? null,
              ariaPressed: el.getAttribute?.('aria-pressed') ?? null,
              ariaSelected: el.getAttribute?.('aria-selected') ?? null,
              hidden: Boolean(el.hidden), disabled: Boolean(el.disabled),
              className: String(el.getAttribute?.('class') || ''),
              childCount: Number(el.childElementCount || 0),
              text: String(el.innerText || el.textContent || '').slice(0, 1000)
            })""")
        except Exception:return None
    def _start_effect_probe(self,sid,p,locator=None):
        token=str(uuid.uuid4());ev=self._event_state(sid);target=self._element_effect_state(locator)
        try:
            document=p.evaluate("""(token) => {
              const state = (el) => el ? {
                tag:String(el.tagName||''), id:String(el.id||''), name:String(el.getAttribute?.('name')||''),
                type:String(el.getAttribute?.('type')||''), value:('value' in el)?String(el.value??''):null,
                checked:('checked' in el)?Boolean(el.checked):null
              } : null;
              const root = document.documentElement;
              const record = { count: 0, observer: null };
              if (root && typeof MutationObserver === 'function') {
                record.observer = new MutationObserver((items) => { record.count += items.length; });
                record.observer.observe(root, {subtree:true, childList:true, attributes:true, characterData:true});
              }
              globalThis.__rpsuiteEffectProbes ||= Object.create(null);
              globalThis.__rpsuiteEffectProbes[token] = record;
              return {url:String(location.href), active:state(document.activeElement), scrollX:Number(scrollX||0), scrollY:Number(scrollY||0)};
            }""",token)
        except Exception:
            document={'url':str(getattr(p,'url','') or ''),'active':None,'scrollX':None,'scrollY':None}
        return {'token':token,'url':str(getattr(p,'url','') or ''),'document':document,'target':target,'network':len(ev.get('network') or [])}
    def _finish_effect_probe(self,sid,p,probe,locator=None,wait_ms=120):
        try:
            if wait_ms:p.wait_for_timeout(max(0,min(int(wait_ms),500)))
        except Exception:pass
        after_url=str(getattr(p,'url','') or '')
        target_after=self._element_effect_state(locator)
        document_after=None;mutations=0
        try:
            document_after=p.evaluate("""(token) => {
              const state = (el) => el ? {
                tag:String(el.tagName||''), id:String(el.id||''), name:String(el.getAttribute?.('name')||''),
                type:String(el.getAttribute?.('type')||''), value:('value' in el)?String(el.value??''):null,
                checked:('checked' in el)?Boolean(el.checked):null
              } : null;
              const record = globalThis.__rpsuiteEffectProbes?.[token];
              const count = Number(record?.count || 0);
              try { record?.observer?.disconnect(); } catch {}
              if (globalThis.__rpsuiteEffectProbes) delete globalThis.__rpsuiteEffectProbes[token];
              return {url:String(location.href), active:state(document.activeElement), scrollX:Number(scrollX||0), scrollY:Number(scrollY||0), mutations:count};
            }""",probe.get('token'))
            mutations=int((document_after or {}).get('mutations') or 0)
        except Exception:pass
        ev=self._event_state(sid);network_delta=max(0,len(ev.get('network') or [])-int(probe.get('network') or 0))
        before_doc=probe.get('document') or {};after_doc=document_after or {}
        url_changed=bool(after_url and after_url!=str(probe.get('url') or ''))
        target_changed=probe.get('target') is not None and target_after is not None and probe.get('target')!=target_after
        active_changed=bool(before_doc.get('active')!=after_doc.get('active')) if document_after is not None else False
        scroll_changed=bool((before_doc.get('scrollX'),before_doc.get('scrollY'))!=(after_doc.get('scrollX'),after_doc.get('scrollY'))) if document_after is not None else False
        observed=bool(url_changed or target_changed or mutations>0 or active_changed or scroll_changed)
        strength='transport_or_ui_dispatch'
        if url_changed:strength='url_transition'
        elif target_changed:strength='target_dom_state_readback'
        elif mutations>0:strength='dom_mutation_readback'
        elif active_changed:strength='active_element_readback'
        elif scroll_changed:strength='scroll_state_readback'
        return {'observed':observed,'strength':strength,'urlChanged':url_changed,'targetStateChanged':target_changed,'domMutations':mutations,'activeElementChanged':active_changed,'scrollChanged':scroll_changed,'networkEvents':network_delta,'beforeTarget':probe.get('target'),'afterTarget':target_after}
    @staticmethod
    def _effect_acceptance(effect):
        return {'applicationAccepted':True,'verificationStrength':str(effect.get('strength') or 'application_readback')} if effect.get('observed') is True else {}

    def _observe(self, sid, page, args, timeout):
        if sid.startswith('extension:') or self._browser is None or page.context.browser is not self._browser:
            raise ValueError('standalone_browser_session_required')

        deadline = time.monotonic() + timeout / 1000

        def remaining_ms():
            remaining = int((deadline - time.monotonic()) * 1000)
            if remaining <= 0:
                raise TimeoutError('browser_observation_deadline')
            return remaining

        locator = self._locator(page, args if any(key in args for key in ('selector', 'role', 'text')) else {'selector': 'body'})
        locator.wait_for(state='visible', timeout=remaining_ms())
        document_marker = '() => ({url: location.href, timeOrigin: performance.timeOrigin})'
        before = page.evaluate(document_marker)
        if not before['url'].startswith(('https://', 'http://')):
            raise ValueError('browser_observation_web_document_required')
        max_chars = min(max(int(args.get('max_chars', 6000)), 1), 24000)
        text = locator.inner_text(timeout=remaining_ms())
        title = page.title()
        directory = self.state_dir / 'screenshots'
        directory.mkdir(parents=True, exist_ok=True)
        path = directory / f'{uuid.uuid4()}.png'
        try:
            page.screenshot(path=str(path), timeout=remaining_ms(), full_page=False)
            if page.evaluate(document_marker) != before:
                raise RuntimeError('browser_observation_document_changed')
            artifact = {'path': str(path), 'sha256': sha256_file(path), 'bytes': path.stat().st_size}
        except BaseException:
            path.unlink(missing_ok=True)
            raise

        return {'ok': True, 'session_id': sid, 'provider': 'playwright_local', 'url': before['url'],
                'title': title, 'text': text[:max_chars], 'truncated': len(text) > max_chars,
                'viewport': page.viewport_size, 'screenshot': artifact}

    def _act_impl(self,sid,action,args=None):
        args=args or {};p=self._page(sid);timeout=min(max(int(args.get('timeout_ms',15000)),500),120000)
        if action == 'observe':
            return self._observe(sid, p, args, timeout)
        if action in ('navigate','goto'):
            r=p.goto(args['url'],wait_until=args.get('wait_until','load'),timeout=timeout);return {'url':p.url,'status':getattr(r,'status',None),'title':p.title()}
        if action=='go_back':
            before=p.url;r=p.go_back(wait_until=args.get('wait_until','load'),timeout=timeout);after=p.url;accepted=bool(r is not None or after!=before)
            return {'url':after,'status':getattr(r,'status',None),'before':{'url':before},'after':{'url':after},'applicationAccepted':accepted,'verificationStrength':'browser_history_readback'}
        if action=='go_forward':
            before=p.url;r=p.go_forward(wait_until=args.get('wait_until','load'),timeout=timeout);after=p.url;accepted=bool(r is not None or after!=before)
            return {'url':after,'status':getattr(r,'status',None),'before':{'url':before},'after':{'url':after},'applicationAccepted':accepted,'verificationStrength':'browser_history_readback'}
        if action=='reload':
            r=p.reload(wait_until=args.get('wait_until','load'),timeout=timeout);return {'url':p.url,'status':getattr(r,'status',None),'title':p.title(),'applicationAccepted':True,'verificationStrength':'browser_navigation_readback'}
        if action=='set_content':
            p.set_content(str(args.get('html','')),wait_until=args.get('wait_until','load'),timeout=timeout);return {'ok':True,'url':p.url,'title':p.title()}
        if action=='click':
            loc=self._locator(p,args);probe=self._start_effect_probe(sid,p,loc);loc.click(button=args.get('button','left'),click_count=int(args.get('click_count',1)),timeout=timeout);effect=self._finish_effect_probe(sid,p,probe,loc,args.get('effect_wait_ms',120));after_url=p.url
            return {'ok':True,'url':after_url,'before':{'url':probe.get('url')},'after':{'url':after_url},'targetHitVerified':True,'effectEvidence':effect,**self._effect_acceptance(effect)}
        if action=='coordinate_click':
            probe=self._start_effect_probe(sid,p);p.mouse.click(float(args['x']),float(args['y']),button=args.get('button','left'),click_count=int(args.get('click_count',1)));effect=self._finish_effect_probe(sid,p,probe,None,args.get('effect_wait_ms',120));return {'ok':True,'coordinate_space':'css_pixels','x':float(args['x']),'y':float(args['y']),'dpr':p.evaluate('window.devicePixelRatio'),'effectEvidence':effect,**self._effect_acceptance(effect)}
        if action=='double_click':
            loc=self._locator(p,args);probe=self._start_effect_probe(sid,p,loc);loc.dblclick(button=args.get('button','left'),timeout=timeout);effect=self._finish_effect_probe(sid,p,probe,loc,args.get('effect_wait_ms',120));after_url=p.url
            return {'ok':True,'url':after_url,'before':{'url':probe.get('url')},'after':{'url':after_url},'targetHitVerified':True,'effectEvidence':effect,**self._effect_acceptance(effect)}
        if action=='hover':
            loc=self._locator(p,args);loc.hover(timeout=timeout);hovered=bool(loc.evaluate('(el)=>el.matches(":hover")'))
            return {'ok':True,'applicationAccepted':hovered,'verificationStrength':'dom_readback'}
        if action=='focus':
            loc=self._locator(p,args);loc.focus(timeout=timeout);focused=bool(loc.evaluate('(el)=>document.activeElement===el'));return {'ok':True,'focused':focused,'applicationAccepted':focused,'verificationStrength':'active_element_readback'}
        if action=='blur':
            loc=self._locator(p,args);loc.focus(timeout=timeout);loc.evaluate('(el)=>el.blur()');blurred=bool(loc.evaluate('(el)=>document.activeElement!==el'));return {'ok':True,'blurred':blurred,'applicationAccepted':blurred,'verificationStrength':'active_element_readback'}
        if action=='fill':
            loc=self._locator(p,args); before=loc.input_value(timeout=timeout); requested=str(args.get('value','')); loc.fill(requested,timeout=timeout); after=loc.input_value(timeout=timeout)
            return {'ok':True,'element':{'valueLength':len(before)},'before':{'valueLength':len(before)},'after':{'valueLength':len(after)},'value_length':len(after),'applicationAccepted':after==requested}
        if action=='type':
            loc=self._locator(p,args); before=loc.input_value(timeout=timeout); text=str(args.get('text','')); loc.press_sequentially(text,delay=float(args.get('delay_ms',0)),timeout=timeout); after=loc.input_value(timeout=timeout)
            return {'ok':True,'element':{'valueLength':len(before)},'before':{'valueLength':len(before)},'after':{'valueLength':len(after)},'value_length':len(after)}
        if action=='press':
            loc=self._locator(p,args if any(k in args for k in ('selector','role','text')) else {'selector':'body'});probe=self._start_effect_probe(sid,p,loc);loc.press(args['key'],timeout=timeout);effect=self._finish_effect_probe(sid,p,probe,loc,args.get('effect_wait_ms',120));after_url=p.url
            return {'ok':True,'url':after_url,'before':{'url':probe.get('url')},'after':{'url':after_url},'effectEvidence':effect,**self._effect_acceptance(effect)}
        if action=='select':
            selected=self._locator(p,args).select_option(args.get('values',args.get('value')),timeout=timeout)
            return {'selected':selected,'applicationAccepted':True,'verificationStrength':'dom_readback'}
        if action=='check':
            loc=self._locator(p,args); loc.check(timeout=timeout); checked=bool(loc.is_checked(timeout=timeout)); return {'ok':True,'checked':checked,'after':{'checked':checked},'applicationAccepted':checked is True}
        if action=='uncheck':
            loc=self._locator(p,args); loc.uncheck(timeout=timeout); checked=bool(loc.is_checked(timeout=timeout)); return {'ok':True,'checked':checked,'after':{'checked':checked},'applicationAccepted':checked is False}
        if action=='drag':
            source=self._locator(p,{'selector':args['source']});target=self._locator(p,{'selector':args['target']});probe=self._start_effect_probe(sid,p,target);source.drag_to(target,timeout=timeout);effect=self._finish_effect_probe(sid,p,probe,target,args.get('effect_wait_ms',160));return {'ok':True,'effectEvidence':effect,**self._effect_acceptance(effect)}
        if action=='upload':
            loc=self._locator(p,args);loc.set_input_files(args.get('files',args.get('file')),timeout=timeout)
            files=loc.evaluate('(el)=>Array.from(el.files||[]).map(f=>({name:f.name,size:f.size,type:f.type}))')
            return {'ok':True,'files':files,'applicationAccepted':len(files)>0,'verificationStrength':'dom_readback'}
        if action=='scroll':
            if any(k in args for k in ('selector','role','text')):self._locator(p,args).scroll_into_view_if_needed(timeout=timeout)
            else:p.mouse.wheel(float(args.get('delta_x',args.get('x',0))),float(args.get('delta_y',args.get('y',args.get('delta',600)))))
            return {'ok':True,'scroll_x':p.evaluate('window.scrollX'),'scroll_y':p.evaluate('window.scrollY'),'applicationAccepted':True,'verificationStrength':'dom_readback'}
        if action=='keyboard_sequence':
            events=args.get('events',args.get('sequence',[])) or [];probe=self._start_effect_probe(sid,p)
            for event in events:
                kind=str(event.get('type',event.get('action','press'))).lower();key=str(event.get('key',event.get('value','')))
                if kind in ('down','keydown'):p.keyboard.down(key)
                elif kind in ('up','keyup'):p.keyboard.up(key)
                elif kind in ('insert_text','text'):p.keyboard.insert_text(str(event.get('text',event.get('value',''))))
                else:p.keyboard.press(key)
            effect=self._finish_effect_probe(sid,p,probe,None,args.get('effect_wait_ms',120));return {'ok':True,'events':len(events),'effectEvidence':effect,**self._effect_acceptance(effect)}
        if action=='pointer_sequence':
            events=args.get('events',args.get('sequence',[])) or [];probe=self._start_effect_probe(sid,p)
            for event in events:
                kind=str(event.get('type',event.get('action','move'))).lower();x=float(event.get('x',0));y=float(event.get('y',0));button=str(event.get('button','left'))
                if kind in ('move','mousemove'):p.mouse.move(x,y)
                elif kind in ('down','mousedown'):p.mouse.down(button=button)
                elif kind in ('up','mouseup'):p.mouse.up(button=button)
                elif kind in ('click',):p.mouse.click(x,y,button=button,click_count=int(event.get('click_count',1)))
                elif kind in ('wheel','scroll'):p.mouse.wheel(float(event.get('delta_x',0)),float(event.get('delta_y',0)))
            effect=self._finish_effect_probe(sid,p,probe,None,args.get('effect_wait_ms',120));return {'ok':True,'events':len(events),'coordinate_space':'css_pixels','dpr':p.evaluate('window.devicePixelRatio'),'effectEvidence':effect,**self._effect_acceptance(effect)}
        if action=='evaluate':
            probe=self._start_effect_probe(sid,p);value=p.evaluate(args.get('script',args.get('expression')),args.get('arg'));effect=self._finish_effect_probe(sid,p,probe,None,args.get('effect_wait_ms',120));return {'value':value,'effectEvidence':effect,**self._effect_acceptance(effect)}
        if action=='content':
            loc=self._locator(p,args if any(k in args for k in ('selector','role','text')) else {'selector':'body'});mode=str(args.get('mode',args.get('format','text')) or 'text').lower();max_chars=min(max(int(args.get('max_chars',args.get('maxChars',2_000_000))),1),2_000_000)
            value=loc.inner_html(timeout=timeout) if mode in ('html','inner_html','innerhtml') else loc.inner_text(timeout=timeout)
            return {'url':p.url,'title':p.title(),'mode':'html' if mode in ('html','inner_html','innerhtml') else 'text','content':str(value)[:max_chars],'truncated':len(str(value))>max_chars}
        if action=='dom_snapshot':
            html = p.content()
            limit = min(max(int(args.get('max_chars',args.get('maxChars',2_000_000))),1),2_000_000)
            offset = max(int(args.get('offset',0)),0)
            fingerprint = sha256(html.encode('utf-8')).hexdigest()
            expected = args.get('expected_fingerprint')
            if offset and not expected:
                return {'ok':False,'error':'snapshot_fingerprint_required','readback_required':True}
            if expected and expected != fingerprint:
                return {'ok':False,'error':'snapshot_changed','readback_required':True}
            end = offset + limit
            more = end < len(html)
            return {'url':p.url,'title':p.title(),'html':html[offset:end], 'offset':offset,
                    'total_chars':len(html),'truncated':offset > 0 or end < len(html),
                    'source_fingerprint':fingerprint, 'next_offset':end if more else None,
                    'next_arguments':{'offset':end,'max_chars':limit,'expected_fingerprint':fingerprint} if more else None}
        if action in ('locator_snapshot','find'):
            locator_args = args
            if action == 'locator_snapshot' and not (args.get('selector') or args.get('role') or args.get('text') is not None):
                locator_args = {'selector': (
                    'a[href], button, input:not([type=hidden]), select, textarea, '
                    '[role=button], [role=link], [contenteditable=true]'
                )}
            loc = self._locator(p, locator_args)
            total = loc.count()
            limit = min(max(int(args.get('max_results', args.get('max_items', args.get('maxItems', 100)))), 1), 100)
            offset = max(int(args.get('offset', 0)), 0)
            end = min(total, offset + limit)
            deadline = time.monotonic() + timeout / 1000
            items = []
            for i in range(offset, end):
                remaining = int((deadline - time.monotonic()) * 1000)
                if remaining <= 0:
                    break
                item = loc.nth(i)
                evidence = item.evaluate('''el => {
                    const bounds = el.getBoundingClientRect();
                    const text = el.getAttribute("aria-label") || el.labels?.[0]?.innerText || el.innerText || "";
                    return {
                        text: text.slice(0, 2000),
                        visible: bounds.width > 0 && bounds.height > 0 && getComputedStyle(el).visibility === "visible",
                        enabled: !el.matches(":disabled") && !el.closest("[aria-disabled=true]"),
                        bounding_box: bounds.toJSON(),
                    };
                }''', timeout=remaining)
                items.append({'index': i, **evidence})
            next_offset = offset + len(items)
            return {'count': total, 'items': items, 'offset': offset,
                    'truncated': offset > 0 or next_offset < total,
                    'next_offset': next_offset if next_offset < total else None}
        if action=='accessibility_snapshot':
            try:return {'aria':self._locator(p,args if any(k in args for k in ('selector','role','text')) else {'selector':'body'}).aria_snapshot(timeout=timeout)}
            except Exception as e:return {'aria':None,'degraded':True,'error':str(e)}
        if action=='screenshot':
            out=Path(args.get('path') or self.state_dir/'screenshots'/f'{uuid.uuid4()}.png');out.parent.mkdir(parents=True,exist_ok=True)
            loc_args={k:args[k] for k in ('selector','role','text','name','exact') if k in args}
            if loc_args:self._locator(p,loc_args).screenshot(path=str(out),timeout=timeout)
            else:p.screenshot(path=str(out),full_page=bool(args.get('full_page',False)),timeout=timeout)
            return {'path':str(out),'sha256':sha256_file(out),'bytes':out.stat().st_size,'viewport':p.viewport_size,'dpr':p.evaluate('window.devicePixelRatio'),'coordinate_space':'css_pixels'}
        if action=='viewport':
            if 'width' in args:p.set_viewport_size({'width':int(args['width']),'height':int(args['height'])})
            viewport=p.viewport_size;requested_ok=True
            if 'width' in args:requested_ok=bool(viewport and int(viewport.get('width',-1))==int(args['width']) and int(viewport.get('height',-1))==int(args['height']))
            return {'viewport':viewport,'dpr':p.evaluate('window.devicePixelRatio'),'coordinate_space':'css_pixels','applicationAccepted':requested_ok,'verificationStrength':'browser_state_readback'}
        if action in ('tabs','list_pages'):return {'pages':[{'index':i,'url':q.url,'title':q.title()} for i,q in enumerate(self._contexts[sid].pages)]}
        if action=='new_tab':
            q=self._bind_page(sid,self._contexts[sid].new_page());self._pages[sid]=q
            if args.get('url'):q.goto(args['url'],timeout=timeout)
            return {'url':q.url,'pages':len(self._contexts[sid].pages)}
        if action=='select_tab':
            pages=self._contexts[sid].pages;i=int(args['index']);q=pages[i];self._pages[sid]=q;q.bring_to_front();return {'index':i,'url':q.url,'title':q.title()}
        if action=='cookies':return {'cookies':self._contexts[sid].cookies(args.get('urls'))}
        if action=='set_cookies':self._contexts[sid].add_cookies(args['cookies']);return {'ok':True,'count':len(args['cookies'])}
        if action=='clear_cookies':self._contexts[sid].clear_cookies();return {'ok':True}
        if action=='storage':return {'url':p.url,'local_storage':p.evaluate('Object.fromEntries(Object.entries(localStorage))'),'session_storage':p.evaluate('Object.fromEntries(Object.entries(sessionStorage))')}
        if action=='storage_set':
            p.evaluate("([scope,values])=>{const s=scope==='session'?sessionStorage:localStorage;for(const [k,v] of Object.entries(values))s.setItem(k,String(v))}",[args.get('scope','local'),args.get('values',{})]);return {'ok':True}
        if action=='console_report':
            ev=self._event_state(sid)['console'];return {'events':ev[-int(args.get('limit',200)):],'count':len(ev)}
        if action=='network_report':
            ev=self._event_state(sid)['network'];return {'events':ev[-int(args.get('limit',500)):],'count':len(ev)}
        if action=='wait_for_selector':
            self._locator(p,args).wait_for(state=args.get('state','visible'),timeout=timeout);return {'ok':True}
        if action=='wait_for_url':p.wait_for_url(args['url'],wait_until=args.get('wait_until','load'),timeout=timeout);return {'ok':True,'url':p.url}
        if action=='wait_for_load_state':
            state=str(args.get('state',args.get('load_state','load')) or 'load').lower();state={'complete':'load','interactive':'domcontentloaded','networkidle0':'networkidle','networkidle2':'networkidle'}.get(state,state)
            if state not in ('load','domcontentloaded','networkidle'):raise ValueError('invalid_load_state:'+state)
            p.wait_for_load_state(state=state,timeout=timeout);return {'ok':True,'state':state,'url':p.url}
        if action=='wait_for_timeout':p.wait_for_timeout(min(float(args.get('ms',0)),120000));return {'ok':True}
        if action=='trace_start':self._contexts[sid].tracing.start(screenshots=True,snapshots=True,sources=True);return {'ok':True}
        if action=='trace_stop':
            out=Path(args.get('path') or self.state_dir/'traces'/f'{uuid.uuid4()}.zip');out.parent.mkdir(parents=True,exist_ok=True);self._contexts[sid].tracing.stop(path=str(out));return {'path':str(out),'sha256':sha256_file(out),'bytes':out.stat().st_size}
        if action=='download':
            with p.expect_download(timeout=timeout) as info:self._locator(p,args).click(timeout=timeout)
            d=info.value;dest=Path(args.get('path') or self.state_dir/'downloads'/d.suggested_filename);dest.parent.mkdir(parents=True,exist_ok=True);d.save_as(str(dest));return {'path':str(dest),'sha256':sha256_file(dest),'suggested_filename':d.suggested_filename,'bytes':dest.stat().st_size}
        if action=='close_tab':
            url=p.url;p.close();self._pages.pop(sid,None);return {'ok':True,'closed_url':url}
        raise ValueError('unsupported_browser_action:'+action)
    def _close_impl(self,sid):
        ctx=self._contexts.pop(sid,None);pages=list(ctx.pages) if ctx else [];videos=[]
        for p in pages:
            try:
                if p.video:videos.append(p.video)
            except Exception:pass
        self._pages.pop(sid,None);self._events.pop(sid,None)
        self._standalone_owners.pop(sid, None)
        if ctx:ctx.close()
        paths=[]
        for v in videos:
            try:
                vp=Path(v.path());paths.append({'path':str(vp),'sha256':sha256_file(vp),'bytes':vp.stat().st_size})
            except Exception:pass
        return {'ok':True,'videos':paths}
    def _shutdown_impl(self):
        for sid in list(self._contexts):
            try:self.close(sid)
            except Exception:pass
        if self._browser:
            try:self._browser.close()
            except Exception:pass
        self._browser=None
        self._extension_sessions.clear()
        if self._pw:
            try:self._pw.stop()
            except Exception:pass
        self._pw=None
        return {'ok':True}
