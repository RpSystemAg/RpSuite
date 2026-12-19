const safeOps = new Map([
  ["browser.devices", [true, []]],
  ["browser_tabs", [true, ["device_id"]]],
  ["browser_open", [false, ["device_id", "url"]]],
  ["browser_navigate", [false, ["device_id", "tab_id", "url", "expected_final_url"]]],
  ["browser_close", [false, ["device_id", "tab_id"]]],
  ["browser.studio.page_health", [true, ["device_id", "tab_id"]]],
  ["browser_computed_styles", [true, ["device_id", "tab_id", "selector", "properties"]]],
  ["media.image.read", [true, ["attachment_id", "variant"]]],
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

function allowedValue(field,value) {
  if (identifiers.has(field)) return Number.isSafeInteger(value) && value > 0;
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
  if (field==="status") return value==="draft";
  if (field==="post_type") return value==="post" || value==="page";
  if (field==="variant") return value==="original" || value==="preview";
  if (field==="expected_modified_gmt") return typeof value==="string" && /^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}Z?$/.test(value);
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
        args:{type:"object",description:"Campi per operazione. Usa device_id e tab_id restituiti dal gateway. Gli ID WordPress sono interi positivi. " + commandFields},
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
  const payload = {operation:input.operation,read_only:readOnly,args:{...args}};
  if(input.operation==="legacy.content-seo.content-manage.create") {
    if (!args.title || !args.content) return null;
    payload.args.status="draft";
    payload.args.post_type=args.post_type || "post";
  }
  if(!readOnly) payload.idempotency_key="panel-"+crypto.randomUUID();
  return payload;
}
