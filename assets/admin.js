/**
 * Zoe AI Bot — Admin JS
 * Handles: Test API Key, Save & Index progress, Select All
 */
(function () {
    "use strict";

    var api   = (window.zoeaibotAdmin && window.zoeaibotAdmin.restUrl) ? window.zoeaibotAdmin.restUrl : "";
    var nonce = (window.zoeaibotAdmin && window.zoeaibotAdmin.nonce)   ? window.zoeaibotAdmin.nonce   : "";

    function apiHeaders() {
        return { "Content-Type": "application/json", "X-WP-Nonce": nonce };
    }

    document.addEventListener("DOMContentLoaded", function () {
        initSelectAll();
        initTestKey();
        initIndexBtn();
    });

    // ── Select All ────────────────────────────────────────────────────────────
    function initSelectAll() {
        var sel  = document.getElementById("zoeaibot-select-all");
        var cnt  = document.getElementById("zoeaibot-selected-count");
        var list = document.getElementById("zoeaibot-page-list");
        if (!sel || !list) return;

        function upd() {
            var cbs   = list.querySelectorAll(".zoeaibot-page-cb");
            var checked = list.querySelectorAll(".zoeaibot-page-cb:checked").length;
            if (cnt) cnt.textContent = checked + " of " + cbs.length + " selected";
            sel.indeterminate = (checked > 0 && checked < cbs.length);
            sel.checked = (cbs.length > 0 && checked === cbs.length);
        }

        sel.addEventListener("change", function () {
            list.querySelectorAll(".zoeaibot-page-cb").forEach(function (c) {
                c.checked = sel.checked;
            });
            upd();
        });

        list.addEventListener("change", function (e) {
            if (e.target && e.target.classList.contains("zoeaibot-page-cb")) upd();
        });
    }

    // ── Test API Key ──────────────────────────────────────────────────────────
    function initTestKey() {
        var btn = document.getElementById("zoeaibot-test-key");
        var res = document.getElementById("zoeaibot-test-result");
        if (!btn) return;

        btn.addEventListener("click", function () {
            btn.disabled = true;
            if (res) { res.textContent = "Testing connection…"; res.style.color = "#646970"; }

            fetch(api + "/test-key", {
                method: "POST",
                headers: apiHeaders(),
                credentials: "same-origin"
            })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (res) {
                    res.innerHTML = d.ok ? d.message : "❌ " + escHtml(d.message || "Unknown error.");
                    res.style.color = d.ok ? "#1a9d54" : "#d63638";
                }
            })
            .catch(function (err) {
                if (res) { res.textContent = "❌ Request failed. Check browser console."; res.style.color = "#d63638"; }
            })
            .finally(function () { btn.disabled = false; });
        });
    }

    // ── Save & Index ──────────────────────────────────────────────────────────
    function initIndexBtn() {
        var indexBtn  = document.getElementById("zoeaibot-index-btn");
        var prog      = document.getElementById("zoeaibot-progress");
        var progMsg   = document.getElementById("zoeaibot-progress-msg");
        var progBar   = document.getElementById("zoeaibot-progress-bar");
        var spinner   = document.getElementById("zoeaibot-spinner");
        var pollTimer = null;

        if (!indexBtn) return;

        function setBar(pct, color) {
            if (!progBar) return;
            progBar.style.width = pct + "%";
            if (color) progBar.style.background = color;
        }

        function pollProgress() {
            fetch(api + "/index-progress", {
                headers: { "X-WP-Nonce": nonce },
                credentials: "same-origin"
            })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d) return;
                if (progMsg) progMsg.textContent = d.message || "Working…";
                if (d.total > 0) setBar(Math.round((d.done / d.total) * 100));

                if (d.status === "done" || d.status === "error") {
                    clearInterval(pollTimer);
                    if (spinner) spinner.style.animationPlayState = "paused";
                    if (d.status === "done") {
                        setBar(100, "#1a9d54");
                        setTimeout(function () { window.location.reload(); }, 1200);
                    } else {
                        setBar(100, "#d63638");
                        indexBtn.disabled = false;
                        indexBtn.textContent = "⚡ Save & Index now";
                    }
                }
            })
            .catch(function () {});
        }

        indexBtn.addEventListener("click", function () {
            indexBtn.disabled = true;
            indexBtn.textContent = "💾 Saving…";
            if (prog)    prog.style.display = "block";
            if (progMsg) progMsg.textContent = "Saving selection…";
            setBar(0);
            if (progBar) progBar.style.background = "#2271b1";
            if (spinner) spinner.style.animationPlayState = "running";

            // Step 1 — save form via standard POST with credentials
            var form = document.getElementById("zoeaibot-page-form");
            if (!form) {
                if (progMsg) progMsg.textContent = "❌ Form not found.";
                indexBtn.disabled = false;
                return;
            }

            // Use XMLHttpRequest so credentials (cookies) are always sent
            var xhr = new XMLHttpRequest();
            xhr.open("POST", form.action, true);
            xhr.withCredentials = true;
            xhr.onloadend = function () {
                // Step 2 — fire the indexer regardless of save response
                indexBtn.textContent = "⏳ Indexing…";
                if (progMsg) progMsg.textContent = "Starting indexing…";
                pollTimer = setInterval(pollProgress, 1200);

                fetch(api + "/index-async", {
                    method: "POST",
                    headers: apiHeaders(),
                    credentials: "same-origin"
                })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    clearInterval(pollTimer);
                    if (d.ok) {
                        if (progMsg) progMsg.textContent = "✅ " + (d.message || "Done!");
                        setBar(100, "#1a9d54");
                        if (spinner) spinner.style.animationPlayState = "paused";
                        setTimeout(function () { window.location.reload(); }, 1200);
                    } else {
                        clearInterval(pollTimer);
                        if (progMsg) progMsg.textContent = "❌ " + (d.message || "Indexing failed.");
                        setBar(100, "#d63638");
                        if (spinner) spinner.style.animationPlayState = "paused";
                        indexBtn.disabled = false;
                        indexBtn.textContent = "⚡ Save & Index now";
                    }
                })
                .catch(function () {
                    clearInterval(pollTimer);
                    if (progMsg) progMsg.textContent = "❌ Network error. Please try again.";
                    setBar(100, "#d63638");
                    if (spinner) spinner.style.animationPlayState = "paused";
                    indexBtn.disabled = false;
                    indexBtn.textContent = "⚡ Save & Index now";
                });
            };
            xhr.send(new FormData(form));
        });
    }

    function escHtml(str) {
        return String(str)
            .replace(/&/g, "&amp;").replace(/</g, "&lt;")
            .replace(/>/g, "&gt;").replace(/"/g, "&quot;");
    }

})();
