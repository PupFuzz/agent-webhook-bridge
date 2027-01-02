#!/usr/bin/env python3
"""The parity runners' option loop: an option given without its value ends the run.

Under `set -uo pipefail` without `-e`, a `shift 2` with one argument left shifts nothing, so a loop
that does not check first reads the same option forever. The timeout is what fails such a loop.

Run: python3 bin/test_parity_runner_arguments.py
"""
import os
import subprocess
import unittest

_BIN = os.path.dirname(os.path.abspath(__file__))
_RUNNERS = ("card-text-parity.sh", "kb-owner-parity.sh")


class OptionWithoutValue(unittest.TestCase):
    def test_it_is_refused_with_the_usage_line(self):
        for runner in _RUNNERS:
            for argv in (["--corpus"], ["--toolkit"], ["--corpus", "corpus.json", "--toolkit"]):
                with self.subTest(runner=runner, argv=argv):
                    try:
                        proc = subprocess.run(
                            ["bash", os.path.join(_BIN, runner), *argv],
                            capture_output=True, text=True, timeout=5,
                        )
                    except subprocess.TimeoutExpired:
                        self.fail("the option loop did not end")

                    self.assertEqual(2, proc.returncode, proc.stderr)
                    self.assertIn(f"{argv[-1]} needs a value", proc.stderr)
                    self.assertIn(f"usage: bin/{runner} --corpus <file> --toolkit <checkout>", proc.stderr)
                    self.assertEqual("", proc.stdout)


if __name__ == "__main__":
    unittest.main()
