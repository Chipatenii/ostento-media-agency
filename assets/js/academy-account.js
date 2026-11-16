/* =========================================================
   Ostento Academy - account page (academy/account.php)
   Sign in, create an account, verify an email code, reset a
   password, and edit the signed-in student's profile. Every
   action is a JSON request to academy/api/; the session itself
   lives in HttpOnly cookies this script never sees.
   ========================================================= */
(function () {
    "use strict";

    var AUTH = "api/auth.php";
    var STUDENT = "api/student.php";

    function post(url, body) {
        return fetch(url, {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify(body)
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (!response.ok) { throw new Error(data.error || "Please try again."); }
                return data;
            });
        });
    }

    function say(box, text, isError) {
        if (!box) { return; }
        box.textContent = text || "";
        box.hidden = !text;
        box.classList.toggle("form-message--error", !!isError);
        box.setAttribute("role", isError ? "alert" : "status");
    }

    function busy(button, on) {
        if (!button) { return; }
        button.disabled = on;
        button.setAttribute("aria-busy", on ? "true" : "false");
    }

    /* ---------- Signed out: one form, several steps ---------- */
    var panel = document.querySelector("[data-auth]");
    if (panel) {
        var form = panel.querySelector("[data-auth-form]");
        var message = panel.querySelector("[data-message]");
        var submit = form.querySelector('button[type="submit"]');
        var email = form.querySelector('[name="email"]');
        var password = form.querySelector('[name="password"]');
        var next = panel.getAttribute("data-next") || "";
        var enabled = !submit.disabled;

        var setMode = function (mode, keepMessage) {
            panel.setAttribute("data-mode", mode);
            // Fields for other steps are disabled, so they are neither
            // validated nor sent.
            Array.prototype.forEach.call(form.querySelectorAll(".field"), function (field) {
                var on = (" " + field.getAttribute("data-show") + " ").indexOf(" " + mode + " ") !== -1;
                Array.prototype.forEach.call(field.querySelectorAll("input"), function (input) { input.disabled = !on; });
            });
            if (password) {
                password.autocomplete = mode === "login" ? "current-password" : "new-password";
                password.minLength = mode === "login" ? 1 : 12;
            }
            Array.prototype.forEach.call(panel.querySelectorAll("[data-set-mode]"), function (button) {
                if (button.hasAttribute("aria-pressed")) {
                    button.setAttribute("aria-pressed", button.getAttribute("data-set-mode") === mode ? "true" : "false");
                }
            });
            if (!keepMessage) { say(message, ""); }
        };

        var handle = function (data) {
            if (data.redirect) { window.location.assign(data.redirect); return; }
            if (data.mode) { setMode(data.mode, true); }
            say(message, data.message || "");
            var first = form.querySelector(".field input:not([disabled])");
            if (data.mode && first) { first.focus(); }
        };

        panel.addEventListener("click", function (event) {
            var modeButton = event.target.closest("[data-set-mode]");
            if (modeButton) { setMode(modeButton.getAttribute("data-set-mode")); return; }
            if (event.target.closest("[data-resend]")) {
                var mode = panel.getAttribute("data-mode");
                say(message, "");
                post(AUTH, { action: mode === "recovery-verify" ? "recover" : "resend", email: email.value })
                    .then(function (data) { say(message, data.message || "Check your email for the next step."); })
                    .catch(function (error) { say(message, error.message, true); });
            }
        });

        form.addEventListener("submit", function (event) {
            event.preventDefault();
            if (!enabled || !form.reportValidity()) { return; }
            var mode = panel.getAttribute("data-mode");
            var body = {};
            Array.prototype.forEach.call(form.querySelectorAll("input:not([disabled])"), function (input) {
                body[input.name] = input.value;
            });
            body.action = mode === "recovery-verify" ? "verify" : mode;
            body.recovery = mode === "recovery-verify";
            body.next = next;
            busy(submit, true);
            say(message, "");
            post(AUTH, body).then(handle).catch(function (error) { say(message, error.message, true); })
                .then(function () { busy(submit, false); });
        });

        setMode("login");

        /* An email link lands here with the session in the URL fragment,
           which only the browser can see. Hand it to the server, then
           remove it from the address bar and history. */
        var fragment = new URLSearchParams(window.location.hash.slice(1));
        var access = fragment.get("access_token");
        var refresh = fragment.get("refresh_token");
        var linkError = fragment.get("error_description");
        if ((access && refresh) || linkError) {
            history.replaceState(null, "", window.location.pathname + window.location.search);
            if (linkError) {
                say(message, linkError, true);
            } else {
                busy(submit, true);
                post(AUTH, { action: "accept", access_token: access, refresh_token: refresh, type: fragment.get("type"), next: next })
                    .then(handle).catch(function (error) { say(message, error.message, true); })
                    .then(function () { busy(submit, !enabled); });
            }
        }
    }

    /* ---------- Signed in: profile and sign out ---------- */
    var profile = document.querySelector("[data-profile-form]");
    if (profile) {
        var profileMessage = profile.querySelector("[data-message]");
        var save = profile.querySelector('button[type="submit"]');
        profile.addEventListener("submit", function (event) {
            event.preventDefault();
            if (!profile.reportValidity()) { return; }
            busy(save, true);
            say(profileMessage, "");
            post(STUDENT, {
                full_name: profile.querySelector('[name="full_name"]').value,
                phone: profile.querySelector('[name="phone"]').value
            }).then(function (data) { say(profileMessage, data.message || "Saved."); })
                .catch(function (error) { say(profileMessage, error.message, true); })
                .then(function () { busy(save, false); });
        });
        var signOut = profile.querySelector("[data-sign-out]");
        if (signOut) {
            signOut.addEventListener("click", function () {
                busy(signOut, true);
                post(AUTH, { action: "logout" })
                    .then(function (data) { window.location.assign(data.redirect || "account.php"); })
                    .catch(function (error) { say(profileMessage, error.message, true); busy(signOut, false); });
            });
        }
    }
})();
