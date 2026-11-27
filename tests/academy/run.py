#!/usr/bin/env python3
"""End-to-end tests for the Academy PHP pages. Local only; never upload.

    python3 tests/academy/run.py [path-to-php]

Starts two PHP built-in servers: tests/academy/mock_supabase.php (a stand-in
for Supabase) and the site itself, with a test settings file pointing at the
mock, routed by tests/academy/router.php as the root .htaccess routes them.
It checks the account pages (sign up, verify, sign in, profile, renewal,
password reset, throttling), the public course pages built from the database,
and the admin console (access, form tokens, courses, covers, lessons, samples,
reviews). Python 3.9+, standard library only.
"""

import http.cookiejar
import glob
import json
import re
import struct
import uuid
import zlib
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


def write_config(enabled=True, secret=SECRET, sign_in=False, extra=None):
    with open(CONFIG, "w", encoding="utf-8") as f:
        f.write("<?php return %s;" % json.dumps(dict({
            "SITE_URL": ORIGIN,
            "SUPABASE_URL": "http://127.0.0.1:%d" % MOCK,
            "SUPABASE_PUBLISHABLE_KEY": "sb_publishable_test",
            "SUPABASE_SECRET_KEY": secret,
            "ACCOUNTS_ENABLED": "true" if enabled else "false",
            "SIGN_IN_ENABLED": "true" if sign_in else "false",
            "CACHE_DIR": os.path.join(TMP, "cache").replace("\\", "/"),
        }, **(extra or {}))).replace("{", "[").replace("}", "]").replace('":', '" =>'))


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

    def get(self, path):
        return self.request("GET", path, origin=None)

    def form(self, path, fields, files=None, origin=ORIGIN):
        """A browser form submission: multipart, like the admin forms."""
        boundary = "----ostento" + uuid.uuid4().hex
        parts = []
        for name, value in fields.items():
            parts.append('--%s\r\nContent-Disposition: form-data; name="%s"\r\n\r\n%s\r\n' % (boundary, name, value))
        body = "".join(parts).encode()
        for name, (filename, content, ctype) in (files or {}).items():
            body += ('--%s\r\nContent-Disposition: form-data; name="%s"; filename="%s"\r\nContent-Type: %s\r\n\r\n'
                     % (boundary, name, filename, ctype)).encode() + content + b"\r\n"
        body += ("--%s--\r\n" % boundary).encode()
        headers = {"Content-Type": "multipart/form-data; boundary=" + boundary}
        if origin:
            headers["Origin"] = origin
        req = urllib.request.Request(ORIGIN + path, data=body, method="POST", headers=headers)
        try:
            res = self.opener.open(req, timeout=20)
            status, text, hdrs = res.status, res.read().decode(), res.headers
        except urllib.error.HTTPError as e:
            status, text, hdrs = e.code, e.read().decode(), e.headers
        bodies.append(text)
        return status, text, hdrs

    def cookie(self, name):
        return next((c for c in self.jar if c.name == name), None)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def main():
    env = dict(os.environ, OSTENTO_ACADEMY_CONFIG=CONFIG, MOCK_STATE=STATE)
    write_config()
    mock = start(MOCK, ["tests/academy/mock_supabase.php"], env)
    site = start(SITE, ["tests/academy/router.php"], env)
    try:
        run()
        run_public()
        run_admin()
        run_learning()
        run_video()
        run_payments()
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
    check("verify signs in and ignores an outside next", data.get("redirect") == "/academy/dashboard.php", data)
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

    print("Sign in only (registration closed)")
    write_config(enabled=False, sign_in=True)
    d = Browser()
    status, data = d.api("signup", email="new@example.com", password="a long enough passphrase", full_name="New Person", phone="+260 970 333333")
    check("registration stays closed", status == 503, data)
    status, text, _ = d.get("/academy/account.php")
    check("the account page offers no Create account tab", "Create account" not in text and "Existing accounts can sign in" in text)
    status, data = d.api("login", email=email, password=new_password)
    check("an existing account can still sign in", status == 200 and "redirect" in data, data)
    write_config()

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


def png(width, height):
    """A plain orange PNG, built without any imaging library."""
    row = b"\x00" + b"\xff\x6a\x1a" * width
    raw = zlib.compress(row * height)

    def chunk(kind, data):
        return struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data) & 0xffffffff)
    return (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", width, height, 8, 2, 0, 0, 0))
            + chunk(b"IDAT", raw) + chunk(b"IEND", b""))


def csrf(html):
    m = re.search(r'name="csrf" value="([0-9a-f]{64})"', html)
    return m.group(1) if m else ""


def save_state(state):
    with open(STATE, "w", encoding="utf-8") as f:
        json.dump(state, f)


