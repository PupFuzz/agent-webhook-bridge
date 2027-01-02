"""The programs a board-tools seat runs by name, and how `provision-board-tools.py` puts them there:
the launcher shim in the seat's home, and the `bridge-board-call` link. Both run what the channel's
client root holds, so they update with the client; `client_root` says where that root is.

Imported from the same checkout by `provision-board-tools.py`, never run on its own.
"""

from __future__ import annotations

import os
import re
import shlex
import shutil

CLIENT_ROOT_PARENT = ("agent-webhook-bridge", "client")
# BRIDGE_CHANNEL_NAME as a client root's directory name (design §3.1).
CHANNEL_RE = re.compile(r"^[a-z0-9_-]+$")


def client_root(channel_name: str, environ=None, os_name=os.name) -> str:
    """The seat's client root for one channel (design §3.1) — where a bootstrap installs the client
    and what `.mcp.json` args point into.

    POSIX: `${XDG_DATA_HOME:-~/.local/share}/agent-webhook-bridge/client/<channel>` (a relative
    XDG_DATA_HOME is ignored, as the XDG spec requires). Windows:
    `%LOCALAPPDATA%\\agent-webhook-bridge\\client\\<channel>`. Pure over `environ` / `os_name`.
    """
    env = os.environ if environ is None else environ
    if not CHANNEL_RE.fullmatch(channel_name or ""):
        raise ValueError(f"channel name {channel_name!r} must match ^[a-z0-9_-]+$ to name a client root")
    if os_name == "nt":
        base = env.get("LOCALAPPDATA") or ""
        if not base:
            raise ValueError("%LOCALAPPDATA% is not set, so this seat's client root cannot be placed")
        import ntpath

        return ntpath.join(base, *CLIENT_ROOT_PARENT, channel_name)
    base = env.get("XDG_DATA_HOME") or ""
    if not os.path.isabs(base):
        home = env.get("HOME") or os.path.expanduser("~")
        if not os.path.isabs(home):
            raise ValueError("neither XDG_DATA_HOME nor HOME is an absolute path, so this seat's client root cannot be placed")
        base = os.path.join(home, ".local", "share")
    return os.path.join(base, *CLIENT_ROOT_PARENT, channel_name)


# --------------------------------------------------------------------------- #
# The seat's launcher shim (card#11328) — `~/start-claude.sh`, or `%USERPROFILE%\\start-claude.bat`
# + `.ps1` on Windows. It sets the channel identity and runs the launcher the client root's own
# shim names, so the launcher updates with every pack the client installs. The contract (paths,
# env, marker line, exit codes and status tokens) is declared in examples/channel-servers/README.md
# § The seat's launcher, which the coord framework builds against.
# --------------------------------------------------------------------------- #
# The client root's launcher shim, per platform: `LAUNCHER[..].name` in client-update.mjs, which
# writes it (bin/test_provision_board_tools.py holds the two equal).
CLIENT_LAUNCHER_SHIM = {"posix": "start-claude", "nt": "start-claude.cmd"}
# The line that makes a file at the seat's launcher path OURS: present, the file is rewritten in
# place when it is exactly what this tool generates; absent (and not the framework's, below), the
# file is the operator's and is left as it is.
LAUNCHER_SHIM_MARKER = "agent-webhook-bridge launcher shim (provision-board-tools.py --write-launcher-shim)"
# The line that makes a file at the seat's launcher path the coord FRAMEWORK's shim (card#11741): the
# framework owns the seat's entry point once it writes one, and the provisioner stands aside for it.
# `# coord-launcher-shim` (`REM coord-launcher-shim` in a .bat), optionally followed by a space and
# anything, as a whole line within the file's first FRAMEWORK_SHIM_MARKER_WITHIN_LINES lines.
FRAMEWORK_SHIM_MARKER = "coord-launcher-shim"
FRAMEWORK_SHIM_MARKER_WITHIN_LINES = 5
# Extra `claude` arguments the seat keeps across launcher updates; the shim sets it, the launcher
# appends it. Plain tokens only, so it is safe in sh, cmd and PowerShell quoting alike.
EXTRA_ARGS_ENV = "BRIDGE_CLAUDE_EXTRA_ARGS"
_EXTRA_ARG_RE = re.compile(r"^[A-Za-z0-9_./:=@,+-]+$")
# The outcome of a shim write, as the `launcher-shim-status: <token>` line on stdout and the exit
# code — the two a caller (the coord framework's /coord:update) branches on. README owns the table.
LAUNCHER_SHIM_EXIT = {
    "written": 0,
    "up_to_date": 0,
    "framework_shim": 0,  # the coord framework's launcher (marked, or recognised by content): left in place, nothing written
    "retry_after_launch": 3,  # the root exists but does not carry the launcher yet
    "needs_bootstrap": 4,  # no client root: an operator runs --bootstrap-client
    "conflict": 5,  # a directory, or another channel's shim, at the shim path: an operator decides
    "io_error": 6,  # the file system refused a read, rename or write: an operator fixes it, then re-runs
    "launcher_kept": 7,  # a launcher this tool did not write, or its own shim edited by hand: left untouched
    "needs_setting": 8,  # Windows, a shim file to write where none is: the persisted environment does not set TUNNEL_HOST
}


