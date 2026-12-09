"""Verify that new installs use only the operator's own MCP URL."""
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import patch
from zipfile import ZipFile

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
from configure_chatgpt import configure_archive
from release import chatgpt_files, write_archive


class ChatGPTDistributionTests(unittest.TestCase):
    def test_public_zip_has_skills_and_no_connection(self):
        with TemporaryDirectory() as temporary:
            archive = Path(temporary) / "RpConnector-ChatGPT.zip"
            write_archive(archive, chatgpt_files())
            with ZipFile(archive) as bundle:
                self.assertIsNone(bundle.testzip())
                names = bundle.namelist()
                self.assertIn("README.md", names)
                self.assertTrue(any(name.endswith("/SKILL.md") for name in names))
                self.assertFalse(any(name.endswith(("mcp.json", ".app.json")) for name in names))
                manifest = json.loads(bundle.read("plugin.json"))
                self.assertNotIn("apps", manifest)
                openai = manifest["extensions"]["com.openai"]
                self.assertNotIn("apps", openai)
                self.assertIn(openai["onboardingSkill"].removeprefix("./"), names)
                self.assertTrue(all(b"idealmarket1987.com" not in bundle.read(name) for name in names))

    def test_generated_package_preserves_the_selected_endpoint(self):
        for endpoint in (
            "https://shop.example.net/store/wp-json/prstudio-unified/v1/mcp",
            "https://wp.example.org/?rest_route=%2Fprstudio-unified%2Fv1%2Fmcp",
        ):
            with self.subTest(endpoint=endpoint):
                metadata = {
                    "authorization_endpoint": "https://login.example.org/authorize",
                    "token_endpoint": "https://login.example.org/token",
                    "registration_endpoint": "https://login.example.org/register",
                }
                with patch("configure_chatgpt.read_oauth_discovery", return_value=metadata):
                    server = json.loads(chatgpt_files(endpoint)["mcp.json"])["mcpServers"]["rpconnector"]
                self.assertEqual(server["url"], endpoint)
                self.assertEqual(server["type"], "streamable-http")
                auth = server["extensions"]["com.openai"]["auth"]
                self.assertEqual(auth["client"], {"mode": "dcr"})
                self.assertEqual(auth["authorizationUrl"], metadata["authorization_endpoint"])
                self.assertEqual(auth["tokenUrl"], metadata["token_endpoint"])
                self.assertEqual(auth["registrationUrl"], metadata["registration_endpoint"])
                self.assertNotIn("headers", server)

    def test_configurator_keeps_the_base_zip_and_writes_the_browser_archive(self):
        endpoint = "https://wp.example.org/wp-json/prstudio-unified/v1/mcp"
        metadata = {name: f"https://wp.example.org/oauth/{name}" for name in (
            "authorization_endpoint", "token_endpoint", "registration_endpoint",
        )}
        with TemporaryDirectory() as temporary, patch(
            "configure_chatgpt.read_oauth_discovery", return_value=metadata,
        ):
            base = Path(temporary) / "RpConnector-ChatGPT.zip"
            configured = Path(temporary) / "RpConnector-ChatGPT-Collegato.zip"
            expected = chatgpt_files()
            write_archive(base, expected)
            original = base.read_bytes()
            configure_archive(base, configured, endpoint)
            self.assertEqual(base.read_bytes(), original)
            with ZipFile(configured) as archive:
                self.assertEqual(set(archive.namelist()), set(expected) | {"mcp.json"})
                for name, value in expected.items():
                    self.assertEqual(archive.read(name), value)
                self.assertEqual(archive.read("mcp.json"), chatgpt_files(endpoint)["mcp.json"])
            with self.assertRaises(FileExistsError):
                configure_archive(base, configured, endpoint)

    def test_invalid_or_sensitive_urls_are_rejected(self):
        for endpoint in (
            "http://wp.example.org/mcp",
            "https://user:pass@wp.example.org/mcp",
            "https://wp.example.org:out/mcp",
            "https://wp.example.org",
            "https://wp.example.org/mcp?token=example",
            "https://wp.example.org/mcp#fragment",
        ):
            with self.subTest(endpoint=endpoint):
                with self.assertRaises(ValueError):
                    chatgpt_files(endpoint)


if __name__ == "__main__":
    unittest.main()
