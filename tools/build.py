#!/usr/bin/env python3
"""Writes actions.json from src/*.php.

Plugin actions run without a shell, so the PHP code goes into the action as
`php -r <code> -- <params>`. Edit the files in src/, then run:

    python3 tools/build.py          # write actions.json
    python3 tools/build.py --lint   # also run php -l on every action (needs php)
"""
import json
import pathlib
import re
import shutil
import subprocess
import sys
import tempfile

ROOT = pathlib.Path(__file__).resolve().parent.parent
SRC = ROOT / "src"

PATTERNS = {
    "domain": r"[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?",
    "api_key": r"[A-Za-z0-9_-]{10,128}",
    "monitor_id": r"[0-9]{1,15}",
    "scheme": r"(https|http)",
    # this page's own address, UptimeRobot sends the user back to it after the sign-in
    "redirect_uri": r"(https|http)://[A-Za-z0-9.-]{1,253}(:[0-9]{1,5})?/plugins/uptimerobot",
    "code": r"[A-Za-z0-9._~+/=-]{8,512}",
    "state": r"[A-Za-z0-9_-]{16,64}",
}


def code(name):
    return (SRC / "common.php").read_text(encoding="utf-8") + "\n" + (SRC / f"{name}.php").read_text(encoding="utf-8")


def php(name, params=(), timeout=30):
    return {
        "service": "{php}",
        "command": ["php", "-r", code(name), "--"] + ["{%s}" % p for p in params],
        "params": {p: PATTERNS[p] for p in params},
        "timeout": timeout,
    }


actions = {
    # the vhost folder of whichever web server the account runs: nginx/openresty, apache/litespeed or openlitespeed
    "domains": {
        "service": "{webserver}",
        "command": ["ls", "-1", "/etc/nginx/conf.d", "/etc/httpd/conf.d", "/usr/local/lsws/conf/vhosts"],
        "params": {},
        "timeout": 10,
    },
    "status": php("status"),
    "oauth_start": php("oauth_start", ["redirect_uri"]),
    "oauth_finish": php("oauth_finish", ["code", "state"], timeout=60),
    "connect": php("connect", ["api_key"]),
    "disconnect": php("disconnect"),
    "list": php("list", timeout=60),
    "enable": php("enable", ["domain", "scheme"], timeout=90),  # may wait out a rate limit
    "disable": php("disable", ["monitor_id"]),
    "forget": php("forget", ["monitor_id"]),
    "reset": php("reset", ["monitor_id"], timeout=90),
    "takeover": php("takeover", ["domain", "monitor_id"], timeout=60),
}

# the panel skips the whole plugin when a placeholder has no param
placeholder = re.compile(r"\{([a-z0-9_]+)\}")
for name, a in actions.items():
    # the PHP code is an argument too, so a {word} in it gets filled like any placeholder
    for arg in a["command"]:
        for m in placeholder.findall(arg):
            if m != "username" and m not in a["params"]:
                raise SystemExit(f"{name}: {{{m}}} in the command has no param, the panel would skip the plugin")
    for p in a["params"]:
        if "{%s}" % p not in a["command"]:
            raise SystemExit(f"{name}: param {p} is declared but not used")

if "--lint" in sys.argv:
    php_bin = shutil.which("php")
    if not php_bin:
        raise SystemExit("--lint needs php on the PATH")
    for name in sorted(p.stem for p in SRC.glob("*.php") if p.stem != "common"):
        with tempfile.NamedTemporaryFile("w", suffix=".php", delete=False, encoding="utf-8") as f:
            f.write("<?php\n" + code(name))
        r = subprocess.run([php_bin, "-l", f.name], capture_output=True, text=True)
        pathlib.Path(f.name).unlink()
        if r.returncode != 0:
            raise SystemExit(f"{name}.php: {r.stdout.strip()} {r.stderr.strip()}")
    print("php -l: all actions parse")

(ROOT / "actions.json").write_text(json.dumps(actions, indent=2) + "\n", encoding="utf-8", newline="\n")
print("wrote actions.json with", len(actions), "actions")
