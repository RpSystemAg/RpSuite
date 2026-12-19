const safeOps = new Map([
  ["browser.devices", [true, []]],
  ["browser_tabs", [true, ["device_id"]]],
  ["browser_open", [false, ["device_id", "url"]]],
  ["browser_navigate", [false, ["device_id", "tab_id", "url", "expected_final_url"]]],
  ["browser_close", [false, ["device_id", "tab_id"]]],
  ["browser_reload", [false, ["device_id", "tab_id", "ignore_cache"]]],
  ["browser_click", [false, ["device_id", "tab_id", "selector"]]],
  ["browser_fill", [false, ["device_id", "tab_id", "selector", "value"]]],
  ["browser_scroll", [false, ["device_id", "tab_id", "selector", "scroll_top", "scroll_left"]]],
  ["browser_wait", [true, ["device_id", "tab_id", "selector", "mode", "timeout_ms", "expected_text"]]],
  ["browser_dom", [true, ["device_id", "tab_id", "selector", "max_chars", "max_bytes"]]],
  ["browser_accessibility", [true, ["device_id", "tab_id", "selector", "max_items", "max_bytes"]]],
  ["browser_screenshot", [true, ["device_id", "tab_id"]]],
  ["browser_core_web_vitals", [true, ["device_id", "tab_id", "sample_ms"]]],
  ["browser_sitemap_crawl", [true, ["device_id", "url", "page_size", "offset", "expected_fingerprint", "max_sitemaps"]]],
  ["browser.studio.page_health", [true, ["device_id", "tab_id"]]],
  ["browser_computed_styles", [true, ["device_id", "tab_id", "selector", "properties", "view"]]],
  ["media.image.read", [true, ["attachment_id", "variant"]]],
  ["legacy.media-stories.media-manage.list", [true, ["page", "per_page", "search"]]],
  ["legacy.media-stories.media-manage.get", [true, ["id"]]],
  ["legacy.content-seo.content-manage.list", [true, ["page", "per_page", "search", "post_type", "status"]]],
  ["legacy.media-stories.media-manage.update", [false, ["id", "title", "alt", "caption", "description", "expected_modified_gmt"]]],
  ["legacy.content-seo.content-manage.get", [true, ["id"]]],
  ["legacy.content-seo.content-manage.create", [false, ["title", "content", "excerpt", "post_type", "status"]]],
  ["legacy.content-seo.content-manage.update", [false, ["id", "title", "content", "excerpt", "expected_modified_gmt"]]],
  ["legacy.content-seo.content-manage.set-featured-media", [false, ["post_id", "media_id"]]],
  ["legacy.content-seo.content-manage.remove-featured-media", [false, ["post_id"]]],
]);

const isObject = value => Boolean(value && typeof value === "object" && !Array.isArray(value));
const uuid = /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/i;
const style = new Set(["display","visibility","opacity","z-index","pointer-events","position","color","font-size","width","height"]);
const identifiers = new Set(["id","attachment_id","tab_id","post_id","media_id"]);
const ranges = {
  scroll_top:[-100000,100000], scroll_left:[-100000,100000], timeout_ms:[100,20000],
  max_chars:[1,12000], max_bytes:[1024,64000], max_items:[1,150], sample_ms:[0,5000],
  page:[1,50000], per_page:[1,100], page_size:[1,100], offset:[0,50000], max_sitemaps:[1,100],
};
const selectorOperations = new Set(["browser_click","browser_fill","browser_scroll","browser_wait",
  "browser_dom","browser_computed_styles"]);

function allowedValue(field,value) {
  if (identifiers.has(field)) return Number.isSafeInteger(value) && value > 0;
  if (Object.hasOwn(ranges,field)) {
    const [min,max] = ranges[field];
    return Number.isSafeInteger(value) && value>=min && value<=max;
  }
  if (field==="ignore_cache") return typeof value==="boolean";
  if (field==="view") return value==="node";
  if (field==="mode") return ["selector","hidden","text"].includes(value);
  if (field==="expected_fingerprint") return typeof value==="string" && /^[a-f0-9]{64}$/.test(value);
  if (field==="search" || field==="expected_text" || field==="value") {
    return typeof value==="string" && value.length<=1000 && !/[\u0000-\u0008\u000b\u000c\u000e-\u001f]/.test(value);
  }
  if (field==="device_id") return typeof value==="string" && uuid.test(value);
  if (field==="url" || field==="expected_final_url") {
    if (typeof value !== "string" || value.length > 2000) return false;
    try {
      const url = new URL(value);
      return url.protocol==="https:" && !url.username && !url.password && !url.port &&
        !url.search && !url.hash && url.hostname.includes(".") && !/^(?:[\d.]+|\[.*\])$/.test(url.hostname) &&
        !/\.(?:local|internal|localhost|home\.arpa)\.?$/i.test(url.hostname);
    } catch { return false; }
  }
  if (field==="selector") return typeof value==="string" && /^[#.]?[a-zA-Z][\w-]{0,100}$/.test(value);
  if (field==="properties") return Array.isArray(value) && value.length>0 && value.length<=12 &&
    value.every(name=>style.has(name));
  if (field==="status") return ["draft","publish","pending","private","future","any"].includes(value);
  if (field==="post_type") return value==="post" || value==="page";
  if (field==="variant") return value==="original" || value==="preview";
  if (field==="expected_modified_gmt") return typeof value==="string" && /^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})?$/.test(value);
  // Editorial updates accept text. Active markup, shortcodes and generated
  // scripts do not pass through this provider-controlled surface.
  return typeof value==="string" && value.length<=30000 && !/[<>\[\]\u0000]/.test(value);
}

