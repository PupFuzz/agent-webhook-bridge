#!/usr/bin/env python3
"""Unit tests for provision-board-tools.py: each of its modes, and the decisions under them."""

import contextlib
import functools
import importlib.util
import io
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

_HERE = os.path.dirname(os.path.abspath(__file__))
_spec = importlib.util.spec_from_file_location(
    "provision_board_tools", os.path.join(_HERE, "provision-board-tools.py")
)
pbt = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(pbt)

# The same-box wrapper, loaded the same way: `RoleBHostBLeg` asserts that ITS parser
# survives this leg's real stdout. Loaded by path rather than imported from the wrapper's
# own test module, because bin/ is not a package — `python3 -m unittest
# bin.test_provision_board_tools` (a documented way to run this file) puts the repo root
# on sys.path, not bin/, so a sibling `import` works only under `unittest discover -s bin`.
_sb_spec = importlib.util.spec_from_file_location(
    "provision_board_tools_samebox", os.path.join(_HERE, "provision-board-tools-samebox.py")
)
sbx = importlib.util.module_from_spec(_sb_spec)
# Register before exec so the wrapper's @dataclass can resolve its own module (string
# annotations under `from __future__ import annotations` look the module up in sys.modules).
sys.modules.setdefault("provision_board_tools_samebox", sbx)
_sb_spec.loader.exec_module(sbx)


def setUpModule():
    """No case in this file may read or write the running user's real home: the launcher shim
    lands in $HOME / %USERPROFILE%, and a client root derives from $HOME (card#11328). Cases that
    need their own still patch over this."""
    home = tempfile.TemporaryDirectory(prefix="pbt-home-")
    unittest.addModuleCleanup(home.cleanup)
    patch = mock.patch.dict(os.environ, {"HOME": home.name, "USERPROFILE": home.name,
                                         "XDG_DATA_HOME": os.path.join(home.name, "data")})
    patch.start()
    unittest.addModuleCleanup(patch.stop)


# A real single-line ECDSA P-256 public key (blob is valid base64, arbitrary content).
_REAL_ECDSA = (
    "ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBABC"
    "def0123456789+/ABCdef0123456789+/ABCdef0123456789+/ABCdef0123456789= agent-board-tools"
)
_IDENTITY = lambda p: p  # noqa: E731 — avoid FS realpath in pure-function tests

# REAL key material, minted once. `_assert_key_pair_corresponds` shells out to
# `ssh-keygen -y`, so a fabricated "PRIVATE KEY BYTES" fixture would only ever exercise
# the refusal arm — the pass arm has to be a genuine pair or it certifies nothing. The
# skip is LOUD: a silently skipped case reads as coverage.
_SSH_KEYGEN = shutil.which("ssh-keygen")
if _SSH_KEYGEN is None:  # pragma: no cover — CI runners all ship openssh-client
    print(
        "\n*** bin/test_provision_board_tools.py: ssh-keygen NOT on PATH — the whole "
        "RoleBHostBLeg class SKIPS. The --ssh-key pair-correspondence arms are NOT "
        "covered by this run. ***\n",
        file=sys.stderr,
    )


def _mint_keypair(stem: str, passphrase: str = "") -> None:
    subprocess.run(
        ["ssh-keygen", "-t", "ecdsa", "-b", "256", "-N", passphrase, "-f", stem,
         "-C", os.path.basename(stem), "-q"],
        check=True, capture_output=True,
    )


class _KeyFixtures:
    """One temp dir of real keys shared by the whole class (keygen is a subprocess)."""

    dir = None
    plain = encrypted = other = None

    @classmethod
    def build(cls):
        if cls.dir is not None:
            return
        cls.dir = tempfile.mkdtemp(prefix="pbt-keys-")
        unittest.addModuleCleanup(shutil.rmtree, cls.dir)
        cls.plain = os.path.join(cls.dir, "plain")
        cls.encrypted = os.path.join(cls.dir, "encrypted")
        cls.other = os.path.join(cls.dir, "other")
        _mint_keypair(cls.plain)
        _mint_keypair(cls.encrypted, passphrase="a-real-passphrase")
        _mint_keypair(cls.other)


def _unsafe_values(value):
    """`value` with each tail that is unsafe in a line of `authorized_keys` or in a path. The
    newline is its own case: a pattern's `$` also matches before a final newline, so only
    `fullmatch` refuses it."""
    return [value + tail for tail in ("\n", ";id", '"')]


def _assert_unsafe_agents_refused(case, run):
    """`run(argv)` drives one mode of the tool; each unsafe `--agent` must be refused by the name
    check itself, not by whatever fails later."""
    for bad in _unsafe_values("kanban-solo"):
        with case.subTest(agent=bad):
            with case.assertRaises(SystemExit) as cm:
                run(["--agent", bad])
            case.assertIn(f"--agent {bad!r} must match", str(cm.exception))


class AuthorizedKeyShape(unittest.TestCase):
    def test_real_single_line_ecdsa_accepted(self):
        self.assertTrue(pbt.is_authorized_key_shape(_REAL_ECDSA))

    def test_no_comment_accepted(self):
        keytype, blob, _ = _REAL_ECDSA.split(" ", 2)
        self.assertTrue(pbt.is_authorized_key_shape(f"{keytype} {blob}"))

    def test_ed25519_accepted(self):
        self.assertTrue(pbt.is_authorized_key_shape("ssh-ed25519 AAAAC3NzaC1lZDI1NTE5 comment"))

    # --- M1 red-when-reverted cases --------------------------------------- #
    def test_multiline_paste_rejected(self):
        # The prefix-only bash guard accepts this (first line matches); the full-line
        # validator MUST reject it — the second line would land as an unrestricted key.
        keytype, blob, _ = _REAL_ECDSA.split(" ", 2)
        two_line = f"{keytype} {blob}\nssh-rsa AAAAB3Nz unrestricted-second-key"
        self.assertFalse(pbt.is_authorized_key_shape(two_line))

    def test_crlf_tainted_rejected(self):
        self.assertFalse(pbt.is_authorized_key_shape(_REAL_ECDSA + "\r"))

    def test_trailing_newline_rejected(self):
        self.assertFalse(pbt.is_authorized_key_shape(_REAL_ECDSA + "\n"))

    def test_paste_placeholder_rejected(self):
        self.assertFalse(pbt.is_authorized_key_shape("PASTE HOST-B PUBLIC KEY HERE"))

    def test_unknown_keytype_rejected(self):
        self.assertFalse(pbt.is_authorized_key_shape("ssh-dss AAAAB3Nz comment"))

    def test_non_base64_blob_rejected(self):
        self.assertFalse(pbt.is_authorized_key_shape("ssh-ed25519 not*base64! comment"))

    def test_non_string_rejected(self):
        self.assertFalse(pbt.is_authorized_key_shape(None))
        self.assertFalse(pbt.is_authorized_key_shape(b"ssh-ed25519 AAAA"))


class MergeMcpJson(unittest.TestCase):
    # Mirrors run_role_b's split: tools transport keys are force-set (overwrite);
    # channel-governing keys are create-if-absent (setdefault).
    def _ssh_env(self):
        return {"BRIDGE_TOOLS_SSH_TARGET": "bridge-user@host-A"}

    def _channel_defaults(self):
        return {
            "BRIDGE_CHANNEL_TRANSPORT": "unix",
            "BRIDGE_CHANNEL_NAME": "kanbanboard-agent",
        }

    def test_create_if_absent_writes_full_entry(self):
        out = pbt.merge_mcp_json(
            None, "kanbanboard-agent", "/deploy/agent-webhook-bridge-channel.mjs",
            self._ssh_env(), self._channel_defaults(), resolve=_IDENTITY,
        )
        entry = out["mcpServers"]["kanbanboard-agent"]
        self.assertEqual(entry["command"], "node")
        self.assertEqual(entry["args"], ["/deploy/agent-webhook-bridge-channel.mjs"])
        self.assertEqual(entry["env"]["BRIDGE_TOOLS_SSH_TARGET"], "bridge-user@host-A")
        # Fresh seat: the channel defaults bootstrap a complete, working entry.
        self.assertEqual(entry["env"]["BRIDGE_CHANNEL_TRANSPORT"], "unix")
        self.assertEqual(entry["env"]["BRIDGE_CHANNEL_NAME"], "kanbanboard-agent")

    def test_existing_channel_transport_preserved(self):
        # An existing seat already running the documented _alternative_http_setup HTTP
        # live-wake fallback. A board-tools re-provision must NOT rewrite the channel
        # transport to "unix" (that would kill live-wake), but MUST set the tools target.
        existing = json.dumps({
            "mcpServers": {
                "kanbanboard-agent": {
                    "command": "node",
                    "args": ["/deploy/agent-webhook-bridge-channel.mjs"],
                    "env": {
                        "BRIDGE_CHANNEL_TRANSPORT": "http",
                        "BRIDGE_CHANNEL_NAME": "kanbanboard-agent",
                    },
                }
            }
        })
        out = pbt.merge_mcp_json(
            existing, "kanbanboard-agent", "/deploy/agent-webhook-bridge-channel.mjs",
            self._ssh_env(), self._channel_defaults(), resolve=_IDENTITY,
        )
        env = out["mcpServers"]["kanbanboard-agent"]["env"]
        self.assertEqual(env["BRIDGE_CHANNEL_TRANSPORT"], "http")
        self.assertEqual(env["BRIDGE_TOOLS_SSH_TARGET"], "bridge-user@host-A")

    def test_unparseable_raises(self):
        with self.assertRaises(ValueError):
            pbt.merge_mcp_json(
                "{ not json", "kanbanboard-agent", "/d/agent-webhook-bridge-channel.mjs",
                self._ssh_env(), self._channel_defaults(), resolve=_IDENTITY,
            )

    def test_foreign_server_name_refuses(self):
        existing = json.dumps({
            "mcpServers": {
                "kanbanboard-agent": {
                    "command": "node",
                    "args": ["/some/other/foreign-server.mjs"],
                    "env": {},
                }
            }
        })
        with self.assertRaises(ValueError):
            pbt.merge_mcp_json(
                existing, "kanbanboard-agent", "/d/agent-webhook-bridge-channel.mjs",
                self._ssh_env(), self._channel_defaults(), resolve=_IDENTITY,
            )

    def test_own_prior_entry_after_deploy_move_not_foreign(self):
        # Prior entry points at the OLD deploy path; basename still matches, so it is
        # recognized as our own (not foreign) and updated to the new path.
        existing = json.dumps({
            "mcpServers": {
                "kanbanboard-agent": {
                    "command": "node",
                    "args": ["/old/prod/checkout/agent-webhook-bridge-channel.mjs"],
                    "env": {"BRIDGE_CHANNEL_NAME": "kanbanboard-agent"},
                }
            }
        })
        out = pbt.merge_mcp_json(
            existing, "kanbanboard-agent", "/new/checkout/agent-webhook-bridge-channel.mjs",
            self._ssh_env(), self._channel_defaults(), resolve=_IDENTITY,
        )
        self.assertEqual(
            out["mcpServers"]["kanbanboard-agent"]["args"],
            ["/new/checkout/agent-webhook-bridge-channel.mjs"],
        )

    def test_preserves_unrelated_keys_and_servers(self):
        existing = json.dumps({
            "_comment": "keep me",
            "mcpServers": {
                "other-server": {"command": "node", "args": ["/x/other.mjs"]},
            },
        })
        out = pbt.merge_mcp_json(
            existing, "kanbanboard-agent", "/d/agent-webhook-bridge-channel.mjs",
            self._ssh_env(), self._channel_defaults(), resolve=_IDENTITY,
        )
        self.assertEqual(out["_comment"], "keep me")
        self.assertIn("other-server", out["mcpServers"])
        self.assertIn("kanbanboard-agent", out["mcpServers"])

    # --- M3 red-when-reverted case ---------------------------------------- #
    def test_reprovision_without_the_port_flag_removes_a_previously_set_port(self):
        # RED-when-reverted (update-only merge): `_PORT` is OPTIONAL, so it is written
        # only when --ssh-port is passed — and an update()-only merge cannot express "this
        # run has no port". A seat provisioned once with --ssh-port 2222 kept it forever
        # and the channel server spawned `ssh -p 2222` on every real call, against an
        # invocation that never mentioned a port.
        existing = json.dumps({"mcpServers": {"chan": {"command": "node", "args": ["/x/" + pbt.CHANNEL_MJS_BASENAME],
                              "env": {"BRIDGE_TOOLS_SSH_TARGET": "u@h", "BRIDGE_TOOLS_SSH_KEY": "/k",
                                      "BRIDGE_TOOLS_SSH_PORT": "2222"}}}})
        out = pbt.merge_mcp_json(
            existing, "chan", "/x/" + pbt.CHANNEL_MJS_BASENAME,
            {"BRIDGE_TOOLS_SSH_TARGET": "u@h", "BRIDGE_TOOLS_SSH_KEY": "/k"},
            resolve=_IDENTITY,
        )
        self.assertNotIn("BRIDGE_TOOLS_SSH_PORT", out["mcpServers"]["chan"]["env"])

    def test_a_port_the_run_DOES_declare_is_still_written(self):
        # The control for the case above: without it, a merge that deleted the whole
        # owned set unconditionally would pass.
        out = pbt.merge_mcp_json(
            None, "chan", "/x/" + pbt.CHANNEL_MJS_BASENAME,
            {"BRIDGE_TOOLS_SSH_TARGET": "u@h", "BRIDGE_TOOLS_SSH_KEY": "/k",
             "BRIDGE_TOOLS_SSH_PORT": "2222"},
            resolve=_IDENTITY,
        )
        self.assertEqual(out["mcpServers"]["chan"]["env"]["BRIDGE_TOOLS_SSH_PORT"], "2222")

    def test_the_owned_set_reconcile_leaves_seat_owned_channel_keys_alone(self):
        # The removal is scoped to SSH_TOOLS_KEYS: a channel var the seat owns must not be
        # collateral, or the fix re-mints the clobber the two env classes exist to prevent.
        existing = json.dumps({"mcpServers": {"chan": {"command": "node", "args": ["/x/" + pbt.CHANNEL_MJS_BASENAME],
                              "env": {"BRIDGE_TOOLS_SSH_PORT": "2222", "BRIDGE_CHANNEL_TRANSPORT": "http",
                                      "BRIDGE_CHANNEL_TOKEN": "keep-me"}}}})
        out = pbt.merge_mcp_json(
            existing, "chan", "/x/" + pbt.CHANNEL_MJS_BASENAME,
            {"BRIDGE_TOOLS_SSH_TARGET": "u@h", "BRIDGE_TOOLS_SSH_KEY": "/k"},
            {"BRIDGE_CHANNEL_TRANSPORT": "unix"},
            resolve=_IDENTITY,
        )
        env = out["mcpServers"]["chan"]["env"]
        self.assertNotIn("BRIDGE_TOOLS_SSH_PORT", env)
        self.assertEqual(env["BRIDGE_CHANNEL_TRANSPORT"], "http")
        self.assertEqual(env["BRIDGE_CHANNEL_TOKEN"], "keep-me")

    def test_http_to_ssh_reprovision_deletes_sibling_transport_keys(self):
        existing = json.dumps({
            "mcpServers": {
                "kanbanboard-agent": {
                    "command": "node",
                    "args": ["/deploy/agent-webhook-bridge-channel.mjs"],
                    "env": {
                        "BRIDGE_CHANNEL_NAME": "kanbanboard-agent",
                        "BRIDGE_CHANNEL_TOKEN": "keep-this-channel-bearer",
                        "BRIDGE_TOOLS_ENDPOINT": "http://127.0.0.1:8790/agent-tools/call",
                        "BRIDGE_TOOLS_TOKEN": "old-http-bearer",
                        "BRIDGE_TOOLS_TOKEN_FILE": "/secrets/old-tools-token",
                    },
                }
            }
        })
        out = pbt.merge_mcp_json(
            existing, "kanbanboard-agent", "/deploy/agent-webhook-bridge-channel.mjs",
            self._ssh_env(), self._channel_defaults(), resolve=_IDENTITY,
        )
        env = out["mcpServers"]["kanbanboard-agent"]["env"]
        self.assertEqual(env["BRIDGE_TOOLS_SSH_TARGET"], "bridge-user@host-A")
        self.assertEqual(env["BRIDGE_CHANNEL_TOKEN"], "keep-this-channel-bearer")
        self.assertNotIn("BRIDGE_TOOLS_ENDPOINT", env)
        self.assertNotIn("BRIDGE_TOOLS_TOKEN", env)
        self.assertNotIn("BRIDGE_TOOLS_TOKEN_FILE", env)


class KnownHostsAction(unittest.TestCase):
    # ssh-keyscan -H output lines carry HASHED hostspecs; the decision correlates by
    # KEY material, so plaintext existing entries are enough to exercise the logic.
    _SCAN_ECDSA_NEW = "|1|c2FsdA==|aGFzaA== ecdsa-sha2-nistp256 AAAAnewECDSAkey"
    _SCAN_ED25519 = "|1|c2FsdA==|aGFzaA== ssh-ed25519 AAAAed25519key"

    def test_fresh_seat_appends(self):
        self.assertEqual(
            pbt.resolve_known_hosts_action("", "host-A", None, [self._SCAN_ECDSA_NEW]),
            "append",
        )

    def test_new_keytype_appends(self):
        existing = "host-A ecdsa-sha2-nistp256 AAAAnewECDSAkey\n"
        self.assertEqual(
            pbt.resolve_known_hosts_action(existing, "host-A", None, [self._SCAN_ED25519]),
            "append",
        )

    def test_same_key_skips(self):
        existing = "host-A ecdsa-sha2-nistp256 AAAAnewECDSAkey\n"
        self.assertEqual(
            pbt.resolve_known_hosts_action(existing, "host-A", None, [self._SCAN_ECDSA_NEW]),
            "skip",
        )

    def test_loopback_same_key_skips(self):
        existing = "127.0.0.1 ecdsa-sha2-nistp256 AAAAnewECDSAkey\n"
        self.assertEqual(
            pbt.resolve_known_hosts_action(existing, "127.0.0.1", None, [self._SCAN_ECDSA_NEW]),
            "skip",
        )

    def test_nonstandard_port_matches_bracketed_host(self):
        existing = "[host-A]:2222 ecdsa-sha2-nistp256 AAAAnewECDSAkey\n"
        self.assertEqual(
            pbt.resolve_known_hosts_action(existing, "host-A", 2222, [self._SCAN_ECDSA_NEW]),
            "skip",
        )

    def test_empty_scan_raises(self):
        with self.assertRaises(ValueError):
            pbt.resolve_known_hosts_action("", "host-A", None, [])

    # --- AC-6 red-when-reverted case -------------------------------------- #
    def test_changed_host_key_refuses(self):
        # Same key type (ecdsa), DIFFERENT key — host identity changed / possible MITM.
        # Reverting the decision to blind-append makes this return "append" → RED.
        existing = "host-A ecdsa-sha2-nistp256 AAAAoldECDSAkey\n"
        self.assertEqual(
            pbt.resolve_known_hosts_action(existing, "host-A", None, [self._SCAN_ECDSA_NEW]),
            "refuse",
        )

    def test_hashed_existing_entry_matched(self):
        # A real hashed known_hosts line for "host-A" (salt+HMAC computed here) must be
        # recognized as the same host, so a matching scan skips.
        import base64 as _b64
        import hashlib as _h
        import hmac as _hm

        salt = b"sixteen-byte-slt"
        digest = _hm.new(salt, b"host-A", _h.sha1).digest()
        hostspec = "|1|" + _b64.b64encode(salt).decode() + "|" + _b64.b64encode(digest).decode()
        existing = f"{hostspec} ecdsa-sha2-nistp256 AAAAnewECDSAkey\n"
        self.assertEqual(
            pbt.resolve_known_hosts_action(existing, "host-A", None, [self._SCAN_ECDSA_NEW]),
            "skip",
        )


class SeedKnownHosts(unittest.TestCase):
    _PRESENT = "other-host ssh-ed25519 AAAAotherhostkey"
    _SCANNED = [
        "|1|c2FsdA==|aGFzaA== ecdsa-sha2-nistp256 AAAAecdsakey",
        "|1|c2FsdA==|aGFzaA== ssh-ed25519 AAAAed25519key",
    ]

    def _seed_over(self, existing: str) -> str:
        with tempfile.TemporaryDirectory() as home:
            path = os.path.join(home, ".ssh", "known_hosts")
            os.makedirs(os.path.dirname(path))
            with open(path, "w", encoding="utf-8") as fh:
                fh.write(existing)
            scan = subprocess.CompletedProcess([], 0, stdout="\n".join(self._SCANNED) + "\n", stderr="")
            with mock.patch.object(pbt, "_host_b_home", return_value=home), \
                 mock.patch.object(pbt.subprocess, "run", return_value=scan), \
                 mock.patch.object(pbt, "_print_scanned_fingerprints"), \
                 contextlib.redirect_stdout(io.StringIO()):
                pbt._seed_known_hosts("host-A", None)
            with open(path, encoding="utf-8") as fh:
                return fh.read()

    def test_each_host_key_gets_a_line_of_its_own_whatever_the_file_ends_with(self):
        scanned = "\n".join(self._SCANNED) + "\n"
        for name, existing, want in (
            ("no final newline", self._PRESENT, f"{self._PRESENT}\n{scanned}"),
            ("a final newline", f"{self._PRESENT}\n", f"{self._PRESENT}\n{scanned}"),
            ("an empty file", "", scanned),
        ):
            with self.subTest(name):
                self.assertEqual(want, self._seed_over(existing))


class AllowlistRegexes(unittest.TestCase):
    """What the three patterns accept and refuse. These cases do not run the tool: that each mode
    applies its pattern, to the whole value, is tested with that mode (`_unsafe_values`)."""

    # --- _AGENT_RE accept cases ------------------------------------------- #
    def test_agent_re_accepts_kanban_solo(self):
        self.assertIsNotNone(pbt._AGENT_RE.fullmatch("kanban-solo"))

    def test_agent_re_accepts_abc_123(self):
        self.assertIsNotNone(pbt._AGENT_RE.fullmatch("abc_123"))

    def test_agent_re_accepts_single_char(self):
        self.assertIsNotNone(pbt._AGENT_RE.fullmatch("x"))

    # --- _AGENT_RE reject cases ------------------------------------------- #
    def test_agent_re_rejects_semicolon(self):
        self.assertIsNone(pbt._AGENT_RE.fullmatch("foo;bar"))

    def test_agent_re_rejects_space(self):
        self.assertIsNone(pbt._AGENT_RE.fullmatch("a b"))

    def test_agent_re_rejects_empty(self):
        self.assertIsNone(pbt._AGENT_RE.fullmatch(""))

    def test_agent_re_rejects_trailing_newline(self):
        self.assertIsNone(pbt._AGENT_RE.fullmatch("kanban-solo\n"))

    # --- _ARTISAN_RE accept cases ----------------------------------------- #
    def test_artisan_re_accepts_absolute_path(self):
        self.assertIsNotNone(pbt._ARTISAN_RE.fullmatch("/opt/bridge/artisan"))

    def test_artisan_re_accepts_relative_name(self):
        self.assertIsNotNone(pbt._ARTISAN_RE.fullmatch("artisan"))

    def test_artisan_re_accepts_complex_path(self):
        self.assertIsNotNone(pbt._ARTISAN_RE.fullmatch("a-b_c./d"))

    # --- _ARTISAN_RE reject cases ----------------------------------------- #
    def test_artisan_re_rejects_semicolon(self):
        self.assertIsNone(pbt._ARTISAN_RE.fullmatch("/fo;o/artisan"))

    def test_artisan_re_rejects_space(self):
        self.assertIsNone(pbt._ARTISAN_RE.fullmatch("a b"))

    def test_artisan_re_rejects_trailing_newline(self):
        self.assertIsNone(pbt._ARTISAN_RE.fullmatch("/opt/bridge/artisan\n"))

    # --- _SSH_ACCOUNT_RE accept cases -------------------------------------- #
    def test_ssh_account_re_accepts_bridge_user(self):
        self.assertIsNotNone(pbt._SSH_ACCOUNT_RE.fullmatch("bridge-user"))

    def test_ssh_account_re_accepts_underscore_prefix(self):
        self.assertIsNotNone(pbt._SSH_ACCOUNT_RE.fullmatch("_svc"))

    def test_ssh_account_re_accepts_single_char(self):
        self.assertIsNotNone(pbt._SSH_ACCOUNT_RE.fullmatch("a"))

    # --- _SSH_ACCOUNT_RE reject cases -------------------------------------- #
    def test_ssh_account_re_rejects_parent_dir(self):
        self.assertIsNone(pbt._SSH_ACCOUNT_RE.fullmatch("../etc"))

    def test_ssh_account_re_rejects_path_slash(self):
        self.assertIsNone(pbt._SSH_ACCOUNT_RE.fullmatch("a/b"))

    def test_ssh_account_re_rejects_leading_digit(self):
        self.assertIsNone(pbt._SSH_ACCOUNT_RE.fullmatch("1abc"))

    def test_ssh_account_re_rejects_empty(self):
        self.assertIsNone(pbt._SSH_ACCOUNT_RE.fullmatch(""))

    def test_ssh_account_re_rejects_trailing_newline(self):
        self.assertIsNone(pbt._SSH_ACCOUNT_RE.fullmatch("bridge-user\n"))


class ChannelTransportDefault(unittest.TestCase):
    # RED-when-reverted: a bare `return "unix"` fails the "nt" case; a flip fails "posix".
    def test_windows_defaults_to_http(self):
        self.assertEqual(pbt.channel_transport_default("nt"), "http")

    def test_posix_defaults_to_unix(self):
        self.assertEqual(pbt.channel_transport_default("posix"), "unix")


class WindowsKeyAclDecision(unittest.TestCase):
    """AC-1: the pure SID-based refuse-if-broader decision over a parsed icacls ACL.

    Cannot run the icacls wiring on Linux (canon #9), so the DECISION is factored out
    and tested directly. The refuse cases are RED-when-reverted: a decision reverted to
    blind-"ok" turns every refuse case green.
    """

    _OWNER = "S-1-5-21-1111111111-2222222222-3333333333-1001"

    def test_owner_only_ok(self):
        aces = [(self._OWNER, {"R"})]
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "ok")

    def test_owner_plus_system_and_administrators_ok(self):
        # Win32-OpenSSH tolerates SYSTEM + Administrators — compatibility, not a hole.
        aces = [
            (self._OWNER, {"R"}),
            (pbt.SYSTEM_SID, {"F"}),
            (pbt.ADMINISTRATORS_SID, {"F"}),
        ]
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "ok")

    def test_owner_full_control_ok(self):
        aces = [(self._OWNER, {"F"})]
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "ok")

    # --- AC-1 refuse (RED-when-reverted) cases ---------------------------- #
    def test_users_readable_refuses(self):
        aces = [(self._OWNER, {"R"}), (pbt.USERS_SID, {"RX"})]
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "refuse")

    def test_everyone_readable_refuses(self):
        aces = [(self._OWNER, {"F"}), (pbt.EVERYONE_SID, {"R"})]
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "refuse")

    def test_broader_after_grant_refuses(self):
        # A foreign domain user with read survived the grant — the exact broader-after-grant
        # case AC-1's refuse-if-broader exists to close.
        foreign = "S-1-5-21-1111111111-2222222222-3333333333-1105"
        aces = [(self._OWNER, {"R"}), (foreign, {"R"})]
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "refuse")

    def test_authenticated_users_readable_refuses(self):
        aces = [(self._OWNER, {"R"}), (pbt.AUTHENTICATED_USERS_SID, {"M"})]
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "refuse")

    def test_write_only_non_owner_does_not_trip_read_gate(self):
        # A non-owner with WRITE-only (no read right) does not make the key READABLE;
        # the read gate is about disclosure. (Dir-writability is a separate decision.)
        other = "S-1-5-21-1111111111-2222222222-3333333333-1106"
        aces = [(self._OWNER, {"R"}), (other, {"W"})]
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "ok")

    # --- fail-closed-on-ambiguity refuse cases (RED-when-reverted) -------- #
    def test_empty_ace_list_refuses(self):
        # A vacuous accept over an empty/unparsed ACL cannot be certified safe.
        self.assertEqual(pbt.evaluate_key_acl_decision([], self._OWNER), "refuse")

    def test_non_allowed_hex_mask_token_refuses(self):
        # A non-allowed principal holding a rights token icacls rendered as a hex mask
        # (unknown to our classifier) might confer read — fail closed.
        other = "S-1-5-21-1111111111-2222222222-3333333333-1107"
        aces = [(self._OWNER, {"R"}), (other, {"0X1200A9"})]
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "refuse")

    def test_full_allowed_set_still_ok(self):
        # The exact ACL the hardening (/inheritance:r + /grant:r *SID:R) produces —
        # proves the fail-closed additions did not flip a legit accept.
        aces = [
            (self._OWNER, {"R"}),
            (pbt.SYSTEM_SID, {"F"}),
            (pbt.ADMINISTRATORS_SID, {"F"}),
        ]
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "ok")


class WindowsKeyDirDecision(unittest.TestCase):
    """aimla Minor: refuse a world/Users-WRITABLE .ssh directory."""

    _OWNER = "S-1-5-21-1111111111-2222222222-3333333333-1001"

    def test_owner_only_dir_ok(self):
        aces = [(self._OWNER, {"F"}), (pbt.SYSTEM_SID, {"F"})]
        self.assertEqual(pbt.evaluate_key_dir_decision(aces, self._OWNER), "ok")

    def test_users_read_only_dir_ok(self):
        # Users with READ (no write) on the dir is not the swap-the-key exposure.
        aces = [(self._OWNER, {"F"}), (pbt.USERS_SID, {"RX"})]
        self.assertEqual(pbt.evaluate_key_dir_decision(aces, self._OWNER), "ok")

    # --- RED-when-reverted refuse cases ----------------------------------- #
    def test_users_writable_dir_refuses(self):
        aces = [(self._OWNER, {"F"}), (pbt.USERS_SID, {"W"})]
        self.assertEqual(pbt.evaluate_key_dir_decision(aces, self._OWNER), "refuse")

    def test_everyone_writable_dir_refuses(self):
        aces = [(self._OWNER, {"F"}), (pbt.EVERYONE_SID, {"M"})]
        self.assertEqual(pbt.evaluate_key_dir_decision(aces, self._OWNER), "refuse")

    def test_untrusted_writer_hex_mask_token_refuses(self):
        # An untrusted writer holding an unknown hex-mask token might confer write —
        # fail closed (write-side sibling of the key-decision unknown-token hardening).
        aces = [(self._OWNER, {"F"}), (pbt.USERS_SID, {"0X1301BF"})]
        self.assertEqual(pbt.evaluate_key_dir_decision(aces, self._OWNER), "refuse")


class ParseIcaclsAces(unittest.TestCase):
    """Parse real-shaped `icacls <path>` output into (sid, rights) — the impure/pure seam.

    Uses a name->SID resolver that mirrors _make_name_to_sid (well-known + owner; unknown
    keeps the raw name so the decision fails closed).
    """

    _OWNER = "S-1-5-21-1111111111-2222222222-3333333333-1001"
    _PATH = r"C:\Users\me\.ssh\kanban-solo-board-tools"

    def _resolver(self):
        return pbt._make_name_to_sid(r"DESKTOP-ABC\me", self._OWNER)

    def test_parses_owner_only_grant(self):
        out = (
            self._PATH + r" DESKTOP-ABC\me:(R)" + "\n"
            "\n"
            "Successfully processed 1 files; Failed processing 0 files.\n"
        )
        aces = pbt.parse_icacls_aces(out, self._PATH, self._resolver())
        self.assertEqual(aces, [(self._OWNER, {"R"})])
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "ok")

    def test_parses_multi_ace_with_inheritance_flags(self):
        # SYSTEM/Administrators carry (I)(F) inherited groups; the flag tokens (I) must
        # NOT be read as a right. A stray Users:(RX) must make the whole ACL refuse.
        out = (
            self._PATH + r" DESKTOP-ABC\me:(R)" + "\n"
            r"                     NT AUTHORITY\SYSTEM:(I)(F)" + "\n"
            r"                     BUILTIN\Administrators:(I)(F)" + "\n"
            r"                     BUILTIN\Users:(I)(RX)" + "\n"
            "\n"
            "Successfully processed 1 files; Failed processing 0 files.\n"
        )
        aces = pbt.parse_icacls_aces(out, self._PATH, self._resolver())
        by_sid = dict(aces)
        self.assertEqual(by_sid[self._OWNER], {"R"})
        self.assertEqual(by_sid[pbt.SYSTEM_SID], {"F"})  # (I) dropped
        self.assertEqual(by_sid[pbt.USERS_SID], {"RX"})
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "refuse")

    def test_unresolvable_principal_kept_raw_and_fails_closed(self):
        out = (
            self._PATH + r" DESKTOP-ABC\me:(R)" + "\n"
            r"                     DESKTOP-ABC\attacker:(R)" + "\n"
        )
        aces = pbt.parse_icacls_aces(out, self._PATH, self._resolver())
        # The unknown principal keeps its raw name (not a tolerated SID) -> refuse.
        self.assertIn((r"DESKTOP-ABC\attacker", {"R"}), aces)
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "refuse")

    def test_raw_sid_principal_passed_through(self):
        # icacls prints an unresolvable principal as its bare SID string; parse it as one.
        out = self._PATH + " " + pbt.SYSTEM_SID + ":(F)\n"
        aces = pbt.parse_icacls_aces(out, self._PATH, self._resolver())
        self.assertEqual(aces, [(pbt.SYSTEM_SID, {"F"})])