class LauncherShimRefused(Exception):
    """`partly`: some shim files were written before the run stopped (a Windows pair left mixed)."""

    def __init__(self, status: str, message: str, partly: bool = False):
        super().__init__(message)
        self.status = status
        self.partly = partly


def client_launcher_shim(root: str, os_name=os.name) -> str:
    """`<root>/bin/start-claude` (`start-claude.cmd` on Windows): the client updater's launcher shim."""
    if os_name == "nt":
        import ntpath

        return ntpath.join(root, "bin", CLIENT_LAUNCHER_SHIM["nt"])
    return os.path.join(root, "bin", CLIENT_LAUNCHER_SHIM["posix"])


def _sh_quote(text: str) -> str:
    return "'" + text.replace("'", "'\\''") + "'"


def parse_claude_extra_args(value: str) -> str:
    """`value` normalised to single-space-separated plain tokens, or ValueError naming the bad one."""
    tokens = value.split()
    bad = [t for t in tokens if not _EXTRA_ARG_RE.fullmatch(t)]
    if bad:
        raise ValueError(f"claude extra arguments must be plain tokens ({_EXTRA_ARG_RE.pattern}); refused: {bad}")
    return " ".join(tokens)


# A seat's shim is rewritten only when it is exactly what this generates (`_read_own_shim`): a change
# to the template must keep the forms already on seats readable, or every one of them is kept.
# bin/test_provision_board_tools.py RELEASED_SHIMS holds the released form.
def launcher_shims(channel_name: str, root: str, os_name=os.name, extra_args: str = "") -> list:
    """`[(file name, body)]` the seat's launcher shim is made of, for one channel. Pure.

    Every body carries `LAUNCHER_SHIM_MARKER` on a line of its own, sets BRIDGE_CHANNEL_NAME (the
    launcher's identity input, which wins over settings.local.json) and the extra `claude`
    arguments, and runs the client root's launcher shim with the arguments it was given; when that
    shim is gone it exits 2 naming the bootstrap, rather than starting an unguarded session.
    """
    if not CHANNEL_RE.fullmatch(channel_name or ""):
        raise ValueError(f"channel name {channel_name!r} must match ^[a-z0-9_-]+$")
    extra_args = parse_claude_extra_args(extra_args)
    target = client_launcher_shim(root, os_name)
    missing = (f"{target} is missing: this seat's channel client is not installed, or predates the launcher it "
               f"ships. Run provision-board-tools.py --role b --bootstrap-client for channel {channel_name}.")
    if os_name == "nt":
        # Quoted in the echo: cmd ends the block at the first unquoted `)`, and a user name can hold one.
        bat_missing = missing.replace(target, f'"{target}"', 1)
        bat = (
            "@echo off\r\n"
            f"rem {LAUNCHER_SHIM_MARKER}\r\n"
            "rem Runs the channel launcher of the release this seat's client root has installed.\r\n"
            "setlocal\r\n"
            f'set "BRIDGE_CHANNEL_NAME={channel_name}"\r\n'
            + f'set "{EXTRA_ARGS_ENV}={extra_args}"\r\n'
            + f'if not exist "{target}" (echo {bat_missing} 1>&2 & exit /b 2)\r\n'
            f'call "{target}" %*\r\n'
            "exit /b %ERRORLEVEL%\r\n"
        )
        quoted = target.replace("'", "''")
        ps1 = (
            f"# {LAUNCHER_SHIM_MARKER}\r\n"
            "# Runs the channel launcher of the release this seat's client root has installed.\r\n"
            f"$env:BRIDGE_CHANNEL_NAME = '{channel_name}'\r\n"
            + (f"$env:{EXTRA_ARGS_ENV} = '{extra_args}'\r\n" if extra_args else f"$env:{EXTRA_ARGS_ENV} = $null\r\n")
            + f"$launcher = '{quoted}'\r\n"
            f"if (-not (Test-Path -LiteralPath $launcher)) {{ [Console]::Error.WriteLine('{missing.replace(chr(39), chr(39) * 2)}'); exit 2 }}\r\n"
            "& $launcher @args\r\n"
            "exit $LASTEXITCODE\r\n"
        )
        return [("start-claude.bat", bat), ("start-claude.ps1", ps1)]
    sh = (
        "#!/bin/sh\n"
        f"# {LAUNCHER_SHIM_MARKER}\n"
        "# Runs the channel launcher of the release this seat's client root has installed; rewritten, never edited.\n"
        f"BRIDGE_CHANNEL_NAME={_sh_quote(channel_name)}; export BRIDGE_CHANNEL_NAME\n"
        + f"{EXTRA_ARGS_ENV}={_sh_quote(extra_args)}; export {EXTRA_ARGS_ENV}\n"
        + f"launcher={_sh_quote(target)}\n"
        f'[ -x "$launcher" ] || {{ echo {_sh_quote(missing)} >&2; exit 2; }}\n'
        'exec "$launcher" "$@"\n'
    )
    return [("start-claude.sh", sh)]


