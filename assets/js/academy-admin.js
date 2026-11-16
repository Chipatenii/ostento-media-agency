/* =========================================================
   Ostento Academy - admin console
   Lesson video upload: asks the site for a one-time Cloudflare
   Stream address, then sends the file straight to Stream with a
   progress bar. Stream tells the site when the video is ready.
   ========================================================= */
(function () {
    "use strict";
    var form = document.querySelector("[data-video-upload]");
    if (!form) { return; }
    var input = form.querySelector('input[type="file"]');
    var button = form.querySelector('button[type="submit"]');
    var bar = form.querySelector("progress");
    var status = form.querySelector("[data-video-status]");
    var MAX_BYTES = 200 * 1024 * 1024;

    function say(text, isError) {
        status.textContent = text;
        status.hidden = !text;
        status.classList.toggle("form-message--error", !!isError);
    }

    form.addEventListener("submit", function (event) {
        event.preventDefault();
        var file = input.files && input.files[0];
        if (!file) { input.reportValidity(); return; }
        if (file.size > MAX_BYTES) { say("This file is larger than 200 MB. Export a smaller version and try again.", true); return; }
        button.disabled = true;
        say("Preparing the upload…");
        fetch("/academy/admin/video-upload.php", {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({ lesson_id: form.getAttribute("data-lesson"), csrf: form.getAttribute("data-csrf") })
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (!response.ok || !data.upload_url) { throw new Error(data.error || "The upload could not start."); }
                return data.upload_url;
            });
        }).then(function (url) {
            return new Promise(function (resolve, reject) {
                var body = new FormData();
                body.append("file", file);
                var xhr = new XMLHttpRequest();
                xhr.open("POST", url);
                xhr.upload.addEventListener("progress", function (e) {
                    if (e.lengthComputable) { bar.hidden = false; bar.value = Math.round(e.loaded / e.total * 100); }
                });
                xhr.addEventListener("load", function () {
                    if (xhr.status >= 200 && xhr.status < 300) { resolve(); } else { reject(new Error("Cloudflare did not accept the file.")); }
                });
                xhr.addEventListener("error", function () { reject(new Error("The upload was interrupted. Check your connection and try again.")); });
                say("Uploading… keep this page open.");
                xhr.send(body);
            });
        }).then(function () {
            bar.value = 100;
            say("Uploaded. Cloudflare is preparing the video; it appears in the lesson within a few minutes.");
            input.value = "";
        }).catch(function (error) {
            say(error.message, true);
        }).then(function () {
            button.disabled = false;
        });
    });
})();