export function panelMcpTools(tools) {
  const commandFields = Array.from(safeOps, ([name, [, fields]]) => name + " (" + fields.join(", ") + ")").join(". ");
  return tools.filter(tool=>["prstudio_command","prstudio_health","prstudio_job","prstudio_recover"].includes(tool.originalName)).map(tool=>{
    if(tool.originalName==="prstudio_recover") return {...tool,description:"Legge lo stato del lavoro WordPress restituito in questa sessione.",
      parameters:{type:"object",properties:{operation:{type:"string",enum:["work_status"]},
        work_id:{type:"string"}},required:["operation","work_id"],additionalProperties:false}};
    if(tool.originalName!=="prstudio_command") return tool;
    return {...tool,description:"Invia un singolo comando esatto dal catalogo autorizzato del pannello. Ogni richiesta richiede l’approvazione dell’utente.",
      parameters:{type:"object",properties:{
        operation:{type:"string",enum:[...safeOps.keys()]},
        args:{type:"object",description:"Campi per operazione. Usa device_id e tab_id restituiti dal gateway. Gli ID WordPress sono interi positivi. Per la sitemap riprendi con offset e fingerprint della pagina precedente. Per leggere il DOM indica un selettore specifico. " + commandFields},
      },required:["operation"],additionalProperties:false}};
  });
}

export function approvedArguments(toolName, input, previousJobs) {
  if (!isObject(input)) return null;
  if(toolName==="prstudio_health") return Object.keys(input).length===0 ? {} : null;
  if(toolName==="prstudio_job") return Object.keys(input).length===1 && previousJobs.has(input.job_id) ? {job_id:input.job_id} : null;
  if(toolName==="prstudio_recover") {
    if (Object.keys(input).length!==2 || input.operation!=="work_status" ||
        typeof input.work_id!=="string" || !input.work_id.startsWith("work_") || !previousJobs.has(input.work_id)) return null;
    return {operation:"work_status",work_id:input.work_id,read_only:true};
  }
  if(toolName!=="prstudio_command" || Object.keys(input).some(field=>!["operation","args","read_only"].includes(field))) return null;
  const entry = safeOps.get(input.operation);
  if(!entry) return null;
  const [readOnly, fields] = entry;
  const args = input.args ?? {};
  if(!isObject(args) || Object.entries(args).some(([field,value])=>!fields.includes(field) || !allowedValue(field,value))) return null;
  if(input.operation.startsWith("browser") && input.operation!=="browser.devices" && !args.device_id) return null;
  if (fields.includes("tab_id") && !args.tab_id) return null;
  if (fields.includes("url") && !args.url) return null;
  if (fields.includes("attachment_id") && !args.attachment_id) return null;
  if (fields.includes("id") && !args.id) return null;
  if (fields.includes("post_id") && !args.post_id) return null;
  if (fields.includes("media_id") && !args.media_id) return null;
  if (selectorOperations.has(input.operation) && !args.selector) return null;
  if (input.operation==="browser_wait" && ((args.mode==="text")!==Boolean(args.expected_text))) return null;
  if (input.operation==="browser_scroll" && args.scroll_top===undefined && args.scroll_left===undefined) return null;
  if (input.operation==="browser_fill" && args.value===undefined) return null;
  if (input.operation==="browser_sitemap_crawl" && args.offset>0 && !args.expected_fingerprint) return null;
  const payload = {operation:input.operation,read_only:readOnly,args:{...args}};
  if (input.operation==="browser_scroll") payload.args.mode="container";
  if (input.operation==="browser_screenshot") Object.assign(payload.args,{format:"png",full_page:false});
  if (input.operation==="browser_core_web_vitals") payload.args.view="runtime";
  if(input.operation==="legacy.content-seo.content-manage.create") {
    if (!args.title || !args.content || args.status!==undefined && args.status!=="draft") return null;
    payload.args.status="draft";
    payload.args.post_type=args.post_type || "post";
  }
  if(input.operation==="legacy.media-stories.media-manage.update" &&
      !["title","alt","caption","description"].some(field=>Object.hasOwn(args,field))) return null;
  if(!readOnly) payload.idempotency_key="panel-"+crypto.randomUUID();
  return payload;
}
