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


def write_config(enabled=True, secret=SECRET, sign_in=False):
    with open(CONFIG, "w", encoding="utf-8") as f:
        f.write("<?php return %s;" % json.dumps({
            "SITE_URL": ORIGIN,
            "SUPABASE_URL": "http://127.0.0.1:%d" % MOCK,
            "SUPABASE_PUBLISHABLE_KEY": "sb_publishable_test",
            "SUPABASE_SECRET_KEY": secret,
            "ACCOUNTS_ENABLED": "true" if enabled else "false",
            "SIGN_IN_ENABLED": "true" if sign_in else "false",
            "CACHE_DIR": os.path.join(TMP, "cache").replace("\\", "/"),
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
    check("every course has a sample, so the home says so", "Each one has a free sample lesson" in text)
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
    check("the home no longer claims every course has a sample", "Each one has a free sample lesson" not in text)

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


def set_mock(key, value):
    state = mock_state()
    state[key] = value
    with open(STATE, "w", encoding="utf-8") as f:
        json.dump(state, f)


if __name__ == "__main__":
    main()
