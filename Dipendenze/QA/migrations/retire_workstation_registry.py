"""One-way, schema-aware migration of the retired workstation execution plane.

Only source components are touched. Preserve operation IDs, schemas, resident
execution order, workflow bodies and existing authorization requirements.
Run in a disposable checkout, then verify the source suite before publication.
"""
import collections
import gzip
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[1]
WP = ROOT / 'apps/wordpress/rpsuite-unified-control'
C = WP / 'contract'
CH = ROOT / 'apps/chrome'
GEN = CH / 'generated'
LOCAL_KINDS = {'local_core_commands', 'local_core_services', 'mcp_tools_local_core'}
LOCAL_LANES = {'local_core_native', 'local_database', 'local_filesystem', 'local_playwright', 'local_wp_cli', 'local_wp_cli_bridge'}
ENGINEERING = {'engineering_status', 'engineering_repo_map', 'engineering_terminal', 'engineering_validate'}
RESIDENT_EXECUTORS = {'filesystem', 'PRSTUDIO_UC_MCP_Toolchain::filesystem_inspect', 'PRSTUDIO_UC_MCP_Toolchain::filesystem_write', 'PRSTUDIO_UC_MCP_Toolchain::local_wp_read'}
RETIRED_EXECUTORS = {'advisor', 'scheduler', 'local_core', 'computer_use', 'process', 'shell'}
AUTHORITY = 'canonical_resident_registry'
AUTHORITY_SOURCE = 'RpSuite/RpConnectorSystem:contract'
OLD_AUTHORITY = 'RpSuite-Local-Authority-2.0.0'
OLD_MODE = 'single_local_static_authority'


def require(ok, message):
    if not ok:
        raise ValueError(message)


def enc(obj):
    return json.dumps(obj, ensure_ascii=False, sort_keys=True, separators=(',', ':')).encode()


def sha(data):
    return hashlib.sha256(data).hexdigest()


def read(path):
    b = path.read_bytes()
    return json.loads(gzip.decompress(b) if path.suffix == '.gz' else b)


def write(path, obj):
    raw = enc(obj)
    if path.exists() and read(path) == obj:
        return
    path.write_bytes(gzip.compress(raw, compresslevel=9, mtime=0) if path.suffix == '.gz' else raw)


def refresh_hash(obj, key):
    obj.pop(key, None)
    obj[key] = sha(enc(obj))


def edit(path, old, new):
    b = path.read_bytes()
    old, new = old.encode(), new.encode()
    if b'\r\n' in b:
        old, new = old.replace(b'\n', b'\r\n'), new.replace(b'\n', b'\r\n')
    require(b.count(old) == 1, f'edit anchor: {path}: {old[:90]!r}')
    path.write_bytes(b.replace(old, new))


def prune_aliases(data):
    for key in list(data):
        if data[key] == 'local.command':
            del data[key]


def route_documents():
    routes = read(C / 'command-routes.json.gz')
    require(routes['routes']['local.command']['id'] == 'local_studio', 'retired route changed')
    del routes['routes']['local.command']
    prune_aliases(routes['aliases'])
    for key in ENGINEERING:
        require(routes['exact']['tool'][key]['executor_lane'] == 'local_core', key)
        routes['exact']['tool'][key]['executor_lane'] = 'wordpress_native'
    for row in routes['prepared_opcodes'].values():
        if row.get('id') in ENGINEERING:
            row['executor_lane'] = 'wordpress_native'
        if row.get('intent') == 'local.command':
            require(row['id'] == 'local_studio', 'shared opcode')
            row['intent'] = 'local_studio'
    routes['counts']['compiled_high_frequency_routes'] = len(routes['routes'])
    refresh_hash(routes, 'command_routes_hash')
    write(C / 'command-routes.json.gz', routes)
    runtime = read(C / 'rpsuite-runtime-index.json')
    del runtime['routes']['local.command']
    prune_aliases(runtime['aliases'])
    for key in ENGINEERING:
        runtime['exact']['tool'][key]['executor_lane'] = 'wordpress_native'
    runtime['counts']['compiled_high_frequency_routes'] = len(runtime['routes'])
    runtime['counts']['aliases'] -= 3
    runtime['counts']['explicit_routes'] -= 1
    write(C / 'rpsuite-runtime-index.json', runtime)
    a = read(WP / 'capabilities/agency-capabilities.json')
    old = a['capabilities']
    removed = [r for r in old if r['id'].startswith('local.')]
    require(len(removed) == 13 and all(r['executor'] == 'PRSTUDIO_UC_Local_Capabilities::execute' for r in removed), 'unexpected retired overlay')
    a['capabilities'] = [r for r in old if r not in removed]
    write(WP / 'capabilities/agency-capabilities.json', a)
    subprocess.run([sys.executable, '-B', str(ROOT/'tools/workflow_index.py'), '--write'], check=True, cwd=ROOT)


