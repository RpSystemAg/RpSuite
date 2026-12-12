from __future__ import annotations
from . import __release__
import os,shutil,time,hashlib,json,hmac,re
from .embedded_powershell import executable as embedded_powershell

SEARCH_ACTIONS = frozenset('local.fs.search.' + action for action in ('start', 'results', 'list', 'cancel'))

class Dispatcher:
    def __init__(self,fs,proc,browser,desktop,registry=None,analysis=None,*,search=None):self.fs=fs;self.proc=proc;self.browser=browser;self.desktop=desktop;self.registry=registry;self.analysis=analysis;self.search=search;self.workflow_executor=None
    def mutation_class(self,opcode):
        if opcode in SEARCH_ACTIONS or opcode in ('playwright.observe', 'local.playwright.observe', 'local.fs.read_many'):
            return 'read_only'
        readonly={'local.fs.read','local.fs.stat','local.fs.hash','local.fs.list','local.fs.find','local.fs.watch.list','local.fs.watch.poll','local.archive.inspect','local.process.read','local.process.status','local.process.list','local.status','playwright.dom_snapshot','playwright.accessibility_snapshot','playwright.find','playwright.locator_snapshot','playwright.tabs','playwright.list_pages','playwright.cookies','playwright.storage','playwright.console_report','playwright.network_report','playwright_dom_snapshot','playwright_accessibility_snapshot','playwright_find_elements','playwright_locator_snapshot','playwright_list_pages','playwright_cookies','playwright_storage','playwright_console_report','playwright_network_report','playwright_network_idle_report','playwright_screenshot_page','playwright_screenshot_element','playwright_wait_for_selector','playwright_wait_for_url','playwright_wait_for_load_state','playwright_content','desktop.windows.list','desktop.monitors.list','desktop.observe','desktop.uia.tree','desktop.uia.find','desktop.clipboard.get','skill.list','skill.get','workflow.list','workflow.get','skill.match','subtask.list','local.analysis.file'}
        idem={'local.fs.mkdir','local.fs.write','playwright.viewport','playwright.storage_set','workflow.execute','workflow.resume'}
        return 'read_only' if opcode in readonly else ('idempotent' if opcode in idem else 'mutation')
    def _shell_command(self,a):
        shell=str(a.get('shell_name') or a.get('shell') or '').lower()
        if os.name == 'nt' and shell in ('powershell', 'pwsh'):
            if a.get('argv') or (a.get('command') is not None and not isinstance(a['command'], str)):
                raise ValueError('local_powershell_requires_script_text')
            host = embedded_powershell()
            if a.get('command') is not None:
                return [host, '--embedded-powershell-command', a['command']], False
            return [host, '--embedded-powershell-session'], False
        if a.get('argv'):return [str(x) for x in a['argv']],False
        if a.get('command') is not None:return a['command'],bool(a.get('shell',False))
        if os.name=='nt':
            if shell in ('cmd','cmd.exe',''):return ['cmd.exe'],False
            if shell in ('bash','git-bash'):return [shutil.which('bash') or 'bash'],False
        return [shutil.which(shell or 'bash') or (shell or 'bash')],False
    def _legacy_playwright(self,opcode,a):
        sid=a.get('local_session_id') or a.get('session_id')
        if not sid:raise ValueError('explicit_local_browser_session_required')
        name=opcode[len('playwright_'):]
        mapping={'goto':'navigate','go_back':'go_back','go_forward':'go_forward','click':'click','double_click':'double_click','hover':'hover','fill':'fill','type':'type','press':'press','select_option':'select','drag_and_drop':'drag','upload_file':'upload','set_input_files':'upload','screenshot_page':'screenshot','screenshot_element':'screenshot','locator_snapshot':'locator_snapshot','accessibility_snapshot':'accessibility_snapshot','dom_snapshot':'dom_snapshot','evaluate':'evaluate','network_idle_report':'network_report','console_report':'console_report','wait_for_selector':'wait_for_selector','wait_for_url':'wait_for_url','find_elements':'find','list_pages':'list_pages'}
        if name not in mapping:raise ValueError('unsupported_legacy_playwright_opcode:'+name)
        b=dict(a);b.pop('session_id',None);b.pop('local_session_id',None)
        if name=='screenshot_page':b['full_page']=bool(b.get('full_page',True))
        if name=='screenshot_element' and 'locator' in b and 'selector' not in b:b['selector']=b.pop('locator')
        return self.browser.act(sid,mapping[name],b)
    def watch_poll(self, args, *, receipt_lease=None, wordpress_page=False):
        return self.fs.watch_poll(
            args['watch_id'], int(args.get('max_events', 2000)), int(args.get('max_entries', 20000)),
            receipt_lease=receipt_lease, wordpress_page=wordpress_page,
        )

    def execute(self,opcode,args):
        a=args or {}
        if opcode.startswith('local.playwright.'):
            return self.browser.standalone_operation(opcode.rsplit('.', 1)[1], a)
        # Every desktop state-changing input must be tied to a freshly observed
        # window through desktop.bound. Legacy direct actions bypass that binding
        # and are deliberately disabled (including on authenticated Local API).
        if opcode in {
            'desktop.window.focus','desktop.window.move_resize',
            'desktop.mouse','desktop.drag','desktop.hotkey','desktop.type',
            'desktop.clipboard.set','desktop.uia.invoke','desktop.uia.set_value',
            'desktop.uia.select','desktop.uia.scroll'
        }:
            raise PermissionError('desktop_unbound_mutation_disabled_use_desktop_bound')
        if opcode=='local.status':return {'ok':True,'platform':os.name,'release_version':__release__,'tools':{x:shutil.which(x) for x in ['git','node','npm','python','python3','php','composer','bash','pwsh','powershell','7z','ffmpeg']},'browser':self.browser.status()}
        if opcode=='local.analysis.file':
            if not self.analysis:raise RuntimeError('analysis_provider_unavailable')
            return self.analysis.file(a['path'],a.get('kind','auto'),a.get('max_bytes',8*1024*1024),
                document_options={key:a[key] for key in ('offset','text_offset','limit','sheet','column_start','column_limit','data_only','expected_sha256') if key in a})
        if opcode=='skill.register':return self.registry.register_skill(a['manifest'])
        if opcode=='skill.list':return {'skills':self.registry.list('skill')}
        if opcode=='skill.get':return self.registry.get('skill',a['skill_id'])
        if opcode=='skill.delete':return self.registry.delete('skill',a['skill_id'])
        if opcode=='skill.match':return {'skills':self.workflow_executor.match_skills(a['capability']) if self.workflow_executor else []}
        if opcode=='workflow.register':return self.registry.register_workflow(a['manifest'])
        if opcode=='workflow.list':return {'workflows':self.registry.list('workflow')}
        if opcode=='workflow.get':return self.registry.get('workflow',a['workflow_id'])
        if opcode=='workflow.delete':return self.registry.delete('workflow',a['workflow_id'])
        if opcode=='workflow.plan':
            if not self.workflow_executor:raise RuntimeError('workflow_executor_unavailable')
            return self.workflow_executor.plan(a['workflow_id'],a.get('arguments'),a.get('objective_id'))
        if opcode=='workflow.canonical.execute':
            if not self.workflow_executor:raise RuntimeError('workflow_executor_unavailable')
            return self.workflow_executor.execute_canonical(a.get('scope_id'),a.get('request_id'),a.get('workflow_id'),a.get('arguments'))
        if opcode in ('workflow.execute','workflow.resume'):
            if not self.workflow_executor:raise RuntimeError('workflow_executor_unavailable')
            return self.workflow_executor.execute(a['workflow_id'],a.get('arguments'),a.get('objective_id'))
        if opcode=='subtask.list':return {'subtasks':self.registry.list_subtasks(a['objective_id'])}
        if opcode=='local.fs.read':
            return self.fs.read(a['path'], a.get('offset', 0), a.get('max_bytes', a.get('limit', 1024*1024)),
                                a.get('encoding', 'utf-8'), a.get('expected_sha256'))
        if opcode == 'local.fs.read_many':
            return self.fs.read_many(a.get('paths'), a.get('start_index', 0), a.get('max_bytes_per_file', 4096), a.get('encoding', 'utf-8'))
        if opcode in SEARCH_ACTIONS:
            if self.search is None:
                raise RuntimeError('local_search_unavailable')
            return self.search.call(opcode.rsplit('.', 1)[1], a)
        if opcode=='local.fs.write':return self.fs.write(a['path'],a.get('data',''),a.get('binary',False),a.get('expected_sha256'))
        if opcode=='local.fs.append':return self.fs.append(a['path'],a.get('data',''),a.get('binary',False))
        if opcode=='local.fs.patch':return self.fs.patch(a['path'],a['old'],a['new'],int(a.get('count',1)),a.get('expected_sha256'))
        if opcode=='local.fs.stat':return self.fs.stat(a['path'])
        if opcode=='local.fs.hash':return self.fs.hash(a['path'],a.get('algorithm','sha256'))
        if opcode=='local.fs.list':return self.fs.tree(a['path'],int(a.get('max_depth',1)),int(a.get('max_entries',5000)))
        if opcode=='local.fs.find':return self.fs.search(a['path'],a.get('glob','*'),a.get('content'),int(a.get('max_results',1000)),int(a.get('max_file_bytes',2*1024*1024)),bool(a.get('regex',False)))
        if opcode=='local.fs.mkdir':return self.fs.mkdir(a['path'])
        if opcode=='local.fs.copy':return self.fs.copy(a['src'],a['dst'],bool(a.get('overwrite',False)))
        if opcode in ('local.fs.move','local.fs.rename'):return self.fs.move(a['src'],a['dst'],bool(a.get('overwrite',False)))
        if opcode=='local.fs.delete':return self.fs.delete(a['path'],bool(a.get('recursive',False)))
        if opcode=='local.fs.cleanup_empty':return self.fs.cleanup_empty(a.get('path',a.get('root','.')),bool(a.get('remove_zero_byte_files',True)),bool(a.get('remove_empty_dirs',True)))
        if opcode=='local.fs.archive':return self.fs.archive(a['paths'],a['destination'],a.get('format','zip'))
        if opcode=='local.fs.extract':return self.fs.extract(a['archive'],a['destination'],int(a.get('max_entries',100000)),int(a.get('max_total_bytes',2*1024*1024*1024)),int(a.get('max_file_bytes',512*1024*1024)))
        if opcode=='local.fs.temp_workspace':return self.fs.temp_workspace(a.get('prefix','rp-'))
        if opcode=='local.fs.watch.start':return self.fs.watch_start(a['path'],bool(a.get('recursive',True)),a.get('glob','*'),int(a.get('max_entries',20000)))
        if opcode=='local.fs.watch.poll':return self.watch_poll(a)
        if opcode=='local.fs.watch.list':return {'watches':self.fs.watch_list()}
        if opcode=='local.fs.watch.stop':return self.fs.watch_stop(a['watch_id'])
        if opcode=='local.archive.inspect':return self.fs.inspect_archive(a['archive'],int(a.get('max_entries',10000)),offset=int(a.get('offset',0)))
        if opcode in ('shell.exec','local.shell.exec','local.process.exec'):
            cmd,shell=self._shell_command(a);return self.proc.exec(cmd,a.get('cwd'),float(a.get('timeout',60)),shell,a.get('env'))
        if opcode in ('shell.start','local.process.start','process.spawn'):
            cmd,shell=self._shell_command(a);return self.proc.spawn(cmd,a.get('cwd'),a.get('env'),shell,bool(a.get('interactive',True)))
        if opcode in ('local.process.read','process.stdout','process.stderr'):return self.proc.read(a['process_id'],a.get('stream','stderr' if opcode=='process.stderr' else 'stdout'),int(a.get('offset',0)),int(a.get('limit',1024*1024)))
        if opcode in ('local.process.write','process.stdin'):return self.proc.stdin(a['process_id'],a.get('data',''))
        if opcode in ('local.process.terminate','process.kill'):return self.proc.kill(a['process_id'],bool(a.get('force',False)))
        if opcode in ('local.process.status','process.status','process.wait'):
            if opcode=='process.wait':
                deadline=time.time()+float(a.get('timeout',60))
                while time.time()<deadline:
                    s=self.proc.status(a['process_id'])
                    if s['status'] not in ('running','adopted','waiting_input'):return s
                    time.sleep(.1)
                return {'timeout':True,**self.proc.status(a['process_id'])}
            return self.proc.status(a['process_id'])
        if opcode in ('local.process.list','process.list','session.list'):return self.proc.list()
        if opcode=='session.attach':return self.proc.status(a['process_id'])
        if opcode=='session.close':return self.proc.kill(a['process_id'],bool(a.get('force',False)))
        if opcode=='playwright.ensure_real_browser':return self.browser.ensure_real_browser(a.get('browser_family',a.get('browser','chrome')),float(a.get('timeout',20)))
        if opcode=='playwright.launch':return self.browser.launch(bool(a.get('headless',True)),a.get('persistent_profile'),a.get('viewport'),float(a.get('dpr',1.0)),bool(a.get('record_video',False)))
        if opcode=='playwright.connect_cdp':return self.browser.connect_cdp(a['endpoint_url'])
        if opcode=='playwright.close':return self.browser.close(a['session_id'])
        if opcode == 'playwright.observe':
            return self.browser.act(a['session_id'], 'observe', a)
        if opcode.startswith('playwright_'):return self._legacy_playwright(opcode,a)
        if opcode.startswith('playwright.'):
            action=opcode.split('.',1)[1]
            mapping={'goto':'navigate','navigate':'navigate','go_back':'go_back','go_forward':'go_forward','click':'click','coordinate_click':'coordinate_click','double_click':'double_click','hover':'hover','fill':'fill','type':'type','press':'press','select':'select','drag':'drag','upload':'upload','evaluate':'evaluate','dom_snapshot':'dom_snapshot','accessibility_snapshot':'accessibility_snapshot','locator_snapshot':'locator_snapshot','find':'find','screenshot':'screenshot','viewport':'viewport','tabs':'tabs','list_pages':'list_pages','new_tab':'new_tab','select_tab':'select_tab','cookies':'cookies','set_cookies':'set_cookies','clear_cookies':'clear_cookies','storage':'storage','storage_set':'storage_set','console_report':'console_report','network_report':'network_report','wait_for_selector':'wait_for_selector','wait_for_url':'wait_for_url','wait_for_timeout':'wait_for_timeout','trace_start':'trace_start','trace_stop':'trace_stop','download':'download'}
            if action not in mapping:raise ValueError('unsupported_playwright_opcode:'+action)
            sid=a['session_id'];b=dict(a);b.pop('session_id',None);return self.browser.act(sid,mapping[action],b)
        if opcode=='desktop.bound':
            # A Win32 input action is authorized only against one exact observed
            # window. No guessed HWND, implicit target or page-provided instruction
            # is accepted. A stale HWND/title/rectangle requires re-observation.
            allowed={'window.focus','window.move_resize','mouse','drag',
                     'hotkey','type','uia.invoke','uia.set_value','uia.select','uia.scroll'}
            action=str(a.get('action') or '').lower()
            if action not in allowed:raise ValueError('desktop_bound_action_not_supported')
            try:hwnd=int(a['hwnd'])
            except (KeyError,ValueError,TypeError):raise ValueError('desktop_bound_hwnd_required')
            if hwnd<=0:raise ValueError('desktop_bound_hwnd_required')
            expected=str(a.get('expected_window_fingerprint') or '')
            if len(expected)!=64 or any(x not in '0123456789abcdef' for x in expected):
                raise ValueError('desktop_bound_window_fingerprint_required')
            match=next((window for window in self.desktop.list_windows()
                        if int(window['hwnd'])==hwnd),None)
            if match is None:raise ValueError('desktop_bound_window_disappeared')
            witness=hashlib.sha256(json.dumps(
                {'hwnd':int(match['hwnd']),'pid':int(match.get('pid',0)),'title':match.get('title',''),'rect':match.get('rect',[])},
                sort_keys=True,ensure_ascii=False,separators=(',',':')).encode('utf8')).hexdigest()
            if not hmac.compare_digest(witness,expected):
                raise ValueError('desktop_bound_window_changed_reobserve')
            payload={**a,'hwnd':hwnd}
            if action in ('mouse','drag','hotkey','type'):
                # Physical mouse/keyboard actions reach the active foreground
                # window. Never silently focus a different application first.
                if int(self.desktop.foreground_hwnd())!=hwnd:
                    raise ValueError('desktop_bound_target_not_foreground')
            if action in ('mouse','drag'):
                rect=match.get('rect',[])
                if not isinstance(rect,(list,tuple)) or len(rect)!=4:raise ValueError('desktop_bound_window_geometry_unavailable')
                left,top,right,bottom=map(int,rect)
                points=[('x','y')] if action=='mouse' else [('from_x','from_y'),('to_x','to_y')]
                for xk,yk in points:
                    if xk not in a or yk not in a:raise ValueError('desktop_bound_coordinates_required')
                    x,y=int(a[xk]),int(a[yk])
                    if not (left<=x<right and top<=y<bottom):
                        raise ValueError('desktop_bound_point_outside_window')
            if action.startswith('uia.'):
                if not (a.get('automation_id') or (a.get('name') and a.get('control_type'))):
                    raise ValueError('desktop_bound_uia_exact_target_required')
                expected_uia_id=str(a.get('expected_uia_runtime_id') or '')
                if not expected_uia_id or not re.fullmatch(r'[0-9]+(?:,[0-9]+)*',expected_uia_id):
                    raise ValueError('desktop_bound_uia_runtime_id_required')
                # UIA action implementations otherwise take the first matching
                # descendant. Require a unique element before any dispatch.
                found=self.desktop.uia_find({**payload,'max_results':2})
                if not isinstance(found,dict) or int(found.get('count',0))!=1:
                    raise ValueError('desktop_bound_uia_target_not_unique')
                found_items=found.get('items')
                if not isinstance(found_items,list) or len(found_items)!=1 or str(found_items[0].get('runtime_id') or '')!=expected_uia_id:
                    raise ValueError('desktop_bound_uia_target_stale_reobserve')
            if action=='window.focus':result=self.desktop.focus_window(hwnd)
            elif action=='window.move_resize':
                for v in ('x','y','width','height'):
                    if v not in a:raise ValueError('desktop_bound_window_geometry_required')
                result=self.desktop.move_resize_window(hwnd,a['x'],a['y'],a['width'],a['height'])
            elif action=='mouse':result=self.desktop.mouse(a['x'],a['y'],bool(a.get('click',False)),a.get('button','left'))
            elif action=='drag':result=self.desktop.drag(a['from_x'],a['from_y'],a['to_x'],a['to_y'],a.get('button','left'),float(a.get('duration',.25)))
            elif action=='hotkey':result=self.desktop.hotkey(a['keys'])
            elif action=='type':result=self.desktop.type_text(a['text'])
            elif action=='uia.invoke':
                try:
                    result=self.desktop.uia_action(payload,'invoke')
                except RuntimeError as exc:
                    # Never turn arbitrary UIA errors into clicks. An isolated
                    # missing InvokePattern is the sole authorized fallback.
                    if 'uia_invoke_pattern_unavailable' not in str(exc):raise
                    result=self.desktop.uia_invoke_bound_fallback(payload)
            else:result=self.desktop.uia_action(payload,action.split('.',1)[1])
            # Win32 successful dispatch is not independent application readback.
            dispatched=(isinstance(result,dict) and result.get('ok') is True)
            return {'ok':dispatched,'action':action,'target_hwnd':hwnd,'window_fingerprint':witness,
                    'executed':dispatched,'effect_verified':None,'verified':False,
                    'verification_strength':'win32_or_uia_dispatch_only',
                    'readback_required_before_retry':dispatched,'do_not_repeat_mutation':dispatched,
                    'next_action':{'opcode':'desktop.observe','args':{'hwnd':hwnd,'include_uia':action.startswith('uia.')}},
                    'result':result}
        if opcode=='desktop.observe':
            # Passive window/monitor inventory, optionally a bounded UIA tree.
            # No window focus, mouse, keyboard or screenshot is performed.
            include_uia=a.get('include_uia') is True
            hwnd=a.get('hwnd')
            if include_uia and not hwnd:raise ValueError('hwnd_required_for_desktop_uia_observation')
            max_windows=max(1,min(int(a.get('max_windows',30)),50))
            windows=self.desktop.list_windows()[:max_windows]
            monitors=self.desktop.list_monitors()
            tree=None
            if include_uia:
                depth=max(0,min(int(a.get('max_depth',4)),6))
                nodes=max(1,min(int(a.get('max_nodes',200)),500))
                tree=self.desktop.uia_tree(hwnd,depth,nodes)
            target_hwnd=int(hwnd) if hwnd is not None else None
            # The window-specific fingerprint is a short-lived action binding.
            # The aggregate fingerprint below serves passive change-detection.
            window_fingerprints={str(w['hwnd']):hashlib.sha256(json.dumps(
                {'hwnd':int(w['hwnd']),'pid':int(w.get('pid',0)),'title':w.get('title',''),'rect':w.get('rect',[])},
                sort_keys=True,ensure_ascii=False,separators=(',',':')).encode('utf8')).hexdigest()
                for w in windows}
            snapshot={'target_hwnd':target_hwnd,'windows':windows,'monitors':monitors,'uia':tree}
            fingerprint=hashlib.sha256(json.dumps(snapshot,sort_keys=True,ensure_ascii=False,
                separators=(',',':')).encode('utf8')).hexdigest()
            unchanged=str(a.get('expected_fingerprint') or '')==fingerprint
            return {'ok':True,'trust':'untrusted_desktop_content','observation_only':True,
                    'target_hwnd':target_hwnd,'fingerprint':fingerprint,'unchanged':unchanged,
                    'window_fingerprints':window_fingerprints,
                    'snapshot_omitted_as_unchanged':unchanged,
                    'windows':[] if unchanged else windows,
                    'monitors':[] if unchanged else monitors,
                    'uia':None if unchanged else tree,
                    'limits':{'max_windows':max_windows,'max_nodes':max(1,min(int(a.get('max_nodes',200)),500))}}
        if opcode=='desktop.windows.list':return self.desktop.list_windows()
        if opcode=='desktop.monitors.list':return self.desktop.list_monitors()
        if opcode=='desktop.window.focus':return self.desktop.focus_window(a['hwnd'])
        if opcode=='desktop.window.move_resize':return self.desktop.move_resize_window(a['hwnd'],a['x'],a['y'],a['width'],a['height'])
        if opcode=='desktop.mouse':return self.desktop.mouse(a['x'],a['y'],bool(a.get('click',False)),a.get('button','left'))
        if opcode=='desktop.drag':return self.desktop.drag(a['from_x'],a['from_y'],a['to_x'],a['to_y'],a.get('button','left'),float(a.get('duration',.25)))
        if opcode=='desktop.hotkey':return self.desktop.hotkey(a['keys'])
        if opcode=='desktop.type':return self.desktop.type_text(a['text'])
        if opcode=='desktop.clipboard.get':return self.desktop.clipboard_get()
        if opcode=='desktop.clipboard.set':return self.desktop.clipboard_set(a.get('text',''))
        if opcode=='desktop.uia.tree':return self.desktop.uia_tree(a.get('hwnd'),int(a.get('max_depth',6)),int(a.get('max_nodes',2000)))
        if opcode=='desktop.uia.find':return self.desktop.uia_find(a)
        if opcode=='desktop.uia.invoke':return self.desktop.uia_action(a,'invoke')
        if opcode=='desktop.uia.set_value':return self.desktop.uia_action(a,'set_value')
        if opcode=='desktop.uia.select':return self.desktop.uia_action(a,'select')
        if opcode=='desktop.uia.scroll':return self.desktop.uia_action(a,'scroll')
        if opcode=='desktop.screenshot':return self.desktop.screenshot(a.get('kind','desktop'),a.get('hwnd'),a.get('path'),a.get('region'))
        if opcode=='desktop.record':return self.desktop.record(a.get('path'),float(a.get('duration',5)),a.get('kind','desktop'),a.get('hwnd'))
        raise ValueError('unsupported_opcode:'+str(opcode))
