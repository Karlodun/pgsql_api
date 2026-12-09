#!/usr/bin/env python3
"""Exercise connection failure responses via PHP's built-in HTTP server."""
import json
import os
import pathlib
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

root = pathlib.Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix="pgsql-connect-test-") as temp:
    temp = pathlib.Path(temp)
    shutil.copy(root / "pgsql.php", temp / "pgsql.php")
    (temp / "pgsql_config.php").write_text("""<?php
$pgsql_profiles = [
    'missing' => ['host' => '/tmp/pgsql-test-missing-socket', 'port' => 55439],
    'hidden' => ['host' => '/tmp', 'port' => 'PROFILE_SECRET', 'password' => 'PROFILE_SECRET'],
    'client_secret' => ['host' => '/tmp', 'port' => 'CLIENT_SECRET'],
];
""")
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(temp)],
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        for _ in range(100):
            try:
                with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                    break
            except OSError:
                time.sleep(0.05)
        else:
            raise RuntimeError("PHP server did not start")

        def request(profile, password="synthetic_password"):
            body = json.dumps({"action": "connect", "profile_id": profile,
                               "credentials": {"user": "test_user", "password": password}}).encode()
            req = urllib.request.Request(f"http://127.0.0.1:{port}/pgsql.php", data=body,
                                         headers={"Content-Type": "application/json"})
            try:
                response = urllib.request.urlopen(req, timeout=5)
            except urllib.error.HTTPError as error:
                response = error
            with response:
                return response.status, json.load(response)

        status, result = request("missing")
        assert status == 502 and result["error"] == "Could not connect to database", (status, result)
        assert "details" in result and "pgsql-test-missing-socket" in result["details"], result
        assert "synthetic_password" not in json.dumps(result), result
        for profile, password, secret in [("hidden", "CLIENT_OVERRIDE", "PROFILE_SECRET"),
                                          ("client_secret", "CLIENT_SECRET", "CLIENT_SECRET")]:
            status, result = request(profile, password)
            assert status == 502 and result["error"] == "Could not connect to database", (status, result)
            assert secret not in json.dumps(result), result
            assert "details" not in result, result
        print("connection error HTTP tests passed")
    finally:
        server.terminate()
        server.wait(timeout=5)
