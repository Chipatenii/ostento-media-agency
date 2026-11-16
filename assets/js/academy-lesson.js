/* =========================================================
   Ostento Academy - enrolled lesson (academy/learn.php)
   Saves the Practise checklist a moment after each tick, so a
   half-finished exercise survives closing the page. Completing
   the lesson is the form's own submit, which works without this.
   ========================================================= */
(function () {
    "use strict";

    /* ---------- Lesson video ----------
       The server signs a two-hour player address only after the database
       has confirmed this student's access; it is renewed before it ends. */
    var video = document.querySelector("[data-video-lesson]");
    if (video) {
        var status = video.querySelector(".lesson-video__status");
        var load = function () {
            fetch("/academy/api/playback.php", {
                method: "POST",
                credentials: "same-origin",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({ lesson_id: video.getAttribute("data-video-lesson") })
            }).then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    if (!response.ok || !data.embed_url) {
                        throw new Error(data.error || "This video could not be loaded.");
                    }
                    var frame = video.querySelector("iframe") || document.createElement("iframe");
                    frame.title = "Lesson video";
                    frame.allow = "accelerometer; gyroscope; encrypted-media; picture-in-picture";
                    frame.allowFullscreen = true;
                    frame.src = data.embed_url;
                    if (!frame.parentNode) { video.appendChild(frame); }
                    if (status) { status.hidden = true; }
                    video.classList.add("is-ready");
                    if (data.expires_in > 120) { window.setTimeout(load, (data.expires_in - 60) * 1000); }
                });
            }).catch(function (error) {
                if (status) { status.textContent = error.message; status.hidden = false; }
            });
        };
        load();
    }

    var form = document.querySelector("form.lesson-complete[data-lesson]");
    if (!form) { return; }
    var boxes = Array.prototype.slice.call(form.querySelectorAll('.lesson-checks input[type="checkbox"]'));
    if (!boxes.length || boxes[0].disabled) { return; }
    var timer = null;
    form.addEventListener("change", function () {
        window.clearTimeout(timer);
        timer = window.setTimeout(function () {
            fetch("/academy/api/progress.php", {
                method: "POST",
                credentials: "same-origin",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({
                    lesson_id: form.getAttribute("data-lesson"),
                    checklist_done: boxes.map(function (box) { return box.checked; })
                })
            }).catch(function () { /* the lesson still works; the next tick retries */ });
        }, 600);
    });
})();