def run_public():
    v = Browser()
    print("Public course pages")
    status, text, hdrs = v.get("/academy.html")
    check("the Academy home lists the courses from the database",
          status == 200 and text.count('class="course-card ') == 3 and "Web Design &amp; Development" in text, status)
    check("the Academy home has a canonical address", '<link rel="canonical" href="%s/academy.html">' % ORIGIN in text)
    check("every course has a sample, so the home says so", "Each one has a free lesson" in text)
    check("the Academy bar is on the home, signed out", 'class="academy-bar"' in text
          and 'data-state="unknown"' in text and "academy-ui.js" in text and 'href="/academy/pricing.php"' in text)
    check("course cards show topics and the free lesson badge", "course-card__badge" in text and "topics" in text)
    check("the home has course search and category tabs",
          "data-course-search" in text and 'name="q"' in text and "data-catalogue-tabs" in text and 'data-filter="design"' in text)
    check("the home shows categories, not a course count that goes stale",
          'class="category-strip"' in text and "Explore our courses" in text and "to start with" not in text
          and "Three courses" not in text and "academy-stats" not in text)
    check("no ratings are shown before any review is approved", "rating-line" not in text and "What learners are saying" not in text)
    status, text, hdrs = v.get("/academy/api/me.php")
    check("me.php says a visitor is signed out, never cached",
          status == 200 and json.loads(text) == {"signed_in": False} and "no-store" in (hdrs.get("Cache-Control") or ""), text)
    status, _, _ = v.request("POST", "/academy/api/me.php", {})
    check("me.php refuses anything but GET", status == 405, status)
    status, text, _ = v.get("/academy/graphic-design.html")
    check("a course page renders from its record", status == 200 and "Description of Graphic Design." in text
          and "Part two" in text and "graphic-design-sample.html" in text, status)
    check("the original covers map to the site's images", "/assets/images/academy/graphic-design.webp" in text)
    status, text, _ = v.get("/academy/graphic-design-sample.html")
    check("a sample lesson renders with its activities", status == 200 and "Sample of Graphic Design" in text
          and "Second paragraph" in text and text.count('role="tabpanel"') == 3, status)
    check("lesson text is escaped, never run as markup", "&lt;b&gt;markup&lt;/b&gt;" in text and "<b>markup</b>" not in text)
    status, text, _ = v.get("/academy/no-such-course.html")
    check("an unknown course is a real 404 page", status == 404 and "Page not found" in text, status)
    status, _, _ = v.get("/academy/course.php?course=../../etc")
    check("a malformed course address is a 404", status == 404, status)
    status, text, hdrs = v.get("/academy/sitemap.xml")
    check("the Academy sitemap lists the home, courses and samples",
          status == 200 and text.count("<loc>") == 7 and "xml" in (hdrs.get("Content-Type") or ""), text[:200])
    status, _, _ = v.get("/academy/lib/bootstrap.php")
    check("library files are not reachable", status == 403, status)


