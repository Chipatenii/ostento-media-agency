/*
 * Ostento Academy student portal and admin console: the Sign out buttons in
 * their frames (academy/lib/shell.php). Signs out on the server, then goes to
 * the public Academy home.
 */
(function () {
    "use strict";

    document.querySelectorAll("[data-app-sign-out]").forEach(function (button) {
        button.addEventListener("click", function () {
            button.disabled = true;
            button.textContent = "Signing out…";
            fetch("/academy/api/auth.php", {
                method: "POST",
                credentials: "same-origin",
                headers: { "Content-Type": "application/json", Accept: "application/json" },
                body: JSON.stringify({ action: "logout" })
            })
                .catch(function () { /* the cookies are cleared server-side when reachable */ })
                .then(function () { window.location.assign("/academy.html"); });
        });
    });
})();
