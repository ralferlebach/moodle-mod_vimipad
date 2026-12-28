#!/usr/bin/env python3
"""Developer scripts must be out of reach for the web and keep working on the command line.

A site installed from a Git checkout has these files below its web root. Each one is
requested over HTTP and has to answer 404 with an empty body and leave the plugin as
it was. The list is built from the file tree, so a new script is covered on its own.
"""
import hashlib
import os
import pathlib
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.request

ROOT = pathlib.Path(__file__).resolve().parents[2]
FOLDERS = ('.github', 'tools', 'tests/load', 'tests/playwright', 'cli')


def inventory(root):
    """Every PHP script in the developer folders, relative to the plugin."""
    found = []
    for folder in FOLDERS:
        for path in (root / folder).rglob('*.php'):
            if 'node_modules' not in path.parts:
                found.append(str(path.relative_to(root)))
    return sorted(found)


def digest(root):
    """A fingerprint of names and contents below a folder."""
    total = hashlib.sha256()
    for path in sorted(root.rglob('*')):
        if path.is_file():
            total.update(str(path.relative_to(root)).encode() + b'\0' + path.read_bytes())
    return total.hexdigest()


@unittest.skipUnless(shutil.which('php'), 'PHP is not installed')
class CliOnlyTest(unittest.TestCase):

    @classmethod
    def setUpClass(cls):
        cls.temp = tempfile.TemporaryDirectory()
        # The same depth as in a site, with a config.php that tells when it is loaded.
        cls.site = pathlib.Path(cls.temp.name)
        cls.plugin = cls.site / 'a' / 'b' / 'c' / 'plugin'
        for name in inventory(ROOT):
            target = cls.plugin / name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy(ROOT / name, target)
        for level in ('', 'a', 'a/b', 'a/b/c'):
            (cls.site / level / 'config.php').write_text('<?php echo "CORE LOADED"; exit(0);')
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            cls.port = probe.getsockname()[1]
        cls.server = subprocess.Popen(['php', '-S', f'127.0.0.1:{cls.port}', '-t', str(cls.site)],
                                      stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(50):
            try:
                socket.create_connection(('127.0.0.1', cls.port), 1).close()
                break
            except OSError:
                time.sleep(0.1)

    @classmethod
    def tearDownClass(cls):
        cls.server.terminate()
        cls.server.wait()
        cls.temp.cleanup()

    def fetch(self, path):
        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        try:
            with opener.open(f'http://127.0.0.1:{self.port}/{path}', timeout=10) as answer:
                return answer.status, answer.read()
        except urllib.error.HTTPError as error:
            return error.code, error.read()

    def test_the_inventory_is_not_empty(self):
        self.assertIn('tools/fix_phpdoc.php', inventory(ROOT))
        self.assertIn('tests/playwright/seed.php', inventory(ROOT))

    def test_control_the_server_does_run_php(self):
        self.assertEqual(self.fetch('config.php'), (200, b'CORE LOADED'))

    def test_the_web_gets_nothing(self):
        before = digest(self.site)
        for name in inventory(ROOT):
            with self.subTest(script=name):
                self.assertEqual(self.fetch(f'a/b/c/plugin/{name}'), (404, b''))
        self.assertEqual(digest(self.site), before)

    def test_the_command_line_still_works(self):
        with tempfile.TemporaryDirectory() as temp:
            folder = pathlib.Path(temp)
            checker = str(ROOT / 'tools/mustache_check.php')
            good = '{{!\n    @template x/y\n\n    Example context (json):\n    {}\n}}\n<p>{{text}}</p>\n'
            (folder / 'good.mustache').write_text(good)
            run = subprocess.run(['php', checker, temp], capture_output=True, text=True)
            self.assertEqual(run.returncode, 0, run.stdout + run.stderr)
            (folder / 'bad.mustache').write_text('<p>{{text}}</p>\n')
            run = subprocess.run(['php', checker, temp], capture_output=True, text=True)
            self.assertEqual(run.returncode, 1, run.stdout + run.stderr)
            (folder / 'file.php').write_text('<?php\n/**\n * A file.\n *\n * @package    wrong_name\n */\n')
            run = subprocess.run(['php', str(ROOT / 'tools/fix_phpdoc.php'), temp],
                                 capture_output=True, text=True)
            self.assertEqual(run.returncode, 0, run.stdout + run.stderr)
            self.assertNotIn('wrong_name', (folder / 'file.php').read_text())

    def test_seeds_reach_the_core_on_the_command_line_only(self):
        for name in inventory(ROOT):
            if not name.endswith(('seed.php', 'seed_large.php')):
                continue
            with self.subTest(script=name):
                run = subprocess.run(['php', os.path.join(str(self.plugin), name)],
                                     capture_output=True, text=True)
                self.assertIn('CORE LOADED', run.stdout + run.stderr)


if __name__ == '__main__':
    unittest.main()