def remove_record(kind, identifier):
    return kind in LOCAL_KINDS or (kind in {'commands','routes'} and identifier == 'local.command') or (kind == 'executors' and identifier in RETIRED_EXECUTORS) or (kind == 'skills' and identifier == 'local-core-operations')


def clean_chain(row, kind, identifier):
    if 'execution_chain' in row:
        chain = row['execution_chain']
        if any(l in LOCAL_LANES for l in chain):
            keep = [l for l in chain if l not in LOCAL_LANES]
            if not keep and ((kind == 'commands' and identifier in ENGINEERING) or (kind == 'executors' and identifier in RESIDENT_EXECUTORS)):
                keep = ['wordpress_native']
            require(bool(keep), f'unclassified empty execution chain: {kind}|{identifier}')
            row['execution_chain'] = keep
            # No automatic browser substitution or cross-peer retries.
            if keep == ['browser_extension'] and 'fallback_policy' in row:
                row['fallback_policy'] = 'browser_cdp_deterministic'
    if kind == 'commands' and identifier in ENGINEERING and 'executor' in row:
        row['executor'] = 'wordpress_native'
    if kind == 'executors' and 'sources' in row:
        row['sources'] = [v for v in row['sources'] if v != 'local_command']
    return row


def update_shard(base, meta, obj):
    path = base / meta['path']
    write(path, obj)
    blob = path.read_bytes()
    raw = gzip.decompress(blob)
    meta['count'] = len(obj)
    meta['sha256'] = sha(blob)
    meta['uncompressed_bytes'] = len(raw)
    if 'compressed_bytes' in meta:
        meta['compressed_bytes'] = len(blob)
    if 'raw_sha256' in meta:
        meta['raw_sha256'] = sha(raw)
    return meta


def clean_federation(fed):
    for lane in LOCAL_LANES:
        fed['execution_lanes'].pop(lane, None)
    fed['peers'].pop('local_core', None)
    fed['authority_domains'].pop('local_process_state', None)
    for d in fed['authority_domains'].values():
        d['secondary_observers'] = [v for v in d.get('secondary_observers', []) if v != 'local_core']
        if d.get('primary_observer') == 'local_core':
            # Observation of server-owned state is not an offline recovery guarantee.
            d['primary_observer'] = 'wordpress'
            d['secondary_observers'] = [v for v in d['secondary_observers'] if v != 'wordpress']
    fed['selection_policy'].pop('official_playwright_requires_explicit_compatibility_engine', None)
    return fed