def is_launcher_shim(text: str) -> bool:
    """Does this file's text carry the marker LINE (a comment line holding exactly the marker)?"""
    for line in text.splitlines():
        stripped = line.strip()
        for lead in ("#", "rem", "REM"):
            if stripped.startswith(lead) and stripped[len(lead):].strip() == LAUNCHER_SHIM_MARKER:
                return True
    return False


def framework_shim_marker_line(name: str) -> str:
    """The framework's marker line for a shim file of this name: `REM …` in a .bat, `# …` otherwise."""
    return ("REM " if name.lower().endswith(".bat") else "# ") + FRAMEWORK_SHIM_MARKER


def _framework_scan_text(data: bytes) -> str:
    """`data` decoded only far enough to find the ASCII marker in it: UTF-16 by its BOM, else Latin-1,
    which maps every byte to one character, so ASCII lines of UTF-8 or any single-byte code page
    (cp1252, an OEM page) survive intact and a non-ASCII byte elsewhere never fails the read."""
    if data[:2] == b"\xff\xfe":
        return data[2:].decode("utf-16-le", errors="replace")
    if data[:2] == b"\xfe\xff":
        return data[2:].decode("utf-16-be", errors="replace")
    if data[:3] == b"\xef\xbb\xbf":
        data = data[3:]
    return data.decode("latin-1")


def is_framework_launcher_shim(name: str, data: bytes) -> bool:
    """Is this file (its name and raw bytes) the coord framework's launcher shim? Exact: the marker
    line, or it followed by a space and anything, as a whole line within the first
    FRAMEWORK_SHIM_MARKER_WITHIN_LINES lines. Encoding-tolerant (`_framework_scan_text`): a framework
    shim a Windows tool saved as UTF-16 or in a code page is still the framework's."""
    marker = framework_shim_marker_line(name)
    lines = _framework_scan_text(data).split("\n")[:FRAMEWORK_SHIM_MARKER_WITHIN_LINES]
    return any(line.rstrip("\r") == marker or line.startswith(marker + " ") for line in lines)


def stage_text(path: str, data: bytes, mode: int) -> str:
    """`data` written and synced to a new temporary file beside `path`, created with `mode` from the
    start; returns its path. The file is removed again on failure."""
    tmp = f"{path}.tmp-{os.getpid()}"
    if os.path.lexists(tmp):
        os.remove(tmp)
    fd = os.open(tmp, os.O_CREAT | os.O_EXCL | os.O_WRONLY | getattr(os, "O_BINARY", 0), mode)
    try:
        with os.fdopen(fd, "wb") as fh:
            fh.write(data)
            fh.flush()
            os.fsync(fh.fileno())
        os.chmod(tmp, mode)
    except BaseException:
        os.remove(tmp)
        raise
    return tmp


def _shim_bytes(name: str, body: str) -> bytes:
    """A shim file's bytes: UTF-8, and a `.ps1` with a byte-order mark, without which Windows
    PowerShell 5.1 reads the file in the ANSI code page. Never on the `.bat`: cmd would run the
    mark as part of its first line."""
    return (b"\xef\xbb\xbf" if name.lower().endswith(".ps1") else b"") + body.encode("utf-8")


def _shim_value(text: str, name: str):
    """The value one of our shims sets for env `name` (any platform's form), or None."""
    m = re.search(
        rf"^(?:{name}='([^'\n]*)'; export|set \"{name}=([^\"\r\n]*)\"|\$env:{name} = '([^'\r\n]*)')",
        text, re.MULTILINE,
    )
    return next((g for g in m.groups() if g is not None), None) if m else None


def shim_channel(text: str):
    """The channel a launcher shim's text sets, or None when it sets none this provisioner writes."""
    return _shim_value(text, "BRIDGE_CHANNEL_NAME")


# --------------------------------------------------------------------------- #
# What the writer does to a file already at a shim path (card#11822, DL-480): it writes over nothing
# it did not generate. Its own shim is rewritten only when it is exactly what this tool generates; the
# coord framework's launcher, and any other launcher, are left as they are. Settings belong in the
# environment the launcher reads, never in the shim.
# --------------------------------------------------------------------------- #
# What start-claude.ps1 puts in place of an unset TUNNEL_HOST and then refuses, compared as PowerShell's
# `-eq` compares (case-insensitively). bin/test_provision_board_tools.py reads it from that file.
TUNNEL_HOST_PLACEHOLDER = "<agent>@<bridge-host>"


