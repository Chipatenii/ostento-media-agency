/* =========================================================
   Ostento Academy - payments (checkout.php, billing.php)
   Starts a payment, sends card payments to Lipila's page, and
   follows a mobile money payment until Lipila confirms it.
   The server settles only on Lipila's own status answer.
   ========================================================= */
(function () {
    "use strict";
    var API = "/academy/api/payments.php";

    function call(body) {
        return fetch(API, {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify(body)
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (!response.ok && response.status !== 202) { throw new Error(data.error || "Please try again."); }
                return data;
            });
        });
    }

    function say(box, text, isError) {
        if (!box) { return; }
        box.textContent = text;
        box.hidden = !text;
        box.classList.toggle("form-message--error", !!isError);
    }

    /* Ask about one payment every few seconds, for up to two minutes. */
    function follow(id, box, tries) {
        call({ action: "status", id: id }).then(function (data) {
            if (data.status === "successful") {
                say(box, "Payment confirmed. Your access is ready.");
                window.setTimeout(function () { window.location.assign("/academy/dashboard.php"); }, 1500);
            } else if (data.status === "failed") {
                say(box, "The payment did not go through. No access was added. You can try again.", true);
            } else if (data.redirectUrl && tries === 0) {
                window.location.assign(data.redirectUrl);
            } else if (tries < 24) {
                say(box, "Waiting for confirmation. Approve the prompt on your phone if you have not yet.");
                window.setTimeout(function () { follow(id, box, tries + 1); }, 5000);
            } else {
                say(box, "Still waiting. Check this payment under Membership and billing before trying again.");
            }
        }).catch(function (error) { say(box, error.message, true); });
    }

    Array.prototype.forEach.call(document.querySelectorAll("[data-payment-form]"), function (form) {
        var card = form.querySelector("[data-card-fields]");
        var box = form.querySelector("[data-pay-status]");
        var button = form.querySelector('button[type="submit"]');
        form.addEventListener("change", function () {
            var isCard = form.querySelector('[name="method"]:checked').value === "card";
            card.hidden = !isCard;
            Array.prototype.forEach.call(card.querySelectorAll("input"), function (input) { input.required = isCard; });
        });
        form.addEventListener("submit", function (event) {
            event.preventDefault();
            if (!form.reportValidity()) { return; }
            var value = function (name) { var el = form.querySelector('[name="' + name + '"]'); return el ? el.value : ""; };
            var method = form.querySelector('[name="method"]:checked').value;
            button.disabled = true;
            say(box, "Starting your payment…");
            call({
                action: "start", kind: form.getAttribute("data-kind"), id: form.getAttribute("data-id"),
                amountMinor: parseInt(form.getAttribute("data-amount"), 10), method: method,
                phone: value("phone"), city: value("city"), address: value("address"), zip: value("zip")
            }).then(function (data) {
                if (data.redirectUrl) { window.location.assign(data.redirectUrl); return; }
                if (data.message) { say(box, data.message); }
                if (data.id) { follow(data.id, box, 1); }
            }).catch(function (error) {
                say(box, error.message, true);
                button.disabled = false;
            });
        });
    });

    var returning = document.querySelector("[data-payment-status]");
    if (returning) { follow(returning.getAttribute("data-id"), returning.querySelector("[data-pay-status]"), 1); }

    document.addEventListener("click", function (event) {
        var check = event.target.closest("[data-check-payment]");
        if (check) {
            check.disabled = true;
            call({ action: "status", id: check.getAttribute("data-check-payment") })
                .then(function () { window.location.reload(); })
                .catch(function (error) { check.textContent = error.message; });
            return;
        }
        var cancel = event.target.closest("[data-cancel-membership]");
        if (cancel) {
            cancel.disabled = true;
            call({ action: "cancel", id: cancel.getAttribute("data-cancel-membership"), cancel: cancel.getAttribute("data-cancel") === "true" })
                .then(function () { window.location.reload(); })
                .catch(function (error) { cancel.textContent = error.message; cancel.disabled = false; });
        }
    });
})();
