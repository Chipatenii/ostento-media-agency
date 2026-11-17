/*
 * Ostento Academy: signed-in state on public, cached pages.
 * Asks /academy/api/me.php who is signed in, then fills the Academy bar's
 * account slot and turns course cards and enrol panels into "continue
 * learning" for courses the student already has. Without JS, or when signed
 * out, the pages simply stay as served.
 */
(function () {
    "use strict";

    var slot = document.querySelector('[data-academy-account][data-state="unknown"]');
    if (!slot || !window.fetch) return;

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text) node.textContent = text;
        return node;
    }

    function bar(percent, label) {
        var wrap = el("div", "progress");
        wrap.setAttribute("role", "progressbar");
        wrap.setAttribute("aria-label", label);
        wrap.setAttribute("aria-valuemin", "0");
        wrap.setAttribute("aria-valuemax", "100");
        wrap.setAttribute("aria-valuenow", String(percent));
        var fill = el("span");
        fill.style.width = percent + "%";
        wrap.appendChild(fill);
        return wrap;
    }

    function action(state) {
        if (state.complete) return "Revisit the course";
        return state.started ? "Continue learning" : "Start learning";
    }

    function summary(state) {
        if (!state.total) return "Enrolled. Lessons are being prepared.";
        if (state.complete) return "Course complete";
        return state.done + " of " + state.total + " lessons complete";
    }

    function account(me) {
        slot.textContent = "";
        if (me.admin) {
            var admin = el("a", "academy-bar__admin", "Admin");
            admin.href = "/academy/admin/";
            slot.appendChild(admin);
        }
        var link = el("a", "academy-avatar");
        link.href = "/academy/account.php";
        var initials = el("span", "academy-avatar__initials", me.initials || "S");
        initials.setAttribute("aria-hidden", "true");
        var name = el("span", "academy-avatar__name");
        name.appendChild(el("span", "visually-hidden", "Your account: "));
        name.appendChild(document.createTextNode(me.first_name || "Account"));
        link.appendChild(initials);
        link.appendChild(name);
        slot.appendChild(link);
        slot.setAttribute("data-state", "signed-in");
    }

    function cards(courses) {
        document.querySelectorAll("[data-course-card]").forEach(function (card) {
            var state = courses[card.getAttribute("data-course-card")];
            if (!state) return;
            card.classList.add("is-enrolled");
            var status = card.querySelector("[data-course-status]");
            if (status) status.textContent = state.complete ? "Completed" : "Enrolled";
            var box = card.querySelector("[data-course-progress]");
            if (box) {
                box.textContent = "";
                box.appendChild(bar(state.percent, "Your progress"));
                box.appendChild(el("span", "", summary(state)));
                box.hidden = false;
            }
            var cta = card.querySelector(".course-card__cta");
            if (cta && cta.firstChild) cta.firstChild.textContent = action(state) + " ";
            var link = card.querySelector(".course-card__link");
            if (link && state.url) link.href = state.url;
        });
    }

    function enrol(courses) {
        document.querySelectorAll("[data-enrol]").forEach(function (panel) {
            var state = courses[panel.getAttribute("data-enrol")];
            if (!state) return;
            panel.querySelectorAll("[data-enrol-guest]").forEach(function (n) { n.hidden = true; });
            panel.querySelectorAll("[data-enrol-member]").forEach(function (n) { n.hidden = false; });
            panel.querySelectorAll("[data-enrol-summary]").forEach(function (n) { n.textContent = summary(state); });
            panel.querySelectorAll("[data-enrol-bar]").forEach(function (n) {
                n.textContent = "";
                n.appendChild(bar(state.percent, "Your progress"));
            });
            panel.querySelectorAll("[data-enrol-continue]").forEach(function (n) {
                n.href = state.url;
                n.textContent = action(state);
            });
        });
    }

    fetch("/academy/api/me.php", { credentials: "same-origin", headers: { Accept: "application/json" } })
        .then(function (response) { return response.ok ? response.json() : null; })
        .then(function (me) {
            if (!me || !me.signed_in) return;
            account(me);
            var courses = me.courses || {};
            cards(courses);
            enrol(courses);
        })
        .catch(function () { /* stay signed-out looking; links still work */ });
})();