def launch_environment(winreg=None) -> dict:
    """The environment a NEW Windows terminal starts the seat's launcher with: the persisted machine
    and user environment (HKLM, then HKCU over it), not this process's — a `set` in the terminal
    running this tool does not reach the next one. `winreg` is a test seam; off Windows, with none
    given (the Windows path exercised on another OS), this process's environment stands in."""
    if winreg is None and os.name != "nt":
        return dict(os.environ)
    if winreg is None:
        import winreg
    env = {}
    for hive, key in ((winreg.HKEY_LOCAL_MACHINE, r"SYSTEM\CurrentControlSet\Control\Session Manager\Environment"),
                      (winreg.HKEY_CURRENT_USER, "Environment")):
        try:
            with winreg.OpenKey(hive, key) as handle:
                i = 0
                while True:
                    try:
                        name, value, _kind = winreg.EnumValue(handle, i)
                    except OSError:
                        break
                    env[name] = value
                    i += 1
        except OSError:
            continue
    return env


def _settings_belong(os_name: str) -> str:
    """Where a seat's launcher settings belong, as the launcher the shim runs reads them."""
    if os_name == "nt":
        return ("the user environment (`setx NAME value`, then a new terminal — the launcher reads TUNNEL_HOST, SSH_KEY, "
                "REMOTE_PORT and LOCAL_PORT from it)")
    return ("the environment the launcher is started with (exported from your shell profile — or, for "
            "BRIDGE_CHANNEL_TRANSPORT, BRIDGE_CHANNEL_PORT and BRIDGE_CHANNEL_SOCKET, `.env` in ~/.claude/settings.local.json)")


def _launch_line(name: str, target: str) -> str:
    """The launch line a hand-written launcher of this file kind needs to run the client root's launcher."""
    lower = name.lower()
    if lower.endswith(".bat"):
        return f'call "{target}" %*'
    if lower.endswith(".ps1"):
        return "& '" + target.replace("'", "''") + "' @args"
    return f'exec {_sh_quote(target)} "$@"'


def _kept_launcher_message(home: str, foreign: list, present: list, root: str, os_name: str) -> str:
    """The refusal for launchers this tool did not write: what was left, and what an operator does.
    `present` is every shim path holding a file: on Windows the pair is one launcher, so moving the
    seat to the shim renames aside a shim of ours beside the operator's file too."""
    paths = " and ".join(os.path.join(home, n) for n in foreign)
    target = client_launcher_shim(root, os_name)
    aside = "; ".join(f"rename {os.path.join(home, n)} to {n}.mine" for n in present)
    keep = "; ".join(f"in {n}, `{_launch_line(n, target)}`" for n in foreign)
    return (
        f"{paths} {'is a launcher' if len(foreign) == 1 else 'are a launcher'} this tool did not write, LEFT IN PLACE "
        f"byte for byte; nothing was written: the shim is written only where no launcher is, or over a shim "
        f"this tool generated, so nothing a hand-written launcher sets is lost. The seat still starts through it. To "
        f"move this seat to the shim: put each setting it makes in {_settings_belong(os_name)}; pass its own `claude` "
        f"arguments with --claude-extra-args=<args>; make sure `claude` is on PATH (the launcher runs it from there); "
        f"{aside}; then re-run. Or keep it, and make its launch line run this seat's launcher, which updates with the "
        f"client — {keep} — and every later run reports it as kept."
    )


# The coord framework's launcher as written BEFORE its marker existed (card#11822): recognised by
# content, per file kind, from the framework's released templates/bridge/start-claude.* (coord
# 0.58.0–0.66.0, whose start-claude.* files are byte-identical across those releases).
#  - any kind: a non-comment line naming the plugin's own launcher, `templates/bridge/start-claude.<ext>`
#    (either slash) — a seat file that resolves the coord plugin and runs the launcher inside it;
#  - a COPY of the template itself (what `/coord:onboard-agent` § 7 installs): the header phrase
#    within the first lines AND the template's own launch line; the .ps1 also needs the framework's
#    default key name, since its header phrase is shared with this repo's old examples/start-claude.ps1.
# The template .bat is not keyed on its own: it is byte-identical to this repo's old
# examples/start-claude.bat and only runs the .ps1 beside it, so the .ps1 decides for the pair.
_FRAMEWORK_PLUGIN_LAUNCHER_RE = re.compile(r"templates[\\/]bridge[\\/]start-claude\.(?:ps1|sh|bat)\b", re.IGNORECASE)
FRAMEWORK_TEMPLATE_HEADER_WITHIN_LINES = 5
FRAMEWORK_TEMPLATE_KEYS = {
    ".sh": ("Linux launcher for coordination-bridge channel live-wake",
            ['--dangerously-load-development-channels "server:${CHANNEL}"']),
    ".ps1": ("start-claude.ps1 -- Windows reference launcher for agent-webhook-bridge live-wake",
             ['--dangerously-load-development-channels "server:$Channel"', ".ssh\\coord-channel-tunnel"]),
}