def run_admin():
    print("Admin console")
    visitor = Browser()
    status, _, hdrs = visitor.get("/academy/admin/")
    check("a visitor is sent to sign in", status == 303 and "account.php?next=%2Facademy%2Fadmin%2F" in (hdrs.get("Location") or ""),
          (status, hdrs.get("Location")))

    student = Browser()
    student.api("login", email="learner@example.com", password="another long test passphrase")
    status, text, _ = student.get("/academy/admin/")
    check("a student is refused", status == 403 and "Administrators only" in text, status)

    a = Browser()
    email, password = "admin@example.com", "an administrator passphrase"
    a.api("signup", email=email, password=password, full_name="Site Admin", phone="+260 970 222222")
    a.api("verify", email=email, code="123456")
    state = mock_state()
    admin_id = next(u["id"] for u in state["users"].values() if u["email"] == email)
    state["profiles"][admin_id]["role"] = "admin"  # made in the database, never from the website
    save_state(state)
    status, text, _ = a.get("/academy/admin/")
    check("an administrator sees every course", status == 200 and text.count("course.php?id=") == 3, status)
    check("the admin console has its own frame, apart from the website and the student portal",
          'class="app app--admin"' in text and "Admin console" in text and 'class="admin-side"' in text
          and 'href="/academy/admin/" aria-current="page"' in text and 'target="_blank"' in text
          and "site-header" not in text and "academy-bar" not in text and "portal-top" not in text
          and "/academy/dashboard.php" not in text and "meta-pixel" not in text)

    status, text, _ = a.get("/academy/admin/course.php")
    token = csrf(text)
    check("the course form carries a form token", len(token) == 64)
    fields = {"csrf": token, "title": "Photography Basics", "slug": "photography-basics", "category": "Create",
              "level": "Foundation", "summary": "Take clear, well lit photos with any camera.",
              "description": "Learn light, composition and editing. Every photo looks deliberate.",
              "outcomes": "Use natural light\nCompose a clear photo\n\n", "syllabus": "Light\nComposition",
              "requirements": "A phone camera", "price": "", "sort_order": "9"}
    cover = {"cover_file": ("cover.png", png(1200, 800), "image/png")}

    status, _, _ = a.form("/academy/admin/course.php", dict(fields, csrf="0" * 64), cover)
    check("a form without the right token is refused", status == 403, status)
    status, _, _ = a.form("/academy/admin/course.php", fields, cover, origin="https://evil.example")
    check("a form from another site is refused", status == 403, status)
    status, _, _ = student.form("/academy/admin/course.php", fields, cover)
    check("a student cannot post to the console", status == 403, status)
    status, text, _ = a.form("/academy/admin/course.php", fields,
                             {"cover_file": ("cover.png", b"<?php echo 'hi'; ?>", "image/png")})
    check("a file that is not an image is refused", status == 200 and "JPEG, PNG or WebP" in text, status)
    status, text, _ = a.form("/academy/admin/course.php", fields, {"cover_file": ("small.png", png(300, 200), "image/png")})
    check("a tiny cover is refused", status == 200 and "at least 600 by 400" in text, status)

    status, text, hdrs = a.form("/academy/admin/course.php", fields, cover)
    location = hdrs.get("Location") or ""
    check("a new course is added", status == 303 and "saved=1" in location, (status, re.sub(r"\s+", " ", text)[-600:]))
    created = next((c for c in mock_state()["courses"].values() if c["slug"] == "photography-basics"), None)
    if not created:
        return
    check("the course starts hidden", created["is_published"] is False)
    check("its outcomes were split into lines", created["outcomes"] == ["Use natural light", "Compose a clear photo"], created["outcomes"])
    stored = os.path.join(ROOT, "academy", created["cover"])
    check("the cover was re-saved as WebP", created["cover"].endswith(".webp") and os.path.isfile(stored)
          and open(stored, "rb").read(12)[8:12] == b"WEBP", created["cover"])
    status, _, _ = visitor.get("/academy/photography-basics.html")
    check("a hidden course has no public page", status == 404, status)

    status, text, _ = a.get("/academy/admin/course.php?id=" + created["id"])
    edit = dict(fields, csrf=csrf(text), is_published="1", price="1,500.50", title="Photography for Business")
    a.form("/academy/admin/course.php?id=" + created["id"], edit)
    updated = mock_state()["courses"][created["id"]]
    check("editing keeps the cover when no new file is chosen", updated["cover"] == created["cover"])
    check("the price is stored in ngwee", updated["price_minor"] == 150050, updated["price_minor"])
    status, text, _ = visitor.get("/academy/photography-basics.html")
    check("publishing shows the course at once, despite the cache",
          status == 200 and "Photography for Business" in text and "ZMW 1,500.50" in text, status)
    check("a course without a sample offers no sample link", "photography-basics-sample.html" not in text)
    status, text, _ = visitor.get("/academy.html")
    check("the Academy home now lists four courses", text.count('class="course-card ') == 4)
    check("the home no longer claims every course has a sample", "Each one has a free lesson" not in text)

    status, text, _ = a.form("/academy/admin/course.php", dict(fields, csrf=token, slug="graphic-design"), cover)
    check("a second course cannot take an existing address", "already uses that web address" in text)
    status, text, _ = a.get("/academy/admin/course.php?id=" + created["id"])
    status, text, _ = a.form("/academy/admin/course.php?id=" + created["id"],
                             dict(edit, csrf=csrf(text), is_published="", enrollment_open="1"))
    check("enrolment cannot open on a hidden course", "must be published before enrolment" in text)

    print("Lessons and samples")
    lessons_url = "/academy/admin/lessons.php?course=" + created["id"]
    status, text, _ = a.get("/academy/admin/lesson.php?course=" + created["id"])
    lesson = {"csrf": csrf(text), "title": "Find the light", "module_title": "Light", "position": "1",
              "body": "Stand by a window.\n\nTurn until the face is lit.", "outcome": "Light a portrait with a window.",
              "practice": "Take three photos", "checklist": "Face is lit\nBackground is calm",
              "recall_question": "Where is the best light?", "recall_answer": "Near a window, side on.",
              "tools": "A phone", "is_required": "1"}
    status, _, hdrs = a.form("/academy/admin/lesson.php?course=" + created["id"], lesson)
    check("a lesson is added", status == 303 and "lessons.php" in (hdrs.get("Location") or ""), status)
    new_lesson = next(l for l in mock_state()["lessons"].values() if l["course_id"] == created["id"])
    check("the lesson starts hidden and required", new_lesson["is_published"] is False and new_lesson["is_required"] is True)
    status, text, _ = a.form("/academy/admin/lesson.php?course=" + created["id"], dict(lesson, title="Second"))
    check("two lessons cannot share a position", "already has that position" in text)

    status, text, _ = a.get(lessons_url)
    a.form(lessons_url, {"csrf": csrf(text), "action": "publish", "lesson_id": new_lesson["id"], "value": "1"})
    a.form(lessons_url, {"csrf": csrf(text), "action": "sample", "lesson_id": new_lesson["id"]})
    status, text, _ = visitor.get("/academy/photography-basics-sample.html")
    check("a published lesson chosen as the sample is public at once", status == 200 and "Find the light" in text, status)
    a.form(lessons_url, {"csrf": csrf(text) or csrf(a.get(lessons_url)[1]), "action": "publish",
                         "lesson_id": new_lesson["id"], "value": "0"})
    status, _, _ = visitor.get("/academy/photography-basics-sample.html")
    check("hiding the sample takes it off the site", status == 404, status)

    lesson_url = "/academy/admin/lesson.php?course=%s&id=%s" % (created["id"], new_lesson["id"])
    status, text, _ = a.get(lesson_url)
    check("the lesson form shows the saved checklist", "Background is calm" in text)
    a.form(lesson_url, dict(lesson, csrf=csrf(text), title="Find the window light", is_required=""))
    edited = mock_state()["lessons"][new_lesson["id"]]
    check("editing a lesson saves its text and optional flag",
          edited["title"] == "Find the window light" and edited["is_required"] is False)

    print("Reviews")
    state = mock_state()
    review_id = "70000000-0000-4000-8000-000000000001"
    state["reviews"] = {review_id: {"id": review_id, "course_id": created["id"], "rating": 5, "status": "pending",
                                    "comment": "Clear lessons <script>alert(1)</script> that I could use.",
                                    "reviewer_name": "Pat", "created_at": "2026-11-16T10:00:00Z"}}
    save_state(state)
    status, text, _ = a.get("/academy/admin/")
    check("the console flags reviews waiting for approval", "1 student review waiting" in text)
    status, text, _ = a.get("/academy/admin/reviews.php")
    check("review text is escaped in the console", "&lt;script&gt;" in text and "<script>alert" not in text)
    a.form("/academy/admin/reviews.php", {"csrf": csrf(text), "review_id": review_id, "status": "approved"})
    check("a review can be approved", mock_state()["reviews"][review_id]["status"] == "approved")
    a.form("/academy/admin/reviews.php", {"csrf": csrf(text), "review_id": review_id, "status": "deleted"})
    check("an unknown decision is ignored", mock_state()["reviews"][review_id]["status"] == "approved")

    if os.path.isfile(stored):
        os.remove(stored)  # the test cover


