#!/usr/bin/env python3
"""End-to-end tests for the Academy account pages. Local only; never upload.

    python3 tests/academy/run.py [path-to-php]

Starts two PHP built-in servers: tests/academy/mock_supabase.php (a stand-in
for Supabase) and the site itself, with a test settings file pointing at the
mock. Then it signs up, verifies, signs in, edits a profile, renews a session,
resets a password and signs out, checking the guards on the way. Python 3.9+,
standard library only.
"""

import http.cookiejar
import json
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
PHP = sys.argv[1] if len(sys.argv) > 1 else (shutil.which("php") or "php")
PHP_INI = os.environ.get("PHP_INI")  # optional: a php.ini enabling curl, openssl, mbstring
SITE, MOCK = 8770, 8771
ORIGIN = "http://127.0.0.1:%d" % SITE
TMP = tempfile.mkdtemp(prefix="ostento-academy-tests-")
CONFIG = os.path.join(TMP, "config.php")
STATE = os.path.join(TMP, "mock-state.json")
SECRET = "sb_secret_test"

failures = []
bodies = []


def check(name, condition, detail=""):
    print(("  ok   " if condition else "  FAIL ") + name + ("" if condition else "  -> " + str(detail)))
    if not condition:
        failures.append(name)


def write_config(enabled=True, secret=SECRET):
    with open(CONFIG, "w", encoding="utf-8") as f:
        f.write("<?php return %s;" % json.dumps({
            "SITE_URL": ORIGIN,
            "SUPABASE_URL": "http://127.0.0.1:%d" % MOCK,
            "SUPABASE_PUBLISHABLE_KEY": "sb_publishable_test",
            "SUPABASE_SECRET_KEY": secret,
            "ACCOUNTS_ENABLED": "true" if enabled else "false",
        }).replace("{", "[").replace("}", "]").replace('":', '" =>'))


def mock_state():
    with open(STATE, encoding="utf-8") as f:
        return json.load(f)


def start(port, args, env):
    cmd = [PHP] + (["-c", PHP_INI] if PHP_INI else []) + ["-S", "127.0.0.1:%d" % port] + args
    log = open(os.path.join(TMP, "server-%d.log" % port), "ab")
    proc = subprocess.Popen(cmd, cwd=ROOT, env=env, stdout=log, stderr=log)
    for _ in range(50):
        try:
            socket.create_connection(("127.0.0.1", port), timeout=0.2).close()
            return proc
        except OSError:
            time.sleep(0.1)
    raise SystemExit("PHP server on port %d did not start" % port)


class Browser:
    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar),
                                                  NoRedirect())

    def request(self, method, path, body=None, origin=ORIGIN):
        headers = {"Content-Type": "application/json"}
        if origin:
            headers["Origin"] = origin
        data = json.dumps(body).encode() if body is not None else None
        req = urllib.request.Request(ORIGIN + path, data=data, method=method, headers=headers)
        try:
            res = self.opener.open(req, timeout=20)
            status, text, hdrs = res.status, res.read().decode(), res.headers
        except urllib.error.HTTPError as e:
            status, text, hdrs = e.code, e.read().decode(), e.headers
        bodies.append(text)
        return status, text, hdrs

    def api(self, action, **fields):
        fields["action"] = action
        status, text, _ = self.request("POST", "/academy/api/auth.php", fields)
        try:
            return status, json.loads(text)
        except ValueError:
            return status, {"raw": text}

    def cookie(self, name):
        return next((c for c in self.jar if c.name == name), None)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def main():
    env = dict(os.environ, OSTENTO_ACADEMY_CONFIG=CONFIG, MOCK_STATE=STATE)
    write_config()
    mock = start(MOCK, ["tests/academy/mock_supabase.php"], env)
    site = start(SITE, [], env)
    try:
        run()
    finally:
        site.terminate()
        mock.terminate()
    secret_leaked = any(SECRET in b for b in bodies)
    check("the secret key never appears in a response", not secret_leaked)
    print("\n%d failure(s)" % len(failures) if failures else "\nAll checks passed")
    if not failures:
        shutil.rmtree(TMP, ignore_errors=True)
    else:
        print("Server logs kept in " + TMP)
    sys.exit(1 if failures else 0)