def _code_lines(name: str, text: str) -> list:
    """The lines of a launcher file that are not comments (`#`, `rem`/`::`, and a .ps1's `<# … #>`)."""
    lower, out, in_block = name.lower(), [], False
    for line in text.split("\n"):
        stripped = line.strip()
        if lower.endswith(".bat"):
            bare = stripped.lstrip("@").lower()
            if bare == "rem" or bare.startswith(("rem ", "rem\t", "::")):
                continue
        elif lower.endswith(".ps1"):
            if in_block or stripped.startswith("<#"):
                in_block = "#>" not in stripped
                continue
            if stripped.startswith("#"):
                continue
        elif stripped.startswith("#"):
            continue
        out.append(stripped)
    return out


def unmarked_framework_launcher(name: str, data: bytes):
    """How this file is known to be the coord framework's launcher although it carries no marker
    line, as a phrase for the report — or None when it is not. Encoding-tolerant like the marker."""
    text = _framework_scan_text(data)
    code = _code_lines(name, text)
    if any(_FRAMEWORK_PLUGIN_LAUNCHER_RE.search(line) for line in code):
        return "it runs the coord plugin's own launcher, `templates/bridge/start-claude.*`"
    keys = FRAMEWORK_TEMPLATE_KEYS.get(os.path.splitext(name.lower())[1])
    if keys:
        header, body = keys
        if (any(header in line for line in text.split("\n")[:FRAMEWORK_TEMPLATE_HEADER_WITHIN_LINES])
                and all(any(key in line for line in code) for key in body)):
            return "it is a copy of the coord plugin's `templates/bridge/" + name + "`"
    return None


def _generated_target(name: str, text: str):
    """The client-root launcher one of our shims names on its launch line, unquoted, or None."""
    lower = name.lower()
    if lower.endswith(".bat"):
        pattern, quote = r'^call "(.*)" %\*$', None
    elif lower.endswith(".ps1"):
        pattern, quote = r"^\$launcher = '(.*)'$", "''"
    else:
        pattern, quote = r"^launcher='(.*)'$", "'\\''"
    m = re.search(pattern, text.replace("\r\n", "\n"), re.MULTILINE)
    if m is None:
        return None
    return m.group(1) if quote is None else m.group(1).replace(quote, "'")


def _generated_forms(name: str, body: str, target) -> list:
    """`body`, and the form releases up to 0.118.0 wrote of it: a `.bat` whose message does not quote its path."""
    return [body, body.replace(f'(echo "{target}" is', f"(echo {target} is")] if name.lower().endswith(".bat") else [body]


def _first_difference(have: list, want: list):
    """The index of the first line in which the two differ, or None when they are the same."""
    differs = next((i for i, (a, b) in enumerate(zip(have, want)) if a != b), None)
    if differs is None and len(have) != len(want):
        return min(len(have), len(want))
    return differs


def _read_own_shim(home: str, name: str, text: str, channel_name: str, root: str, os_name: str) -> str:
    """The extra `claude` arguments one of our shims was generated with. The read is closed: the file
    must be EXACTLY what `launcher_shims` generates, or a release generated, for this channel, the extra arguments its
    BRIDGE_CLAUDE_EXTRA_ARGS line holds and the client root its launch line names — every line a
    template line or a setting line in the generated form, each once. Anything else is
    LauncherShimRefused('launcher_kept') naming the first line that differs, by number (a line can
    hold a secret, so it is never quoted)."""
    extra = _shim_value(text, EXTRA_ARGS_ENV) or ""
    try:
        extra = parse_claude_extra_args(extra)
    except ValueError:
        extra = ""
    target = _generated_target(name, text)
    if target is not None:
        import ntpath
        import posixpath

        paths = ntpath if os_name == "nt" else posixpath
        root = paths.dirname(paths.dirname(target))
    body = dict(launcher_shims(channel_name, root, os_name, extra))[name]
    have = text.splitlines(keepends=True)
    found = [_first_difference(have, form.splitlines(keepends=True)) for form in _generated_forms(name, body, target)]
    if None in found:
        return extra
    differs = max(found)
    path = os.path.join(home, name)
    raise LauncherShimRefused(
        "launcher_kept",
        f"{path} is this channel's launcher shim, but line {differs + 1} is not the line this tool generates there "
        f"(edited by hand, or a setting added or repeated). It was LEFT IN PLACE, byte for byte, and nothing was "
        f"written. The shim is generated, never edited: put the setting in {_settings_belong(os_name)}, pass claude "
        f"arguments with --claude-extra-args=<args>, then delete {path} and re-run.",
    )