class NameToSidResolver(unittest.TestCase):
    _OWNER = "S-1-5-21-1111111111-2222222222-3333333333-1001"

    def test_owner_name_maps_to_owner_sid(self):
        r = pbt._make_name_to_sid(r"DESKTOP-ABC\me", self._OWNER)
        self.assertEqual(r(r"DESKTOP-ABC\me"), self._OWNER)

    def test_well_known_names_map_to_fixed_sids(self):
        r = pbt._make_name_to_sid(r"DESKTOP-ABC\me", self._OWNER)
        self.assertEqual(r(r"NT AUTHORITY\SYSTEM"), pbt.SYSTEM_SID)
        self.assertEqual(r(r"BUILTIN\Administrators"), pbt.ADMINISTRATORS_SID)
        self.assertEqual(r("Everyone"), pbt.EVERYONE_SID)

    def test_unknown_name_kept_raw(self):
        r = pbt._make_name_to_sid(r"DESKTOP-ABC\me", self._OWNER)
        self.assertEqual(r(r"DESKTOP-ABC\someone-else"), r"DESKTOP-ABC\someone-else")

    def test_raw_sid_passed_through(self):
        r = pbt._make_name_to_sid(None, self._OWNER)
        self.assertEqual(r("S-1-5-32-544"), "S-1-5-32-544")

    def test_owner_case_asymmetry_whoami_lower_icacls_upper(self):
        # whoami prints the account LOWERCASE (`pc\user`); icacls prints it UPPERCASE
        # (`PC\user`). _make_name_to_sid folds BOTH sides with .upper() so the owner
        # substitution survives that asymmetry. RED-when-reverted: drop either .upper()
        # and the icacls-cased owner no longer maps to owner_sid — it is kept raw, so the
        # ACL decision sees an "untrusted reader" holding R and refuses the real owner.
        r = pbt._make_name_to_sid(r"desktop-abc\me", self._OWNER)  # whoami-cased (lower)
        self.assertEqual(r(r"DESKTOP-ABC\me"), self._OWNER)        # icacls-cased (upper)
        aces = [(r(r"DESKTOP-ABC\me"), {"R"})]
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "ok")


class SelfCert(unittest.TestCase):
    """--self-cert must certify the ROUND-TRIP, not just that stdout is JSON.

    An error envelope returned at a non-zero exit code is a FAILED probe; the
    pre-fix code parsed it as JSON and printed OK, so the check could not fail.
    RED-when-reverted: drop the returncode / ok / error gate and the error-envelope
    cases below stop raising SystemExit.
    """

    # card#11283: the first round-trip asks `served_tools`; a scoped agent's answer, so the
    # cases below keep certifying the board_my_cards round-trip they were written for.
    SERVED = json.dumps({"ok": True, "op": "served_tools", "agent": "me", "served": ["board_my_cards", "ci_await", "ci_await_cancel"]})

    def _run(self, stdout, returncode):
        completed = mock.Mock(stdout=stdout, stderr="", returncode=returncode)
        served = mock.Mock(stdout=self.SERVED, stderr="", returncode=0)

        def answer(cmd, *a, **kw):
            return served if '"op"' in kw.get("input", "") else completed

        with mock.patch.object(pbt.subprocess, "run", side_effect=answer):
            return pbt._self_cert("agent@host", None, None)

    def _run_seq(self, answers):
        """Each ssh round-trip answers the next (stdout, returncode); returns the bodies sent."""
        procs = [mock.Mock(stdout=o, stderr="", returncode=r) for o, r in answers]
        with mock.patch.object(pbt.subprocess, "run", side_effect=procs) as run:
            pbt._self_cert("agent@host", None, None)
        return [json.loads(c.kwargs["input"]) for c in run.call_args_list]

    def test_a_current_bridge_is_asked_served_tools_then_certified_with_a_served_tool(self):
        # card#11283: a scope-less (CI-only) agent is refused board_my_cards, so the certifying
        # call is chosen from what the bridge says it serves.
        sent = self._run_seq([
            (json.dumps({"ok": True, "op": "served_tools", "agent": "impl", "served": ["ci_await", "ci_await_cancel"]}), 0),
            (json.dumps({"ok": True, "tool": "ci_await_cancel", "result": {"cancelled": False}}), 0),
        ])
        self.assertEqual(sent[0], {"op": "served_tools"})
        self.assertEqual(sent[1]["tool"], "ci_await_cancel")
        self.assertEqual(sent[1]["caller"], "self-cert")
        self.assertEqual(sent[1]["args"], {"repo": "bridge-probe/no-such-repo", "head_sha": "0" * 40})

    def test_a_scoped_agent_is_certified_with_board_my_cards(self):
        sent = self._run_seq([
            (json.dumps({"ok": True, "op": "served_tools", "agent": "pm", "served": ["board_my_cards", "ci_await"]}), 0),
            (json.dumps({"ok": True, "tool": "board_my_cards", "result": {}}), 0),
        ])
        self.assertEqual(sent[1]["tool"], "board_my_cards")

    def test_a_bridge_that_predates_served_tools_falls_back_to_board_my_cards(self):
        for old in (
            {"ok": False, "error": "unknown client-update `op` \"served_tools\" — this bridge serves client_manifest"},
            # What a bridge without the served_tools door answers: no `reason`.
            {"ok": False, "error": "request must carry a non-empty `tool`"},
            # With a `reason`: accepted, though it cannot arrive from a served_tools ask — every
            # bridge that sends that reason routes an `op` body to the door.
            {"ok": False, "error": "request must carry a non-empty `tool`", "reason": "bad_request"},
        ):
            with self.subTest(answer=old):
                sent = self._run_seq([(json.dumps(old), 1), (json.dumps({"ok": True, "result": {}}), 0)])
                self.assertEqual(sent[1]["tool"], "board_my_cards")

    def test_a_closed_door_is_never_read_as_an_old_bridge(self):
        with self.assertRaises(SystemExit):
            self._run_seq([(json.dumps({"ok": False, "error": "unknown client-update `op` (a door_closed answer whose text looks old)", "reason": "door_closed"}), 2)])

    def test_an_agent_served_nothing_fails_without_a_second_call(self):
        with self.assertRaises(SystemExit):
            self._run_seq([(json.dumps({"ok": True, "op": "served_tools", "agent": "x", "served": []}), 0)])

    def test_error_envelope_at_nonzero_exit_fails(self):
        with self.assertRaises(SystemExit):
            self._run(json.dumps({"ok": False, "error": "unknown agent"}), 2)

    def test_ok_false_at_exit_zero_fails(self):
        with self.assertRaises(SystemExit):
            self._run(json.dumps({"ok": False}), 0)

    def test_nonempty_error_at_exit_zero_fails(self):
        with self.assertRaises(SystemExit):
            self._run(json.dumps({"error": "boom"}), 0)

    def test_the_probe_declares_itself_a_self_certification(self):
        # card#10567 B4: without `caller`, the bridge's fleet ledger would record this probe as the
        # seat's own channel server — with no version — over what the seat reported.
        completed = mock.Mock(stdout=json.dumps({"ok": True}), stderr="", returncode=0)
        served = mock.Mock(stdout=self.SERVED, stderr="", returncode=0)
        with mock.patch.object(pbt.subprocess, "run", side_effect=[served, completed]) as run:
            pbt._self_cert("agent@host", None, None)
        body = json.loads(run.call_args.kwargs["input"])
        self.assertEqual(body["caller"], "self-cert")
        self.assertEqual(body["tool"], "board_my_cards")

    def test_parseable_json_at_nonzero_exit_fails(self):
        # A well-formed envelope with no ok/error keys but a non-zero exit is still
        # a failed round-trip — the returncode gate alone must catch the exit-2 case.
        with self.assertRaises(SystemExit):
            self._run(json.dumps({"cards": []}), 2)

    def test_unparseable_stdout_fails(self):
        with self.assertRaises(SystemExit):
            self._run("not json", 0)

    def test_bare_list_at_exit_zero_fails(self):
        # A real board_my_cards envelope is always a dict; a bare list is parseable
        # JSON but not a valid envelope, so it must not certify.
        with self.assertRaises(SystemExit):
            self._run(json.dumps([]), 0)

    def test_json_string_at_exit_zero_fails(self):
        with self.assertRaises(SystemExit):
            self._run(json.dumps("ok"), 0)

    def test_json_number_at_exit_zero_fails(self):
        with self.assertRaises(SystemExit):
            self._run(json.dumps(0), 0)

    def test_success_envelope_passes(self):
        self.assertEqual(
            self._run(json.dumps({"ok": True, "cards": []}), 0), 0
        )

    def test_ok_absent_error_empty_at_exit_zero_passes(self):
        # No ok/error keys, clean exit -> the pre-fix "parseable envelope" pass holds.
        self.assertEqual(self._run(json.dumps({"cards": []}), 0), 0)


class LocaleIndependentSidResolution(unittest.TestCase):
    """card#5053: the ACL decision is locale-independent — a LOCALIZED Windows prints its
    well-known accounts under localized names (de-DE `Benutzer`/`Administratoren`), which the
    en-US name table never matched, so a legitimate ACL was spuriously REFUSED. The OS lookup
    (a LookupAccountName-equivalent, mocked here) resolves those localized names to their fixed
    well-known SIDs, so the SID-pinned decision accepts the legit ACL while still failing closed.
    """

    _OWNER = "S-1-5-21-1111111111-2222222222-3333333333-1001"
    _PATH = r"C:\Users\me\.ssh\kanban-solo-board-tools"

    # A de-DE Windows: icacls prints these localized names; the LSA (mocked) still maps them
    # to the invariant well-known SIDs. `SYSTEM` happens to be un-localized; the BUILTIN group
    # and the domain qualifier are localized (`VORDEFINIERT` = "BUILTIN", `NT-AUTORITÄT`).
    _DE = {
        r"VORDEFINIERT\Administratoren": pbt.ADMINISTRATORS_SID,
        r"NT-AUTORITÄT\SYSTEM": pbt.SYSTEM_SID,
        r"VORDEFINIERT\Benutzer": pbt.USERS_SID,
    }

    def _de_lookup(self, calls=None):
        def lookup(principal):
            if calls is not None:
                calls.append(principal)
            return self._DE.get(principal)
        return lookup

    def _resolver(self, os_lookup):
        return pbt._make_name_to_sid(r"PC\me", self._OWNER, os_lookup=os_lookup)

    def test_localized_legit_acl_accepted(self):
        # owner + localized Administrators + localized SYSTEM — the exact tolerated set, but
        # under de-DE names. RED-when-reverted: revert _make_name_to_sid to the en-US table
        # only and the localized names stay raw (untrusted readers) -> the decision REFUSES.
        out = (
            self._PATH + r" PC\me:(R)" + "\n"
            r"                     VORDEFINIERT\Administratoren:(I)(F)" + "\n"
            r"                     NT-AUTORITÄT\SYSTEM:(I)(F)" + "\n"
            "\n"
            "Successfully processed 1 files; Failed processing 0 files.\n"
        )
        aces = pbt.parse_icacls_aces(out, self._PATH, self._resolver(self._de_lookup()))
        by_sid = dict(aces)
        self.assertEqual(by_sid[pbt.ADMINISTRATORS_SID], {"F"})
        self.assertEqual(by_sid[pbt.SYSTEM_SID], {"F"})
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "ok")

    def test_localized_users_reader_still_refuses(self):
        # Fail-closed preserved: a genuinely-broad ACL (localized `Benutzer` = Users, readable)
        # resolves to USERS_SID and is NOT in the tolerated set -> refuse, even though we could
        # resolve the localized name. Locale independence does not soften the decision.
        out = (
            self._PATH + r" PC\me:(R)" + "\n"
            r"                     VORDEFINIERT\Benutzer:(I)(RX)" + "\n"
        )
        aces = pbt.parse_icacls_aces(out, self._PATH, self._resolver(self._de_lookup()))
        self.assertIn((pbt.USERS_SID, {"RX"}), aces)
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "refuse")

    def test_unresolvable_localized_principal_refuses(self):
        # The OS lookup cannot resolve the name and it is absent from the en-US fallback ->
        # kept raw -> untrusted reader -> refuse (fail closed on an unknown principal).
        out = (
            self._PATH + r" PC\me:(R)" + "\n"
            r"                     PC\Angreifer:(R)" + "\n"
        )
        aces = pbt.parse_icacls_aces(out, self._PATH, self._resolver(lambda _p: None))
        self.assertIn((r"PC\Angreifer", {"R"}), aces)
        self.assertEqual(pbt.evaluate_key_acl_decision(aces, self._OWNER), "refuse")

    def test_os_lookup_is_authoritative_over_en_us_table(self):
        # A resolver whose OS lookup returns a SID resolves via that lookup — the authoritative,
        # locale-independent path — for a name the en-US table does not carry.
        r = self._resolver(self._de_lookup())
        self.assertEqual(r(r"VORDEFINIERT\Administratoren"), pbt.ADMINISTRATORS_SID)

    def test_en_us_table_is_harmless_offline_fallback(self):
        # OS lookup unavailable (returns None) -> the invariant en-US name table still resolves
        # well-known accounts, preserving the pre-existing en-US behavior with no OS dependency.
        r = self._resolver(lambda _p: None)
        self.assertEqual(r(r"NT AUTHORITY\SYSTEM"), pbt.SYSTEM_SID)
        self.assertEqual(r(r"BUILTIN\Administrators"), pbt.ADMINISTRATORS_SID)

    def test_resolution_is_cached_per_principal(self):
        # A repeated principal costs exactly one OS lookup (a subprocess on Windows).
        calls = []
        r = self._resolver(self._de_lookup(calls))
        r(r"VORDEFINIERT\Benutzer")
        r(r"VORDEFINIERT\Benutzer")
        self.assertEqual(calls, [r"VORDEFINIERT\Benutzer"])

    def test_owner_short_circuits_before_os_lookup(self):
        # The owner (authoritative from whoami) never hits the OS lookup.
        calls = []
        r = self._resolver(self._de_lookup(calls))
        self.assertEqual(r(r"PC\me"), self._OWNER)
        self.assertEqual(calls, [])

    def test_lookup_account_sid_is_noop_off_windows(self):
        # On this (non-nt) host the real lookup must not shell out and returns None
        # deterministically, so the decision path is exercisable without Windows.
        self.assertIsNone(pbt._lookup_account_sid(r"BUILTIN\Users"))


class NpmInvocation(unittest.TestCase):
    def test_windows_routes_npm_through_cmd(self):
        # npm is npm.cmd on Windows; CreateProcess can't launch it by bare name — must go via cmd.exe.
        self.assertEqual(pbt._npm_argv(["ci"], os_name="nt"), ["cmd", "/c", "npm", "ci"])

    def test_posix_invokes_npm_directly(self):
        self.assertEqual(pbt._npm_argv(["ci"], os_name="posix"), ["npm", "ci"])

    def test_missing_npm_reported_as_invocation_not_connectivity(self):
        with mock.patch.object(pbt.subprocess, "run", side_effect=FileNotFoundError()):
            with self.assertRaises(SystemExit) as cm:
                pbt._npm_ci("/tmp/does-not-matter")
        msg = str(cm.exception).lower()
        self.assertIn("not found", msg)
        # RED against the old mislabel, which told the operator to "Fix connectivity/proxy".
        # The new message names connectivity only to negate it ("not a connectivity failure"),
        # so match the actual mislabel directive rather than the bare word.
        self.assertNotIn("fix connectivity", msg)

    def test_npm_ci_nonzero_exit_reports_ci_failure(self):
        with mock.patch.object(pbt.subprocess, "run",
                               side_effect=pbt.subprocess.CalledProcessError(1, "npm ci")):
            with self.assertRaises(SystemExit) as cm:
                pbt._npm_ci("/tmp/does-not-matter")
        self.assertIn("npm ci", str(cm.exception))


class NoAccountLevelSshdHardening(unittest.TestCase):
    """Card 5091 (USER-FOUND, security): `--role a` must NOT disable PasswordAuthentication
    (or otherwise harden sshd) at the ACCOUNT level. The ssh-account routinely doubles as the
    operator's interactive login, so a `Match User <acct> { PasswordAuthentication no }` drop-in
    plus a forced-command-only authorized_keys leaves no interactive path — operator lockout.
    The forced-command authorized_keys entry is the sole board-tools security boundary; the
    account-level drop-in added no boundary it does not already impose. Reverting (re-adding the
    drop-in) turns these RED.
    """

    _SRC = os.path.join(_HERE, "provision-board-tools.py")

    def test_no_write_sshd_dropin_symbol(self):
        self.assertFalse(
            hasattr(pbt, "_write_sshd_dropin"),
            "the account-level sshd drop-in (operator-lockout, card 5091) must not return",
        )

    def test_source_never_writes_the_sshd_dropin(self):
        # The lockout mechanism was a drop-in written to /etc/ssh/sshd_config.d/<acct>-board-tools.conf.
        # Guarding the write PATH (not the concept) keeps the test precise: it stays green while the
        # fix is documented in prose, and goes red only if the drop-in write actually returns.
        with open(self._SRC, encoding="utf-8") as fh:
            src = fh.read()
        self.assertNotIn(
            "sshd_config.d",
            src,
            "provisioning must not write an sshd drop-in — that is the card-5091 lockout path",
        )


class BuildForcedCommand(unittest.TestCase):
    """Card 5092: the forced command carries a KEY-scoped hard timeout so a hung key-holder
    is bounded at the command level (the one bound that survives on a shared operator login,
    after card 5091 retired the account-level sshd idle backstop)."""

    _ARTISAN = "/opt/bridge/artisan"

    def test_default_timeout_wraps_the_command(self):
        line = pbt.build_forced_command("me", self._ARTISAN, pbt.DEFAULT_FORCED_COMMAND_TIMEOUT)
        # red-when-reverted: dropping the wrapper removes `timeout` from the pinned command.
        self.assertIn(
            f'command="timeout -k 10 {pbt.DEFAULT_FORCED_COMMAND_TIMEOUT} php {self._ARTISAN} '
            'bridge:tools-call --agent=me"',
            line,
        )

    def test_options_preserved(self):
        line = pbt.build_forced_command("me", self._ARTISAN, 300)
        self.assertTrue(line.endswith(",no-pty,no-agent-forwarding,no-X11-forwarding,no-port-forwarding"))

    def test_guard_substring_intact_for_idempotency(self):
        # run_role_a's idempotency guard matches on this substring — the timeout prefix must
        # not break it, or a re-run would fail to detect an existing pinned line.
        line = pbt.build_forced_command("me", self._ARTISAN, 300)
        self.assertIn('bridge:tools-call --agent=me"', line)

    def test_zero_disables_the_wrapper(self):
        line = pbt.build_forced_command("me", self._ARTISAN, 0)
        self.assertNotIn("timeout", line)
        self.assertIn(f'command="php {self._ARTISAN} bridge:tools-call --agent=me"', line)

    def test_custom_timeout_value(self):
        line = pbt.build_forced_command("agent-1", self._ARTISAN, 45)
        self.assertIn("timeout -k 10 45 php", line)


def _fake_deploy(lines):
    """Stand in for `_deploy_snapshot` and RETURN WHAT IT WOULD RETURN.

    The real one answers True iff it wrote the connector this run, and `run_role_b` gates
    the activation block on that answer, so a stub returning `None` (or, worse, a bare
    `Mock`'s truthy sentinel) makes every caller's gate a different gate from production's.
    Faking the retention lines IS faking a replacement, hence `bool(lines)`.
    """
    for line in lines:
        print(line)
    return bool(lines)


class RoleBHostBLeg(unittest.TestCase):
    """card#8972: `--role b` mutates the seat's own state. Three of those mutations were
    unsafe, and each of the cases below goes RED when its fix is reverted:

      1. `--ssh-key` DIVERGED from the key the leg used: the key path was derived from
         `--agent` and the FLAG's value was recorded as BRIDGE_TOOLS_SSH_KEY with no
         compare, so the seat could be handed a config pointing at a key nothing pinned.
      2. `.mcp.json` was written in place (`open(mcp_path, "w")` + `json.dump`), so any
         failure mid-serialise left the seat's live channel config TRUNCATED.
      3. see StaleSnapshotRetention below.
    """

    @classmethod
    def setUpClass(cls):
        if _SSH_KEYGEN is None:  # pragma: no cover
            raise unittest.SkipTest("ssh-keygen not on PATH (banner printed at import)")
        _KeyFixtures.build()

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.home = os.path.join(self.tmp.name, "home")
        self.project = os.path.join(self.tmp.name, "project")
        os.makedirs(os.path.join(self.home, ".ssh"))
        os.makedirs(self.project)
        self.mcp_path = os.path.join(self.project, ".mcp.json")

    def _write_pair(self, key_path, source=None, pub_from=None):
        """A REAL key pair already on disk (the shape of what `--ssh-key` may name).

        `pub_from` installs a DIFFERENT key's public half beside this private one — two
        files that both exist and are both well-formed, and are not one pair.
        """
        source = source or _KeyFixtures.plain
        shutil.copyfile(source, key_path)
        os.chmod(key_path, 0o600)
        shutil.copyfile((pub_from or source) + ".pub", key_path + ".pub")
        return key_path

    def _keygen_stub(self):
        """Stands in for ssh-keygen: materialises the pair it would have generated."""
        def _keygen(agent, key_path):
            self._write_pair(key_path)
        return _keygen

    def _run(self, extra_argv=(), keygen=None, deploy_prints=(), bootstrap_changes=False, bootstrap=None):
        argv = [
            "--role", "b", "--agent", "kanban-solo",
            "--ssh-target", "bridge@127.0.0.1",
            "--project-dir", self.project,
            "--channel-name", "kanbanboard-agent",
            *extra_argv,
        ]
        args = pbt.build_parser().parse_args(argv)
        buf = io.StringIO()
        # The post-certify bootstrap is stubbed here (this class tests the host-B leg and WHEN it
        # bootstraps; `BootstrapClientEntryPoint` tests what the bootstrap does). `self.bootstraps`
        # records each call; `bootstrap` replaces the stub's side effect.
        self.bootstraps = []
        with mock.patch.object(pbt, "_host_b_home", return_value=self.home), \
             mock.patch.object(pbt, "_keygen", side_effect=keygen or self._keygen_stub()), \
             mock.patch.object(pbt, "_deploy_snapshot",
                               side_effect=lambda _d: _fake_deploy(deploy_prints)), \
             mock.patch.object(pbt, "_seed_known_hosts"), \
             mock.patch.object(pbt, "_bootstrap_after_certify",
                               side_effect=bootstrap or (lambda *a: self.bootstraps.append(a) or bootstrap_changes)), \
             contextlib.redirect_stdout(buf):
            rc = pbt.run_role_b(args)
        return rc, buf.getvalue()

    def _recorded_env(self):
        with open(self.mcp_path, encoding="utf-8") as fh:
            return json.load(fh)["mcpServers"]["kanbanboard-agent"]["env"]

    def _backups(self):
        return sorted(n for n in os.listdir(self.project) if n.startswith(".mcp.json.bak-"))

    def test_an_unsafe_agent_name_is_refused(self):
        _assert_unsafe_agents_refused(self, self._run)

    def test_an_http_channel_without_a_token_is_named_as_not_working_yet(self):
        with mock.patch.object(pbt, "channel_transport_default", return_value="http"):
            _, fresh = self._run()
        self.assertIn("note: live events are off for this seat: its http channel needs a token", fresh)
        self.assertLess(fresh.index("channel.auth.token_path"), fresh.index("BRIDGE_CHANNEL_TOKEN in `.mcp.json`"))

        with open(self.mcp_path, encoding="utf-8") as fh:
            doc = json.load(fh)
        doc["mcpServers"]["kanbanboard-agent"]["env"]["BRIDGE_CHANNEL_TOKEN"] = "made-up-token"
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            json.dump(doc, fh)
        _, with_token = self._run()
        self.assertNotIn("live events are off", with_token)
        self.assertNotIn("made-up-token", with_token)

    def test_a_unix_channel_needs_no_token(self):
        with mock.patch.object(pbt, "channel_transport_default", return_value="unix"):
            _, out = self._run()
        self.assertNotIn("live events are off", out)

    # --- 1. --ssh-key names the key that is actually used ------------------- #

    def test_ssh_key_pointing_at_a_missing_key_refuses_naming_both_paths(self):
        # RED-when-reverted: pre-fix this ran to completion, generating + pinning
        # ~/.ssh/kanban-solo-board-tools while recording the flag's path.
        ghost = os.path.join(self.tmp.name, "not-there")
        with self.assertRaises(SystemExit) as cm:
            self._run(["--ssh-key", ghost])
        msg = str(cm.exception)
        self.assertIn(ghost, msg)                                              # the given path
        self.assertIn(os.path.join(self.home, ".ssh", "kanban-solo-board-tools"), msg)  # the default
        self.assertIn("EXISTING", msg)
        self.assertFalse(os.path.exists(self.mcp_path), ".mcp.json must not be written on refusal")

    def test_ssh_key_naming_an_existing_pair_is_used_verbatim_and_never_regenerated(self):
        given = self._write_pair(os.path.join(self.tmp.name, "operator-key"))
        keygen = mock.Mock()
        rc, out = self._run(["--ssh-key", given], keygen=keygen)
        self.assertEqual(rc, 0)
        keygen.assert_not_called()
        self.assertEqual(self._recorded_env()["BRIDGE_TOOLS_SSH_KEY"], given)
        # The same path reaches the same-box handoff marker the samebox wrapper parses.
        self.assertIn(
            "Same-box: hand this path to `--role a --pubkey-from`:\n  " + given + ".pub", out
        )
        self.assertFalse(
            os.path.exists(os.path.join(self.home, ".ssh", "kanban-solo-board-tools")),
            "no key may be generated when --ssh-key names one",
        )

    def test_without_the_flag_the_recorded_key_is_the_derived_one(self):
        rc, out = self._run()
        self.assertEqual(rc, 0)
        derived = os.path.join(self.home, ".ssh", "kanban-solo-board-tools")
        self.assertEqual(self._recorded_env()["BRIDGE_TOOLS_SSH_KEY"], derived)
        self.assertIn("Same-box: hand this path to `--role a --pubkey-from`:\n  " + derived + ".pub", out)

    # --- a seat bootstrapped onto its client root keeps it (design review r3-M1) --- #

    def _write_bootstrapped_mcp(self, create=True):
        entry = os.path.join(self.tmp.name, "data", "agent-webhook-bridge", "client", "kanbanboard-agent", "entry.mjs")
        if create:
            os.makedirs(os.path.dirname(entry), exist_ok=True)
            open(entry, "w").close()
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {"kanbanboard-agent": {
                "command": "node", "args": [entry],
                "env": {"BRIDGE_TOOLS_SSH_TARGET": "bridge@127.0.0.1", "BRIDGE_CHANNEL_TRANSPORT": "unix",
                        "BRIDGE_CHANNEL_NAME": "kanbanboard-agent"},
            }}}, fh)
        return entry

    def test_a_re_run_on_a_bootstrapped_seat_refreshes_the_transport_and_keeps_its_client(self):
        # RED-when-reverted: the merge refused `entry.mjs` as a foreign server, so the re-run could not
        # refresh the port at all; and a merge that merely accepted it re-pointed the seat at a freshly
        # deployed legacy snapshot, off the update path.
        entry = self._write_bootstrapped_mcp()
        deployed = []
        with mock.patch.object(pbt, "_deploy_snapshot", side_effect=lambda d: deployed.append(d) or True):
            argv = ["--role", "b", "--agent", "kanban-solo", "--ssh-target", "bridge@127.0.0.1",
                    "--project-dir", self.project, "--channel-name", "kanbanboard-agent", "--ssh-port", "2222"]
            args = pbt.build_parser().parse_args(argv)
            buf = io.StringIO()
            with mock.patch.object(pbt, "_host_b_home", return_value=self.home), \
                 mock.patch.object(pbt, "_keygen", side_effect=self._keygen_stub()), \
                 mock.patch.object(pbt, "_seed_known_hosts"), \
                 contextlib.redirect_stdout(buf):
                rc = pbt.run_role_b(args)
        self.assertEqual(rc, 0)
        self.assertEqual(deployed, [], "no legacy snapshot is deployed onto a bootstrapped seat")
        with open(self.mcp_path, encoding="utf-8") as fh:
            recorded = json.load(fh)["mcpServers"]["kanbanboard-agent"]
        self.assertEqual(recorded["args"], [entry])
        self.assertEqual(recorded["env"]["BRIDGE_TOOLS_SSH_PORT"], "2222")
        self.assertIn("runs its bootstrapped client", buf.getvalue())

    def test_a_re_run_on_a_seat_whose_bootstrapped_entry_is_gone_deploys_the_snapshot_and_says_so(self):
        # Review r2: refusing here was a dead end for a seat whose root is gone AND whose transport is
        # what this run changes (--bootstrap-client asks the old, recorded door).
        self._write_bootstrapped_mcp(create=False)
        rc, out = self._run(["--ssh-target", "bridge@127.0.0.2"], deploy_prints=["deployed"])
        self.assertEqual(rc, 0)
        with open(self.mcp_path, encoding="utf-8") as fh:
            recorded = json.load(fh)["mcpServers"]["kanbanboard-agent"]
        self.assertEqual(recorded["args"], [os.path.join(self.project, ".channel-server", pbt.CHANNEL_MJS_BASENAME)])
        self.assertEqual(recorded["env"]["BRIDGE_TOOLS_SSH_TARGET"], "bridge@127.0.0.2")
        self.assertIn("will NOT update itself", out)
        self.assertIn("--bootstrap-client", out)

    def test_a_recorded_entry_this_run_cannot_resolve_is_kept_not_replaced(self):
        # Review r3: `${…}` is expanded by Claude Code at launch, so absence is not established here.
        entry = "${AWB_UNSEEN}/agent-webhook-bridge/client/kanbanboard-agent/entry.mjs"
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {"kanbanboard-agent": {"command": "node", "args": [entry],
                       "env": {"BRIDGE_TOOLS_SSH_TARGET": "bridge@127.0.0.1"}}}}, fh)
        deployed = []
        with mock.patch.object(pbt, "_deploy_snapshot", side_effect=lambda d: deployed.append(d) or True):
            argv = ["--role", "b", "--agent", "kanban-solo", "--ssh-target", "bridge@127.0.0.1",
                    "--project-dir", self.project, "--channel-name", "kanbanboard-agent"]
            with mock.patch.object(pbt, "_host_b_home", return_value=self.home), \
                 mock.patch.object(pbt, "_keygen", side_effect=self._keygen_stub()), \
                 mock.patch.object(pbt, "_seed_known_hosts"), \
                 contextlib.redirect_stdout(io.StringIO()):
                rc = pbt.run_role_b(pbt.build_parser().parse_args(argv))
        self.assertEqual(rc, 0)
        self.assertEqual(deployed, [])
        with open(self.mcp_path, encoding="utf-8") as fh:
            self.assertEqual(json.load(fh)["mcpServers"]["kanbanboard-agent"]["args"], [entry])

    def test_a_re_run_on_a_legacy_seat_still_deploys_and_points_at_the_snapshot(self):
        # The control for the case above: the same run on a seat that was never bootstrapped.
        rc, _ = self._run(deploy_prints=["deployed"])
        self.assertEqual(rc, 0)
        with open(self.mcp_path, encoding="utf-8") as fh:
            args = json.load(fh)["mcpServers"]["kanbanboard-agent"]["args"]
        self.assertEqual(args, [os.path.join(self.project, ".channel-server", pbt.CHANNEL_MJS_BASENAME)])

    def test_self_cert_probes_the_key_that_was_recorded(self):
        # The recorded key is only meaningful if it is the one certified.
        given = self._write_pair(os.path.join(self.tmp.name, "operator-key"))
        with mock.patch.object(pbt, "_self_cert", return_value=0) as sc:
            self._run(["--ssh-key", given, "--self-cert"], keygen=mock.Mock())
        self.assertEqual(sc.call_args.args[1], given)

    def test_self_cert_bootstraps_after_a_successful_round_trip_and_only_then(self):
        # Design §3.5 item 1 (DL-445): --self-cert on success runs the bootstrap, after the call.
        # The "after" half: when the bootstrap runs, the round-trip has already happened.
        self_certs, seen = [], []
        with mock.patch.object(pbt, "_self_cert", side_effect=lambda *a: self_certs.append(a) or 0):
            rc, _ = self._run(["--self-cert"], bootstrap=lambda *a: seen.append((a, len(self_certs))) or False)
        self.assertEqual(rc, 0)
        self.assertEqual(seen, [(("kanban-solo", self.mcp_path, "kanbanboard-agent"), 1)])

    def test_a_failed_self_cert_never_bootstraps(self):
        with mock.patch.object(pbt, "_self_cert", side_effect=SystemExit("--self-cert: ssh failed")), \
             self.assertRaises(SystemExit):
            self._run(["--self-cert"])
        self.assertEqual(self.bootstraps, [], "a door that just refused is never asked for a pack")

    def test_without_self_cert_role_b_does_not_bootstrap(self):
        # A fresh seat's key is not pinned yet: role b alone cannot reach the door.
        self._run()
        self.assertEqual(self.bootstraps, [])

    def test_when_both_role_b_and_its_bootstrap_change_mcp_json_the_block_prints_once(self):
        # Review r1: the `not activation_printed` guard had no case where both writes moved.
        with mock.patch.object(pbt, "_self_cert", return_value=0):
            rc, out = self._run(["--self-cert"], bootstrap_changes=True)
        self.assertEqual(rc, 0)
        self.assertEqual(out.count(ActivationBlock.PHRASE), 1)

    def test_a_self_cert_bootstrap_that_repoints_mcp_json_prints_the_activation_block_once(self):
        # The first run writes .mcp.json (block printed); the re-run changes nothing itself, so
        # the block comes from the bootstrap alone.
        self._run()
        with mock.patch.object(pbt, "_self_cert", return_value=0):
            rc, out = self._run(["--self-cert"], bootstrap_changes=True)
        self.assertEqual(rc, 0)
        self.assertEqual(out.count(ActivationBlock.PHRASE), 1)

    def test_self_cert_passes_i_derived_key_when_no_flag_was_given(self):
        # RED-when-reverted: `-i` used to be passed only `if ssh_key`, so with no flag
        # --self-cert probed the seat's DEFAULT ssh identity — a `Permission denied
        # (publickey)` on a seat whose default identity is not the key role b just
        # generated and host A just pinned, i.e. the check failing on the one arrangement
        # it exists to certify.
        derived = os.path.join(self.home, ".ssh", "kanban-solo-board-tools")
        completed = mock.Mock(stdout=json.dumps({"ok": True}), stderr="", returncode=0)
        real_run = pbt.subprocess.run

        # Only the `ssh` call is stubbed: the `ssh-keygen -y` pair check stays REAL, so
        # this case is also a witness that the two legs do not fight over one key.
        served = mock.Mock(stdout=SelfCert.SERVED, stderr="", returncode=0)

        def dispatch(cmd, *a, **kw):
            if cmd[0] != "ssh":
                return real_run(cmd, *a, **kw)
            return served if '"op"' in kw.get("input", "") else completed

        with mock.patch.object(pbt.subprocess, "run", side_effect=dispatch) as run:
            rc, _ = self._run(["--self-cert"])
        self.assertEqual(rc, 0)
        ssh_calls = [c.args[0] for c in run.call_args_list if c.args[0][0] == "ssh"]
        # card#11283: the identity call (served_tools) and the certifying tool call, both with the key.
        self.assertEqual(len(ssh_calls), 2)
        for argv in ssh_calls:
            self.assertIn("-i", argv)
            self.assertEqual(argv[argv.index("-i") + 1], derived)
        self.assertEqual(self._recorded_env()["BRIDGE_TOOLS_SSH_KEY"], derived)

    def test_the_samebox_wrapper_parses_the_pub_path_out_of_this_legs_real_stdout(self):
        # The same-box wrapper reads this leg's stdout for the handoff path: it finds the
        # marker line and takes the NEXT NON-BLANK line. Every line this leg prints — the
        # .mcp.json backup path, the retained .stale- snapshot path, `unchanged` — is
        # printed at the merge/deploy step, BEFORE the handoff block, and this asserts
        # that over the REAL captured stdout rather than a static fixture, so a line
        # printed into the gap is caught here and not on a live same-box run.
        original = json.dumps({"mcpServers": {}, "seatOwned": True}, indent=2) + "\n"
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            fh.write(original)  # forces a .bak- line into the captured output
        _, out = self._run()
        self.assertIn(".mcp.json.bak-", out)
        self.assertEqual(
            sbx.parse_pubkey_path(out),
            os.path.join(self.home, ".ssh", "kanban-solo-board-tools.pub"),
        )

    def test_the_wrapper_still_parses_on_the_unchanged_and_retained_snapshot_runs(self):
        # The other two output shapes that gained lines: the idempotent re-run (which
        # prints `unchanged` instead of the merge line) and a run whose snapshot deploy
        # retained a stale tree (three lines, printed even earlier). Both are asserted
        # over REAL captured stdout, for the same reason as the case above.
        expected = os.path.join(self.home, ".ssh", "kanban-solo-board-tools.pub")

        self._run()
        _, unchanged_out = self._run()
        self.assertIn("unchanged", unchanged_out)
        self.assertEqual(sbx.parse_pubkey_path(unchanged_out), expected)

        _, retained_out = self._run(deploy_prints=[
            "replacing stale snapshot (deployed 0.1.0 < bundled 0.9.0).",
            f"previous snapshot retained at {self.project}/.channel-server.stale-0.1.0 — nothing was deleted.",
            "  to ROLL BACK, move it back over the deploy dir (POSIX: mv a b)",
            "  to DISCARD it, delete that path — but only once the new snapshot is confirmed working.",
        ])
        self.assertIn("retained at", retained_out)
        self.assertEqual(sbx.parse_pubkey_path(retained_out), expected)

    # --- 1c. the pair must BE a pair, and be usable in BatchMode ------------ #

    def test_a_pub_that_is_not_this_keys_public_half_refuses(self):
        # RED-when-reverted: both files EXIST, both are well-formed, and neither an
        # existence check nor a shape check can tell they are two different keys. Pinning
        # the wrong half authorizes a key this seat cannot present — `Permission denied
        # (publickey)` at every later call, against a pin the operator watched succeed.
        given = self._write_pair(
            os.path.join(self.tmp.name, "operator-key"), pub_from=_KeyFixtures.other
        )
        with self.assertRaises(SystemExit) as cm:
            self._run(["--ssh-key", given], keygen=mock.Mock())
        msg = str(cm.exception)
        self.assertIn("NOT the public half", msg)
        self.assertIn(given, msg)
        self.assertIn("ssh-keygen -y -f", msg)  # the remedy, not just the verdict
        self.assertFalse(os.path.exists(self.mcp_path))

    def test_a_passphrase_protected_key_refuses_naming_batchmode(self):
        # The channel server spawns ssh in BatchMode with no agent, so an encrypted key
        # can never be unlocked at call time — however correct the pin is.
        given = self._write_pair(
            os.path.join(self.tmp.name, "operator-key"), source=_KeyFixtures.encrypted
        )
        with self.assertRaises(SystemExit) as cm:
            self._run(["--ssh-key", given], keygen=mock.Mock())
        msg = str(cm.exception)
        self.assertIn("PASSPHRASE-PROTECTED", msg)
        self.assertIn("BatchMode", msg)
        self.assertFalse(os.path.exists(self.mcp_path))

    def test_a_real_matching_pair_passes_the_correspondence_check(self):
        # The control for the two refusals above: without it they would pass over a
        # check that refuses everything.
        given = self._write_pair(os.path.join(self.tmp.name, "operator-key"))
        rc, _ = self._run(["--ssh-key", given], keygen=mock.Mock())
        self.assertEqual(rc, 0)
        self.assertEqual(self._recorded_env()["BRIDGE_TOOLS_SSH_KEY"], given)

    def test_an_operator_supplied_key_is_verified_not_re_permissioned(self):
        # RED-when-reverted: a `chmod 600` here would make this pass silently, having
        # rewritten the mode of a file the operator owns and never asked us to change.
        given = self._write_pair(os.path.join(self.tmp.name, "operator-key"))
        os.chmod(given, 0o644)
        with self.assertRaises(SystemExit) as cm:
            self._run(["--ssh-key", given], keygen=mock.Mock())
        self.assertIn("--ssh-key", str(cm.exception))
        self.assertIn("chmod 600", str(cm.exception))
        self.assertEqual(os.stat(given).st_mode & 0o777, 0o644, "the tool must not have touched it")

    def test_a_generated_key_is_still_re_permissioned(self):
        # The other half of the same decision: the tool DOES harden the key it owns.
        def keygen(agent, key_path):
            self._write_pair(key_path)
            os.chmod(key_path, 0o644)

        rc, _ = self._run(keygen=keygen)
        self.assertEqual(rc, 0)
        derived = os.path.join(self.home, ".ssh", "kanban-solo-board-tools")
        self.assertEqual(os.stat(derived).st_mode & 0o777, 0o600)

    # --- 2. .mcp.json is installed atomically, with a backup ---------------- #

    def test_serialise_failure_leaves_the_original_intact_and_no_tmp_behind(self):
        # RED-when-reverted: `open(mcp_path, "w")` truncates BEFORE json.dump runs, so
        # the original bytes are gone by the time the fault fires.
        original = json.dumps({"mcpServers": {}, "seatOwned": True}, indent=2) + "\n"
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            fh.write(original)
        with mock.patch.object(pbt.json, "dump", side_effect=RuntimeError("disk full")):
            with self.assertRaises(RuntimeError):
                self._run()
        with open(self.mcp_path, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), original)
        self.assertFalse(os.path.exists(self.mcp_path + ".tmp"))
        self.assertEqual(self._backups(), [])

    def test_changed_merge_backs_up_the_previous_file_before_replacing_it(self):
        original = json.dumps({"mcpServers": {}, "seatOwned": True}, indent=2) + "\n"
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            fh.write(original)
        rc, out = self._run()
        self.assertEqual(rc, 0)
        backups = self._backups()
        self.assertEqual(len(backups), 1, f"expected exactly one backup, got {backups}")
        backup_path = os.path.join(self.project, backups[0])
        with open(backup_path, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), original, "the backup must hold the PREVIOUS bytes")
        self.assertIn(backup_path, out)
        self.assertEqual(os.stat(backup_path).st_mode & 0o777, 0o600)
        merged = self._recorded_env()
        self.assertEqual(merged["BRIDGE_TOOLS_SSH_TARGET"], "bridge@127.0.0.1")
        with open(self.mcp_path, encoding="utf-8") as fh:
            self.assertTrue(json.load(fh)["seatOwned"], "unrelated seat keys survive the replace")

    def test_idempotent_reprovision_writes_no_second_backup(self):
        self._run()
        self.assertEqual(self._backups(), [])
        rc, out = self._run()
        self.assertEqual(rc, 0)
        self.assertEqual(self._backups(), [], "an unchanged re-run must not churn backups")
        self.assertIn("unchanged", out)

    def test_a_reprovision_without_ssh_port_drops_the_port_the_last_run_set(self):
        # RED-when-reverted: the seat keeps `ssh -p 2222` on every board-tools call, from
        # an invocation that never mentioned a port and printed nothing about one.
        rc, _ = self._run(["--ssh-port", "2222"])
        self.assertEqual(rc, 0)
        self.assertEqual(self._recorded_env()["BRIDGE_TOOLS_SSH_PORT"], "2222")

        rc, _ = self._run()
        self.assertEqual(rc, 0)
        env = self._recorded_env()
        self.assertNotIn("BRIDGE_TOOLS_SSH_PORT", env)
        # The rest of the owned set is still fully written, not collaterally dropped.
        self.assertEqual(env["BRIDGE_TOOLS_SSH_TARGET"], "bridge@127.0.0.1")
        self.assertIn("BRIDGE_TOOLS_SSH_KEY", env)

    def test_a_fresh_mcp_json_is_created_0600(self):
        # It can carry BRIDGE_CHANNEL_TOKEN, so it must not inherit a permissive umask.
        self._run()
        self.assertEqual(os.stat(self.mcp_path).st_mode & 0o777, 0o600)

    def test_a_replaced_mcp_json_keeps_the_mode_the_seat_gave_it(self):
        # The inverse: the install is not an excuse to re-permission a file that exists.
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            fh.write(json.dumps({"mcpServers": {}, "seatOwned": True}, indent=2) + "\n")
        os.chmod(self.mcp_path, 0o640)
        self._run()
        self.assertEqual(os.stat(self.mcp_path).st_mode & 0o777, 0o640)

    def test_a_symlinked_mcp_json_is_written_THROUGH_the_link(self):
        # RED-when-reverted: os.replace onto a symlink replaces the LINK with a regular
        # file, silently detaching a seat that keeps .mcp.json in a dotfiles repo.
        real_dir = os.path.join(self.tmp.name, "dotfiles")
        os.makedirs(real_dir)
        target = os.path.join(real_dir, "mcp.json")
        with open(target, "w", encoding="utf-8") as fh:
            fh.write(json.dumps({"mcpServers": {}, "seatOwned": True}, indent=2) + "\n")
        os.symlink(target, self.mcp_path)

        rc, _ = self._run()
        self.assertEqual(rc, 0)
        self.assertTrue(os.path.islink(self.mcp_path), "the link itself must survive")
        self.assertEqual(os.path.realpath(self.mcp_path), target)
        with open(target, encoding="utf-8") as fh:
            self.assertIn("BRIDGE_TOOLS_SSH_KEY", json.load(fh)["mcpServers"]["kanbanboard-agent"]["env"])
        # The backup and the temp file follow the link to the target's own directory —
        # the same filesystem, which is what makes the replace atomic.
        self.assertTrue(any(n.startswith("mcp.json.bak-") for n in os.listdir(real_dir)))
        self.assertEqual(self._backups(), [])


