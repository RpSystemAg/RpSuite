// CDP observation generations belong to one worker connection, ownership scope,
// document and pagination window. Missing baselines always recover with a full
// observation; a diff never silently crosses any of these boundaries.
export function sameLiveTargetIdentity(expected = {}, live = {}) {
  const clean = value => String(value || '').replace(/\s+/g,' ').trim();
  for (const key of ['tag','role','accessibleName','inputType','fieldName','href']) {
    const before=clean(expected[key]),after=clean(live[key]);
    if (before && before!==after) return false;
  }
  return !live.ariaHidden;
}

export function createSemanticObservationLedger({now=()=>Date.now(),makeGeneration=()=>`obs_${crypto.randomUUID()}`,ttlMs=300000,maxEntries=8,maxBytes=1000000}={}) {
  const entries=new Map();
  const size=value=>new TextEncoder().encode(JSON.stringify(value)).byteLength;
  const copy=value=>JSON.parse(JSON.stringify(value));
  const shape=snapshot=>Object.fromEntries(Object.entries(snapshot).filter(([key])=>!['observation'].includes(key)));
  const prune=()=>{for(const [key,row] of entries)if(now()-row.at>=ttlMs)entries.delete(key);};
  return {
    invalidate(tabId){entries.delete(Number(tabId));},
    clear(){entries.clear();},
    observe(tabId,scope,snapshot,args={}) {
      const mode=String(args.observationMode || args.observation_mode || 'full');
      if(!['full','diff'].includes(mode))throw Object.assign(new Error('observation_mode_invalid'),{code:'observation_mode_invalid'});
      prune();const key=Number(tabId),baseline=entries.get(key),current=copy(shape(snapshot)),bytes=size(current);
      const generation=makeGeneration();
      const base=String(args.baseGeneration || args.base_generation || '');
      let reason=mode==='full'?'full_requested':!baseline?'baseline_unavailable':baseline.scope!==scope?'scope_changed':base!==baseline.generation?'base_generation_mismatch':'';
      const envelope={mode:'full',generation,base_generation:null,reason,scope:'ownership_document_and_page',baseline_cached:bytes<=maxBytes};
      let result={...current,observation:envelope};
      if(!reason) {
        const before=baseline.snapshot,previous=new Map((before.interactive || []).map(row=>[row.targetRef,row]));
        const next=current.interactive || [],refs=new Set(next.map(row=>row.targetRef));
        const changes={metadata:{},removed_metadata:[],interactive:{upsert:next.filter(row=>JSON.stringify(row)!==JSON.stringify(previous.get(row.targetRef))),removed:[...previous.keys()].filter(ref=>!refs.has(ref)),order:next.map(row=>row.targetRef)}};
        for(const [field,value] of Object.entries(current)) {
          if(['interactive','text'].includes(field))continue;
          if(JSON.stringify(value)!==JSON.stringify(before[field]))changes.metadata[field]=value;
        }
        for(const field of Object.keys(before))if(!['interactive','text'].includes(field)&&!(field in current))changes.removed_metadata.push(field);
        if(current.text!==before.text)changes.text={operation:'replace',value:current.text ?? ''};
        const delta={ok:current.ok!==false,url:current.url,title:current.title,observation:{...envelope,mode:'diff',base_generation:baseline.generation,reason:null},changes};
        if(size(delta)<size(result))result=delta;
        else result.observation.reason='delta_not_smaller';
      }
      entries.delete(key);
      if(bytes<=maxBytes) {
        let total=[...entries.values()].reduce((sum,row)=>sum+row.bytes,0);
        while(entries.size && (entries.size>=maxEntries || total+bytes>maxBytes)) {
          const oldest=entries.keys().next().value;total-=entries.get(oldest).bytes;entries.delete(oldest);
        }
        entries.set(key,{scope,snapshot:current,generation,bytes,at:now()});
      } else result.observation.reason='baseline_budget_exceeded';
      return result;
    },
  };
}
