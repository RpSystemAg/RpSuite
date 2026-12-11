from __future__ import annotations
import base64,ctypes,ctypes.wintypes,json,math,os,shutil,subprocess,time,uuid
from pathlib import Path
from .embedded_powershell import executable as embedded_powershell
from .util import sha256_file
from .path_policy import RootPolicy

class DesktopProvider:
    def __init__(self,state_dir:Path):
        self._artifact_policy=RootPolicy.from_paths([state_dir])
        self.state_dir=self._artifact_policy.roots[0]
        self._artifact_policy.resolve(self.state_dir,for_write=True).mkdir(parents=True,exist_ok=True)
    def _windows(self):
        if os.name!='nt':raise RuntimeError('windows_desktop_provider_unavailable_on_this_os')
    def _ps(self,script,timeout=30):
        self._windows()
        r = subprocess.run([embedded_powershell(), '--embedded-powershell'], input=script,
                           capture_output=True, text=True, encoding='utf-8',
                           timeout=timeout, creationflags=subprocess.CREATE_NO_WINDOW)
        if r.returncode:raise RuntimeError((r.stderr or r.stdout or 'powershell_failed')[-4000:])
        return r.stdout.strip()
    def _ps_json(self,script,timeout=30):
        out=self._ps("& {\n"+script+"\n} | ConvertTo-Json -Depth 8 -Compress",timeout)
        return json.loads(out or 'null')
    def list_windows(self):
        self._windows();u=ctypes.windll.user32;out=[];EnumProc=ctypes.WINFUNCTYPE(ctypes.c_bool,ctypes.wintypes.HWND,ctypes.wintypes.LPARAM)
        @EnumProc
        def cb(hwnd,l):
            if not u.IsWindowVisible(hwnd):return True
            n=u.GetWindowTextLengthW(hwnd)
            if n<=0:return True
            b=ctypes.create_unicode_buffer(n+1);u.GetWindowTextW(hwnd,b,n+1);rect=ctypes.wintypes.RECT();u.GetWindowRect(hwnd,ctypes.byref(rect));pid=ctypes.wintypes.DWORD();u.GetWindowThreadProcessId(hwnd,ctypes.byref(pid));out.append({'hwnd':int(hwnd),'pid':int(pid.value),'title':b.value,'rect':[rect.left,rect.top,rect.right,rect.bottom]});return True
        u.EnumWindows(cb,0);return out
    def foreground_hwnd(self):
        self._windows()
        return int(ctypes.windll.user32.GetForegroundWindow())
    def list_monitors(self):
        self._windows();u=ctypes.windll.user32;out=[];MONPROC=ctypes.WINFUNCTYPE(ctypes.c_int,ctypes.wintypes.HMONITOR,ctypes.wintypes.HDC,ctypes.POINTER(ctypes.wintypes.RECT),ctypes.wintypes.LPARAM)
        @MONPROC
        def cb(hm,hdc,r,l):
            x=r.contents;out.append({'monitor':int(hm),'rect':[x.left,x.top,x.right,x.bottom]});return 1
        u.EnumDisplayMonitors(0,None,cb,0);return out
    def focus_window(self,hwnd):
        self._windows();u=ctypes.windll.user32;u.ShowWindow(int(hwnd),9);return {'ok':bool(u.SetForegroundWindow(int(hwnd))),'hwnd':int(hwnd)}
    def move_resize_window(self,hwnd,x,y,width,height):
        self._windows();ok=bool(ctypes.windll.user32.MoveWindow(int(hwnd),int(x),int(y),int(width),int(height),True));return {'ok':ok,'hwnd':int(hwnd),'rect':[int(x),int(y),int(x)+int(width),int(y)+int(height)]}
    def mouse(self,x,y,click=False,button='left'):
        self._windows();u=ctypes.windll.user32;u.SetCursorPos(int(x),int(y))
        if click:
            flags={'left':(0x0002,0x0004),'right':(0x0008,0x0010),'middle':(0x0020,0x0040)}[button];u.mouse_event(flags[0],0,0,0,0);u.mouse_event(flags[1],0,0,0,0)
        return {'ok':True,'x':int(x),'y':int(y),'click':click,'coordinate_space':'virtual_desktop_physical_pixels'}
    def drag(self,from_x,from_y,to_x,to_y,button='left',duration=.25):
        self._windows();u=ctypes.windll.user32;downs={'left':0x0002,'right':0x0008,'middle':0x0020};ups={'left':0x0004,'right':0x0010,'middle':0x0040}
        u.SetCursorPos(int(from_x),int(from_y));u.mouse_event(downs[button],0,0,0,0);steps=max(2,min(100,int(max(0,duration)*60)))
        for i in range(1,steps+1):
            t=i/steps;u.SetCursorPos(round(from_x+(to_x-from_x)*t),round(from_y+(to_y-from_y)*t));time.sleep(max(0,duration)/steps)
        u.mouse_event(ups[button],0,0,0,0);return {'ok':True,'from':[from_x,from_y],'to':[to_x,to_y]}
    def hotkey(self,keys):
        self._windows();u=ctypes.windll.user32;mapping={'CTRL':0x11,'ALT':0x12,'SHIFT':0x10,'WIN':0x5B,'ENTER':0x0D,'TAB':0x09,'ESC':0x1B,'BACKSPACE':0x08,'DELETE':0x2E,'SPACE':0x20}
        vks=[mapping.get(str(k).upper(),ord(str(k).upper()) if len(str(k))==1 else None) for k in keys]
        if None in vks:raise ValueError('unsupported_hotkey_key')
        for k in vks:u.keybd_event(k,0,0,0)
        for k in reversed(vks):u.keybd_event(k,0,0x0002,0)
        return {'ok':True}
    def type_text(self,text):
        self._windows()
        # SendInput + KEYEVENTF_UNICODE avoids keyboard-layout corruption for arbitrary Unicode text.
        ULONG_PTR=ctypes.c_size_t
        class MOUSEINPUT(ctypes.Structure):_fields_=[('dx',ctypes.wintypes.LONG),('dy',ctypes.wintypes.LONG),('mouseData',ctypes.wintypes.DWORD),('dwFlags',ctypes.wintypes.DWORD),('time',ctypes.wintypes.DWORD),('dwExtraInfo',ULONG_PTR)]
        class KEYBDINPUT(ctypes.Structure):_fields_=[('wVk',ctypes.wintypes.WORD),('wScan',ctypes.wintypes.WORD),('dwFlags',ctypes.wintypes.DWORD),('time',ctypes.wintypes.DWORD),('dwExtraInfo',ULONG_PTR)]
        class HARDWAREINPUT(ctypes.Structure):_fields_=[('uMsg',ctypes.wintypes.DWORD),('wParamL',ctypes.wintypes.WORD),('wParamH',ctypes.wintypes.WORD)]
        class INPUTUNION(ctypes.Union):_fields_=[('mi',MOUSEINPUT),('ki',KEYBDINPUT),('hi',HARDWAREINPUT)]
        class INPUT(ctypes.Structure):_fields_=[('type',ctypes.wintypes.DWORD),('u',INPUTUNION)]
        sent=0
        for ch in str(text):
            units=ch.encode('utf-16le')
            for i in range(0,len(units),2):
                scan=int.from_bytes(units[i:i+2],'little');down=INPUT();up=INPUT();down.type=up.type=1
                down.u.ki=KEYBDINPUT(0,scan,0x0004,0,0);up.u.ki=KEYBDINPUT(0,scan,0x0004|0x0002,0,0);arr=(INPUT*2)(down,up)
                n=ctypes.windll.user32.SendInput(2,ctypes.byref(arr),ctypes.sizeof(INPUT))
                if int(n)!=2:raise OSError('SendInput failed for unicode unit')
                sent+=1
        return {'ok':sent>=len(str(text)),'chars':len(str(text)),'unicode_units_sent':sent,'input_struct_size':ctypes.sizeof(INPUT)}
    def clipboard_get(self):
        self._windows();out=self._ps("Add-Type -AssemblyName PresentationCore\n[Console]::Out.Write((Get-Clipboard -Raw))")
        return {'text':out}
    def clipboard_set(self,text):
        self._windows();payload=base64.b64encode(str(text).encode('utf-8')).decode('ascii');self._ps(f"$t=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('{payload}'));Set-Clipboard -Value $t")
        return {'ok':True,'chars':len(str(text))}
    def _uia_script(self,body,hwnd=None):
        h=int(hwnd or 0)
        return f'''Add-Type -AssemblyName UIAutomationClient
Add-Type -AssemblyName UIAutomationTypes
$root = if ({h} -ne 0) {{ [System.Windows.Automation.AutomationElement]::FromHandle([IntPtr]{h}) }} else {{ [System.Windows.Automation.AutomationElement]::RootElement }}
if ($null -eq $root) {{ throw 'uia_root_not_found' }}
{body}
'''
    def uia_tree(self,hwnd=None,max_depth=6,max_nodes=2000):
        max_depth=max(0,min(int(max_depth),20));max_nodes=max(1,min(int(max_nodes),10000))
        body=f'''$walker=[System.Windows.Automation.TreeWalker]::RawViewWalker
$count=0
function Node($e,$depth) {{
  if ($null -eq $e -or $script:count -ge {max_nodes}) {{ return $null }}
  $script:count++
  $r=$e.Current.BoundingRectangle
  $o=[ordered]@{{name=$e.Current.Name;automation_id=$e.Current.AutomationId;class_name=$e.Current.ClassName;control_type=$e.Current.ControlType.ProgrammaticName;enabled=$e.Current.IsEnabled;offscreen=$e.Current.IsOffscreen;runtime_id=(($e.GetRuntimeId()) -join ',');rect=@($r.X,$r.Y,$r.Width,$r.Height);children=@()}}
  if ($depth -lt {max_depth}) {{ $c=$walker.GetFirstChild($e); while ($null -ne $c -and $script:count -lt {max_nodes}) {{ $n=Node $c ($depth+1);if ($null -ne $n){{$o.children+=$n}};$c=$walker.GetNextSibling($c) }} }}
  [pscustomobject]$o
}}
$result=Node $root 0
$result'''
        return {'root':self._ps_json(self._uia_script(body,hwnd),60),'max_depth':max_depth,'max_nodes':max_nodes}
    def _uia_query_ps(self,a):
        def enc(v):return base64.b64encode(str(v).encode('utf-8')).decode('ascii') if v is not None else ''
        return f"$wantName=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('{enc(a.get('name'))}'));$wantId=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('{enc(a.get('automation_id'))}'));$wantClass=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('{enc(a.get('class_name'))}'));$wantType=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('{enc(a.get('control_type'))}'))"
    def uia_find(self,a):
        q=self._uia_query_ps(a);max_results=max(1,min(int(a.get('max_results',100)),1000));body=q+f'''
$all=$root.FindAll([System.Windows.Automation.TreeScope]::Descendants,[System.Windows.Automation.Condition]::TrueCondition)
$out=@();foreach($e in $all){{if ($out.Count -ge {max_results}){{break}};$c=$e.Current;if ($wantName -and $c.Name -ne $wantName){{continue}};if ($wantId -and $c.AutomationId -ne $wantId){{continue}};if ($wantClass -and $c.ClassName -ne $wantClass){{continue}};if ($wantType -and $c.ControlType.ProgrammaticName -notlike ('*'+$wantType)){{continue}};$r=$c.BoundingRectangle;$out += [pscustomobject]@{{name=$c.Name;automation_id=$c.AutomationId;class_name=$c.ClassName;control_type=$c.ControlType.ProgrammaticName;enabled=$c.IsEnabled;offscreen=$c.IsOffscreen;runtime_id=(($e.GetRuntimeId()) -join ',');rect=@($r.X,$r.Y,$r.Width,$r.Height)}}}}
$out'''
        out=self._ps_json(self._uia_script(body,a.get('hwnd')),60);items=[] if out is None else (out if isinstance(out,list) else [out]);return {'count':len(items),'items':items}
    def uia_action(self,a,action):
        q=self._uia_query_ps(a)
        val=base64.b64encode(str(a.get('value','')).encode()).decode()
        amount=str(a.get('amount','large_increment')).lower()
        runtime_id=base64.b64encode(str(a.get('expected_uia_runtime_id') or '').encode('utf8')).decode()
        if not a.get('hwnd'):raise ValueError('uia_hwnd_required')
        if not runtime_id or not a.get('expected_uia_runtime_id'):raise ValueError('uia_runtime_id_required')
        if action not in ('invoke','set_value','select','scroll'):raise ValueError('uia_action_not_supported')
        body=q+f'''
$wantRuntimeId=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('{runtime_id}'))
$all=$root.FindAll([System.Windows.Automation.TreeScope]::Descendants,[System.Windows.Automation.Condition]::TrueCondition)
$e=$null;$count=0
foreach($x in $all){{
  $c=$x.Current
  if ($wantName -and $c.Name -ne $wantName){{continue}}
  if ($wantId -and $c.AutomationId -ne $wantId){{continue}}
  if ($wantClass -and $c.ClassName -ne $wantClass){{continue}}
  if ($wantType -and $c.ControlType.ProgrammaticName -notlike ('*'+$wantType)){{continue}}
  $count++;if($count -gt 1){{throw 'uia_target_not_unique'}}
  $e=$x
}}
if ($count -ne 1 -or $null -eq $e){{throw 'uia_target_not_unique'}}
$actualRuntimeId=(($e.GetRuntimeId()) -join ',')
if ([string]::IsNullOrEmpty($actualRuntimeId) -or $actualRuntimeId -ne $wantRuntimeId){{throw 'uia_target_stale_reobserve'}}
$action='{action}'
if ($action -eq 'invoke'){{$p=$null;if (-not $e.TryGetCurrentPattern([System.Windows.Automation.InvokePattern]::Pattern,[ref]$p)){{throw 'uia_invoke_pattern_unavailable'}};([System.Windows.Automation.InvokePattern]$p).Invoke()}}
elseif ($action -eq 'set_value'){{$p=$null;if (-not $e.TryGetCurrentPattern([System.Windows.Automation.ValuePattern]::Pattern,[ref]$p)){{throw 'uia_value_pattern_unavailable'}};$v=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('{val}'));([System.Windows.Automation.ValuePattern]$p).SetValue($v)}}
elseif ($action -eq 'select'){{$p=$null;if (-not $e.TryGetCurrentPattern([System.Windows.Automation.SelectionItemPattern]::Pattern,[ref]$p)){{throw 'uia_selection_pattern_unavailable'}};([System.Windows.Automation.SelectionItemPattern]$p).Select()}}
elseif ($action -eq 'scroll'){{$p=$null;if (-not $e.TryGetCurrentPattern([System.Windows.Automation.ScrollPattern]::Pattern,[ref]$p)){{throw 'uia_scroll_pattern_unavailable'}};$amt=[System.Windows.Automation.ScrollAmount]::LargeIncrement;if ('{amount}' -eq 'small_increment'){{$amt=[System.Windows.Automation.ScrollAmount]::SmallIncrement}};([System.Windows.Automation.ScrollPattern]$p).Scroll([System.Windows.Automation.ScrollAmount]::NoAmount,$amt)}}
[pscustomobject]@{{ok=$true;action=$action;name=$e.Current.Name;automation_id=$e.Current.AutomationId;runtime_id=$actualRuntimeId}}'''
        return self._ps_json(self._uia_script(body,a.get('hwnd')),30)

    def _uia_hit_test_root(self,x:int,y:int,root_hwnd:int)->bool:
        """Verify pointer center belongs to the bound root, not an overlay."""
        self._windows()
        u=ctypes.windll.user32
        u.WindowFromPoint.argtypes=[ctypes.wintypes.POINT]
        u.WindowFromPoint.restype=ctypes.wintypes.HWND
        u.GetAncestor.argtypes=[ctypes.wintypes.HWND,ctypes.wintypes.UINT]
        u.GetAncestor.restype=ctypes.wintypes.HWND
        hit=u.WindowFromPoint(ctypes.wintypes.POINT(int(x),int(y)))
        return bool(hit) and int(u.GetAncestor(hit,2))==int(root_hwnd)

    def uia_invoke_bound_fallback(self,a):
        """Only after unique runtime-bound InvokePattern is unavailable.
        Physical click is NEVER sent to inactive, occluded or changed windows.
        A dispatched event is not an independently verified application effect.
        """
        self._windows()
        hwnd=int(a['hwnd'])
        expected=str(a['expected_uia_runtime_id'])
        found=self.uia_find({**a,'max_results':2})
        items=found.get('items') or []
        if len(items)!=1 or found.get('count')!=1:
            raise ValueError('desktop_bound_uia_target_not_unique')
        item=items[0]
        if str(item.get('runtime_id'))!=expected:
            raise ValueError('desktop_bound_uia_target_stale_reobserve')
        if item.get('enabled') is not True or item.get('offscreen') is not False:
            raise ValueError('desktop_bound_uia_fallback_target_not_interactable')
        windows=[w for w in self.list_windows() if int(w['hwnd'])==hwnd]
        if len(windows)!=1 or len(windows[0].get('rect') or [])!=4:
            raise ValueError('desktop_bound_uia_fallback_window_disappeared')
        r=item.get('rect')
        if not isinstance(r,(list,tuple)) or len(r)!=4 or any(
            isinstance(n,bool) or not isinstance(n,(int,float)) or not math.isfinite(n) for n in r):
            raise ValueError('desktop_bound_uia_fallback_rect_invalid')
        x0,y0,w,h=map(float,r)
        if w<=0 or h<=0:
            raise ValueError('desktop_bound_uia_fallback_rect_invalid')
        x=int(x0+w/2);y=int(y0+h/2)
        left,top,right,bottom=map(int,windows[0]['rect'])
        if not(left<=x<right and top<=y<bottom):
            raise ValueError('desktop_bound_uia_fallback_outside_bound_window')
        if self.foreground_hwnd()!=hwnd:
            raise ValueError('desktop_bound_target_not_foreground')
        if not self._uia_hit_test_root(x,y,hwnd):
            raise ValueError('desktop_bound_uia_fallback_occluded_or_wrong_window')
        # Second check immediately before physical input. Do not steal focus.
        if self.foreground_hwnd()!=hwnd:
            raise ValueError('desktop_bound_target_not_foreground')
        result=self.mouse(x,y,click=True,button='left')
        return {'ok':bool(result.get('ok')),'action':'uia.invoke',
                'dispatch_mode':'foreground_bound_uia_center_click',
                'target_hwnd':hwnd,'runtime_id':expected,'x':x,'y':y,
                'effect_verified':False,'readback_required':True}

    def _artifact_output(self,folder_name,path,ext):
        # Screenshot/recording output must not overwrite arbitrary files.
        root=self._artifact_policy.resolve(self.state_dir/folder_name,for_write=True)
        candidate=self._artifact_policy.resolve(path if path is not None else root/(uuid.uuid4().hex+ext),for_write=True)
        if candidate.suffix.lower()!=ext or not candidate.is_relative_to(root):
            raise PermissionError('desktop_artifact_output_outside_dedicated_state_directory')
        if candidate.exists():
            raise FileExistsError('desktop_artifact_refuses_overwrite')
        self._artifact_policy.resolve(candidate.parent,for_write=True).mkdir(parents=True,exist_ok=True)
        return self._artifact_policy.resolve(candidate,for_write=True)
    def screenshot(self,kind='desktop',hwnd=None,path=None,region=None):
        self._windows();out=self._artifact_output('screenshots',path,'.png');rect=None
        if region:
            if len(region)!=4:raise ValueError('region_must_be_x_y_width_height')
            rect=tuple(int(x) for x in region)
        elif kind=='window':
            if not hwnd:raise ValueError('hwnd_required')
            r=ctypes.wintypes.RECT();ctypes.windll.user32.GetWindowRect(int(hwnd),ctypes.byref(r));rect=(r.left,r.top,r.right-r.left,r.bottom-r.top)
        ps=["Add-Type -AssemblyName System.Drawing","Add-Type -AssemblyName System.Windows.Forms"]
        if rect:ps.append(f"$x={rect[0]};$y={rect[1]};$w={rect[2]};$h={rect[3]}")
        else:ps.append("$b=[System.Windows.Forms.SystemInformation]::VirtualScreen;$x=$b.X;$y=$b.Y;$w=$b.Width;$h=$b.Height")
        escaped=str(out).replace("'","''");ps += ["$bmp=New-Object System.Drawing.Bitmap $w,$h","$g=[System.Drawing.Graphics]::FromImage($bmp)","$g.CopyFromScreen($x,$y,0,0,$bmp.Size)",f"$bmp.Save('{escaped}',[System.Drawing.Imaging.ImageFormat]::Png)","$g.Dispose();$bmp.Dispose()"]
        self._ps(';'.join(ps));return {'path':str(out),'sha256':sha256_file(out),'bytes':out.stat().st_size,'kind':kind,'coordinate_space':'virtual_desktop_physical_pixels','region':rect}
    def record(self,path=None,duration=5,kind='desktop',hwnd=None):
        self._windows();ff=shutil.which('ffmpeg.exe') or shutil.which('ffmpeg')
        if not ff:raise RuntimeError('ffmpeg_not_available_recording_blocked')
        out=self._artifact_output('recordings',path,'.mp4')
        inp='desktop'
        if kind=='window':
            if not hwnd:raise ValueError('hwnd_required')
            title=next((x['title'] for x in self.list_windows() if int(x['hwnd'])==int(hwnd)),None)
            if not title:raise ValueError('window_not_found')
            inp='title='+title
        r=subprocess.run([ff,'-n','-f','gdigrab','-framerate','15','-i',inp,'-t',str(float(duration)),'-pix_fmt','yuv420p',str(out)],capture_output=True,text=True,timeout=max(30,int(duration)+20))
        if r.returncode:raise RuntimeError(r.stderr[-4000:])
        return {'path':str(out),'sha256':sha256_file(out),'bytes':out.stat().st_size,'duration':duration,'kind':kind,'encoder':'ffmpeg/gdigrab'}
