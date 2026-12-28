#!/usr/bin/env python3
"""How provision-board-tools.py finds board_tools_seat_programs.py in its checkout. What the module
does is covered through the script, in test_provision_board_tools.py."""

import os
import shutil
import subprocess
import sys
import tempfile
import unittest

_HERE = os.path.dirname(os.path.abspath(__file__))
_SCRIPT = "provision-board-tools.py"


class FoundBesideTheScript(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.tmp = tmp.name
        self.bin = os.path.join(self.tmp, "checkout", "bin")
        os.makedirs(self.bin)
        for name in (_SCRIPT, "board_tools_seat_programs.py"):
            shutil.copy(os.path.join(_HERE, name), self.bin)

    def _help(self, *argv):
        env = {k: v for k, v in os.environ.items() if not k.startswith("PYTHON")}
        return subprocess.run([sys.executable, *argv, "--help"], cwd=self.tmp, env=env,
                              capture_output=True, encoding="utf-8", timeout=60)

    def test_a_run_leaves_no_bytecode_in_the_checkout(self):
        # `--role a` runs as root: a `__pycache__` it left would be root's, in the operator's checkout.
        run = self._help(os.path.join(self.bin, _SCRIPT))
        self.assertEqual(run.returncode, 0, run.stderr)
        self.assertEqual(sorted(os.listdir(self.bin)), ["board_tools_seat_programs.py", _SCRIPT])

    def test_isolated_mode_which_leaves_the_script_directory_off_the_path_still_finds_it(self):
        run = self._help("-I", os.path.join(self.bin, _SCRIPT))
        self.assertEqual(run.returncode, 0, run.stderr)

    @unittest.skipIf(os.name == "nt", "creating a symlink needs a privilege on Windows")
    def test_a_symlink_to_the_script_still_finds_it(self):
        link = os.path.join(self.tmp, "provision")
        os.symlink(os.path.join(self.bin, _SCRIPT), link)
        run = self._help("-I", link)
        self.assertEqual(run.returncode, 0, run.stderr)


if __name__ == "__main__":
    unittest.main()