def admin_browser():
    """Sign in the administrator made in run_admin()."""
    a = Browser()
    a.api("login", email="admin@example.com", password="an administrator passphrase")
    return a


def open_course(a, slug, price=""):
    course = next(c for c in mock_state()["courses"].values() if c["slug"] == slug)
    status, text, _ = a.get("/academy/admin/course.php?id=" + course["id"])
    fields = {"csrf": csrf(text), "title": course["title"], "slug": slug, "category": course["category"],
              "level": course["level"], "summary": course["summary"], "description": course["description"],
              "outcomes": "\n".join(course["outcomes"]), "syllabus": "\n".join(course["syllabus"]),
              "requirements": "\n".join(course["requirements"]), "price": price, "sort_order": str(course["sort_order"]),
              "is_published": "1", "enrollment_open": "1"}
    a.form("/academy/admin/course.php?id=" + course["id"], fields)
    return course["id"]


def run_learning():
    set_mock("limits", {})  # many sign-ins by now; the throttle itself is tested above
    print("Enrolment")
    a = admin_browser()
    course_id = open_course(a, "graphic-design")
    # One required lesson besides the optional sample.
    status, text, _ = a.get("/academy/admin/lesson.php?course=" + course_id)
    a.form("/academy/admin/lesson.php?course=" + course_id, {
        "csrf": csrf(text), "title": "Hierarchy in practice", "module_title": "Foundations", "position": "2",
        "body": "Make one thing loud.\n\nMake the rest quiet.", "outcome": "Rank three messages.",
        "practice": "Rank them", "checklist": "One is loudest\nThe rest support it", "recall_question": "What leads?",
        "recall_answer": "The main message.", "tools": "Paper", "is_required": "1"})
    required = next(l for l in mock_state()["lessons"].values() if l["course_id"] == course_id and l["title"] == "Hierarchy in practice")
    status, text, _ = a.get("/academy/admin/lessons.php?course=" + course_id)
    a.form("/academy/admin/lessons.php?course=" + course_id, {"csrf": csrf(text), "action": "publish", "lesson_id": required["id"], "value": "1"})

    visitor = Browser()
    status, text, _ = visitor.get("/academy/graphic-design.html")
    check("an open course offers enrolment", "Enrol for free" in text and "/academy/enroll.php?course=graphic-design" in text)
    check("the course page lists its content with the free lesson unlocked",
          'class="curriculum' in text and "curriculum__item--free" in text and "curriculum__lock" in text)
    check("the course page has a phone enrol bar and a member panel for the script",
          "course-mobilebar" in text and 'data-enrol="graphic-design"' in text and "data-enrol-member hidden" in text)
    status, _, hdrs = visitor.get("/academy/enroll.php?course=graphic-design")
    check("enrolling while signed out goes to sign in and back",
          status == 303 and "next=%2Facademy%2Fenroll.php%3Fcourse%3Dgraphic-design" in (hdrs.get("Location") or ""), hdrs.get("Location"))

    s = Browser()
    s.api("login", email="learner@example.com", password="another long test passphrase")
    status, text, _ = s.get("/academy/learn.php?course=graphic-design")
    check("lessons stay closed before enrolment", status == 200 and "Enrol to start learning" in text)
    status, text, _ = s.get("/academy/dashboard.php")
    check("the dashboard starts empty", "Your next chapter is waiting" in text and "OA-1000" in text)
    status, text, _ = s.get("/academy/enroll.php?course=graphic-design")
    check("the enrolment page asks to confirm", "Enrol at no cost" in text)
    status, _, _ = s.form("/academy/enroll.php?course=graphic-design", {"csrf": "0" * 64})
    check("enrolment without the form token is refused", status == 403, status)
    status, _, hdrs = s.form("/academy/enroll.php?course=graphic-design", {"csrf": csrf(text)})
    check("enrolment opens the course", status == 303 and "learn.php?course=graphic-design" in (hdrs.get("Location") or ""), status)
    status, _, hdrs = s.get("/academy/enroll.php?course=graphic-design")
    check("enrolling twice just opens the course", status == 303 and "learn.php" in (hdrs.get("Location") or ""))

    print("Lessons and progress")
    lesson_url = "/academy/learn.php?course=graphic-design&lesson=" + required["id"]
    status, text, _ = s.get("/academy/learn.php?course=graphic-design")
    check("the first lesson opens", status == 200 and "Lesson 1 of 2" in text and "Sample of Graphic Design" in text, status)
    status, text, _ = s.get(lesson_url)
    check("the required lesson shows its checklist", "One is loudest" in text and "Mark lesson complete" in text)
    check("the lesson has the course contents beside it, with this lesson current",
          'class="panel course-contents"' in text and 'aria-current="page">' in text and "lesson-pager" in text and 'rel="prev"' in text)
    check("lessons open in the student portal, not the public website frame",
          'class="app app--portal"' in text and 'class="portal-top"' in text and ">TT<" in text and "data-app-sign-out" in text
          and "site-header" not in text and "academy-bar" not in text and "site-footer" not in text and "academy-ui.js" not in text
          and "meta-pixel" not in text and 'href="/academy/admin/"' not in text)
    token = csrf(text)
    status, body, _ = s.request("POST", "/academy/api/progress.php", {"lesson_id": required["id"], "checklist_done": [True, False]})
    check("a half-finished checklist is saved", status == 200 and mock_state()["progress"], body)
    status, text, _ = s.get(lesson_url)
    check("the saved tick is shown again", text.count(" checked") >= 1)
    status, text, _ = s.form(lesson_url, {"csrf": token, "check[0]": "1"})
    check("a lesson cannot be completed with an unticked item", "Tick every item" in text)
    status, _, hdrs = s.form(lesson_url, {"csrf": token, "check[0]": "1", "check[1]": "1"})
    location = hdrs.get("Location") or ""
    check("completing the last required lesson issues a certificate", status == 303 and "certificate=" in location, location)
    status, text, _ = s.get(location)
    check("the lesson then shows as complete", "Lesson complete" in text and "View your certificate" in text)

    status, text, _ = s.get("/academy/dashboard.php")
    check("the dashboard shows the progress", "1 of 1 required lessons complete" in text and 'aria-valuenow="100"' in text)
    check("the dashboard is in the portal with My learning marked as the current tab",
          'class="portal-top"' in text and 'href="/academy/dashboard.php" aria-current="page"' in text and "Browse courses" in text)
    check("the dashboard counts the certificate", "dashboard-stats" in text and "<strong>1</strong><span>certificate</span>" in text)
    status, text, _ = s.get("/academy/api/me.php")
    me = json.loads(text) if status == 200 else {}
    check("me.php reports the student and their course progress",
          me.get("signed_in") is True and me.get("first_name") == "Test" and me.get("initials") == "TT"
          and me.get("courses", {}).get("graphic-design", {}).get("percent") == 100
          and me["courses"]["graphic-design"]["complete"] is True, text)
    status, text, _ = s.get("/academy/certificates.php")
    cert = list(mock_state()["certificates"].values())[0]
    check("the certificate is listed", "Graphic Design" in text and cert["id"] in text)
    status, text, _ = s.get("/academy/certificate.php?id=" + cert["id"])
    check("the certificate shows the student's name", status == 200 and "Test Learner Two" in text and "Print or save as PDF" in text)
    status, _, _ = a.get("/academy/certificate.php?id=" + cert["id"])
    check("another account cannot open someone's certificate", status == 404, status)

    print("Student reviews")
    status, text, _ = s.get("/academy/dashboard.php")
    status, text2, _ = s.form("/academy/review.php", {"csrf": csrf(text), "course_id": course_id, "rating": "5", "comment": "Too short"})
    check("a too-short review is refused", "at least 20 characters" in text2)
    status, _, hdrs = s.form("/academy/review.php", {"csrf": csrf(text), "course_id": course_id, "rating": "5",
                                                     "comment": "The checklists made every lesson practical."})
    check("a review is sent for approval", status == 303 and "notice=review" in (hdrs.get("Location") or ""))
    status, text, _ = a.get("/academy/admin/reviews.php")
    check("the admin sees it waiting", "The checklists made every lesson practical." in text)
    review = next(r for r in mock_state()["reviews"].values() if r["comment"] == "The checklists made every lesson practical.")
    a.form("/academy/admin/reviews.php", {"csrf": csrf(text), "review_id": review["id"], "status": "approved"})
    status, text, _ = Browser().get("/academy/graphic-design.html")
    check("an approved review gives the course a rating and student feedback",
          "Student feedback" in text and "Rated 5.0 out of 5" in text and "The checklists made every lesson practical." in text
          and '"aggregateRating"' in text)
    check("with lessons published, the course page lists them in sections with the sample as a preview",
          "content-section" in text and "Hierarchy in practice" in text and "Preview<span" in text and "Part two" not in text)
    check("lesson text never reaches the public course page", "One is loudest" not in text)
    status, text, _ = Browser().get("/academy.html")
    check("the home shows the rating on the card and what learners are saying",
          "rating-line" in text and "What learners are saying" in text)
    set_mock("no_outline", True)
    for f in glob.glob(os.path.join(TMP, "cache", "catalogue-outline-*.json")):
        os.remove(f)
    status, text, _ = Browser().get("/academy/graphic-design.html")
    check("without the outline update, the course page falls back to its topics", status == 200 and "Part two" in text)
    set_mock("no_outline", False)
    for f in glob.glob(os.path.join(TMP, "cache", "catalogue-outline-*.json")):
        os.remove(f)

    print("Giving and removing access")
    status, text, _ = a.get("/academy/admin/students.php?q=learner@example.com")
    check("an admin finds a student by email", "Test Learner Two" in text and "OA-1000" in text)
    dm = next(c for c in mock_state()["courses"].values() if c["slug"] == "digital-marketing")
    learner = next(u["id"] for u in mock_state()["users"].values() if u["email"] == "learner@example.com")
    status, _, hdrs = a.form("/academy/admin/students.php", {"csrf": csrf(text), "action": "grant", "q": "learner@example.com",
                                                             "user_id": learner, "course_id": dm["id"], "expires_at": "2030-01-31"})
    check("access is given", "saved=granted" in (hdrs.get("Location") or ""))
    status, text, _ = s.get("/academy/dashboard.php")
    check("the student sees the given course", "Digital Marketing" in text and "Access until 31 January 2030" in text)
    status, text, _ = a.get("/academy/admin/students.php?q=learner@example.com")
    a.form("/academy/admin/students.php", {"csrf": csrf(text), "action": "revoke", "q": "learner@example.com",
                                           "user_id": learner, "course_id": dm["id"]})
    status, text, _ = s.get("/academy/learn.php?course=digital-marketing")
    check("removed access closes the lessons", "Enrol to start learning" in text)
    status, _, _ = s.get("/academy/admin/students.php?q=learner")
    check("students cannot use the Students page", status == 403, status)

    print("Paid courses")
    open_course(a, "web-design-development", price="950")
    status, text, _ = visitor.get("/academy/web-design-development.html")
    check("a paid course says enrolment needs payment", "Enrol in this course" in text and "pay securely" in text)
    status, _, hdrs = s.get("/academy/enroll.php?course=web-design-development")
    check("enrolling in a paid course goes to checkout", status == 303 and "checkout.php?course=web-design-development" in (hdrs.get("Location") or ""))


