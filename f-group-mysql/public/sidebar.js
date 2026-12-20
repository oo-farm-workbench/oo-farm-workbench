// 後台側邊選單：左側選單切換右側頁面、URL hash 對應頁面、側邊欄收合與手機抽屜。
// 只處理版面與導覽，不碰 API 與資料。其他程式可用 window.farmNav.show("orders") 切頁。
(() => {
  const STORE = "oofarm.sidebar";
  const GROUP_STORE = "oofarm.sidebar.groups";
  const DEFAULT_PAGE = "overview";
  const root = document.documentElement;
  const byId = id => document.getElementById(id);
  const companyName = byId("companyName").textContent.trim();
  const sidebar = byId("sidebar");
  const nav = byId("sideNav");
  const toggle = byId("sidebarToggle");
  const collapseButton = byId("sidebarCollapse");
  const backdrop = byId("sidebarBackdrop");
  const ledger = byId("accountingLedger");
  const priceList = byId("productPriceList");
  const narrow = window.matchMedia("(max-width: 1023px)");
  const links = [...nav.querySelectorAll("a[data-route]")];
  const groups = [...nav.querySelectorAll(".side-group")];
  // 帳務子選單對應帳務頁裡的分頁按鈕
  const ACC_TABS = {"accounting": "accTabOverview", "acc-receivable": "accTabReceivable", "acc-payable": "accTabPayable",
    "acc-prices": "accTabPrices", "acc-monthly": "accTabMonthly"};
  const LEGACY_ROUTES = {"ch-phone": "ch-voice", "phone": "ch-voice", "ch-phone-list": "ch-voice", "voice": "ch-voice"};
  const pageEl = key => document.querySelector('.page[data-page="' + CSS.escape(key) + '"]');
  const linkFor = key => links.find(link => link.dataset.route === key);
  const read = key => { try { return localStorage.getItem(key); } catch { return null; } };
  const write = (key, value) => { try { localStorage.setItem(key, value); } catch { /* 無痕模式等 */ } };
  let current = null;

  // hash → {route（選單項目）, page（要顯示的頁）, target（頁內要捲到的元素）}
  function resolve(hash) {
    let key = String(hash ?? "").replace(/^#/, "");
    try { key = decodeURIComponent(key); } catch { /* 保持原樣 */ }
    if (!key) return {route: DEFAULT_PAGE, page: DEFAULT_PAGE};
    // 電話管道已移除（改用 LINE 語音代替電話接單），舊連結導到 LINE 語音頁
    if (LEGACY_ROUTES[key]) key = LEGACY_ROUTES[key];
    if (ACC_TABS[key]) return {route: key, page: "accounting"};
    if (pageEl(key)) return {route: key, page: key};
    const target = byId(key);
    const page = target?.closest(".page");
    if (page) {
      const route = page.dataset.page === "accounting" ? accountingRoute() : page.dataset.page;
      return {route, page: page.dataset.page, target};
    }
    return {route: DEFAULT_PAGE, page: DEFAULT_PAGE};
  }
  function accountingRoute() {
    const selected = document.querySelector(".acc-tabs [role=tab][aria-selected=true]");
    return Object.keys(ACC_TABS).find(key => ACC_TABS[key] === selected?.id) ?? "accounting";
  }

  function labelOf(link) { return link?.querySelector(".side-label")?.textContent.trim() ?? ""; }
  function setActive(route) {
    priceList.hidden = route !== "acc-prices";
    syncAccountingEmpty();
    for (const link of links) {
      if (link.dataset.route === route) link.setAttribute("aria-current", "page");
      else link.removeAttribute("aria-current");
    }
    // 目前頁面所在的群組一定展開；其他群組回到使用者自己設定的展開／收合狀態
    for (const group of groups) {
      const active = Boolean(group.querySelector('a[aria-current="page"]'));
      group.classList.toggle("has-active", active);
      setGroup(group, active || storedOpen(group), false);
    }
    const link = linkFor(route);
    const group = link?.closest(".side-group");
    const groupLabel = group ? labelOf(group.querySelector(".side-group-toggle")) : "";
    const crumbs = byId("breadcrumb");
    const items = ["工作台", groupLabel, labelOf(link) || "總覽"].filter(Boolean);
    crumbs.replaceChildren(...items.map((text, index) => {
      const li = document.createElement("li");
      li.textContent = text;
      if (index === items.length - 1) li.setAttribute("aria-current", "page");
      return li;
    }));
    const title = byId("pageTitle");
    const step = (link?.querySelector(".step-no") ?? group?.querySelector(".side-group-toggle .step-no"))?.textContent;
    title.replaceChildren();
    if (step && (!group || link === group.querySelector("a[data-route]"))) {
      const badge = document.createElement("span");
      badge.className = "step-no";
      badge.textContent = step;
      title.append(badge);
    }
    title.append(labelOf(link) || "總覽");
    document.title = (labelOf(link) || "總覽") + "｜" + companyName;
  }

  function show(resolved, {focus = false, scroll = true} = {}) {
    const {route, page, target} = resolved;
    const changed = current !== page;
    for (const section of document.querySelectorAll(".page")) section.hidden = section.dataset.page !== page;
    const section = pageEl(page);
    // 獨立頁面裡的摺疊區一律展開
    section?.querySelectorAll("details.page-box, details.page-box-fax").forEach(box => { box.open = true; });
    byId("pageDesc").textContent = section?.dataset.desc ?? section?.querySelector(".step-head p")?.textContent ?? "";
    if (ACC_TABS[route]) {
      const tab = byId(ACC_TABS[route]);
      if (tab && tab.getAttribute("aria-selected") !== "true") tab.click();
    }
    current = page;
    setActive(route);
    setDrawer(false, false);
    if (scroll) {
      if (target && target !== section) requestAnimationFrame(() => target.scrollIntoView({block: "start"}));
      else if (changed) window.scrollTo(0, 0);
    }
    if (focus) byId("pageTitle").focus({preventScroll: true});
    document.dispatchEvent(new CustomEvent("farm:page", {detail: {page, route}}));
  }

  // 給其他程式用：切到頁面（同步完成，呼叫端可以接著 focus／捲動頁內元素）
  window.farmNav = {
    show(key) {
      const resolved = resolve("#" + key);
      if (location.hash !== "#" + key) history.pushState(null, "", "#" + key);
      show(resolved, {scroll: false});
    },
    current: () => current
  };

  window.addEventListener("hashchange", () => show(resolve(location.hash), {focus: true}));
  window.addEventListener("popstate", () => show(resolve(location.hash)));
  // 點目前所在的選單項目（hash 沒變）也回到頁首、關掉抽屜
  nav.addEventListener("click", event => {
    const link = event.target.closest("a[data-route]");
    if (link && location.hash === link.getAttribute("href")) {
      event.preventDefault();
      show(resolve(location.hash), {focus: true});
      window.scrollTo(0, 0);
    }
  });

  // 群組展開／收合
  let groupState = {};
  try { groupState = JSON.parse(read(GROUP_STORE) ?? "{}") ?? {}; } catch { groupState = {}; }
  const storedOpen = group => groupState[group.dataset.group] ?? group.dataset.group === "intake";
  function setGroup(group, open, remember = true) {
    group.querySelector(".side-group-toggle").setAttribute("aria-expanded", String(open));
    if (remember) {
      groupState[group.dataset.group] = open;
      write(GROUP_STORE, JSON.stringify(groupState));
    }
  }
  for (const group of groups) {
    const button = group.querySelector(".side-group-toggle");
    setGroup(group, storedOpen(group), false);
    button.addEventListener("click", () => {
      // 桌機收合成圖示時，點群組直接進第一個子頁
      if (mini()) {
        const target = group.querySelector('a[aria-current="page"]') ?? group.querySelector("a[data-route]");
        if (target) location.hash = target.getAttribute("href");
        return;
      }
      setGroup(group, button.getAttribute("aria-expanded") !== "true");
    });
  }

  // 側邊欄：桌機收合（記住），平板／手機抽屜（預設收起）
  const mini = () => !narrow.matches && root.classList.contains("sb-collapsed");
  function syncToggle() {
    const open = narrow.matches ? root.classList.contains("sb-open") : !root.classList.contains("sb-collapsed");
    toggle.setAttribute("aria-expanded", String(open));
    toggle.setAttribute("aria-label", narrow.matches ? (open ? "關閉選單" : "開啟選單") : (open ? "收合選單" : "展開選單"));
    collapseButton.setAttribute("aria-expanded", String(open));
    collapseButton.querySelector(".side-label").textContent = open ? "收合選單" : "展開選單";
    collapseButton.title = open ? "" : "展開選單";
    for (const item of nav.querySelectorAll(".side-link")) {
      if (mini()) item.title = labelOf(item); else item.removeAttribute("title");
    }
  }
  function setCollapsed(collapsed) {
    root.classList.toggle("sb-collapsed", collapsed);
    write(STORE, collapsed ? "collapsed" : "expanded");
    syncToggle();
  }
  function setDrawer(open, moveFocus = true) {
    if (!narrow.matches) open = false;
    const wasOpen = root.classList.contains("sb-open");
    root.classList.toggle("sb-open", open);
    backdrop.hidden = !open;
    if (narrow.matches) sidebar.inert = !open; else sidebar.inert = false;
    syncToggle();
    if (!moveFocus || wasOpen === open) return;
    if (open) (nav.querySelector('a[aria-current="page"]') ?? nav.querySelector(".side-link"))?.focus();
    else toggle.focus();
  }
  toggle.addEventListener("click", () => {
    if (narrow.matches) setDrawer(!root.classList.contains("sb-open"));
    else setCollapsed(!root.classList.contains("sb-collapsed"));
  });
  collapseButton.addEventListener("click", () => setCollapsed(!root.classList.contains("sb-collapsed")));
  backdrop.addEventListener("click", () => setDrawer(false));
  document.addEventListener("keydown", event => {
    if (event.key === "Escape" && root.classList.contains("sb-open")) setDrawer(false);
  });
  narrow.addEventListener("change", () => setDrawer(false, false));

  // 傳真頁的標題列只當標題用，不讓它把整頁收起來
  document.querySelectorAll(".page-box-fax > summary").forEach(summary =>
    summary.addEventListener("click", event => event.preventDefault()));

  // 帳務：分頁切換時同步網址與選單。
  const accountingGroup = nav.querySelector('[data-group="accounting"]');
  // 商品價目、收款資訊和月銷售可獨立於帳務模組瀏覽。
  function syncAccountingEmpty() {
    byId("accountingEmpty").hidden = !ledger.hidden || !priceList.hidden;
  }
  function syncAccounting() {
    for (const route of Object.keys(ACC_TABS)) {
      if (route === "acc-prices") continue;
      const link = linkFor(route);
      if (link) link.hidden = ledger.hidden;
    }
    syncAccountingEmpty();
  }
  new MutationObserver(() => {
    syncAccounting();
    if (ledger.hidden || current !== "accounting") return;
    const tab = byId(ACC_TABS[resolve(location.hash).route]);
    if (tab && tab.getAttribute("aria-selected") !== "true") tab.click();
  }).observe(ledger, {attributes: true, attributeFilter: ["hidden"]});
  syncAccounting();
  new MutationObserver(() => {
    if (current !== "accounting") return;
    const route = accountingRoute();
    if (location.hash !== "#" + route) history.replaceState(null, "", "#" + route);
    setActive(route);
  }).observe(document.querySelector(".acc-tabs"), {attributes: true, subtree: true, attributeFilter: ["aria-selected"]});

  // LINE 群發：沿用原本「綁定區沒資料就不顯示」的規則
  const lineBox = byId("lineLinkBox");
  const broadcastCard = byId("broadcastCard");
  const syncBroadcast = () => { broadcastCard.hidden = lineBox.hidden; };
  new MutationObserver(syncBroadcast).observe(lineBox, {attributes: true, attributeFilter: ["hidden"]});
  syncBroadcast();

  // 選單徽章：讀畫面上既有的數字（待辦、已預留、待出貨…），不另外打 API
  const number = id => {
    const match = byId(id)?.textContent.match(/\d+/);
    return match ? Number(match[0]) : 0;
  };
  const BADGES = {
    "ch-line": () => ({count: number("ch-line-count")}),
    "ch-voice": () => ({count: number("ch-voice-count")}),
    "fax": () => ({count: number("chFaxCount")}),
    "orders": () => ({count: number("queueCount")}),
    "reserved-orders": () => ({count: byId("reservedCount").hidden ? 0 : number("reservedCount"), tone: "muted"}),
    "shipping": () => ({count: number("sumToShip")}),
    "inventory": () => ({count: number("sumShort"), tone: "alert"}),
    "filtered": () => ({count: number("filterSummary"), tone: "muted"}),
    "trash": () => ({count: byId("trashBox").hidden ? 0 : number("trashSummary"), tone: "muted"}),
    "line-links": () => {
      const manual = byId("lineLinkSummary")?.textContent.match(/（(\d+) 個待人工確認）/);
      return {count: manual ? Number(manual[1]) : 0, tone: "alert"};
    }
  };
  function paint(badge, {count, tone}) {
    badge.hidden = !count;
    badge.textContent = count > 99 ? "99+" : String(count || "");
    badge.className = "side-badge" + (tone ? " " + tone : "");
  }
  function renderBadges() {
    const values = {};
    for (const [route, readBadge] of Object.entries(BADGES)) {
      values[route] = readBadge();
      const badge = nav.querySelector('[data-badge="' + route + '"]');
      if (badge) paint(badge, values[route]);
    }
    // 群組收起來時，群組列顯示子項目的主要數字（例如待覆核筆數）
    for (const group of groups) {
      const first = [...group.querySelectorAll("a[data-route]")].map(link => values[link.dataset.route]).find(value => value?.count);
      paint(group.querySelector("[data-group-badge]"), first ?? {count: 0});
    }
  }
  let queued = false;
  const scheduleBadges = () => {
    if (queued) return;
    queued = true;
    requestAnimationFrame(() => { queued = false; renderBadges(); });
  };
  for (const id of ["ch-line-count", "ch-voice-count", "chFaxCount", "queueCount", "reservedCount", "sumToShip", "sumShort", "filterSummary", "trashBox", "lineLinkSummary"]) {
    const element = byId(id);
    if (element) new MutationObserver(scheduleBadges).observe(element, {childList: true, characterData: true, subtree: true, attributes: true, attributeFilter: ["hidden"]});
  }

  syncToggle();
  setDrawer(false, false);
  show(resolve(location.hash), {scroll: Boolean(location.hash)});
  renderBadges();
})();
