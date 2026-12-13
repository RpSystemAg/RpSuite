const MAX_SHARD_RAW = 512 * 1024;
const CACHE_ENTRIES = 2;

function utf8(bytes) { return new TextDecoder().decode(bytes); }
function hex(bytes) { return [...new Uint8Array(bytes)].map((b)=>b.toString(16).padStart(2,'0')).join(''); }
async function sha256(bytes) { return hex(await crypto.subtle.digest('SHA-256', bytes)); }
async function gunzip(bytes) {
  if (typeof DecompressionStream !== 'function') throw new Error('gzip_decompression_unavailable');
  const stream = new Blob([bytes]).stream().pipeThrough(new DecompressionStream('gzip'));
  return new Uint8Array(await new Response(stream).arrayBuffer());
}
function bucket(key, count, namespace='') {
  // Browser reader uses an async SHA bucket resolver below; kept separate so no
  // fake JS hash can drift from PHP/Python's canonical SHA-256 partitioning.
  return {key:String(key),count:Math.max(1,Number(count)||1),namespace:String(namespace)};
}
async function bucketId(spec) {
  const bytes=new TextEncoder().encode(`${spec.namespace}\0${spec.key}`);
  const digest=new Uint8Array(await crypto.subtle.digest('SHA-256',bytes));
  const n=((digest[0]*0x1000000)+(digest[1]*0x10000)+(digest[2]*0x100)+digest[3])>>>0;
  return String(n%spec.count).padStart(2,'0');
}

export class CompleteRuntimeRegistry {
  constructor({baseUrl=null, fetchImpl=null}={}) {
    this.baseUrl=baseUrl || (globalThis.chrome?.runtime?.getURL ? globalThis.chrome.runtime.getURL('generated/') : new URL('../generated/', import.meta.url).href);
    this.fetchImpl=fetchImpl || globalThis.fetch?.bind(globalThis);
    this.boot=null; this.error=''; this.cache=new Map(); this.browserExecutability=null; this.authorityReplica=null;
  }
  async _fetch(rel) {
    if (!this.fetchImpl) throw new Error('fetch_unavailable');
    const url=new URL(String(rel),this.baseUrl).href;
    const r=await this.fetchImpl(url,{cache:'no-store'});
    if (!r?.ok) throw new Error(`registry_fetch_failed:${r?.status||0}:${rel}`);
    return new Uint8Array(await r.arrayBuffer());
  }
  async _loadBoot() {
    if (this.boot) return this.boot;
    try {
      const raw=await this._fetch('rpsuite-complete-runtime-boot-map.json');
      const value=JSON.parse(utf8(raw));
      if (value?.schema_version!=='rpsuite.complete-runtime-boot-map.v3') throw new Error('unsupported_boot_schema');
      this.boot=value; this.error=''; return value;
    } catch (e) { this.error=String(e?.message||e); throw e; }
  }

