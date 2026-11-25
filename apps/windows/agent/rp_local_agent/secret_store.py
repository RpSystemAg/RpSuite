from __future__ import annotations
import base64,ctypes,ctypes.wintypes,json,os
from pathlib import Path
from .util import atomic_write

class SecretStore:
    def __init__(self,path:Path):self.path=Path(path)
    def _protect(self,data:bytes)->bytes:
        if os.name!='nt':return data
        class DATA_BLOB(ctypes.Structure):_fields_=[('cbData',ctypes.wintypes.DWORD),('pbData',ctypes.POINTER(ctypes.c_char))]
        src=ctypes.create_string_buffer(data); ib=DATA_BLOB(len(data),ctypes.cast(src,ctypes.POINTER(ctypes.c_char))); ob=DATA_BLOB()
        if not ctypes.windll.crypt32.CryptProtectData(ctypes.byref(ib),'RpSuite Local Agent',None,None,None,0,ctypes.byref(ob)):raise OSError('CryptProtectData failed')
        try:return ctypes.string_at(ob.pbData,ob.cbData)
        finally:ctypes.windll.kernel32.LocalFree(ob.pbData)
    def _unprotect(self,data:bytes)->bytes:
        if os.name!='nt':return data
        class DATA_BLOB(ctypes.Structure):_fields_=[('cbData',ctypes.wintypes.DWORD),('pbData',ctypes.POINTER(ctypes.c_char))]
        src=ctypes.create_string_buffer(data); ib=DATA_BLOB(len(data),ctypes.cast(src,ctypes.POINTER(ctypes.c_char))); ob=DATA_BLOB()
        if not ctypes.windll.crypt32.CryptUnprotectData(ctypes.byref(ib),None,None,None,None,0,ctypes.byref(ob)):raise OSError('CryptUnprotectData failed')
        try:return ctypes.string_at(ob.pbData,ob.cbData)
        finally:ctypes.windll.kernel32.LocalFree(ob.pbData)
    def save(self,obj):
        raw=json.dumps(obj,separators=(',',':')).encode(); wrapped={'dpapi':os.name=='nt','data':base64.b64encode(self._protect(raw)).decode()};atomic_write(self.path,json.dumps(wrapped).encode())
        try:os.chmod(self.path,0o600)
        except:pass
    def load(self):
        if not self.path.exists():return None
        w=json.loads(self.path.read_text());return json.loads(self._unprotect(base64.b64decode(w['data'])).decode())
    def clear(self):
        try:self.path.unlink()
        except FileNotFoundError:pass