class StaleSnapshotRetention(unittest.TestCase):
    """card#8972 (3): a stale channel-server snapshot was `shutil.rmtree`d before the
    replacement was copied — if the copy or the `npm ci` that follows fails, the seat is
    left with NO channel server and nothing to roll back to. It is renamed aside instead.
    """

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.source = os.path.join(self.tmp.name, "bundled")
        os.makedirs(self.source)
        self._pkg(self.source, "0.9.0")
        with open(os.path.join(self.source, "new-file.mjs"), "w", encoding="utf-8") as fh:
            fh.write("// bundled\n")
        self.deploy = os.path.join(self.tmp.name, "project", ".channel-server")
        os.makedirs(self.deploy)
        self._pkg(self.deploy, "0.1.0")
        with open(os.path.join(self.deploy, "operator-note.txt"), "w", encoding="utf-8") as fh:
            fh.write("deployed content\n")

    @staticmethod
    def _pkg(d, version):
        with open(os.path.join(d, "package.json"), "w", encoding="utf-8") as fh:
            json.dump({"version": version}, fh)

    def _deploy(self):
        buf = io.StringIO()
        with mock.patch.object(pbt, "_bundled_snapshot_dir", return_value=self.source), \
             mock.patch.object(pbt, "_require_node_20"), \
             mock.patch.object(pbt, "_npm_ci"), \
             contextlib.redirect_stdout(buf):
            pbt._deploy_snapshot(self.deploy)
        return buf.getvalue()

    def test_stale_snapshot_is_retained_not_deleted(self):
        # RED-when-reverted: shutil.rmtree leaves no .stale- path at all.
        out = self._deploy()
        stale = self.deploy + ".stale-0.1.0"
        self.assertTrue(os.path.isdir(stale), "the stale snapshot must be retained")
        with open(os.path.join(stale, "operator-note.txt"), encoding="utf-8") as fh:
            self.assertEqual(fh.read(), "deployed content\n")
        self.assertIn(stale, out)
        # The message must name BOTH dispositions: an operator told only "you can delete
        # this" has been handed a one-way door out of a rollback they may need.
        self.assertIn("ROLL BACK", out)
        self.assertIn(self.deploy, out)
        self.assertIn("DISCARD", out)
        self.assertTrue(os.path.isfile(os.path.join(self.deploy, "new-file.mjs")))
        self.assertEqual(pbt._package_version(os.path.join(self.deploy, "package.json")), "0.9.0")

    def test_a_failing_node_precheck_leaves_the_deployed_tree_exactly_where_it_was(self):
        """RED-when-reverted: with `_require_node_20()` back below the rename, a seat
        without Node 20 gets its channel server renamed aside and THEN refused —
        `.mcp.json` still points at `.channel-server`, nothing is there, and the retention
        message tells the operator that tree can be removed. The precheck cannot mutate
        anything, so it must run before the first thing that can."""
        before = sorted(os.listdir(self.deploy))
        with mock.patch.object(pbt, "_bundled_snapshot_dir", return_value=self.source), \
             mock.patch.object(pbt, "_require_node_20",
                               side_effect=SystemExit("provision-board-tools: Node >= 20 is required")), \
             mock.patch.object(pbt, "_npm_ci"), \
             contextlib.redirect_stdout(io.StringIO()):
            with self.assertRaises(SystemExit):
                pbt._deploy_snapshot(self.deploy)

        self.assertTrue(os.path.isdir(self.deploy), "the deployed tree must still be there")
        self.assertEqual(sorted(os.listdir(self.deploy)), before)
        self.assertEqual(
            pbt._package_version(os.path.join(self.deploy, "package.json")), "0.1.0",
            "the stale-but-working snapshot is still the one deployed",
        )
        parent = os.path.dirname(self.deploy)
        self.assertEqual(
            [n for n in os.listdir(parent) if ".stale-" in n], [],
            "nothing may be renamed aside before the precheck has passed",
        )

    def test_collision_on_the_stale_path_suffixes_and_deletes_nothing(self):
        stale = self.deploy + ".stale-0.1.0"
        os.makedirs(stale)
        with open(os.path.join(stale, "earlier.txt"), "w", encoding="utf-8") as fh:
            fh.write("from an earlier replace\n")
        self._deploy()
        with open(os.path.join(stale, "earlier.txt"), encoding="utf-8") as fh:
            self.assertEqual(fh.read(), "from an earlier replace\n")
        parent = os.path.dirname(self.deploy)
        suffixed = [
            n for n in os.listdir(parent)
            if n.startswith(".channel-server.stale-0.1.0-")
        ]
        self.assertEqual(len(suffixed), 1, f"expected one suffixed retention, got {suffixed}")
        with open(os.path.join(parent, suffixed[0], "operator-note.txt"), encoding="utf-8") as fh:
            self.assertEqual(fh.read(), "deployed content\n")


class VersionComparatorLockstep(unittest.TestCase):
    """Card 5108 / DL-229: `_version_tuple` here is the DECLARED AUTHORITY for
    channel-server snapshot comparison semantics. `bridge:check` re-implements it in
    PHP (`App\\Bridge\\Support\\ChannelSnapshotManifest::compareVersions`) so it can tell a
    stale deployed snapshot from a current one WITHOUT shelling out to this script.

    These vectors are the LOCKSTEP CONTRACT, held in ONE file,
    `examples/channel-servers/tests/fixtures/version-comparator-vectors.json`, which this class,
    `tests/Unit/Support/ChannelSnapshotManifestTest.php` and the seat updater's
    `examples/channel-servers/tests/client-update.test.mjs` all read — so the provisioner,
    `bridge:check` and the seat cannot disagree about which version is newer without one
    of the three going red.

    The file's `php_version_compare_diverges` rows are where PHP's `version_compare()`
    DIVERGES from this authority (it honors the pre-release/build tags `_version_tuple`
    deliberately drops), which is why the PHP side may not use it.

    CONFORMANCE BOUND (measured): the two implementations agree for ASCII-digit
    versions whose chunks fit PHP's integer range. Outside that they cannot — this
    `\\d` is Unicode-aware and python ints are arbitrary-precision, while PHP casts
    non-ASCII digits to 0 and saturates at PHP_INT_MAX. Neither class is reachable
    through an npm `version` field, so it is a documented bound, not a defect.
    """

    # ONE table for all three implementations (the seat updater's `compareReleases` in
    # examples/channel-servers/entry.mjs reads it too); the rows where PHP's
    # version_compare() diverges are listed in the same file.
    with open(os.path.join(_HERE, "..", "examples", "channel-servers", "tests", "fixtures", "version-comparator-vectors.json"), encoding="utf-8") as _fh:
        VECTORS = [tuple(row) for row in json.load(_fh)["vectors"]]

    @staticmethod
    def _cmp(a: str, b: str) -> int:
        ta, tb = pbt._version_tuple(a), pbt._version_tuple(b)
        return (ta > tb) - (ta < tb)

    def test_shared_vectors(self):
        for a, b, expected in self.VECTORS:
            with self.subTest(a=a, b=b):
                self.assertEqual(self._cmp(a, b), expected)

    def test_shared_vectors_antisymmetric(self):
        for a, b, expected in self.VECTORS:
            with self.subTest(a=b, b=a):
                self.assertEqual(self._cmp(b, a), -expected)

    def test_leading_digits_only_per_chunk(self):
        # RED-when-reverted: a `int(chunk)` implementation raises on these instead.
        self.assertEqual(pbt._version_tuple("0.8.0-rc1"), (0, 8, 0))
        self.assertEqual(pbt._version_tuple("1.0.0+build5"), (1, 0, 0))
        self.assertEqual(pbt._version_tuple(""), (0,))
        self.assertEqual(pbt._version_tuple("v1.x"), (0, 0))

    def test_deploy_snapshot_uses_this_comparator(self):
        # The vectors above call only `_version_tuple`; the seat gets what `_deploy_snapshot` decides.
        for deployed, bundled, sign in self.VECTORS + [(b, a, -sign) for a, b, sign in self.VECTORS]:
            with self.subTest(deployed=deployed, bundled=bundled), tempfile.TemporaryDirectory() as tmp:
                source, deploy_dir = os.path.join(tmp, "bundled"), os.path.join(tmp, "deployed")
                for directory, version in ((source, bundled), (deploy_dir, deployed)):
                    os.makedirs(directory)
                    StaleSnapshotRetention._pkg(directory, version)
                with mock.patch.object(pbt, "_bundled_snapshot_dir", return_value=source), \
                     mock.patch.object(pbt, "_require_node_20"), \
                     mock.patch.object(pbt, "_npm_ci"), \
                     contextlib.redirect_stdout(io.StringIO()):
                    replaced = pbt._deploy_snapshot(deploy_dir)
                self.assertEqual(replaced, sign < 0)
                self.assertEqual(pbt._package_version(os.path.join(deploy_dir, "package.json")),
                                 bundled if sign < 0 else deployed)


class ExpectFingerprintParsing(unittest.TestCase):
    """`--expect-fingerprint` accepts two shapes an operator plausibly has in hand."""

    def test_a_bare_fingerprint_is_taken_whole(self):
        # ⭐ THE ONE-FIELD ARM IS NOT A CONVENIENCE. Slicing field 2 out of a one-field
        # input yields nothing, and a comparison against nothing is a guard that passes.
        self.assertEqual(pbt.parse_expected_fingerprint("SHA256:abc+def/123="), "SHA256:abc+def/123=")

    def test_a_whole_ssh_keygen_line_yields_its_second_field(self):
        self.assertEqual(
            pbt.parse_expected_fingerprint("256 SHA256:abc+def/123= agent-board-tools (ECDSA)"),
            "SHA256:abc+def/123=",
        )

    def test_surrounding_whitespace_is_not_a_second_field(self):
        self.assertEqual(pbt.parse_expected_fingerprint("  SHA256:xyz=\n"), "SHA256:xyz=")


class WeakAgentPattern(unittest.TestCase):
    """The duplicate-line heuristic, over its OWN bounds rather than over a hope."""

    def test_it_matches_the_bare_spelling_before_a_quote_a_space_or_the_line_end(self):
        p = pbt.weak_agent_pattern("impl")
        self.assertTrue(p.search('command="php artisan bridge:tools-call --agent=impl",no-pty k b'))
        self.assertTrue(p.search('command="wrapper --agent=impl -v",no-pty k b'))
        self.assertTrue(p.search("# note: --agent=impl"))

    def test_it_does_not_match_a_longer_agent_name_that_starts_the_same(self):
        # `--agent=impl2` is another agent's line and refusing on it would be a refusal
        # nobody can act on.
        self.assertIsNone(pbt.weak_agent_pattern("impl").search('command="x --agent=impl2",no-pty k b'))

    def test_the_quoted_forms_are_a_DECLARED_blind_spot_not_an_accident(self):
        # ⚠ Asserted so the bound is visible rather than folded into prose: a hand line
        # spelled --agent="impl" is NOT seen. The miss direction is safe (today's
        # behaviour), and a reader who widens the heuristic will find this case.
        self.assertIsNone(pbt.weak_agent_pattern("impl").search('command="x --agent=\\"impl\\"",no-pty k b'))


class AuthorizedKeyLinePrefix(unittest.TestCase):
    """The options+command half of a pinned line — what "the same line" has to mean."""

    def test_it_splits_at_the_key_type(self):
        forced = pbt.build_forced_command("impl", "/opt/bridge/artisan", 300)
        self.assertEqual(
            pbt.authorized_key_line_prefix(f"{forced} ssh-ed25519 AAAAC3Nz impl-board-tools"),
            forced,
        )

    def test_a_comment_naming_another_key_type_does_not_move_the_split(self):
        # The comment field is free text and can say anything; the FIRST key type is the
        # real one, so a later mention must not be read as an earlier split point.
        line = 'command="x",no-pty ssh-ed25519 AAAAC3Nz was ssh-rsa until 2026'
        self.assertEqual(pbt.authorized_key_line_prefix(line), 'command="x",no-pty')

    def test_a_line_with_no_known_key_type_yields_itself_and_therefore_compares_unequal(self):
        # The safe direction for a line this tool cannot parse: it is not the line this
        # run would write, so the caller refuses rather than reporting it as present.
        self.assertEqual(pbt.authorized_key_line_prefix("nonsense"), "nonsense")


class SignificantAuthorizedKeysLines(unittest.TestCase):
    def test_blank_and_comment_lines_are_dropped_by_the_one_helper_both_scans_use(self):
        text = "\n# an old commented-out line for --agent=impl\n   \nssh-rsa AAAA= me\n"
        self.assertEqual(pbt.significant_authorized_keys_lines(text), ["ssh-rsa AAAA= me"])


class _PwEntry:
    def __init__(self, home, uid, gid=None):
        self.pw_dir = home
        self.pw_uid = uid
        self.pw_gid = uid if gid is None else gid