def boot_registry():
    b = read(C / 'rpsuite-complete-runtime-boot-map.json')
    old_counts = b['coverage']['indexed'].copy()
    records = {}
    for kind in sorted(LOCAL_KINDS):
        cat = b['categories'].pop(kind)
        for group in ('route_shards', 'detail_shards'):
            for m in cat[group].values():
                (C / m['path']).unlink()
        b['detail_contract'].pop(kind, None)
    removed = set()
    for kind, cat in b['categories'].items():
        details = {}
        for m in cat['detail_shards'].values():
            rows = read(C / m['path'])
            for identifier in list(rows):
                if remove_record(kind, identifier):
                    removed.add((kind, identifier)); del rows[identifier]
                else:
                    clean_chain(rows[identifier], kind, identifier)
            details.update(rows)
            update_shard(C, m, rows)
        # Project only the changed fields from details into existing compact routes.
        for m in cat['route_shards'].values():
            rows = read(C / m['path'])
            for identifier in list(rows):
                if identifier not in details:
                    del rows[identifier]; continue
                for pos, field in enumerate(cat['routing_fields']):
                    if field in ('execution_chain','executor','fallback_policy') and field in details[identifier]:
                        rows[identifier][pos] = details[identifier][field]
            update_shard(C, m, rows)
        require(sum(m['count'] for m in cat['route_shards'].values()) == len(details), f'route/detail coverage {kind}')
        cat['count'] = len(details)
        for plane in ('route','detail'):
            cat[f'max_{plane}_shard_uncompressed_bytes'] = max(m['uncompressed_bytes'] for m in cat[f'{plane}_shards'].values())
        records[kind] = details
    pre = b['catalogs']['precondition_catalog']; retired_pre = set()
    for m in pre['shards'].values():
        rows = read(C / m['path'])
        for identifier in list(rows):
            if 'local_core_running' in rows[identifier]:
                retired_pre.add(identifier); del rows[identifier]
        update_shard(C,m,rows)
    require(len(retired_pre)==2 and not any(r.get('preconditions_ref') in retired_pre for rows in records.values() for r in rows.values()), 'remaining precondition references')
    pre['count'] = sum(m['count'] for m in pre['shards'].values())
    pre['max_shard_uncompressed_bytes'] = max(m['uncompressed_bytes'] for m in pre['shards'].values())
    for m in b['locator']['shards'].values():
        rows = read(C/m['path'])
        for identifier in list(rows):
            rows[identifier] = [k for k in rows[identifier] if k in records and identifier in records[k]]
            if not rows[identifier]: del rows[identifier]
        update_shard(C,m,rows)
    b['locator']['count'] = sum(m['count'] for m in b['locator']['shards'].values())
    b['known_id_count'] = b['locator']['count']
    counts = {kind:len(rows) for kind,rows in records.items()}
    b['coverage'].update(expected=counts,indexed=counts,missing={k:[] for k in counts},coverage_percent=100,inventory_complete=True)
    b['index_object_count'] = sum(counts.values())
    b['aliases'].pop('local_command',None); prune_aliases(b['aliases']['command'])
    clean_federation(b['federation'])
    for k in ('browser_verified_optional_playwright','local_model_free_fail_closed'):
        require(not any(r.get('fallback_policy')==k for rows in records.values() for r in rows.values()), f'retained fallback {k}')
        b['fallback_policies'].pop(k,None)
    metas = [m for cat in b['categories'].values() for group in ('route_shards','detail_shards') for m in cat[group].values()] + list(b['locator']['shards'].values()) + [m for cat in b['catalogs'].values() for m in cat['shards'].values()]
    b['shard_file_count'] = len(metas)
    b['shard_hash_aggregate'] = sha(enc({m['path']:m['sha256'] for m in metas}))
    b['source_registry_hash'] = sha(enc(records))
    refresh_hash(b,'boot_map_hash')
    write(C/'rpsuite-complete-runtime-boot-map.json',b)
    print('boot registry',sum(old_counts.values()),'->',b['index_object_count'],'objects',flush=True)
    return b,retired_pre


