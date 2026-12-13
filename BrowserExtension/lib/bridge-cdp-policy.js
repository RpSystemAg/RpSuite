/**
 * M08: authorization boundary for Native Messaging <-> Playwright extension
 * CDP compatibility transport. This is intentionally distinct from the public
 * raw CDP diagnostic allowlist: typed Playwright actions require tab-scoped
 * Runtime/DOM/Input methods while never granting browser/profile-wide control.
 *
 * The browser bridge must also independently establish owned+attached tab
 * identity and the membership of every child session ID before dispatch.
 */
// Explicit CDP command/field contract. A domain name never implies authority
// to execute every command added by future Chromium versions. Entries are
// conservative, tab-targeted operations used by the Playwright compatibility
// bridge; any unclassified method or top-level parameter fails closed.
// This is NOT a substitute for a live Chrome/Native Host compatibility test.
const CDP_METHOD_PARAMETERS = Object.freeze({
  'Accessibility.enable': [], 'Accessibility.disable': [],
  'Accessibility.getFullAXTree': ['depth','frameId'],
  'Accessibility.getPartialAXTree': ['objectId','nodeId','backendNodeId','fetchRelatives'],
  'Accessibility.queryAXTree': ['nodeId','backendNodeId','objectId','accessibleName','role'],
  'CSS.enable': [], 'CSS.disable': [],
  'CSS.getComputedStyleForNode': ['nodeId'],
  'CSS.getInlineStylesForNode': ['nodeId'],
  'CSS.getMatchedStylesForNode': ['nodeId'],
  'CSS.getStyleSheetText': ['styleSheetId'],
  'CSS.setStyleTexts': ['edits'],
  'CSS.setStyleSheetText': ['styleSheetId','text'],
  'DOM.enable': [], 'DOM.disable': [],
  'DOM.getDocument': ['depth','pierce'],
  'DOM.describeNode': ['nodeId','backendNodeId','objectId','depth','pierce'],
  'DOM.querySelector': ['nodeId','selector'],
  'DOM.querySelectorAll': ['nodeId','selector'],
  'DOM.getOuterHTML': ['nodeId','backendNodeId','objectId'],
  'DOM.setOuterHTML': ['nodeId','outerHTML'],
  'DOM.focus': ['nodeId','backendNodeId','objectId'],
  'DOM.scrollIntoViewIfNeeded': ['nodeId','backendNodeId','objectId','rect'],
  'DOM.resolveNode': ['nodeId','backendNodeId','objectGroup','executionContextId'],
  'DOM.requestNode': ['objectId'],
  'DOM.pushNodesByBackendIdsToFrontend': ['backendNodeIds'],
  'DOM.getBoxModel': ['nodeId','backendNodeId','objectId'],
  'DOM.getContentQuads': ['nodeId','backendNodeId','objectId'],
  'DOM.getNodeForLocation': ['x','y','includeUserAgentShadowDOM','ignorePointerEvents'],
  'DOM.getFrameOwner': ['frameId'],
  'DOM.performSearch': ['query','includeUserAgentShadowDOM'],
  'DOM.getSearchResults': ['searchId','fromIndex','toIndex'],
  'DOM.discardSearchResults': ['searchId'],
  'DOM.removeNode': ['nodeId'],
  'DOMDebugger.getEventListeners': ['objectId','depth','pierce'],
  'DOMSnapshot.captureSnapshot': ['computedStyles','includePaintOrder','includeDOMRects','includeBlendedBackgroundColors','includeTextColorOpacities'],
  'Emulation.setDeviceMetricsOverride': ['width','height','deviceScaleFactor','mobile','scale','screenWidth','screenHeight','positionX','positionY','dontSetVisibleSize','screenOrientation','viewport','displayFeature','devicePosture'],
  'Emulation.clearDeviceMetricsOverride': [],
  'Emulation.setTouchEmulationEnabled': ['enabled','maxTouchPoints'],
  'Emulation.setEmitTouchEventsForMouse': ['enabled','configuration'],
  'Emulation.setGeolocationOverride': ['latitude','longitude','accuracy'],
  'Emulation.clearGeolocationOverride': [],
  'Emulation.setTimezoneOverride': ['timezoneId'],
  'Emulation.setLocaleOverride': ['locale'],
  'Emulation.setUserAgentOverride': ['userAgent','acceptLanguage','platform','userAgentMetadata'],
  'Emulation.setScriptExecutionDisabled': ['value'],
  'Emulation.setFocusEmulationEnabled': ['enabled'],
  'Emulation.setScrollbarsHidden': ['hidden'],
  'Emulation.setDefaultBackgroundColorOverride': ['color'],
  'Emulation.setEmulatedMedia': ['media','features'],
  'Fetch.enable': ['patterns','handleAuthRequests'],
  'Fetch.disable': [],
  'Fetch.continueRequest': ['requestId','url','method','postData','headers','interceptResponse'],
  'Fetch.failRequest': ['requestId','errorReason'],
  'Fetch.fulfillRequest': ['requestId','responseCode','responseHeaders','binaryResponseHeaders','body','responsePhrase'],
  'Fetch.continueWithAuth': ['requestId','authChallengeResponse'],
  'Fetch.continueResponse': ['requestId','responseCode','responsePhrase','responseHeaders','binaryResponseHeaders'],
  'Input.dispatchMouseEvent': ['type','x','y','modifiers','timestamp','button','buttons','clickCount','force','tangentialPressure','tiltX','tiltY','twist','deltaX','deltaY','pointerType'],
  'Input.dispatchKeyEvent': ['type','modifiers','timestamp','text','unmodifiedText','keyIdentifier','code','key','windowsVirtualKeyCode','nativeVirtualKeyCode','autoRepeat','isKeypad','isSystemKey','location','commands'],
  'Input.dispatchTouchEvent': ['type','touchPoints','modifiers','timestamp'],
  'Input.insertText': ['text'],
  'Input.emulateTouchFromMouseEvent': ['type','x','y','button','timestamp','deltaX','deltaY','modifiers','clickCount'],
  'Log.enable': [], 'Log.disable': [], 'Log.clear': [],
  'Network.enable': ['maxTotalBufferSize','maxResourceBufferSize','maxPostDataSize','reportDirectSocketTraffic'],
  'Network.disable': [],
  'Network.getResponseBody': ['requestId'],
  'Network.getRequestPostData': ['requestId'],
  'Network.setCacheDisabled': ['cacheDisabled'],
  'Network.setBypassServiceWorker': ['bypass'],
  'Network.setExtraHTTPHeaders': ['headers'],
  'Network.setBlockedURLs': ['urls'],
  'Network.emulateNetworkConditions': ['offline','latency','downloadThroughput','uploadThroughput','connectionType','packetLoss','packetQueueLength','packetReordering'],
  'Network.setUserAgentOverride': ['userAgent','acceptLanguage','platform','userAgentMetadata'],
  'Overlay.enable': [], 'Overlay.disable': [], 'Overlay.hideHighlight': [],
  'Overlay.highlightNode': ['highlightConfig','nodeId','backendNodeId','objectId','selector'],
  'Page.enable': [], 'Page.disable': [],
  'Page.navigate': ['url','referrer','transitionType','frameId','referrerPolicy'],
  'Page.reload': ['ignoreCache','scriptToEvaluateOnLoad','loaderId'],
  'Page.stopLoading': [],
  'Page.captureScreenshot': ['format','quality','clip','fromSurface','captureBeyondViewport','optimizeForSpeed'],
  'Page.printToPDF': ['landscape','displayHeaderFooter','printBackground','scale','paperWidth','paperHeight','marginTop','marginBottom','marginLeft','marginRight','pageRanges','headerTemplate','footerTemplate','preferCSSPageSize','transferMode','generateTaggedPDF','generateDocumentOutline'],
  'Page.bringToFront': [],
  'Page.getFrameTree': [], 'Page.getResourceTree': [],
  'Page.getResourceContent': ['frameId','url'],
  'Page.addScriptToEvaluateOnNewDocument': ['source','worldName','includeCommandLineAPI','runImmediately'],
  'Page.removeScriptToEvaluateOnNewDocument': ['identifier'],
  'Page.createIsolatedWorld': ['frameId','worldName','grantUniveralAccess'],
  'Page.setLifecycleEventsEnabled': ['enabled'],
  'Page.setInterceptFileChooserDialog': ['enabled'],
  'Page.handleJavaScriptDialog': ['accept','promptText'],
  'Page.setDocumentContent': ['frameId','html'],
  'Performance.enable': ['timeDomain'], 'Performance.disable': [], 'Performance.getMetrics': [],
  'Runtime.enable': [], 'Runtime.disable': [],
  'Runtime.evaluate': ['expression','objectGroup','includeCommandLineAPI','silent','contextId','returnByValue','generatePreview','userGesture','awaitPromise','throwOnSideEffect','timeout','disableBreaks','replMode','allowUnsafeEvalBlockedByCSP','uniqueContextId','serializationOptions'],
  'Runtime.callFunctionOn': ['functionDeclaration','objectId','arguments','silent','returnByValue','generatePreview','userGesture','awaitPromise','executionContextId','objectGroup','throwOnSideEffect','uniqueContextId','serializationOptions'],
  'Runtime.getProperties': ['objectId','ownProperties','accessorPropertiesOnly','generatePreview','nonIndexedPropertiesOnly'],
  'Runtime.releaseObject': ['objectId'], 'Runtime.releaseObjectGroup': ['objectGroup'],
  'Runtime.compileScript': ['expression','sourceURL','persistScript','executionContextId'],
  'Runtime.runScript': ['scriptId','executionContextId','objectGroup','silent','includeCommandLineAPI','returnByValue','generatePreview','awaitPromise'],
  'Runtime.awaitPromise': ['promiseObjectId','returnByValue','generatePreview'],
  'Runtime.addBinding': ['name','executionContextId','executionContextName'],
  'Runtime.removeBinding': ['name'],
  'Runtime.discardConsoleEntries': [],
});


