import { readFileSync, writeFileSync } from "node:fs";

// Only a reviewed route exported by Laravel can become an executable tool.
const [specPath, routesPath, outputPath] = process.argv.slice(2);
if (!outputPath) throw new Error("Expected OpenAPI, reviewed Laravel routes and output path");
const read = (file) => JSON.parse(readFileSync(file, "utf8").replace(/^\uFEFF/, ""));
const spec = read(specPath);
const routes = read(routesPath);
const bearer = spec.components?.securitySchemes?.bearerAuth;
if (bearer?.type !== "http" || bearer.scheme !== "bearer") throw new Error("Native bearerAuth must declare an HTTP bearer scheme");
const jsonKeywords = new Set(["type", "format", "enum", "const", "minimum", "maximum", "multipleOf",
  "minLength", "maxLength", "minItems", "maxItems", "minProperties", "maxProperties", "pattern", "uniqueItems"]);
const workflowGroup = "TicketWorkflowRequirementGroup";
const workflowGroupRef = "#/components/schemas/" + workflowGroup;
function dereference(value) {
  if (!value?.$ref) return value;
  if (!value.$ref.startsWith("#/components/")) throw new Error("External OpenAPI reference");
  return value.$ref.slice(2).split("/").reduce((part, name) => part[name.replaceAll("~1", "/").replaceAll("~0", "~")], spec);
}
function input(value, depth = 0, reviewedValues = new Set(), workflowTree = false) {
  if (typeof value === "boolean") return value;
  if (depth > 48) throw new Error("Recursive input needs an explicit contract");
  if (value?.$ref) {
    if (reviewedValues.has(value.$ref)) return nativeJsonValue(value.$ref);
    if (workflowTree && value.$ref === workflowGroupRef) return { $ref: "#/$defs/" + workflowGroup };
    return input(dereference(value), depth + 1, reviewedValues, workflowTree);
  }
  if (!value || typeof value !== "object") throw new Error("Missing OpenAPI schema");
  const out = Object.fromEntries(Object.entries(value).filter(([key]) => jsonKeywords.has(key)));
  if (value.properties || value.type === "object") {
    out.type = "object";
    out.properties = Object.fromEntries(Object.entries(value.properties ?? {}).filter(([, schema]) => !dereference(schema).readOnly)
      .map(([name, schema]) => [name, input(schema, depth + 1, reviewedValues, workflowTree)]));
    out.required = (value.required ?? []).filter((name) => Object.hasOwn(out.properties, name));
    out.additionalProperties = "additionalProperties" in value ? input(value.additionalProperties, depth + 1, reviewedValues, workflowTree) : false;
  }
  if (value.items) out.items = input(value.items, depth + 1, reviewedValues, workflowTree);
  for (const k of ["anyOf", "oneOf", "allOf"]) if (value[k]) out[k] = value[k].map((v) => input(v, depth + 1, reviewedValues, workflowTree));
  for (const k of ["exclusiveMinimum", "exclusiveMaximum"]) {
    if (typeof value[k] === "number") out[k] = value[k];
    if (value[k] === true) {
      const inclusive = k === "exclusiveMinimum" ? "minimum" : "maximum";
      out[k] = out[inclusive];
      delete out[inclusive];
    }
  }
  if (value.nullable && out.type) {
    out.type = [...new Set([...[out.type].flat(), "null"])];
    if (out.enum && !out.enum.includes(null)) out.enum.push(null);
  }
  return out;
}
function nativeJsonValue(ref) {
  const value = dereference({ $ref: ref });
  const variants = value?.anyOf ?? [];
  const types = variants.map((part) => part.type).sort();
  if (ref !== "#/components/schemas/RuleJsonValue" || value.nullable !== true
      || types.join(",") !== "array,boolean,integer,number,object,string"
      || variants.find((part) => part.type === "array").items?.$ref !== ref
      || variants.find((part) => part.type === "object").additionalProperties?.$ref !== ref) {
    throw new Error("Reviewed native JSON value changed: " + ref);
  }
  // The native parser and SDK receive JSON only. The executor caps JSON body depth
  // at 64, and the domain checks the meaning of nested workflow policy values.
  return { type: ["null", "boolean", "number", "string", "array", "object"], items: true, additionalProperties: true };
}
function object() { return { type: "object", properties: {}, required: [], additionalProperties: false }; }
// Persist only published result fields. An explicitly typed dictionary can carry native lookup keys.
function responseShape(raw, depth = 0, workflowTree = false) {
  if (depth > 48) throw new Error("Recursive result needs an explicit projection");
  if (raw === true) return true;
  if (!raw) return { fields: {} };
  if (workflowTree && raw?.$ref === workflowGroupRef) return true;
  if (raw.$ref === "#/components/schemas/RuleJsonValue") {
    nativeJsonValue(raw.$ref);
    return true;
  }
  const v = dereference(raw) ?? {};
  if (v.anyOf || v.oneOf) {
    return { variants: (v.anyOf ?? v.oneOf).map(part => responseShape(part, depth + 1, workflowTree)) };
  }
  if (v.allOf) {
    const shapes = v.allOf.map((part) => responseShape(part, depth + 1, workflowTree));
    return { fields: Object.assign({}, ...shapes.map((s) => s.fields ?? {})) };
  }
  if (v.type === "array" || v.items) return { list: responseShape(v.items, depth + 1, workflowTree) };
  if (v.type === "object" || v.properties || v.additionalProperties) {
    const fields = Object.fromEntries(Object.entries(v.properties ?? {}).filter(([, field]) => !dereference(field)?.writeOnly)
      .map(([key, field]) => [key, responseShape(field, depth + 1, workflowTree)]));
    const shape = { fields };
    if (v.additionalProperties) shape.values = v.additionalProperties === true ? true : responseShape(v.additionalProperties, depth + 1, workflowTree);
    return shape;
  }
  return { scalar: true };
}
const compiled = {};
const readOnlyPosts = new Map([
  ["/api/v1/storage/automation-policy/preview", ["api.v1.storage.policy.preview", "App\\Modules\\Storage\\Controllers\\Api\\V1\\StorageWorkflowController@read"]],
  ["/api/v1/workday-settings/retention-preview", ["api.v1.workdays.retention-preview", "App\\Modules\\Workday\\Controllers\\Admin\\RetentionController@preview"]],
]);
for (const route of routes) {
  const readOnlyPost = route.readOnly === true && route.method === "POST"
    && readOnlyPosts.get(route.path)?.every((value, index) => value === [route.routeName, route.action][index]);
  if (route.readOnly !== undefined && !readOnlyPost) throw new Error("Unreviewed read-only transport for " + route.path);
  const item = spec.paths[route.path];
  let op = item?.[route.method.toLowerCase()];
  if (!op && route.schemaMethod) {
    const sibling = routes.find((r) => r.path === route.path && r.method === route.schemaMethod);
    if (route.method !== "PUT" || route.schemaMethod !== "PATCH" || !sibling ||
        ["routeName", "action", "permission", "nativeAbilities", "pathEnums", "queryEnums", "principalKinds"].some((key) =>
          JSON.stringify(sibling[key]) !== JSON.stringify(route[key]))) throw new Error("Unverified native alias for " + route.path);
    op = item?.[route.schemaMethod.toLowerCase()];
  }
  if (!op?.operationId) throw new Error("Missing native OpenAPI contract for " + route.path);
  const { contractSupplement, recursiveValueSchemas = [], requiredHeaders = [], workflowRequirementTree = false, ...fixed } = route;
  const reviewedValues = new Set(recursiveValueSchemas);
  if (reviewedValues.size !== recursiveValueSchemas.length) throw new Error("Duplicate recursive value schema for " + route.path);
  for (const ref of reviewedValues) nativeJsonValue(ref);
  if (workflowRequirementTree && (!/^api\.v1\.ticket-workflows\.(index|show|store|update|publish)$/.test(route.routeName)
      || dereference({ $ref: workflowGroupRef }).properties?.groups?.items?.$ref !== workflowGroupRef)) {
    throw new Error("Unreviewed recursive workflow contract for " + route.path);
  }
  if (contractSupplement) {
    const existing = new Map((op.parameters ?? []).map((p) => [p.in + "/" + p.name, p]));
    for (const p of contractSupplement.parameters ?? []) {
      const id = p.in + "/" + p.name;
      if (existing.has(id)) throw new Error("Supplement duplicates published parameter " + id);
      existing.set(id, p);
    }
    if (contractSupplement.requestBody && op.requestBody) throw new Error("Supplement duplicates published body for " + route.path);
    op = { ...op, parameters: [...existing.values()], requestBody: op.requestBody ?? contractSupplement.requestBody,
      responses: { ...op.responses, ...(contractSupplement.responses ?? {}) } };
  }
  const security = op.security ?? spec.security;
  if (!security?.some((alternative) => Object.keys(alternative).length === 1 && Object.hasOwn(alternative, "bearerAuth"))) {
    throw new Error("No native bearer authentication for " + route.path);
  }
  const tool = "nexum.org." + route.routeName.replace(/^api\.v1\./, "").replaceAll("-", "_") + "." + route.method.toLowerCase();
  if (compiled[tool] || !/^[a-zA-Z0-9_.]{1,116}$/.test(tool)) throw new Error("Invalid or duplicate name " + tool);
  const schema = object();
  const parameters = new Map();
  for (const raw of [...(item.parameters ?? []), ...(op.parameters ?? [])]) {
    const p = dereference(raw);
    parameters.set(p.in + "/" + p.name, p.in === "header" && requiredHeaders.includes(p.name) ? { ...p, required: true } : p);
  }
  if (requiredHeaders.some((header) => !parameters.has("header/" + header))) throw new Error("Required native header drifted for " + tool);
  for (const p of parameters.values()) {
    if (!["query", "path", "header"].includes(p.in)) throw new Error("Unreviewed parameter location for " + tool);
    if (p.in === "header" && !["If-Match", "Idempotency-Key"].includes(p.name)) throw new Error("Unreviewed header " + p.name);
    if (p.in === "header" && p.name === "Idempotency-Key") continue;
    const group = p.in === "header" ? "headers" : p.in;
    const fields = schema.properties[group] ??= object();
    fields.properties[p.name] = input(p.schema, 0, reviewedValues, workflowRequirementTree);
    const values = p.in === "path" ? route.pathEnums?.[p.name] : p.in === "query" ? route.queryEnums?.[p.name] : undefined;
    if (values !== undefined) {
      if (!Array.isArray(values) || !values.length || values.some((value) => typeof value !== "string" ||
          (fields.properties[p.name].enum && !fields.properties[p.name].enum.includes(value)))) {
        throw new Error(`Invalid reviewed ${p.in} enum for ${tool}`);
      }
      fields.properties[p.name].enum = values;
    }
    if (p.required || p.in === "path") {
      fields.required.push(p.name);
      if (!schema.required.includes(group)) schema.required.push(group);
    }
  }
  const placeholders = Array.from(route.path.matchAll(/\{([^}]+)\}/g), ([, name]) => name).sort();
  const pathParams = Object.keys(schema.properties.path?.properties ?? {}).sort();
  if (Object.keys(route.queryEnums ?? {}).some((key) => !schema.properties.query?.properties[key])) {
    throw new Error("Query parameters drifted for " + tool);
  }
  if (new Set(placeholders).size !== placeholders.length || JSON.stringify(placeholders) !== JSON.stringify(pathParams)
      || Object.keys(route.pathEnums ?? {}).some((key) => !pathParams.includes(key))) throw new Error("Path parameters drifted for " + tool);
  const request = dereference(op.requestBody);
  const requestMedia = Object.keys(request?.content ?? {});
  if (request) {
    if (requestMedia.length !== 1 || requestMedia[0] !== "application/json") throw new Error("Unreviewed body type for " + tool);
    schema.properties.body = input(request.content["application/json"].schema, 0, reviewedValues, workflowRequirementTree);
    if (workflowRequirementTree) {
      schema.$defs = { [workflowGroup]: input(dereference({ $ref: workflowGroupRef }), 0, reviewedValues, true) };
    }
    if (request.required) schema.required.push("body");
  }
  const write = route.method !== "GET" && !readOnlyPost;
  if (write) {
    const header = parameters.get("header/Idempotency-Key");
    const key = header ? input(header.schema) : {type: "string"};
    if (key.type !== "string") throw new Error("Unreviewed idempotency key type for " + tool);
    const {type, minLength = 8, maxLength = 128, ...constraints} = key;
    schema.properties.idempotency_key = {type, minLength: Math.max(8, minLength), maxLength: Math.min(1024, maxLength),
      ...constraints, description: "Stable key for one intended operation. Reuse it on retry."};
    schema.required.push("idempotency_key");
  }
  const responseMedia = [...new Set(Object.entries(op.responses ?? {}).filter(([code]) => /^2\d\d$/.test(code))
    .flatMap(([, response]) => Object.keys(dereference(response).content ?? {})))];
  if (responseMedia.some((type) => type !== "application/json")) throw new Error("Unreviewed native response type for " + tool);
  compiled[tool] = { ...fixed, operationId: op.operationId,
    description: (op.summary || route.routeName.replaceAll(".", " ")).replace(/[\r\n]+/g, " ").trim(),
    parameters: [...parameters.values()].map(({in:where, name, required}) => ({in:where, name, required:Boolean(required)})),
    responseShapes: Object.fromEntries(Object.entries(op.responses ?? {}).filter(([code]) => /^2\d\d$/.test(code))
      .map(([code, response]) => [code, responseShape(dereference(response).content?.["application/json"]?.schema, 0, workflowRequirementTree)])),
    requestMedia, inputSchema: schema };
}
writeFileSync(outputPath, JSON.stringify(compiled, null, 2) + "\n", "utf8");
console.log(Object.keys(compiled).length + " fixed native organization operations compiled");
