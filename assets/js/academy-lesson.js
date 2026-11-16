/* =========================================================
   Ostento Academy - enrolled lesson (academy/learn.php)
   Saves the Practise checklist a moment after each tick, so a
   half-finished exercise survives closing the page. Completing
   the lesson is the form's own submit, which works without this.
   ========================================================= */
(function () {
    "use strict";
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
