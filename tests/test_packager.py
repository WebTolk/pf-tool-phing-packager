import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest
from xml.sax.saxutils import quoteattr
import zipfile


ROOT = Path(__file__).resolve().parents[1]
PACKAGER = ROOT / "bin" / "packager.php"
PHP = os.environ.get("TEST_PHP", "php")
PHING = os.environ.get("TEST_PHING_3")
LEGACY_PHING = os.environ.get("TEST_PHING_2")


class PackagerTest(unittest.TestCase):
    def setUp(self):
        project_scratch = ROOT / ".pf" / "tmp"
        base = (project_scratch if project_scratch.is_dir() else Path(tempfile.gettempdir())).resolve()
        temporary = tempfile.TemporaryDirectory(prefix="pf packager test ", dir=base)
        self.root = Path(temporary.name).resolve()
        self.root.relative_to(base)
        self.addCleanup(temporary.cleanup)
        self.project = self.root / "example project"
        self.project.mkdir()

    def write(self, path, text):
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(text, encoding="utf-8")

    def write_json(self, path, data):
        self.write(path, json.dumps(data))

    def config(self, settings=None, *, legacy=False):
        parent = ".agents" if legacy else ".pf"
        path = self.project / parent / "build" / "package.config.json"
        self.write_json(path, {"name": "sample", "version": "1.2.3", "root": "../..", **(settings or {})})
        return path

    def command(self, *args, cwd=None, phing=None, succeeds=True):
        env = os.environ.copy()
        for key in ("PF_PACKAGER_PROFILE", "PHING_PHAR"):
            env.pop(key, None)
        if phing:
            env["PHING_PHAR"] = phing
        result = subprocess.run(
            [PHP, str(PACKAGER), *args],
            cwd=cwd or self.project,
            env=env,
            capture_output=True,
            encoding="utf-8",
            errors="replace",
            timeout=30,
        )
        self.assertEqual(result.returncode == 0, succeeds, result.stdout + result.stderr)
        return result.stdout + result.stderr

    def archive(self, path=None):
        path = path or self.project / ".packages" / "sample_1.2.3.zip"
        with zipfile.ZipFile(path) as archive:
            self.assertIsNone(archive.testzip())
            return {name: archive.read(name) for name in archive.namelist() if not name.endswith("/")}

    def test_workspace_and_project_providers_precede_zip_without_source_edits(self):
        profile = self.root / "company rules" / "profile.json"
        self.write_json(profile, {
            "tokens": {"__AUTHOR_URL__": "https://company.example", "__COMPANY__": "static"},
            "exclude": ["**/*.local"],
            "tokenProvider": "workspace.php",
            "requiredTokens": ["__COMPANY__"],
        })
        self.write(profile.parent / "workspace.php", '<?php return static fn($build) => ["__COMPANY__" => "from workspace"];')
        config = self.config({
            "packageDir": "release out",
            "stageDir": "custom stage",
            "tokens": {"__AUTHOR_URL__": "https://project.example"},
            "tokenProvider": "project.php",
            "requiredTokens": ["__RELEASE_PAGE__"],
            "exclude": ["draft/"],
        })
        self.write(
            config.parent / "project.php",
            '<?php return static fn($b) => ["__RELEASE_PAGE__" => $b["tokens"]["__AUTHOR_URL__"] . "/" . $b["version"]];',
        )
        source = "__BUILD_VERSION__ __BUILD_DATE__ __AUTHOR_URL__ __COMPANY__ __RELEASE_PAGE__ __DIR__"
        self.write(self.project / "src" / "app.txt", source)
        self.write(self.project / "LICENSE", "license")
        self.write(self.project / "build" / "app.js", "__BUILD_VERSION__")
        self.write(self.project / "README.md", "README")
        self.write(self.project / ".env", "private")
        self.write(self.project / "nested" / ".pf" / "secret.txt", "private")
        self.write(self.project / "nested" / "machine.local", "private")
        self.write(self.project / "draft" / "skip.txt", "draft")
        image = self.project / "image.dat"
        image.write_bytes(b"\0__BUILD_VERSION__")

        self.command("package", f"--cwd={self.project}", "--workspace=../company rules/profile.json",
                     "--version=v2.0.0", "--date=2026-03-10", cwd=self.root)
        archive = self.archive(self.project / "release out" / "sample_2.0.0.zip")
        self.assertEqual(set(archive), {"src/app.txt", "LICENSE", "build/app.js", "README.md", "image.dat"})
        self.assertEqual(archive["src/app.txt"].decode(), "2.0.0 2026-03-10 https://project.example from workspace https://project.example/2.0.0 __DIR__")
        self.assertEqual(archive["build/app.js"], b"2.0.0")
        self.assertEqual(archive["image.dat"], image.read_bytes())
        self.assertEqual((self.project / "src" / "app.txt").read_text(), source)
        self.assertEqual(list((self.project / "custom stage").iterdir()), [])

    def test_failed_tokens_preserve_previous_zip(self):
        self.config()
        source = self.project / "data.txt"
        self.write(source, "__BUILD_VERSION__")
        self.command("package")
        archive_path = self.project / ".packages" / "sample_1.2.3.zip"
        original = archive_path.read_bytes()
        self.write(source, "__AUTHOR_URL__")

        message = self.command("package", succeeds=False)
        self.assertIn("Unresolved required token __AUTHOR_URL__ in data.txt", message)
        self.assertEqual(archive_path.read_bytes(), original)
        self.assertEqual(list((self.project / ".packages" / ".stage").iterdir()), [])

    def test_provider_value_cannot_reintroduce_required_token(self):
        self.config({"tokens": {"__AUTHOR_URL__": "__AUTHOR_URL__"}})
        self.write(self.project / "a.txt", "__AUTHOR_URL__")
        self.assertIn("Unresolved required token", self.command("package", succeeds=False))
        self.assertEqual(list(self.project.glob(".packages/*.zip")), [])

    def test_include_and_token_file_masks_have_project_root_base(self):
        self.config({"include": ["src/**"], "tokenFiles": ["src/**/version.dat"]})
        self.write(self.project / "src" / "version.dat", "__BUILD_VERSION__")
        self.write(self.project / "src" / "skip.txt", "__BUILD_VERSION__")
        self.write(self.project / "extra.txt", "no")
        self.command("package-dev", "--date=2026-03-10")
        archive = self.archive(self.project / ".packages" / "sample_1.2.4-dev.zip")
        self.assertEqual(archive, {
            "src/version.dat": b"1.2.4-dev",
            "src/skip.txt": b"__BUILD_VERSION__",
        })

    def test_legacy_location_and_replacement_options(self):
        self.config({"replace": {"versionXml": True, "versionDocblock": True}}, legacy=True)
        xml = self.project / "sample.xml"
        self.write(xml, "<version>0.0.0</version>")
        self.write(self.project / "sample.php", "<?php\n/** @version 0.0.0 */\n// __DEPLOY_DATE__\n")
        self.command("package", "--date=2026-03-10")
        archive = self.archive()
        self.assertEqual(archive["sample.xml"], b"<version>1.2.3</version>")
        self.assertIn(b"@version 1.2.3 */", archive["sample.php"])
        self.assertIn(b"2026-03-10", archive["sample.php"])
        self.assertEqual(xml.read_text(), "<version>0.0.0</version>")

    def test_invalid_provider_and_path_fail_with_explanation(self):
        config = self.config({"tokenProvider": "provider.php"})
        self.write(config.parent / "provider.php", "<?php return false;")
        self.write(self.project / "data.txt", "source")
        self.assertIn("return a callable", self.command("package", succeeds=False))
        self.config({"packageNamePattern": "../{name}.zip"})
        self.assertIn("portable ZIP filename", self.command("package", succeeds=False))
        self.assertFalse((self.root / "sample.zip").exists())
        self.assertIn("differ from the source root", self.command("package", "--output-dir=.", succeeds=False))

    def test_selected_configuration_files_stay_out_of_package(self):
        self.write_json(self.project / "package.config.json", {"name": "sample", "version": "1.2.3", "root": "."})
        self.write_json(self.project / "workspace.json", {"tokens": {"__AUTHOR_URL__": "https://example.com"}})
        self.write(self.project / "data.txt", "__AUTHOR_URL__")

        self.command("package", "--config=package.config.json", "--workspace=workspace.json")

        self.assertEqual(self.archive(), {"data.txt": b"https://example.com"})

    @unittest.skipUnless(PHING, "Set TEST_PHING_3 to the Phing 3 PHAR.")
    def test_cli_and_bundled_phing_produce_equal_content(self):
        self.config({"tokens": {"__AUTHOR_URL__": "https://project.example"}})
        self.write(self.project / "source.txt", "__BUILD_VERSION__ __BUILD_DATE__ __AUTHOR_URL__")
        args = f"--cwd={self.project}", "--version=1.2.3", "--date=2026-03-10"
        self.command("package", *args, cwd=self.root)
        cli_content = self.archive()
        self.command("phing", *args, "--target=3. Package release", phing=PHING, cwd=self.root)
        self.assertEqual(self.archive(), cli_content)

    @unittest.skipUnless(PHING, "Set TEST_PHING_3 to the Phing 3 PHAR.")
    def test_two_native_projects_share_phar_with_custom_task(self):
        profile = self.root / "workspace.json"
        defaults = json.loads((ROOT / "examples" / "workplace-profile.json").read_text())
        self.write_json(profile, {**defaults, "tokenProvider": "company.php"})
        self.write(self.root / "company.php", '<?php return static fn($build) => ["__AUTHOR_URL__" => $build["tokens"]["__AUTHOR_URL__"] . "/" . $build["mode"]];')
        for index in (1, 2):
            consumer = self.root / f"native project {index}"
            shutil.copytree(ROOT / "examples" / "native", consumer)
            self.write(consumer / "src" / "config.local", "omit by company")
            self.write(consumer / "src" / "sketch.draft", "omit by XML")
            version = f"{index}.0.0"
            arguments = [f"--property=authorUrl=https://project.example/{index}"] if index == 2 else []
            self.command(
                "phing", f"--cwd={consumer}", "--build-file=build.xml", "--target=package",
                f"--workspace={profile}", f"--version={version}", "--date=2026-03-10",
                *arguments, cwd=self.root, phing=PHING,
            )
            archive = self.archive(consumer / ".packages" / f"native-{version}.zip")
            self.assertEqual(set(archive), {"info.txt"})
            self.assertIn(version.encode(), archive["info.txt"])
            self.assertIn(b"2026-03-10", archive["info.txt"])
            self.assertIn(b"native-php", archive["info.txt"])
            self.assertIn((f"https://project.example/{index}" if index == 2 else "https://example.org/phing").encode(), archive["info.txt"])

    @unittest.skipUnless(PHING, "Set TEST_PHING_3 to the Phing 3 PHAR.")
    def test_project_xml_can_import_standard_packager(self):
        config = self.config()
        self.write(self.project / "source.txt", "__BUILD_VERSION__")
        self.write(self.project / "phing.xml", '''
<project name="Project Bridge" default="release">
    <import file="${packagerRoot}/build.xml"/>
    <target name="release" depends="3. Package release"/>
</project>
''')
        self.command("phing", "--build-file=phing.xml", f"--config={config}", "--target=release", phing=PHING)
        self.assertEqual(self.archive()["source.txt"], b"1.2.3")

    @unittest.skipUnless(PHING, "Set TEST_PHING_3 to the Phing 3 PHAR.")
    def test_direct_project_xml_import_finds_shared_task(self):
        self.config()
        self.write(self.project / "source.txt", "__BUILD_VERSION__")
        shared_build = quoteattr((ROOT / "build.xml").as_posix())
        self.write(self.project / "phing.xml", f'''
<project name="Direct Project Bridge" default="3. Package release">
    <property name="config" value=".pf/build/package.config.json"/>
    <property name="targetRoot" value="."/>
    <import file={shared_build}/>
</project>
''')
        for phing in filter(None, (PHING, LEGACY_PHING)):
            with self.subTest(phing=Path(phing).name):
                result = subprocess.run(
                    [PHP, phing, "-f", "phing.xml"], cwd=self.project,
                    capture_output=True, encoding="utf-8", errors="replace", timeout=30,
                )
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertEqual(self.archive()["source.txt"], b"1.2.3")

    @unittest.skipUnless(LEGACY_PHING, "Set TEST_PHING_2 to the Phing 2.17.4 PHAR.")
    def test_legacy_project_uses_its_task_with_shared_phar(self):
        self.write(self.project / ".phing" / "ProjectTask.php", '<?php class ProjectTask extends Task { function main() { echo "legacy-owned-task"; } }')
        self.write(self.project / ".phing" / "project.xml", '''
<project name="Legacy" default="1. Info">
    <taskdef name="legacytask" classname="ProjectTask"/>
    <target name="1. Info"><legacytask/></target>
</project>
''')
        output = self.command("phing", "--cwd=.phing", "--build-file=project.xml", "--target=1. Info", phing=LEGACY_PHING)
        self.assertIn("legacy-owned-task", output)


if __name__ == "__main__":
    unittest.main(verbosity=2)
