"""VM169 release step. No argument checks the active installation.

Pass --stage /var/www/nexumpsa/releases/NAME before the normal configuration
cache build. Use --verify PATH after the build. Neither command switches the
active symlink, runs migrations, or creates identities.
"""

import argparse
import json
import os
from pathlib import Path
import re
import socket
import stat
import subprocess
import tempfile
from uuid import UUID


BASE = Path("/var/www/nexumpsa")
BINDING = {
    "application_host": "portal.tronderdata.no",
    "environment": "production",
    "internal_work_context_id": 1,
    "organization_namespace": "a26ba89a-115f-4bcc-9e17-c0d3c61ef4fa",
    "target": "VM169",
}
KEYS = {
    "NEXUM_MCP_ORGANIZATION_ID": BINDING["organization_namespace"],
    "NEXUM_MCP_ENVIRONMENT": BINDING["environment"],
}


def settings(app):
    probe = r"""
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection();
$identity = $db->selectOne("SELECT DATABASE() AS db_name, @@hostname AS db_host, @@port AS db_port");
$contexts = $db->table("work_contexts")->where("type","internal")->where("is_default",true)
    ->whereNull("client_id")->pluck("id")->map(fn ($id) => (int) $id)->all();
echo json_encode([
    "target" => [$db->getDriverName(), (array) $identity],
    "context_ids" => $contexts,
    "app_host" => parse_url(config("app.url"), PHP_URL_HOST),
    "environment" => app()->environment(),
    "mcp_org" => config("agent-access.organization_id"),
    "mcp_environment" => config("agent-access.environment"),
], JSON_THROW_ON_ERROR);
"""
    p = subprocess.run(["php8.3", "-r", probe], cwd=app, capture_output=True)
    if p.returncode:
        raise RuntimeError("Production installation metadata could not be verified")
    data = json.loads(p.stdout)
    if (data["context_ids"] != [BINDING["internal_work_context_id"]]
            or data["app_host"] != BINDING["application_host"]
            or data["environment"] != BINDING["environment"]):
        raise RuntimeError("PSA installation or default internal WorkContext differs")
    return data


def prepare_env(contents):
    ending = b"\r\n" if b"\r\n" in contents else b"\n"
    for name, value in KEYS.items():
        key, expected = name.encode("ascii"), value.encode("ascii")
        pattern = rb"(?m)^([ \t]*(?:export[ \t]+)?" + key + rb"[ \t]*=[ \t]*)([^\r\n]*)"
        entries = list(re.finditer(pattern, contents))
        if len(entries) > 1:
            raise RuntimeError("Duplicate production binding setting " + name)
        if entries:
            existing = entries[0].group(2).strip()
            if existing in (expected, b'"' + expected + b'"', b"'" + expected + b"'"):
                continue
            if existing not in (b"", b'""', b"''"):
                raise RuntimeError("Existing production binding differs for " + name)
            start, end = entries[0].span(2)
            contents = contents[:start] + expected + contents[end:]
        else:
            if contents and not contents.endswith(b"\n"):
                contents += ending
            contents += key + b"=" + expected + ending
    return contents


def sync_directory(path):
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def protected_write_once(path, contents):
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as stream:
        temporary = Path(stream.name)
        try:
            stream.write(contents)
            stream.flush()
            os.fsync(stream.fileno())
            try:
                os.link(temporary, path)
            except FileExistsError:
                if path.is_symlink() or not path.is_file() or path.read_bytes() != contents:
                    raise RuntimeError("Existing change record differs")
            sync_directory(path.parent)
        finally:
            temporary.unlink(missing_ok=True)


def stage(app, backup_root):
    env = app / ".env"
    if env.is_symlink() or not stat.S_ISREG(env.lstat().st_mode):
        raise RuntimeError("Expected the release-local regular environment file")
    before = env.read_bytes()
    updated = prepare_env(before)
    record = backup_root / "native-mcp-20261205"
    record.mkdir(mode=0o700, exist_ok=True)
    if record.is_symlink() or record.stat().st_uid != os.geteuid() or stat.S_IMODE(record.stat().st_mode) != 0o700:
        raise RuntimeError("Change-record directory has an unexpected owner or mode")
    protected_write_once(record / "installation.json",
                         (json.dumps(BINDING, sort_keys=True) + "\n").encode())
    if before == updated:
        return "already configured"
    protected_write_once(record / (app.name + ".env.before"), before)
    prior = env.stat()
    with tempfile.NamedTemporaryFile(dir=app, prefix=".env.mcp-", delete=False) as new:
        target = Path(new.name)
        try:
            new.write(updated)
            new.flush()
            os.fchown(new.fileno(), prior.st_uid, prior.st_gid)
            os.fchmod(new.fileno(), stat.S_IMODE(prior.st_mode))
            os.fsync(new.fileno())
            if env.read_bytes() != before:
                raise RuntimeError("Concurrent configuration edit detected")
            os.replace(target, env)
            sync_directory(app)
        finally:
            target.unlink(missing_ok=True)
    return "staged"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    group = parser.add_mutually_exclusive_group()
    group.add_argument("--stage", type=Path)
    group.add_argument("--verify", type=Path)
    args = parser.parse_args()
    live = (BASE / "app").resolve(strict=True)
    if socket.gethostname().split(".")[0] != "nexumpsa" or live.parent != BASE / "releases":
        raise RuntimeError("Run through the pinned VM169 deployment connection")
    UUID(BINDING["organization_namespace"])
    active = settings(live)
    if not (args.stage or args.verify):
        print("Verified VM169 production PSA and its sole internal default WorkContext", BINDING["internal_work_context_id"])
        return
    app = (args.stage or args.verify).resolve(strict=True)
    if app.parent != BASE / "releases" or not (app / "config/agent-access.php").is_file():
        raise RuntimeError("Expected a native PSA release in the production releases directory")
    candidate = settings(app)
    if active["target"] != candidate["target"]:
        raise RuntimeError("Candidate and active releases select different databases")
    if args.stage:
        if os.geteuid() != 0:
            raise RuntimeError("Use the authorized VM169 deployment entrypoint")
        if app == live:
            raise RuntimeError("Stage only in the inactive release")
        print("Production native MCP namespace", stage(app, Path("/var/backups/nexumpsa")))
    else:
        if (candidate["mcp_org"] != BINDING["organization_namespace"]
                or candidate["mcp_environment"] != BINDING["environment"]):
            raise RuntimeError("Effective Laravel configuration differs from the registered binding")
        print("Verified effective production native MCP configuration")


if __name__ == "__main__":
    main()
