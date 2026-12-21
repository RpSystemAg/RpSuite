export class ProviderToolLimitError extends Error {}

export function panelMcpTools(tools, config = {}) {
  const constrained = ["openai","azure"].includes(config.provider);
  if (!constrained) return tools;
  if (tools.length > 128) throw new ProviderToolLimitError("Il catalogo MCP supera il limite di 128 strumenti del provider.");
  return tools.map(tool=>({...tool,description:tool.description?.slice(0,1024)}));
}

// Check the keywords emitted by the gateway. The gateway still validates the
// complete schema and authorizes the operation.
export function argumentError(schema, value, path = "$") {
  if (schema === false) return path + ": valore non consentito";
  if (!schema || schema === true) return "";
  const type = value===null ? "null" : Array.isArray(value) ? "array" : typeof value;
  const types = [schema.type].flat();
  if (schema.type && !types.includes(type) && !(types.includes("integer") && Number.isInteger(value))) {
    return path + ": tipo atteso " + types.join(" / ");
  }
  if (schema.enum && !schema.enum.includes(value)) return path + ": valore fuori dall’enumerazione";
  if (schema.anyOf && schema.anyOf.every(branch=>argumentError(branch,value,path))) {
    return path + ": nessuno schema alternativo corrispondente";
  }
  if (type==="object") {
    for (const key of schema.required ?? []) {
      if (!Object.hasOwn(value,key)) return path + "." + key + ": campo obbligatorio";
    }
    for (const [key,item] of Object.entries(value)) {
      const field = Object.hasOwn(schema.properties ?? {},key) ? schema.properties[key] : schema.additionalProperties;
      const error = argumentError(field,item,path+"."+key);
      if (error) return error;
    }
  }
  if (type==="array") {
    if (value.length < schema.minItems || value.length > schema.maxItems) return path+": dimensione non valida";
    for (const [index,item] of value.entries()) {
      const error = argumentError(schema.items,item,path+"["+index+"]");
      if (error) return error;
    }
  }
  if (type==="number" && (value < schema.minimum || value > schema.maximum)) return path+": valore fuori intervallo";
  if (type==="string" && (value.length < schema.minLength || value.length > schema.maxLength ||
      schema.pattern && !new RegExp(schema.pattern).test(value))) return path+": formato non valido";
  return "";
}

export function readOnlyTool(tool, args) {
  const annotations = tool?.annotations ?? {};
  if (annotations.readOnlyHint === true && annotations.destructiveHint !== true) return true;
  if (tool?.originalName==="prstudio_recover") return args.operation==="work_status" && args.read_only===true;
  // Both ingress paths enforce the hard no-write lock on this router.
  return tool?.originalName==="prstudio_command" && args.read_only===true;
}