class RoleASelfAccountArm(unittest.TestCase):
    """`--role a` (card#8971): the non-root self-account arm, the symlink defence, the
    duplicate-line detector and `--expect-fingerprint`.

    ⛔ NOTHING HERE TOUCHES THE RUNNER'S REAL `~/.ssh`. `pwd.getpwnam` is patched to a
    temp home whose uid IS this process's euid — that is what makes the self-account arm
    reachable at all without root — and `os.chown` AND `os.fchown` are BOTH patched to one
    recorder, so a test that started chowning would be caught rather than silently changing
    a file's owner. Naming only `os.chown` would have described a witness with a hole in
    it: after the dir-fd primitive every ownership change on the root arm goes through
    `os.fchown`, and a run that chowned through it would still read as *chowns nothing*.
    """

    @classmethod
    def setUpClass(cls):
        if _SSH_KEYGEN is None:  # pragma: no cover
            raise unittest.SkipTest("ssh-keygen not on PATH (banner printed at import)")
        _KeyFixtures.build()

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.home = os.path.join(self.tmp.name, "home")
        os.makedirs(self.home)
        self.authz = os.path.join(self.home, ".ssh", "authorized_keys")
        with open(_KeyFixtures.plain + ".pub", encoding="utf-8") as fh:
            self.pubkey = fh.read().strip("\n")
        self.pub_path = os.path.join(self.tmp.name, "posted.pub")
        with open(self.pub_path, "w", encoding="utf-8") as fh:
            fh.write(self.pubkey + "\n")
        self.chowns = []

    def _run(self, extra_argv=(), uid_delta=0, pubkey_from=None, artisan="/opt/bridge/artisan", root_arm=False, home=None):
        """One `--role a` run with every account fact bound.

        ⭐ `root_arm=True` PATCHES `os.geteuid` TO 0 AND NOTHING ELSE. That is the only
        fact the arm branches on, and the fixtures stay owned by the running user — so the
        root arm's REFUSALS are exercised for real (they fire before any privileged
        syscall), while its `fchown`/`chown` land in the recorder below rather than in the
        kernel. What is certified here is which arm decides what, never a real chown.
        """
        argv = [
            "--role", "a", "--agent", "impl",
            "--artisan", artisan,
            "--ssh-account", "bridge",
            "--pubkey-from", pubkey_from or self.pub_path,
            *extra_argv,
        ]
        args = pbt.build_parser().parse_args(argv)
        pw = _PwEntry(home or self.home, os.geteuid() + uid_delta)
        buf = io.StringIO()

        def record(*a, **k):
            self.chowns.append((a, k))

        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch("pwd.getpwnam", return_value=pw))
            # EVERY chown site, not just the path-based one: after the dir-fd primitive the
            # root arm's ownership changes go through fchown, and a witness that watched
            # only `os.chown` would call a chowning run "chowns nothing".
            stack.enter_context(mock.patch.object(os, "chown", side_effect=record))
            stack.enter_context(mock.patch.object(os, "fchown", side_effect=record))
            if root_arm:
                stack.enter_context(mock.patch.object(os, "geteuid", return_value=0))
            stack.enter_context(contextlib.redirect_stdout(buf))
            rc = pbt.run_role_a(args)
        return rc, buf.getvalue()

    def _authz_lines(self):
        with open(self.authz, encoding="utf-8") as fh:
            return fh.read().splitlines()

    # --- the self-account arm ---------------------------------------------- #

    def test_the_self_account_arm_writes_the_line_and_chowns_nothing(self):
        # ⭐ RED-WHEN-REVERTED: before card#8971 this path exited with "run as root"
        # having written nothing. The arm is not a privilege grant — the account can
        # already write its own authorized_keys — it removes a sudo nobody needed.
        rc, out = self._run()

        self.assertEqual(rc, 0)
        self.assertEqual(len(self._authz_lines()), 1)
        self.assertIn("bridge:tools-call --agent=impl", self._authz_lines()[0])
        self.assertIn(self.pubkey, self._authz_lines()[0])
        self.assertEqual(self.chowns, [], "the self-account arm must not chown anything")
        self.assertEqual(oct(os.stat(self.authz).st_mode & 0o777), "0o600")
        self.assertIn("default path; sshd's AuthorizedKeysFile is not resolved by this tool", out)

    def test_the_line_starts_on_its_own_line_when_the_file_has_no_final_newline(self):
        present = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5 someone@laptop"
        os.makedirs(os.path.dirname(self.authz))
        with open(self.authz, "w", encoding="utf-8") as fh:
            fh.write(present)

        self._run()

        lines = self._authz_lines()
        self.assertEqual(2, len(lines), lines)
        self.assertEqual(present, lines[0])
        self.assertTrue(lines[1].startswith('command="'), lines[1])
        self.assertIn(self.pubkey, lines[1])

    def test_a_non_root_run_against_another_account_is_refused_by_name(self):
        with self.assertRaises(SystemExit) as cm:
            self._run(uid_delta=1)
        msg = str(cm.exception)
        self.assertIn("may only pin into ITS OWN authorized_keys", msg)
        self.assertIn("sudo -u bridge python3", msg)
        self.assertFalse(os.path.exists(self.authz), "a refused run must write nothing")

    def test_the_run_is_idempotent_for_the_same_key(self):
        self._run()
        rc, out = self._run()
        self.assertEqual(rc, 0)
        self.assertEqual(len(self._authz_lines()), 1)
        self.assertIn("already present (same key)", out)

    # --- the pinned line, and the account whose file holds it ---------------- #

    def test_an_unsafe_value_is_refused_and_nothing_is_written(self):
        safe = {"--agent": "impl", "--artisan": "/opt/bridge/artisan", "--ssh-account": "bridge"}
        for flag, value in safe.items():
            for bad in _unsafe_values(value):
                with self.subTest(flag=flag, value=bad):
                    home = tempfile.mkdtemp(dir=self.tmp.name)
                    with self.assertRaises(SystemExit) as cm:
                        self._run([flag, bad], home=home)
                    self.assertIn(f"{flag} {bad!r} must match", str(cm.exception))
                    self.assertEqual(os.listdir(home), [], "no .ssh, so no authorized_keys")

    # --- `--from` ----------------------------------------------------------- #

    def test_from_pins_the_key_to_the_given_addresses(self):
        rc, _ = self._run(extra_argv=["--from", "127.0.0.1,::1"])
        self.assertEqual(rc, 0)
        self.assertTrue(self._authz_lines()[0].startswith('from="127.0.0.1,::1",command="'))

    def test_a_rerun_with_the_same_from_is_idempotent_and_without_it_is_refused(self):
        self._run(extra_argv=["--from", "127.0.0.1,::1"])
        rc, out = self._run(extra_argv=["--from", "127.0.0.1,::1"])
        self.assertEqual(rc, 0)
        self.assertIn("already present (same key)", out)
        with self.assertRaises(SystemExit) as cm:
            self._run()
        self.assertIn("different options", str(cm.exception))
        self.assertEqual(len(self._authz_lines()), 1)

    def test_a_from_value_that_could_close_the_option_is_refused(self):
        for bad in ['127.0.0.1",no-pty', "127.0.0.1 ::1", ""]:
            with self.subTest(from_hosts=bad), self.assertRaises(SystemExit):
                self._run(extra_argv=["--from", bad])
        self.assertFalse(os.path.exists(self.authz))

    def test_a_different_key_for_the_same_agent_is_still_refused(self):
        self._run()
        other = os.path.join(self.tmp.name, "other.pub")
        shutil.copyfile(_KeyFixtures.other + ".pub", other)
        with self.assertRaises(SystemExit) as cm:
            self._run(pubkey_from=other)
        self.assertIn("already pins a DIFFERENT key", str(cm.exception))

    # --- the symlink defence (F16) ------------------------------------------ #

    def test_a_symlinked_authorized_keys_is_refused_and_its_target_is_untouched(self):
        # ⭐ CONTROL: drop `os.O_NOFOLLOW` from `_append_authorized_key_line` and this
        # reds — the append then writes an ssh key line straight into the link's TARGET,
        # which under the root arm is an arbitrary root-owned file gaining a key.
        target = os.path.join(self.tmp.name, "victim")
        with open(target, "w", encoding="utf-8") as fh:
            fh.write("root-owned content\n")
        os.makedirs(os.path.dirname(self.authz))
        os.symlink(target, self.authz)

        with self.assertRaises(SystemExit) as cm:
            self._run()

        self.assertIn("SYMLINK", str(cm.exception))
        with open(target, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), "root-owned content\n")

    def test_a_symlinked_ssh_directory_stays_legal_on_the_self_account_arm(self):
        # ⛔ THE REASON THE DEFENCE IS NOT A BLANKET REFUSAL: a dotfiles repo symlinking
        # ~/.ssh is ordinary, and on THIS arm the process IS the account — following the
        # account's own link is the account's own choice, not root acting through a link
        # somebody else controls. The link's TARGET is what must end up correct, so that
        # is what is asserted: the mode, and the line actually landing inside it.
        real = os.path.join(self.tmp.name, "real-ssh")
        os.makedirs(real, mode=0o755)
        os.symlink(real, os.path.join(self.home, ".ssh"))

        rc, _ = self._run()

        self.assertEqual(rc, 0)
        self.assertEqual(len(self._authz_lines()), 1)
        self.assertEqual(oct(os.stat(real).st_mode & 0o777), "0o700", "the link's TARGET is the directory pinned to 0700")
        with open(os.path.join(real, "authorized_keys"), encoding="utf-8") as fh:
            self.assertIn("bridge:tools-call --agent=impl", fh.read())

    def test_the_root_arm_refuses_a_symlinked_ssh_directory_and_leaves_its_target_untouched(self):
        # ⭐ CONTROL: drop `os.O_NOFOLLOW` from the directory open in `_open_ssh_dir` and
        # this reds — the run then chmods 0700, chowns to the account and writes an
        # authorized_keys into whatever the link points at, chosen by whoever controls
        # ~<account>. That is root handing a lower-trust account the contents of a
        # directory it named, which is the hazard the whole primitive exists for.
        real = os.path.join(self.tmp.name, "root-owned-dir")
        os.makedirs(real, mode=0o755)
        os.symlink(real, os.path.join(self.home, ".ssh"))

        with self.assertRaises(SystemExit) as cm:
            self._run(root_arm=True)

        msg = str(cm.exception)
        self.assertIn(os.path.join(self.home, ".ssh"), msg, "the refusal names the path")
        self.assertIn("SYMLINK", msg)
        self.assertIn("real directory", msg)
        self.assertEqual(oct(os.stat(real).st_mode & 0o777), "0o755", "the link's target keeps its mode")
        self.assertEqual(os.listdir(real), [], "nothing may be written into the link's target")
        self.assertEqual(self.chowns, [], "a refused run chowns nothing either")

    def test_a_regular_file_where_ssh_should_be_is_named_without_blaming_a_symlink(self):
        # ⛔ THE TWO ARMS REACH THAT OPEN FOR DIFFERENT REASONS. Only the root arm can be
        # standing in front of a link here — this one resolved its own before opening — so
        # handing this reader the root arm's "if it is a SYMLINK this is deliberate" would
        # send them to fix a topology that is not what stopped the run.
        with open(os.path.join(self.home, ".ssh"), "w", encoding="utf-8") as fh:
            fh.write("not a directory\n")

        with self.assertRaises(SystemExit) as cm:
            self._run()

        msg = str(cm.exception)
        self.assertIn(os.path.join(self.home, ".ssh"), msg)
        self.assertIn("not a directory this account can open", msg)
        self.assertNotIn("root acting through a link", msg)

    @staticmethod
    def _fstat_reporting_uid(path, uid):
        """`os.fstat` that lies about ONE directory's owner, keyed on its inode.

        ⛔ A BLANKET PATCH WOULD ANSWER FOR THE HOME TOO, which is the other descriptor
        under test here — the whole point of these cases is that the two are asked
        separately. Keying on the inode leaves every other `fstat` in the run real.
        """
        ino = os.stat(path).st_ino
        real = os.fstat

        def fake(fd):
            st = real(fd)
            if st.st_ino != ino:
                return st
            fields = list(st)
            fields[4] = uid
            return os.stat_result(tuple(fields))

        return fake

    def test_the_root_arm_refuses_a_symlinked_home_even_with_a_real_ssh_inside_it(self):
        # ⭐ CONTROL, MEASURED IN BOTH DIRECTIONS AND REPORTED AS IT MEASURED. Dropping
        # `os.O_NOFOLLOW` from the HOME open reds this case on its MESSAGE — the run is
        # still refused, by the uid clause below it, so what that mutant proves is that a
        # symlinked home is refused AS a symlink and not by luck of where it pointed.
        # Dropping the uid clause reds the two siblings below. ⛔ Removing BOTH — which is
        # exactly what this branch had before this round — takes the write: this case then
        # fails with `SystemExit not raised` and the line lands in the target. The home
        # check is one question in two clauses, and neither clause alone is the guard.
        #
        # ⛔ THIS IS THE REDIRECT THE `.ssh` OWNER CHECK CANNOT SEE, and the fixture says
        # so out loud: `os.fstat` reports the target's `.ssh` as ROOT-owned, which is what
        # `/root/.ssh` really reports, so `st_uid in (0, pw_uid)` ALLOWS it. The account
        # points `~<account>` at `/root`, the operator runs the root arm, and root pins the
        # seat's key into its own authorized_keys. Only asking the HOME refuses it.
        victim = os.path.join(self.tmp.name, "victim-home")
        victim_ssh = os.path.join(victim, ".ssh")
        os.makedirs(victim_ssh, mode=0o700)
        with open(os.path.join(victim_ssh, "authorized_keys"), "w", encoding="utf-8") as fh:
            fh.write("ssh-ed25519 AAAAC3NzaC1lZDI1NTE5 roots-own-key\n")
        link_home = os.path.join(self.tmp.name, "home-link")
        os.symlink(victim, link_home)

        with mock.patch.object(os, "fstat", side_effect=self._fstat_reporting_uid(victim_ssh, 0)), \
             self.assertRaises(SystemExit) as cm:
            self._run(root_arm=True, uid_delta=1, home=link_home)

        msg = str(cm.exception)
        self.assertIn(link_home, msg, "the refusal names the HOME, which is what was redirected")
        self.assertIn("SYMLINKED home is refused BY DESIGN", msg)
        self.assertEqual(oct(os.stat(victim_ssh).st_mode & 0o777), "0o700", "the target keeps its mode")
        self.assertEqual(os.listdir(victim_ssh), ["authorized_keys"], "nothing may be written into it")
        with open(os.path.join(victim_ssh, "authorized_keys"), encoding="utf-8") as fh:
            self.assertEqual(fh.read(), "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5 roots-own-key\n")
        self.assertEqual(self.chowns, [], "a refused run chowns nothing — neither the dir nor the file")

    def test_the_root_arm_refuses_an_existing_ssh_dir_under_a_home_the_account_does_not_own(self):
        # ⭐ CONTROL: delete the `st.st_uid != pw.pw_uid` refusal in `_open_home_dir` and
        # this reds — a REAL home somebody else owns is the same redirect without the
        # symlink, since its owner can replace the `.ssh` inside it at will.
        #
        # ⛔ THE BRANCH THE OLD `lstat` NEVER SAW: it ran only when `.ssh` was ABSENT.
        # Here it already exists — the ordinary case — so nothing was created and, before
        # the home became a descriptor of its own, nothing looked at the home at all.
        foreign_home = os.path.join(self.tmp.name, "foreign-home")   # owned by THIS uid…
        foreign_ssh = os.path.join(foreign_home, ".ssh")
        os.makedirs(foreign_ssh, mode=0o755)
        with open(os.path.join(foreign_ssh, "authorized_keys"), "w", encoding="utf-8") as fh:
            fh.write("ssh-ed25519 AAAAC3NzaC1lZDI1NTE5 not-this-agents\n")

        # …while the account being pinned is uid+1, so the home is foreign for real — no
        # `fstat` patch, the kernel's own answer.
        with self.assertRaises(SystemExit) as cm:
            self._run(root_arm=True, uid_delta=1, home=foreign_home)

        msg = str(cm.exception)
        self.assertIn(foreign_home, msg, "the refusal names the home")
        self.assertIn(f"owned by uid {os.geteuid()}", msg, "and the uid it found")
        self.assertIn(f"uid {os.geteuid() + 1}", msg, "and the uid it expected")
        self.assertIn("root-owned is not accepted for it either", msg, "the home rule is stricter than .ssh's")
        self.assertEqual(os.listdir(foreign_ssh), ["authorized_keys"], "nothing may be written into it")
        with open(os.path.join(foreign_ssh, "authorized_keys"), encoding="utf-8") as fh:
            self.assertEqual(fh.read(), "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5 not-this-agents\n")
        self.assertEqual(self.chowns, [], "a refused run chowns nothing — neither the dir nor the file")

    def test_the_root_arm_refuses_a_ssh_dir_a_third_user_created_inside_the_accounts_own_home(self):
        # ⭐ CONTROL: delete the `_assert_root_arm_ssh_dir_owner(dfd, …)` call and this reds
        # with *SystemExit not raised* — the run then fchmods 0700, fchowns to the account
        # and appends the seat's key line to a `.ssh` a THIRD account owns.
        #
        # ⛔ THE HOME CHECK CANNOT ANSWER THIS ONE, which is the whole reason the two
        # descriptors are asked separately. The home here IS the account's own real
        # directory — no `fstat` patch on it, the kernel's own answer — and a home the
        # account owns may still be one others can write into (sshd's StrictModes case), so
        # a third uid gets to create the `.ssh` root would chmod, chown and write an ssh key
        # line into. Only asking the `.ssh` descriptor refuses it.
        third = os.geteuid() + 7   # neither the account (this euid) nor root
        ssh_dir = os.path.dirname(self.authz)
        os.makedirs(ssh_dir, mode=0o700)
        with open(os.path.join(ssh_dir, "authorized_keys"), "w", encoding="utf-8") as fh:
            fh.write("ssh-ed25519 AAAAC3NzaC1lZDI1NTE5 a-third-users-key\n")

        with mock.patch.object(os, "fstat", side_effect=self._fstat_reporting_uid(ssh_dir, third)), \
             self.assertRaises(SystemExit) as cm:
            self._run(root_arm=True)

        msg = str(cm.exception)
        self.assertIn(ssh_dir, msg, "the refusal names the .ssh it opened")
        self.assertIn(f"owned by uid {third}", msg, "and the uid it found")
        self.assertIn(f"uid {os.geteuid()} (bridge)", msg, "and the uid it expected")
        self.assertIn("home OTHERS can write into", msg, "and a cause that can actually reach here")
        with open(os.path.join(ssh_dir, "authorized_keys"), encoding="utf-8") as fh:
            self.assertEqual(fh.read(), "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5 a-third-users-key\n")
        self.assertEqual(self.chowns, [], "a refused run chowns nothing — neither the dir nor the file")

    def test_the_root_arm_refuses_a_hardlinked_authorized_keys_and_leaves_the_other_name_untouched(self):
        # ⭐ CONTROL: delete the `st_nlink > 1` refusal in `_open_authorized_keys` and this
        # reds with *SystemExit not raised* — the run appends the forced-command line to
        # that inode and chmods it 0600, i.e. root hands an ssh key line to a file the
        # account merely LINKED. `O_NOFOLLOW` answers only for a symlink: a hard link has no
        # target to decline to follow, so the open just succeeds on the same inode.
        #
        # ⛔ THE FIXTURE IS A REAL HARD LINK, NOTHING IS PATCHED, so what is exercised is
        # the kernel's own `st_nlink`. Only `fs.protected_hardlinks` would otherwise stop
        # this, and nothing in the tool reads that sysctl — the refusal does not depend on
        # it.
        target = os.path.join(self.tmp.name, "root-owned-file")
        with open(target, "w", encoding="utf-8") as fh:
            fh.write("root-owned content\n")
        os.chmod(target, 0o644)
        os.makedirs(os.path.dirname(self.authz), mode=0o700)
        os.link(target, self.authz)

        with self.assertRaises(SystemExit) as cm:
            self._run(root_arm=True)

        msg = str(cm.exception)
        self.assertIn(self.authz, msg, "the refusal names the path")
        self.assertIn("2 hard links", msg, "and the link count it found")
        self.assertIn("protected_hardlinks", msg, "and says it does not depend on the sysctl")
        with open(target, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), "root-owned content\n", "no key line lands on the other name")
        self.assertEqual(oct(os.stat(target).st_mode & 0o777), "0o644", "and it is not chmodded to 0600")
        self.assertEqual(
            len(self.chowns), 1,
            "the `.ssh` dir is chowned before the file is ever opened; the LINKED file never is",
        )

    def test_the_self_account_arm_takes_no_hardlink_refusal(self):
        # ⛔ THE SCOPE OF THE REFUSAL ABOVE, PINNED. On this arm the file is the account's
        # own — it can hardlink and write it with a text editor — so refusing would buy no
        # boundary and would break a legal topology. Widen the check to both arms and this
        # reds.
        target = os.path.join(self.tmp.name, "the-accounts-own-other-name")
        with open(target, "w", encoding="utf-8") as fh:
            fh.write("")
        os.makedirs(os.path.dirname(self.authz), mode=0o700)
        os.link(target, self.authz)

        rc, _ = self._run()

        self.assertEqual(rc, 0)
        self.assertEqual(len(self._authz_lines()), 1)
        self.assertIn("bridge:tools-call --agent=impl", self._authz_lines()[0])
        self.assertEqual(self.chowns, [], "the self-account arm still chowns nothing")

    def test_the_root_arm_still_pins_into_a_root_owned_ssh_inside_the_accounts_own_home(self):
        # ⭐ THE POSITIVE CONTROL FOR THE ALLOWANCE THE TWO REFUSALS ABOVE MUST NOT EAT. A
        # `~/.ssh` created once under `sudo` is owned by root and is ordinary, so
        # `_assert_root_arm_ssh_dir_owner` still accepts uid 0 — and with the HOME pinned
        # to the account's own real directory, a root-owned `.ssh` can only be one that
        # lives there. Delete that `0` from the allowed set and this reds.
        os.makedirs(os.path.dirname(self.authz), mode=0o700)

        with mock.patch.object(os, "fstat", side_effect=self._fstat_reporting_uid(os.path.dirname(self.authz), 0)):
            rc, _ = self._run(root_arm=True)

        self.assertEqual(rc, 0)
        self.assertEqual(len(self._authz_lines()), 1)
        self.assertIn("bridge:tools-call --agent=impl", self._authz_lines()[0])
        self.assertEqual(len(self.chowns), 2, "the root arm chowns the dir and the file it wrote")

    def test_an_ssh_dir_the_account_cannot_chmod_is_named_rather_than_a_traceback(self):
        # A `~/.ssh` created once under `sudo` is owned by root, which is ordinary — and
        # the account's own later run cannot fchmod it. Unguarded, that surfaced as a
        # `PermissionError` traceback out of a provisioning tool. The syscall failing IS
        # the condition, so it is patched: building the fixture would need root.
        os.makedirs(os.path.dirname(self.authz), mode=0o700)

        with mock.patch.object(os, "fchmod", side_effect=PermissionError(1, "Operation not permitted")), \
             self.assertRaises(SystemExit) as cm:
            self._run()

        msg = str(cm.exception)
        self.assertIn("could not chmod 700", msg)
        self.assertIn(os.path.join(self.home, ".ssh"), msg)
        self.assertIn("must be owned by bridge", msg)
        self.assertFalse(os.path.exists(self.authz), "a refused run writes nothing")

    def test_the_root_arm_refuses_to_create_ssh_under_a_home_the_account_does_not_own(self):
        # ⛔ `makedirs` WOULD HAVE INVENTED THE HOME TOO. Creating `.ssh` under a directory
        # somebody else owns puts the account's authorized_keys where that somebody can
        # rewrite it. ⭐ THE SAME REFUSAL AS THE SIBLING ABOVE, ON THE OTHER BRANCH: the
        # home is one descriptor and `.ssh` is opened or created inside it, so the create
        # path and the existing-`.ssh` path are guarded by ONE check rather than by an
        # `lstat` that only the create path ever reached.
        with self.assertRaises(SystemExit) as cm:
            self._run(root_arm=True, uid_delta=1)

        msg = str(cm.exception)
        self.assertIn(self.home, msg)
        self.assertIn(f"owned by uid {os.geteuid()}", msg)
        self.assertFalse(os.path.exists(os.path.join(self.home, ".ssh")), "the refused run created nothing")

    # --- the duplicate-line detector (§1.3 / F9) ---------------------------- #

    def test_a_hand_pinned_line_with_different_options_is_refused_not_appended_to(self):
        # ⭐ CONTROL: delete the `hand_lines` refusal and this reds twice — the run
        # reaches the append branch, prints "appended", and the account ends up with TWO
        # lines for one agent. sshd honours whichever matches first and `bridge:check`
        # FAILs on the ambiguity, from the other side of the box and one step too late.
        hand = 'command="/usr/local/bin/wrapper --agent=impl",no-pty ssh-ed25519 AAAAC3NzaC1lZDI1NTE5 impl'
        os.makedirs(os.path.dirname(self.authz))
        with open(self.authz, "w", encoding="utf-8") as fh:
            fh.write(hand + "\n")

        with self.assertRaises(SystemExit) as cm:
            self._run()

        msg = str(cm.exception)
        self.assertIn("a hand-pinned line for agent impl exists", msg)
        self.assertIn(hand, msg, "the offending line is named, not merely counted")
        self.assertEqual(self._authz_lines(), [hand], "nothing may be appended")

    def test_the_mixed_state_is_reported_rather_than_read_as_already_present(self):
        # A line this tool wrote AND a hand-edited one. "already present (same key)" is a
        # true sentence about the wrong thing, and it would leave the extra line standing.
        self._run()
        hand = 'command="/usr/local/bin/wrapper --agent=impl",no-pty ssh-ed25519 AAAAC3NzaC1lZDI1NTE5 impl'
        with open(self.authz, "a", encoding="utf-8") as fh:
            fh.write(hand + "\n")

        with self.assertRaises(SystemExit) as cm:
            self._run()

        self.assertIn("a hand-pinned line for agent impl exists", str(cm.exception))

    def test_two_tool_shaped_lines_for_one_agent_are_refused_rather_than_read_off_line_zero(self):
        # ⭐ CONTROL: delete the `len(strict_lines) > 1` refusal and this reds — the run
        # then answers off `strict_lines[0]`, prints "already present (same key) — no
        # change" and exits 0 while the SECOND line goes on authorizing another key.
        # Neither existing guard sees it: `hand_lines` excludes everything already strict,
        # and the different-key refusal only ever examines line 0.
        self._run()
        forced = pbt.build_forced_command("impl", "/opt/bridge/artisan", pbt.DEFAULT_FORCED_COMMAND_TIMEOUT)
        with open(_KeyFixtures.other + ".pub", encoding="utf-8") as fh:
            second_key = fh.read().strip("\n")
        with open(self.authz, "a", encoding="utf-8") as fh:
            fh.write(f"{forced} {second_key}\n")
        with open(self.authz, "rb") as fh:
            before = fh.read()

        with self.assertRaises(SystemExit) as cm:
            self._run()

        msg = str(cm.exception)
        self.assertIn("2 lines in", msg)
        self.assertIn(self.authz, msg)
        self.assertIn("line 1: ", msg, "every offending line is named by its position in the file")
        self.assertIn("line 2: ", msg)
        self.assertNotIn("already present", msg)
        with open(self.authz, "rb") as fh:
            self.assertEqual(fh.read(), before, "a refused run leaves the file byte-identical")

    def test_a_pinned_line_running_a_DIFFERENT_artisan_is_refused_not_called_already_present(self):
        # ⭐ CONTROL: delete the `authorized_key_line_prefix(guard_line) != forced` compare
        # and this reds — the run prints "already present (same key)" and exits 0 over a
        # line whose forced command points at ANOTHER checkout's artisan. The strict guard
        # matches on the agent name, so the same key pinned behind the wrong bridge passes
        # it, and every re-run with the right --artisan goes on certifying the wrong one.
        self._run(artisan="/opt/other-bridge/artisan")
        with open(self.authz, "rb") as fh:
            before = fh.read()

        with self.assertRaises(SystemExit) as cm:
            self._run()

        msg = str(cm.exception)
        self.assertIn("runs a DIFFERENT forced command", msg)
        self.assertIn("/opt/other-bridge/artisan", msg, "the line in the file is quoted back")
        self.assertIn("/opt/bridge/artisan", msg, "so is the line this run would write")
        self.assertIn(self.authz, msg)
        with open(self.authz, "rb") as fh:
            self.assertEqual(fh.read(), before, "a refused run leaves the file byte-identical")

    def test_a_commented_out_line_naming_the_agent_is_not_a_hand_pinned_line(self):
        os.makedirs(os.path.dirname(self.authz))
        with open(self.authz, "w", encoding="utf-8") as fh:
            fh.write("# retired: command=\"old --agent=impl\"\n\n")

        rc, out = self._run()

        self.assertEqual(rc, 0)
        self.assertIn("appended the forced-command line", out)

    # --- --expect-fingerprint ------------------------------------------------ #

    def test_a_matching_fingerprint_pins_and_prints_it(self):
        fp = pbt.fingerprint_of_pubkey_file(self.pub_path)
        rc, out = self._run(["--expect-fingerprint", fp])
        self.assertEqual(rc, 0)
        self.assertIn(f"Pinned fingerprint: {fp}", out)

    def test_a_whole_ssh_keygen_line_is_accepted_as_the_expected_value(self):
        line = subprocess.run(
            ["ssh-keygen", "-E", "sha256", "-lf", self.pub_path],
            capture_output=True, text=True, check=True,
        ).stdout.strip()
        self.assertGreater(len(line.split()), 1, "fixture must be the multi-field form")
        self.assertEqual(self._run(["--expect-fingerprint", line])[0], 0)

    def test_a_mismatched_fingerprint_refuses_and_prints_BOTH_values(self):
        # ⭐ CONTROL: weaken the equality in `_assert_expected_fingerprint` to
        # `actual.startswith(expected)` and this reds — the near-miss below is the true
        # fingerprint with its last four characters removed, which is exactly what a
        # truncated copy-paste looks like and exactly what a prefix compare accepts.
        actual = pbt.fingerprint_of_pubkey_file(self.pub_path)
        near_miss = actual[:-4]

        with self.assertRaises(SystemExit) as cm:
            self._run(["--expect-fingerprint", near_miss])

        msg = str(cm.exception)
        self.assertIn("MISMATCH", msg)
        self.assertIn(near_miss, msg)
        self.assertIn(actual, msg)
        self.assertFalse(os.path.exists(self.authz), "a mismatched run must write nothing")

    def test_expect_fingerprint_works_against_a_key_read_from_stdin(self):
        # `ssh-keygen -lf` needs a file and --pubkey-stdin has none, so the stdin arm
        # temp-files the key. The temp file must not survive the run.
        fp = pbt.fingerprint_of_pubkey_file(self.pub_path)
        tool_tmp = tempfile.mkdtemp(dir=self.tmp.name)
        args = pbt.build_parser().parse_args([
            "--role", "a", "--agent", "impl", "--artisan", "/opt/bridge/artisan",
            "--ssh-account", "bridge", "--pubkey-stdin", "--expect-fingerprint", fp,
        ])
        pw = _PwEntry(self.home, os.geteuid())
        buf = io.StringIO()
        with mock.patch("pwd.getpwnam", return_value=pw), \
             mock.patch.object(sys, "stdin", io.StringIO(self.pubkey + "\n")), \
             mock.patch.object(tempfile, "tempdir", tool_tmp), \
             mock.patch.object(os, "chown", side_effect=lambda *a, **k: self.chowns.append((a, k))), \
             contextlib.redirect_stdout(buf):
            rc = pbt.run_role_a(args)

        self.assertEqual(rc, 0)
        self.assertIn(f"Pinned fingerprint: {fp}", buf.getvalue())
        self.assertEqual(os.listdir(tool_tmp), [], "the stdin temp key file must be unlinked")

    def test_the_closing_line_sends_the_seat_to_certify_only(self):
        # §1.5 — the old line sent the operator to `bridge:check --probe-tools-ssh` FROM
        # HOST A, which stamps the client-half ledger row from the wrong box (DL-229).
        _rc, out = self._run()
        self.assertIn("--role b --certify-only --agent impl", out)
        self.assertNotIn("--probe-tools-ssh", out)


class ReadRecordedSshTransport(unittest.TestCase):
    """The pure reader behind `--certify-only`, over its own refusals."""

    def _text(self, doc):
        return json.dumps(doc)

    def test_it_returns_the_env_block_of_the_named_channel(self):
        env = pbt.read_recorded_ssh_transport(
            self._text({"mcpServers": {"chan": {"env": {"BRIDGE_TOOLS_SSH_TARGET": "b@h"}}}}), "chan"
        )
        self.assertEqual(env["BRIDGE_TOOLS_SSH_TARGET"], "b@h")

    def test_unparseable_json_names_the_cause(self):
        with self.assertRaises(ValueError) as cm:
            pbt.read_recorded_ssh_transport("{not json", "chan")
        self.assertIn("could not be parsed as JSON", str(cm.exception))

    def test_a_missing_channel_entry_names_the_channel(self):
        with self.assertRaises(ValueError) as cm:
            pbt.read_recorded_ssh_transport(self._text({"mcpServers": {"other": {}}}), "chan")
        self.assertIn("`mcpServers.chan` entry", str(cm.exception))

    def test_an_entry_with_no_env_block_is_not_an_empty_env(self):
        with self.assertRaises(ValueError) as cm:
            pbt.read_recorded_ssh_transport(self._text({"mcpServers": {"chan": {}}}), "chan")
        self.assertIn("no `env` block", str(cm.exception))


class CertifyOnly(unittest.TestCase):
    """`--role b --certify-only` (card#8971 §1.4): certify the transport THIS SEAT
    RECORDED, without re-deploying anything.

    ⭐ THE KEY PATH IN THESE FIXTURES IS DELIBERATELY NOT THE DERIVED DEFAULT
    (`~/.ssh/<agent>-board-tools`). A fixture that recorded the default would pass
    identically whether the code read the record or re-derived the path from `--agent`,
    which is the one thing these tests exist to tell apart.
    """

    @classmethod
    def setUpClass(cls):
        if _SSH_KEYGEN is None:  # pragma: no cover
            raise unittest.SkipTest("ssh-keygen not on PATH (banner printed at import)")
        _KeyFixtures.build()

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.project = os.path.join(self.tmp.name, "project")
        os.makedirs(self.project)
        self.mcp_path = os.path.join(self.project, ".mcp.json")
        # NOT <home>/.ssh/kanban-solo-board-tools — see the class docstring.
        self.key_dir = os.path.join(self.tmp.name, "elsewhere")
        os.makedirs(self.key_dir)
        self.key_path = os.path.join(self.key_dir, "a-key-with-another-name")
        shutil.copyfile(_KeyFixtures.plain, self.key_path)
        os.chmod(self.key_path, 0o600)
        shutil.copyfile(_KeyFixtures.plain + ".pub", self.key_path + ".pub")

    def _write_mcp(self, env=None, channel="kanbanboard-agent"):
        env = {
            "BRIDGE_TOOLS_SSH_TARGET": "bridge@hostA.example",
            "BRIDGE_TOOLS_SSH_KEY": self.key_path,
            "BRIDGE_TOOLS_SSH_PORT": "2222",
        } if env is None else env
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {channel: {"command": "node", "env": env}}}, fh)

    def _run(self, extra_argv=()):
        argv = [
            "--role", "b", "--certify-only", "--agent", "kanban-solo",
            "--project-dir", self.project, "--channel-name", "kanbanboard-agent",
            *extra_argv,
        ]
        calls = {"self_cert": [], "known_hosts": [], "keygen": [], "deploy": [], "bootstrap": []}
        buf = io.StringIO()
        with mock.patch.object(pbt, "_bootstrap_after_certify",
                               side_effect=lambda *a: calls["bootstrap"].append((a, list(calls["self_cert"]))) or False), \
             mock.patch.object(pbt, "_self_cert",
                               side_effect=lambda *a: calls["self_cert"].append(a) or 0), \
             mock.patch.object(pbt, "_seed_known_hosts",
                               side_effect=lambda *a: calls["known_hosts"].append(a)), \
             mock.patch.object(pbt, "_keygen", side_effect=lambda *a: calls["keygen"].append(a)), \
             mock.patch.object(pbt, "_deploy_snapshot", side_effect=lambda *a: calls["deploy"].append(a)), \
             contextlib.redirect_stdout(buf):
            rc = pbt.main(argv)
        return rc, calls, buf.getvalue()

    def test_an_unsafe_agent_name_is_refused(self):
        self._write_mcp()
        _assert_unsafe_agents_refused(self, self._run)

    def test_it_certifies_with_the_RECORDED_key_and_target(self):
        self._write_mcp()

        rc, calls, out = self._run()

        self.assertEqual(rc, 0)
        # PRESENCE witness: the exact recorded triple reached _self_cert.
        self.assertEqual(calls["self_cert"], [("bridge@hostA.example", self.key_path, "2222")])
        self.assertEqual(calls["known_hosts"], [("hostA.example", "2222")])
        self.assertIn("recorded in this seat's .mcp.json", out)

    def test_it_neither_generates_a_key_nor_deploys_a_snapshot(self):
        # ABSENCE witnesses, paired with the presence one above so a run that did
        # nothing at all cannot pass this class.
        self._write_mcp()

        _rc, calls, _out = self._run()

        self.assertEqual(calls["keygen"], [])
        self.assertEqual(calls["deploy"], [])

    def test_it_bootstraps_after_the_round_trip_over_the_recorded_seat(self):
        # DL-445: the bootstrap runs once, AFTER the certifying call, for this seat's .mcp.json.
        self._write_mcp()

        rc, calls, _out = self._run()

        self.assertEqual(rc, 0)
        (args, self_certs_before), = calls["bootstrap"]
        self.assertEqual(args, ("kanban-solo", self.mcp_path, "kanbanboard-agent"))
        self.assertEqual(len(self_certs_before), 1, "the round-trip came first")

    def test_its_transport_read_does_not_rewrite_the_seats_mcp_json(self):
        # The only write certify-only makes is the bootstrap's (stubbed here to install nothing).
        self._write_mcp()
        with open(self.mcp_path, encoding="utf-8") as fh:
            before = fh.read()

        self._run()

        with open(self.mcp_path, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), before)

    def test_an_absent_mcp_json_says_provision_first(self):
        with self.assertRaises(SystemExit) as cm:
            self._run()
        self.assertIn("provision first", str(cm.exception))

    def test_an_absent_channel_entry_says_provision_first(self):
        self._write_mcp(channel="some-other-channel")
        with self.assertRaises(SystemExit) as cm:
            self._run()
        self.assertIn("provision first", str(cm.exception))

    def test_a_recorded_env_missing_the_KEY_refuses(self):
        # ⛔ Without it the round-trip would fall back to the seat's DEFAULT ssh
        # identity and print a green line for a door this key never opened.
        self._write_mcp(env={"BRIDGE_TOOLS_SSH_TARGET": "bridge@hostA.example"})
        with self.assertRaises(SystemExit) as cm:
            self._run()
        self.assertIn("BRIDGE_TOOLS_SSH_KEY", str(cm.exception))

    def test_a_recorded_env_missing_the_TARGET_refuses(self):
        self._write_mcp(env={"BRIDGE_TOOLS_SSH_KEY": self.key_path})
        with self.assertRaises(SystemExit) as cm:
            self._run()
        self.assertIn("BRIDGE_TOOLS_SSH_TARGET", str(cm.exception))

    def test_a_recorded_key_that_is_no_longer_on_disk_refuses_naming_the_record(self):
        self._write_mcp()
        os.unlink(self.key_path)
        with self.assertRaises(SystemExit) as cm:
            self._run()
        msg = str(cm.exception)
        self.assertIn("records BRIDGE_TOOLS_SSH_KEY", msg)
        self.assertNotIn("--ssh-key", msg.split("Re-run")[0])

    def test_a_recorded_port_that_is_not_a_port_is_a_malformed_record_not_a_traceback(self):
        # ⛔ THE RECORDED VALUE IS AN ARGUMENT TO `ssh -p` / `ssh-keyscan -p`, both of which
        # this leg feeds through `int()`. A record holding "22a" is the same class of
        # malformed record as a missing _KEY, and it gets the same answer — not a
        # ValueError traceback out of a seeding helper three frames down.
        self._write_mcp(env={
            "BRIDGE_TOOLS_SSH_TARGET": "bridge@hostA.example",
            "BRIDGE_TOOLS_SSH_KEY": self.key_path,
            "BRIDGE_TOOLS_SSH_PORT": "22a",
        })

        with self.assertRaises(SystemExit) as cm:
            self._run()

        msg = str(cm.exception)
        self.assertIn("BRIDGE_TOOLS_SSH_PORT='22a'", msg)
        self.assertIn("provision first", msg)

    def test_a_recorded_port_outside_the_port_space_is_refused_the_same_way(self):
        self._write_mcp(env={
            "BRIDGE_TOOLS_SSH_TARGET": "bridge@hostA.example",
            "BRIDGE_TOOLS_SSH_KEY": self.key_path,
            "BRIDGE_TOOLS_SSH_PORT": "70000",
        })

        with self.assertRaises(SystemExit) as cm:
            self._run()

        self.assertIn("not a port number 1-65535", str(cm.exception))

    def test_expect_fingerprint_is_honoured_against_the_RECORDED_key(self):
        # The question it asks here is the one the mode exists for: is the key this seat
        # RECORDED the key the operator pinned? A seat that regenerated its pair after the
        # pin certifies a door it can no longer open.
        self._write_mcp()
        fp = pbt.fingerprint_of_pubkey_file(self.key_path + ".pub")

        rc, calls, _out = self._run(["--expect-fingerprint", fp])

        self.assertEqual(rc, 0)
        self.assertEqual(calls["self_cert"], [("bridge@hostA.example", self.key_path, "2222")])

    def test_a_mismatched_expect_fingerprint_refuses_before_the_round_trip(self):
        self._write_mcp()
        actual = pbt.fingerprint_of_pubkey_file(self.key_path + ".pub")

        with self.assertRaises(SystemExit) as cm:
            self._run(["--expect-fingerprint", actual[:-4]])

        msg = str(cm.exception)
        self.assertIn("MISMATCH", msg)
        self.assertIn(actual, msg)

    def test_certify_only_under_role_a_is_refused_as_a_role_b_flag(self):
        # ⛔ HOST A CANNOT CERTIFY THIS TRANSPORT AT ALL (DL-229) — the round-trip is the
        # SEAT's proof — so accepting the flag here and ignoring it would leave an operator
        # believing the pin had been exercised.
        with self.assertRaises(SystemExit) as cm:
            pbt.main([
                "--role", "a", "--agent", "impl", "--certify-only",
                "--artisan", "/opt/bridge/artisan", "--ssh-account", "bridge",
                "--pubkey-from", self.key_path + ".pub",
            ])
        self.assertIn("--certify-only is a --role b flag", str(cm.exception))

    def test_ssh_target_together_with_certify_only_is_refused(self):
        self._write_mcp()
        with self.assertRaises(SystemExit) as cm:
            self._run(["--ssh-target", "someone@elsewhere"])
        self.assertIn("cannot be given with --certify-only", str(cm.exception))

    def test_ssh_key_together_with_certify_only_is_refused(self):
        self._write_mcp()
        with self.assertRaises(SystemExit) as cm:
            self._run(["--ssh-key", self.key_path])
        self.assertIn("cannot be given with --certify-only", str(cm.exception))

    def test_self_cert_and_certify_only_together_exit_2(self):
        # argparse owns the exclusion, so the conflict is rc 2 and one message.
        with self.assertRaises(SystemExit) as cm, contextlib.redirect_stderr(io.StringIO()):
            pbt.build_parser().parse_args([
                "--role", "b", "--agent", "a", "--certify-only", "--self-cert",
                "--project-dir", "/p", "--channel-name", "c",
            ])
        self.assertEqual(cm.exception.code, 2)

    def test_certify_only_without_project_dir_or_channel_name_refuses(self):
        with self.assertRaises(SystemExit) as cm:
            pbt.main(["--role", "b", "--certify-only", "--agent", "kanban-solo"])
        msg = str(cm.exception)
        self.assertIn("--project-dir", msg)
        self.assertIn("--channel-name", msg)
        # ⭐ AND NOT --ssh-target: that relaxation is the whole point of the mode.
        self.assertNotIn("--ssh-target", msg)