def php_eval(code):
    cmd = [PHP] + (["-c", PHP_INI] if PHP_INI else []) + ["-r", code]
    return subprocess.run(cmd, capture_output=True, text=True, check=True).stdout


def b64url_json(part):
    import base64
    return json.loads(base64.urlsafe_b64decode(part + "=" * (-len(part) % 4)))


def run_video():
    set_mock("limits", {})  # many sign-ins by now; the throttle itself is tested above
    import hashlib
    import hmac
    print("Lesson video")
    # Windows PHP needs its OpenSSL config to make keys; it ships one in extras/ssl.
    keys = json.loads(php_eval(
        '$c = []; foreach ([getenv("OPENSSL_CONF"), dirname(PHP_BINARY) . "/extras/ssl/openssl.cnf"] as $f)'
        ' { if ($f && is_file($f)) { $c = ["config" => $f]; break; } }'
        '$k = openssl_pkey_new(["private_key_bits" => 2048, "private_key_type" => OPENSSL_KEYTYPE_RSA] + $c);'
        'openssl_pkey_export($k, $pem, null, $c); $pub = openssl_pkey_get_details($k)["key"];'
        'echo json_encode(["pem" => base64_encode($pem), "pub" => $pub]);'))
    video = {"CLOUDFLARE_ACCOUNT_ID": "cf_account", "CLOUDFLARE_STREAM_API_TOKEN": "cf_test_token",
             "CLOUDFLARE_STREAM_KEY_ID": "key123", "CLOUDFLARE_STREAM_KEY_PEM": keys["pem"],
             "CLOUDFLARE_STREAM_CUSTOMER_CODE": "custcode", "CLOUDFLARE_STREAM_WEBHOOK_SECRET": "whsec_test",
             "CLOUDFLARE_API_BASE": "http://127.0.0.1:%d/client/v4" % MOCK}
    write_config(extra=video)

    a = admin_browser()
    course_id = next(c["id"] for c in mock_state()["courses"].values() if c["slug"] == "graphic-design")
    lesson = next(l for l in mock_state()["lessons"].values() if l["title"] == "Hierarchy in practice")
    status, text, _ = a.get("/academy/admin/lesson.php?course=%s&id=%s" % (course_id, lesson["id"]))
    check("the lesson form offers a video upload", "data-video-upload" in text and "Upload the video" in text)
    token = re.search(r'data-csrf="([0-9a-f]{64})"', text).group(1)
    status, body, _ = a.request("POST", "/academy/admin/video-upload.php", {"lesson_id": lesson["id"], "csrf": "0" * 64})
    check("an upload needs the form token", status == 403, status)
    s = Browser()
    s.api("login", email="learner@example.com", password="another long test passphrase")
    status, _, _ = s.request("POST", "/academy/admin/video-upload.php", {"lesson_id": lesson["id"], "csrf": token})
    check("a student cannot start an upload", status == 403, status)
    status, body, _ = a.request("POST", "/academy/admin/video-upload.php", {"lesson_id": lesson["id"], "csrf": token})
    check("an admin gets a one-time Stream upload address",
          status == 200 and json.loads(body).get("upload_url", "").startswith("https://upload.videodelivery.net/"), body)
    upload = mock_state()["stream_uploads"][-1]
    check("uploads require signed playback and name their lesson",
          upload.get("requireSignedURLs") is True and upload.get("meta", {}).get("lessonId") == lesson["id"], upload)

    def webhook(event, when=None, secret="whsec_test"):
        raw = json.dumps(event)
        t = str(int(when if when is not None else time.time()))
        sig = hmac.new(secret.encode(), (t + "." + raw).encode(), hashlib.sha256).hexdigest()
        req = urllib.request.Request(ORIGIN + "/academy/api/stream-webhook.php", data=raw.encode(), method="POST",
                                     headers={"Content-Type": "application/json", "Webhook-Signature": "time=%s,sig1=%s" % (t, sig)})
        try:
            return urllib.request.urlopen(req, timeout=20).status
        except urllib.error.HTTPError as e:
            return e.code

    event = {"uid": "abc123def456", "readyToStream": False, "meta": {"lessonId": lesson["id"]}}
    check("a webhook signed with the wrong secret is refused", webhook(event, secret="nope") == 401)
    check("an old webhook is refused even with a valid signature", webhook(event, when=time.time() - 3600) == 401)
    check("a signed webhook attaches the video to its lesson",
          webhook(event) == 200 and mock_state()["lessons"][lesson["id"]].get("video_asset_id"))
    status, text, _ = s.get("/academy/learn.php?course=graphic-design&lesson=" + lesson["id"])
    check("the lesson shows a video area", 'data-video-lesson="%s"' % lesson["id"] in text)
    status, body, _ = s.request("POST", "/academy/api/playback.php", {"lesson_id": lesson["id"]})
    check("a video still being prepared says so", status == 409, (status, body))
    webhook(dict(event, readyToStream=True))
    status, body, _ = s.request("POST", "/academy/api/playback.php", {"lesson_id": lesson["id"]})
    data = json.loads(body) if body.startswith("{") else {}
    url = data.get("embed_url", "")
    check("an enrolled student gets a signed player address",
          status == 200 and url.startswith("https://customer-custcode.cloudflarestream.com/") and url.endswith("/iframe"), body[:200])
    if url:
        jwt = url.split("/")[3]
        header, payload, signature = jwt.split(".")
        claims = b64url_json(payload)
        check("the token names the video, refuses downloads and lasts two hours",
              claims["sub"] == "abc123def456" and claims["downloadable"] is False
              and claims["exp"] - claims["nbf"] == 2 * 3600 + 30 and b64url_json(header)["kid"] == "key123", claims)
        verified = php_eval('echo openssl_verify(%s, base64_decode(strtr(%s, "-_", "+/")), %s, OPENSSL_ALGO_SHA256);'
                            % (json.dumps(header + "." + payload), json.dumps(signature), json.dumps(keys["pub"])))
        check("the token is signed with the Stream key", verified.strip() == "1", verified)
    status, _, _ = a.request("POST", "/academy/api/playback.php", {"lesson_id": lesson["id"]})
    check("an account without access gets no token", status == 403, status)
    status, _, _ = Browser().request("POST", "/academy/api/playback.php", {"lesson_id": lesson["id"]})
    check("a visitor gets no token", status == 401, status)
    write_config()