def _read_shim_paths(names: list, home: str) -> tuple:
    """`(raw, current)`: the bytes and the text of what is at each shim path that holds something;
    None where a file is not readable, or is not UTF-8 text."""
    raw, current = {}, {}
    for name in names:
        path = os.path.join(home, name)
        if not os.path.lexists(path):
            continue
        if os.path.isdir(path) and not os.path.islink(path):
            raise LauncherShimRefused("conflict", f"{path} is a directory, so the launcher shim cannot be written there — move it, then re-run")
        try:
            with open(path, "rb") as fh:
                raw[name] = fh.read()
        except OSError:
            raw[name] = None  # a dangling link: not ours
        try:
            text = None if raw[name] is None else raw[name].decode("utf-8")
        except UnicodeDecodeError:
            text = None  # not UTF-8 text: not ours (unless it is the framework's, below)
        if text is not None and name.lower().endswith(".ps1"):
            text = text.removeprefix("\ufeff")
        current[name] = text
    return raw, current


def _framework_report(home: str, raw: dict, current: dict) -> list:
    """One line per file that is the coord framework's launcher, marked or recognised by content;
    empty when none is."""
    held = {n: b for n, b in raw.items() if b is not None}
    marked = [n for n, b in held.items() if is_framework_launcher_shim(n, b)]
    if marked:
        return [
            f"launcher shim: {os.path.join(home, n)} is the coord framework's launcher shim "
            f"(`{framework_shim_marker_line(n)}`) — the seat's launcher is the framework's; left in place, nothing written."
            for n in marked
        ]
    unmarked = {n: unmarked_framework_launcher(n, b) for n, b in held.items() if not is_launcher_shim(current[n] or "")}
    return [
        f"launcher shim: {os.path.join(home, n)} is the coord framework's launcher, written before its marker line existed "
        f"({how}) — the seat's launcher is the framework's; left in place, nothing written. It is the framework's to "
        f"update: it does not run this seat's client root launcher, so launcher fixes in a bridge release do not reach it."
        for n, how in unmarked.items() if how
    ]


def _own_shims(channel_name: str, root: str, home: str, os_name: str, names: list, current: dict) -> dict:
    """The files of `current` that are this channel's shims. Another channel's shim, or a launcher
    this tool did not write, is refused."""
    ours = {n: t for n, t in current.items() if t is not None and is_launcher_shim(t)}
    retarget = "-Channel" if os_name == "nt" else "--channel"
    for name, text in ours.items():
        path = os.path.join(home, name)
        other = shim_channel(text)
        if other is not None and other != channel_name:
            raise LauncherShimRefused(
                "conflict",
                f"{path} is the launcher shim for channel {other}, not {channel_name} — one home holds one; "
                f"remove it (or start channel {channel_name} with `{path} {retarget} {channel_name}`) and re-run",
            )
    present = [n for n in names if n in current]
    foreign = [n for n in present if n not in ours]
    if foreign:
        raise LauncherShimRefused("launcher_kept", _kept_launcher_message(home, foreign, present, root, os_name))
    return ours


def _settled_extra_args(home: str, kept_args: dict, extra_args) -> str:
    """The extra `claude` arguments to write: `extra_args` when given, which replaces those of every
    file, else the ones the seat's shims agree on."""
    if extra_args is not None:
        return extra_args
    if len(set(kept_args.values())) > 1:
        raise LauncherShimRefused(
            "launcher_kept",
            f"{' and '.join(os.path.join(home, n) for n in kept_args)} are this channel's launcher shim, but they set "
            f"different claude arguments, so what the seat runs depends on which one starts it. They were LEFT IN PLACE, "
            f"byte for byte, and nothing was written. Re-run with --claude-extra-args=<args> naming the arguments the "
            f"seat should run with: that value replaces both.",
        )
    return next(iter(kept_args.values()), "")


def _require_tunnel_host(environment: dict) -> None:
    persisted = {k.upper(): v for k, v in environment.items()}
    host = persisted.get("TUNNEL_HOST", "")
    if not host or host.lower() == TUNNEL_HOST_PLACEHOLDER.lower():
        raise LauncherShimRefused(
            "needs_setting",
            f"the launcher the shim runs exits at once without TUNNEL_HOST, and the user and machine environment a new "
            f"terminal starts with does not set it (or sets the placeholder `{TUNNEL_HOST_PLACEHOLDER}`) — a `set` in "
            f"this terminal does not count. Nothing was written. Run `setx TUNNEL_HOST <agent>@<bridge-host>` with this "
            f"seat's values, open a new terminal, and re-run.",
        )


def _remove_staged(staged: list) -> None:
    for _name, _path, tmp in staged:
        if os.path.lexists(tmp):
            os.remove(tmp)


def _stage_shims(shims: list, home: str, raw: dict, mode: int, stage) -> tuple:
    """`(staged, report)`: every shim file that differs from what is on disk, as `(name, path, temporary
    file)`, and a line for each that does not. All are staged before any is swapped in: whatever fails,
    each shim path holds either its old file or the new shim."""
    staged, report = [], []
    try:
        for name, body in shims:
            path = os.path.join(home, name)
            data = _shim_bytes(name, body)
            if raw.get(name) == data:
                report.append(f"launcher shim: {path} is up to date.")
                continue
            staged.append((name, path, stage(path, data, mode)))
    except BaseException:
        _remove_staged(staged)
        raise
    return staged, report


