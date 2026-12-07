(() => {
  "use strict";
  const root = document.documentElement;
  const basePath = (document.querySelector('meta[name="app-base"]')?.content || "").replace(/\/$/, "");
  const url = path => { let p = `${basePath}${String(path).startsWith("/") ? path : `/${path}`}`; return p.replace(/^(https?:\/\/[^/]+)?\/admin\//, '$1/zpanel/'); };
  const savedTheme = localStorage.getItem("admin-theme");
  const preferredDark = window.matchMedia?.("(prefers-color-scheme: dark)").matches;
  root.dataset.theme = savedTheme || (preferredDark ? "dark" : "light");

  const $ = id => document.getElementById(id);
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || "";
  let toastTimer;
  function toast(message, type = "success") {
    const element = $("toast");
    if (!element) return;
    clearTimeout(toastTimer);
    element.textContent = message;
    element.classList.toggle("is-error", type === "error");
    element.classList.add("is-visible");
    toastTimer = setTimeout(() => element.classList.remove("is-visible"), 2800);
  }

  async function request(url, options = {}) {
    const headers = new Headers(options.headers || {});
    headers.set("Accept", "application/json");
    if (options.method && options.method !== "GET") {
      if (!(options.body instanceof FormData)) headers.set("Content-Type", "application/json");
      headers.set("X-CSRF-Token", csrf);
    }
    let target = basePath && (url === basePath || url.startsWith(`${basePath}/`)) ? url : (url.startsWith("/") ? `${basePath}${url}` : url);
    // Rewrite /admin/ to /zpanel/ for public-facing requests
    target = target.replace(/^(https?:\/\/[^/]+)?\/admin\//, '$1/zpanel/');
    const response = await fetch(target, { ...options, headers });
    const data = await response.json().catch(() => null);
    if (response.status === 401) {
      location.href = `${basePath}/zpanel/login.php?return=${encodeURIComponent(location.pathname + location.search)}`;
      throw new Error("نشست شما منقضی شده است.");
    }
    if (!response.ok || !data?.success) {
      const error = new Error(data?.message || "عملیات انجام نشد.");
      error.status = response.status;
      error.data = data;
      throw error;
    }
    return data;
  }

  $("themeToggle")?.addEventListener("click", () => {
    root.dataset.theme = root.dataset.theme === "dark" ? "light" : "dark";
    localStorage.setItem("admin-theme", root.dataset.theme);
    window.dispatchEvent(new CustomEvent("admin-theme-change"));
  });
  $("openSidebar")?.addEventListener("click", () => document.body.classList.add("sidebar-open"));
  [$("closeSidebar"), $("sidebarOverlay")].forEach(element => element?.addEventListener("click", () => document.body.classList.remove("sidebar-open")));
  document.querySelectorAll(".nav-parent").forEach(button => button.addEventListener("click", () => {
    const expanded = button.getAttribute("aria-expanded") === "true";
    button.setAttribute("aria-expanded", String(!expanded));
    button.classList.toggle("is-open", !expanded);
    const submenu = button.nextElementSibling;
    if (submenu?.classList.contains("nav-submenu")) submenu.hidden = expanded;
  }));
  $("profileButton")?.addEventListener("click", event => {
    event.stopPropagation();
    const menu = $("profileMenu");
    const expanded = event.currentTarget.getAttribute("aria-expanded") === "true";
    event.currentTarget.setAttribute("aria-expanded", String(!expanded));
    menu.hidden = expanded;
  });
  document.addEventListener("click", event => {
    const menu = $("profileMenu");
    if (menu && !menu.hidden && !event.target.closest(".profile-wrap")) menu.hidden = true;
  });
  $("notificationButton")?.addEventListener("click", () => toast("اعلان‌های خوانده‌نشده در کارت‌های داشبورد قابل پیگیری هستند."));

  document.querySelectorAll(".modal-shell").forEach(modal => {
    let returnFocus = null;
    const focusable = () => [...modal.querySelectorAll('button:not(:disabled),a[href],input:not(:disabled),select:not(:disabled),textarea:not(:disabled),[tabindex]:not([tabindex="-1"])')].filter(el => !el.hidden && el.offsetParent !== null);
    new MutationObserver(() => {
      if (!modal.hidden) { returnFocus = document.activeElement; requestAnimationFrame(() => focusable()[0]?.focus()); }
      else if (returnFocus instanceof HTMLElement) { returnFocus.focus(); returnFocus = null; }
    }).observe(modal, { attributes: true, attributeFilter: ["hidden"] });
    modal.addEventListener("keydown", event => {
      if (event.key === "Escape") { event.preventDefault(); modal.hidden = true; return; }
      if (event.key !== "Tab") return;
      const items = focusable(); if (!items.length) return;
      const first = items[0], last = items.at(-1);
      if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
      else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    });
  });

  window.AdminUI = { request, toast, csrf, url };
})();
