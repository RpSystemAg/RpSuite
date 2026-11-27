from __future__ import annotations
import base64
import json, threading, time, urllib.parse, urllib.request, urllib.error
from pathlib import Path
from .secret_store import SecretStore
from .util import canonical_hash


def pairing_identity(credentials):
    site = str(credentials.get('site_url') or '').strip().rstrip('/')
    device_id = str(credentials.get('device_id') or '')
    if not site or not device_id:
        raise RuntimeError('wordpress_pairing_identity_unavailable')
    return canonical_hash(site, device_id)

class WordPressTransport:
    def __init__(self,secret_store:SecretStore):self.store=secret_store
    @staticmethod
    def _api_base(site_url, api_base=None):
        """Use WordPress's authoritative rest_url() when the admin provides it.

        The public home_url may not match the installation path; a WordPress
        network can also expose REST via index.php?rest_route= instead of
        pretty permalinks. Never silently drop a site subdirectory.
        """
        source=urllib.parse.urlsplit(str(site_url).strip())
        if source.scheme not in ('http','https') or not source.hostname or source.username or source.password or source.fragment:
            raise ValueError('invalid_wordpress_url')
        if api_base is None:
            path=source.path.rstrip('/')+'/wp-json/prstudio-unified/v1'
            return urllib.parse.urlunsplit((source.scheme,source.netloc,path,'',''))
        target=urllib.parse.urlsplit(str(api_base).strip())
        if target.scheme != source.scheme or target.netloc.lower() != source.netloc.lower():
            raise ValueError('wordpress_api_origin_mismatch')
        if not target.hostname or target.username or target.password or target.fragment:
            raise ValueError('wordpress_api_invalid')
        q=urllib.parse.parse_qs(target.query,keep_blank_values=True)
        route=q.get('rest_route',[])
        is_query_route=(len(route)==1 and route[0].rstrip('/')=='/prstudio-unified/v1')
        is_pretty=(target.path.rstrip('/').endswith('/wp-json/prstudio-unified/v1')
                   and not route and not target.query)
        if not(is_query_route or is_pretty):
            raise ValueError('wordpress_api_invalid_route')
        if is_query_route and any(k!='rest_route' for k in q):
            raise ValueError('wordpress_api_unexpected_query')
        return str(api_base).strip().rstrip('/') if is_pretty else str(api_base).strip()
    def _request(self,url,method='GET',body=None,key=None,timeout=30):
        data=None if body is None else json.dumps(body).encode();headers={'Accept':'application/json','Content-Type':'application/json'}
        if key:headers['X-PRStudio-Device-Key']=key
        req=urllib.request.Request(url,data=data,headers=headers,method=method)
        opener=urllib.request.build_opener(_NoRedirect())
        try:
            with opener.open(req,timeout=timeout) as r:
                if urllib.parse.urlparse(r.geturl()).netloc!=urllib.parse.urlparse(url).netloc:raise RuntimeError('cross_origin_redirect_forbidden')
                return json.loads(r.read() or b'{}')
        except urllib.error.HTTPError as e:
            try:payload=json.loads(e.read() or b'{}')
            except:payload={}
            raise RuntimeError(f'http_{e.code}:{payload.get("message",e.reason)}')
    def pair(self,site_url,code,name='RP Local Agent',api_base=None):
        api=self._api_base(site_url,api_base=api_base); old=self.store.load() or {}
        caps={'rpLocalAgent':True,'deviceRole':'local_agent','localTaskExecutor':True,'browserTaskExecutor':False,'version':'3.1.0.83','filesystem':True,'processes':True,'durableSupervisor':True,'outboundTransport':True}
        # Re-pairing must prove possession of the exact old device key.
        # Never send that key, or an old device UUID, to a different WordPress.
        prior_site=str(old.get('site_url') or '').strip()
        previous_api=str(old.get('api_base') or '').strip()
        same_site=False
        if prior_site:
            try:same_site=self._api_base(prior_site,api_base=previous_api if previous_api else None)==api
            except ValueError:same_site=False
        previous_device_id=str(old.get('device_id') or '') if same_site else ''
        prior_key=str(old.get('device_key') or '') if same_site else ''
        if previous_device_id and not prior_key:
            raise RuntimeError('re_pair_requires_previous_device_key')
        payload={'code':str(code).strip(),'name':name,'client_type':'rp_local_agent',
                 'previous_device_id':previous_device_id,'capabilities':caps}
        data=self._request(self._join_api_url(api,'/pair'),'POST',payload,key=prior_key if previous_device_id else None,timeout=20)
        returned_api=str(data.get('api_base') or '').rstrip('/')
        src=urllib.parse.urlparse(api); dst=urllib.parse.urlparse(returned_api)
        if dst.scheme not in ('http','https') or not dst.netloc: raise RuntimeError('pair_response_invalid_api_base')
        if (src.scheme.lower(),src.netloc.lower())!=(dst.scheme.lower(),dst.netloc.lower()): raise RuntimeError('pair_response_cross_origin_api_base_forbidden')
        creds={'site_url':site_url,'api_base':returned_api,'device_id':data['device_id'],'device_key':data['device_key'],'protocol_version':data.get('protocol_version',''),'contract_hash':data.get('contract_hash','')}
        self.store.save(creds);return {k:v for k,v in creds.items() if k!='device_key'}
    def creds(self):return self.store.load()
    @staticmethod
    def _join_api_url(api_base,path):
        """Preserve query-style WordPress REST routes and append endpoint query parameters."""
        base=urllib.parse.urlsplit(str(api_base).rstrip('/'))
        suffix=urllib.parse.urlsplit(str(path))
        qs=urllib.parse.parse_qsl(base.query,keep_blank_values=True)
        routes=[value for key,value in qs if key=='rest_route']
        if routes:
            route=routes[-1].rstrip('/')+'/'+suffix.path.lstrip('/')
            rest=[('rest_route',route)]
            rest.extend((key,value) for key,value in qs if key!='rest_route')
            rest.extend(urllib.parse.parse_qsl(suffix.query,keep_blank_values=True))
            return urllib.parse.urlunsplit((base.scheme,base.netloc,base.path,urllib.parse.urlencode(rest),''))
        return str(api_base).rstrip('/')+str(path)
    def api(self,path,method='GET',body=None,timeout=30,expected_pairing=None):
        c=self.creds()
        if not c:raise RuntimeError('wordpress_not_paired')
        if expected_pairing is not None and pairing_identity(c) != expected_pairing:
            raise RuntimeError('wordpress_pairing_changed')
        return self._request(self._join_api_url(c['api_base'],path),method,body,c['device_key'],timeout)
    def heartbeat(self):return self.api('/device/heartbeat','POST',{'capabilities':{'rpLocalAgent':True,'deviceRole':'local_agent','localTaskExecutor':True,'browserTaskExecutor':False,'version':'3.1.0.83','filesystem':True,'processes':True,'durableSupervisor':True,'outboundTransport':True}},20)
    def delegate_browser_executor(self,extension_id,profile_instance_id,browser_family='chromium',name='RpSuite Browser',previous_device_id=''):
        return self.api('/device/browser-executor/delegate','POST',{
            'extension_id':str(extension_id),
            'profile_instance_id':str(profile_instance_id),
            'browser_family':str(browser_family),
            'name':str(name)[:160],
            'previous_device_id':str(previous_device_id or ''),
        },20)

    def upload_observation_screenshot(self, task_id, lease, image, *, expected_pairing):
        return self.api('/artifact/screenshot', 'POST', {
            'capture_mode': 'local_playwright_observe',
            'task_id': task_id,
            'lease_token': lease,
            'image': 'data:image/png;base64,' + base64.b64encode(image).decode('ascii'),
        }, timeout=20, expected_pairing=expected_pairing)
    def next_task(self, wait=20, *, expected_pairing=None):
        return self.api('/tasks/next?wait='+str(int(wait)), 'GET', None, max(30, int(wait)+10),
                        expected_pairing=expected_pairing).get('task')
    def running(self, task, lease, *, expected_pairing=None):
        return self.api(f'/tasks/{task}/running', 'POST', {'lease_token': lease}, timeout=8,
                        expected_pairing=expected_pairing)
    def task_heartbeat(self, task, lease, *, expected_pairing=None):
        return self.api(f'/tasks/{task}/heartbeat', 'POST', {'lease_token': lease}, timeout=8,
                        expected_pairing=expected_pairing)
    def checkpoint(self,task,lease,step,result):return self.api(f'/tasks/{task}/checkpoint','POST',{'lease_token':lease,'step_index':step,'result':result})
    def complete(self, task, lease, result, receipt=None, *, expected_pairing=None):
        body = {'lease_token': lease, 'result': result}
        if receipt is not None:
            body['receipt'] = receipt
        return self.api(f'/tasks/{task}/complete', 'POST', body, timeout=8, expected_pairing=expected_pairing)
    def fail(self, task, lease, error, *, expected_pairing=None):
        return self.api(f'/tasks/{task}/fail', 'POST', {'lease_token': lease, 'error': error}, timeout=8, expected_pairing=expected_pairing)
    def task_status(self, task, *, expected_pairing=None):
        return self.api(f'/tasks/{task}', timeout=8, expected_pairing=expected_pairing)

class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,req,fp,code,msg,headers,newurl):raise RuntimeError('redirect_forbidden')
