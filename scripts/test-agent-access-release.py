"""Exercise native release operations using temporary synthetic files only."""

from copy import deepcopy
import json
import os
from pathlib import Path
import runpy
import tempfile
import unittest


SCRIPTS = Path(__file__).resolve().parent
BINDING = runpy.run_path(str(SCRIPTS / "stage-agent-access-binding.py"))
OPENAPI = runpy.run_path(str(SCRIPTS / "prepare-agent-access-openapi.py"))


class ReleaseTest(unittest.TestCase):
    def test_configuration_replay_and_conflicts_preserve_existing_settings(self):
        fixture = b"APP_ENV=production\r\nUNRELATED=synthetic\r\n"
        prepare = BINDING["prepare_env"]
        updated = prepare(fixture)
        self.assertTrue(updated.startswith(fixture))
        self.assertEqual(updated.count(b"\r\n"), 4)
        self.assertEqual(prepare(updated), updated)
        self.assertEqual(prepare(b'NEXUM_MCP_ENVIRONMENT=""\n').count(b"NEXUM_MCP_ENVIRONMENT="), 1)
        for conflict in (b"NEXUM_MCP_ENVIRONMENT=test\n", b"NEXUM_MCP_ORGANIZATION_ID=other\n",
                         b"NEXUM_MCP_ENVIRONMENT=\nNEXUM_MCP_ENVIRONMENT=\n"):
            with self.subTest(conflict=conflict), self.assertRaises(RuntimeError):
                prepare(conflict)

    @unittest.skipUnless(os.name == "posix", "The release file operation runs on Linux")
    def test_inactive_release_retains_first_private_backup_and_immutable_receipt(self):
        with tempfile.TemporaryDirectory() as work:
            app, backup = Path(work) / "release", Path(work) / "backups"
            app.mkdir()
            backup.mkdir()
            fixture = b"APP_ENV=production\nUNRELATED=synthetic\n"
            env = app / ".env"
            env.write_bytes(fixture)
            env.chmod(0o600)
            self.assertEqual(BINDING["stage"](app, backup), "staged")
            self.assertEqual(BINDING["stage"](app, backup), "already configured")
            record = backup / "native-mcp-20261205"
            original = record / "release.env.before"
            self.assertEqual(original.read_bytes(), fixture)
            self.assertEqual(original.stat().st_mode & 0o777, 0o600)
            self.assertEqual(env.stat().st_mode & 0o777, 0o600)
            self.assertEqual(json.loads((record / "installation.json").read_bytes()), BINDING["BINDING"])
            changed = fixture + b"NEW=concurrent\n"
            env.write_bytes(changed)
            with self.assertRaises(RuntimeError):
                BINDING["stage"](app, backup)
            self.assertEqual(env.read_bytes(), changed)

    def test_descriptor_retains_existing_routes_schemas_and_vendor_extensions(self):
        candidate = json.loads((SCRIPTS.parent / "storage/api-docs/api-docs.json").read_bytes())
        installed = {
            "openapi": candidate["openapi"],
            "paths": {"/synthetic/hosting-status": {"post": {"operationId": "installedOnly"}}},
            "components": {"schemas": {"InstalledOnly": {"type": "integer"}},
                           "securitySchemes": {"bearerAuth": candidate["components"]["securitySchemes"]["bearerAuth"]}},
            "tags": [{"name": "Hosting"}], "x-release-example": ["preserved"],
        }
        before = deepcopy(installed)
        merge = OPENAPI["merge_contracts"]
        result = merge(installed, candidate)
        self.assertEqual(installed, before)
        self.assertEqual(result["paths"]["/synthetic/hosting-status"], before["paths"]["/synthetic/hosting-status"])
        self.assertEqual(result["components"]["schemas"]["InstalledOnly"], {"type": "integer"})
        self.assertEqual(result["x-release-example"], before["x-release-example"])
        self.assertIn(OPENAPI["PREFIX"] + "organization-requests", result["paths"])
        self.assertIn("AgentAccessOrganizationRequestInput", result["components"]["schemas"])
        self.assertEqual(len(result["paths"]) - len(before["paths"]), 8)
        self.assertEqual(len(result["components"]["schemas"]) - len(before["components"]["schemas"]), 9)
        self.assertEqual(merge(result, candidate), result)
        result["paths"][OPENAPI["PREFIX"] + "readiness"]["get"] = {"operationId": "conflicting"}
        with self.assertRaises(ValueError):
            merge(result, candidate)
        installed["components"]["securitySchemes"]["bearerAuth"] = {"type": "invalid"}
        with self.assertRaises(ValueError):
            merge(installed, candidate)


if __name__ == "__main__":
    unittest.main()