def contract_indexes(b,retired_pre):
    base=C/'operation-contracts-v1'; m=read(base/'manifest.json')
    removed_contracts=set()
    for meta in m['doc_shards'].values():
        rows=read(base/meta['path'])
        for key in list(rows):
            v=rows[key]; prefix=key.split(':',1)[0]
            if prefix in {'local_core_command','local_core_service'} or key.startswith('mcp_tool:local_core:') or key in {'command:local.command','route:local.command'}:
                removed_contracts.add(key); del rows[key]; continue
            if v.get('executor')=='local_core' and v.get('id') in ENGINEERING: v['executor']='wordpress_native'
            if v.get('contract_authority')==OLD_MODE: v['contract_authority']=AUTHORITY
            if str(v.get('canonical_source','')).startswith(OLD_AUTHORITY): v['canonical_source']=AUTHORITY_SOURCE+'/operation-contracts-v1'
        update_shard(base,meta,rows)
    m['contract_count']=sum(x['count'] for x in m['doc_shards'].values());m['canonical_source']=AUTHORITY_SOURCE+'/operation-contracts-v1';refresh_hash(m,'manifest_hash');write(base/'manifest.json',m)
    u=C/'unified-operation-index-v1'; mirror=u/'operation-contracts-v1'
    for f in base.rglob('*'):
        if f.is_file(): shutil.copyfile(f,mirror/f.relative_to(base))
    j=read(u/'manifest.json'); removed=set(); counts=collections.Counter(); valid=set()
    for meta in j['object_store']['shards'].values():
        rows=read(u/meta['path'])
        for key in list(rows):
            v=rows[key];kind,identifier=v['kind'],v['id']
            if remove_record(kind,identifier) or (kind=='catalog_precondition' and identifier in retired_pre):
                removed.add(key);del rows[key];continue
            clean_chain(v,kind,identifier)
            if kind == 'skills' and identifier == 'rpsuite-control-plane':
                v['description']=v['description'].replace('WordPress, Local Core or Browser peers','WordPress or Browser peers')
            require(v.get('operation_contract_ref') not in removed_contracts, f'dangling contract: {key}')
            counts[kind]+=1;valid.add(key)
        update_shard(u,meta,rows)
    for plane in ('exact_index','token_index'):
        obj=j[plane]
        for meta in obj['shards'].values():
            rows=read(u/meta['path'])
            for key in list(rows):
                rows[key]=[ref for ref in rows[key] if ref not in removed]
                require(all(ref in valid for ref in rows[key]), f'dangling posting {plane} {key}')
                if not rows[key]:del rows[key]
            update_shard(u,meta,rows)
        obj['max_uncompressed_bytes']=max(x['uncompressed_bytes'] for x in obj['shards'].values())
    j['exact_index']['key_count']=sum(x['count'] for x in j['exact_index']['shards'].values())
    j['token_count']=sum(x['count'] for x in j['token_index']['shards'].values())
    j['object_store']['max_uncompressed_bytes']=max(x['uncompressed_bytes'] for x in j['object_store']['shards'].values())
    j['counts']=dict(counts);j['object_count']=sum(counts.values());j['authority'].update(folder=AUTHORITY_SOURCE,mode=AUTHORITY)
    for policy in (j['role_policy'],j['orchestrator_contract']['knowledge_classes_by_role']):
        for k in policy:policy[k]=[v for v in policy[k] if v not in LOCAL_KINDS]
    j['operation_contracts'].update(contract_count=m['contract_count'],manifest_hash=m['manifest_hash'])
    refresh_hash(j,'index_hash');write(u/'manifest.json',j)
    print('unified registry',j['object_count'],'objects;',len(removed),'retired rows removed;',len(removed_contracts),'contracts removed',flush=True)
    return j['index_hash']