  async _loadAuthorityReplica() {
    if (this.authorityReplica) return this.authorityReplica;
    try { this.authorityReplica=JSON.parse(utf8(await this._fetch('REGISTRY-AUTHORITY-REPLICA.json'))); }
    catch { this.authorityReplica={authoritative:false,generated_from:'RpSuite/RpConnectorSystem:contract'}; }
    return this.authorityReplica;
  }
  async _loadBrowserExecutability() {
    if (this.browserExecutability) return this.browserExecutability;
    try {
      const value=JSON.parse(utf8(await this._fetch('browser-action-executability.json')));
      this.browserExecutability=value?.actions&&typeof value.actions==='object'?value.actions:{};
    } catch { this.browserExecutability={}; }
    return this.browserExecutability;
  }
  async _payload(meta) {
    const key=String(meta?.path||'');
    if (this.cache.has(key)) { const v=this.cache.get(key); this.cache.delete(key); this.cache.set(key,v); return v; }
    const blob=await this._fetch(key);
    if (meta?.sha256 && await sha256(blob)!==String(meta.sha256)) throw new Error(`registry_shard_checksum_mismatch:${key}`);
    const raw=await gunzip(blob);
    if (raw.byteLength>MAX_SHARD_RAW) throw new Error(`registry_shard_too_large:${raw.byteLength}`);
    if (meta?.raw_sha256 && await sha256(raw)!==String(meta.raw_sha256)) throw new Error(`registry_shard_raw_checksum_mismatch:${key}`);
    const value=JSON.parse(utf8(raw));
    this.cache.set(key,value); while(this.cache.size>CACHE_ENTRIES) this.cache.delete(this.cache.keys().next().value);
    return value;
  }
  async _shard(section,key,namespace,group='shards') {
    const bid=await bucketId(bucket(key,section?.bucket_count||1,namespace));
    const meta=section?.[group]?.[bid]; return meta ? this._payload(meta) : {};
  }
  async status() {
    try {
      const b=await this._loadBoot(); const c=b.coverage||{};
      const same=JSON.stringify(c.expected||{})===JSON.stringify(c.indexed||{});
      const authority=await this._loadAuthorityReplica();
      const executable=await this._loadBrowserExecutability();
      const browserProtocolExecutable=Object.values(executable).filter((row)=>row?.protocol_executable===true).length;
      return {loaded:true,inventory_complete:Boolean(c.inventory_complete&&same),degraded:false,error:null,schema_version:b.schema_version,suite_version:b.suite_version,source_registry_hash:b.source_registry_hash,boot_map_hash:b.boot_map_hash,coverage:c,federation:b.federation||{},knowledge_authority:{mode:'canonical_resident_registry',generated_from:authority?.generated_from||'RpSuite/RpConnectorSystem:contract',authority_index_hash:authority?.authority_index_hash||'',peer_is_authoritative:false},browser_protocol_executable_actions:browserProtocolExecutable,legacy_browser_shadow_entries:Math.max(0,Number(c?.indexed?.browser_actions||0)-browserProtocolExecutable),cache_entries:this.cache.size};
    } catch(e) { return {loaded:false,inventory_complete:false,degraded:true,error:this.error||String(e),federation:{},cache_entries:this.cache.size}; }
  }
  async routing(kind,id) {
    const b=await this._loadBoot(); const c=b.categories?.[String(kind)]; if(!c) return null;
    const sh=await this._shard(c,String(id),String(kind),'route_shards'); const row=sh?.[String(id)]; if(!Array.isArray(row)) return null;
    return Object.fromEntries((c.routing_fields||[]).map((f,i)=>[f,row[i]??null]));
  }
  async detail(kind,id) {
    const b=await this._loadBoot(); const c=b.categories?.[String(kind)]; if(!c) return null;
    const sh=await this._shard(c,String(id),String(kind),'detail_shards'); const row=sh?.[String(id)]; return row&&typeof row==='object'&&!Array.isArray(row)?{...row}:null;
  }
  async resolveKnown(id) {
    const b=await this._loadBoot(); const loc=b.locator||{}; const sh=await this._shard(loc,String(id),'locator'); let kinds=Array.isArray(sh?.[String(id)])?[...sh[String(id)]]:[];
    // Historical runtime-registry-v3 contains 95 WordPress-owned actions in the
    // Browser category. The Local Authority marks them non-executable here so
    // they can never compete with their WordPress owner.
    if (kinds.includes('browser_actions')) {
      const execution=await this._loadBrowserExecutability();
      if (execution?.[String(id)]?.protocol_executable===false) kinds=kinds.filter((kind)=>kind!=='browser_actions');
    }
    const routes={}; for(const kind of kinds){const r=await this.routing(kind,id); if(r) routes[kind]=r;}
    return {known:kinds.length>0,id:String(id),kinds,routes,degraded:false,knowledge_authority:'canonical_resident_registry'};
  }
}
