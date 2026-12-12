/** Safe visual obstruction inspection. Runs in the target page; does not execute clicks. */
export function inspectLocalObstruction(step) {
  const locator=step?.locator||{}, css=Array.isArray(locator.css)?locator.css.filter(Boolean):[];
  let matches=[];
  try {
    if(css.length){for(const sel of css){const found=[...document.querySelectorAll(sel)];if(found.length>1)return {ok:false,code:'target_ambiguous'};if(found.length===1){matches=found;break;}}}
    else if(locator.text){matches=[...document.querySelectorAll(locator.tag||'a,button,[role=button]')].filter(e=>String(e.innerText||e.textContent||'').toLowerCase().includes(String(locator.text).toLowerCase()));}
  }catch{return {ok:false,code:'invalid_target_selector'};}
  if(matches.length!==1)return {ok:false,code:matches.length?'target_ambiguous':'target_not_found'};
  const target=matches[0];if(target.matches(':disabled')||target.getAttribute('aria-disabled')==='true')return {ok:false,code:'target_disabled'};
  target.scrollIntoView({block:'center',inline:'center',behavior:'instant'});
  const tr=target.getBoundingClientRect();if(!tr.width||!tr.height||!target.getClientRects().length)return {ok:false,code:'target_not_visible'};
  const x=Math.max(0,Math.min(innerWidth-1,tr.left+tr.width/2)),y=Math.max(0,Math.min(innerHeight-1,tr.top+tr.height/2)),top=document.elementFromPoint(x,y);
  if(!top||top===target||target.contains(top))return {ok:false,code:'target_unobstructed'};
  const selector='dialog,[role="dialog"],[aria-modal="true"],[class*="modal"],[id*="modal"],[class*="popup"],[id*="popup"],[class*="overlay"],[id*="overlay"],[class*="cookie"],[id*="cookie"],[class*="banner"],[id*="banner"],[class*="age-"]';
  const visible=e=>{if(!(e instanceof Element))return false;const s=getComputedStyle(e),r=e.getBoundingClientRect();return s.visibility!=='hidden'&&s.display!=='none'&&+s.opacity!==0&&r.width>0&&r.height>0};
  const candidates=[],ancestor=top.closest(selector);if(ancestor)candidates.push(ancestor);
  for(const e of document.querySelectorAll(selector))if(!candidates.includes(e)&&visible(e))candidates.push(e);
  let overlay=candidates.find(e=>{if(!visible(e)||e.contains(target))return false;const r=e.getBoundingClientRect();return r.left<=x&&r.right>=x&&r.top<=y&&r.bottom>=y&&(e===top||e.contains(top)||top.contains(e))});
  // A full-screen fixed backdrop may cover the target while its child dialog does not.
  if(!overlay){for(let node=top;node&&node!==document.documentElement;node=node.parentElement){const style=getComputedStyle(node),r=node.getBoundingClientRect();if(style.position==='fixed'&&Number.parseInt(style.zIndex,10)>=10&&r.width>0&&r.height>0&&node.querySelector('dialog,[role="dialog"],[aria-modal="true"]')){overlay=node;break;}}}
  if(!overlay)return {ok:false,code:'unclassified_occlusion',blockerTag:top.tagName.toLowerCase()};
  const body=String(overlay.innerText||overlay.textContent||'').replace(/\s+/g,' ').trim().slice(0,750);
  const hint=[overlay.id,overlay.className?.toString(),body].join(' ').toLowerCase();
  const age=/\b(18 anni|18 years|over 18|at least 18|maggiorenn|age verification|age gate|età|21 or older)\b/i.test(hint);
  const type=age?'age_gate':/cookie|consent|privacy|gdpr|preferenze/i.test(hint)?'cookie_banner':/pubblicit|advert|newsletter|promo|sconto|offerta/i.test(hint)?'promotion_popup':'modal_overlay';
  const safe=/^(?:[×x✕]|chiudi(?: finestra| popup)?|close(?: dialog| popup| window)?|dismiss|not now|non ora|no grazie|no thanks|rifiuta(?: tutti)?|reject(?: all| optional)?|solo necessari|only necessary|continua senza accettare|continue without accepting)$/i;
  const options=[];
  for(const b of overlay.querySelectorAll('button,[role="button"],input[type="button"],a')){
    if(!visible(b)||b.matches(':disabled')||b.getAttribute('aria-disabled')==='true')continue;
    const label=String(b.getAttribute('aria-label')||b.getAttribute('title')||b.innerText||b.textContent||b.value||'').replace(/\s+/g,' ').trim().slice(0,100);
    if(!safe.test(label))continue;
    if(b instanceof HTMLAnchorElement&&b.href&&new URL(b.href).origin!==location.origin)continue;
    const r=b.getBoundingClientRect(),cx=Math.max(0,Math.min(innerWidth-1,r.x+r.width/2)),cy=Math.max(0,Math.min(innerHeight-1,r.y+r.height/2)),hit=document.elementFromPoint(cx,cy);
    if(!hit||!(hit===b||b.contains(hit)))continue;
    options.push({label,point:{x:cx,y:cy,verified:true},tag:b.tagName.toLowerCase()});
  }
  const preference=x=>/^(?:[×x✕]|chiudi|close|dismiss|no grazie|no thanks|not now|non ora)/i.test(x.label)?0:1;
  options.sort((a,b)=>preference(a)-preference(b));
  if(!options.length)return {ok:false,code:age?'age_confirmation_required':'overlay_requires_manual_action',overlayType:type,visual:{blockerTag:top.tagName.toLowerCase(),targetPoint:{x,y}}};
  if(options.length>1&&options[0].label.toLowerCase()===options[1].label.toLowerCase())return {ok:false,code:'overlay_dismiss_ambiguous',overlayType:type};
  const or=overlay.getBoundingClientRect();
  return {ok:true,overlayType:type,action:options[0],visual:{blockerTag:top.tagName.toLowerCase(),targetPoint:{x,y},overlayRect:{x:or.x,y:or.y,width:or.width,height:or.height}}};
}