class RoleBFingerprintLine(unittest.TestCase):
    """The `Fingerprint:` line `--role b` prints for the operator (card#8971 §1.2).

    ⭐ ASSERTED OVER REAL STDOUT, THROUGH THE WRAPPER'S OWN PARSER. The same-box wrapper
    reads the pubkey path out of this leg's output by anchoring on the `Same-box:` marker
    (`parse_pubkey_path`); inserting a line ANYWHERE near it is exactly the change that
    silently breaks that parser. Running the real leg and feeding its real stdout to the
    real parser is the only version of this test that could catch it.
    """

    @classmethod
    def setUpClass(cls):
        if _SSH_KEYGEN is None:  # pragma: no cover
            raise unittest.SkipTest("ssh-keygen not on PATH (banner printed at import)")
        _KeyFixtures.build()

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.home = os.path.join(self.tmp.name, "home")
        self.project = os.path.join(self.tmp.name, "project")
        os.makedirs(os.path.join(self.home, ".ssh"))
        os.makedirs(self.project)

    def _run(self, extra_argv=()):
        argv = [
            "--role", "b", "--agent", "kanban-solo",
            "--ssh-target", "bridge@127.0.0.1",
            "--project-dir", self.project,
            "--channel-name", "kanbanboard-agent",
            *extra_argv,
        ]
        args = pbt.build_parser().parse_args(argv)

        def _keygen(agent, key_path):
            shutil.copyfile(_KeyFixtures.plain, key_path)
            os.chmod(key_path, 0o600)
            shutil.copyfile(_KeyFixtures.plain + ".pub", key_path + ".pub")

        # Held on the instance so a run that REFUSES leaves its output readable: what a
        # refusal did NOT print is the assertion for --expect-fingerprint below.
        self.buf = io.StringIO()
        with mock.patch.object(pbt, "_host_b_home", return_value=self.home), \
             mock.patch.object(pbt, "_keygen", side_effect=_keygen), \
             mock.patch.object(pbt, "_deploy_snapshot", return_value=False), \
             mock.patch.object(pbt, "_seed_known_hosts"), \
             contextlib.redirect_stdout(self.buf):
            rc = pbt.run_role_b(args)
        return rc, self.buf.getvalue()

    def test_the_fingerprint_line_is_its_own_line_between_the_key_and_the_marker(self):
        rc, out = self._run()
        self.assertEqual(rc, 0)

        pub_path = os.path.join(self.home, ".ssh", "kanban-solo-board-tools.pub")
        expected = pbt.fingerprint_of_pubkey_file(pub_path)
        lines = out.splitlines()
        fp_line = next(ln for ln in lines if ln.startswith("Fingerprint: "))

        # The whole line is the label and the value: no size, no comment, no key type.
        # The operator retypes this into --expect-fingerprint.
        self.assertEqual(fp_line, f"Fingerprint: {expected}")
        self.assertLess(
            lines.index(fp_line),
            lines.index("Same-box: hand this path to `--role a --pubkey-from`:"),
            "the fingerprint belongs inside the handoff block, before the same-box marker",
        )

    def test_the_same_box_wrappers_parser_still_finds_the_pub_path_in_this_output(self):
        # F18 — the wrapper's fixture and this leg's real output are the same shape, and
        # this is the assertion that keeps them so.
        _rc, out = self._run()
        self.assertEqual(
            sbx.parse_pubkey_path(out),
            os.path.join(self.home, ".ssh", "kanban-solo-board-tools.pub"),
        )

    def test_expect_fingerprint_refuses_before_the_key_is_handed_off(self):
        # ⭐ THE NAME IS THE ASSERTION. A mismatch means this is not the key the operator
        # was told to expect, so a refusal that had already printed the handoff block would
        # have handed off the very thing it refuses — and the seat's transcript would carry
        # a public key line under a step that failed.
        with self.assertRaises(SystemExit) as cm:
            self._run(["--expect-fingerprint", "SHA256:definitely-not-this-key"])
        self.assertIn("MISMATCH", str(cm.exception))

        with open(os.path.join(self.home, ".ssh", "kanban-solo-board-tools.pub"), encoding="utf-8") as fh:
            pubkey_line = fh.read().strip("\n")
        out = self.buf.getvalue()
        self.assertNotIn(pubkey_line, out)
        self.assertNotIn("Public key for the host-A handoff", out)


class ActivationBlock(unittest.TestCase):
    """The block `--role b` prints for a seat whose session is ALREADY RUNNING (card#8984).

    ⭐ ASSERTED OVER REAL STDOUT FROM THE REAL LEG, for the same reason `RoleBFingerprintLine`
    is: this text lands in the middle of an output the same-box wrapper parses and a seat
    reads top-to-bottom, and its POSITION (after the launch line it refers back to) is part
    of what makes it true.

    ⭐ BOTH ARMS ARE COVERED, and the unchanged arm is the one that matters: telling a seat
    its config just changed under a running session is FALSE when the merge was a no-op, and
    an operator ask raised on a false premise is worse than none. `_install_mcp_json` already
    decides that boolean for its own `.mcp.json unchanged` line; this is the same one.
    """

    @classmethod
    def setUpClass(cls):
        if _SSH_KEYGEN is None:  # pragma: no cover
            raise unittest.SkipTest("ssh-keygen not on PATH (banner printed at import)")
        _KeyFixtures.build()

    PHRASE = "/mcp reconnect does not stop the previous channel server — restart the session"

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.home = os.path.join(self.tmp.name, "home")
        self.project = os.path.join(self.tmp.name, "project")
        os.makedirs(os.path.join(self.home, ".ssh"))
        os.makedirs(self.project)

    def _run(self):
        argv = [
            "--role", "b", "--agent", "kanban-solo",
            "--ssh-target", "bridge@127.0.0.1",
            "--project-dir", self.project,
            "--channel-name", "kanbanboard-agent",
        ]
        args = pbt.build_parser().parse_args(argv)

        def _keygen(agent, key_path):
            shutil.copyfile(_KeyFixtures.plain, key_path)
            os.chmod(key_path, 0o600)
            shutil.copyfile(_KeyFixtures.plain + ".pub", key_path + ".pub")

        buf = io.StringIO()
        with mock.patch.object(pbt, "_host_b_home", return_value=self.home), \
             mock.patch.object(pbt, "_keygen", side_effect=_keygen), \
             mock.patch.object(pbt, "_deploy_snapshot", return_value=False), \
             mock.patch.object(pbt, "_seed_known_hosts"), \
             contextlib.redirect_stdout(buf):
            rc = pbt.run_role_b(args)
        return rc, buf.getvalue()

    def test_a_run_that_CHANGED_the_mcp_json_prints_the_activation_block(self):
        rc, out = self._run()

        self.assertEqual(rc, 0)
        self.assertIn(".mcp.json merged:", out)
        # The opening question is what makes every following sentence conditional: on a
        # fresh seat (STEP 1) there is no session and none of it applies.
        self.assertIn(
            "Session already running on this seat WITH channel kanbanboard-agent loaded",
            out,
        )
        self.assertIn(self.PHRASE, out)
        self.assertIn("The restart is the operator's action", out)
        self.assertIn("a seat without GNU screen", out)
        self.assertIn("close the Claude Code session running channel kanbanboard-agent on", out)
        self.assertIn("docs/board-tools-enablement.md § Activating on a running seat", out)
        self.assertIn("No session yet? Start it with the launch line above.", out)

    def test_the_block_lands_AFTER_the_launch_line_it_refers_back_to(self):
        # "start it again with the launch line above" is only true if the launch line is
        # above it. DL-347 Decision 4's same-box parser reads marker -> next non-blank
        # line, and both the marker and its line are earlier still, so this is additive
        # to that block rather than inside it.
        _rc, out = self._run()
        lines = out.splitlines()
        launch = next(i for i, ln in enumerate(lines) if "--dangerously-load-development-channels" in ln)
        phrase = next(i for i, ln in enumerate(lines) if self.PHRASE in ln)
        marker = next(i for i, ln in enumerate(lines) if ln.startswith("Same-box: hand this path"))
        self.assertLess(marker, launch)
        self.assertLess(launch, phrase)

    def test_a_run_that_changed_NOTHING_prints_no_activation_block(self):
        # ⛔ THE ABSENCE ARM. First run writes the file; the second merges to byte-identical
        # content and installs nothing, so there is no new config for a running session to
        # pick up and nothing to ask an operator for.
        rc1, out1 = self._run()
        self.assertEqual(rc1, 0)
        self.assertIn(self.PHRASE, out1)

        rc2, out2 = self._run()

        self.assertEqual(rc2, 0)
        self.assertIn(".mcp.json unchanged:", out2)
        self.assertNotIn(self.PHRASE, out2)
        self.assertNotIn("Session already running on this seat", out2)


class ActivationBlockOnSnapshotReplacement(unittest.TestCase):
    """⛔ THE SECOND TRIGGER, and the one that arrived SILENTLY (card#8984 review r1).

    `--role b` writes TWO things a running channel server would have to restart to pick
    up: the merged `.mcp.json`, and the deployed connector under `.channel-server/`. They
    move INDEPENDENTLY — the merged config holds args, the ssh target and the channel
    name, nothing version-derived — so a version bump replaces the seat's live connector
    while `.mcp.json` stays byte-identical. Gated on the merge alone, that seat was told
    `.mcp.json unchanged:` and nothing else, while its running session went on executing
    the connector that had just been renamed aside.

    ⭐ THE REAL `_deploy_snapshot` RUNS HERE — that is the whole point of this class next
    to `ActivationBlock`, which stubs it. The claim under test is that the bool the deploy
    step already decides its own `replacing stale snapshot` line on is the bool the gate
    reads; stubbing the step would test the stub's bool instead. `_require_node_20` and
    `_npm_ci` are stubbed because a node runtime and a network `npm ci` are not the
    subject (the same seam `StaleSnapshotRetention` uses).

    ⭐ ARM (b) ASSERTS `.mcp.json unchanged:` BESIDE THE BLOCK. Without it the arm would
    pass on a run where the merge happened to change too, proving the merge gate over
    again rather than the snapshot one.
    """

    @classmethod
    def setUpClass(cls):
        if _SSH_KEYGEN is None:  # pragma: no cover
            raise unittest.SkipTest("ssh-keygen not on PATH (banner printed at import)")
        _KeyFixtures.build()

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.home = os.path.join(self.tmp.name, "home")
        self.project = os.path.join(self.tmp.name, "project")
        os.makedirs(os.path.join(self.home, ".ssh"))
        os.makedirs(self.project)
        self.deploy = os.path.join(self.project, ".channel-server")

        # A stand-in for examples/channel-servers/: `_deploy_snapshot` reads only its
        # package.json version and copytrees the rest, and copying the real tree would
        # put its node_modules-less bulk in every run of this class.
        self.bundled = os.path.join(self.tmp.name, "bundled")
        os.makedirs(self.bundled)
        self._write_version(self.bundled, "0.9.0")
        with open(os.path.join(self.bundled, pbt.CHANNEL_MJS_BASENAME), "w", encoding="utf-8") as fh:
            fh.write("// bundled connector\n")

    @staticmethod
    def _write_version(d, version):
        with open(os.path.join(d, "package.json"), "w", encoding="utf-8") as fh:
            json.dump({"version": version}, fh)

    def _run(self):
        argv = [
            "--role", "b", "--agent", "kanban-solo",
            "--ssh-target", "bridge@127.0.0.1",
            "--project-dir", self.project,
            "--channel-name", "kanbanboard-agent",
        ]
        args = pbt.build_parser().parse_args(argv)

        def _keygen(agent, key_path):
            shutil.copyfile(_KeyFixtures.plain, key_path)
            os.chmod(key_path, 0o600)
            shutil.copyfile(_KeyFixtures.plain + ".pub", key_path + ".pub")

        buf = io.StringIO()
        with mock.patch.object(pbt, "_host_b_home", return_value=self.home), \
             mock.patch.object(pbt, "_keygen", side_effect=_keygen), \
             mock.patch.object(pbt, "_bundled_snapshot_dir", return_value=self.bundled), \
             mock.patch.object(pbt, "_require_node_20"), \
             mock.patch.object(pbt, "_npm_ci"), \
             mock.patch.object(pbt, "_seed_known_hosts"), \
             contextlib.redirect_stdout(buf):
            rc = pbt.run_role_b(args)
        return rc, buf.getvalue()

    def test_a_first_run_deploys_the_snapshot_and_prints_the_block(self):
        rc, out = self._run()

        self.assertEqual(rc, 0)
        self.assertIn("deployed channel-server snapshot 0.9.0 to", out)
        self.assertIn(ActivationBlock.PHRASE, out)

    def test_a_REPLACED_snapshot_prints_the_block_even_though_the_mcp_json_did_not_move(self):
        # RED-when-reverted: gate the block on `mcp_changed` alone and this run prints
        # `replacing stale snapshot …` followed by `.mcp.json unchanged:` and silence —
        # the reviewer's measured repro, and the seat's session is left running the
        # connector that was just renamed aside.
        rc1, _out1 = self._run()
        self.assertEqual(rc1, 0)
        # The deployed connector is now OLDER than the bundled one — the state a version
        # bump puts a re-provisioned seat in.
        self._write_version(self.deploy, "0.1.0")

        rc2, out2 = self._run()

        self.assertEqual(rc2, 0)
        self.assertIn("replacing stale snapshot (deployed 0.1.0 < bundled 0.9.0).", out2)
        # ⭐ The merge is a NO-OP on this run, so the block below can only have come from
        # the snapshot derivation.
        self.assertIn(".mcp.json unchanged:", out2)
        self.assertNotIn(".mcp.json merged:", out2)
        self.assertIn(ActivationBlock.PHRASE, out2)
        self.assertIn("Session already running on this seat WITH channel kanbanboard-agent loaded", out2)

    def test_neither_write_moving_prints_no_block(self):
        # ⛔ THE CONTROL. Same two runs, minus the version skew: nothing this run wrote
        # moved, so there is nothing for a running session to pick up and no operator ask
        # to raise. Without this arm the two above would pass on a gate hard-wired True.
        rc1, _out1 = self._run()
        self.assertEqual(rc1, 0)

        rc2, out2 = self._run()

        self.assertEqual(rc2, 0)
        self.assertIn("channel-server snapshot up to date (deployed 0.9.0 >= bundled 0.9.0).", out2)
        self.assertIn(".mcp.json unchanged:", out2)
        self.assertNotIn(ActivationBlock.PHRASE, out2)
        self.assertNotIn("Session already running on this seat", out2)


class CertifyOnlyPrintsNoActivationBlock(unittest.TestCase):
    """`--certify-only` is dispatched to `run_certify_only` BEFORE `run_role_b` and never
    reaches it — so, when its bootstrap changes nothing (stubbed so here), it must raise no
    restart ask.

    Stated as what it is: REGRESSION COVER FOR THE DISPATCH ORDER, not a second policy. If
    `--certify-only` ever started falling through into `run_role_b`, the visible symptom
    would be a seat being told to hand its operator a restart for a merge that never
    happened.
    """

    @classmethod
    def setUpClass(cls):
        if _SSH_KEYGEN is None:  # pragma: no cover
            raise unittest.SkipTest("ssh-keygen not on PATH (banner printed at import)")
        _KeyFixtures.build()

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.project = os.path.join(self.tmp.name, "project")
        os.makedirs(self.project)
        self.key_path = os.path.join(self.tmp.name, "a-key-with-another-name")
        shutil.copyfile(_KeyFixtures.plain, self.key_path)
        os.chmod(self.key_path, 0o600)
        shutil.copyfile(_KeyFixtures.plain + ".pub", self.key_path + ".pub")
        with open(os.path.join(self.project, ".mcp.json"), "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {"kanbanboard-agent": {"command": "node", "env": {
                "BRIDGE_TOOLS_SSH_TARGET": "bridge@hostA.example",
                "BRIDGE_TOOLS_SSH_KEY": self.key_path,
            }}}}, fh)

    def test_certify_only_output_carries_no_activation_phrase(self):
        argv = [
            "--role", "b", "--certify-only", "--agent", "kanban-solo",
            "--project-dir", self.project, "--channel-name", "kanbanboard-agent",
        ]
        buf = io.StringIO()
        with mock.patch.object(pbt, "_self_cert", return_value=0), \
             mock.patch.object(pbt, "_seed_known_hosts"), \
             mock.patch.object(pbt, "_deploy_snapshot", return_value=False), \
             mock.patch.object(pbt, "_bootstrap_after_certify", return_value=False), \
             contextlib.redirect_stdout(buf):
            rc = pbt.main(argv)
        out = buf.getvalue()

        self.assertEqual(rc, 0)
        # PRESENCE witness first, so a run that printed nothing cannot pass this.
        self.assertIn("recorded in this seat's .mcp.json", out)
        self.assertNotIn(ActivationBlock.PHRASE, out)

    def test_a_certify_only_bootstrap_that_repoints_mcp_json_raises_the_restart_ask(self):
        argv = [
            "--role", "b", "--certify-only", "--agent", "kanban-solo",
            "--project-dir", self.project, "--channel-name", "kanbanboard-agent",
        ]
        buf = io.StringIO()
        with mock.patch.object(pbt, "_self_cert", return_value=0), \
             mock.patch.object(pbt, "_seed_known_hosts"), \
             mock.patch.object(pbt, "_bootstrap_after_certify", return_value=True), \
             contextlib.redirect_stdout(buf):
            rc = pbt.main(argv)
        self.assertEqual(rc, 0)
        self.assertIn(ActivationBlock.PHRASE, buf.getvalue())


class ClientEntryRecognition(unittest.TestCase):
    """A client root's `entry.mjs` is ours by LAYOUT; any other `entry.mjs` is foreign."""

    def test_the_layout_is_what_makes_an_entry_ours(self):
        self.assertTrue(pbt.is_client_entry("/home/a/.local/share/agent-webhook-bridge/client/kb-agent/entry.mjs"))
        self.assertTrue(pbt.is_client_entry("C:\\Users\\a\\AppData\\Local\\agent-webhook-bridge\\client\\kb\\entry.mjs"))
        for foreign in ("entry.mjs", "/srv/other/entry.mjs", "/x/client/kb/entry.mjs",
                        "/x/agent-webhook-bridge/client/KB/entry.mjs", "/x/agent-webhook-bridge/client/kb/main.mjs"):
            self.assertFalse(pbt.is_client_entry(foreign), foreign)

    def _existing(self, args):
        return json.dumps({"mcpServers": {"chan": {"command": "node", "args": args, "env": {"K": "v"}}}})

    def test_merge_accepts_a_bootstrapped_entry_as_ours(self):
        entry = "/h/.local/share/agent-webhook-bridge/client/chan/entry.mjs"
        merged = pbt.merge_mcp_json(self._existing([entry]), "chan", entry, {}, resolve=_IDENTITY)
        self.assertEqual(merged["mcpServers"]["chan"]["args"], [entry])
        self.assertEqual(merged["mcpServers"]["chan"]["env"], {"K": "v"})

    def test_merge_still_refuses_a_foreign_entry_mjs(self):
        with self.assertRaisesRegex(ValueError, "held by a foreign server"):
            pbt.merge_mcp_json(self._existing(["/srv/other/entry.mjs"]), "chan", "/x/entry.mjs", {}, resolve=_IDENTITY)

    def test_a_symlink_inside_the_layout_is_still_ours(self):
        # Review r1: matching only the RESOLVED path refused a seat whose agent-webhook-bridge/ dir is a link.
        with tempfile.TemporaryDirectory() as tmp:
            real = os.path.join(tmp, "elsewhere", "awb")
            os.makedirs(os.path.join(real, "client", "chan"))
            open(os.path.join(real, "client", "chan", "entry.mjs"), "w").close()
            os.makedirs(os.path.join(tmp, "data"))
            os.symlink(real, os.path.join(tmp, "data", "agent-webhook-bridge"))
            entry = os.path.join(tmp, "data", "agent-webhook-bridge", "client", "chan", "entry.mjs")
            self.assertEqual(pbt.recorded_client_entry(self._existing([entry]), "chan"), entry)
            merged = pbt.merge_mcp_json(self._existing([entry]), "chan", entry, {})
            self.assertEqual(merged["mcpServers"]["chan"]["args"], [entry])

    def test_recorded_client_entry_reads_only_a_client_root(self):
        entry = "/h/.local/share/agent-webhook-bridge/client/chan/entry.mjs"
        self.assertEqual(pbt.recorded_client_entry(self._existing([entry]), "chan", resolve=_IDENTITY), entry)
        self.assertIsNone(pbt.recorded_client_entry(self._existing(["/p/.channel-server/" + pbt.CHANNEL_MJS_BASENAME]), "chan", resolve=_IDENTITY))
        self.assertIsNone(pbt.recorded_client_entry(None, "chan"))
        self.assertIsNone(pbt.recorded_client_entry("{not json", "chan"))
        self.assertIsNone(pbt.recorded_client_entry(self._existing([entry]), "other", resolve=_IDENTITY))


class ClientRoot(unittest.TestCase):
    def test_posix_uses_an_absolute_xdg_data_home(self):
        self.assertEqual(pbt.client_root("kb", {"XDG_DATA_HOME": "/d", "HOME": "/h"}, "posix"),
                         "/d/agent-webhook-bridge/client/kb")

    def test_posix_ignores_a_relative_xdg_data_home(self):
        self.assertEqual(pbt.client_root("kb", {"XDG_DATA_HOME": "rel", "HOME": "/h"}, "posix"),
                         "/h/.local/share/agent-webhook-bridge/client/kb")

    def test_windows_uses_localappdata(self):
        self.assertEqual(pbt.client_root("kb", {"LOCALAPPDATA": "C:\\Users\\a\\AppData\\Local"}, "nt"),
                         "C:\\Users\\a\\AppData\\Local\\agent-webhook-bridge\\client\\kb")

    def test_refusals(self):
        with self.assertRaisesRegex(ValueError, "LOCALAPPDATA"):
            pbt.client_root("kb", {}, "nt")
        with self.assertRaisesRegex(ValueError, "must match"):
            pbt.client_root("../kb", {"HOME": "/h"}, "posix")

    def test_every_root_it_places_holds_an_entry_the_merge_recognises(self):
        for root in (pbt.client_root("kb", {"HOME": "/h"}, "posix"),
                     pbt.client_root("kb", {"LOCALAPPDATA": "C:\\L"}, "nt")):
            sep = "\\" if root.startswith("C:") else "/"
            self.assertTrue(pbt.is_client_entry(root + sep + pbt.CLIENT_ENTRY_BASENAME), root)


class BootstrapEnv(unittest.TestCase):
    """The bootstrap's environment is built as a launch builds the channel server's: this process's
    environment overlaid by the recorded env, with Claude Code's `${VAR}` expansion."""

    def test_the_recorded_env_overlays_this_one_and_unrecorded_door_keys_are_named(self):
        env, inherited = pbt.bootstrap_env(
            {"BRIDGE_TOOLS_ENDPOINT": "http://127.0.0.1:8/agent-tools/call"},
            {"PATH": "/bin", "BRIDGE_TOOLS_ENDPOINT": "http://elsewhere/agent-tools/call", "BRIDGE_TOOLS_TOKEN": "t",
             "BRIDGE_CHANNEL_TOKEN": "c", "BRIDGE_CHANNEL_NAME": "n"},
        )
        self.assertEqual(env, {"PATH": "/bin", "BRIDGE_TOOLS_ENDPOINT": "http://127.0.0.1:8/agent-tools/call",
                               "BRIDGE_TOOLS_TOKEN": "t", "BRIDGE_CHANNEL_TOKEN": "c", "BRIDGE_CHANNEL_NAME": "n"})
        # BRIDGE_CHANNEL_TOKEN is resolveToolsToken's fallback bearer (review r2); the channel NAME is not a door key.
        self.assertEqual(inherited, ["BRIDGE_CHANNEL_TOKEN", "BRIDGE_TOOLS_TOKEN"])

    def test_expansion_follows_claude_code(self):
        env, _ = pbt.bootstrap_env(
            {"A": "Bearer ${TOK}", "B": "${UNSET:-fallback}", "C": "${EMPTY:-fallback}", "D": "plain"},
            {"TOK": "s3cret", "EMPTY": ""},
        )
        self.assertEqual((env["A"], env["B"], env["C"], env["D"]), ("Bearer s3cret", "fallback", "", "plain"))

    def test_an_unset_reference_with_no_default_or_a_non_string_is_refused(self):
        with self.assertRaisesRegex(ValueError, "reference to TOKEN, which is not set"):
            pbt.bootstrap_env({"BRIDGE_TOOLS_TOKEN": "${TOKEN}"}, {})
        with self.assertRaisesRegex(ValueError, "not a string"):
            pbt.bootstrap_env({"BRIDGE_TOOLS_SSH_PORT": 22}, {})


class BootstrapClientEntryPoint(unittest.TestCase):
    """`--role b --bootstrap-client`, with the updater stubbed: what the provisioner itself owns."""

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.project = os.path.join(self.tmp.name, "project")
        os.makedirs(self.project)
        self.mcp_path = os.path.join(self.project, ".mcp.json")
        self.data = os.path.join(self.tmp.name, "data")
        self.root = os.path.join(self.data, "agent-webhook-bridge", "client", "chan")
        self.legacy = os.path.join(self.project, ".channel-server", pbt.CHANNEL_MJS_BASENAME)
        self.env = {"BRIDGE_TOOLS_ENDPOINT": "http://127.0.0.1:9/agent-tools/call", "BRIDGE_TOOLS_TOKEN": "s3cret"}
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {"chan": {"command": "node", "args": [self.legacy], "env": self.env}}}, fh)
        with open(self.mcp_path, encoding="utf-8") as fh:
            self.before = fh.read()

    def _run(self, rc=0, writes_entry=True, extra=(), edit_mcp_to=None, environ=None):
        seen = []

        def fake_run(cmd, env=None, cwd=None, check=False):
            seen.append((cmd, env, cwd))
            if edit_mcp_to is not None:
                with open(self.mcp_path, "w", encoding="utf-8") as fh:
                    fh.write(edit_mcp_to)
            if rc == 0 and writes_entry:
                os.makedirs(self.root, exist_ok=True)
                open(os.path.join(self.root, "entry.mjs"), "w").close()
            return mock.Mock(returncode=rc)

        argv = ["--role", "b", "--agent", "a", "--bootstrap-client", "--project-dir", self.project,
                "--channel-name", "chan", *extra]
        self.out = io.StringIO()
        with mock.patch.dict(os.environ, {"XDG_DATA_HOME": self.data, **(environ or {})}), \
             mock.patch.object(pbt, "_require_node_20"), \
             mock.patch.object(pbt.subprocess, "run", side_effect=fake_run), \
             contextlib.redirect_stdout(self.out):
            rc_out = pbt.main(argv)
        return rc_out, seen

    def _mcp(self):
        with open(self.mcp_path, encoding="utf-8") as fh:
            return fh.read()

    def test_success_points_the_channel_at_the_root_entry_and_keeps_its_env(self):
        rc, seen = self._run()
        self.assertEqual(rc, 0)
        (cmd, env, cwd), = seen
        self.assertEqual(cmd[1:], [os.path.join(pbt._bundled_snapshot_dir(), "client-update.mjs"), "bootstrap", "--root", self.root,
                                   "--agent", "a"])
        self.assertEqual(cwd, self.project, "the updater runs in the project dir, as a session does")
        self.assertNotIn("s3cret", " ".join(cmd), "the token never reaches an argv")
        self.assertEqual(env["BRIDGE_TOOLS_TOKEN"], "s3cret")
        entry = json.loads(self._mcp())["mcpServers"]["chan"]
        self.assertEqual(entry["args"], [os.path.join(self.root, "entry.mjs")])
        self.assertEqual(entry["env"], self.env)

    def test_an_unrecorded_door_key_in_this_shell_is_named_never_its_value(self):
        rc, _ = self._run(environ={"BRIDGE_TOOLS_SSH_PORT": "2222", "BRIDGE_CHANNEL_TOKEN": "inherited-secret"})
        self.assertEqual(rc, 0)
        out = self.out.getvalue()
        self.assertIn("note: BRIDGE_TOOLS_SSH_PORT is set in this shell and not recorded", out)
        self.assertIn("note: BRIDGE_CHANNEL_TOKEN is set in this shell and not recorded", out)
        self.assertNotIn("inherited-secret", out)

    def test_a_second_bootstrap_is_accepted_and_changes_nothing(self):
        # RED-when-reverted (r3-M1): the merge refused its own entry.mjs, so the named recovery for a
        # broken updater — bootstrapping again — failed on every seat that had ever been bootstrapped.
        self._run()
        after_first = self._mcp()
        rc, _ = self._run()
        self.assertEqual(rc, 0)
        self.assertEqual(self._mcp(), after_first)

    def test_a_failed_bootstrap_leaves_mcp_json_untouched(self):
        with self.assertRaises(SystemExit) as cm:
            self._run(rc=1)
        self.assertIn(".mcp.json is unchanged", str(cm.exception))
        self.assertEqual(self._mcp(), self.before)

    def test_a_failed_bootstrap_onto_a_root_that_already_has_an_entry_is_still_a_failure(self):
        # The exit code decides, not what happens to be on disk: a refused re-bootstrap (a downgrade,
        # approval owed) leaves the earlier install's entry.mjs in place.
        os.makedirs(self.root)
        open(os.path.join(self.root, "entry.mjs"), "w").close()
        with self.assertRaises(SystemExit) as cm:
            self._run(rc=1)
        self.assertIn("did not complete", str(cm.exception))
        self.assertEqual(self._mcp(), self.before)

    def test_a_mcp_json_edited_while_the_bootstrap_ran_is_left_as_edited(self):
        edited = self.before.replace("s3cret", "rotated")
        with self.assertRaises(SystemExit) as cm:
            self._run(edit_mcp_to=edited)
        self.assertIn("changed while the bootstrap ran", str(cm.exception))
        self.assertEqual(self._mcp(), edited)

    def test_nothing_offered_is_a_failure_when_bootstrapping_is_the_request(self):
        with self.assertRaises(SystemExit) as cm:
            self._run(rc=pbt.BOOTSTRAP_NOTHING_OFFERED)
        self.assertIn("offers this seat no client to install right now", str(cm.exception))
        self.assertEqual(self._mcp(), self.before)

    def test_nothing_offered_keeps_the_legacy_server_when_an_entry_point_asks_for_the_fallback(self):
        seen = []

        def fake_run(cmd, env=None, cwd=None, check=False):
            seen.append(cmd)
            return mock.Mock(returncode=pbt.BOOTSTRAP_NOTHING_OFFERED)

        out = io.StringIO()
        with mock.patch.dict(os.environ, {"XDG_DATA_HOME": self.data}), \
             mock.patch.object(pbt, "_require_node_20"), \
             mock.patch.object(pbt.subprocess, "run", side_effect=fake_run), \
             contextlib.redirect_stdout(out):
            changed = pbt._bootstrap_after_certify("a", self.mcp_path, "chan")
        self.assertFalse(changed)
        self.assertEqual(len(seen), 1)
        self.assertIn("CLIENT NOT BOOTSTRAPPED", out.getvalue())
        self.assertIn("does NOT update itself", out.getvalue())
        self.assertEqual(self._mcp(), self.before)

    def test_a_real_failure_is_still_a_failure_under_the_fallback(self):
        with mock.patch.dict(os.environ, {"XDG_DATA_HOME": self.data}), \
             mock.patch.object(pbt, "_require_node_20"), \
             mock.patch.object(pbt.subprocess, "run", return_value=mock.Mock(returncode=1)), \
             contextlib.redirect_stdout(io.StringIO()), \
             self.assertRaises(SystemExit) as cm:
            pbt._bootstrap_after_certify("a", self.mcp_path, "chan")
        self.assertIn("did not complete", str(cm.exception))
        self.assertEqual(self._mcp(), self.before)

    def test_a_recorded_root_entry_that_is_gone_is_bootstrapped_again_without_the_fallback(self):
        # Review r2: "already on its client root" was printed for a seat whose entry.mjs is gone —
        # a green certify for a seat that cannot start. It is reinstalled, and nothing offered is a
        # failure there (the fallback would leave it unable to start).
        entry = os.path.join(self.root, "entry.mjs")
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {"chan": {"command": "node", "args": [entry], "env": self.env}}}, fh)
        out = io.StringIO()
        with mock.patch.dict(os.environ, {"XDG_DATA_HOME": self.data}), \
             mock.patch.object(pbt, "_require_node_20"), \
             mock.patch.object(pbt.subprocess, "run", return_value=mock.Mock(returncode=pbt.BOOTSTRAP_NOTHING_OFFERED)), \
             contextlib.redirect_stdout(out), \
             self.assertRaises(SystemExit) as cm:
            pbt._bootstrap_after_certify("a", self.mcp_path, "chan")
        self.assertIn("does not exist — bootstrapping it again", out.getvalue())
        self.assertIn("offers this seat no client", str(cm.exception))
        # Review r3: never "keeps the channel server it had" — that is the missing file — and the way out is named.
        self.assertNotIn("keeps the channel server it had", str(cm.exception))
        self.assertIn("Run `--role b` to deploy the legacy snapshot", str(cm.exception))
        self.assertNotIn("already starts from its client root", out.getvalue())

    def _gone_entry_seat(self):
        entry = os.path.join(self.root, "entry.mjs")
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {"chan": {"command": "node", "args": [entry], "env": self.env}}}, fh)
        # In the provisioner's own serialisation, so a reinstall writing the same path back is byte-identical.
        text = self._mcp()
        pbt._install_mcp_json(self.mcp_path, pbt.merge_mcp_json(text, "chan", entry, {}), text)
        return entry

    def test_a_gone_root_entry_whose_reinstall_fails_is_not_said_to_keep_its_server(self):
        # Coordinator SF1: the exit≠0 arm said "keeps the channel server it had" — the missing file.
        self._gone_entry_seat()
        with mock.patch.dict(os.environ, {"XDG_DATA_HOME": self.data}), \
             mock.patch.object(pbt, "_require_node_20"), \
             mock.patch.object(pbt.subprocess, "run", return_value=mock.Mock(returncode=1)), \
             contextlib.redirect_stdout(io.StringIO()), \
             self.assertRaises(SystemExit) as cm:
            pbt._bootstrap_after_certify("a", self.mcp_path, "chan")
        self.assertIn("did not complete (exit 1", str(cm.exception))
        self.assertNotIn("keeps the channel server it had", str(cm.exception))
        self.assertIn("so this seat cannot start", str(cm.exception))
        self.assertIn("Run `--role b` to deploy the legacy snapshot", str(cm.exception))

    def test_a_gone_root_entry_reinstalled_owes_the_activation_block(self):
        # Coordinator SF2: .mcp.json is byte-identical after the reinstall, yet a running session must
        # restart to start from the entry that now exists — certify-only prints the block on True.
        entry = self._gone_entry_seat()
        before = self._mcp()

        def fake_run(cmd, env=None, cwd=None, check=False):
            os.makedirs(self.root, exist_ok=True)
            open(entry, "w").close()
            return mock.Mock(returncode=0)

        with mock.patch.dict(os.environ, {"XDG_DATA_HOME": self.data}), \
             mock.patch.object(pbt, "_require_node_20"), \
             mock.patch.object(pbt.subprocess, "run", side_effect=fake_run), \
             contextlib.redirect_stdout(io.StringIO()):
            self.assertTrue(pbt._bootstrap_after_certify("a", self.mcp_path, "chan"))
        self.assertEqual(self._mcp(), before, "the same path is written back")

    def test_an_explicit_bootstrap_over_a_gone_entry_prints_the_activation_block(self):
        # The same through --bootstrap-client, end to end: the block itself is printed.
        self._gone_entry_seat()
        rc, _ = self._run()
        self.assertEqual(rc, 0)
        self.assertIn(f"Session already running on this seat WITH channel chan loaded", self.out.getvalue())

    def test_an_entry_point_leaves_a_seat_already_on_its_client_root_alone(self):
        entry = os.path.join(self.root, "entry.mjs")
        os.makedirs(self.root)
        open(entry, "w").close()
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {"chan": {"command": "node", "args": [entry], "env": self.env}}}, fh)
        out = io.StringIO()
        with mock.patch.object(pbt.subprocess, "run") as run, contextlib.redirect_stdout(out):
            self.assertFalse(pbt._bootstrap_after_certify("a", self.mcp_path, "chan"))
        run.assert_not_called()
        self.assertIn("already starts from its client root", out.getvalue())

    def test_success_with_no_entry_written_is_refused_not_trusted(self):
        with self.assertRaises(SystemExit) as cm:
            self._run(writes_entry=False)
        self.assertIn("does not exist", str(cm.exception))
        self.assertEqual(self._mcp(), self.before)

    def test_a_foreign_entry_is_refused_before_anything_is_installed(self):
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {"chan": {"command": "node", "args": ["/srv/other.mjs"], "env": self.env}}}, fh)
        with self.assertRaises(SystemExit) as cm:
            _, seen = self._run()
        self.assertIn("foreign server", str(cm.exception))
        self.assertFalse(os.path.exists(self.root), "nothing was installed")

    def test_transport_flags_are_refused(self):
        for flag in (["--ssh-target", "b@h"], ["--ssh-port", "22"], ["--ssh-key", "/k"]):
            with self.subTest(flag=flag[0]):
                with self.assertRaises(SystemExit) as cm:
                    self._run(extra=flag)
                self.assertIn("cannot be given with --bootstrap-client", str(cm.exception))

    def test_an_unsafe_agent_name_is_refused(self):
        _assert_unsafe_agents_refused(self, lambda argv: self._run(extra=argv))

    def test_it_is_a_role_b_flag(self):
        with self.assertRaises(SystemExit) as cm:
            pbt.main(["--role", "a", "--agent", "a", "--bootstrap-client"])
        self.assertIn("--role b flag", str(cm.exception))

    def test_it_excludes_the_other_certify_modes_at_the_parser(self):
        with contextlib.redirect_stderr(io.StringIO()), self.assertRaises(SystemExit) as cm:
            pbt.build_parser().parse_args(["--role", "b", "--agent", "a", "--bootstrap-client", "--self-cert"])
        self.assertEqual(cm.exception.code, 2)