// Explicit recursive schemas for structured CDP values. All other object/array
// parameters are denied, even when their top-level name is otherwise allowed.
// This prevents Chromium schema growth from silently expanding bridge authority.
const CDP_COLOUR = {r:'byte',g:'byte',b:'byte',a:'unit'};
const CDP_VIEWPORT = {x:'number',y:'number',width:'positive',height:'positive',scale:'positive'};
const CDP_HEADER = {name:'string',value:'string'};
const CDP_UA_BRAND = {brand:'string',version:'string'};
const CDP_UA_META = {
  brands:[CDP_UA_BRAND],fullVersionList:[CDP_UA_BRAND],fullVersion:'string',
  platform:'string',platformVersion:'string',architecture:'string',model:'string',
  mobile:'boolean',bitness:'string',wow64:'boolean',formFactors:['string']
};
const CDP_SERIALIZATION = {serialization:'serialization',maxDepth:'integer'};
const CDP_STRUCTURED_FIELDS = Object.freeze({
  'CSS.setStyleTexts':{edits:[{styleSheetId:'string',range:{
    startLine:'integer',startColumn:'integer',endLine:'integer',endColumn:'integer'
  },text:'string'}]},
  'DOM.scrollIntoViewIfNeeded':{rect:{x:'number',y:'number',width:'positive',height:'positive'}},
  'DOM.pushNodesByBackendIdsToFrontend':{backendNodeIds:['integer']},
  'DOMSnapshot.captureSnapshot':{computedStyles:['string']},
  'Emulation.setDeviceMetricsOverride':{
    screenOrientation:{type:'string',angle:'integer'},
    viewport:CDP_VIEWPORT,
    displayFeature:{orientation:'string',offset:'integer',maskLength:'integer'},
    devicePosture:{type:'string'}
  },
  'Emulation.setUserAgentOverride':{userAgentMetadata:CDP_UA_META},
  'Emulation.setEmulatedMedia':{features:[{name:'string',value:'string'}]},
  'Emulation.setDefaultBackgroundColorOverride':{color:CDP_COLOUR},
  'Fetch.enable':{patterns:[{urlPattern:'string',resourceType:'string',requestStage:'requestStage'}]},
  'Fetch.continueRequest':{headers:[CDP_HEADER]},
  'Fetch.fulfillRequest':{responseHeaders:[CDP_HEADER]},
  'Fetch.continueResponse':{responseHeaders:[CDP_HEADER]},
  'Fetch.continueWithAuth':{authChallengeResponse:{
    response:'authResponse',username:'string',password:'string'
  }},
  'Input.dispatchTouchEvent':{touchPoints:[{
    x:'number',y:'number',radiusX:'number',radiusY:'number',
    rotationAngle:'number',force:'number',id:'integer'
  }]},
  'Input.dispatchKeyEvent':{commands:['string']},
  'Network.setExtraHTTPHeaders':{headers:'httpHeaders'},
  'Network.setBlockedURLs':{urls:['string']},
  'Network.setUserAgentOverride':{userAgentMetadata:CDP_UA_META},
  'Overlay.highlightNode':{highlightConfig:{
    showInfo:'boolean',showStyles:'boolean',showRulers:'boolean',
    showAccessibilityInfo:'boolean',showExtensionLines:'boolean',
    contentColor:CDP_COLOUR,paddingColor:CDP_COLOUR,borderColor:CDP_COLOUR,
    marginColor:CDP_COLOUR,eventTargetColor:CDP_COLOUR,
    shapeColor:CDP_COLOUR,shapeMarginColor:CDP_COLOUR,
    selectorList:['string']
  }},
  'Page.captureScreenshot':{clip:CDP_VIEWPORT},
  'Runtime.evaluate':{serializationOptions:CDP_SERIALIZATION},
  'Runtime.callFunctionOn':{
    arguments:[{value:'json',unserializableValue:'string',objectId:'string'}],
    serializationOptions:CDP_SERIALIZATION
  }
});
function cdpPlainObject(v) {
  return v !== null && typeof v === 'object' && !Array.isArray(v)
    && (Object.getPrototypeOf(v) === Object.prototype || Object.getPrototypeOf(v) === null);
}
function cdpSafeJson(v,depth=0) {
  if(depth > 16) return false;
  if(v === null || typeof v === 'string' || typeof v === 'boolean') return true;
  if(typeof v === 'number') return Number.isFinite(v);
  if(Array.isArray(v)) return v.length <= 4096 && v.every(x=>cdpSafeJson(x,depth+1));
  return cdpPlainObject(v) && Object.keys(v).length <= 1024 &&
    Object.keys(v).every(k=>!['__proto__','prototype','constructor'].includes(k)
      && cdpSafeJson(v[k],depth+1));
}
function cdpPlaywrightValue(v,depth=0) {
  if(depth>32) return false;
  if(v===null || typeof v==='string' || typeof v==='boolean') return true;
  if(typeof v==='number') return Number.isFinite(v);
  if(!cdpPlainObject(v)) return false;
  const keys=Object.keys(v);
  if(keys.length===2 && Number.isSafeInteger(v.id) && v.id>0) {
    if(Object.hasOwn(v,'a') && Array.isArray(v.a) && v.a.length<=4096)
      return v.a.every(x=>cdpPlaywrightValue(x,depth+1));
    if(Object.hasOwn(v,'o') && Array.isArray(v.o) && v.o.length<=1024)
      return v.o.every(x=>cdpPlainObject(x) && Object.keys(x).length===2
        && Object.hasOwn(x,'k') && Object.hasOwn(x,'v')
        && typeof x.k==='string' && !['__proto__','prototype','constructor'].includes(x.k)
        && cdpPlaywrightValue(x.v,depth+1));
    return false;
  }
  if(keys.length!==1) return false;
  if(Object.hasOwn(v,'v')) return ['undefined','null','NaN','Infinity','-Infinity','-0'].includes(v.v);
  if(Object.hasOwn(v,'ref')) return Number.isSafeInteger(v.ref) && v.ref>0;
  if(Object.hasOwn(v,'h')) return Number.isSafeInteger(v.h) && v.h>=0;
  return false;
}
function cdpMatches(v,s,depth=0) {
  if(depth > 16) return false;
  if(typeof s === 'string') {
    switch(s) {
      case 'json': return cdpSafeJson(v,depth) ||
        (cdpPlainObject(v) && (Object.hasOwn(v,'a') || Object.hasOwn(v,'o'))
          && cdpPlaywrightValue(v));
      case 'string': return typeof v === 'string';
      case 'boolean': return typeof v === 'boolean';
      case 'number': return typeof v === 'number' && Number.isFinite(v);
      case 'positive': return typeof v === 'number' && Number.isFinite(v) && v > 0;
      case 'integer': return Number.isSafeInteger(v) && v >= 0;
      case 'byte': return Number.isSafeInteger(v) && v >= 0 && v <= 255;
      case 'unit': return typeof v === 'number' && Number.isFinite(v) && v >= 0 && v <= 1;
      case 'requestStage': return v === 'Request' || v === 'Response';
      case 'authResponse': return ['Default','CancelAuth','ProvideCredentials'].includes(v);
      case 'serialization': return ['deep','json','idOnly'].includes(v);
      case 'httpHeaders': return cdpPlainObject(v) && Object.entries(v).every(([k,val])=>
        /^[!#$%&'*+.^_\x60|~0-9A-Za-z-]+$/.test(k) &&
        typeof val === 'string' && !/[\r\n]/.test(val));
      default: return false;
    }
  }
  if(Array.isArray(s)) return Array.isArray(v) && s.length === 1 &&
    v.length <= 4096 && v.every(x=>cdpMatches(x,s[0],depth+1));
  return cdpPlainObject(v) && Object.keys(v).every(k=>
    Object.hasOwn(s,k) && cdpMatches(v[k],s[k],depth+1));
}

// R14: Every admitted scalar field is explicitly typed. Method-specific
// enums/ranges prevent an allowed *field name* from implying permission for
// arbitrary values. Unknown scalar and nested fields fail closed.
const CDP_SCALAR_KIND_GROUPS = Object.freeze({
  boolean: 'accept accessorPropertiesOnly allowUnsafeEvalBlockedByCSP autoRepeat awaitPromise bypass cacheDisabled captureBeyondViewport disableBreaks displayHeaderFooter dontSetVisibleSize enabled fetchRelatives fromSurface generateDocumentOutline generatePreview generateTaggedPDF grantUniveralAccess handleAuthRequests hidden ignoreCache ignorePointerEvents includeBlendedBackgroundColors includeCommandLineAPI includeDOMRects includePaintOrder includeTextColorOpacities includeUserAgentShadowDOM interceptResponse isKeypad isSystemKey landscape mobile nonIndexedPropertiesOnly offline optimizeForSpeed ownProperties packetReordering persistScript pierce preferCSSPageSize printBackground replMode reportDirectSocketTraffic returnByValue runImmediately silent throwOnSideEffect userGesture value',
  string: 'acceptLanguage accessibleName binaryResponseHeaders body code executionContextName expression footerTemplate frameId functionDeclaration headerTemplate html identifier key keyIdentifier loaderId locale media method name objectGroup objectId outerHTML pageRanges platform postData promiseObjectId promptText query referrer requestId responsePhrase role scriptId scriptToEvaluateOnLoad searchId selector source sourceURL styleSheetId text timezoneId uniqueContextId unmodifiedText url userAgent worldName',
  uint: 'backendNodeId buttons clickCount contextId executionContextId fromIndex location maxPostDataSize maxResourceBufferSize maxTotalBufferSize maxTouchPoints modifiers nativeVirtualKeyCode nodeId screenHeight screenWidth toIndex windowsVirtualKeyCode',
  int: 'depth positionX positionY',
  dimension: 'height width',
  number: 'deltaX deltaY deviceScaleFactor downloadThroughput latency packetQueueLength timestamp uploadThroughput x y',
  positive: 'paperHeight paperWidth',
  nonnegative: 'accuracy marginTop marginLeft marginBottom marginRight timeout',
  latitude: 'latitude',
  longitude: 'longitude',
  fraction: 'force',
  pressure: 'tangentialPressure',
  tilt: 'tiltX tiltY',
  twist: 'twist',
  percent: 'packetLoss',
  scale: 'scale',
  httpCode: 'responseCode',
  quality: 'quality',
  format: 'format',
  inputType: 'type',
  button: 'button',
  pointerType: 'pointerType',
  referrerPolicy: 'referrerPolicy',
  transitionType: 'transitionType',
  transferMode: 'transferMode',
  errorReason: 'errorReason',
  configuration: 'configuration',
  connectionType: 'connectionType',
  timeDomain: 'timeDomain'
});
const CDP_SCALAR_FIELDS = (() => {
  const out = Object.create(null);
  for (const [kind,fields] of Object.entries(CDP_SCALAR_KIND_GROUPS)) {
    for (const key of fields.trim().split(/\s+/)) {
      if (Object.hasOwn(out,key)) throw new Error('bridge_cdp_scalar_duplicate_schema:'+key);
      out[key] = kind;
    }
  }
  for (const [method,fields] of Object.entries(CDP_METHOD_PARAMETERS)) {
    const structured=CDP_STRUCTURED_FIELDS[method] || {};
    for (const key of fields) {
      if (!Object.hasOwn(structured,key) && !Object.hasOwn(out,key))
        throw new Error('bridge_cdp_scalar_schema_missing:'+method+':'+key);
    }
  }
  return Object.freeze(out);
})();
const CDP_ENUMS = Object.freeze({
  format:['png','jpeg','webp'],
  button:['none','left','middle','right','back','forward'],
  pointerType:['mouse','pen'],
  referrerPolicy:['noReferrer','noReferrerWhenDowngrade','origin',
    'originWhenCrossOrigin','sameOrigin','strictOrigin',
    'strictOriginWhenCrossOrigin','unsafeUrl'],
  transitionType:['link','typed','address_bar','auto_bookmark','auto_subframe',
    'manual_subframe','generated','auto_toplevel','form_submit','reload',
    'keyword','keyword_generated','other'],
  transferMode:['ReturnAsBase64','ReturnAsStream'],
  configuration:['mobile','desktop'],
  connectionType:['none','cellular2g','cellular3g','cellular4g',
    'bluetooth','ethernet','wifi','wimax','other'],
  timeDomain:['timeTicks','threadTicks'],
  errorReason:['Failed','Aborted','TimedOut','AccessDenied','ConnectionClosed',
    'ConnectionReset','ConnectionRefused','ConnectionAborted','ConnectionFailed',
    'NameNotResolved','InternetDisconnected','AddressUnreachable','BlockedByClient',
    'BlockedByResponse','BlockedByCSP','CorsIssue']
});
const CDP_INPUT_EVENTS = Object.freeze({
  'Input.dispatchMouseEvent':['mousePressed','mouseReleased','mouseMoved','mouseWheel'],
  'Input.dispatchKeyEvent':['keyDown','keyUp','rawKeyDown','char'],
  'Input.dispatchTouchEvent':['touchStart','touchEnd','touchMove','touchCancel'],
  'Input.emulateTouchFromMouseEvent':['mousePressed','mouseReleased','mouseMoved','mouseWheel']
});
function cdpScalarValid(name,key,v) {
  const kind=CDP_SCALAR_FIELDS[key];
  if (!kind || v===null || typeof v==='object' || typeof v==='undefined') return false;
  if (kind==='boolean') return typeof v==='boolean';
  if (kind==='string') return typeof v==='string';
  if (kind==='inputType') return typeof v==='string' &&
    Array.isArray(CDP_INPUT_EVENTS[name]) && CDP_INPUT_EVENTS[name].includes(v);
  if (Object.hasOwn(CDP_ENUMS,kind))
    return typeof v==='string' && CDP_ENUMS[kind].includes(v);
  if (kind==='format') return typeof v==='string' && CDP_ENUMS.format.includes(v);
  if (typeof v!=='number' || !Number.isFinite(v)) return false;
  switch(kind) {
    case 'uint': return Number.isSafeInteger(v) && v>=0;
    case 'int': return Number.isSafeInteger(v) && (key==='depth' ? v>=-1 : true);
    case 'dimension': return Number.isSafeInteger(v) && v>=0;
    case 'number': return true;
    case 'positive': return v>0;
    case 'nonnegative': return v>=0;
    case 'latitude': return v>=-90 && v<=90;
    case 'longitude': return v>=-180 && v<=180;
    case 'fraction': return v>=0 && v<=1;
    case 'pressure': return v>=-1 && v<=1;
    case 'tilt': return v>=-90 && v<=90;
    case 'twist': return Number.isSafeInteger(v) && v>=0 && v<=359;
    case 'percent': return v>=0 && v<=100;
    case 'scale': return v>0 && (name!=='Page.printToPDF' || (v>=0.1 && v<=2));
    case 'httpCode': return Number.isSafeInteger(v) && v>=100 && v<=599;
    case 'quality': return Number.isSafeInteger(v) && v>=0 && v<=100;
    default: return false;
  }
}

function cdpStructuredParamsValid(name,params) {
  const schemas = CDP_STRUCTURED_FIELDS[name] || {};
  try {
    return Object.entries(params).every(([key,value]) =>
      Object.hasOwn(schemas,key)
        ? cdpMatches(value,schemas[key])
        : cdpScalarValid(name,key,value));
  } catch {
    return false;
  }
}
const BLOCKED_METHODS = new Set([
  // These actions escape ordinary page automation or can deliberately
  // destroy availability/security boundaries even on an owned tab.
  'Page.crash','Page.setWebLifecycleState','Page.setBypassCSP',
  'Runtime.terminateExecution',
  'DOM.setFileInputFiles',
  'Page.setDownloadBehavior','Page.getNavigationHistory','Page.navigateToHistoryEntry',
  'Network.setCookie','Network.setCookies',
  'Network.getCookies','Network.getAllCookies',
  'Network.deleteCookies','Network.clearBrowserCookies',
  'Network.clearBrowserCache',
  'Network.setCookies',
]);
const CHILD_TARGET_TYPES = new Set(['iframe','worker','service_worker','shared_worker']);

function deny(code) { return { ok: false, code }; }

function webUrlAllowed(url) {
  if (url === 'about:blank') return true;
  if (typeof url !== 'string' || url.length > 8192) return false;
  try {
    const parsed = new URL(url);
    return (parsed.protocol === 'http:' || parsed.protocol === 'https:')
       && !parsed.username && !parsed.password;
  } catch { return false; }
}

// Both native Playwright tab creation and bridge claiming must validate before
// Chrome creates a tab. A failed 'own()' after creation is already a side effect.
export function authorizeBridgeTabCreation(options = {}) {
  if (!options || typeof options !== 'object' || Array.isArray(options))
    return deny('bridge_tab_create_params_invalid');
  const allowed = new Set(['url', 'active', 'windowId', 'index', 'pinned']);
  if (Object.keys(options).some(key => !allowed.has(key)))
    return deny('bridge_tab_create_option_forbidden');
  if (options.active !== undefined && typeof options.active !== 'boolean')
    return deny('bridge_tab_create_active_invalid');
  if (options.pinned !== undefined && typeof options.pinned !== 'boolean')
    return deny('bridge_tab_create_pinned_invalid');
  if (options.windowId !== undefined
      && (!Number.isSafeInteger(options.windowId) || options.windowId <= 0))
    return deny('bridge_tab_create_window_invalid');
  if (options.index !== undefined
      && (!Number.isSafeInteger(options.index) || options.index < 0))
    return deny('bridge_tab_create_index_invalid');
  return webUrlAllowed(options.url === undefined ? 'about:blank' : options.url)
    ? {ok:true} : deny('bridge_tab_create_url_forbidden');
}

export function authorizeBridgeCdpCommand(method, params = {}, context = {}) {
  if (context.ownedTab !== true) return deny('bridge_cdp_tab_not_owned');
  if (context.attachedTab !== true) return deny('bridge_cdp_tab_not_attached');
  const name = String(method || '');
  if (!/^[A-Za-z][A-Za-z0-9_]*\.[A-Za-z][A-Za-z0-9_]*$/.test(name)) return deny('bridge_cdp_method_invalid');
  if (params === null || typeof params !== 'object' || Array.isArray(params))
    return deny('bridge_cdp_params_object_required');
  let raw;
  try { raw = JSON.stringify(params); } catch { return deny('bridge_cdp_params_not_serializable'); }
  if (typeof raw !== 'string' || raw.length > 512_000) return deny('bridge_cdp_params_too_large');

  const sid = String(context.sessionId || '');
  if (sid && (!Array.isArray(context.knownChildSessionIds) || !context.knownChildSessionIds.includes(sid)))
    return deny('bridge_cdp_session_not_owned');
  if (name === 'Browser.getVersion') {
    return Object.keys(params).length === 0
      ? {ok:true,scope:'read_only_browser_version'}
      : deny('bridge_cdp_browser_version_params_forbidden');
  }
  if (name === 'Target.setAutoAttach') {
    const allowedKeys = new Set(['autoAttach','flatten','waitForDebuggerOnStart','filter']);
    if (Object.keys(params).some(key => !allowedKeys.has(key))
        || typeof params.autoAttach !== 'boolean'
        || params.flatten !== true
        || (params.waitForDebuggerOnStart !== undefined
            && params.waitForDebuggerOnStart !== false))
      return deny('bridge_cdp_unsafe_autoattach');
    if (params.filter !== undefined) {
      if (!Array.isArray(params.filter) || params.filter.length > 8)
        return deny('bridge_cdp_autoattach_filter_invalid');
      const seen = new Set();
      for (const f of params.filter) {
        if (!f || typeof f !== 'object' || Array.isArray(f)
            || Object.keys(f).some(key => key !== 'type' && key !== 'exclude')
            || !CHILD_TARGET_TYPES.has(f.type)
            || (f.exclude !== undefined && f.exclude !== false)
            || seen.has(f.type))
          return deny('bridge_cdp_autoattach_filter_invalid');
        seen.add(f.type);
      }
    }
    if (params.autoAttach === false)
      return {ok:true,scope:'bound_child_autoattach_disable'};
    if (!Array.isArray(params.filter) || params.filter.length === 0)
      return deny('bridge_cdp_autoattach_filter_invalid');
    return {ok:true,scope:'bound_child_autoattach'};
  }
  // The Local Playwright relay must query target identity immediately after
  // debugger.attach. Only the already-owned root tab can be queried; arbitrary
  // targetId parameters could escape to another browser target.
  if (name === 'Target.getTargetInfo') {
    if (sid) return deny('bridge_cdp_target_info_root_only');
    return Object.keys(params).length === 0
      ? {ok:true,scope:'owned_tab_target_info'}
      : deny('bridge_cdp_target_info_params_forbidden');
  }
  if (BLOCKED_METHODS.has(name) || (name.startsWith('Network.') && /cookie/i.test(name)))
    return deny('bridge_cdp_global_profile_operation_forbidden');
  // Never permit arbitrary future CDP methods because their domain seems
  // tab-related. Unknown top-level fields are also rejected before dispatch.
  if (!Object.hasOwn(CDP_METHOD_PARAMETERS, name))
    return deny('bridge_cdp_method_unclassified');
  const allowedKeys = new Set(CDP_METHOD_PARAMETERS[name]);
  if (Object.keys(params).some(key => !allowedKeys.has(key)))
    return deny('bridge_cdp_parameter_unclassified');
  if (!cdpStructuredParamsValid(name,params))
    return deny('bridge_cdp_nested_parameter_invalid');
  if (name === 'Page.createIsolatedWorld') {
    if (typeof params.frameId !== 'string' || !params.frameId.length
        || (params.worldName !== undefined && typeof params.worldName !== 'string')
        || (params.grantUniveralAccess !== undefined && typeof params.grantUniveralAccess !== 'boolean'))
      return deny('bridge_cdp_isolated_world_params_invalid');
    // Playwright requires universal access for its utility world. It is
    // permitted for tabs created by this bridge, never for pre-existing tabs
    // whose Chrome native consent only covers the top-level origin.
    if (context.manualExistingTab === true && params.grantUniveralAccess === true)
      return deny('bridge_cdp_adopted_tab_universal_access_forbidden');
  }
  if (name === 'Runtime.evaluate') {
    for (const key of ['includeCommandLineAPI','silent','returnByValue','generatePreview',
                       'userGesture','awaitPromise','throwOnSideEffect','disableBreaks',
                       'replMode','allowUnsafeEvalBlockedByCSP']) {
      if (params[key] !== undefined && typeof params[key] !== 'boolean')
        return deny('bridge_cdp_runtime_evaluate_flag_type_invalid');
    }
    if ((params.contextId !== undefined &&
        (!Number.isSafeInteger(params.contextId) || params.contextId <= 0))
        || (params.uniqueContextId !== undefined &&
        (typeof params.uniqueContextId !== 'string' || !params.uniqueContextId.length))
        || (params.contextId !== undefined && params.uniqueContextId !== undefined))
      return deny('bridge_cdp_runtime_evaluate_context_invalid');
  }
  if (name === 'Page.navigate') {
    if (!webUrlAllowed(params.url))
      return deny('bridge_cdp_navigation_url_forbidden');
    // A manually adopted tab grants authority over its current top-level
    // origin, not over arbitrary child frame IDs or caller-forged referrers.
    if (context.manualExistingTab === true
        && (Object.keys(params).length !== 1 || !Object.hasOwn(params,'url')))
      return deny('bridge_cdp_manual_navigation_params_forbidden');
  }
  return { ok:true, scope:'owned_tab' };
}

export function bridgeChildSessionEvent(method, params = {}) {
  if (method==='Target.attachedToTarget' && params.sessionId) {
    const type=String(params.targetInfo?.type || '');
    if (CHILD_TARGET_TYPES.has(type)) return {add:String(params.sessionId)};
    return {ignore:true};
  }
  if (method==='Target.detachedFromTarget' && params.sessionId) return {remove:String(params.sessionId)};
  return null;
}