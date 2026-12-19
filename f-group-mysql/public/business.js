// 第二階段頁面：LINE 訂單合併時間、客戶送貨地址、收款資訊（我方帳戶＋客戶付款方式）、月銷售報表。
// 寫入沿用 app.js 的 request()（POST api.php，回來的 state 會重畫全部畫面）。
(() => {
  const byId = id => document.getElementById(id);
  let latest = null;
  const say = (id, text, error = false) => { const el = byId(id); el.textContent = text; el.classList.toggle("error", error); };
  const plainName = name => String(name ?? "").replace(/（虛構）$/, "");
  async function post(payload, statusId, okText) {
    say(statusId, "儲存中…");
    try {
      await request(payload);
      say(statusId, okText);
      return true;
    } catch (error) {
      say(statusId, error.message, true);
      return false;
    }
  }
  const button = (text, onClick, cls = "btn quiet trash-restore") => {
    const b = document.createElement("button");
    b.type = "button"; b.className = cls; b.textContent = text; b.addEventListener("click", onClick);
    return b;
  };

  // LINE 訂單合併時間
  byId("draftWindowForm").addEventListener("submit", event => {
    event.preventDefault();
    post({action: "draft_window", minutes: byId("draftWindow").value}, "draftWindowStatus", "已儲存合併時間。");
  });

  // 客戶送貨地址
  function renderAddresses() {
    const select = byId("addrCustomer");
    const current = select.value;
    const customers = latest.customers ?? [];
    if (select.options.length !== customers.length) {
      select.replaceChildren(...customers.map(c => new Option(plainName(c.display_name) + " · " + c.customer_id, c.customer_id)));
    }
    if (current) select.value = current;
    const book = latest.customer_addresses ?? {};
    const list = book[select.value] ?? [];
    byId("addrSummary").textContent = "已有地址的客戶：" + Object.keys(book).length + " / " + customers.length;
    byId("addrEmpty").hidden = list.length > 0;
    byId("addrList").replaceChildren(...list.map(address => {
      const row = document.createElement("li");
      row.className = "trash-item";
      const info = document.createElement("div");
      const meta = document.createElement("small");
      meta.textContent = (address.label || "送貨地址") + (address.is_default ? " · 預設" : "");
      const text = document.createElement("strong");
      text.textContent = address.address;
      info.append(meta, text);
      row.append(info);
      if (!address.is_default) row.append(button("設為預設", () => post({action: "address", op: "default", address_id: address.address_id}, "addrStatus", "已設為預設地址。")));
      row.append(button("刪除", () => {
        if (window.confirm("刪除這個送貨地址？\n" + address.address + "\n（已建立的訂單保留原本的地址文字）")) {
          post({action: "address", op: "delete", address_id: address.address_id}, "addrStatus", "已刪除地址。");
        }
      }));
      return row;
    }));
  }
  byId("addrCustomer").addEventListener("change", renderAddresses);
  byId("addrForm").addEventListener("submit", async event => {
    event.preventDefault();
    if (await post({action: "address", op: "add", customer_id: byId("addrCustomer").value, label: byId("addrLabel").value,
      address: byId("addrText").value, is_default: byId("addrDefault").checked}, "addrStatus", "已新增送貨地址。")) {
      byId("addrForm").reset();
    }
  });

  // 收款資訊：我方帳戶
  function renderBanks() {
    const list = latest.bank_accounts ?? [];
    byId("bankEmpty").hidden = list.length > 0;
    byId("bankList").replaceChildren(...list.map(account => {
      const row = document.createElement("li");
      row.className = "trash-item";
      const info = document.createElement("div");
      const meta = document.createElement("small");
      meta.textContent = account.bank_name + (account.bank_code ? "（" + account.bank_code + "）" : "") + (account.branch ? " " + account.branch : "")
        + (account.is_default ? " · 預設" : "") + (account.note ? " · " + account.note : "");
      const text = document.createElement("strong");
      text.textContent = "戶名 " + account.account_name + " · 帳號 " + account.account_no;
      info.append(meta, text);
      row.append(info);
      if (!account.is_default) row.append(button("設為預設", () => post({action: "bank_account", op: "default", account_id: account.account_id}, "bankStatus", "已設為預設收款帳戶。")));
      row.append(button("刪除", () => {
        if (window.confirm("刪除這個收款帳戶？\n" + account.bank_name + " " + account.account_no)) {
          post({action: "bank_account", op: "delete", account_id: account.account_id}, "bankStatus", "已刪除收款帳戶。");
        }
      }));
      return row;
    }));
  }
  byId("bankForm").addEventListener("submit", async event => {
    event.preventDefault();
    if (await post({action: "bank_account", op: "add", bank_name: byId("bankName").value, bank_code: byId("bankCode").value,
      branch: byId("bankBranch").value, account_name: byId("bankAccountName").value, account_no: byId("bankAccountNo").value,
      note: byId("bankNote").value, is_default: byId("bankDefault").checked}, "bankStatus", "已新增收款帳戶。")) {
      byId("bankForm").reset();
    }
  });

  // 收款資訊：客戶付款方式（每列各自儲存；正在編輯的列不被自動更新蓋掉）
  let termsEditing = null;
  function renderTerms() {
    const body = byId("termsBody");
    if (termsEditing && body.contains(document.activeElement)) return;
    const methods = latest.payment_methods ?? {};
    const terms = latest.payment_terms ?? {};
    const filter = byId("termsFilter").value.trim();
    const customers = (latest.customers ?? []).filter(c => !filter || c.customer_id.toLowerCase().includes(filter.toLowerCase())
      || c.display_name.includes(filter));
    body.replaceChildren(...customers.map(customer => {
      const t = terms[customer.customer_id];
      const row = document.createElement("tr");
      row.insertCell().textContent = plainName(customer.display_name) + " · " + customer.customer_id;
      const method = document.createElement("select");
      method.append(new Option("未設定", ""), ...Object.entries(methods).map(([value, label]) => new Option(label, value)));
      method.value = t?.payment_method ?? "";
      const days = Object.assign(document.createElement("input"), {type: "number", min: 0, max: 365, value: t?.credit_days ?? 0});
      const closing = Object.assign(document.createElement("input"), {type: "number", min: 1, max: 31, value: t?.closing_day ?? "", placeholder: "月底=31"});
      const note = Object.assign(document.createElement("input"), {maxLength: 200, value: t?.note ?? ""});
      for (const [input, label] of [[method, "付款方式"], [days, "月結天數"], [closing, "結帳日"], [note, "備註"]]) {
        input.setAttribute("aria-label", plainName(customer.display_name) + " " + label);
        input.addEventListener("focus", () => { termsEditing = customer.customer_id; });
        row.insertCell().append(input);
      }
      row.insertCell().append(button("儲存", async () => {
        if (!method.value) { say("termsStatus", "請先選擇付款方式。", true); method.focus(); return; }
        termsEditing = null;
        await post({action: "payment_terms", customer_id: customer.customer_id, payment_method: method.value,
          credit_days: days.value || 0, closing_day: closing.value, note: note.value}, "termsStatus",
          "已儲存 " + plainName(customer.display_name) + " 的付款方式。");
      }));
      return row;
    }));
  }
  byId("termsFilter").addEventListener("input", () => { termsEditing = null; renderTerms(); });

  // 月銷售報表
  const money = value => "NT$ " + Number(value).toLocaleString("zh-TW", {minimumFractionDigits: 0, maximumFractionDigits: 2});
  const kg = value => Number(value).toLocaleString("zh-TW", {maximumFractionDigits: 3}) + " kg";
  function salesQuery() {
    return "api.php?sales_report=" + encodeURIComponent(byId("salesMonth").value) + (byId("salesReserved").checked ? "&reserved=1" : "");
  }
  async function loadSales() {
    if (!byId("salesMonth").value) return;
    byId("salesCsv").href = salesQuery() + "&format=csv";
    byId("salesCsv").setAttribute("download", "月銷售-" + byId("salesMonth").value + ".csv");
    say("salesTotals", "查詢中…");
    try {
      const response = await fetch(salesQuery(), {cache: "no-store"});
      const report = await response.json();
      if (!response.ok) throw new Error(report.error ?? "查詢失敗。");
      const t = report.totals;
      say("salesTotals", report.month + " 已出貨銷售額 " + money(t.amount) + " · " + kg(t.quantity_kg) + " · " + t.customers + " 位客戶"
        + (report.include_reserved ? " · 預估（已預留未出貨）" + money(t.estimate_amount) : "")
        + (t.unpriced_lines ? " · " + t.unpriced_lines + " 筆明細未定價（金額未計入）" : ""));
      byId("salesByCustomer").replaceChildren(...report.customers.map(c => {
        const row = document.createElement("tr");
        for (const value of [c.customer_name + " · " + c.customer_id, c.lines, kg(c.quantity_kg), money(c.amount)]) row.insertCell().textContent = value;
        return row;
      }));
      byId("salesRows").replaceChildren(...report.rows.map(r => {
        const row = document.createElement("tr");
        if (r.estimate) row.className = "sales-estimate";
        const note = [r.estimate ? "預估（未出貨）" : "", r.unpriced_lines ? r.unpriced_lines + " 筆未定價" : "",
          r.price_sources.includes("list") ? "依商品售價" : ""].filter(Boolean).join("、");
        for (const value of [r.customer_name + " · " + r.customer_id, r.product + " " + r.specification,
          Number(r.quantity).toLocaleString("zh-TW") + " " + r.unit, kg(r.quantity_kg), money(r.amount), r.orders, note]) {
          row.insertCell().textContent = value;
        }
        return row;
      }));
      byId("salesEmpty").hidden = report.rows.length > 0;
      const months = report.months ?? [];
      if (months.length) byId("salesMonth").dataset.months = months.join(",");
    } catch (error) {
      say("salesTotals", error.message, true);
    }
  }
  byId("salesForm").addEventListener("submit", event => { event.preventDefault(); loadSales(); });
  byId("salesReserved").addEventListener("change", loadSales);
  document.addEventListener("farm:page", ({detail}) => {
    if (detail.page !== "acc-sales") return;
    if (!byId("salesMonth").value) {
      byId("salesMonth").value = new Intl.DateTimeFormat("sv-SE", {timeZone: "Asia/Taipei"}).format(new Date()).slice(0, 7);
    }
    loadSales();
  });

  // 直接開 #acc-sales 時，sidebar 已經先切好頁，這裡補查一次
  if (location.hash === "#acc-sales") {
    byId("salesMonth").value = new Intl.DateTimeFormat("sv-SE", {timeZone: "Asia/Taipei"}).format(new Date()).slice(0, 7);
    loadSales();
  }
  document.addEventListener("farm:state", ({detail}) => {
    latest = detail;
    const windowInput = byId("draftWindow");
    if (document.activeElement !== windowInput) windowInput.value = detail.draft_merge_minutes ?? 30;
    renderAddresses();
    renderBanks();
    renderTerms();
  });
})();