def run():
    email, password = "learner@example.com", "a long test passphrase"
    b = Browser()

    print("Guards")
    status, _, _ = b.request("GET", "/academy/api/auth.php")
    check("GET is refused", status == 405, status)
    status, _, _ = b.request("POST", "/academy/api/auth.php", {"action": "login"}, origin="https://evil.example")
    check("another site's form is refused", status == 403, status)
    status, _, _ = b.request("POST", "/academy/api/auth.php", {"action": "login"}, origin=None)
    check("a request without an Origin is refused", status == 403, status)
    write_config(enabled=False)
    status, data = b.api("login", email=email, password=password)
    check("closed accounts answer 503", status == 503 and "opens soon" in data.get("error", ""), data)
    write_config(secret="")
    status, data = b.api("login", email=email, password=password)
    check("no secret key answers 503", status == 503, data)
    write_config()
    status, text, _ = b.request("GET", "/academy/account.php")
    check("account page renders the sign-in form", status == 200 and "data-auth-form" in text, status)

    print("Sign up and verify")
    status, data = b.api("signup", email=email, password="short", full_name="Test Learner", phone="+260 970 000000")
    check("a short password is rejected", status == 400 and "12 characters" in data.get("error", ""), data)
    status, data = b.api("signup", email=email, password=password, full_name="T", phone="+260 970 000000")
    check("a one-letter name is rejected", status == 400 and "full name" in data.get("error", ""), data)
    status, data = b.api("signup", email=email, password=password, full_name="Test Learner", phone="+260 970 000000")
    check("sign up moves to the verify step", status == 200 and data.get("mode") == "verify", data)
    signup = [e for e in mock_state()["log"] if e["path"] == "/auth/v1/signup"][-1]
    check("verification email points back to account.php",
          signup["query"].get("redirect_to") == ORIGIN + "/academy/account.php", signup["query"])
    status, data = b.api("login", email=email, password=password)
    check("an unverified account cannot sign in", status == 400, data)
    status, data = b.api("verify", email=email, code="000000")
    check("a wrong code is rejected", status == 400, data)
    status, data = b.api("verify", email=email, code="123456", next="https://evil.example/")
    check("verify signs in and ignores an outside next", data.get("redirect") == "/academy/account.php", data)
    access = b.cookie("oa_access")
    check("session cookie is HttpOnly and scoped to /academy/",
          access is not None and access.path == "/academy/" and access.has_nonstandard_attr("HttpOnly"),
          access and (access.path, access._rest))

    print("Signed in")
    status, text, hdrs = b.request("GET", "/academy/account.php")
    check("account page greets the student", "Hello, Test." in text and "OA-1000" in text, text[:200])
    check("account page is never cached", "no-store" in (hdrs.get("Cache-Control") or ""), hdrs.get("Cache-Control"))
    status, text, _ = b.request("POST", "/academy/api/student.php", {"full_name": "Test Learner Two", "phone": "abc"})
    check("an invalid phone number is rejected", status == 400, text)
    status, text, _ = b.request("POST", "/academy/api/student.php", {"full_name": "Test Learner Two", "phone": "+260 970 111111"})
    check("profile saves", status == 200, text)
    check("profile change reached the database", mock_state()["profiles"] and
          list(mock_state()["profiles"].values())[0]["full_name"] == "Test Learner Two")
    status, data = b.api("logout")
    check("sign out clears the session", status == 200 and b.cookie("oa_access") is None, data)
    status, text, _ = b.request("POST", "/academy/api/student.php", {"full_name": "X Y", "phone": "+260 970 111111"})
    check("profile cannot be saved when signed out", status == 401, status)

    print("Sign in, next and session renewal")
    status, data = b.api("login", email=email, password="wrong password here")
    check("a wrong password is rejected", status == 400 and "incorrect" in data.get("error", ""), data)
    status, data = b.api("login", email=email, password=password, next="/academy/learn.php?course=graphic-design")
    check("sign in returns to an allowed page", data.get("redirect") == "/academy/learn.php?course=graphic-design", data)
    first = b.cookie("oa_access").value
    status, data = b.api("logout")
    # Tokens issued from here expire inside the 60-second renewal window.
    set_mock("token_seconds", 30)
    status, data = b.api("login", email=email, password=password)
    short = b.cookie("oa_access").value
    b.request("GET", "/academy/account.php")
    renewed = b.cookie("oa_access").value
    refreshes = [e for e in mock_state()["log"] if (e["query"] or {}).get("grant_type") == "refresh_token"]
    check("a nearly expired session is renewed on the next page", renewed != short and refreshes, (short == renewed, len(refreshes)))
    check("the first session's token differs from the renewed one", first != renewed)

    print("Password reset")
    status, data = b.api("recover", email=email)
    check("recovery moves to the code step", data.get("mode") == "recovery-verify", data)
    status, data = b.api("verify", email=email, code="123456", recovery=True)
    check("a recovery code moves to the new password step", data.get("mode") == "reset", data)
    status, data = b.api("reset", password="short")
    check("a short new password is rejected", status == 400, data)
    new_password = "another long test passphrase"
    status, data = b.api("reset", password=new_password)
    check("password changes and asks to sign in again", data.get("mode") == "login" and b.cookie("oa_access") is None, data)
    status, data = b.api("login", email=email, password=password)
    check("the old password no longer works", status == 400, data)
    status, data = b.api("login", email=email, password=new_password)
    check("the new password works", status == 200 and "redirect" in data, data)

    print("Email links")
    status, data = b.api("accept", access_token="not-a-token", refresh_token="nope")
    check("a forged email link is rejected", status == 400 and b.cookie("oa_access") is None, data)

    print("Throttling")
    c = Browser()
    statuses = [c.api("login", email="target@example.com", password="guess number %d" % i)[0] for i in range(11)]
    check("the 11th sign-in attempt on one email is throttled", statuses[-1] == 429 and 429 not in statuses[:10], statuses)
    rate = [e for e in mock_state()["log"] if e["path"] == "/rest/v1/rpc/consume_rate_limit"]
    check("the throttle is called with the secret key", rate and all(e["apikey"] == SECRET for e in rate))
    check("the throttle stores digests, not emails",
          not any("target@example.com" in k for k in mock_state()["limits"]), list(mock_state()["limits"])[:2])


def set_mock(key, value):
    state = mock_state()
    state[key] = value
    with open(STATE, "w", encoding="utf-8") as f:
        json.dump(state, f)


if __name__ == "__main__":
    main()