def _swap_in(staged: list, again: str) -> None:
    """Rename each staged file over its shim path. `again` is how the operator re-runs after a fault
    that left the pair mixed."""
    swapped = 0
    try:
        for _name, path, tmp in staged:
            os.replace(tmp, path)
            swapped += 1
    except BaseException as e:
        # A rename is atomic: each path not yet swapped still holds its old file, so its temporary
        # file is removed.
        _remove_staged(staged[swapped:])
        if not swapped or not isinstance(e, OSError):
            raise
        done = "; ".join(f"{path} holds the new shim" for _name, path, _tmp in staged[:swapped])
        left = ", ".join(path for _name, path, _tmp in staged[swapped:])
        raise LauncherShimRefused(
            "io_error",
            f"{done}; replacing {left} failed ({e}), so it is as it was before this run. The launcher pair is MIXED "
            f"until a re-run succeeds: fix the cause, then re-run {again}.",
            partly=True,
        ) from e


def install_launcher_shims(channel_name: str, root: str, home: str, os_name=os.name, extra_args=None, *,
                           stage=stage_text, launch_environment=launch_environment) -> tuple:
    """Write the seat's launcher shim into `home`; idempotent. Returns `(status, lines)`: status
    `written`, `up_to_date` or `framework_shim`, and one line per thing that happened.

    It writes over nothing it did not generate (card#11822, DL-480). By what is at the shim paths:
     - nothing: the shim is written. On Windows a file is written where none is (both, or the missing
       half of a pair of ours) only when the persisted user or machine environment sets TUNNEL_HOST
       to something other than empty or the launcher's placeholder — the launcher the shim runs
       exits without it — else LauncherShimRefused('needs_setting').
     - this tool's shim, exactly as generated (`_read_own_shim`): rewritten for the current client
       root, keeping its extra arguments. Any other line, a repeated setting, or — with no explicit
       `extra_args` — a Windows pair whose extra arguments disagree: LauncherShimRefused('launcher_kept'),
       nothing written.
     - the coord framework's launcher in EITHER file — by its marker (`is_framework_launcher_shim`)
       or, written before the marker existed, by content (`unmarked_framework_launcher`): nothing
       written, not even the other file of a Windows pair; status `framework_shim`.
     - any other launcher, in either file: LauncherShimRefused('launcher_kept'), nothing written.
    LauncherShimRefused('conflict') when a shim path is a directory or holds the shim of ANOTHER
    channel: one home has one `start-claude`, and a seat running two channels as one OS user must not
    have the first silently retargeted.

    `extra_args` None keeps the shim's own value; a string replaces it ('' clears it). Every shim file
    is written to a temporary file before any is swapped in, so a fault leaves each shim path holding
    its old file or the new shim.

    The caller has already established that the client root's launcher shim exists.
    `stage` and `launch_environment` are the writer's two reaches outside `home`'s shim paths.
    """
    names = [name for name, _ in launcher_shims(channel_name, root, os_name)]
    raw, current = _read_shim_paths(names, home)
    framework = _framework_report(home, raw, current)
    if framework:
        return "framework_shim", framework
    ours = _own_shims(channel_name, root, home, os_name, names, current)
    kept_args = {n: _read_own_shim(home, n, t, channel_name, root, os_name) for n, t in ours.items()}
    settled = _settled_extra_args(home, kept_args, extra_args)
    # A Windows file written where none is runs a launcher that exits without TUNNEL_HOST; a rewrite of a
    # shim of ours changes nothing the launcher reads.
    if os_name == "nt" and any(n not in current for n in names):
        _require_tunnel_host(launch_environment())
    mode = 0o644 if os_name == "nt" else 0o755
    staged, report = _stage_shims(launcher_shims(channel_name, root, os_name, settled), home, raw, mode, stage)
    # A re-run without this run's explicit value would find the pair disagreeing and keep it.
    _swap_in(staged, "(no --claude-extra-args needed)" if extra_args is None
             else f'with the same --claude-extra-args="{settled}"')
    for name, path, _tmp in staged:
        if name in ours:
            report.append(f"launcher shim: {path} rewritten.")
            continue
        report.append(f"launcher shim: wrote {path} — it runs {client_launcher_shim(root, os_name)} as channel {channel_name}"
                      + (f", with {EXTRA_ARGS_ENV}='{settled}'." if settled else "."))
    return ("written" if staged else "up_to_date"), report


# --------------------------------------------------------------------------- #
# `bridge-board-call` by name (DL-481). A session started through the client root's launcher has
# `<root>/bin` on PATH: the launcher appends it, and no file outside the root is written for it. For
# what the seat's OS user runs outside such a session, a POSIX onboarding run links
# `~/.local/bin/bridge-board-call` to the root's shim, which the client updater rewrites in place at
# every install. It writes only where nothing is, or over a dangling link of its own; anything else
# at that name is left and reported. Windows gets no file outside the root and no persisted PATH edit.
# --------------------------------------------------------------------------- #
BOARD_CALL_PROGRAM = "bridge-board-call"
BOARD_CALL_LINK_DIR = (".local", "bin")


