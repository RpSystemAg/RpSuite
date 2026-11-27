from __future__ import annotations
import threading
from .secret_store import SecretStore

class BrowserIdentityBroker:
    """Issues/reuses credentials only after trusted Native Messaging bootstrap."""
    def __init__(self,task_store,wordpress_transport,secret_store:SecretStore,local_api_base:str):
        self.tasks=task_store;self.wp=wordpress_transport;self.store=secret_store;self.local_api_base=local_api_base.rstrip('/');self._lock=threading.RLock()

    def _load(self):
        value=self.store.load() or {}
        return value if isinstance(value,dict) else {}

    def _save(self,value):self.store.save(value)

    def bootstrap(self,extension_id:str,profile_instance_id:str,browser_family:str,existing_wordpress_device_id:str='',wordpress_auth_expired:bool=False):
        with self._lock:
            all_rows=self._load();row=dict(all_rows.get(profile_instance_id) or {})
            if row.get('extension_id') and row['extension_id'] != extension_id:
                raise PermissionError('browser_profile_extension_ownership_changed')
            if row.get('browser_family') and row['browser_family'] != browser_family:
                raise PermissionError('browser_profile_family_ownership_changed')
            local=dict(row.get('local_core') or {})
            auth=self.tasks.authenticate_credential(local.get('device_key','')) if local.get('device_key') else None
            if not auth:
                caps={
                    'deviceRole':'browser_bridge_client','localTaskExecutor':False,'browserTaskExecutor':False,
                    'browserBridgeClient':True,'nativeProfileInstanceId':profile_instance_id,
                    'extensionId':extension_id,'browserFamily':browser_family,'version':'3.1.0',
                }
                issued=self.tasks.issue_trusted_device('RpSuite Browser Bridge',caps,local.get('device_id',''))
                local={
                    **issued,'api_base':self.local_api_base+'/prstudio-unified/v1','protocol_version':'3.1.0',
                    'server_capabilities':{'localAgent':True,'browserBridge':True,'signedRequests':True,'rotatingSessionToken':True},
                    'native_messaging':{'available':True,'host_name':'com.rpsuite.browser_bridge','control_plane':True},
                }
            else:
                # Rotate the short-lived session on native reconnect; device key remains DPAPI-protected locally.
                session=self.tasks.issue_session(auth['device_id'])
                local.update(session)
            wp_identity=None
            wp_error=None
            wp_creds=self.wp.creds()
            if wp_creds:
                delegated=dict(row.get('wordpress') or {})
                delegated_id=str(delegated.get('device_id') or '')
                existing_id=str(existing_wordpress_device_id or '')
                # The paired Local Agent remains the authority that delegates browser_executor identity.
                # Reuse is allowed only when the extension presents the same delegated device that this
                # profile already owns and it has not observed an authentication failure. Any missing,
                # mismatched or expired identity is rotated through WordPress, where previous-device
                # parent binding is checked before revocation. This makes revoke -> reconnect/re-pair
                # self-healing without a second pairing code or a user-visible browser credential.
                reuse_existing=bool(existing_id and delegated_id and existing_id==delegated_id and not wordpress_auth_expired and delegated.get('device_key'))
                if reuse_existing:
                    wp_identity={
                        'site_url':wp_creds.get('site_url',''),'api_base':wp_creds.get('api_base',''),
                        'existing_device_id':existing_id,'delegated':False,'credential_rotated':False,
                    }
                else:
                    # Browser-reported IDs are untrusted for WordPress rotation.
                    # Rotate only the executor previously delegated to this exact
                    # profile by this Local Agent. On a fresh profile, let the
                    # already paired Local Agent issue a new delegated identity;
                    # never request revocation of an unknown historical device.
                    previous_id=delegated_id
                    try:
                        data=self.wp.delegate_browser_executor(extension_id,profile_instance_id,browser_family,'RpSuite Browser',previous_id)
                        delegated={
                            'site_url':wp_creds.get('site_url',''),'api_base':str(data.get('api_base') or wp_creds.get('api_base','')).rstrip('/'),
                            'canonical_url':str(data.get('canonical_url') or ''),'device_id':str(data['device_id']),'device_key':str(data['device_key']),
                            'protocol_version':str(data.get('protocol_version') or ''),'browser_executor_protocol':str(data.get('browser_executor_protocol') or ''),
                            'root_identity':str(data.get('root_identity') or 'wordpress_url_plus_pairing_via_paired_local_agent'),
                        }
                        wp_identity={**delegated,'delegated':True,'credential_rotated':bool(previous_id)}
                        row['wordpress']=delegated
                    except Exception as exc:
                        # A WordPress outage or authorization failure must not
                        # prevent the separately authenticated Chrome-Local channel.
                        # Fail closed for WordPress: never return guessed credentials.
                        wp_error={'code':'wordpress_browser_delegation_failed',
                                  'detail':str(exc)[:240]}
            row['local_core']=local;row['extension_id']=extension_id;row['browser_family']=browser_family
            all_rows[profile_instance_id]=row;self._save(all_rows)
            return {'local_core':local,'wordpress':wp_identity,'wordpress_paired':bool(wp_creds),
                    'wordpress_bootstrap_error':wp_error}