def projections(b,authority_hash):
    for d in (C,GEN):
        old=d/'LOCAL-AUTHORITY-REPLICA.json';new=d/'REGISTRY-AUTHORITY-REPLICA.json'
        obj=read(old);obj.update(generated_from=AUTHORITY_SOURCE,authority_index_hash=authority_hash);write(new,obj);old.unlink()
    shutil.rmtree(GEN/'runtime-registry-v3');shutil.copytree(C/'runtime-registry-v3',GEN/'runtime-registry-v3')
    shutil.copyfile(C/'rpsuite-complete-runtime-boot-map.json',GEN/'rpsuite-complete-runtime-boot-map.json')
    g=read(GEN/'rpsuite-complete-runtime-registry.json');g.update(coverage=b['coverage'],federation=b['federation'],fallback_policies=b['fallback_policies'],source_boot_map_hash=b['boot_map_hash'],source_registry_hash=b['source_registry_hash']);write(GEN/'rpsuite-complete-runtime-registry.json',g)
    d=read(C/'rpsuite-self-manifest.json');d['components'].pop('local_core');d['domains'].pop('local');d['routes'].pop('local.command');d['source_registry_hash']=b['source_registry_hash'];refresh_hash(d,'manifest_hash');write(C/'rpsuite-self-manifest.json',d)
    d=read(C/'compatibility-matrix.json');
    for key in list(d):
        if key.startswith('local_core_'):del d[key]
    d['mcp_protocol_scope']='wordpress_control_plane';write(C/'compatibility-matrix.json',d)
    d=read(C/'semantic-completion-policy.json');d['canonical_source']=AUTHORITY_SOURCE+'/semantic-completion-policy.json';d['source_authority'].pop('local_runtime',None);d['source_authority'].update(routing_knowledge=AUTHORITY,wordpress_source='wordpress');write(C/'semantic-completion-policy.json',d)