def _board_call_link_is_ours(target: str, root: str) -> bool:
    """Exactly the form this tool writes: `<client base>/<channel>/bin/bridge-board-call`, absolute,
    for any channel's root beside `root`."""
    channel = os.path.basename(os.path.dirname(os.path.dirname(target)))
    return bool(CHANNEL_RE.fullmatch(channel)) and target == os.path.join(
        os.path.dirname(root), channel, "bin", BOARD_CALL_PROGRAM)


def _dir_on_path(directory: str, path_env: str) -> bool:
    want = os.path.realpath(directory)
    return any(os.path.isabs(e) and os.path.realpath(e) == want for e in path_env.split(os.pathsep))


def link_board_call(root: str, home: str, path_env: str, os_name=os.name) -> tuple:
    """Make `bridge-board-call` resolvable by name for this OS user outside a launched session.
    Returns `(status, lines)`; a file-system fault is the status `io_error`, never raised."""
    if os_name == "nt":
        import ntpath

        program = ntpath.join(root, "bin", BOARD_CALL_PROGRAM + ".cmd")
        if not os.path.isfile(program):
            return "no_program", [f"bridge-board-call: not on PATH — {program} does not exist (the client installed "
                                  f"at {root} predates it, or no client is installed there)."]
        return "launcher_path", [
            f"bridge-board-call: on PATH in every session started through {ntpath.join(root, 'bin', 'start-claude.cmd')} "
            f"(the launcher adds {ntpath.join(root, 'bin')} to that session's PATH); no PATH outside a session is "
            f"changed on Windows — elsewhere run {program} by its full path."]
    program = os.path.join(root, "bin", BOARD_CALL_PROGRAM)
    if not os.path.isfile(program):
        return "no_program", [f"bridge-board-call: not linked — {program} does not exist (the client installed at "
                              f"{root} predates it, or no client is installed there)."]
    link_dir = os.path.join(home, *BOARD_CALL_LINK_DIR)
    link = os.path.join(link_dir, BOARD_CALL_PROGRAM)
    in_session = f"a session started through {root}/bin/start-claude has {root}/bin on PATH"
    if not os.path.isdir(link_dir) or not _dir_on_path(link_dir, path_env):
        why = "does not exist" if not os.path.isdir(link_dir) else "is not on this shell's PATH"
        status, line = "not_on_path", (
            f"bridge-board-call: not linked — {link_dir} {why}; {in_session}. To call it by name from anywhere "
            f"else, link it into a directory on your PATH: ln -s {shlex.quote(program)} "
            f"<a directory on your PATH>/{BOARD_CALL_PROGRAM}")
    else:
        try:
            status, line = _place_board_call_link(program, root, link)
        except OSError as e:
            status, line = "io_error", (f"bridge-board-call: not linked — {e}; {link} is as it was, and a re-run is "
                                        f"safe once that is fixed")
        if status in ("kept", "io_error"):
            line = f"{line}; {in_session}."
    found = shutil.which(BOARD_CALL_PROGRAM, path=path_env)
    return status, [line, f"bridge-board-call resolves by name in this shell: {found}" if found
                    else "bridge-board-call does not resolve by name in this shell"]


def _place_board_call_link(program: str, root: str, link: str) -> tuple:
    if not os.path.islink(link):
        if os.path.lexists(link):
            return "kept", f"bridge-board-call: not linked — {link} is already there and this tool did not write it, so it is left as it is"
        # Atomic, and refuses (FileExistsError) rather than replaces anything created since the check.
        os.symlink(program, link)
        return "linked", f"bridge-board-call: linked {link} -> {program}"
    target = os.readlink(link)
    if not _board_call_link_is_ours(target, root):
        return "kept", f"bridge-board-call: not linked — {link} is already there and this tool did not write it, so it is left as it is"
    if os.path.exists(link):
        if target == program:
            return "already_linked", f"bridge-board-call: {link} already links to {program}"
        channel = os.path.basename(os.path.dirname(os.path.dirname(target)))
        return "already_linked", (f"bridge-board-call: {link} links to channel {channel}'s client root ({target}) and "
                                  f"runs, so it is left as it is; the program is the same for every channel")
    # A link of ours whose root is gone: staged beside it, then swapped in with one rename.
    tmp = f"{link}.tmp-{os.getpid()}"
    if os.path.lexists(tmp):
        os.remove(tmp)
    os.symlink(program, tmp)
    try:
        os.replace(tmp, link)
    except BaseException:
        os.remove(tmp)
        raise
    return "linked", f"bridge-board-call: linked {link} -> {program} (it linked to a client root that is gone)"