LIPILA_KEY = bytes(range(32))


def pay_config(**override):
    import base64
    config = {"PAYMENTS_ENABLED": "true", "LIPILA_ENVIRONMENT": "sandbox", "LIPILA_API_KEY": "lipila_test",
              "LIPILA_WEBHOOK_SECRETS": base64.b64encode(LIPILA_KEY).decode(), "LIPILA_CHECKOUT_HOSTS": "checkout.lipila.test",
              "COMMERCE_PRODUCTION_SUPABASE_URL": "https://production.supabase.co",
              "LIPILA_SANDBOX_SUPABASE_URL": "http://127.0.0.1:%d" % MOCK, "LIPILA_SANDBOX_SITE_URL": ORIGIN,
              "LIPILA_API_BASE": "http://127.0.0.1:%d/api/v1" % MOCK}
    config.update(override)
    write_config(extra=config)


def lipila_webhook(event, event_id, when=None, key=LIPILA_KEY):
    import base64
    import hashlib
    import hmac
    raw = json.dumps(event)
    ts = str(int(when if when is not None else time.time()))
    sig = base64.b64encode(hmac.new(key, ("%s.%s.%s" % (event_id, ts, raw)).encode(), hashlib.sha256).digest()).decode()
    req = urllib.request.Request(ORIGIN + "/academy/api/payments-webhook.php", data=raw.encode(), method="POST", headers={
        "Content-Type": "application/json", "Webhook-Id": event_id, "Webhook-Timestamp": ts, "Webhook-Signature": "v1," + sig})
    try:
        return urllib.request.urlopen(req, timeout=20).status
    except urllib.error.HTTPError as e:
        return e.code


