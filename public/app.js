// 9 Minnutes microsite: motion, lead form, campaign capture.
(function () {
  "use strict";

  var reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;

  // 1. Sticky header: offset anchors by its real height, and a light shadow once the page moves.
  //    One passive scroll listener, and it only touches the DOM when the state changes.
  var header = document.querySelector("header");
  if (header) {
    var setOffset = function () {
      document.documentElement.style.setProperty("--header-h", header.offsetHeight + "px");
    };
    setOffset();
    if ("ResizeObserver" in window) new ResizeObserver(setOffset).observe(header);
    else window.addEventListener("resize", setOffset);

    var stuck = false;
    var ticking = false;
    var updateStuck = function () {
      var next = window.scrollY > 8;
      if (next === stuck) return;
      stuck = next;
      header.classList.toggle("is-scrolled", next);
    };
    window.addEventListener("scroll", function () {
      if (ticking) return;
      ticking = true;
      requestAnimationFrame(function () {
        updateStuck();
        ticking = false;
      });
    }, { passive: true });
    updateStuck();
  }

  // 2. Section entrance. Only sections that start below the fold, and only opacity/transform.
  //    Content stays visible if JS or motion is unavailable.
  if (!reduceMotion && "IntersectionObserver" in window) {
    var pending = [];
    var sections = document.querySelectorAll("section");
    for (var i = 0; i < sections.length; i++) {
      var el = sections[i];
      if (el.id === "top") continue;
      if (el.getBoundingClientRect().top < window.innerHeight) continue;
      el.classList.add("reveal");
      pending.push(el);
    }
    if (pending.length) {
      requestAnimationFrame(function () {
        requestAnimationFrame(function () {
          for (var j = 0; j < pending.length; j++) pending[j].classList.add("arm");
        });
      });
      var io = new IntersectionObserver(function (entries) {
        for (var k = 0; k < entries.length; k++) {
          if (!entries[k].isIntersecting) continue;
          entries[k].target.classList.add("in");
          io.unobserve(entries[k].target);
        }
      }, { rootMargin: "0px 0px 80px 0px", threshold: 0.08 });
      for (var n = 0; n < pending.length; n++) io.observe(pending[n]);
    }
  }

  // 3. Remember where the visitor came from (first touch in this browser tab).
  var KEYS = ["utm_source", "utm_medium", "utm_campaign", "utm_term", "utm_content", "gclid", "fbclid", "gbraid", "wbraid"];
  var params = new URLSearchParams(window.location.search);
  var attribution = {};
  try { attribution = JSON.parse(sessionStorage.getItem("9m_attr") || "{}"); } catch (e) {}
  var changed = false;
  KEYS.forEach(function (k) {
    var v = params.get(k);
    if (v && !attribution[k]) { attribution[k] = v.slice(0, 200); changed = true; }
  });
  if (!attribution.landing_page) { attribution.landing_page = window.location.pathname + window.location.search; changed = true; }
  if (!attribution.referrer && document.referrer) { attribution.referrer = document.referrer.slice(0, 300); changed = true; }
  if (changed) { try { sessionStorage.setItem("9m_attr", JSON.stringify(attribution)); } catch (e) {} }

  // 4. Lead form.
  var form = document.getElementById("lead-form");
  if (!form) return;
  var errorBox = document.getElementById("form-error");
  var button = form.querySelector('button[type="submit"]');

  function showError(msg) { errorBox.textContent = msg; }
  function cleanPhone(v) {
    var d = (v || "").replace(/[^\d]/g, "");
    if (d.length === 12 && d.indexOf("91") === 0) d = d.slice(2);
    if (d.length === 11 && d.charAt(0) === "0") d = d.slice(1);
    return d;
  }
  function eventId() {
    return (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2);
  }
  function showThanks(first) {
    var thanks = document.getElementById("lead-thanks");
    document.getElementById("lead-name").textContent = ", " + first;
    var revealThanks = function () {
      form.hidden = true;
      thanks.hidden = false;
      if (reduceMotion) { thanks.classList.add("is-in"); return; }
      void thanks.offsetWidth;
      thanks.classList.add("is-in");
    };
    if (reduceMotion) { revealThanks(); return; }
    form.classList.add("is-out");
    var done = false;
    var finish = function () {
      if (done) return;
      done = true;
      form.removeEventListener("transitionend", onEnd);
      revealThanks();
    };
    var onEnd = function (ev) {
      if (ev.target !== form || ev.propertyName !== "opacity") return;
      finish();
    };
    form.addEventListener("transitionend", onEnd);
    setTimeout(finish, 450);
  }

  form.addEventListener("input", function () { showError(""); });

  form.addEventListener("submit", function (e) {
    e.preventDefault();
    var f = new FormData(form);
    var name = (f.get("name") || "").trim();
    var phone = cleanPhone(f.get("phone"));
    if (name.length < 2) return showError("Please enter your name.");
    if (!/^[6-9]\d{9}$/.test(phone)) return showError("Please enter a valid 10-digit mobile number.");
    if (!f.get("bhk")) return showError("Please choose the home you're looking for.");
    if (!f.get("consent")) return showError("Please tick the consent box so our team can contact you.");

    var payload = {
      name: name,
      phone: phone,
      email: (f.get("email") || "").trim(),
      bhk: f.get("bhk"),
      slot: f.get("slot"),
      consent: true,
      company: f.get("company") || "", // honeypot: must stay empty
      event_id: eventId(),
      attribution: attribution
    };

    button.disabled = true;
    button.textContent = "Sending…";

    fetch("/api/lead", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(payload)
    })
      .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
      .then(function (res) {
        if (!res.ok || !res.body.ok) throw new Error(res.body && res.body.error || "failed");
        // Conversion signals for ads (only fire if GTM / Pixel are installed).
        window.dataLayer = window.dataLayer || [];
        window.dataLayer.push({ event: "lead_submitted", lead_event_id: payload.event_id, bhk: payload.bhk });
        if (typeof window.fbq === "function") window.fbq("track", "Lead", {}, { eventID: payload.event_id });
        showThanks(name.split(" ")[0]);
      })
      .catch(function () {
        showError("Sorry, that didn't go through. Please try again, or call us on +91 98367 80001.");
        button.disabled = false;
        button.textContent = "Register interest";
      });
  });
})();
