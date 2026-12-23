// Alasoft site behaviour: menus, previews (steppers), selector, fit-to-width, back to top.
(function () {
  "use strict";
  // Site-wide behaviour. Everything is progressive enhancement: without JS every
  // page still shows a complete, readable static state.
  const reduce = window.matchMedia("(prefers-reduced-motion: reduce)");
  const desktop = window.matchMedia("(min-width: 1024px)");

  /* ---------- Old one-page anchors (alasoft.co/#web-development etc.) ---------- */
  const LEGACY = {
    "#services": "services.html",
    "#digital-marketing": "services/digital-marketing.html",
    "#web-development": "services/web-development.html",
    "#app-development": "services/app-development.html",
    "#support": "services/customer-support.html",
    "#about": "about.html",
    "#contact": "contact.html",
  };
  if (/(^|\/)(index\.html)?$/.test(location.pathname) && LEGACY[location.hash])
    location.replace(LEGACY[location.hash]);

  /* ---------- Fit: scale fixed-size illustrations to their column ---------- */
  function setupFit(fit) {
    const inner = fit.firstElementChild;
    const W = +fit.dataset.w,
      H = +fit.dataset.h;
    const CW = +fit.dataset.cw || W,
      CH = +fit.dataset.ch || H,
      BR = +fit.dataset.break || 0;
    const apply = () => {
      const w = fit.clientWidth;
      if (!w) return;
      const compact = BR && w < BR;
      const bw = compact ? CW : W,
        bh = compact ? CH : H;
      const s = Math.min(1, w / bw);
      inner.style.transform = s < 1 ? `scale(${s})` : "";
      fit.style.height = `${Math.ceil(bh * s)}px`;
    };
    new ResizeObserver(apply).observe(fit);
    apply();
  }
  document.querySelectorAll("[data-fit]").forEach(setupFit);

  /* ---------- Stepper: shared engine for the interactive illustrations ---------- */
  function setupStepper(root) {
    const n = +root.dataset.steps;
    const scope = root.closest("[data-stepper-scope]") || root;
    const labels = JSON.parse(root.dataset.labels || "[]");
    const live = scope.querySelector("[data-live]");
    const delays = (root.dataset.autoplay || "").split(",").filter(Boolean).map(Number);
    const loop = root.hasAttribute("data-loop");
    let step = +root.dataset.step || 0;
    let timer = null,
      userTook = false,
      visible = false;
    let paused = loop && reduce.matches; // looping motion starts paused for reduced-motion users

    const set = (i, announce) => {
      step = ((i % n) + n) % n;
      root.dataset.step = String(step);
      scope.querySelectorAll("[data-go]").forEach((b) => {
        const g = +b.dataset.go;
        if (b.hasAttribute("data-go-trigger")) return; // in-illustration triggers (e.g. a card) aren't toggles
        b.setAttribute("aria-pressed", String(g === step));
        b.classList.toggle("done", g < step);
      });
      scope.querySelectorAll("[data-screen]").forEach((el) => {
        const on = el.dataset.screen.split(" ").includes(String(step));
        el.inert = !on;
        el.setAttribute("aria-hidden", String(!on));
      });
      if (announce && live && labels[step]) live.textContent = labels[step];
    };
    const canPlay = () =>
      delays.length && !userTook && !paused && visible && !document.hidden && (loop || !reduce.matches);
    const tick = () => {
      clearTimeout(timer);
      if (!canPlay()) return;
      timer = setTimeout(
        () => {
          if (!canPlay()) return;
          if (step === n - 1 && !loop) return;
          set(step + 1, false);
          tick();
        },
        delays[step % delays.length],
      );
    };
    const takeOver = () => {
      userTook = true;
      clearTimeout(timer);
    };

    scope.addEventListener("click", (e) => {
      const go = e.target.closest("[data-go]");
      const next = e.target.closest("[data-next]");
      const prev = e.target.closest("[data-prev]");
      if (go && scope.contains(go)) {
        takeOver();
        set(+go.dataset.go, true);
      } else if (next && scope.contains(next)) {
        takeOver();
        set(step + 1, true);
      } else if (prev && scope.contains(prev)) {
        takeOver();
        set(step - 1, true);
      }
    });
    if (delays.length) {
      new IntersectionObserver(
        (entries) => {
          visible = entries[0].isIntersecting;
          tick();
        },
        { threshold: 0.35 },
      ).observe(root);
      document.addEventListener("visibilitychange", tick);
      reduce.addEventListener?.("change", tick);
    }
    root._stepper = {
      isPaused: () => paused,
      pause(p) {
        paused = p;
        tick();
      },
    };
    set(step, false);
  }
  document.querySelectorAll("[data-stepper]").forEach(setupStepper);

  /* Pause / play for looping animations (WCAG 2.2.2). */
  document.querySelectorAll("[data-pause-for]").forEach((btn) => {
    const target =
      btn.parentElement.parentElement.querySelector(btn.dataset.pauseFor) ||
      document.querySelector(btn.dataset.pauseFor);
    if (!target || !target._stepper) {
      btn.hidden = true;
      return;
    }
    const sync = () => {
      const p = target._stepper.isPaused();
      btn.setAttribute("aria-pressed", String(p));
      btn.textContent = p ? "Play animation" : "Pause animation";
    };
    btn.addEventListener("click", () => {
      target._stepper.pause(!target._stepper.isPaused());
      sync();
    });
    sync();
  });

  /* ---------- Home service selector: tabs on desktop, accordion on mobile ---------- */
  document.querySelectorAll("[data-selector]").forEach((sel) => {
    const btns = [...sel.querySelectorAll("[data-sel]")];
    const panelOf = (b) => document.getElementById(b.getAttribute("aria-controls"));
    const show = (b, on) => {
      b.setAttribute("aria-expanded", String(on));
      panelOf(b).hidden = !on;
    };
    const normalise = () => {
      if (!desktop.matches) return;
      const open = btns.filter((b) => b.getAttribute("aria-expanded") === "true");
      const keep = open[0] || btns[0];
      btns.forEach((b) => show(b, b === keep));
    };
    btns.forEach((b, i) => {
      b.addEventListener("click", () => {
        if (desktop.matches) btns.forEach((o) => show(o, o === b));
        else show(b, b.getAttribute("aria-expanded") !== "true");
      });
      b.addEventListener("keydown", (e) => {
        if (!["ArrowDown", "ArrowUp"].includes(e.key)) return;
        e.preventDefault();
        const next = btns[(i + (e.key === "ArrowDown" ? 1 : btns.length - 1)) % btns.length];
        next.focus();
        if (desktop.matches) next.click();
      });
    });
    desktop.addEventListener?.("change", normalise);
    normalise();
  });

  /* ---------- Desktop Services dropdown ---------- */
  document.querySelectorAll("[data-dropdown]").forEach((wrap) => {
    const btn = wrap.querySelector("button");
    const menu = wrap.querySelector(".dropdown");
    const set = (open) => {
      btn.setAttribute("aria-expanded", String(open));
      menu.classList.toggle("open", open);
    };
    const isOpen = () => btn.getAttribute("aria-expanded") === "true";

    // Hover to open with a mouse. A short delay on leave lets the pointer cross
    // the gap to the menu; touch and keyboard keep using tap / Enter.
    let closeTimer = 0;
    let lastPointer = "";
    wrap.addEventListener("pointerenter", (e) => {
      if (e.pointerType !== "mouse") return;
      clearTimeout(closeTimer);
      if (!isOpen()) set(true);
    });
    wrap.addEventListener("pointerleave", (e) => {
      if (e.pointerType !== "mouse") return;
      clearTimeout(closeTimer);
      // Stay open only if someone is using the keyboard inside the menu.
      closeTimer = setTimeout(() => {
        if (!wrap.querySelector(":focus-visible")) set(false);
      }, 180);
    });
    btn.addEventListener("pointerdown", (e) => {
      lastPointer = e.pointerType;
    });
    btn.addEventListener("click", () => {
      const mouse = lastPointer === "mouse";
      lastPointer = "";
      // With a mouse the menu is already open from hovering: a click keeps it open.
      if (mouse && isOpen()) return;
      set(!isOpen());
    });
    wrap.addEventListener("keydown", (e) => {
      if (e.key === "Escape" && isOpen()) {
        set(false);
        btn.focus();
      }
    });
    wrap.addEventListener("focusout", (e) => {
      if (!wrap.contains(e.relatedTarget)) set(false);
    });
    document.addEventListener("click", (e) => {
      if (!wrap.contains(e.target)) set(false);
    });
  });

  /* ---------- Mobile menu (modal dialog with focus trap) ---------- */
  const menu = document.querySelector("[data-menu]");
  const openBtn = document.querySelector("[data-menu-open]");
  if (menu && openBtn) {
    const closeBtn = menu.querySelector("[data-menu-close]");
    const focusables = () => [...menu.querySelectorAll("a[href], button:not([disabled])")];
    const open = () => {
      menu.classList.add("open");
      openBtn.setAttribute("aria-expanded", "true");
      document.body.classList.add("menu-open");
      (menu.querySelector('[aria-current="page"]') || focusables()[0]).focus();
    };
    const close = (restore = true) => {
      menu.classList.remove("open");
      openBtn.setAttribute("aria-expanded", "false");
      document.body.classList.remove("menu-open");
      if (restore) openBtn.focus();
    };
    openBtn.addEventListener("click", open);
    closeBtn.addEventListener("click", () => close());
    menu.addEventListener("keydown", (e) => {
      if (e.key === "Escape") close();
      if (e.key !== "Tab") return;
      const f = focusables();
      if (e.shiftKey && document.activeElement === f[0]) {
        e.preventDefault();
        f[f.length - 1].focus();
      } else if (!e.shiftKey && document.activeElement === f[f.length - 1]) {
        e.preventDefault();
        f[0].focus();
      }
    });
    menu.addEventListener("click", (e) => {
      if (e.target.closest("a")) close(false);
    });
    desktop.addEventListener?.("change", () => {
      if (desktop.matches) close(false);
    });
    // Restored from the back/forward cache: make sure the menu isn't left open.
    window.addEventListener("pageshow", () => close(false));
  }

  /* Back to top keeps focus order sensible. */
  document.querySelectorAll("[data-to-top]").forEach((a) =>
    a.addEventListener("click", (e) => {
      e.preventDefault();
      window.scrollTo({ top: 0, behavior: reduce.matches ? "auto" : "smooth" });
      document.getElementById("main")?.focus({ preventScroll: true });
    }),
  );
})();
