/*
 * Ostento Academy, public pages.
 * 1. Course search and category tabs on the Academy home (filters the cards
 *    already on the page; without JS the search simply jumps to the list).
 * 2. "Expand all sections" in a course's content list.
 * 3. Signed-in state: asks /academy/api/me.php who is signed in, then fills
 *    the Academy bar's account slot and turns course cards and enrol panels
 *    into "continue learning" for courses the student already has.
 */
(function () {
    "use strict";

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text) node.textContent = text;
        return node;
    }

    /* ---------- 1. Catalogue search and category tabs ---------- */
    var cards = Array.prototype.slice.call(document.querySelectorAll("#courses [data-course-card]"));
    var form = document.querySelector("[data-course-search]");
    var input = form ? form.querySelector("input[type=search]") : null;
    var tabs = document.querySelector("[data-catalogue-tabs]");
    var status = document.querySelector("[data-catalogue-status]");
    var category = "";

    function apply() {
        var query = input ? input.value.trim().toLowerCase() : "";
        var words = query.split(/\s+/).filter(Boolean);
        var shown = 0;
        cards.forEach(function (card) {
            var text = card.getAttribute("data-search") || "";
            var match = (!category || card.getAttribute("data-category") === category)
                && words.every(function (w) { return text.indexOf(w) !== -1; });
            card.hidden = !match;
            if (match) shown++;
        });
        if (tabs) {
            tabs.querySelectorAll("[data-filter]").forEach(function (b) {
                b.setAttribute("aria-pressed", String(b.getAttribute("data-filter") === category));
            });
        }
        if (!status) return;
        status.textContent = "";
        if (!query && !category) return;
        if (shown) {
            status.appendChild(document.createTextNode(shown + (shown === 1 ? " course" : " courses") + (query ? " for “" + query + "”" : "") + ". "));
        } else {
            status.appendChild(document.createTextNode("No course matches" + (query ? " “" + query + "”" : " that category") + " yet. "));
        }
        var clear = el("button", "btn-text", "Show all courses");
        clear.type = "button";
        clear.addEventListener("click", function () {
            category = "";
            if (input) input.value = "";
            apply();
        });
        status.appendChild(clear);
    }

    function toCourses() {
        var target = document.getElementById("courses");
        if (target) target.scrollIntoView({ behavior: "smooth", block: "start" });
    }

    if (cards.length) {
        if (tabs) {
            tabs.hidden = false;
            tabs.addEventListener("click", function (event) {
                var button = event.target.closest("[data-filter]");
                if (!button) return;
                category = button.getAttribute("data-filter");
                apply();
            });
        }
        if (form && input) {
            form.addEventListener("submit", function (event) {
                event.preventDefault();
                apply();
                toCourses();
            });
            input.addEventListener("input", apply);
            var initial = new URLSearchParams(window.location.search).get("q");
            if (initial) {
                input.value = initial;
                apply();
            }
        }
        document.querySelectorAll("[data-filter-link]").forEach(function (link) {
            link.addEventListener("click", function (event) {
                event.preventDefault();
                category = link.getAttribute("data-filter-link");
                if (input) input.value = "";
                apply();
                toCourses();
            });
        });
    }

    /* ---------- 2. Expand all course sections ---------- */
    var expand = document.querySelector("[data-expand-all]");
    if (expand) {
        var sections = Array.prototype.slice.call(document.querySelectorAll(".content-section"));
        expand.hidden = sections.length < 2;
        expand.addEventListener("click", function () {
            var open = !sections.every(function (s) { return s.open; });
            sections.forEach(function (s) { s.open = open; });
            expand.textContent = open ? "Collapse all sections" : "Expand all sections";
        });
    }

    /* ---------- 3. Signed-in state ---------- */
    var slot = document.querySelector('[data-academy-account][data-state="unknown"]');
    if (!slot || !window.fetch) return;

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
            var admin = el("a", "academy-bar__admin", "Admin console");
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

    function enrolledCards(courses) {
        document.querySelectorAll("[data-course-card]").forEach(function (card) {
            var state = courses[card.getAttribute("data-course-card")];
            if (!state) return;
            card.classList.add("is-enrolled");
            var price = card.querySelector("[data-course-status]");
            if (price) price.textContent = state.complete ? "Completed" : action(state);
            var box = card.querySelector("[data-course-progress]");
            if (box) {
                box.textContent = "";
                box.appendChild(bar(state.percent, "Your progress"));
                box.appendChild(el("span", "", summary(state)));
                box.hidden = false;
            }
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
            enrolledCards(courses);
            enrol(courses);
        })
        .catch(function () { /* stay signed-out looking; links still work */ });
})();
