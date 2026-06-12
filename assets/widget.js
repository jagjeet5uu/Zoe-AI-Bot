/**
 * Zoe AI Bot — Frontend widget
 * Soft-modern UI. Optimised for snappy perceived performance.
 *
 * Key perf choices:
 *  - Debounced localStorage writes (no write storms)
 *  - rAF-batched autoscroll (no layout thrash)
 *  - Word-chunked reveal (fast; respects prefers-reduced-motion)
 *  - Single delegated style injection, no per-message reflows
 */
(function () {
  "use strict";

  var cfg         = window.ZOEAIBOT_CONFIG || {};
  var restBase    = cfg.restBase    || "/wp-json/zoeaibot/v1";
  var nonce       = cfg.nonce       || "";
  var brand       = cfg.brand       || "Assistant";
  var logoUrl     = cfg.logoUrl     || "";
  var chatIconUrl = cfg.chatIconUrl || "";
  var ctaText     = cfg.ctaText     || "Leave your details and we'll get back to you.";
  var theme       = cfg.theme       || "light";

  // Common headers for all API requests
  function apiHeaders() {
    var h = { "Content-Type": "application/json" };
    if (nonce) h["X-WP-Nonce"] = nonce;
    return h;
  }

  var REDUCED_MOTION = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;

  var STORAGE_KEY = "zoeaibot_chat_state_v2";
  var MAX_HISTORY = 30;
  var TTL_MS      = 7 * 24 * 60 * 60 * 1000;

  var state = { history: [], leadShown: false, suggestionsHidden: false, sessionId: "" };

  function makeSessionId() {
    return "s_" + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
  }

  // ── State persistence (debounced) ────────────────────────────────────────
  var saveTimer = null;
  function loadState() {
    try {
      var raw = window.localStorage ? localStorage.getItem(STORAGE_KEY) : null;
      if (!raw) return null;
      var obj = JSON.parse(raw);
      if (!obj || typeof obj !== "object") return null;
      if (obj.ts && Date.now() - obj.ts > TTL_MS) { localStorage.removeItem(STORAGE_KEY); return null; }
      if (Array.isArray(obj.history)) obj.history = obj.history.slice(-MAX_HISTORY);
      return obj;
    } catch (e) { return null; }
  }
  function saveState() {
    if (saveTimer) clearTimeout(saveTimer);
    saveTimer = setTimeout(function () {
      try {
        if (!window.localStorage) return;
        var next = {
          history: state.history.slice(-MAX_HISTORY),
          leadShown: state.leadShown,
          suggestionsHidden: state.suggestionsHidden,
          sessionId: state.sessionId,
          ts: Date.now()
        };
        localStorage.setItem(STORAGE_KEY, JSON.stringify(next));
      } catch (e) {}
    }, 250);
  }
  function clearState() {
    try { if (window.localStorage) localStorage.removeItem(STORAGE_KEY); } catch (e) {}
  }

  var restored = loadState();
  if (restored) {
    if (Array.isArray(restored.history)) state.history = restored.history;
    if (typeof restored.leadShown === "boolean") state.leadShown = restored.leadShown;
    if (typeof restored.suggestionsHidden === "boolean") state.suggestionsHidden = restored.suggestionsHidden;
    if (typeof restored.sessionId === "string" && restored.sessionId) state.sessionId = restored.sessionId;
  }
  if (!state.sessionId) state.sessionId = makeSessionId();

  var welcomeText = "Hi! I can help you with questions about " + brand + ". What would you like to know?";

  // Drop a stale stored welcome (older versions saved it into history)
  while (state.history.length && state.history[0].role === "assistant" && state.history[0].content === welcomeText) {
    state.history.shift();
  }

  var SUGGESTED = [
    "What services do you offer?",
    "How can I get a quote?",
    "How do I contact your team?"
  ];

  // ── Tiny DOM helper ──────────────────────────────────────────────────────
  function el(tag, attrs, kids) {
    var e = document.createElement(tag);
    if (attrs) for (var k in attrs) {
      if (!Object.prototype.hasOwnProperty.call(attrs, k)) continue;
      var v = attrs[k];
      if (k === "class") e.className = v;
      else if (k === "html") e.innerHTML = v;
      else if (k === "text") e.textContent = v;
      else e.setAttribute(k, v);
    }
    if (kids) for (var i = 0; i < kids.length; i++) {
      var c = kids[i];
      if (c == null) continue;
      e.appendChild(typeof c === "string" ? document.createTextNode(c) : c);
    }
    return e;
  }

  function avatarEl() {
    if (logoUrl) return el("img", { class: "zoeaibot-av-img", src: logoUrl, alt: brand });
    return el("div", { class: "zoeaibot-av-fallback", text: brand.charAt(0).toUpperCase() });
  }

  // ── rAF-batched autoscroll ───────────────────────────────────────────────
  var scrollPending = false, bodyRef = null;
  function scrollToBottom() {
    if (!bodyRef || scrollPending) return;
    scrollPending = true;
    requestAnimationFrame(function () {
      bodyRef.scrollTop = bodyRef.scrollHeight;
      scrollPending = false;
    });
  }

  function ensureUI() {
    if (document.getElementById("zoeaibot-root")) return;

    var root    = el("div", { id: "zoeaibot-root", class: "zoeaibot-root " + theme });
    var overlay = el("div", { class: "zoeaibot-overlay", "aria-hidden": "true" });

    // Floating button
    var fab = el("button", { class: "zoeaibot-fab", type: "button", "aria-label": brand + " chat" });
    if (chatIconUrl) {
      var fimg = el("img", { class: "zoeaibot-fab-img", src: chatIconUrl, alt: "" });
      fimg.addEventListener("error", function () {
        fimg.remove();
        fab.appendChild(chatGlyph());
      });
      fab.appendChild(fimg);
    } else {
      fab.appendChild(chatGlyph());
    }

    var panel = el("div", { class: "zoeaibot-panel", role: "dialog", "aria-label": brand + " chat", "aria-hidden": "true" });

    // Header
    var brandmark = el("div", { class: "zoeaibot-brandmark" }, [
      logoUrl ? el("img", { class: "zoeaibot-logo", src: logoUrl, alt: brand }) : el("span", { class: "zoeaibot-logo-fb", text: brand.charAt(0).toUpperCase() })
    ]);
    var headerLeft = el("div", { class: "zoeaibot-h-left" }, [
      brandmark,
      el("div", { class: "zoeaibot-h-titles" }, [
        el("div", { class: "zoeaibot-title", text: brand }),
        el("div", { class: "zoeaibot-status" }, [ el("span", { class: "zoeaibot-status-dot" }), "Online" ])
      ])
    ]);
    var resetBtn = el("button", { class: "zoeaibot-icon-btn zoeaibot-reset", type: "button", title: "New chat", "aria-label": "New chat" }, [refreshGlyph()]);
    var closeBtn = el("button", { class: "zoeaibot-icon-btn zoeaibot-close", type: "button", title: "Close", "aria-label": "Close" }, [closeGlyph()]);
    var header = el("div", { class: "zoeaibot-header" }, [ headerLeft, el("div", { class: "zoeaibot-h-actions" }, [resetBtn, closeBtn]) ]);

    // Body
    var body = el("div", { class: "zoeaibot-body" });
    bodyRef = body;

    // Footer
    var input = el("textarea", { class: "zoeaibot-input", rows: "1", placeholder: "Type your message…", "aria-label": "Message" });
    var send  = el("button", { class: "zoeaibot-send", type: "button", "aria-label": "Send", disabled: "disabled" }, [sendGlyph()]);
    var footer = el("div", { class: "zoeaibot-footer" }, [
      el("div", { class: "zoeaibot-input-wrap" }, [ input, send ])
    ]);

    panel.appendChild(header);
    panel.appendChild(body);
    panel.appendChild(footer);
    root.appendChild(overlay);
    root.appendChild(fab);
    root.appendChild(panel);
    document.body.appendChild(root);

    // ── Render initial content ──
    var suggestionsWrap = null;
    function renderSuggestions() {
      if (!SUGGESTED.length) return;
      suggestionsWrap = el("div", { class: "zoeaibot-suggest" });
      SUGGESTED.forEach(function (q) {
        var chip = el("button", { class: "zoeaibot-chip", type: "button", text: q });
        chip.addEventListener("click", function () { input.value = q; syncSendState(); doSend(); });
        suggestionsWrap.appendChild(chip);
      });
      body.appendChild(suggestionsWrap);
    }

    function renderMessage(role, text, animate, question) {
      var msg = el("div", { class: "zoeaibot-msg " + role });
      var rowKids = [];
      if (role === "assistant") rowKids.push(el("div", { class: "zoeaibot-av" }, [avatarEl()]));
      var bubble = el("div", { class: "zoeaibot-bubble" });
      rowKids.push(bubble);
      msg.appendChild(el("div", { class: "zoeaibot-row" }, rowKids));
      body.appendChild(msg);

      function afterRender() {
        if (role === "assistant" && question) attachFeedback(msg, question, text);
        scrollToBottom();
      }

      if (animate && !REDUCED_MOTION) revealText(bubble, text, afterRender);
      else { bubble.textContent = text; afterRender(); }

      scrollToBottom();
      return bubble;
    }

    // Build a 👍/👎 row under an assistant answer.
    function attachFeedback(msgEl, question, answer) {
      var wrap = el("div", { class: "zoeaibot-fb" });
      var up   = el("button", { class: "zoeaibot-fb-btn", type: "button", title: "Helpful", "aria-label": "Helpful" }, [thumbGlyph(false)]);
      var down = el("button", { class: "zoeaibot-fb-btn", type: "button", title: "Not helpful", "aria-label": "Not helpful" }, [thumbGlyph(true)]);
      var note = el("span", { class: "zoeaibot-fb-note" });

      function vote(rating, btn) {
        if (wrap.getAttribute("data-done")) return;
        wrap.setAttribute("data-done", "1");
        btn.classList.add("active");
        up.disabled = true; down.disabled = true;
        note.textContent = "Thanks for the feedback!";
        sendFeedback(rating, question, answer);
      }
      up.addEventListener("click", function () { vote(1, up); });
      down.addEventListener("click", function () { vote(-1, down); });

      wrap.appendChild(up);
      wrap.appendChild(down);
      wrap.appendChild(note);
      msgEl.appendChild(wrap);
    }

    function sendFeedback(rating, question, answer) {
      try {
        fetch(restBase + "/feedback", {
          method: "POST",
          headers: apiHeaders(),
          body: JSON.stringify({
            rating: rating,
            question: question,
            answer: answer,
            session_id: state.sessionId,
            page_url: window.location.href
          })
        }).catch(function () {});
      } catch (e) {}
    }

    if (state.history.length) {
      state.history.forEach(function (h) { renderMessage(h.role, h.content, false); });
      if (!state.suggestionsHidden) renderSuggestions();
    } else {
      renderMessage("assistant", welcomeText, false);
      renderSuggestions();
    }

    // ── Open / close ──
    function toggle(open) {
      panel.classList.toggle("open", open);
      overlay.classList.toggle("open", open);
      fab.classList.toggle("open", open);
      overlay.setAttribute("aria-hidden", open ? "false" : "true");
      panel.setAttribute("aria-hidden", open ? "false" : "true");
      document.body.classList.toggle("zoeaibot-lock", open);
      if (open) {
        scrollToBottom();
        setTimeout(function () { input.focus(); }, 120);
      }
    }
    fab.addEventListener("click", function () { toggle(!panel.classList.contains("open")); });
    closeBtn.addEventListener("click", function () { toggle(false); });
    overlay.addEventListener("click", function () { toggle(false); });
    document.addEventListener("keydown", function (e) {
      if (e.key === "Escape" && panel.classList.contains("open")) toggle(false);
    });

    resetBtn.addEventListener("click", function () {
      while (body.firstChild) body.removeChild(body.firstChild);
      state.history = []; state.leadShown = false; state.suggestionsHidden = false;
      state.sessionId = makeSessionId();
      clearState();
      renderMessage("assistant", welcomeText, false);
      renderSuggestions();
    });

    // ── Messaging ──
    function addMsg(role, text, animate, question) {
      state.history.push({ role: role, content: text });
      saveState();
      return renderMessage(role, text, animate, question);
    }

    function addTyping() {
      var msg = el("div", { class: "zoeaibot-msg assistant", "data-typing": "1" });
      var dots = el("div", { class: "zoeaibot-dots" }, [
        el("span", { class: "zoeaibot-dot" }), el("span", { class: "zoeaibot-dot" }), el("span", { class: "zoeaibot-dot" })
      ]);
      msg.appendChild(el("div", { class: "zoeaibot-row" }, [
        el("div", { class: "zoeaibot-av" }, [avatarEl()]),
        el("div", { class: "zoeaibot-bubble zoeaibot-bubble-typing" }, [dots])
      ]));
      body.appendChild(msg);
      scrollToBottom();
    }
    function removeTyping() {
      var t = body.querySelector('[data-typing="1"]');
      if (t) t.remove();
    }

    // Word-chunked reveal — ~3x faster than per-char, frame-batched
    function revealText(node, text, onDone) {
      var str = String(text || "");
      var words = str.split(/(\s+)/); // keep whitespace tokens
      var i = 0;
      var perFrame = 2; // words per frame
      node.textContent = "";
      function step() {
        if (i >= words.length) { scrollToBottom(); if (typeof onDone === "function") onDone(); return; }
        var chunk = "";
        for (var n = 0; n < perFrame && i < words.length; n++, i++) chunk += words[i];
        node.appendChild(document.createTextNode(chunk));
        scrollToBottom();
        requestAnimationFrame(step);
      }
      requestAnimationFrame(step);
    }

    // ── Lead form ──
    function addLeadForm() {
      if (state.leadShown) return;
      state.leadShown = true; saveState();

      var name    = el("input", { class: "zoeaibot-field", type: "text",  placeholder: "Name", autocomplete: "name" });
      var email   = el("input", { class: "zoeaibot-field", type: "email", placeholder: "Email", autocomplete: "email" });
      var phone   = el("input", { class: "zoeaibot-field", type: "tel",   placeholder: "Phone (optional)", autocomplete: "tel" });
      var company = el("input", { class: "zoeaibot-field", type: "text",  placeholder: "Company (optional)", autocomplete: "organization" });
      var reqs    = el("textarea", { class: "zoeaibot-field zoeaibot-field-area", rows: "2", placeholder: "What do you need help with? (optional)" });
      var submit  = el("button", { class: "zoeaibot-lead-btn", type: "button" }, ["Send details"]);
      var status  = el("div", { class: "zoeaibot-lead-status" });

      submit.addEventListener("click", function () {
        var em = (email.value || "").trim();
        if (!name.value.trim() || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em)) {
          status.textContent = "Please enter your name and a valid email.";
          status.className = "zoeaibot-lead-status err";
          return;
        }
        submit.disabled = true;
        status.className = "zoeaibot-lead-status";
        status.textContent = "Sending…";
        fetch(restBase + "/lead", {
          method: "POST",
          headers: apiHeaders(),
          body: JSON.stringify({
            name: name.value.trim(), email: em, phone: phone.value.trim(),
            company: company.value.trim(), requirement: reqs.value.trim(),
            transcript: state.history.map(function (h) { return h.role + ": " + h.content; }).join("\n"),
            page_url: window.location.href
          })
        })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
        .then(function (res) {
          if (!res.ok) throw new Error("fail");
          card.classList.add("done");
          card.innerHTML = "";
          var msg = res.j.magnet_url
            ? "Thanks! Check your inbox — we've sent your resource."
            : "Thanks! Our team will reach out shortly.";
          card.appendChild(el("div", { class: "zoeaibot-lead-success" }, [checkGlyph(), el("span", { text: msg })]));
          scrollToBottom();
        })
        .catch(function () {
          submit.disabled = false;
          status.className = "zoeaibot-lead-status err";
          status.textContent = "Couldn't send. Please try again.";
        });
      });

      var card = el("div", { class: "zoeaibot-lead" }, [
        el("div", { class: "zoeaibot-lead-title", text: "Let's connect" }),
        el("div", { class: "zoeaibot-lead-sub", text: ctaText }),
        name, email, phone, company, reqs, submit, status
      ]);

      var msg = el("div", { class: "zoeaibot-msg assistant" });
      msg.appendChild(el("div", { class: "zoeaibot-row" }, [ el("div", { class: "zoeaibot-av" }, [avatarEl()]), card ]));
      body.appendChild(msg);
      scrollToBottom();
    }

    // ── Send flow ──
    var busy = false;
    function doSend() {
      var text = (input.value || "").trim();
      if (!text || busy) return;

      if (suggestionsWrap && !state.suggestionsHidden) {
        suggestionsWrap.remove();
        state.suggestionsHidden = true; saveState();
      }

      input.value = ""; autoGrow(); syncSendState();
      addMsg("user", text, false);
      busy = true;
      addTyping();

      fetch(restBase + "/chat", {
        method: "POST",
        headers: apiHeaders(),
        body: JSON.stringify({
          message: text,
          history: state.history.slice(0, -1),
          session_id: state.sessionId,
          page_url: window.location.href
        })
      })
      .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
      .then(function (res) {
        removeTyping();
        if (!res.ok) { addMsg("assistant", (res.j && res.j.message) || "Something went wrong. Please try again.", false); return; }
        // Cached answers appear instantly (no reveal animation).
        // Pass the originating question so feedback buttons attach to this answer.
        addMsg("assistant", res.j.answer || "…", !res.j.cached, text);
        if (res.j.show_lead && !state.leadShown) setTimeout(addLeadForm, 350);
      })
      .catch(function () {
        removeTyping();
        addMsg("assistant", "Network error. Please check your connection and try again.", false);
      })
      .finally(function () { busy = false; });
    }

    // ── Input behaviour ──
    function autoGrow() {
      input.style.height = "auto";
      input.style.height = Math.min(input.scrollHeight, 110) + "px";
    }
    function syncSendState() {
      send.disabled = !(input.value || "").trim();
    }
    input.addEventListener("input", function () { autoGrow(); syncSendState(); });
    input.addEventListener("keydown", function (e) {
      if (e.key === "Enter" && !e.shiftKey) { e.preventDefault(); doSend(); }
    });
    send.addEventListener("click", doSend);

    window.ZOEAIBOT = { open: function () { toggle(true); }, close: function () { toggle(false); } };
  }

  // ── Inline SVG glyphs (crisp, theme-aware via currentColor) ──
  function svg(path, extra) {
    var s = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + path + "</svg>";
    var w = el("span", { class: "zoeaibot-glyph" + (extra ? " " + extra : "") });
    w.innerHTML = s;
    return w;
  }
  function chatGlyph()    { return svg('<path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"/>', "zoeaibot-glyph-lg"); }
  function closeGlyph()   { return svg('<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>'); }
  function refreshGlyph() { return svg('<polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>'); }
  function sendGlyph()    { return svg('<line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>'); }
  function checkGlyph()   { return svg('<polyline points="20 6 9 17 4 12"/>'); }
  function thumbGlyph(down) {
    var up = '<path d="M14 9V5a3 3 0 0 0-3-3l-4 9v11h11.28a2 2 0 0 0 2-1.7l1.38-9a2 2 0 0 0-2-2.3zM7 22H4a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2h3"/>';
    var s = '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"' + (down ? ' style="transform:rotate(180deg)"' : '') + '>' + up + "</svg>";
    var w = el("span", { class: "zoeaibot-glyph" });
    w.innerHTML = s;
    return w;
  }

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", ensureUI);
  else ensureUI();
})();