_NODE = shutil.which("node")
_NODE_OK = False
if _NODE is not None:
    try:
        _NODE_OK = int(subprocess.run([_NODE, "-p", "process.versions.node.split('.')[0]"],
                                      capture_output=True, text=True, check=True).stdout.strip()) >= 20
    except (OSError, ValueError, subprocess.CalledProcessError):  # pragma: no cover
        _NODE_OK = False
if not _NODE_OK:  # pragma: no cover — CI sets node up
    print(
        "\n*** bin/test_provision_board_tools.py: node >= 20 NOT on PATH — the whole "
        "BootstrapClientEndToEnd class SKIPS. --bootstrap-client is NOT exercised against a bridge "
        "by this run. ***\n",
        file=sys.stderr,
    )

# A fixture bridge speaking the client-update door, from the channel server's own test fixture
# (examples/channel-servers/tests/client-update-fixture.mjs): stdlib only, no node_modules needed.
_FIXTURE_BRIDGE = """
import { fixtureBridge, goodPack } from %s;
const cfg = JSON.parse(process.argv[1]);
const bridge = await fixtureBridge({ after() {} }, { published: cfg.release ? goodPack(cfg.release) : null, offer: cfg.offer, owed: cfg.owed });
process.stdout.write(JSON.stringify({ endpoint: bridge.endpoint, token: bridge.state.token }) + '\\n');
process.stdin.on('end', () => { process.stdout.write(JSON.stringify(bridge.requests.map((r) => r.body.op)) + '\\n'); process.exit(0); });
process.stdin.resume();
"""


@unittest.skipUnless(_NODE_OK, "node >= 20 not on PATH (banner printed at import)")
class BootstrapClientEndToEnd(unittest.TestCase):
    """`--role b --bootstrap-client` through the REAL updater against a fixture bridge over HTTP."""

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.project = os.path.join(self.tmp.name, "project")
        os.makedirs(self.project)
        self.mcp_path = os.path.join(self.project, ".mcp.json")
        self.data = os.path.join(self.tmp.name, "data")
        self.root = os.path.join(self.data, "agent-webhook-bridge", "client", "cu-test")

    def _bridge(self, **cfg):
        fixture = os.path.join(pbt._bundled_snapshot_dir(), "tests", "client-update-fixture.mjs")
        script = _FIXTURE_BRIDGE % json.dumps(pathlib_uri(fixture))
        proc = subprocess.Popen([_NODE, "--input-type=module", "-e", script, json.dumps(cfg)],
                                stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
        def stop():
            if proc.poll() is None:
                proc.kill()
                proc.wait(timeout=10)
            for pipe in (proc.stdin, proc.stdout):
                if not pipe.closed:
                    pipe.close()

        self.addCleanup(stop)
        info = json.loads(proc.stdout.readline())

        def requests():
            proc.stdin.close()
            ops = json.loads(proc.stdout.readline())
            proc.wait(timeout=10)
            return ops

        return info, requests

    def _write_mcp(self, info):
        # The bearer is recorded as a reference, as a seat keeping it out of the file would.
        env = {"BRIDGE_TOOLS_ENDPOINT": info["endpoint"], "BRIDGE_TOOLS_TOKEN": "${AWB_E2E_TOKEN}",
               "BRIDGE_CHANNEL_NAME": "cu-test", "BRIDGE_CHANNEL_TRANSPORT": "http"}
        self.token = info["token"]
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {"cu-test": {"command": "node", "args": [
                os.path.join(self.project, ".channel-server", pbt.CHANNEL_MJS_BASENAME)], "env": env}}}, fh)
        with open(self.mcp_path, encoding="utf-8") as fh:
            return fh.read()

    def _run(self):
        # The recorded endpoint must win over an inherited one pointing nowhere.
        inherited = {"XDG_DATA_HOME": self.data, "AWB_E2E_TOKEN": self.token,
                     "BRIDGE_TOOLS_ENDPOINT": "http://127.0.0.1:9/agent-tools/call"}
        with mock.patch.dict(os.environ, inherited), contextlib.redirect_stdout(io.StringIO()):
            return pbt.main(["--role", "b", "--agent", "a", "--bootstrap-client",
                             "--project-dir", self.project, "--channel-name", "cu-test"])

    def test_it_installs_the_published_client_and_points_the_channel_at_it(self):
        info, requests = self._bridge(release="1.0.0")
        self._write_mcp(info)

        self.assertEqual(self._run(), 0)

        with open(self.mcp_path, encoding="utf-8") as fh:
            entry = json.load(fh)["mcpServers"]["cu-test"]
        self.assertEqual(entry["args"], [os.path.join(self.root, "entry.mjs")])
        self.assertTrue(os.path.isfile(os.path.join(self.root, "entry.mjs")))
        with open(os.path.join(self.root, "current.json"), encoding="utf-8") as fh:
            self.assertEqual(json.load(fh)["bridge_release"], "1.0.0")
        self.assertEqual(requests(), ["client_manifest", "client_pack"])
        # card#11328: the seat's launcher shim runs the launcher the installed pack carries.
        shim = os.path.join(os.environ["HOME"], "start-claude.sh")
        if os.name != "nt":
            run = subprocess.run([shim, "--x"], capture_output=True, text=True, env={"PATH": os.environ["PATH"]})
            self.assertEqual(run.stdout.strip(), f"launcher of 1.0.0 root={self.root} channel=cu-test args=--x", run.stderr)

    @unittest.skipIf(os.name == "nt", "a POSIX symlink and shim")
    def test_bridge_board_call_runs_by_name_after_the_bootstrap(self):
        # DL-481: the real updater writes <root>/bin/bridge-board-call; the bootstrap links it into a
        # ~/.local/bin that is on PATH, and the name runs the installed release's program.
        info, _requests = self._bridge(release="1.0.0")
        self._write_mcp(info)
        link_dir = os.path.join(self.tmp.name, "home", ".local", "bin")
        os.makedirs(link_dir)
        path = link_dir + os.pathsep + os.environ["PATH"]
        with mock.patch.dict(os.environ, {"HOME": os.path.join(self.tmp.name, "home"), "PATH": path}):
            self.assertEqual(self._run(), 0)
        run = subprocess.run(["bridge-board-call", "board_whoami"], capture_output=True, text=True, env={"PATH": path})
        self.assertEqual(run.returncode, 0, run.stderr)
        self.assertEqual(json.loads(run.stdout), {"bin": "client bin of 1.0.0", "argv": ["board_whoami"]})

    def test_approval_owed_installs_nothing_and_leaves_mcp_json_untouched(self):
        info, requests = self._bridge(release="1.0.0", offer=None, owed="1.0.0")
        before = self._write_mcp(info)

        with self.assertRaises(SystemExit) as cm:
            self._run()

        self.assertIn(".mcp.json is unchanged", str(cm.exception))
        with open(self.mcp_path, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), before)
        self.assertFalse(os.path.exists(os.path.join(self.root, "entry.mjs")))
        self.assertEqual(requests(), ["client_manifest"], "the pack is never fetched")

    def test_a_bridge_publishing_nothing_installs_nothing(self):
        info, requests = self._bridge()
        before = self._write_mcp(info)

        with self.assertRaises(SystemExit):
            self._run()

        with open(self.mcp_path, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), before)
        self.assertEqual(requests(), ["client_manifest"])


@unittest.skipUnless(_NODE_OK and _SSH_KEYGEN is not None and os.name != "nt",
                     "node >= 20, ssh-keygen and a POSIX shell are needed (banners printed at import)")
class CertifyOnlyBootstrapEndToEnd(unittest.TestCase):
    """`--certify-only` through the REAL updater, over the ssh door, with a fake `ssh` on PATH that
    answers as `bridge:tools-call` does: the envelope on stdout, and exit 2 for a >= 500 answer or
    1 for a 4xx (`DispatchOutcome::exitCodeFor`). Only the certifying round-trip is stubbed."""

    @classmethod
    def setUpClass(cls):
        _KeyFixtures.build()

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.project = os.path.join(self.tmp.name, "project")
        os.makedirs(self.project)
        self.mcp_path = os.path.join(self.project, ".mcp.json")
        self.data = os.path.join(self.tmp.name, "data")
        key = os.path.join(self.tmp.name, "seat-key")
        shutil.copyfile(_KeyFixtures.plain, key)
        os.chmod(key, 0o600)
        shutil.copyfile(_KeyFixtures.plain + ".pub", key + ".pub")
        self.bin = os.path.join(self.tmp.name, "bin")
        os.makedirs(self.bin)
        with open(os.path.join(self.bin, "ssh"), "w", encoding="utf-8") as fh:
            fh.write('#!/bin/sh\ncat > /dev/null\nprintf "%s" "$FAKE_SSH_STDOUT"\nexit "$FAKE_SSH_EXIT"\n')
        os.chmod(os.path.join(self.bin, "ssh"), 0o755)
        legacy = os.path.join(self.project, ".channel-server", pbt.CHANNEL_MJS_BASENAME)
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {"chan": {"command": "node", "args": [legacy], "env": {
                "BRIDGE_TOOLS_SSH_TARGET": "bridge@127.0.0.1", "BRIDGE_TOOLS_SSH_KEY": key}}}}, fh)
        with open(self.mcp_path, encoding="utf-8") as fh:
            self.before = fh.read()

    def _run(self, exit_code, body):
        environ = {"XDG_DATA_HOME": self.data, "PATH": self.bin + os.pathsep + os.environ["PATH"],
                   "FAKE_SSH_EXIT": str(exit_code), "FAKE_SSH_STDOUT": json.dumps(body)}
        out = io.StringIO()
        with mock.patch.dict(os.environ, environ), \
             mock.patch.object(pbt, "_self_cert", return_value=0), \
             mock.patch.object(pbt, "_seed_known_hosts"), \
             contextlib.redirect_stdout(out):
            rc = pbt.main(["--role", "b", "--certify-only", "--agent", "kb", "--project-dir", self.project,
                           "--channel-name", "chan"])
        return rc, out.getvalue()

    def test_a_bridge_publishing_no_pack_keeps_the_legacy_server_and_certify_succeeds(self):
        rc, out = self._run(2, {"ok": False, "error": "this bridge publishes no client pack yet"})
        self.assertEqual(rc, 0)
        self.assertIn("CLIENT NOT BOOTSTRAPPED", out)
        with open(self.mcp_path, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), self.before)

    def test_a_bridge_older_than_the_door_keeps_the_legacy_server_and_certify_succeeds(self):
        # Design §3.5 "R2 fallback, while a bridge publishes no pack (pre-B3)": such a bridge answers
        # the op body as a malformed board-tools call — a 4xx, the ssh door's exit 1 (review r1).
        rc, out = self._run(1, {"ok": False, "error": "request must carry a non-empty tool"})
        self.assertEqual(rc, 0)
        self.assertIn("CLIENT NOT BOOTSTRAPPED", out)
        with open(self.mcp_path, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), self.before)

    def test_an_answer_that_is_not_the_doors_envelope_is_a_failure_not_a_fallback(self):
        with self.assertRaises(SystemExit) as cm:
            self._run(255, "PHP Fatal error: Allowed memory size exhausted")
        self.assertIn("did not complete", str(cm.exception))
        with open(self.mcp_path, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), self.before)


class BoardCallLink(unittest.TestCase):
    """`bridge-board-call` by name outside a launched session (DL-481): the bootstrap links
    `~/.local/bin/bridge-board-call` to the client root's shim, writing only where nothing is or over
    a dangling link of its own."""

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.home = os.path.join(self.tmp.name, "home")
        self.link_dir = os.path.join(self.home, ".local", "bin")
        os.makedirs(self.link_dir)
        self.link = os.path.join(self.link_dir, "bridge-board-call")
        self.base = os.path.join(self.tmp.name, "data", "agent-webhook-bridge", "client")
        self.root = os.path.join(self.base, "chan")
        self.program = self._program(self.root)
        self.path = os.pathsep.join([self.link_dir, "/usr/bin", "/bin"])

    def _program(self, root, body="#!/bin/sh\necho board-call-of-$0\n"):
        os.makedirs(os.path.join(root, "bin"), exist_ok=True)
        program = os.path.join(root, "bin", "bridge-board-call")
        with open(program, "w", encoding="utf-8") as fh:
            fh.write(body)
        os.chmod(program, 0o755)
        return program

    def _link(self, path=None, os_name="posix"):
        return pbt.link_board_call(self.root, self.home, self.path if path is None else path, os_name=os_name)

    def test_the_program_name_is_the_shim_the_client_updater_writes(self):
        # Lockstep with client-update.mjs: a `client/bin/<name>.mjs` is shimmed as `<root>/bin/<name>`
        # (`<name>.cmd` on Windows), so a rename of the program reds here.
        self.assertTrue(os.path.isfile(os.path.join(pbt._bundled_snapshot_dir(), "bin", pbt.BOARD_CALL_PROGRAM + ".mjs")))
        with open(os.path.join(pbt._bundled_snapshot_dir(), "client-update.mjs"), encoding="utf-8") as fh:
            self.assertIn("name = win ? `${bare}.cmd` : bare;", fh.read())

    @unittest.skipIf(os.name == "nt", "a POSIX symlink")
    def test_nothing_there_and_on_path_links_it_and_it_runs_by_name(self):
        status, lines = self._link()
        self.assertEqual(status, "linked")
        self.assertEqual(os.readlink(self.link), self.program)
        run = subprocess.run(["bridge-board-call"], capture_output=True, text=True, env={"PATH": self.path})
        self.assertEqual(run.returncode, 0, run.stderr)
        self.assertIn("board-call-of", run.stdout)
        self.assertIn(f"bridge-board-call resolves by name in this shell: {self.link}", "\n".join(lines))

    @unittest.skipIf(os.name == "nt", "a POSIX symlink")
    def test_a_re_run_changes_nothing(self):
        self._link()
        before = os.lstat(self.link)
        status, _ = self._link()
        self.assertEqual(status, "already_linked")
        self.assertEqual(os.readlink(self.link), self.program)
        self.assertEqual(os.lstat(self.link).st_ino, before.st_ino, "the link was not rewritten")

    def test_no_link_dir_writes_nothing_and_names_the_one_command(self):
        shutil.rmtree(os.path.join(self.home, ".local"))
        status, lines = self._link()
        self.assertEqual(status, "not_on_path")
        self.assertFalse(os.path.lexists(os.path.join(self.home, ".local")), "no directory is created")
        text = "\n".join(lines)
        self.assertIn(f"ln -s {self.program} <a directory on your PATH>/bridge-board-call", text)
        self.assertIn(f"{self.root}/bin on PATH", text, "it says the launched session has it")

    def test_a_link_dir_not_on_path_writes_nothing(self):
        status, lines = self._link(path=os.pathsep.join(["/usr/bin", "/bin", "relative/bin", ""]))
        self.assertEqual(status, "not_on_path")
        self.assertFalse(os.path.lexists(self.link))
        self.assertIn("is not on this shell's PATH", "\n".join(lines))
        self.assertIn("bridge-board-call does not resolve by name in this shell", "\n".join(lines))

    @unittest.skipIf(os.name == "nt", "a POSIX symlink")
    def test_the_link_dir_on_path_through_a_symlinked_entry_counts(self):
        alias = os.path.join(self.tmp.name, "alias-bin")
        os.symlink(self.link_dir, alias)
        status, _ = self._link(path=alias)
        self.assertEqual(status, "linked")

    def test_a_file_at_the_name_is_left_byte_identical(self):
        with open(self.link, "wb") as fh:
            fh.write(b"#!/bin/sh\necho mine\n")
        status, lines = self._link()
        self.assertEqual(status, "kept")
        with open(self.link, "rb") as fh:
            self.assertEqual(fh.read(), b"#!/bin/sh\necho mine\n")
        self.assertIn(f"{self.link} is already there and this tool did not write it", "\n".join(lines))

    @unittest.skipIf(os.name == "nt", "a POSIX symlink")
    def test_a_foreign_link_is_left_even_when_it_dangles(self):
        for target in ("/opt/elsewhere/bridge-board-call", os.path.join(self.tmp.name, "gone")):
            with self.subTest(target=target):
                if os.path.lexists(self.link):
                    os.remove(self.link)
                os.symlink(target, self.link)
                status, _ = self._link()
                self.assertEqual(status, "kept")
                self.assertEqual(os.readlink(self.link), target)

    @unittest.skipIf(os.name == "nt", "a POSIX symlink")
    def test_a_link_that_only_looks_like_ours_is_left(self):
        # Not the exact form this tool writes: a relative target, a `..` in it, a channel name it
        # would never place, or another program in an of-ours root.
        for target in ("../chan/bin/bridge-board-call",
                       os.path.join(self.base, "x", "..", "chan", "bin", "bridge-board-call"),
                       os.path.join(self.base, "Not A Channel", "bin", "bridge-board-call"),
                       os.path.join(self.base, "other", "bin", "start-claude")):
            with self.subTest(target=target):
                if os.path.lexists(self.link):
                    os.remove(self.link)
                os.symlink(target, self.link)
                status, _ = self._link()
                self.assertEqual(status, "kept")
                self.assertEqual(os.readlink(self.link), target)

    @unittest.skipIf(os.name == "nt", "a POSIX symlink")
    def test_another_channels_live_link_is_kept_as_it_resolves(self):
        other = self._program(os.path.join(self.base, "other"))
        os.symlink(other, self.link)
        status, lines = self._link()
        self.assertEqual(status, "already_linked")
        self.assertEqual(os.readlink(self.link), other, "a working link of another channel is not flipped")
        self.assertIn("channel other", "\n".join(lines))

    @unittest.skipIf(os.name == "nt", "a POSIX symlink")
    def test_a_dangling_link_of_ours_is_replaced(self):
        os.symlink(os.path.join(self.base, "removed", "bin", "bridge-board-call"), self.link)
        status, _ = self._link()
        self.assertEqual(status, "linked")
        self.assertEqual(os.readlink(self.link), self.program)
        self.assertEqual(sorted(os.listdir(self.link_dir)), ["bridge-board-call"], "no temporary file is left")

    def test_a_root_without_the_program_writes_nothing(self):
        os.remove(self.program)
        status, lines = self._link()
        self.assertEqual(status, "no_program")
        self.assertFalse(os.path.lexists(self.link))
        self.assertIn(f"{self.program} does not exist", "\n".join(lines))

    def test_windows_writes_nothing_outside_the_root_and_names_the_full_path(self):
        import ntpath
        program = ntpath.join(self.root, "bin", "bridge-board-call.cmd")
        open(program, "w").close()
        status, lines = self._link(os_name="nt")
        self.assertEqual(status, "launcher_path")
        self.assertEqual(os.listdir(self.link_dir), [])
        text = "\n".join(lines)
        self.assertIn(program, text)
        self.assertIn("start-claude.cmd", text)

    @unittest.skipIf(os.name == "nt" or (hasattr(os, "geteuid") and os.geteuid() == 0), "needs a directory the user cannot write")
    def test_a_file_system_refusal_is_reported_never_raised(self):
        os.chmod(self.link_dir, 0o500)
        self.addCleanup(os.chmod, self.link_dir, 0o700)
        status, lines = self._link()
        self.assertEqual(status, "io_error")
        self.assertIn("bridge-board-call: not linked", "\n".join(lines))


class BoardCallLinkFromTheBootstrap(unittest.TestCase):
    """The onboarding entry points print the step and its status token, before the launcher shim's,
    and keep their own exit code."""

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.project = os.path.join(self.tmp.name, "project")
        os.makedirs(self.project)
        self.mcp_path = os.path.join(self.project, ".mcp.json")
        self.data = os.path.join(self.tmp.name, "data")
        self.root = os.path.join(self.data, "agent-webhook-bridge", "client", "chan")
        self.home = os.path.join(self.tmp.name, "home")
        self.link_dir = os.path.join(self.home, ".local", "bin")
        os.makedirs(self.link_dir)
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {"chan": {"command": "node", "args": [os.path.join(self.project, ".channel-server", pbt.CHANNEL_MJS_BASENAME)],
                                               "env": {"BRIDGE_TOOLS_ENDPOINT": "http://127.0.0.1:9/agent-tools/call"}}}}, fh)

    def _run(self, kept=False):
        def fake_run(cmd, env=None, cwd=None, check=False):
            os.makedirs(os.path.join(self.root, "bin"), exist_ok=True)
            open(os.path.join(self.root, "entry.mjs"), "w").close()
            open(os.path.join(self.root, "bin", "bridge-board-call"), "w").close()
            return mock.Mock(returncode=0)

        if kept:
            with open(os.path.join(self.link_dir, "bridge-board-call"), "w") as fh:
                fh.write("mine")
        out = io.StringIO()
        environ = {"HOME": self.home, "XDG_DATA_HOME": self.data, "PATH": self.link_dir + os.pathsep + "/usr/bin"}
        with mock.patch.dict(os.environ, environ), mock.patch.object(pbt, "_require_node_20"), \
             mock.patch.object(pbt.subprocess, "run", side_effect=fake_run), contextlib.redirect_stdout(out):
            rc = pbt.main(["--role", "b", "--agent", "a", "--bootstrap-client", "--project-dir", self.project,
                           "--channel-name", "chan"])
        return rc, out.getvalue().splitlines()

    @unittest.skipIf(os.name == "nt", "a POSIX symlink")
    def test_bootstrap_links_it_and_prints_the_status_before_the_launcher_shim(self):
        rc, lines = self._run()
        self.assertEqual(rc, 0)
        self.assertEqual(os.readlink(os.path.join(self.link_dir, "bridge-board-call")),
                         os.path.join(self.root, "bin", "bridge-board-call"))
        statuses = [line for line in lines if line.startswith(("board-call-status:", "launcher shim"))]
        self.assertEqual(statuses[0], "board-call-status: linked")
        ok = next(i for i, line in enumerate(lines) if line.startswith("--bootstrap-client: OK"))
        self.assertLess(ok, lines.index("board-call-status: linked"), "after the OK line")

    @unittest.skipIf(os.name == "nt", "Windows writes no link (launcher_path)")
    def test_a_kept_file_does_not_change_the_bootstraps_exit(self):
        rc, lines = self._run(kept=True)
        self.assertEqual(rc, 0)
        self.assertIn("board-call-status: kept", lines)

    def _run_on_client_root(self, home, *mode):
        """One entry point over a seat already on its client root, so the link and the launcher shim
        are what is left to do; the ssh round-trip and the client install are stubbed."""
        environ = {"HOME": home, "XDG_DATA_HOME": self.data,
                   "PATH": os.path.join(home, ".local", "bin") + os.pathsep + os.environ["PATH"]}
        out = io.StringIO()
        with mock.patch.dict(os.environ, environ), \
             mock.patch.object(pbt, "_self_cert", return_value=0), \
             mock.patch.object(pbt, "_seed_known_hosts"), \
             mock.patch.object(pbt, "_bootstrap_client", return_value=False), \
             contextlib.redirect_stdout(out):
            rc = pbt.main(["--role", "b", "--agent", "a", "--project-dir", self.project, "--channel-name", "chan",
                           "--claude-extra-args=--a", *mode])
        return rc, out.getvalue().splitlines()

    @unittest.skipIf(os.name == "nt", "a POSIX symlink")
    @unittest.skipIf(_SSH_KEYGEN is None, "ssh-keygen not on PATH (banner printed at import)")
    def test_every_onboarding_entry_point_runs_the_step(self):
        _KeyFixtures.build()
        os.makedirs(os.path.join(self.root, "bin"))
        for name in ("entry.mjs", "bin/bridge-board-call", "bin/start-claude"):
            open(os.path.join(self.root, name), "w").close()
        env = {"BRIDGE_TOOLS_SSH_TARGET": "bridge@127.0.0.1", "BRIDGE_TOOLS_SSH_KEY": _KeyFixtures.plain}
        with open(self.mcp_path, "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {"chan": {
                "command": "node", "args": [os.path.join(self.root, "entry.mjs")], "env": env}}}, fh)
        transport = ("--ssh-target", "bridge@127.0.0.1", "--ssh-key", _KeyFixtures.plain)
        for mode in (("--certify-only",), ("--self-cert", *transport), ("--bootstrap-client",)):
            with self.subTest(mode=mode[0]):
                home = tempfile.mkdtemp(dir=self.tmp.name)
                os.makedirs(os.path.join(home, ".local", "bin"))
                shim = os.path.join(home, "start-claude.sh")
                rc, lines = self._run_on_client_root(home, *mode)
                self.assertEqual(rc, 0)
                steps = [line.split(" — ")[0] for line in lines
                         if line.startswith(("board-call-status:", "launcher shim"))]
                self.assertEqual(steps, ["board-call-status: linked", f"launcher shim: wrote {shim}"])
                with open(shim, encoding="utf-8") as fh:
                    self.assertEqual(pbt._shim_value(fh.read(), "BRIDGE_CLAUDE_EXTRA_ARGS"), "--a")

    def test_the_launcher_step_has_one_caller_which_also_links(self):
        """The test above can only run the modes that exist. A new mode that calls the launcher step
        directly would leave a seat without its `bridge-board-call` link."""
        with open(os.path.join(_HERE, "provision-board-tools.py"), encoding="utf-8") as fh:
            self.assertEqual(fh.read().count("_offer_launcher_shim("), 2,
                             "its definition and its one caller, _offer_seat_programs")


