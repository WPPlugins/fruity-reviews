// Fruity Reviews for WordPress, review list in the shop. Two things need a
// script; the list itself does not (includes/class-display.php renders it):
//
// 1. "Mehr anzeigen" beyond the reviews that stand in the page.
// 2. "Melden" under each review: a short note to the merchant.
// 3. The jump from the stars at the title to the list, when the theme keeps
//    the list in a closed tab (see openList below).
//
// Both go to the shop's own address (/wp-json/fruity-reviews/v1/), which
// asks the service (includes/class-shop-routes.php). The visitor's browser
// never talks to a server of ours. Nothing is loaded until the visitor
// clicks. No cookie, no storage, no tracking. Texts come from the page
// (data-texts). The same behaviour as the Shopify theme block
// (fruity-reviews-dev/extensions/bewertungen/assets/fruity-reviews.js).
(() => {
  for (const list of document.querySelectorAll(".fruity-reviews--list[data-product]")) setUp(list);

  // --- Sprung zur Liste ----------------------------------------------------
  // Most themes show the list in a tab ("Bewertungen (2)"). A plain
  // #fruity-reviews then lands where the closed tab would stand, at
  // elastomer24 (Flatsome) in the footer. So the tab is opened first: the
  // link or control that points at the panel the list stands in, the same
  // one a visitor would click. No list of themes. Afterwards the jump is
  // corrected by what stays fixed at the top (sticky header, admin bar).
  document.addEventListener("click", (event) => {
    const link = event.target instanceof Element ? event.target.closest('a[href="#fruity-reviews"]') : null;
    if (link && openList()) event.preventDefault();
  });
  if (location.hash === "#fruity-reviews") window.addEventListener("load", () => openList(), { once: true });

  function openList() {
    const list = document.getElementById("fruity-reviews");
    if (!list) return false;
    const panel = list.closest('[role="tabpanel"], .woocommerce-Tabs-panel, .wc-tab, .panel, [id^="tab-"]');
    let target = list;
    if (panel && panel.id) {
      const id = CSS.escape(panel.id);
      const tab = document.querySelector(`a[href="#${id}"], [aria-controls="${id}"]`);
      if (tab && !tab.closest(".active, [aria-selected='true']") && tab.getAttribute("aria-selected") !== "true") tab.click();
      // Land on the row of tabs, so the visitor sees which tab is open.
      if (tab) target = tab.closest("ul, [role='tablist']") || list;
    }
    window.scrollTo({ top: target.getBoundingClientRect().top + window.scrollY - 16 });
    // Many themes show their sticky header only after scrolling, some with a
    // short animation (Flatsome): so measure again a little later.
    const uncover = () => {
      const covered = fixedHeight();
      const top = target.getBoundingClientRect().top;
      if (top < covered + 16) window.scrollBy({ top: top - covered - 16 });
    };
    requestAnimationFrame(uncover);
    setTimeout(uncover, 400);
    return true;
  }

  // How far down from the top of the window things stay fixed. Probed down
  // the upper part of the window, because a header often starts below
  // something else (Flatsome: under the admin bar, at 32px).
  function fixedHeight() {
    let bottom = 0;
    const limit = Math.min(300, window.innerHeight / 2);
    for (let y = 1; y < limit; y += 10) {
      for (const x of [window.innerWidth / 4, window.innerWidth / 2, (window.innerWidth * 3) / 4]) {
        for (let node = document.elementFromPoint(x, y); node && node !== document.documentElement; node = node.parentElement) {
          const position = getComputedStyle(node).position;
          if (position !== "fixed" && position !== "sticky") continue;
          const box = node.getBoundingClientRect();
          if (box.top < limit && box.height < window.innerHeight / 2) bottom = Math.max(bottom, box.bottom);
          break;
        }
      }
    }
    return Math.min(bottom, limit);
  }

  function setUp(list) {
    const texts = JSON.parse(list.dataset.texts || "{}");
    const endpoint = list.dataset.endpoint || "/wp-json/fruity-reviews/v1/";
    const call = (resource, init) => fetch(endpoint + resource, init);

    // --- Mehr anzeigen ---------------------------------------------------
    const more = list.querySelector(".fruity-reviews__load");
    const total = Number(list.dataset.total || 0);
    let loaded = Number(list.dataset.loaded || 0);
    if (more && total > loaded) {
      const lists = list.querySelectorAll(".fruity-reviews__reviews");
      const target = lists[lists.length - 1];
      const folded = list.querySelector(".fruity-reviews__more");
      more.hidden = false;
      more.addEventListener("click", async () => {
        // First show what is already in the page, in its order.
        if (folded) folded.open = true;
        more.disabled = true;
        more.textContent = texts.loading;
        try {
          const response = await call(`more?product=${encodeURIComponent(list.dataset.product)}&offset=${loaded}`);
          const data = await response.json();
          for (const review of data.reviews || []) target.append(render(review, texts, list.dataset.locale, list.dataset.shop, list.dataset.legal));
          loaded += (data.reviews || []).length;
          more.hidden = !response.ok || (data.reviews || []).length === 0 || loaded >= (data.total || total);
          const first = target.children[target.children.length - (data.reviews || []).length];
          if (first) { first.tabIndex = -1; first.focus({ preventScroll: true }); }
        } catch {
          more.hidden = false;
        }
        more.disabled = false;
        more.textContent = texts.show_more;
      });
    }

    // --- Melden ----------------------------------------------------------
    // One listener for all reviews, also those loaded later.
    for (const button of list.querySelectorAll(".fruity-reviews__report")) button.hidden = false;
    list.addEventListener("click", (event) => {
      const button = event.target instanceof Element ? event.target.closest(".fruity-reviews__report") : null;
      if (!button) return;
      const item = button.closest(".fruity-reviews__review");
      if (!item || item.querySelector(".fruity-reviews__report-form")) return;
      button.hidden = true;
      item.append(reportForm(item, button, texts, call));
    });
  }

  function reportForm(item, button, texts, call) {
    const form = el("form", "fruity-reviews__report-form");
    const id = `fruity-reviews-report-${item.dataset.review}`;
    const label = el("label", "", texts.report_label);
    label.htmlFor = id;
    const reason = el("textarea");
    reason.id = id;
    reason.maxLength = 500;
    reason.rows = 3;
    // Not for people: see includes/class-shop-routes.php.
    const trap = el("input");
    trap.type = "text";
    trap.name = "website";
    trap.tabIndex = -1;
    trap.autocomplete = "off";
    trap.setAttribute("aria-hidden", "true");
    trap.style.cssText = "position:absolute;left:-9999px;";
    const send = el("button", "", texts.report_send);
    send.type = "submit";
    const cancel = el("button", "", texts.report_cancel);
    cancel.type = "button";
    const status = el("p");
    status.setAttribute("role", "status");
    const buttons = el("p");
    buttons.append(send, " ", cancel);
    form.append(label, reason, trap, buttons, status);
    cancel.addEventListener("click", () => { form.remove(); button.hidden = false; button.focus(); });
    form.addEventListener("submit", async (event) => {
      event.preventDefault();
      send.disabled = true;
      let ok = false;
      try {
        const response = await call("report", {
          method: "POST",
          headers: { "content-type": "application/json" },
          body: JSON.stringify({ reviewId: Number(item.dataset.review), reason: reason.value, website: trap.value }),
        });
        ok = response.ok;
      } catch {
        ok = false;
      }
      if (ok) {
        form.replaceChildren(status);
        status.textContent = texts.report_thanks;
      } else {
        send.disabled = false;
        status.textContent = texts.report_failed;
      }
    });
    queueMicrotask(() => reason.focus());
    return form;
  }

  // The same markup as one review in includes/class-display.php. Everything
  // from the server is set as text, never as HTML.
  function render(review, texts, locale, shop, legal) {
    const item = el("li", "fruity-reviews__review");
    item.dataset.review = String(review.id);
    const head = el("p", "fruity-reviews__meta");
    const stars = el("span", "fruity-reviews__stars", "★★★★★");
    stars.setAttribute("role", "img");
    stars.setAttribute("aria-label", (texts.review_stars_label || "").replace("__n__", String(review.rating)));
    stars.style.setProperty("--fruity-reviews-rating", String(review.rating));
    const time = el("time", "fruity-reviews__date", new Intl.DateTimeFormat(locale || undefined, { day: "numeric", month: "long", year: "numeric", timeZone: "UTC" }).format(new Date(review.date)));
    time.dateTime = String(review.date).slice(0, 10);
    head.append(stars, " ", el("strong", "", review.name), " ", time);
    const text = el("p", "fruity-reviews__text");
    String(review.text).split("\n").forEach((line, index) => { if (index > 0) text.append(document.createElement("br")); text.append(line); });
    const badges = el("span", "fruity-reviews__badges");
    if (review.origin_shop) {
      // Taken over from another shop of the merchant: never a bare "Geprüfter Kauf".
      badges.append(el("span", "", (texts.origin_shop || "").replace(/__shop__/g, review.origin_shop)));
      if (review.badge === "verified_purchase") badges.append(el("span", "", texts.origin_shop_verified));
    } else if (review.badge === "verified_purchase") badges.append(el("span", "", texts.verified_purchase));
    else if (review.source) badges.append(el("span", "", (texts.imported || "").replace("__source__", review.source)));
    if (review.incentivized) badges.append(el("span", "", texts.incentivized));
    // A review without text has no text line, as in includes/class-display.php.
    if (badges.childNodes.length) head.append(" ", badges);
    item.append(head);
    if (String(review.text || "").trim() !== "") item.append(text);
    if (review.reply) {
      const reply = el("div", "fruity-reviews__reply");
      const from = el("p");
      from.append(el("strong", "", (texts.reply_from || "").replace("__shop__", review.origin_shop || shop || "")));
      const answer = el("p");
      String(review.reply).split("\n").forEach((line, index) => { if (index > 0) answer.append(document.createElement("br")); answer.append(line); });
      reply.append(from, answer);
      item.append(reply);
    }
    const actions = el("p", "fruity-reviews__actions");
    const report = el("button", "fruity-reviews__report", texts.report);
    report.type = "button";
    actions.append(report);
    if (legal) {
      const link = el("a", "fruity-reviews__legal", texts.legal);
      link.href = legal.replace("__id__", encodeURIComponent(String(review.id)));
      link.rel = "nofollow";
      actions.append(" ", link);
    }
    item.append(actions);
    return item;
  }

  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  }
})();
