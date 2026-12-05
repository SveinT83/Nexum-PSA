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
    "requests": "post",
    "organization-requests": "post",
    "requests/{id}": "get",
    "requests/{id}/{action}": "post",
    "tools/{tool}": "post",
}
SCHEMAS = {
    "AgentAccessCatalogue", "AgentAccessPackageTool", "AgentAccessPackages",
    "AgentAccessReadiness", "AgentAccessRequestInput", "AgentAccessRequestRecord",
    "AgentAccessTool", "AgentAccessToolCall", "AgentAccessOrganizationRequestInput",
}


def insert_contract(destination, key, definition):
    if key in destination and destination[key] != definition:
        raise ValueError("An installed definition differs for " + key)
    destination[key] = deepcopy(definition)


def merge_contracts(installed, candidate):
    result = deepcopy(installed)
    paths = {PREFIX + suffix: method for suffix, method in ROUTES.items()}
    if {path for path in candidate["paths"] if path.startswith(PREFIX)} != paths.keys():
        raise ValueError("Candidate differs from the reviewed set of native routes")
    if {name for name in candidate["components"]["schemas"] if name.startswith("AgentAccess")} != SCHEMAS:
        raise ValueError("Candidate differs from the reviewed set of native schemas")
    for path, method in paths.items():
        item = candidate["paths"][path]
        if set(item) != {method}:
            raise ValueError("Unexpected operation or item metadata at " + path)
        insert_contract(result["paths"], path, item)
        for requirement in item[method].get("security", []):
            for scheme in requirement:
                if not (scheme in result["components"]["securitySchemes"]
                        and result["components"]["securitySchemes"][scheme] == candidate["components"]["securitySchemes"][scheme]):
                    raise ValueError("Installed security scheme differs for " + scheme)
    for name in sorted(SCHEMAS):
        insert_contract(result["components"]["schemas"], name, candidate["components"]["schemas"][name])
    tags = [tag for tag in candidate["tags"] if tag["name"] == "Agent Access"]
    if len(tags) != 1:
        raise ValueError("Expected exactly one Agent Access tag")
    existing = [tag for tag in result.get("tags", []) if tag["name"] == "Agent Access"]
    if existing and existing != tags:
        raise ValueError("An installed Agent Access tag differs")
    if not existing:
        result.setdefault("tags", []).append(deepcopy(tags[0]))
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--installed", type=Path, required=True, help="Copy of the live descriptor")
    parser.add_argument("--candidate", type=Path, required=True, help="Reviewed generated Git artifact")
    parser.add_argument("--output", type=Path, required=True, help="New release-local staging file")
    args = parser.parse_args()
    if args.output.resolve() in (args.installed.resolve(), args.candidate.resolve()):
        raise ValueError("Use a separate output path")
    current = args.installed.read_bytes()
    result = merge_contracts(json.loads(current), json.loads(args.candidate.read_bytes()))
    data = (json.dumps(result, ensure_ascii=False, indent=4) + "\n").encode("utf-8")
    with args.output.open("xb") as output:
        output.write(data)
    print("Installed SHA-256", hashlib.sha256(current).hexdigest())
    print("Prepared SHA-256", hashlib.sha256(data).hexdigest())


if __name__ == "__main__":
    main()
