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
        clearStaleProgress();
    });

    // If the last run ended in error/idle/done, clear the transient so the
    // red bar doesn't persist across page reloads.
    function clearStaleProgress() {
        if (!api) return;
        fetch(api + "/index-progress", {
            headers: { "X-WP-Nonce": nonce },
            credentials: "same-origin"
        })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            if (d && (d.status === "error" || d.status === "idle" || d.status === "done")) {
                var prog = document.getElementById("zoeaibot-progress");
                if (prog) prog.style.display = "none";
                // Clear the PHP transient
                fetch(api + "/clear-progress", {
                    method: "POST",
                    headers: { "X-WP-Nonce": nonce },
                    credentials: "same-origin"
                }).catch(function () {});
            }
        })
        .catch(function () {});
    }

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
                // Use pct if available, otherwise calculate from done/total
                var pct = 0;
                if (d.pct !== undefined) {
                    pct = d.pct;
                } else if (d.total > 0) {
                    pct = Math.round((d.done / d.total) * 100);
                }
                setBar(pct);

                if (d.status === "done") {
                    clearInterval(pollTimer);
                    if (spinner) spinner.style.animationPlayState = "paused";
                    setBar(100, "#1a9d54");
                    setTimeout(function () { window.location.reload(); }, 1500);
                } else if (d.status === "error") {
                    clearInterval(pollTimer);
                    if (spinner) spinner.style.animationPlayState = "paused";
                    setBar(pct || 100, "#d63638");
                    indexBtn.disabled = false;
                    indexBtn.textContent = "⚡ Save & Index now";
                }
                // if status === "running" or "idle", keep polling
            })
            .catch(function () {});
        }

        indexBtn.addEventListener("click", function () {
            indexBtn.disabled = true;
            indexBtn.textContent = "💾 Saving…";
            if (prog)    prog.style.display = "block";
            if (progMsg) progMsg.textContent = "Saving your selection…";
            setBar(0);
            if (progBar) progBar.style.background = "#2271b1";
            if (spinner) spinner.style.animationPlayState = "running";

            // Collect selected post IDs from the form
            var form = document.getElementById("zoeaibot-page-form");
            if (!form) {
                if (progMsg) progMsg.textContent = "❌ Form not found.";
                indexBtn.disabled = false;
                return;
            }

            var selectedIds = [];
            form.querySelectorAll(".zoeaibot-page-cb:checked").forEach(function (cb) {
                selectedIds.push(parseInt(cb.value, 10));
            });

            var selectedTypes = [];
            form.querySelectorAll(".zoeaibot-type-cb:checked").forEach(function (cb) {
                selectedTypes.push(cb.value);
            });

            // Step 1 — save selection via our own REST endpoint (guaranteed DB write)
            fetch(api + "/save-selection", {
                method: "POST",
                headers: apiHeaders(),
                credentials: "same-origin",
                body: JSON.stringify({ post_ids: selectedIds, post_types: selectedTypes })
            })
            .then(function (r) { return r.json(); })
            .then(function (saveResult) {
                if (!saveResult.ok) {
                    throw new Error("Save failed");
                }
                if (progMsg) progMsg.textContent = "Saved " + saveResult.saved_ids + " pages. Starting indexing…";

                if (saveResult.saved_ids === 0) {
                    if (progMsg) progMsg.textContent = "❌ No pages selected. Please check at least one page.";
                    setBar(100, "#d63638");
                    if (spinner) spinner.style.animationPlayState = "paused";
                    indexBtn.disabled = false;
                    indexBtn.textContent = "⚡ Save & Index now";
                    return;
                }

                // Step 2 — enqueue index (selection is now confirmed in DB)
                indexBtn.textContent = "⏳ Indexing…";
                return fetch(api + "/index-async", {
                    method: "POST",
                    headers: apiHeaders(),
                    credentials: "same-origin"
                }).then(function (r) { return r.json(); });
            })
            .then(function (d) {
                if (!d || !d.ok) {
                    if (progMsg) progMsg.textContent = "❌ " + ((d && d.message) || "Failed to start indexing.");
                    setBar(100, "#d63638");
                    if (spinner) spinner.style.animationPlayState = "paused";
                    indexBtn.disabled = false;
                    indexBtn.textContent = "⚡ Save & Index now";
                    return;
                }
                // Queued — start polling
                if (progMsg) progMsg.textContent = d.message || "Indexing " + d.queued + " pages in background…";
                pollTimer = setInterval(pollProgress, 2000);
            })
            .catch(function (err) {
                if (progMsg) progMsg.textContent = "❌ Error: " + (err && err.message ? err.message : "Please try again.");
                setBar(100, "#d63638");
                if (spinner) spinner.style.animationPlayState = "paused";
                indexBtn.disabled = false;
                indexBtn.textContent = "⚡ Save & Index now";
            });
        });
    }

    function escHtml(str) {
        return String(str)
            .replace(/&/g, "&amp;").replace(/</g, "&lt;")
            .replace(/>/g, "&gt;").replace(/"/g, "&quot;");
    }

})();
