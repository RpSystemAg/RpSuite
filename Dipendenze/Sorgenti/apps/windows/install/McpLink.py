from pathlib import Path
import json,os,sys,urllib.parse,urllib.request,urllib.error,ipaddress
ROOT=Path(__file__).resolve().parent
sys.path.insert(0,str(ROOT))
from rp_local_agent.wordpress_transport import WordPressTransport, _NoRedirect
from rp_local_agent.secret_store import SecretStore
def mcp_url():
    fallback=Path(os.environ['LOCALAPPDATA'])/'RpSuite'/'M11-Isolated'/'state'
    state=Path(os.environ.get('RPSUITE_STATE_ROOT') or fallback)
    creds=WordPressTransport(SecretStore(state/'wordpress-credentials.json')).creds()
    if not isinstance(creds,dict) or not creds.get('device_key') or not creds.get('api_base'):
        raise RuntimeError('wordpress_not_paired')
    url=WordPressTransport._join_api_url(creds['api_base'],'/mcp')
    u=urllib.parse.urlsplit(url)
    if u.scheme!='https' or not u.hostname or u.username or u.password or u.fragment:
        raise RuntimeError('public_https_mcp_required')
    try:
        ip=ipaddress.ip_address(u.hostname)
        if not ip.is_global:raise RuntimeError('private_mcp_address_forbidden')
    except ValueError:pass
    opener=urllib.request.build_opener(_NoRedirect())
    req=urllib.request.Request(url,headers={'Accept':'application/json, text/event-stream'})
    try:
        with opener.open(req,timeout=7) as reply:
            raise RuntimeError('mcp_missing_authentication_challenge')
    except urllib.error.HTTPError as exc:
        if exc.code!=401:raise RuntimeError('mcp_unexpected_status_'+str(exc.code))
        challenge=str(exc.headers.get('WWW-Authenticate') or '')
        if not challenge.lower().startswith('bearer '):raise RuntimeError('mcp_bearer_auth_missing')
        import re
        meta=re.search(r'resource_metadata="([^"]+)"',challenge)
        if not meta:raise RuntimeError('mcp_oauth_metadata_missing')
        meta_url=meta.group(1)
        parsed=urllib.parse.urlsplit(meta_url)
        if parsed.scheme!='https' or parsed.netloc!=u.netloc:raise RuntimeError('mcp_oauth_metadata_cross_origin')
    with opener.open(urllib.request.Request(meta_url,headers={'Accept':'application/json'}),timeout=5) as response:
        document=json.loads(response.read(32768))
    if document.get('resource')!=url or not document.get('authorization_servers'):
        raise RuntimeError('mcp_oauth_resource_mismatch')
    return url
if __name__=='__main__':
    try:print(mcp_url())
    except Exception as exc:
        print('MCP_LINK_UNAVAILABLE:'+str(exc),file=sys.stderr)
        sys.exit(3)