def source_fixes():
    edit(ROOT/'tests/integration/test-admission.php',"'rpsg_exact_local_status', 'rpsg_recovery'","'rpsg_read_only_requested', 'rpsg_recovery'")
    f=CH/'lib/mv3-wake.js';s=f.read_text();i=s.index('export function orderedRemoteHosts(')
    require(s[i:].count('export function')==1,'host selector tail');f.write_text(s[:i]+'''// A retired issuer may be retained in receipts, but never selected for new work.
export function orderedRemoteHosts({ wordpress = null } = {}) {
  return wordpress?.deviceKey && wordpress?.apiBase && !wordpress?.authExpired ? [wordpress] : [];
}
''')
    f=CH/'lib/complete-runtime-registry.js';s=f.read_text().replace('LOCAL-AUTHORITY-REPLICA.json','REGISTRY-AUTHORITY-REPLICA.json').replace(OLD_AUTHORITY,AUTHORITY_SOURCE).replace(OLD_MODE,AUTHORITY);f.write_text(s)
    f=WP/'includes/class-prstudio-uc-complete-runtime-registry.php';s=f.read_text().replace(OLD_MODE,AUTHORITY).replace(OLD_AUTHORITY,AUTHORITY_SOURCE);f.write_text(s)
    f=WP/'includes/class-prstudio-uc-control-plane-v2.php';s=f.read_text().replace('single_local_authority',AUTHORITY);f.write_text(s)
    f=ROOT/'apps/chrome/tests/deterministic-engine-alignment.test.mjs';s=f.read_text().replace("assert.equal(registry.federation?.execution_lanes?.local_playwright?.automatic, false);\n  assert.equal(registry.federation?.execution_lanes?.local_playwright?.compatibility_only, true);", "assert.deepEqual(Object.keys(registry.federation.execution_lanes).sort(), ['browser_extension','federated_phase_router','wordpress_native','wordpress_rest']);");f.write_text(s)

    edit(WP/'includes/class-prstudio-uc-capability-registry.php', "    public static function exact_lookup_metadata(): array {\n        return array('total_capabilities' => (int)(self::counts()['capabilities'] ?? 0), 'registry_hash' => self::hash());\n    }", "    public static function exact_lookup_metadata(): array {\n        $dir = dirname(self::path());\n        $raw = is_readable($dir . '/lookup-metadata.json') ? file_get_contents($dir . '/lookup-metadata.json', false, null, 0, 4097) : false;\n        $metadata = is_string($raw) && strlen($raw) <= 4096 ? json_decode($raw, true) : null;\n        if (!is_array($metadata) || !is_int($metadata['total_capabilities'] ?? null) || $metadata['total_capabilities'] < 1\n            || !preg_match('/^[a-f0-9]{64}$/D', (string)($metadata['registry_hash'] ?? ''))\n            || !is_readable($dir . '/lookup-records.jsonl') || !hash_equals($metadata['registry_hash'], (string)hash_file('sha256', $dir . '/lookup-records.jsonl'))) {\n            throw new RuntimeException('runtime_record_metadata_invalid');\n        }\n        return $metadata;\n    }")
    edit(ROOT/'tests/integration/test-compound-routing.php', "($rejected['error'] ?? '') === 'command_domain_route_conflict'", "($rejected['error'] ?? '') === ($domain === 'local' ? 'unsupported_execution_domain' : 'command_domain_route_conflict')")
    # Update active caller-facing state/rollback guidance without changing storage or permissions.
    replacements = {
        'standalone-gateway/index.php': [('WordPress, Local Core or Browser peer','WordPress or Browser peer'),('durable history belongs to Local Core','durable history must be retained by the caller or authorized external storage'),('Local Core, but self-removal','an authorized server administrator, but self-removal')],
        'includes/class-prstudio-uc-seo-autopilot.php': [('local_core_or_caller','caller'),('Local Core/the orchestrator','the orchestrator'),('Local Core or the caller','the caller'),('Local Core/caller','caller')],
        'includes/class-wpaib-enterprise.php': [('request_or_local_core','request_or_caller')],
        'includes/class-prstudio-uc-mcp-v5.php': [('Local Core/caller','the caller')],
        'includes/class-prstudio-uc-enterprise-engine.php': [('Local Core is the durable authority','the caller or authorized external storage must retain durable state')],
        'includes/class-prstudio-uc-database-backend.php': [('esterno/Local Core','esterno autorizzato'),('Local Core o storage esterno','storage esterno autorizzato'),('Local Core/storage esterno','storage esterno autorizzato')],
        'includes/class-prstudio-uc-complete-action-executor.php': [('Local Core o storage esterno','storage esterno autorizzato'),('Local Core/storage esterno','storage esterno autorizzato')],
        'includes/class-wpaib-mcp.php': [('la continuità durevole appartiene a Local Core','la continuità durevole deve essere conservata dal chiamante')],
    }
    for rel, pairs in replacements.items():
        p=WP/rel;data=p.read_bytes()
        for old,new in pairs:
            require(old.encode() in data, f'missing wording anchor: {rel}: {old}')
            data=data.replace(old.encode(),new.encode())
        p.write_bytes(data)
    d=read(WP/'BUILD-INFO.json');u=read(C/'unified-operation-index-v1/manifest.json');r=read(C/'command-routes.json.gz')
    d['browser_executor_delegation']='direct WordPress pairing for the browser_executor identity'
    d['browser_executor_roles'].pop('local_agent',None)
    d['browser_local_agent_required']=False;d['browser_local_core_required']=False
    for k in ('local_playwright_provider','local_playwright_readback','local_first_runtime'):d.pop(k,None)
    d['federated_control_plane'].update(knowledge_replica='generated_from_resident_registry',mode='resident_peer_execution',permanent_master=AUTHORITY_SOURCE,wordpress_required_for_suite_survival=True)
    d['knowledge_authority'].update(counts=u['counts'],exact_key_count=u['exact_index']['key_count'],folder=AUTHORITY_SOURCE,index_hash=u['index_hash'],mode=AUTHORITY,object_count=u['object_count'],token_count=u['token_count'])
    d['knowledge_authority'].pop('local_core_binary_source_available',None)
    d['command_compiler'].pop('local_core_pair_credential',None)
    d['command_compiler'].update(command_routes_hash=r['command_routes_hash'],deterministic_routes=len(r['routes']),prepared_opcodes=len(r['prepared_opcodes']))
    write(WP/'BUILD-INFO.json',d)
    d=read(CH/'BUILD-INFO.json');d['official_playwright_optional']=False;d['locator_semantics']='CDP-first Browser Engine is authoritative for browser registry actions; unsupported engines are rejected.';write(CH/'BUILD-INFO.json',d)
    p=CH/'tests/deterministic-engine-alignment.test.mjs';s=p.read_text().replace('Playwright as explicit compatibility only','unsupported engines are rejected').replace('build.official_playwright_optional, true','build.official_playwright_optional, false').replace('/never selected automatically/i','/unsupported engines are rejected/i');p.write_text(s)
    d=read(C/'design-intelligence-profile-v1.json');d['stack_policy']['existing_stack_examples'].remove('Python Local Core');write(C/'design-intelligence-profile-v1.json',d)
    p=WP/'readme.txt';data=p.read_bytes();head,history=data.split(b'== Changelog ==',1);nl=b'\r\n' if b'\r\n' in head else b'\n'
    rows=head.decode().splitlines();changes={9:"PR STUDIO Unified Control is the WordPress/WooCommerce control plane for RpSuite. Browser tasks are leased only to the browser_executor pool for the paired real Chrome/Edge profile.",15:"3. Install/reload RP Browser Extension and pair directly with the WordPress URL and pairing code.",16:"4. Verify the browser_executor registration and browser profile before dispatching browser work.",19:"7. Optional: Tools > PR STUDIO > Esecuzione e manutenzione sets WordPress-side scheduling and retention policy.",22:"WordPress persists owned jobs, leases, checkpoints, browser-task correlation and terminal state in SQL. The caller retains independent verification evidence and does not replay uncertain mutations. The Browser Extension does not become a second planner.",25:"For explicit Chrome/Edge/real-browser requests, the Browser Extension controls deterministically owned tabs through resident CDP. Unsupported engines and unavailable profiles fail closed."}
    for i,line in changes.items():rows[i-1]=line
    p.write_bytes(nl.join(x.encode() for x in rows)+nl+b'== Changelog =='+history)
    edit(ROOT/'integrations/chatgpt/rpsuite-personal/.codex-plugin/plugin.json','WordPress, WooCommerce, Local Core and browser operations','WordPress, WooCommerce and browser operations')
    edit(GEN/'rpsuite-contract-index.json','Native WordPress, Local Core and Browser','Native WordPress and Browser')
    edit(GEN/'browser-action-canonical-map.js','RpSuite-Local-Authority-2.0.0/unified/browser-action-canonical-map.json',AUTHORITY_SOURCE+'/browser-action-canonical-map.json')