def run_cron():
    cmd = [PHP] + (["-c", PHP_INI] if PHP_INI else []) + ["academy/lib/cron-payments.php"]
    env = dict(os.environ, OSTENTO_ACADEMY_CONFIG=CONFIG)
    return subprocess.run(cmd, cwd=ROOT, env=env, capture_output=True, text=True).stdout


def run_payments():
    set_mock("limits", {})  # many sign-ins by now; the throttle itself is tested above
    print("Payments: the charging lock")
    s = Browser()
    s.api("login", email="learner@example.com", password="another long test passphrase")
    course = next(c for c in mock_state()["courses"].values() if c["slug"] == "web-design-development")
    checkout = "/academy/checkout.php?course=web-design-development"
    start = {"action": "start", "kind": "course", "id": course["id"], "method": "mobile_money",
             "amountMinor": 95000, "phone": "260971234567"}
    status, text, _ = s.get(checkout)
    check("checkout says payments are not open while they are off", "Payments are not open yet" in text and "ZMW 950.00" in text)
    status, _, _ = s.request("POST", "/academy/api/payments.php", start)
    check("no payment can start while payments are off", status == 503, status)
    pay_config(COMMERCE_PRODUCTION_SUPABASE_URL="http://127.0.0.1:%d" % MOCK)
    status, _, _ = s.request("POST", "/academy/api/payments.php", start)
    check("the sandbox must not share the production database", status == 503, status)
    pay_config(LIPILA_ENVIRONMENT="production")
    status, _, _ = s.request("POST", "/academy/api/payments.php", start)
    check("real charging stays locked", status == 503, status)
    pay_config(LIPILA_SANDBOX_SITE_URL="https://elsewhere.example")
    status, _, _ = s.request("POST", "/academy/api/payments.php", start)
    check("the sandbox must be this exact site", status == 503, status)

    print("Payments: a course")
    pay_config()
    status, text, _ = s.get(checkout)
    check("checkout offers the payment form", 'data-payment-form' in text and 'data-amount="95000"' in text and "Payments are not open" not in text)
    status, body, _ = s.request("POST", "/academy/api/payments.php", dict(start, phone="0971234567"))
    check("a phone number without 260 is refused", status == 400 and "260" in body, body)
    status, body, _ = s.request("POST", "/academy/api/payments.php", dict(start, amountMinor=100))
    check("a changed price is refused", status == 409 and "price changed" in body, body)
    status, body, _ = s.request("POST", "/academy/api/payments.php", start)
    first = json.loads(body) if body.startswith("{") else {}
    check("a mobile money payment starts", status == 200 and first.get("status") == "pending" and first.get("id"), body)
    attempt = mock_state()["attempts"][first["id"]]
    collection = mock_state()["lipila"][attempt["merchant_reference"]]
    check("Lipila is asked for the right amount, number and callback",
          collection["request"]["amount"] == 950 and collection["request"]["accountNumber"] == "260971234567"
          and collection["callback"] == ORIGIN + "/academy/api/payments-webhook.php", collection)
    status, body, _ = s.request("POST", "/academy/api/payments.php", start)
    check("starting again reuses the same payment", json.loads(body).get("id") == first["id"], body)
    status, body, _ = s.request("POST", "/academy/api/payments.php", {"action": "status", "id": first["id"]})
    check("an unconfirmed payment stays pending", json.loads(body).get("status") == "pending", body)
    status, text, _ = s.get("/academy/learn.php?course=web-design-development")
    check("no access before payment is confirmed", "Enrol to start learning" in text)
    other = Browser()
    other.api("login", email="admin@example.com", password="an administrator passphrase")
    status, _, _ = Browser().request("POST", "/academy/api/payments.php", {"action": "status", "id": first["id"]})
    check("a visitor cannot check a payment", status == 401, status)

    event = {"referenceId": attempt["merchant_reference"], "identifier": collection["identifier"], "status": "Successful"}
    check("a webhook with a bad signature is refused", lipila_webhook(event, "evt-1", key=bytes(32)) == 401)
    check("an old webhook is refused", lipila_webhook(event, "evt-1", when=time.time() - 3600) == 401)
    check("a signed webhook is accepted", lipila_webhook(event, "evt-1") == 200)
    check("the webhook's own claim of success settles nothing", mock_state()["attempts"][first["id"]]["status"] == "pending")
    state = mock_state()
    state["lipila"][attempt["merchant_reference"]]["status"] = "Successful"
    save_state(state)
    check("once Lipila confirms, the next webhook settles", lipila_webhook(event, "evt-2") == 200
          and mock_state()["attempts"][first["id"]]["status"] == "successful")
    status, text, _ = s.get("/academy/learn.php?course=web-design-development")
    check("the paid course opens", "Enrol to start learning" not in text and status == 200)
    events = len(mock_state()["events"])
    lipila_webhook(event, "evt-2")
    check("a replayed webhook changes nothing", len(mock_state()["events"]) == events)
    status, text, _ = s.get("/academy/billing.php")
    check("billing lists the paid course", "Web Design &amp; Development" in text and "ZMW 950.00" in text and ">Paid<" in text)
    status, body, _ = s.request("POST", "/academy/api/payments.php", start)
    check("paying twice for the same course is refused", status == 409 and "already have access" in body, body)

    print("Payments: a membership")
    a = admin_browser()
    dm = next(c for c in mock_state()["courses"].values() if c["slug"] == "digital-marketing")
    status, text, _ = a.get("/academy/admin/memberships.php")
    status, _, hdrs = a.form("/academy/admin/memberships.php", {"csrf": csrf(text), "slug": "plus", "name": "Plus",
        "description": "Every marketing lesson.", "features": "New lessons each month", "is_active": "1", "grace_days": "3",
        "courses[]": dm["id"], "price": "350", "interval_unit": "month", "interval_count": "1"})
    check("an admin adds a membership plan", "saved=1" in (hdrs.get("Location") or ""), status)
    price = next(p for p in mock_state()["prices"].values() if p["is_active"])
    check("the plan is priced in ngwee", price["price_minor"] == 35000)
    status, text, _ = Browser().get("/academy/pricing.php")
    check("the pricing page lists the plan and its course", "Plus" in text and "ZMW 350.00 / month" in text
          and "Digital Marketing" in text and "billing.php?plan=" + price["id"] in text)
    status, text, _ = s.get("/academy/billing.php?plan=" + price["id"])
    check("billing offers to join the plan", "Join Plus" in text and 'data-kind="membership"' in text)

    set_mock("card_host", "https://evil.example")
    card = {"action": "start", "kind": "membership", "id": price["id"], "method": "card", "amountMinor": 35000,
            "phone": "260971234567", "city": "Lusaka", "address": "Plot 1", "zip": "10101"}
    status, body, _ = s.request("POST", "/academy/api/payments.php", dict(card, address=""))
    check("card payments need a billing address", status == 400, status)
    status, body, _ = s.request("POST", "/academy/api/payments.php", card)
    data = json.loads(body) if body.startswith("{") else {}
    check("a checkout page on an unapproved host is never followed", status == 202 and "redirectUrl" not in data, body)
    set_mock("card_host", "https://checkout.lipila.test")
    membership = mock_state()["attempts"][data["id"]]
    state = mock_state()
    state["lipila"][membership["merchant_reference"]]["status"] = "Successful"
    save_state(state)
    output = run_cron()
    check("the scheduled job settles payments a webhook missed", "reconciled 1" in output and
          mock_state()["attempts"][data["id"]]["status"] == "successful", output)
    check("the scheduled job also moves memberships on", mock_state().get("memberships_refreshed", 0) >= 1)
    status, text, _ = s.get("/academy/dashboard.php")
    check("the membership opens its course", "Digital Marketing" in text and "Included in your membership" in text)
    sub = next(iter(mock_state()["subscriptions"].values()))
    status, _, _ = s.request("POST", "/academy/api/payments.php", {"action": "cancel", "id": sub["id"], "cancel": True})
    check("a member can cancel at the end of the period", mock_state()["subscriptions"][sub["id"]]["cancel_at_period_end"] is True)
    status, text, _ = s.get("/academy/billing.php")
    check("billing then offers to keep the membership", "Keep my membership" in text)
    status, _, _ = Browser().get("/academy/lib/cron-payments.php")
    check("the scheduled job cannot be run from the web", status == 403, status)
    write_config()


def set_mock(key, value):
    state = mock_state()
    state[key] = value
    with open(STATE, "w", encoding="utf-8") as f:
        json.dump(state, f)


if __name__ == "__main__":
    main()
