"""Verify that new installs use only the operator's own MCP URL."""
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory
import unittest
from zipfile import ZipFile

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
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
                self.assertNotIn("apps", manifest["extensions"]["com.openai"])
                self.assertTrue(all(b"idealmarket1987.com" not in bundle.read(name) for name in names))

    def test_generated_package_preserves_the_selected_endpoint(self):
        for endpoint in (
            "https://shop.example.net/store/wp-json/prstudio-unified/v1/mcp",
            "https://wp.example.org/?rest_route=%2Fprstudio-unified%2Fv1%2Fmcp",
        ):
            with self.subTest(endpoint=endpoint):
                server = json.loads(chatgpt_files(endpoint)["mcp.json"])["mcpServers"]["rpconnector"]
                self.assertEqual(server["url"], endpoint)
                self.assertEqual(server["type"], "streamable-http")
                self.assertEqual(server["extensions"]["com.openai"]["auth"]["client"]["mode"], "dcr")
                self.assertNotIn("headers", server)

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