def component_manifests():
    from release import integrity_records, encode
    for root,name,chrome in ((WP,'MANIFEST.json',False),(CH,'COMPONENT-MANIFEST.json',True)):
        m=read(root/name);exclusions=set(m['integrity_exclusions'])
        files={f.relative_to(root).as_posix():f.read_bytes() for f in root.rglob('*') if f.is_file() and not f.relative_to(root).as_posix().startswith('tests/') and f.relative_to(root).as_posix() not in exclusions}
        rows=[{'path':k,'bytes':len(v),'sha256':sha(v)} for k,v in sorted(files.items())]
        m.update(files=rows,file_count=len(rows),tree_digest=sha(''.join(f"{r['path']}\0{r['bytes']}\0{r['sha256']}\n" for r in rows).encode()))
        data=encode(m);(root/name).write_bytes(data)
        if chrome:
            integrity=read(root/'FILE-INTEGRITY.json');files[name]=data;integrity['files']=integrity_records(files);(root/'FILE-INTEGRITY.json').write_bytes(encode(integrity))
        else:(root/'FILE-INTEGRITY.json').write_bytes(data)


def main():
    route_documents();b,pre=boot_registry();h=contract_indexes(b,pre);projections(b,h);source_fixes();component_manifests()
    print('Resident registry migration complete; source fixtures and independent integrity checks still required.')


if __name__=='__main__':main()
