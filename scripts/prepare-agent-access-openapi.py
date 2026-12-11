"""Prepare the reviewed native MCP operations alongside the installed PSA contract."""

import argparse
from copy import deepcopy
import hashlib
import json
from pathlib import Path


PREFIX = "/api/v1/agent-access/"
ROUTES = {
    "readiness": "get",
    "catalogue": "get",
    "packages": "get",
    "bootstrap-orders": "post",
    "bootstrap-orders/{id}": "get",
    "bootstrap-orders/{id}/{decision}": "post",
    "requests": "post",
    "organization-requests": "post",
    "requests/{id}": "get",
    "requests/{id}/{action}": "post",
    "tools/{tool}": "post",
}
SCHEMAS = {
    "AgentAccessBootstrapInput", "AgentAccessBootstrapReceipt",
    "AgentAccessCatalogue", "AgentAccessPackageTool", "AgentAccessPackages",
    "AgentAccessReadiness", "AgentAccessRequestInput", "AgentAccessRequestRecord",
    "AgentAccessTool", "AgentAccessToolCall", "AgentAccessOrganizationRequestInput",
}
BUSINESS_PATH_GROUPS = {
    "lead-intelligence", "lead-research-runs", "lead-scan-ledger", "lead-segments",
    "reports", "storage", "ticket-workflows",
}
BUSINESS_SCHEMAS = {
    "ReportApiEndpointMetadata", "ReportMetadata", "StorageApiStockDecimalInput",
    "StorageApiRequestBoxesStore", "StorageApiRequestBoxesUpdate", "StorageApiRequestItemsAdjust",
    "StorageApiRequestItemsStore", "StorageApiRequestItemsUpdate", "StorageApiRequestSettingsUpdate",
    "StorageApiRequestWarehousesStore", "StorageApiRequestWarehousesUpdate",
}
MISSING = object()


def insert_contract(destination, key, definition, previous=MISSING):
    if key in destination and destination[key] != definition and destination[key] != previous:
        raise ValueError("An installed definition differs for " + key)
    destination[key] = deepcopy(definition)


def apply_delta(installed, previous, candidate, location):
    if previous == candidate or installed == candidate:
        return installed
    if isinstance(previous, dict) and isinstance(candidate, dict) and isinstance(installed, dict):
        result = dict(installed)
        for key in sorted(previous.keys() | candidate.keys()):
            before, after = previous.get(key, MISSING), candidate.get(key, MISSING)
            if before != after:
                value = apply_delta(installed.get(key, MISSING), before, after, (*location, key))
                if value is MISSING:
                    result.pop(key, None)
                else:
                    result[key] = value
        return result
    if installed != previous:
        raise ValueError("Conflict with the installed OpenAPI value at " + " > ".join(location))
    return MISSING if candidate is MISSING else deepcopy(candidate)


def apply_business_changes(result, previous, candidate):
    def outside(document):
        components = {key: value for key, value in document["components"].items() if key != "schemas"}
        tags = [tag for tag in document["tags"] if tag["name"] != "Agent Access"]
        return {**document, "components": components, "paths": {}, "tags": tags}

    if outside(previous) != outside(candidate):
        raise ValueError("The Git delta changes OpenAPI metadata outside the reviewed contract")
    for section, old, new, target in [
        ("paths", previous["paths"], candidate["paths"], result["paths"]),
        ("schemas", previous["components"]["schemas"], candidate["components"]["schemas"],
         result["components"]["schemas"]),
    ]:
        for name in sorted(old.keys() | new.keys()):
            before, after = old.get(name, MISSING), new.get(name, MISSING)
            if before == after:
                continue
            if section == "paths":
                if name.startswith(PREFIX):
                    continue
                parts = name.split("/")
                allowed = (len(parts) >= 4 and parts[:3] == ["", "api", "v1"]
                           and parts[3] in BUSINESS_PATH_GROUPS)
                if before is MISSING or after is MISSING or before.keys() != after.keys():
                    raise ValueError("Unexpected business API operation addition or removal at " + name)
                for method in after:
                    if before[method] != after[method]:
                        verify_security(result, candidate, after[method])
            else:
                if name.startswith("AgentAccess"):
                    continue
                allowed = name in BUSINESS_SCHEMAS and after is not MISSING
            if not allowed:
                raise ValueError("Unexpected change outside the reviewed business contract at " + name)
            target[name] = apply_delta(target.get(name, MISSING), before, after, (section, name))


def verify_security(result, candidate, operation):
    schemes = candidate["components"]["securitySchemes"]
    installed = result["components"]["securitySchemes"]
    for requirement in operation.get("security", []):
        for scheme in requirement:
            if scheme not in schemes or scheme not in installed or installed[scheme] != schemes[scheme]:
                raise ValueError("Missing or incompatible security scheme " + scheme)


def merge_contracts(installed, candidate, previous=None):
    result = deepcopy(installed)
    previous_paths = previous["paths"] if previous is not None else {}
    previous_schemas = previous["components"]["schemas"] if previous is not None else {}
    paths = {PREFIX + suffix: method for suffix, method in ROUTES.items()}
    if {path for path in candidate["paths"] if path.startswith(PREFIX)} != paths.keys():
        raise ValueError("Candidate differs from the reviewed set of native routes")
    if {name for name in candidate["components"]["schemas"] if name.startswith("AgentAccess")} != SCHEMAS:
        raise ValueError("Candidate differs from the reviewed set of native schemas")
    for path, method in paths.items():
        item = candidate["paths"][path]
        if set(item) != {method}:
            raise ValueError("Unexpected operation or item metadata at " + path)
        insert_contract(result["paths"], path, item, previous_paths.get(path, MISSING))
        verify_security(result, candidate, item[method])
    for name in sorted(SCHEMAS):
        insert_contract(result["components"]["schemas"], name, candidate["components"]["schemas"][name],
                        previous_schemas.get(name, MISSING))
    tags = [tag for tag in candidate["tags"] if tag["name"] == "Agent Access"]
    if len(tags) != 1:
        raise ValueError("Expected exactly one Agent Access tag")
    existing = [tag for tag in result.get("tags", []) if tag["name"] == "Agent Access"]
    if existing and existing != tags:
        raise ValueError("An installed Agent Access tag differs")
    if not existing:
        result.setdefault("tags", []).append(deepcopy(tags[0]))
    if previous is not None:
        apply_business_changes(result, previous, candidate)
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--installed", type=Path, required=True, help="Copy of the live descriptor")
    parser.add_argument("--candidate", type=Path, required=True, help="Reviewed generated Git artifact")
    parser.add_argument("--previous", type=Path, help="Reviewed 395 Git descriptor for the 684 business API delta")
    parser.add_argument("--output", type=Path, required=True, help="New release-local staging file")
    args = parser.parse_args()
    inputs = [args.installed, args.candidate] + ([args.previous] if args.previous else [])
    if args.output.resolve() in (path.resolve() for path in inputs):
        raise ValueError("Use a separate output path")
    current = args.installed.read_bytes()
    previous = json.loads(args.previous.read_bytes()) if args.previous else None
    result = merge_contracts(json.loads(current), json.loads(args.candidate.read_bytes()), previous)
    data = (json.dumps(result, ensure_ascii=False, indent=4) + "\n").encode("utf-8")
    with args.output.open("xb") as output:
        output.write(data)
    print("Installed SHA-256", hashlib.sha256(current).hexdigest())
    print("Prepared SHA-256", hashlib.sha256(data).hexdigest())


if __name__ == "__main__":
    main()