class LauncherShim(unittest.TestCase):
    """The seat's launcher shim (card#11328): `--write-launcher-shim`, and the pure pieces under it."""

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.home = os.path.join(self.tmp.name, "home")
        os.makedirs(self.home)
        self.data = os.path.join(self.tmp.name, "data")
        self.root = os.path.join(self.data, "agent-webhook-bridge", "client", "chan")
        self.shim = os.path.join(self.home, "start-claude.sh")

    def _root(self, entry=True, launcher=True, says="launcher of 1.0.0"):
        os.makedirs(os.path.join(self.root, "bin"), exist_ok=True)
        if entry:
            open(os.path.join(self.root, "entry.mjs"), "w").close()
        if launcher:
            path = os.path.join(self.root, "bin", "start-claude")
            with open(path, "w", encoding="utf-8") as fh:
                fh.write(f'#!/bin/sh\necho "{says} channel=$BRIDGE_CHANNEL_NAME args=$*"\n')
            os.chmod(path, 0o755)

    def _write(self, *extra):
        out, err = io.StringIO(), io.StringIO()
        with mock.patch.dict(os.environ, {"HOME": self.home, "USERPROFILE": self.home, "XDG_DATA_HOME": self.data}), \
             contextlib.redirect_stdout(out), contextlib.redirect_stderr(err):
            rc = pbt.main(["--role", "b", "--agent", "a", "--write-launcher-shim", "--channel-name", "chan", *extra])
        self.err = err.getvalue()
        return rc, out.getvalue()

    def _status(self, out):
        return out.strip().splitlines()[-1]

    def _home_files(self):
        return sorted(os.listdir(self.home))

    def test_an_unsafe_agent_name_is_refused(self):
        _assert_unsafe_agents_refused(self, lambda argv: self._write(*argv))

    def test_the_root_shim_name_is_the_one_the_client_updater_writes(self):
        # Lockstep with client-update.mjs LAUNCHER: a rename on either side reds here.
        with open(os.path.join(pbt._bundled_snapshot_dir(), "client-update.mjs"), encoding="utf-8") as fh:
            js = fh.read()
        import re
        self.assertRegex(js, r"posix: \{ file: 'start-claude\.sh', name: '" + re.escape(pbt.CLIENT_LAUNCHER_SHIM["posix"]) + "' \}")
        self.assertRegex(js, r"win32: \{ file: 'start-claude\.ps1', name: '" + re.escape(pbt.CLIENT_LAUNCHER_SHIM["nt"]) + "' \}")

    def test_posix_shim_sets_the_channel_and_execs_the_root_launcher_with_its_arguments(self):
        [(name, body)] = pbt.launcher_shims("chan", "/r o'ot", "posix")
        self.assertEqual(name, "start-claude.sh")
        self.assertIn(f"# {pbt.LAUNCHER_SHIM_MARKER}\n", body)
        self.assertIn("BRIDGE_CHANNEL_NAME='chan'; export BRIDGE_CHANNEL_NAME\n", body)
        self.assertIn("launcher='/r o'\\''ot/bin/start-claude'\n", body)
        self.assertTrue(body.endswith('exec "$launcher" "$@"\n'))

    def test_windows_shims_are_a_bat_and_a_ps1_running_the_root_cmd(self):
        files = dict(pbt.launcher_shims("chan", "C:\\Users\\o'b\\AppData\\Local\\awb\\chan", "nt"))
        self.assertEqual(sorted(files), ["start-claude.bat", "start-claude.ps1"])
        target = "C:\\Users\\o'b\\AppData\\Local\\awb\\chan\\bin\\start-claude.cmd"
        self.assertIn(f"rem {pbt.LAUNCHER_SHIM_MARKER}\r\n", files["start-claude.bat"])
        self.assertIn('set "BRIDGE_CHANNEL_NAME=chan"\r\n', files["start-claude.bat"])
        self.assertIn(f'call "{target}" %*\r\n', files["start-claude.bat"])
        self.assertIn(f"# {pbt.LAUNCHER_SHIM_MARKER}\r\n", files["start-claude.ps1"])
        self.assertIn("$launcher = '" + target.replace("'", "''") + "'\r\n", files["start-claude.ps1"])
        for body in files.values():
            self.assertTrue(pbt.is_launcher_shim(body))
            self.assertNotIn("\n", body.replace("\r\n", ""), "CRLF throughout")

    @unittest.skipIf(os.name == "nt", "runs the POSIX shim")
    def test_the_shim_runs_whatever_launcher_the_root_holds_now(self):
        self._root(says="launcher of 1.0.0")
        rc, out = self._write()
        self.assertEqual(rc, 0)
        self.assertIn(f"launcher shim: wrote {self.shim}", out)
        run = subprocess.run([self.shim, "--x", "y"], capture_output=True, text=True, env={"PATH": os.environ["PATH"]})
        self.assertEqual((run.returncode, run.stdout.strip()), (0, "launcher of 1.0.0 channel=chan args=--x y"))
        # The client updater rewrites the root's shim at the next pack install; the seat's shim is untouched.
        self._root(says="launcher of 2.0.0")
        run = subprocess.run([self.shim], capture_output=True, text=True, env={"PATH": os.environ["PATH"]})
        self.assertEqual(run.stdout.strip(), "launcher of 2.0.0 channel=chan args=")

    @unittest.skipIf(os.name == "nt", "runs the POSIX shim")
    def test_the_shim_refuses_to_start_when_the_root_launcher_is_gone(self):
        self._root()
        self._write()
        os.remove(os.path.join(self.root, "bin", "start-claude"))
        run = subprocess.run([self.shim], capture_output=True, text=True, env={"PATH": os.environ["PATH"]})
        self.assertEqual(run.returncode, 2)
        self.assertIn("--bootstrap-client", run.stderr)

    def test_a_second_run_rewrites_nothing(self):
        self._root()
        self._write()
        with open(self.shim, "rb") as fh:
            first = fh.read()
        first_stat = os.stat(self.shim)
        rc, out = self._write()
        self.assertEqual(rc, 0)
        self.assertIn(f"launcher shim: {self.shim} is up to date.", out)
        with open(self.shim, "rb") as fh:
            self.assertEqual(fh.read(), first)
        self.assertEqual(os.stat(self.shim).st_ino, first_stat.st_ino, "not replaced")
        self.assertEqual(self._home_files(), ["start-claude.sh"], "no backup of our own shim")


    def test_a_marker_quoted_inside_a_file_of_ones_own_is_not_the_marker_line(self):
        self.assertFalse(pbt.is_launcher_shim(f"echo '{pbt.LAUNCHER_SHIM_MARKER}'\n"))
        self.assertFalse(pbt.is_launcher_shim(f"# not quite: {pbt.LAUNCHER_SHIM_MARKER}\n"))


    def test_the_shim_of_another_channel_is_refused_never_retargeted(self):
        # One home, two channels as one OS user: the second must not silently take the first's launcher.
        self._root()
        [(_, other)] = pbt.launcher_shims("other", self.root, "posix")
        with open(self.shim, "w", encoding="utf-8") as fh:
            fh.write(other)
        rc, out = self._write()
        self.assertEqual((rc, self._status(out)), (5, "launcher-shim-status: conflict"))
        self.assertIn("is the launcher shim for channel other, not chan", self.err)
        self.assertIn("--channel chan", self.err)
        with open(self.shim, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), other)
        self.assertEqual(self._home_files(), ["start-claude.sh"])

    def test_shim_channel_reads_each_platforms_shim(self):
        for os_name in ("posix", "nt"):
            for _name, body in pbt.launcher_shims("kb-x_1", "/r", os_name):
                self.assertEqual(pbt.shim_channel(body), "kb-x_1", (os_name, _name))

    def test_no_client_root_is_refused_naming_the_bootstrap_and_writes_nothing(self):
        rc, out = self._write()
        self.assertEqual((rc, self._status(out)), (4, "launcher-shim-status: needs_bootstrap"))
        self.assertIn("launcher shim NOT written", self.err)
        self.assertIn("--role b --bootstrap-client --agent a", self.err)
        self.assertEqual(self._home_files(), [])

    def test_a_root_without_its_launcher_shim_is_refused_as_retry_after_launch_and_writes_nothing(self):
        self._root(launcher=False)
        rc, out = self._write()
        self.assertEqual((rc, self._status(out)), (3, "launcher-shim-status: retry_after_launch"))
        self.assertIn("has no launcher shim at", self.err)
        self.assertIn("--bootstrap-client", self.err)
        self.assertEqual(self._home_files(), [])

    def test_a_directory_at_the_shim_path_is_a_conflict(self):
        self._root()
        os.makedirs(self.shim)
        rc, out = self._write()
        self.assertEqual((rc, self._status(out)), (5, "launcher-shim-status: conflict"))

    def test_status_tokens_on_success(self):
        self._root()
        rc, out = self._write()
        self.assertEqual((rc, self._status(out)), (0, "launcher-shim-status: written"))
        rc, out = self._write()
        self.assertEqual((rc, self._status(out)), (0, "launcher-shim-status: up_to_date"))

    def test_the_exit_codes_are_distinct_per_kind_of_refusal(self):
        codes = pbt.LAUNCHER_SHIM_EXIT
        refusals = {token: code for token, code in codes.items() if code != 0}
        self.assertEqual(sorted(refusals), ["conflict", "io_error", "launcher_kept", "needs_bootstrap", "needs_setting", "retry_after_launch"])
        self.assertEqual(len({*refusals.values(), 0, 1, 2}), len(refusals) + 3)


    def test_explicit_extra_args_replace_and_empty_clears(self):
        self._root()
        self._write("--claude-extra-args", "--a  --b=1")
        with open(self.shim, encoding="utf-8") as fh:
            self.assertEqual(pbt._shim_value(fh.read(), "BRIDGE_CLAUDE_EXTRA_ARGS"), "--a --b=1")
        self._write("--claude-extra-args", "")
        with open(self.shim, encoding="utf-8") as fh:
            # Cleared explicitly, so an inherited value never reaches the launcher: the shim is the only source.
            self.assertIn("BRIDGE_CLAUDE_EXTRA_ARGS=''; export BRIDGE_CLAUDE_EXTRA_ARGS\n", fh.read())

    def test_extra_args_that_are_not_plain_tokens_are_refused(self):
        with self.assertRaises(SystemExit) as cm:
            self._write("--claude-extra-args", "--x $(id)")
        self.assertIn("plain tokens", str(cm.exception))



    def test_a_file_system_fault_is_io_error_with_a_status_line_never_a_traceback(self):
        self._root()
        with mock.patch.object(pbt, "_stage_text", side_effect=PermissionError(13, "Permission denied", self.shim)):
            rc, out = self._write()
        self.assertEqual((rc, self._status(out)), (6, "launcher-shim-status: io_error"))
        self.assertIn("Permission denied", self.err)

    def test_every_seat_shim_sets_or_clears_the_extra_args(self):
        [(_, sh)] = pbt.launcher_shims("chan", "/r", "posix")
        self.assertIn("BRIDGE_CLAUDE_EXTRA_ARGS=''; export BRIDGE_CLAUDE_EXTRA_ARGS\n", sh)
        files = dict(pbt.launcher_shims("chan", "C:\\r", "nt"))
        self.assertIn('set "BRIDGE_CLAUDE_EXTRA_ARGS="\r\n', files["start-claude.bat"])
        self.assertIn("$env:BRIDGE_CLAUDE_EXTRA_ARGS = $null\r\n", files["start-claude.ps1"])

    def test_windows_shims_carry_extra_args_and_say_minus_channel(self):
        files = dict(pbt.launcher_shims("chan", "C:\\r", "nt", "--a"))
        self.assertIn('set "BRIDGE_CLAUDE_EXTRA_ARGS=--a"\r\n', files["start-claude.bat"])
        self.assertIn("$env:BRIDGE_CLAUDE_EXTRA_ARGS = '--a'\r\n", files["start-claude.ps1"])
        self.assertEqual(pbt._shim_value(files["start-claude.bat"], "BRIDGE_CLAUDE_EXTRA_ARGS"), "--a")
        self.assertEqual(pbt._shim_value(files["start-claude.ps1"], "BRIDGE_CLAUDE_EXTRA_ARGS"), "--a")
        self.assertIn("setlocal\r\n", files["start-claude.bat"])
        home = os.path.join(self.tmp.name, "winhome")
        os.makedirs(home)
        [(_, other)] = [f for f in pbt.launcher_shims("other", "C:\\r", "nt") if f[0] == "start-claude.bat"]
        with open(os.path.join(home, "start-claude.bat"), "w", encoding="utf-8", newline="") as fh:
            fh.write(other)
        with self.assertRaises(pbt.LauncherShimRefused) as cm:
            pbt.install_launcher_shims("chan", "C:\\r", home, "nt")
        self.assertIn("-Channel chan", str(cm.exception))

    def test_an_onboarding_run_never_ends_in_a_traceback_when_the_shim_cannot_be_written(self):
        self._root()
        out = io.StringIO()
        with mock.patch.dict(os.environ, {"HOME": self.home, "XDG_DATA_HOME": self.data}), \
             mock.patch.object(pbt, "install_launcher_shims", side_effect=PermissionError(13, "Permission denied")), \
             contextlib.redirect_stdout(out):
            pbt._offer_launcher_shim("chan")
        said = out.getvalue().strip().splitlines()
        self.assertTrue(said[0].startswith("⚠ launcher shim: NOT written — [Errno 13] Permission denied"), said)
        self.assertEqual(said[-1], "launcher-shim-status: io_error")

    def test_transport_flags_are_refused(self):
        with self.assertRaises(SystemExit) as cm:
            self._write("--ssh-target", "u@h")
        self.assertIn("--ssh-target cannot be given with --write-launcher-shim", str(cm.exception))

    def test_it_is_a_role_b_flag(self):
        with self.assertRaises(SystemExit) as cm:
            pbt.main(["--role", "a", "--agent", "a", "--write-launcher-shim"])
        self.assertIn("--write-launcher-shim is a --role b flag", str(cm.exception))

    # --- The coord framework's shim (card#11741): a seat whose launcher shim the framework wrote ---

    FRAMEWORK_SH = "#!/bin/sh\n# coord-launcher-shim v1\nexec \"$HOME/.local/share/agent-webhook-bridge/client/chan/bin/start-claude\" \"$@\"\n"

    def test_a_framework_shim_is_left_byte_identical_and_the_run_says_so(self):
        self._root()
        with open(self.shim, "w", encoding="utf-8") as fh:
            fh.write(self.FRAMEWORK_SH)
        before = os.stat(self.shim)
        rc, out = self._write()
        self.assertEqual((rc, self._status(out)), (0, "launcher-shim-status: framework_shim"))
        self.assertIn(f"launcher shim: {self.shim} is the coord framework's launcher shim", out)
        self.assertIn("left in place", out)
        with open(self.shim, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), self.FRAMEWORK_SH)
        self.assertEqual(os.stat(self.shim).st_ino, before.st_ino, "not replaced")
        self.assertEqual(self._home_files(), ["start-claude.sh"], "no backup, no second file")

    def test_explicit_extra_args_do_not_overwrite_a_framework_shim(self):
        self._root()
        with open(self.shim, "w", encoding="utf-8") as fh:
            fh.write(self.FRAMEWORK_SH)
        rc, out = self._write("--claude-extra-args=--a")
        self.assertEqual((rc, self._status(out)), (0, "launcher-shim-status: framework_shim"))
        with open(self.shim, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), self.FRAMEWORK_SH)

    def test_a_framework_shim_still_fails_loudly_when_the_root_launcher_is_missing(self):
        self._root(launcher=False)
        with open(self.shim, "w", encoding="utf-8") as fh:
            fh.write(self.FRAMEWORK_SH)
        rc, out = self._write()
        self.assertEqual((rc, self._status(out)), (3, "launcher-shim-status: retry_after_launch"))
        self.assertIn("has no launcher shim at", self.err)
        with open(self.shim, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), self.FRAMEWORK_SH)


    def test_the_framework_marker_predicate_is_exact(self):
        cases = {
            # (file, text): framework's?
            ("start-claude.sh", "# coord-launcher-shim\n"): True,
            ("start-claude.sh", "#!/bin/sh\n# coord-launcher-shim 1.2.0\n"): True,
            ("start-claude.ps1", "\ufeff# coord-launcher-shim\r\n"): True,
            ("start-claude.ps1", "<#\r\n#>\r\n\r\n\r\n# coord-launcher-shim\r\n"): True,
            ("start-claude.bat", "@echo off\r\nREM coord-launcher-shim v2\r\n"): True,
            ("start-claude.bat", "@echo off\r\nREM coord-launcher-shim (hooks/bin/seat-launcher.py)\r\n"): True,
            ("start-claude.sh", "# coord-launcher-shim (hooks/bin/seat-launcher.py)\n#!/bin/sh\n"): True,
            ("start-claude.ps1", "# coord-launcher-shim (hooks/bin/seat-launcher.py)\r\n"): True,
            ("start-claude.sh", "\n\n\n\n\n# coord-launcher-shim\n"): False,  # line 6
            ("start-claude.sh", "#coord-launcher-shim\n"): False,
            ("start-claude.sh", "# coord-launcher-shims\n"): False,
            ("start-claude.sh", "# Coord-Launcher-Shim\n"): False,
            ("start-claude.sh", " # coord-launcher-shim\n"): False,
            ("start-claude.sh", "# coord-launcher-shim-v2\n"): False,
            ("start-claude.sh", "echo '# coord-launcher-shim'\n"): False,
            ("start-claude.sh", "REM coord-launcher-shim\n"): False,
            ("start-claude.bat", "rem coord-launcher-shim\r\n"): False,
            ("start-claude.bat", "# coord-launcher-shim\r\n"): False,
            ("start-claude.ps1", "REM coord-launcher-shim\r\n"): False,
            ("start-claude.sh", f"# {pbt.LAUNCHER_SHIM_MARKER}\n"): False,
        }
        for (name, text), want in cases.items():
            self.assertEqual(pbt.is_framework_launcher_shim(name, text.encode("utf-8")), want, (name, text))

    def test_a_bridge_shim_is_never_read_as_the_framework_s(self):
        for os_name in ("posix", "nt"):
            for name, body in pbt.launcher_shims("chan", "/r", os_name):
                self.assertFalse(pbt.is_framework_launcher_shim(name, body.encode("utf-8")), (os_name, name))

    def _windows_home(self, files):
        home = tempfile.mkdtemp(dir=self.tmp.name)
        for name, text in files.items():
            with open(os.path.join(home, name), "w", encoding="utf-8", newline="") as fh:
                fh.write(text)
        return home

    def test_windows_either_file_framework_marked_leaves_the_pair_alone(self):
        ours = dict(pbt.launcher_shims("chan", "C:\\old", "nt"))
        framework = {"start-claude.bat": "@echo off\r\nREM coord-launcher-shim\r\ncall x %*\r\n",
                     "start-claude.ps1": "# coord-launcher-shim\r\n& x @args\r\n"}
        layouts = {
            "bat marked, no ps1": {"start-claude.bat": framework["start-claude.bat"]},
            "ps1 marked, no bat": {"start-claude.ps1": framework["start-claude.ps1"]},
            "both marked": dict(framework),
            "bat marked, ps1 ours": {"start-claude.bat": framework["start-claude.bat"], "start-claude.ps1": ours["start-claude.ps1"]},
            "ps1 marked, bat a hand file": {"start-claude.ps1": framework["start-claude.ps1"], "start-claude.bat": "@echo off\r\nclaude\r\n"},
        }
        for label, files in layouts.items():
            with self.subTest(label):
                home = self._windows_home(files)
                status, lines = pbt.install_launcher_shims("chan", "C:\\r", home, "nt")
                self.assertEqual(status, "framework_shim")
                self.assertTrue(any("left in place" in line for line in lines), lines)
                self.assertEqual(sorted(os.listdir(home)), sorted(files))
                for name, text in files.items():
                    with open(os.path.join(home, name), encoding="utf-8", newline="") as fh:
                        self.assertEqual(fh.read(), text, (label, name))

    def _windows_home_bytes(self, files):
        home = tempfile.mkdtemp(dir=self.tmp.name)
        for name, data in files.items():
            with open(os.path.join(home, name), "wb") as fh:
                fh.write(data)
        return home

    def test_the_framework_marker_is_found_in_every_encoding_the_contract_names(self):
        ps1 = "# coord-launcher-shim 1.0\r\n& 'C:\\Users\\José\\x\\start-claude.cmd' @args\r\n"
        bat = "@echo off\r\nREM coord-launcher-shim\r\ncall \"C:\\Users\\José\\x\\start-claude.cmd\" %*\r\n"
        cases = {
            "utf-8": ("start-claude.ps1", ps1.encode("utf-8")),
            "utf-8 + BOM": ("start-claude.ps1", b"\xef\xbb\xbf" + ps1.encode("utf-8")),
            "utf-16le + BOM": ("start-claude.ps1", b"\xff\xfe" + ps1.encode("utf-16-le")),
            "utf-16be + BOM": ("start-claude.ps1", b"\xfe\xff" + ps1.encode("utf-16-be")),
            "cp1252 bat": ("start-claude.bat", bat.encode("cp1252")),
            "cp850 (OEM) bat": ("start-claude.bat", bat.encode("cp850")),
        }
        for label, (name, data) in cases.items():
            with self.subTest(label):
                self.assertTrue(pbt.is_framework_launcher_shim(name, data))
                self.assertFalse(pbt.is_framework_launcher_shim(name, data.replace(b"coord", b"cxord").replace(
                    "coord".encode("utf-16-le"), "cxord".encode("utf-16-le")).replace("coord".encode("utf-16-be"), "cxord".encode("utf-16-be"))))

    def test_utf16_without_a_bom_is_not_recognised(self):
        self.assertFalse(pbt.is_framework_launcher_shim("start-claude.ps1", "# coord-launcher-shim\r\n".encode("utf-16-le")))

    def test_a_framework_shim_not_in_utf8_is_left_in_place(self):
        layouts = {
            "utf-16le + BOM ps1 (PowerShell 5.1 Out-File)": {
                "start-claude.ps1": b"\xff\xfe" + "# coord-launcher-shim\r\n& 'C:\\Users\\José\\x' @args\r\n".encode("utf-16-le")},
            "cp1252 bat, marker on line 2, non-ASCII path": {
                "start-claude.bat": "@echo off\r\nREM coord-launcher-shim\r\ncall \"C:\\Users\\José\\x\\start-claude.cmd\" %*\r\n".encode("cp1252")},
        }
        for label, files in layouts.items():
            with self.subTest(label):
                home = self._windows_home_bytes(files)
                status, lines = pbt.install_launcher_shims("chan", "C:\\r", home, "nt")
                self.assertEqual(status, "framework_shim")
                self.assertTrue(any("left in place" in line for line in lines), lines)
                self.assertEqual(sorted(os.listdir(home)), sorted(files))
                for name, data in files.items():
                    with open(os.path.join(home, name), "rb") as fh:
                        self.assertEqual(fh.read(), data, (label, name))



    def test_an_onboarding_run_leaves_a_framework_shim_and_says_so(self):
        self._root()
        with open(self.shim, "w", encoding="utf-8") as fh:
            fh.write(self.FRAMEWORK_SH)
        out = io.StringIO()
        with mock.patch.dict(os.environ, {"HOME": self.home, "XDG_DATA_HOME": self.data}), contextlib.redirect_stdout(out):
            pbt._offer_launcher_shim("chan")
        self.assertIn("is the coord framework's launcher shim", out.getvalue())
        with open(self.shim, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), self.FRAMEWORK_SH)

    def test_the_readme_declares_the_framework_marker_the_code_reads(self):
        # The README is the contract surface the framework builds against: it must state the very
        # marker lines and line bound the predicate reads.
        with open(os.path.join(pbt._bundled_snapshot_dir(), "README.md"), encoding="utf-8") as fh:
            readme = fh.read()
        for name in ("start-claude.sh", "start-claude.ps1", "start-claude.bat"):
            self.assertIn(f"`{pbt.framework_shim_marker_line(name)}`", readme, name)
        self.assertIn(f"first {pbt.FRAMEWORK_SHIM_MARKER_WITHIN_LINES} lines", readme)
        self.assertIn("`framework_shim`", readme)

    def test_bootstrap_client_writes_the_shim_once_the_root_carries_the_launcher(self):
        # The stubbed bootstrap of BootstrapClientEntryPoint, with the root's launcher shim present.
        project = os.path.join(self.tmp.name, "project")
        os.makedirs(project)
        with open(os.path.join(project, ".mcp.json"), "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {"chan": {"command": "node", "args": [os.path.join(project, ".channel-server", pbt.CHANNEL_MJS_BASENAME)],
                                               "env": {"BRIDGE_TOOLS_ENDPOINT": "http://127.0.0.1:9/agent-tools/call"}}}}, fh)

        def fake_run(cmd, env=None, cwd=None, check=False):
            self._root()
            return mock.Mock(returncode=0)

        out = io.StringIO()
        with mock.patch.dict(os.environ, {"HOME": self.home, "XDG_DATA_HOME": self.data}), \
             mock.patch.object(pbt, "_require_node_20"), \
             mock.patch.object(pbt.subprocess, "run", side_effect=fake_run), \
             contextlib.redirect_stdout(out):
            rc = pbt.main(["--role", "b", "--agent", "a", "--bootstrap-client", "--project-dir", project, "--channel-name", "chan"])
        self.assertEqual(rc, 0)
        self.assertIn(f"launcher shim: wrote {self.shim}", out.getvalue())
        self.assertTrue(os.path.isfile(self.shim))

    # --- The coord framework's launcher written before its marker existed (card#11822): recognised by content ---

    # The reported seat's shape: a .bat that resolves the coord plugin's install path and runs the
    # launcher inside it, with the seat's settings beside the launch (host and key path are stand-ins).
    DEVICE_SEAT_BAT = (
        "@echo off\r\n"
        "REM start-claude.bat -- runs the launcher the coord plugin ships, from the plugin's install path.\r\n"
        "REM The path is read from installed_plugins.json at every launch.\r\n"
        "setlocal\r\n"
        'set "TUNNEL_HOST=device@bridge.example"\r\n'
        'set "SSH_KEY=C:\\Users\\seat\\.ssh\\tunnel-key"\r\n'
        'set "SERVER_DIR=C:\\Users\\seat\\agent-webhook-bridge-channel"\r\n'
        "for /f \"usebackq delims=\" %%P in (`powershell -NoProfile -Command \"(Get-Content $env:USERPROFILE\\.claude\\plugins\\installed_plugins.json | ConvertFrom-Json).plugins.'coord@agent-board-framework'[0].installPath\"`) do set \"PLUGIN=%%P\"\r\n"
        'if not exist "%PLUGIN%\\templates\\bridge\\start-claude.ps1" (echo coord plugin launcher not found 1>&2 & exit /b 1)\r\n'
        'powershell -NoProfile -ExecutionPolicy Bypass -File "%PLUGIN%\\templates\\bridge\\start-claude.ps1" --dangerously-skip-permissions %*\r\n'
    )
    # What a copy of the coord plugin's templates/bridge/start-claude.sh / .ps1 is known by: its header
    # phrase and its own launch line (the .ps1 also by the framework's default key name). The lines
    # around them here are stand-ins for the template's body (the recogniser reads only the keys).
    FRAMEWORK_TEMPLATE_SH = (
        "#!/usr/bin/env bash\n"
        "# start-claude.sh — Linux launcher for coordination-bridge channel live-wake (the Linux\n"
        "# half of the cross-platform launcher).\n"
        "set -euo pipefail\n"
        'CHANNEL="${CHANNEL:-${BRIDGE_CHANNEL_NAME:-}}"\n'
        'cd "$HOME"\n'
        'exec claude --dangerously-load-development-channels "server:${CHANNEL}" --dangerously-skip-permissions "$@"\n'
    )
    FRAMEWORK_TEMPLATE_PS1 = (
        "<#\r\n"
        "  start-claude.ps1 -- Windows reference launcher for agent-webhook-bridge live-wake (the\r\n"
        "  Windows half of the cross-platform launcher).\r\n"
        "#>\r\n"
        "if (-not $TunnelHost) { $TunnelHost = if ($env:TUNNEL_HOST) { $env:TUNNEL_HOST } else { 'device@bridge.example' } }\r\n"
        "if (-not $SshKey) { $SshKey = if ($env:SSH_KEY) { $env:SSH_KEY } else { Join-Path $env:USERPROFILE '.ssh\\coord-channel-tunnel' } }\r\n"
        '& claude --dangerously-load-development-channels "server:$Channel" @PassthroughArgs\r\n'
    )
    THIN_BAT = '@echo off\r\nREM thin shim\r\npowershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0start-claude.ps1" %*\r\n'

    def _install_nt(self, files, environ=None, **kwargs):
        """`install_launcher_shims` for a Windows home holding `files`, in an environment that sets
        only `environ`: `(home, status or the refusal, lines)`."""
        home = self._windows_home(files)
        with mock.patch.dict(os.environ, environ or {}, clear=True):
            try:
                status, lines = pbt.install_launcher_shims("chan", "C:\\r", home, "nt", **kwargs)
            except pbt.LauncherShimRefused as e:
                status, lines = e, [str(e)]
        return home, status, lines

    def _assert_untouched(self, home, files):
        self.assertEqual(sorted(os.listdir(home)), sorted(files), "nothing renamed, nothing added")
        for name, text in files.items():
            with open(os.path.join(home, name), encoding="utf-8", newline="") as fh:
                self.assertEqual(fh.read(), text, name)

    def test_the_device_seat_framework_bat_is_left_byte_identical(self):
        files = {"start-claude.bat": self.DEVICE_SEAT_BAT}
        home, status, lines = self._install_nt(files)
        self.assertEqual(status, "framework_shim", lines)
        self.assertEqual(pbt.LAUNCHER_SHIM_EXIT["framework_shim"], 0)
        self.assertIn("written before its marker line existed", lines[0])
        self.assertIn("left in place, nothing written", lines[0])
        self._assert_untouched(home, files)

    def test_a_device_seat_bat_that_names_the_plugin_launcher_in_a_set_line_is_left_byte_identical(self):
        # The reported seat's line form (PR #920 review): the template path is assigned, then run.
        bat = ("@echo off\r\nsetlocal\r\n"
               'set "TUNNEL_HOST=device@bridge.example"\r\n'
               'set "LAUNCHER=%COORD_ROOT%\\templates\\bridge\\start-claude.ps1"\r\n'
               'powershell -NoProfile -ExecutionPolicy Bypass -File "%LAUNCHER%" --dangerously-skip-permissions %*\r\n')
        files = {"start-claude.bat": bat}
        home, status, lines = self._install_nt(files)
        self.assertEqual(status, "framework_shim", lines)
        self._assert_untouched(home, files)

    def test_an_unmarked_framework_launcher_is_left_in_every_file_form(self):
        wrapper_ps1 = ("# runs the coord plugin's launcher\r\n$env:TUNNEL_HOST = 'device@bridge.example'\r\n"
                       "$p = (Get-Content \"$env:USERPROFILE\\.claude\\plugins\\installed_plugins.json\" | ConvertFrom-Json)\r\n"
                       "& (Join-Path $p 'templates\\bridge\\start-claude.ps1') --dangerously-skip-permissions @args\r\n")
        layouts = {
            "a .ps1 that runs the plugin's launcher": {"start-claude.ps1": wrapper_ps1},
            "a copy of the template .ps1 with its thin .bat": {"start-claude.ps1": self.FRAMEWORK_TEMPLATE_PS1, "start-claude.bat": self.THIN_BAT},
            "the device seat's .bat beside a shim of ours": {"start-claude.bat": self.DEVICE_SEAT_BAT,
                                                             "start-claude.ps1": dict(pbt.launcher_shims("chan", "C:\\old", "nt"))["start-claude.ps1"]},
        }
        for label, files in layouts.items():
            with self.subTest(label):
                home, status, lines = self._install_nt(files)
                self.assertEqual(status, "framework_shim", lines)
                self._assert_untouched(home, files)
        for label, text in {
            "a .sh that runs the plugin's launcher": '#!/bin/sh\nexport BRIDGE_CHANNEL_PORT=8790\nP="$(coord-plugin-path)"\nexec "$P/templates/bridge/start-claude.sh" --dangerously-skip-permissions "$@"\n',
            "a copy of the template .sh": self.FRAMEWORK_TEMPLATE_SH,
        }.items():
            with self.subTest(label):
                self._root()
                with open(self.shim, "w", encoding="utf-8") as fh:
                    fh.write(text)
                rc, out = self._write()
                self.assertEqual((rc, self._status(out)), (0, "launcher-shim-status: framework_shim"), out + self.err)
                with open(self.shim, encoding="utf-8") as fh:
                    self.assertEqual(fh.read(), text)
                self.assertEqual(self._home_files(), ["start-claude.sh"])

    def test_the_content_recogniser_does_not_take_an_operators_launcher_for_the_frameworks(self):
        cases = {
            # Named in a comment only: nothing here runs the plugin's launcher.
            ("start-claude.sh", "#!/bin/sh\n# replaces templates/bridge/start-claude.sh\nexec ~/x/start-channel-session.sh \"$@\"\n"): False,
            ("start-claude.bat", "@echo off\r\nREM was templates\\bridge\\start-claude.ps1\r\nclaude %*\r\n"): False,
            ("start-claude.ps1", "<#\r\n ran templates\\bridge\\start-claude.ps1 once\r\n#>\r\n& claude @args\r\n"): False,
            # The header phrase without the template's launch line, and the reverse.
            ("start-claude.sh", "#!/bin/sh\n# Linux launcher for coordination-bridge channel live-wake\nexec claude \"$@\"\n"): False,
            ("start-claude.sh", '#!/bin/sh\n# mine\nexec claude --dangerously-load-development-channels "server:${CHANNEL}" "$@"\n'): False,
            # This repo's old examples/start-claude.ps1 shares the .ps1 header phrase, not the key name.
            ("start-claude.ps1", self.FRAMEWORK_TEMPLATE_PS1.replace("coord-channel-tunnel", "bridge-channel-tunnel")): False,
            ("start-claude.bat", self.THIN_BAT): False,
            ("start-claude.sh", self.FRAMEWORK_TEMPLATE_SH): True,
            ("start-claude.ps1", self.FRAMEWORK_TEMPLATE_PS1): True,
            ("start-claude.bat", self.DEVICE_SEAT_BAT): True,
        }
        for (name, text), want in cases.items():
            self.assertEqual(pbt.unmarked_framework_launcher(name, text.encode("utf-8")) is not None, want, (name, text))

    def test_this_repos_own_launchers_are_never_read_as_the_frameworks(self):
        launchers = os.path.join(pbt._bundled_snapshot_dir(), "bin")
        for name in ("start-claude.sh", "start-claude.ps1", "start-claude.bat"):
            with open(os.path.join(launchers, name), "rb") as fh:
                self.assertIsNone(pbt.unmarked_framework_launcher(name, fh.read()), name)
        for os_name in ("posix", "nt"):
            for name, body in pbt.launcher_shims("chan", "/r", os_name, "--a"):
                self.assertIsNone(pbt.unmarked_framework_launcher(name, body.encode("utf-8")), name)

    def test_the_readme_declares_the_content_keys_the_recogniser_reads(self):
        with open(os.path.join(pbt._bundled_snapshot_dir(), "README.md"), encoding="utf-8") as fh:
            readme = fh.read()
        self.assertEqual(sorted(pbt.FRAMEWORK_TEMPLATE_KEYS), [".ps1", ".sh"])
        for header, body in pbt.FRAMEWORK_TEMPLATE_KEYS.values():
            for key in [header, *body]:
                self.assertIn(f"`{key}`", readme, key)
        self.assertIn(f"within its first {pbt.FRAMEWORK_TEMPLATE_HEADER_WITHIN_LINES} lines", readme)
        for ext in ("sh", "ps1", "bat"):
            self.assertTrue(pbt._FRAMEWORK_PLUGIN_LAUNCHER_RE.search(f"x\\Templates\\Bridge\\start-claude.{ext}"), ext)
            self.assertTrue(pbt._FRAMEWORK_PLUGIN_LAUNCHER_RE.search(f"x/templates/bridge/start-claude.{ext}"), ext)

    # --- What the writer does to a file already there (card#11822, DL-480): it writes over nothing it
    # did not generate. A launcher of the operator's is left untouched; its own shim is rewritten only
    # when it is exactly what it generates.

    HAND_BAT = (
        "@echo off\r\n"
        "rem my launcher\r\n"
        "setlocal\r\n"
        'set "TUNNEL_HOST=device@bridge.example"\r\n'
        "set SSH_KEY=C:\\Users\\seat\\.ssh\\tunnel-key\r\n"
        'call "C:\\awb\\examples\\start-claude.bat" --dangerously-skip-permissions %*\r\n'
        "exit /b %ERRORLEVEL%\r\n"
    )
    HAND_PS1 = ("$env:TUNNEL_HOST = 'device@bridge.example'\r\n$env:SSH_KEY = 'C:\\Users\\seat\\.ssh\\tunnel-key'\r\n"
                "& 'C:\\awb\\examples\\start-claude.ps1' --dangerously-skip-permissions @args\r\n")

    # Hand-written POSIX launchers, each left byte for byte. Among them every shape an earlier draft of
    # this change carried into the shim, and the shapes PR #920's review rounds found it mis-carried.
    HAND_SH = {
        "exports and a launch (once carried)": ('#!/usr/bin/env bash\nset -euo pipefail\nexport BRIDGE_CHANNEL_NAME=chan BRIDGE_CHANNEL_TRANSPORT=http\n'
                                                "BRIDGE_CHANNEL_PORT='8790'; export BRIDGE_CHANNEL_PORT\ncd \"$HOME\"\n"
                                                'exec "$HOME/x/examples/start-channel-session.sh" --dangerously-skip-permissions "$@"\n'),
        "a hand shim baking in claude arguments (once carried)": ('#!/usr/bin/env bash\nexport BRIDGE_CHANNEL_NAME=chan\n'
                                                                  'exec "$HOME/agent-webhook-bridge-prod/examples/start-channel-session.sh" --dangerously-skip-permissions "$@"\n'),
        "a hand copy running claude (once backed up and replaced)": "#!/bin/sh\n# my hand-copied launcher\nexec claude --dangerously-load-development-channels server:chan \"$@\"\n",
        "a non-exec launch (once carried)": '#!/bin/sh\n"$HOME/x/examples/start-channel-session.sh" --dangerously-skip-permissions "$@"\n',
        "claude by its full path (review round 3)": "#!/bin/sh\nexec /home/u/.claude/local/claude --dangerously-load-development-channels server:chan \"$@\"\n",
        "an export after the launch line (review round 2)": ('#!/bin/sh\nexport BRIDGE_CHANNEL_PORT=8790\nexec ~/x/start-channel-session.sh "$@"\n'
                                                             "export BRIDGE_CHANNEL_PORT=9999\n"),
        "a variable set after a launch that returns (review round 2)": '#!/bin/sh\n~/x/start-channel-session.sh "$@"\nSSH_KEY=k; export SSH_KEY\nexit $?\n',
        "an env -S shebang setting a variable (review round 3)": '#!/usr/bin/env -S FOO=1 bash\nexec ~/x/start-channel-session.sh "$@"\n',
        "a `#` inside a word (review round 2)": "#!/bin/sh\nexport PASS=ab#cd\nexec ~/x/start-channel-session.sh\n",
        "a secret built from a variable": '#!/bin/sh\nexport API_TOKEN="s3cr3t-$SUFFIX"\nexec ~/x/start-channel-session.sh --key "s3cr3t two" "$@"\n',
        "a sourced file": '#!/bin/sh\n. ~/.tunnel-env\nexec ~/x/start-channel-session.sh "$@"\n',
        "the README's hand-written shim": None,
        "this repo's own launcher, copied": None,
        "a wrongly placed framework marker (line 6)": "#!/bin/sh\n#\n#\n#\n#\n# coord-launcher-shim\nexec ~/x/start-channel-session.sh\n",
    }

    def _readme_hand_shims(self):
        with open(os.path.join(pbt._bundled_snapshot_dir(), "README.md"), encoding="utf-8") as fh:
            readme = fh.read()
        import re

        section = readme[readme.index("**Without the framework, by hand.**"):]
        blocks = dict(re.findall(r"```(sh|bat|powershell)\n(.*?)```", section, re.DOTALL)[:3])
        self.assertEqual(sorted(blocks), ["bat", "powershell", "sh"])
        return {fence: "\n".join(line.strip() for line in body.splitlines()).replace("<channel>", "chan") + "\n"
                for fence, body in blocks.items()}

    @unittest.skipIf(os.name == "nt", "POSIX file modes")
    def test_a_hand_written_posix_launcher_is_left_byte_identical_with_exit_7(self):
        self._root()
        with open(os.path.join(pbt._bundled_snapshot_dir(), "bin", "start-claude.sh"), encoding="utf-8") as fh:
            copied = fh.read()
        readme_sh = self._readme_hand_shims()["sh"]
        for label, text in self.HAND_SH.items():
            with self.subTest(label):
                text = {"the README's hand-written shim": readme_sh, "this repo's own launcher, copied": copied}.get(label, text)
                with open(self.shim, "w", encoding="utf-8") as fh:
                    fh.write(text)
                os.chmod(self.shim, 0o750)
                before = os.stat(self.shim)
                rc, out = self._write()
                self.assertEqual((rc, self._status(out)), (7, "launcher-shim-status: launcher_kept"), out + self.err)
                self.assertIn(f"{self.shim} is a launcher this tool did not write, LEFT IN PLACE byte for byte; nothing was written", self.err)
                target = os.path.join(self.root, "bin", "start-claude")
                self.assertIn(f"rename {self.shim} to start-claude.sh.mine; then re-run", self.err)
                self.assertIn(f"in start-claude.sh, `exec '{target}' \"$@\"`", self.err)
                self.assertNotIn("s3cr3t", out + self.err, "a launcher's line is never quoted")
                with open(self.shim, encoding="utf-8") as fh:
                    self.assertEqual(fh.read(), text)
                after = os.stat(self.shim)
                self.assertEqual((after.st_ino, after.st_mode, after.st_mtime_ns), (before.st_ino, before.st_mode, before.st_mtime_ns))
                self.assertEqual(self._home_files(), ["start-claude.sh"], "no rename, no backup, no temporary file")

    @unittest.skipIf(os.name == "nt", "POSIX symbolic link")
    def test_a_dangling_link_at_the_shim_path_is_left_in_place(self):
        self._root()
        os.symlink(os.path.join(self.tmp.name, "gone"), self.shim)
        rc, out = self._write()
        self.assertEqual((rc, self._status(out)), (7, "launcher-shim-status: launcher_kept"), out + self.err)
        self.assertTrue(os.path.islink(self.shim))

    def test_a_hand_written_windows_launcher_is_left_byte_identical(self):
        ours = dict(pbt.launcher_shims("chan", "C:\\r", "nt"))
        readme = self._readme_hand_shims()
        layouts = {
            "a .bat setting and passing (once carried)": {"start-claude.bat": self.HAND_BAT},
            "a .bat and .ps1 that agree (once carried)": {"start-claude.bat": self.HAND_BAT, "start-claude.ps1": self.HAND_PS1},
            "one name in two letter cases (review round 2)": {"start-claude.bat": self.HAND_BAT.replace("setlocal\r\n", 'setlocal\r\nset "tunnel_host=old@bridge.example"\r\n')},
            "a set after the launch line (review round 2)": {"start-claude.bat": '@echo off\r\nset "TUNNEL_HOST=dev@bridge.example"\r\n'
                                                                                'call "C:\\awb\\examples\\start-claude.bat" %*\r\nset TUNNEL_HOST=\r\n'},
            "a $env: assignment after the launch line (review round 2)": {"start-claude.ps1": "& 'C:\\awb\\examples\\start-claude.ps1' @args\r\n$env:SSH_KEY = 'k'\r\n"},
            "PowerShell without -NoProfile (review round 3)": {"start-claude.bat": 'powershell -ExecutionPolicy Bypass -File "C:\\awb\\examples\\start-claude.ps1" %*\r\n'},
            "a .ps1 @name splat (review round 3)": {"start-claude.ps1": "$extra = @('--verbose')\r\n& 'C:\\awb\\examples\\start-claude.ps1' @extra @args\r\n"},
            "claude by its full path (review round 3)": {"start-claude.ps1": "& 'C:\\Users\\u\\.local\\bin\\claude.exe' --dangerously-load-development-channels server:chan @args\r\n"},
            "the README's hand-written pair": {"start-claude.bat": readme["bat"].replace("\n", "\r\n"), "start-claude.ps1": readme["powershell"].replace("\n", "\r\n")},
            "a hand .bat beside a shim of ours": {"start-claude.bat": self.HAND_BAT, "start-claude.ps1": ours["start-claude.ps1"]},
            "a shim of ours beside a hand .ps1": {"start-claude.bat": ours["start-claude.bat"], "start-claude.ps1": self.HAND_PS1},
            "a wrongly cased framework marker": {"start-claude.bat": "@echo off\r\nrem coord-launcher-shim\r\nclaude --dangerously-load-development-channels server:chan %*\r\n"},
        }
        for label, files in layouts.items():
            with self.subTest(label):
                home, refusal, lines = self._install_nt(files, {"TUNNEL_HOST": "env@bridge.example"})
                self.assertIsInstance(refusal, pbt.LauncherShimRefused, lines)
                self.assertEqual(refusal.status, "launcher_kept")
                self.assertEqual(pbt.LAUNCHER_SHIM_EXIT[refusal.status], 7)
                foreign = [n for n, t in files.items() if t not in ours.values()]
                for name in foreign:
                    self.assertIn(f"rename {os.path.join(home, name)} to {name}.mine", str(refusal))
                if "start-claude.bat" in foreign:
                    self.assertIn('in start-claude.bat, `call "C:\\r\\bin\\start-claude.cmd" %*`', str(refusal))
                if "start-claude.ps1" in foreign:
                    self.assertIn("in start-claude.ps1, `& 'C:\\r\\bin\\start-claude.cmd' @args`", str(refusal))
                self.assertIn("setx NAME value", str(refusal))
                self.assertNotIn("bridge.example", str(refusal), "a launcher's line is never quoted")
                self._assert_untouched(home, files)

    def test_a_windows_launcher_not_in_utf8_is_left_in_place(self):
        data = b"\xff\xfe" + "# my own launcher\r\n& claude @args\r\n".encode("utf-16-le")
        home = self._windows_home_bytes({"start-claude.ps1": data})
        with self.assertRaises(pbt.LauncherShimRefused) as cm:
            pbt.install_launcher_shims("chan", "C:\\r", home, "nt")
        self.assertEqual(cm.exception.status, "launcher_kept")
        self.assertEqual(os.listdir(home), ["start-claude.ps1"])
        with open(os.path.join(home, "start-claude.ps1"), "rb") as fh:
            self.assertEqual(fh.read(), data)

    # Our own shim: read under a closed set — exactly what launcher_shims generates, or kept.

    def test_our_shim_is_rewritten_for_a_moved_root_keeping_its_extra_args(self):
        old = os.path.join(self.tmp.name, "old-data", "agent-webhook-bridge", "client", "chan")
        [(_, body)] = pbt.launcher_shims("chan", old, "posix", "--dangerously-skip-permissions")
        self._root()
        with open(self.shim, "w", encoding="utf-8") as fh:
            fh.write(body)
        rc, out = self._write()
        self.assertEqual((rc, self._status(out)), (0, "launcher-shim-status: written"), out + self.err)
        self.assertIn(f"launcher shim: {self.shim} rewritten.", out)
        with open(self.shim, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), pbt.launcher_shims("chan", self.root, "posix", "--dangerously-skip-permissions")[0][1])
        self.assertEqual(self._home_files(), ["start-claude.sh"], "no backup of our own shim")
        rc, out = self._write()
        self.assertEqual((rc, self._status(out)), (0, "launcher-shim-status: up_to_date"))

    def test_a_shim_of_ours_edited_by_hand_is_kept_naming_the_line(self):
        self._root()
        [(_, body)] = pbt.launcher_shims("chan", self.root, "posix", "--a")
        lines = body.splitlines(keepends=True)
        at_launcher = next(i for i, line in enumerate(lines) if line.startswith("launcher="))
        at_extra = next(i for i, line in enumerate(lines) if line.startswith("BRIDGE_CLAUDE_EXTRA_ARGS="))
        edits = {
            # (label): (the edited text, the 1-based line the refusal names)
            "a template line changed": (body.replace("exec ", "exec  "), len(lines)),
            "an environment line added (once carried)": ("".join(lines[:at_launcher] + ["TUNNEL_HOST='s3cr3t@h'; export TUNNEL_HOST\n"] + lines[at_launcher:]), at_launcher + 1),
            "the extra arguments set twice (read first-wins, run last-wins)": (
                "".join(lines[:at_extra + 1] + ["BRIDGE_CLAUDE_EXTRA_ARGS='--b'; export BRIDGE_CLAUDE_EXTRA_ARGS\n"] + lines[at_extra + 1:]), at_extra + 2),
            "the channel set twice": ("".join(lines[:at_extra] + ["BRIDGE_CHANNEL_NAME='chan'; export BRIDGE_CHANNEL_NAME\n"] + lines[at_extra:]), at_extra + 1),
            "extra arguments that are not plain tokens": (body.replace("BRIDGE_CLAUDE_EXTRA_ARGS='--a'", "BRIDGE_CLAUDE_EXTRA_ARGS='--a $X'"), at_extra + 1),
            "a line appended": (body + "export LATE=1\n", len(lines) + 1),
        }
        for label, (edited, line) in edits.items():
            with self.subTest(label):
                with open(self.shim, "w", encoding="utf-8") as fh:
                    fh.write(edited)
                before = os.stat(self.shim)
                rc, out = self._write("--claude-extra-args=--a")
                self.assertEqual((rc, self._status(out)), (7, "launcher-shim-status: launcher_kept"), out + self.err)
                self.assertIn(f"{self.shim} is this channel's launcher shim, but line {line} is not the line this tool generates there", self.err)
                self.assertIn("The shim is generated, never edited", self.err)
                self.assertNotIn("s3cr3t", self.err)
                with open(self.shim, encoding="utf-8") as fh:
                    self.assertEqual(fh.read(), edited)
                self.assertEqual(os.stat(self.shim).st_ino, before.st_ino)
                self.assertEqual(self._home_files(), ["start-claude.sh"])

    # What releases 0.98.0 through 0.103.0 wrote, byte for byte (generated by v0.98.0's launcher_shims; the
    # template is the same in every release since). Every seat upgrading holds one of these: a template
    # change that stops reading them as generated would leave every such seat `launcher_kept`.
    RELEASED_SHIMS = {
        'posix': ('/home/seat/.local/share/agent-webhook-bridge/client/chan', {
            'start-claude.sh': (
                '#!/bin/sh\n'
                '# agent-webhook-bridge launcher shim (provision-board-tools.py --write-launcher-shim)\n'
                "# Runs the channel launcher of the release this seat's client root has installed; rewritten, never edited.\n"
                "BRIDGE_CHANNEL_NAME='chan'; export BRIDGE_CHANNEL_NAME\n"
                "BRIDGE_CLAUDE_EXTRA_ARGS='--dangerously-skip-permissions'; export BRIDGE_CLAUDE_EXTRA_ARGS\n"
                "launcher='/home/seat/.local/share/agent-webhook-bridge/client/chan/bin/start-claude'\n"
                '[ -x "$launcher" ] || { echo \'/home/seat/.local/share/agent-webhook-bridge/client/chan/bin/start-claude is missing: this seat\'\\\'\'s channel client is not installed, or predates the launcher it ships. Run provision-board-tools.py --role b --bootstrap-client for channel chan.\' >&2; exit 2; }\n'
                'exec "$launcher" "$@"\n'
            ),
        }),
        'nt': ('C:\\Users\\seat\\AppData\\Local\\agent-webhook-bridge\\client\\chan', {
            'start-claude.bat': (
                '@echo off\r\n'
                'rem agent-webhook-bridge launcher shim (provision-board-tools.py --write-launcher-shim)\r\n'
                "rem Runs the channel launcher of the release this seat's client root has installed.\r\n"
                'setlocal\r\n'
                'set "BRIDGE_CHANNEL_NAME=chan"\r\n'
                'set "BRIDGE_CLAUDE_EXTRA_ARGS=--dangerously-skip-permissions"\r\n'
                'if not exist "C:\\Users\\seat\\AppData\\Local\\agent-webhook-bridge\\client\\chan\\bin\\start-claude.cmd" (echo C:\\Users\\seat\\AppData\\Local\\agent-webhook-bridge\\client\\chan\\bin\\start-claude.cmd is missing: this seat\'s channel client is not installed, or predates the launcher it ships. Run provision-board-tools.py --role b --bootstrap-client for channel chan. 1>&2 & exit /b 2)\r\n'
                'call "C:\\Users\\seat\\AppData\\Local\\agent-webhook-bridge\\client\\chan\\bin\\start-claude.cmd" %*\r\n'
                'exit /b %ERRORLEVEL%\r\n'
            ),
            'start-claude.ps1': (
                '# agent-webhook-bridge launcher shim (provision-board-tools.py --write-launcher-shim)\r\n'
                "# Runs the channel launcher of the release this seat's client root has installed.\r\n"
                "$env:BRIDGE_CHANNEL_NAME = 'chan'\r\n"
                "$env:BRIDGE_CLAUDE_EXTRA_ARGS = '--dangerously-skip-permissions'\r\n"
                "$launcher = 'C:\\Users\\seat\\AppData\\Local\\agent-webhook-bridge\\client\\chan\\bin\\start-claude.cmd'\r\n"
                "if (-not (Test-Path -LiteralPath $launcher)) { [Console]::Error.WriteLine('C:\\Users\\seat\\AppData\\Local\\agent-webhook-bridge\\client\\chan\\bin\\start-claude.cmd is missing: this seat''s channel client is not installed, or predates the launcher it ships. Run provision-board-tools.py --role b --bootstrap-client for channel chan.'); exit 2 }\r\n"
                '& $launcher @args\r\n'
                'exit $LASTEXITCODE\r\n'
            ),
        }),
    }

    def test_every_released_shim_is_read_as_generated_and_keeps_its_extra_args(self):
        for os_name, (root, files) in self.RELEASED_SHIMS.items():
            with self.subTest(os_name):
                home = self._windows_home(files)
                with mock.patch.dict(os.environ, {}, clear=True):
                    status, lines = pbt.install_launcher_shims("chan", root, home, os_name)
                # Same root: the .sh is current; the .bat gains the quotes around its path, the .ps1 its byte-order mark.
                self.assertEqual(status, "written" if os_name == "nt" else "up_to_date", lines)
                with mock.patch.dict(os.environ, {}, clear=True):
                    status, lines = pbt.install_launcher_shims("chan", root + "-moved", home, os_name)
                self.assertEqual(status, "written", lines)
                for name, body in pbt.launcher_shims("chan", root + "-moved", os_name, "--dangerously-skip-permissions"):
                    with open(os.path.join(home, name), encoding="utf-8-sig", newline="") as fh:
                        self.assertEqual(fh.read(), body, name)

    def test_the_bat_line_that_reports_a_missing_launcher_has_no_bracket_of_the_path_outside_quotes(self):
        root = "C:\\Users\\Ann (work)\\AppData\\Local\\agent-webhook-bridge\\client\\chan"
        bat = dict(pbt.launcher_shims("chan", root, "nt"))["start-claude.bat"]
        line = next(ln for ln in bat.splitlines() if ln.startswith("if not exist"))
        unquoted = re.sub(r'"[^"]*"', "", line)
        self.assertEqual((1, 1), (unquoted.count("("), unquoted.count(")")), line)
        self.assertTrue(unquoted.endswith("exit /b 2)"), line)

    def test_a_windows_pair_of_ours_that_disagrees_is_kept_unless_the_run_names_the_arguments(self):
        a = dict(pbt.launcher_shims("chan", "C:\\r", "nt", "--a"))
        b = dict(pbt.launcher_shims("chan", "C:\\r", "nt", "--b"))
        files = {"start-claude.bat": a["start-claude.bat"], "start-claude.ps1": b["start-claude.ps1"]}
        home, refusal, lines = self._install_nt(files, {"TUNNEL_HOST": "a@b"})
        self.assertIsInstance(refusal, pbt.LauncherShimRefused, lines)
        self.assertEqual(refusal.status, "launcher_kept")
        self.assertIn("but they set different claude arguments", str(refusal))
        self.assertIn("Re-run with --claude-extra-args=<args>", str(refusal))
        self._assert_untouched(home, files)
        # An explicit value replaces the arguments of both files, so the disagreement is settled by it.
        for given in ("--a", "--c", ""):
            with self.subTest(given):
                home, status, lines = self._install_nt(files, {"TUNNEL_HOST": "a@b"}, extra_args=given)
                self.assertEqual(status, "written", lines)
                for name, body in pbt.launcher_shims("chan", "C:\\r", "nt", given):
                    with open(os.path.join(home, name), encoding="utf-8-sig", newline="") as fh:
                        self.assertEqual(fh.read(), body, name)

    def test_a_windows_shim_of_ours_edited_by_hand_is_kept(self):
        ours = dict(pbt.launcher_shims("chan", "C:\\r", "nt"))
        bat = ours["start-claude.bat"].replace("setlocal\r\n", 'setlocal\r\nset "TUNNEL_HOST=device@bridge.example"\r\n')
        ps1 = ours["start-claude.ps1"].replace("$launcher =", "$env:TUNNEL_HOST = 'device@bridge.example'\r\n$launcher =")
        for files in ({"start-claude.bat": bat, "start-claude.ps1": ours["start-claude.ps1"]},
                      {"start-claude.bat": ours["start-claude.bat"], "start-claude.ps1": ps1}):
            with self.subTest(sorted(n for n in files if files[n] not in ours.values())):
                home, refusal, lines = self._install_nt(files, {"TUNNEL_HOST": "a@b"})
                self.assertIsInstance(refusal, pbt.LauncherShimRefused, lines)
                self.assertEqual(refusal.status, "launcher_kept")
                self._assert_untouched(home, files)

    def test_one_windows_shim_of_ours_completes_the_pair_with_its_extra_args(self):
        ours = dict(pbt.launcher_shims("chan", "C:\\r", "nt", "--a"))
        home, status, lines = self._install_nt({"start-claude.bat": ours["start-claude.bat"]}, {"TUNNEL_HOST": "seat@bridge"})
        self.assertEqual(status, "written", lines)
        with open(os.path.join(home, "start-claude.ps1"), encoding="utf-8-sig", newline="") as fh:
            self.assertEqual(fh.read(), ours["start-claude.ps1"])

    def test_the_missing_half_of_a_windows_pair_needs_tunnel_host_too(self):
        # The reported sequence: an operator's .bat beside a shim .ps1 of ours is kept; the operator
        # renames the .bat aside and re-runs. The .bat written now runs a launcher that exits without
        # TUNNEL_HOST, which the renamed file may have been the one setting.
        ours = dict(pbt.launcher_shims("chan", "C:\\r", "nt"))
        files = {"start-claude.bat": self.HAND_BAT, "start-claude.ps1": ours["start-claude.ps1"]}
        home, refusal, lines = self._install_nt(files, {"TUNNEL_HOST": "seat@bridge"})
        self.assertEqual(refusal.status, "launcher_kept", lines)
        for name in files:
            self.assertIn(f"rename {os.path.join(home, name)} to {name}.mine", str(refusal), "on Windows, both files aside")
        os.rename(os.path.join(home, "start-claude.bat"), os.path.join(home, "start-claude.bat.mine"))
        for persisted in ({}, {"TUNNEL_HOST": pbt.TUNNEL_HOST_PLACEHOLDER}):
            with self.subTest(persisted), mock.patch.dict(os.environ, persisted, clear=True):
                with self.assertRaises(pbt.LauncherShimRefused) as cm:
                    pbt.install_launcher_shims("chan", "C:\\r", home, "nt")
                self.assertEqual(cm.exception.status, "needs_setting")
                self.assertEqual(sorted(os.listdir(home)), ["start-claude.bat.mine", "start-claude.ps1"], "nothing written")
        with mock.patch.dict(os.environ, {"TUNNEL_HOST": "seat@bridge"}, clear=True):
            status, lines = pbt.install_launcher_shims("chan", "C:\\r", home, "nt")
        self.assertEqual(status, "written", lines)
        self.assertEqual(sorted(os.listdir(home)), ["start-claude.bat", "start-claude.bat.mine", "start-claude.ps1"])

    def test_the_windows_ps1_shim_carries_a_utf8_bom_and_a_bomless_one_is_rewritten_once(self):
        home, status, _lines = self._install_nt({}, {"TUNNEL_HOST": "a@b"})
        self.assertEqual(status, "written")
        with open(os.path.join(home, "start-claude.ps1"), "rb") as fh:
            self.assertTrue(fh.read().startswith(b"\xef\xbb\xbf"))
        with open(os.path.join(home, "start-claude.bat"), "rb") as fh:
            self.assertFalse(fh.read().startswith(b"\xef\xbb\xbf"), "cmd would run the BOM as part of `@echo off`")
        with mock.patch.dict(os.environ, {}, clear=True):
            status, _lines = pbt.install_launcher_shims("chan", "C:\\r", home, "nt")
        self.assertEqual(status, "up_to_date")
        released = dict(pbt.launcher_shims("chan", "C:\\r", "nt"))  # what releases before this one wrote: no BOM
        home, status, lines = self._install_nt(released)
        self.assertEqual(status, "written", lines)
        self.assertEqual(lines, [f"launcher shim: {os.path.join(home, 'start-claude.bat')} is up to date.",
                                 f"launcher shim: {os.path.join(home, 'start-claude.ps1')} rewritten."])

    # No launcher yet, on Windows: the launcher the shim runs exits at once without TUNNEL_HOST.

    def test_the_tunnel_host_placeholder_is_the_one_the_pack_launcher_refuses(self):
        with open(os.path.join(pbt._bundled_snapshot_dir(), "bin", "start-claude.ps1"), encoding="utf-8") as fh:
            ps1 = fh.read()
        import re

        self.assertEqual(re.findall(r'Write-Error "(\w+) is not set', ps1), ["TUNNEL_HOST"], "the one input it exits without")
        self.assertIn(f"$TunnelHost -eq '{pbt.TUNNEL_HOST_PLACEHOLDER}'", ps1)
        self.assertIn(f"else {{ '{pbt.TUNNEL_HOST_PLACEHOLDER}' }}", ps1)

    def test_a_windows_seat_with_no_launcher_needs_tunnel_host_in_the_persisted_environment(self):
        for persisted in ({}, {"TUNNEL_HOST": ""}, {"tunnel_host": ""}, {"TUNNEL_HOST": pbt.TUNNEL_HOST_PLACEHOLDER},
                          {"Tunnel_Host": pbt.TUNNEL_HOST_PLACEHOLDER.upper()}):
            with self.subTest(persisted), mock.patch.object(pbt, "_launch_environment", return_value=persisted):
                # Set in this process only: a `set` in this terminal does not reach the next one.
                home, refusal, lines = self._install_nt({}, {"TUNNEL_HOST": "this-terminal@only"})
                self.assertIsInstance(refusal, pbt.LauncherShimRefused, lines)
                self.assertEqual((refusal.status, pbt.LAUNCHER_SHIM_EXIT[refusal.status]), ("needs_setting", 8))
                self.assertIn("setx TUNNEL_HOST <agent>@<bridge-host>", str(refusal))
                self.assertEqual(os.listdir(home), [])
        for persisted in ({"TUNNEL_HOST": "seat@bridge"}, {"tunnel_host": "seat@bridge"}):
            with self.subTest(persisted), mock.patch.object(pbt, "_launch_environment", return_value=persisted):
                home, status, lines = self._install_nt({})
                self.assertEqual(status, "written", lines)
                self.assertEqual(sorted(os.listdir(home)), ["start-claude.bat", "start-claude.ps1"])

    def test_on_windows_tunnel_host_counts_only_from_the_persisted_environment(self):
        class FakeWinreg:
            HKEY_CURRENT_USER, HKEY_LOCAL_MACHINE = "HKCU", "HKLM"

            def __init__(self, hives):
                self.hives = hives

            def OpenKey(self, hive, _key):
                if hive not in self.hives:
                    raise FileNotFoundError(hive)
                return contextlib.nullcontext(self.hives[hive])

            def EnumValue(self, values, i):
                if i >= len(values):
                    raise OSError("no more")
                return (*values[i], 1)

        with mock.patch.dict(os.environ, {"TUNNEL_HOST": "only-this-terminal"}, clear=True):
            self.assertEqual(pbt._launch_environment(FakeWinreg({})), {})
            self.assertEqual(pbt._launch_environment(FakeWinreg({"HKCU": [("TUNNEL_HOST", "a@b")]})), {"TUNNEL_HOST": "a@b"})
            self.assertEqual(pbt._launch_environment(FakeWinreg({"HKLM": [("TUNNEL_HOST", "m@b")], "HKCU": [("TUNNEL_HOST", "u@b")]})),
                             {"TUNNEL_HOST": "u@b"}, "the user's value over the machine's")

    def test_a_posix_seat_with_no_launcher_gets_the_shim(self):
        self._root()
        with mock.patch.object(pbt, "_launch_environment", side_effect=AssertionError("no environment check on POSIX")):
            rc, out = self._write()
        self.assertEqual((rc, self._status(out)), (0, "launcher-shim-status: written"))

    # The swap, and what a fault leaves.

    def _fail_nth_replace(self, n):
        real, calls = os.replace, []

        def replace(src, dst):
            calls.append(dst)
            if len(calls) == n:
                raise PermissionError(13, "Permission denied", dst)
            return real(src, dst)

        return mock.patch.object(pbt.os, "replace", side_effect=replace)

    def test_a_failed_swap_removes_its_temporary_files_and_says_the_pair_is_mixed(self):
        files = dict(pbt.launcher_shims("chan", "C:\\old", "nt", "--a"))
        home = self._windows_home(files)
        with mock.patch.dict(os.environ, {}, clear=True), self._fail_nth_replace(2):
            with self.assertRaises(pbt.LauncherShimRefused) as cm:
                pbt.install_launcher_shims("chan", "C:\\r", home, "nt")
        self.assertEqual((cm.exception.status, cm.exception.partly), ("io_error", True))
        bat, ps1 = (os.path.join(home, n) for n in ("start-claude.bat", "start-claude.ps1"))
        self.assertIn(f"{bat} holds the new shim", str(cm.exception))
        self.assertIn(f"replacing {ps1} failed", str(cm.exception))
        self.assertIn("MIXED", str(cm.exception))
        self.assertEqual(sorted(os.listdir(home)), ["start-claude.bat", "start-claude.ps1"], "no temporary file left")
        with open(ps1, encoding="utf-8", newline="") as fh:
            self.assertEqual(fh.read(), files["start-claude.ps1"])
        # The pair is mixed — the .bat names the new root, the .ps1 the old — and a re-run completes it:
        # a client root is derived, not a setting, so two roots are not a disagreement to keep.
        with mock.patch.dict(os.environ, {}, clear=True):
            status, lines = pbt.install_launcher_shims("chan", "C:\\r", home, "nt")
        self.assertEqual(status, "written", lines)
        for name, body in pbt.launcher_shims("chan", "C:\\r", "nt", "--a"):
            with open(os.path.join(home, name), encoding="utf-8-sig", newline="") as fh:
                self.assertEqual(fh.read(), body, name)

    def test_a_partial_swap_that_changed_the_arguments_is_completed_by_a_re_run_with_them(self):
        files = dict(pbt.launcher_shims("chan", "C:\\r", "nt", "--a"))
        home = self._windows_home(files)
        with mock.patch.dict(os.environ, {}, clear=True), self._fail_nth_replace(2):
            with self.assertRaises(pbt.LauncherShimRefused) as cm:
                pbt.install_launcher_shims("chan", "C:\\r", home, "nt", extra_args="--b")
        self.assertEqual((cm.exception.status, cm.exception.partly), ("io_error", True))
        self.assertIn('re-run with the same --claude-extra-args="--b"', str(cm.exception))
        b = dict(pbt.launcher_shims("chan", "C:\\r", "nt", "--b"))
        with open(os.path.join(home, "start-claude.bat"), encoding="utf-8", newline="") as fh:
            self.assertEqual(fh.read(), b["start-claude.bat"])
        # Without the value the pair disagrees and is kept, as the message says.
        with mock.patch.dict(os.environ, {}, clear=True):
            with self.assertRaises(pbt.LauncherShimRefused) as kept:
                pbt.install_launcher_shims("chan", "C:\\r", home, "nt")
        self.assertEqual(kept.exception.status, "launcher_kept")
        with mock.patch.dict(os.environ, {}, clear=True):
            status, lines = pbt.install_launcher_shims("chan", "C:\\r", home, "nt", extra_args="--b")
        self.assertEqual(status, "written", lines)
        for name, body in b.items():
            with open(os.path.join(home, name), encoding="utf-8-sig", newline="") as fh:
                self.assertEqual(fh.read(), body, name)

    def test_a_partial_swap_that_kept_the_arguments_says_a_plain_re_run_completes_it(self):
        home = self._windows_home(dict(pbt.launcher_shims("chan", "C:\\old", "nt", "--a")))
        with mock.patch.dict(os.environ, {}, clear=True), self._fail_nth_replace(2):
            with self.assertRaises(pbt.LauncherShimRefused) as cm:
                pbt.install_launcher_shims("chan", "C:\\r", home, "nt")
        self.assertIn("re-run (no --claude-extra-args needed)", str(cm.exception))

    def test_a_failed_write_leaves_every_file_as_it_was(self):
        files = dict(pbt.launcher_shims("chan", "C:\\old", "nt"))
        home = self._windows_home(files)
        real, calls = pbt._stage_text, []

        def fail_second(path, data, mode):
            calls.append(path)
            if len(calls) == 2:
                raise PermissionError(13, "Permission denied", path)
            return real(path, data, mode)

        with mock.patch.dict(os.environ, {}, clear=True), mock.patch.object(pbt, "_stage_text", side_effect=fail_second):
            with self.assertRaises(PermissionError):
                pbt.install_launcher_shims("chan", "C:\\r", home, "nt")
        self._assert_untouched(home, files)

    def test_an_onboarding_run_says_a_failed_swap_wrote_part_of_the_pair_with_its_status(self):
        home = self._windows_home({})
        out = io.StringIO()
        with mock.patch.dict(os.environ, {"TUNNEL_HOST": "a@b"}, clear=True), self._fail_nth_replace(2), \
             mock.patch.object(pbt, "_launcher_shim_unavailable", return_value=("C:\\r", None, None)), \
             mock.patch.object(pbt, "_host_b_home", return_value=home), \
             mock.patch.object(pbt, "install_launcher_shims", functools.partial(pbt.install_launcher_shims, os_name="nt")), \
             contextlib.redirect_stdout(out):
            pbt._offer_launcher_shim("chan")
        said = out.getvalue().strip().splitlines()
        self.assertTrue(said[0].startswith("⚠ launcher shim: PARTLY written — "), said)
        self.assertEqual(said[-1], "launcher-shim-status: io_error")

    def test_an_onboarding_run_says_a_failed_first_swap_wrote_nothing_with_its_status(self):
        files = dict(pbt.launcher_shims("chan", "C:\\old", "nt"))
        home = self._windows_home(files)
        out = io.StringIO()
        with mock.patch.dict(os.environ, {"TUNNEL_HOST": "a@b"}, clear=True), self._fail_nth_replace(1), \
             mock.patch.object(pbt, "_launcher_shim_unavailable", return_value=("C:\\r", None, None)), \
             mock.patch.object(pbt, "_host_b_home", return_value=home), \
             mock.patch.object(pbt, "install_launcher_shims", functools.partial(pbt.install_launcher_shims, os_name="nt")), \
             contextlib.redirect_stdout(out):
            pbt._offer_launcher_shim("chan")
        said = out.getvalue().strip().splitlines()
        self.assertTrue(said[0].startswith("⚠ launcher shim: NOT written — [Errno 13] Permission denied"), said)
        self.assertEqual(said[-1], "launcher-shim-status: io_error")
        self._assert_untouched(home, files)

    def test_an_onboarding_run_on_a_windows_seat_without_tunnel_host_says_so_with_its_status(self):
        home = self._windows_home({})
        out = io.StringIO()
        with mock.patch.dict(os.environ, {}, clear=True), \
             mock.patch.object(pbt, "_launcher_shim_unavailable", return_value=("C:\\r", None, None)), \
             mock.patch.object(pbt, "_host_b_home", return_value=home), \
             mock.patch.object(pbt, "install_launcher_shims", functools.partial(pbt.install_launcher_shims, os_name="nt")), \
             contextlib.redirect_stdout(out):
            pbt._offer_launcher_shim("chan")
        said = out.getvalue().strip().splitlines()
        self.assertTrue(said[0].startswith("⚠ launcher shim: NOT written — "), said)
        self.assertEqual(said[-1], "launcher-shim-status: needs_setting")
        self.assertEqual(os.listdir(home), [])

    def test_bootstrap_client_installs_the_client_and_keeps_a_launcher_it_did_not_write(self):
        project = os.path.join(self.tmp.name, "project")
        os.makedirs(project)
        with open(os.path.join(project, ".mcp.json"), "w", encoding="utf-8") as fh:
            json.dump({"mcpServers": {"chan": {"command": "node", "args": [os.path.join(project, ".channel-server", pbt.CHANNEL_MJS_BASENAME)],
                                               "env": {"BRIDGE_TOOLS_ENDPOINT": "http://127.0.0.1:9/agent-tools/call"}}}}, fh)
        hand = '#!/bin/sh\nexport SSH_KEY="$HOME/.ssh/k"\nexec ~/x/start-channel-session.sh --dangerously-skip-permissions "$@"\n'
        with open(self.shim, "w", encoding="utf-8") as fh:
            fh.write(hand)
        ran = []

        def fake_run(cmd, env=None, cwd=None, check=False):
            ran.append(cmd)
            self._root()
            return mock.Mock(returncode=0)

        out = io.StringIO()
        with mock.patch.dict(os.environ, {"HOME": self.home, "XDG_DATA_HOME": self.data}), \
             mock.patch.object(pbt, "_require_node_20"), \
             mock.patch.object(pbt.subprocess, "run", side_effect=fake_run), \
             contextlib.redirect_stdout(out):
            rc = pbt.main(["--role", "b", "--agent", "a", "--bootstrap-client", "--project-dir", project, "--channel-name", "chan"])
        said = out.getvalue()
        self.assertEqual(rc, 0, said)
        self.assertTrue(ran, "the client install ran")
        lines = said.strip().splitlines()
        ok = next(i for i, line in enumerate(lines) if line.startswith("--bootstrap-client: OK"))
        warn = next(i for i, line in enumerate(lines) if line.startswith("⚠ launcher shim: NOT written"))
        self.assertLess(ok, warn, "the warning comes after the run's own OK line")
        self.assertEqual(lines[-1], "launcher-shim-status: launcher_kept")
        self.assertIn("LEFT IN PLACE byte for byte", said)
        with open(self.shim, encoding="utf-8") as fh:
            self.assertEqual(fh.read(), hand)
        self.assertEqual(self._home_files(), ["start-claude.sh"])

    def test_the_readme_s_status_table_is_the_exit_table(self):
        with open(os.path.join(pbt._bundled_snapshot_dir(), "README.md"), encoding="utf-8") as fh:
            readme = fh.read()
        for token, code in pbt.LAUNCHER_SHIM_EXIT.items():
            self.assertIn(f"| `{token}` | {code} |", readme, token)


def pathlib_uri(path):
    import pathlib

    return pathlib.Path(path).as_uri()


if __name__ == "__main__":
    unittest.main()
