const get = id => document.getElementById(id);
const products = new Map(master.products.map(product => [product.sku_id, product]));
const rules = new Map(master.unit_rules.map(rule => [rule.sku_id, rule]));
const opening = new Map();
const heldBySku = new Map();
const [line, phone, fax] = inbox.sources;
const drafts = {
  [line.source_id]: {sku: "SKU-A", quantity: 2, date: "2026-12-01"},
  [phone.source_id]: {sku: "SKU-A", quantity: 3, date: "2026-12-01"},
  [fax.source_id]: {sku: "SKU-D", quantity: 2, date: "2026-12-01"},
  "SRC-DEMO-05": {sku: "SKU-N", quantity: 2, date: "2026-12-01"}
};
const docId = source => source === phone ? line.source_id : source.source_id;
const orders = new Map();
let liveSources = [];
// 來源分類：電話（模擬電話錄音逐字稿）、LINE 文字、LINE 語音、傳真；各來源頁與「訂單覆核」篩選共用。
const SOURCE_KINDS = {phone: "電話", line: "LINE", voice: "LINE 語音", fax: "傳真"};
let queueSourceFilter = "all";
// 第二階段：客戶送貨地址、草稿合併／拆開、客戶確認
let customerAddressMap = {};
let draftSplits = new Set();
let lineAudioJobList = [];
function sourceKind(source) {
  if (!source.live) return ({LINE: "line", PHONE: "phone", FAX: "fax"})[source.channel] ?? "line";
  if (source.channel === "PHONE") return source.via === "LINE" ? "voice" : "phone";
  return "line";
}
function sourceTag(kind) {
  const tag = document.createElement("span");
  tag.className = "source-tag tag-" + kind;
  tag.textContent = SOURCE_KINDS[kind];
  return tag;
}
// LINE 好友名稱（sender_code => 顯示名稱）
let lineFriendNames = {};
// 已綁定／已選客戶就顯示客戶名稱，沒有才顯示 LINE 好友名稱。
const customerLabel = id => {
  const name = customers.find(item => item.customer_id === id)?.display_name;
  return name ? name.replace(/[（(]虛構[）)]$/u, "") : id;
};
const lineFriend = source => source.customer_id ? "「" + customerLabel(source.customer_id) + "」"
  : source.sender_code && lineFriendNames[source.sender_code] ? "「" + lineFriendNames[source.sender_code] + "」" : "";
// 已從待辦刪除的示範單（伺服器 demo_dismissed 表）。
let dismissedDemo = new Set();
let trash = [];
// 關鍵字過濾掉的 LINE／電話訊息（lib/inbox-filter.php）
let filtered = [];
let filterKeywords = [];
let filterKeywordsShown = null;
const demoSources = () => inbox.sources.filter(source => !dismissedDemo.has(source.source_id));
let customers = master.customers;
let selected = line;
let faxPendingOrders = [];
let faxReservedOrders = [];
let reservingFaxOrder = null;
let faxReservationMessage = null;
const shownFaxOrders = () => [...faxPendingOrders, ...faxReservedOrders];
let selectedFaxOrderId = new URLSearchParams(location.search).get("fax-order");
let reviewSaving = false;
// 使用者改過覆核欄位、還沒送出時為 true；進貨或出貨重新載入資料時不覆蓋這些輸入。
let reviewDirty = false;
let firstLoad = true;
const AUTO_REFRESH_INTERVAL = 10_000;
let activeRequests = 0;
let requestVersion = 0;
let appliedSnapshot = null;
let autoRefreshFailed = false;
const STATUS_LABELS = {pending:"待覆核", reserved:"已預留", shipped:"已出貨", cancelled:"已取消"};
const isWholeUnit = product => product?.mode === "fixed" && ["箱", "袋"].includes(product.source_unit);
const kgText = grams => (grams / 1000).toFixed(3) + " kg";
function showHint(id, text) {
  get(id).textContent = text;
  get(id).hidden = !text;
}
function statusOf(source) {
  const order = orders.get(docId(source));
  if (!order) return "pending";
  // 電話改單在套用前仍算待覆核，即使原 LINE 訂單已預留。
  if (source === phone && order.source !== phone.source_id && order.status === "reserved") return "pending";
  return order.status;
}
function statusBadge(status) {
  const badge = document.createElement("span");
  badge.className = "badge badge-" + status;
  badge.textContent = STATUS_LABELS[status];
  return badge;
}
function stockAmount(amount, product) {
  const gramsPerUnit = Math.round(Number(product.factor) * 1000);
  if (product.mode !== "fixed" || !(gramsPerUnit > 0) || !["箱", "袋"].includes(product.source_unit)) {
    return (amount / 1000).toFixed(3) + " kg";
  }
  const whole = Math.trunc(amount / gramsPerUnit);
  return whole + " " + product.source_unit + (amount < 0 && whole === 0 ? "（短缺）" : "");
}
const display = sku => {
  const product = products.get(sku);
  return product.name + " · " + product.spec;
};
const feedback = (message, error = false) => {
  get("feedback").textContent = message;
  get("feedback").classList.toggle("error", error);
};
function loadState(state) {
  const keepCustomer = get("orderCustomer").value;
  const nextCustomers = state.customers ?? master.customers;
  const customerOptionsChanged = firstLoad || nextCustomers.length !== customers.length ||
    nextCustomers.some((customer, index) => customer.customer_id !== customers[index].customer_id ||
      customer.display_name !== customers[index].display_name);
  const productOptionsChanged = firstLoad || state.products.length !== master.products.length ||
    state.products.some((product, index) => ["sku_id", "category", "name", "spec"]
      .some(field => product[field] !== master.products[index][field]));
  master.products = state.products.map(product => ({...product, active:true}));
  products.clear();
  rules.clear();
  orders.clear();
  for (const product of master.products) {
    products.set(product.sku_id, product);
    rules.set(product.sku_id, product);
    opening.set(product.sku_id, Math.round(Number(product.on_hand_kg) * 1000));
    heldBySku.set(product.sku_id, Math.round(Number(product.reserved_kg) * 1000));
  }
  for (const order of state.orders) {
    // 每單帶 lines；舊版 API 只有單一 sku／quantity 時當成一列。
    const lines = (order.lines ?? [order]).map(item => ({sku:item.sku, quantity:item.quantity,
      quantity_kg:item.quantity_kg, weight:item.quantity_kg}));
    orders.set(order.id, {...order, lines,
      source: order.id === line.source_id && order.channel === "PHONE" ? phone.source_id : order.id});
  }
  faxPendingOrders = state.fax_pending_orders ?? [];
  faxReservedOrders = state.fax_reserved_orders ?? [];
  if (!shownFaxOrders().some(order => order.order_id === selectedFaxOrderId)) selectedFaxOrderId = null;
  dismissedDemo = new Set(state.dismissed_demo ?? []);
  lineFriendNames = state.line_names ?? {};
  trash = state.trash ?? [];
  filtered = state.filtered ?? [];
  filterKeywords = state.filter_keywords ?? [];
  if (!selected.live && dismissedDemo.has(selected.source_id)) {
    reviewDirty = false;
    selected = demoSources()[0] ?? selected;
  }
  liveSources = [
    ...(state.line_sources ?? []).map(source => ({...source, channel:"LINE", live:true})),
    ...(state.phone_sources ?? []).map(source => ({...source, channel:"PHONE", live:true})),
  ].sort((a,b) => b.received_at.localeCompare(a.received_at));
  if (selected.live) {
    const refreshedSource = liveSources.find(source => source.source_id === selected.source_id);
    if (!refreshedSource) reviewDirty = false;
    selected = refreshedSource ?? demoSources()[0] ?? line;
  }
  customers = nextCustomers;
  if (customerOptionsChanged) {
    get("orderCustomer").replaceChildren(new Option("請選擇訂購客戶", ""),
      ...customers.map(customer => new Option(customer.display_name + " · " + customer.customer_id, customer.customer_id)));
    get("orderCustomer").value = keepCustomer;
  }
  get("lineStatus").textContent = state.line_ready
    ? "LINE 已連線，待辦會自動更新。"
    : "LINE 尚未連線。工作台會自動更新待辦。";
  const audioJobs = state.line_audio_jobs ?? [];
  lineAudioJobList = audioJobs;
  customerAddressMap = state.customer_addresses ?? {};
  draftSplits = new Set(state.draft_splits ?? []);
  const audioWaiting = audioJobs.filter(job => job.status !== "failed").length;
  const audioFailed = audioJobs.filter(job => job.status === "failed");
  if (audioWaiting) get("lineStatus").textContent += " LINE 語音轉文字中：" + audioWaiting + " 則。";
  if (audioFailed.length) get("lineStatus").textContent += " LINE 語音無法轉寫：" + audioFailed.length
    + " 則（" + audioFailed[0].received_at.slice(5, 16) + "：" + (audioFailed[0].last_error ?? "原因不明") + "），請直接聯絡客戶。";
  const fileJobs = state.line_file_jobs ?? [];
  const fileWaiting = fileJobs.filter(job => job.status !== "failed").length;
  const fileFailed = fileJobs.filter(job => job.status === "failed");
  if (fileWaiting) get("lineStatus").textContent += " LINE 傳真檔保存中：" + fileWaiting + " 份。";
  if (fileFailed.length) get("lineStatus").textContent += " LINE 傳真檔無法保存：" + fileFailed.length
    + " 份（" + fileFailed[0].received_at.slice(5, 16) + "：" + (fileFailed[0].last_error ?? "原因不明") + "）。";
  if (productOptionsChanged) {
    skuOptionGroups = [];
    for (const category of new Set(master.products.map(product => product.category))) {
      const group = document.createElement("optgroup");
      group.label = category;
      for (const product of master.products.filter(item => item.category === category)) {
        group.append(new Option(display(product.sku_id), product.sku_id));
      }
      skuOptionGroups.push(group);
    }
    for (const row of lineRows()) fillSkuSelect(row.querySelector(".line-sku"), row.querySelector(".line-sku").value);
  }
  accounting.updateState(state.accounting);
  if (firstLoad) {
    // 第一次開啟時直接選第一筆待覆核來源，不要停在已出貨的單。
    firstLoad = false;
    selected = [...liveSources, ...demoSources()].find(source => statusOf(source) === "pending") ?? selected;
  }
  render();
  document.dispatchEvent(new CustomEvent("farm:state", {detail:state}));
}
async function request(payload, {automatic = false} = {}) {
  const version = ++requestVersion;
  const superseded = () => automatic && (version !== requestVersion || reservingFaxOrder !== null);
  activeRequests++;
  try {
    const options = payload ? {
      method:"POST", headers:{"Content-Type":"application/json"}, body:JSON.stringify(payload)
    } : {cache:"no-store"};
    if (automatic) options.signal = AbortSignal.timeout(8000);
    let response;
    try {
      response = await fetch("api.php", options);
    } catch {
      if (superseded()) return false;
      throw new Error("連不到工作台伺服器。請確認本機服務正在執行，再按「重新讀取」核對訂單狀態。");
    }
    const snapshot = await response.text().catch(() => "");
    if (superseded()) return false;
    if (automatic && response.ok && snapshot === appliedSnapshot) return true;
    let state;
    try { state = JSON.parse(snapshot); } catch { state = null; }
    if (!response.ok || !state) {
      throw new Error(state?.error ?? "伺服器回應異常（HTTP " + response.status + "）。請按「重新讀取」核對訂單狀態後再試。");
    }
    loadState(state);
    appliedSnapshot = snapshot;
    return true;
  } finally {
    activeRequests--;
  }
}
function receivedDateOf(source) {
  if (!source.live) return "2026-11-30";
  return (source.channel === "PHONE" ? source.call_date : source.received_at)?.slice(0, 10) ?? "";
}
function addYear(date) {
  return date ? (Number(date.slice(0, 4)) + 1) + date.slice(4) : "";
}
// 本單可用量：其他訂單的預留之外，本單原本的預留也可以沿用。
function availableFor(sku) {
  const product = products.get(sku);
  if (!product) return undefined;
  const order = orders.get(docId(selected));
  const own = order?.status === "reserved" ? order.lines.filter(item => item.sku === sku)
    .reduce((sum, item) => sum + Math.round(Number(item.quantity_kg) * 1000), 0) : 0;
  return opening.get(sku) - heldBySku.get(sku) + own;
}
// 覆核表單的商品明細：每列一個商品（li.order-line），交期與客戶整單共用。
const lineList = get("orderLines");
let skuOptionGroups = [];
let lineSerial = 0;
const lineRows = () => [...lineList.querySelectorAll(".order-line")];
function fillSkuSelect(select, value) {
  select.replaceChildren(new Option("請選擇商品", ""), ...skuOptionGroups.map(group => group.cloneNode(true)));
  select.value = value ?? "";
}
function rowFields(row) {
  const sku = row.querySelector(".line-sku");
  return {sku, quantity:row.querySelector(".line-qty"), weight:row.querySelector(".line-weight"),
    hint:row.querySelector(".line-avail"), product:products.get(sku.value)};
}
function addLineRow(item = {}) {
  const row = document.createElement("li");
  row.className = "order-line";
  const number = document.createElement("span");
  number.className = "order-line-no";
  const skuField = document.createElement("div");
  skuField.className = "line-sku-field";
  const skuLabel = document.createElement("label");
  const sku = document.createElement("select");
  sku.className = "line-sku";
  sku.required = true;
  fillSkuSelect(sku, item.sku);
  skuLabel.append("商品與規格", sku);
  skuField.append(skuLabel);
  const quantityLabel = document.createElement("label");
  const quantityText = document.createElement("span");
  quantityText.className = "line-qty-label";
  const quantity = document.createElement("input");
  Object.assign(quantity, {className:"line-qty", type:"number", min:"0", max:"999999", step:"1", required:true, inputMode:"decimal"});
  quantity.value = item.quantity === "" || item.quantity == null ? "" : Number(item.quantity);
  const hint = document.createElement("span");
  hint.className = "field-hint line-avail";
  hint.id = "lineAvail" + (++lineSerial);
  quantity.setAttribute("aria-describedby", hint.id);
  quantityLabel.append(quantityText, quantity, hint);
  const weightLabel = document.createElement("label");
  weightLabel.className = "line-weight-field";
  weightLabel.hidden = true;
  const weight = document.createElement("input");
  Object.assign(weight, {className:"line-weight", type:"number", min:"0.001", max:"999999", step:"0.001", inputMode:"decimal"});
  weight.value = item.weight ?? "";
  weightLabel.append("實秤重量（kg）", weight);
  const remove = document.createElement("button");
  remove.type = "button";
  remove.className = "btn-link line-remove";
  remove.textContent = "刪除";
  remove.addEventListener("click", () => {
    reviewDirty = true;
    if (lineRows().length > 1) row.remove();
    else for (const field of [sku, quantity, weight]) field.value = "";
    updateFields();
  });
  sku.addEventListener("change", updateFields);
  const choices = candidateChoices(item, sku);
  if (choices) skuField.append(choices);
  row.dataset.candidates = (item.candidates ?? []).join(",");
  row.append(number, skuField, quantityLabel, weightLabel, remove);
  lineList.append(row);
  return row;
}
// 訊息只寫品名、主檔有多種規格：在商品欄下方列出候選規格，點一下就選好（不自動猜）。
function candidateChoices(item, select) {
  const skus = (item.candidates ?? []).filter(sku => products.has(sku));
  if (item.sku || skus.length < 2) return null;
  const box = document.createElement("div");
  box.className = "line-candidates";
  const label = document.createElement("span");
  label.className = "line-candidates-label";
  label.textContent = "訊息寫「" + (item.name || products.get(skus[0]).name) + "」，主檔有 " + skus.length + " 種規格，請選：";
  box.append(label);
  for (const sku of skus) {
    const product = products.get(sku);
    const button = document.createElement("button");
    button.type = "button";
    button.className = "line-candidate";
    const available = availableFor(sku);
    button.textContent = product.spec + (available === undefined ? "" : " · 可用 " + stockAmount(Math.max(0, available), product));
    button.addEventListener("click", () => {
      reviewDirty = true;
      select.value = sku;
      box.hidden = true;
      updateFields();
    });
    box.append(button);
  }
  select.addEventListener("change", () => { box.hidden = !!select.value; });
  return box;
}
// 只有內容不同時才重建，避免自動更新時打斷正在操作的欄位。
function setLines(items) {
  const wanted = (items.length ? items : [{}]).map(item => ({sku:item.sku ?? "",
    quantity:item.quantity === "" || item.quantity == null ? "" : String(Number(item.quantity)),
    weight:item.weight == null ? "" : String(item.weight), candidates:(item.candidates ?? []).join(","),
    name:item.name ?? ""}));
  const current = lineRows().map(row => {
    const fields = rowFields(row);
    return {sku:fields.sku.value, quantity:fields.quantity.value, weight:fields.weight.value,
      candidates:row.dataset.candidates ?? "", name:row.dataset.name ?? ""};
  });
  if (JSON.stringify(wanted) === JSON.stringify(current)) return;
  lineList.replaceChildren();
  for (const item of wanted) {
    const row = addLineRow({...item, candidates:item.candidates ? item.candidates.split(",") : []});
    row.dataset.name = item.name;
  }
}
const draftLines = draft => draft.lines ?? (draft.sku ? [{sku:draft.sku, quantity:draft.quantity, weight:draft.weight}] : []);
// LINE／語音來源的自動擷取（server 帶 lines）；包裝單位對不上時數量留空。
function liveDraft(source) {
  const items = source.lines ?? (source.sku
    ? [{sku_id:source.sku, quantity:source.quantity, source_unit:source.source_unit, weight_kg:source.weight}] : []);
  // 品名有多種規格（例：高麗菜 3kg／5kg）時商品留空讓人選，但候選規格的單位都和訊息相同就照樣帶出數量。
  return {date:source.date, lines:items.map(item => {
    const candidates = item.sku_id ? [] : (item.candidates ?? []).filter(c => products.has(c.sku_id));
    const unitOk = item.sku_id ? products.get(item.sku_id)?.source_unit === item.source_unit
      : candidates.length > 0 && candidates.every(c => products.get(c.sku_id).source_unit === item.source_unit);
    return {sku:item.sku_id ?? "", quantity:unitOk ? item.quantity : "", weight:item.weight_kg ?? "",
      name:item.name ?? "", candidates:candidates.map(c => c.sku_id)};
  })};
}
function requestedGrams(product, row) {
  if (!product) return NaN;
  const {quantity, weight} = rowFields(row);
  if (product.mode === "actual_weight") return Math.round(weight.valueAsNumber * 1000);
  return Math.round(quantity.valueAsNumber * Number(product.factor) * 1000);
}
function quantityProblem(product, value) {
  if (!(value >= 0.001 && value <= 999999) || Math.abs(value - Math.round(value * 1000) / 1000) > 0.00000001) {
    return isWholeUnit(product) ? "請輸入整數的訂購數量（以整" + product.source_unit + "計）。"
      : "請輸入有效的訂購數量，必須介於 0.001 到 999999，最多三位小數。";
  }
  if (isWholeUnit(product) && !Number.isInteger(value)) {
    return "這個商品以整" + product.source_unit + "計算，不能訂 " + value + " " + product.source_unit + "。請輸入整數。";
  }
  return "";
}
function stockProblem(product, row) {
  const available = availableFor(product?.sku_id);
  const need = requestedGrams(product, row);
  if (available === undefined || !(need > 0) || need <= available) return "";
  return "庫存不足：本單需要 " + kgText(need) + "，目前可用只有 " + stockAmount(Math.max(0, available), product) +
    "（" + kgText(Math.max(0, available)) + "）。請減少數量，或先到 ② 進貨入庫。";
}
function updateFields() {
  const rows = lineRows();
  rows.forEach((row, index) => {
    const {quantity, weight, product} = rowFields(row);
    const weighted = product?.mode === "actual_weight";
    row.querySelector(".order-line-no").textContent = index + 1;
    row.querySelector(".line-weight-field").hidden = !weighted;
    weight.required = weighted;
    weight.disabled = !weighted;
    row.querySelector(".line-qty-label").textContent = product ? "訂購數量（" + product.source_unit + "）" : "訂購數量";
    quantity.step = isWholeUnit(product) ? "1" : "0.001";
    quantity.min = isWholeUnit(product) ? "1" : "0.001";
    row.querySelector(".line-remove").setAttribute("aria-label", "刪除第 " + (index + 1) + " 項");
  });
  const from = receivedDateOf(selected);
  get("date").min = from;
  get("date").max = addYear(from);
  get("dateHint").textContent = from ? "接單日 " + from + " 起一年內" : "";
  updateAvailability();
}
// 同一個商品重複列：回傳前面那一列的序號（從 0 起算），沒有重複回傳 -1。
function duplicateOf(rows, index) {
  const sku = rowFields(rows[index]).sku.value;
  return sku ? rows.slice(0, index).findIndex(row => rowFields(row).sku.value === sku) : -1;
}
function updateAvailability() {
  const status = statusOf(selected);
  const rows = lineRows();
  rows.forEach((row, index) => {
    const {quantity, product, hint} = rowFields(row);
    let problem = "";
    if (!product) {
      hint.textContent = "先選商品，這裡會顯示可用庫存。";
    } else if (status === "shipped") {
      hint.textContent = "已出貨，這筆訂單不再佔用庫存。";
    } else {
      const earlier = duplicateOf(rows, index);
      const available = availableFor(product.sku_id);
      problem = earlier >= 0 ? "和第 " + (earlier + 1) + " 項是同一個商品，請合併成一列。"
        : quantity.value && quantityProblem(product, quantity.valueAsNumber) || stockProblem(product, row);
      hint.textContent = problem || "目前可用：" + stockAmount(Math.max(0, available), product) +
        (isWholeUnit(product) ? "（" + kgText(Math.max(0, available)) + "）" : "");
    }
    hint.classList.toggle("error", !!problem);
  });
}
function updateReviewButtons(order) {
  const waitingForLine = selected === phone && orders.get(docId(phone))?.status !== "reserved"
    && orders.get(docId(phone))?.status !== "shipped";
  let reason = "";
  if (reviewSaving) reason = "正在寫入資料庫…";
  else if (selected.unsent_at) reason = "客戶已收回這則 LINE 訊息，不能新增或修改預留。如需釋放庫存，請按「取消訂單」。";
  else if (order?.status === "shipped") reason = "這筆訂單已出貨，不能再修改。出貨紀錄在 ③ 揀貨出貨。";
  else if (waitingForLine) reason = "這是電話改單：請先在左側選原 LINE 訂單（SRC-DEMO-01）按「確認並預留」，再回來套用改單。";
  get("confirm").disabled = !!reason;
  get("addLine").disabled = !!reason;
  showHint("confirmHint", reviewSaving ? "" : reason);
  get("cancel").disabled = reviewSaving;
}

function sourceButton(source, reserved = false) {
  const button = document.createElement("button");
  button.type = "button";
  button.dataset.briefSource = source.source_id;
  button.className = "source";
  button.setAttribute("aria-pressed", String(!selectedFaxOrderId && source === selected));
  const channel = document.createElement("small");
  channel.textContent = source.live ? (source.via === "LINE" ? "LINE 語音" + lineFriend(source) + " · " + source.received_at.slice(0, 16)
    : source.channel === "PHONE" ? "模擬電話錄音逐字稿 · " + source.call_date : "LINE" + lineFriend(source) + " · " + source.received_at.slice(0, 16))
    : ({LINE:"LINE 示範",PHONE:"模擬電話錄音逐字稿 · 改單",FAX:"傳真示範"})[source.channel];
  const original = document.createElement("strong");
  const raw = source.unsent_at ? "客戶已收回這則 LINE 訊息。" : source.raw_text;
  original.textContent = raw.length > 100 ? raw.slice(0, 100) + "…" : raw;
  const status = statusOf(source);
  channel.prepend(statusBadge(status), " ", sourceTag(sourceKind(source)), " ");
  if (source.merged_count > 1) channel.append(" · 合併 " + source.merged_count + " 則");
  if (source.customer_confirmed_at) {
    const ok = document.createElement("span");
    ok.className = "confirm-tag" + (source.changed_after_confirm ? " stale" : "");
    ok.textContent = source.changed_after_confirm ? "客戶確認後有修正" : "✓ 客戶已確認";
    channel.append(" ", ok);
  }
  if (source === phone && status === "pending" && orders.get(docId(phone))?.status === "reserved") {
    channel.append(" · 尚未套用");
  }
  button.append(channel, original);
  button.addEventListener("click", () => {
    selectedFaxOrderId = null;
    selected = source;
    reviewDirty = false;
    render();
    // 從「已預留訂單」頁點進來時，切回覆核頁（sidebar.js）
    if (reserved) { window.farmNav?.show("orders"); get("reviewHeading").focus(); }
    if (source.live) {
      feedback(source.unsent_at ? "客戶已收回訊息。請聯繫客戶釐清是否要取消預留。"
        : "請依照客戶原文，核對客戶、商品規格、數量與交貨日。");
    } else {
      feedback(source === phone && !orders.has(docId(source)) ? "請先確認原 LINE 訂單，再覆核電話改單。"
        : drafts[source.source_id] ? "已帶入模擬草稿，請核對後送出。" : "來源有歧義，請先向客戶確認商品與單位。");
    }
  });
  return button;
}

function faxOrderButton(order) {
  const button = document.createElement("button");
  button.type = "button";
  button.className = "source";
  button.setAttribute("aria-pressed", String(order.order_id === selectedFaxOrderId));
  const channel = document.createElement("small");
  channel.append(statusBadge(order.status), " ", sourceTag("fax"), " 傳真 · " + order.lines.length + " 個品項");
  if (order.creator_label?.includes("模擬展示")) channel.append(" · 模擬展示");
  const title = document.createElement("strong");
  const customer = customers.find(item => item.customer_id === order.customer_id);
  title.textContent = (customer?.display_name ?? order.customer_id) + " · " + order.original_name;
  if (order.order_no) channel.append(" · " + order.order_no);
  button.append(channel, title);
  button.addEventListener("click", () => {
    selectedFaxOrderId = order.order_id;
    render();
    window.farmNav?.show("orders");
    get("reviewHeading").focus();
  });
  return button;
}

function renderFaxPendingOrder(order) {
  const customer = customers.find(item => item.customer_id === order.customer_id);
  get("status").className = "pill badge badge-" + order.status;
  get("status").textContent = STATUS_LABELS[order.status];
  get("metadata").textContent = (customer?.display_name ?? order.customer_id) + " · 訂單編號 " + (order.order_no ?? order.order_id);
  get("original").textContent = order.notes ? "建單備註：" + order.notes : "";
  get("voiceReviewNote").hidden = true;
  const details = get("faxPendingOrderDetails");
  details.replaceChildren();
  const dates = document.createElement("p");
  dates.textContent = "文件訂單日 " + order.order_date + " · 收件 " + order.received_date + " · 交貨 " + order.delivery_date;
  const lines = document.createElement("ol");
  const pending = order.status === "pending";
  const label = pending ? "需求 " : "已預留 ";
  const totalBySku = new Map();
  for (const line of order.lines) {
    totalBySku.set(line.sku_id, (totalBySku.get(line.sku_id) ?? 0) + Math.round(Number(line.quantity_kg) * 1000));
  }
  for (const line of order.lines) {
    const row = document.createElement("li");
    const available = opening.get(line.sku_id) - heldBySku.get(line.sku_id);
    const gap = totalBySku.get(line.sku_id) - Math.max(0, available);
    row.textContent = [line.sku_id, line.name, line.specification, line.quantity + " " + line.source_unit,
      label + kgText(Math.round(Number(line.quantity_kg) * 1000)),
      "可用 " + kgText(available)].join(" · ");
    if (pending && gap > 0) {
      row.append(" · 尚缺 " + kgText(gap));
      row.classList.add("error");
    }
    lines.append(row);
  }
  const total = document.createElement("p");
  total.textContent = "總需求 " + kgText(order.total_grams);
  const trace = document.createElement("p");
  const original = document.createElement("a");
  original.href = "?" + new URLSearchParams({fax: order.fax_id}) + "#fax";
  original.textContent = "查看傳真原件";
  const review = document.createElement("a");
  review.href = "?" + new URLSearchParams({fax: order.fax_id, review: order.review_revision_no}) + "#fax";
  review.textContent = "建單核對版本 " + order.review_revision_no;
  trace.append(original, " · ", review, order.source_type === "MANUAL"
    ? " · 人工輸入" : " · 辨識第 " + order.source_attempt_no + " 次");
  const notice = document.createElement("p");
  notice.className = "caption";
  notice.textContent = "取消：按「取消整張傳真訂單」會釋放預留。修改：已預留的請先取消，再到傳真核對保存新版本並重新送出。"
    + "出貨：已預留後到「揀貨出貨」整單出貨。";
  details.append(dates, lines, total, trace);
  const pricing = accounting.fax(details, order);
  if (pending) {
    const action = document.createElement("button");
    action.type = "button";
    action.id = "faxReserveOrder";
    action.className = "btn";
    action.disabled = reservingFaxOrder !== null;
    action.textContent = reservingFaxOrder === order.order_id ? "正在檢查並預留…" : "確認並整單預留";
    action.addEventListener("click", () => submitFaxReservation(order.order_id, pricing?.collectAccounting?.()));
    details.append(action);
  }
  const cancel = document.createElement("button");
  cancel.type = "button";
  cancel.id = "faxCancelOrder";
  cancel.className = "btn quiet";
  cancel.disabled = reservingFaxOrder !== null;
  cancel.textContent = reservingFaxOrder === order.order_id ? "處理中…" : "取消整張傳真訂單";
  cancel.addEventListener("click", () => {
    if (window.confirm("確定取消整張傳真訂單？" + (pending ? "" : "已預留的庫存會釋放。"))) submitFaxCancel(order.order_id);
  });
  details.append(cancel);
  const note = document.createElement("p");
  note.className = "feedback";
  note.id = "faxReservationResult";
  note.setAttribute("role", "status");
  const message = faxReservationMessage?.id === order.order_id ? faxReservationMessage : null;
  note.classList.toggle("error", message?.error === true);
  note.textContent = message?.text ?? (pending ? "確認後，系統會重新檢查全部品項庫存。" : "整張訂單已完成預留。");
  details.append(note, notice);
}

async function submitFaxReservation(id, pricing) {
  if (reservingFaxOrder !== null) return;
  reservingFaxOrder = id;
  faxReservationMessage = null;
  render();
  try {
    const response = await fetch("fax-api.php?action=reserve-fax", {
      method: "POST", headers: {"Content-Type": "application/json"},
      body: JSON.stringify({order_id: id, pricing}),
    });
    const data = await response.json();
    if (data.shortages?.length) {
      const labels = data.shortages.map(item => item.sku_id + " 還缺 " + Number(item.shortage_kg).toFixed(3) + " kg");
      faxReservationMessage = {id, error: true, text: "整張訂單維持待覆核。缺貨：" + labels.join("、")};
    } else if (!response.ok || data.status !== "reserved") {
      const messages = {
        fax_order_master_changed: "商品規格或客戶主檔已變更：請點「建單核對版本」重新核對並保存新版本，再按「以新版本重新送出」，之後回來重新預留。",
        fax_order_review_blocked: "建單核對版本有待確認項目，請核對來源。",
        fax_order_source_mismatch: "訂單資料與建單來源不一致，請核對日期、客戶及來源。",
        fax_order_line_mismatch: "訂單明細與建單來源不一致，請核對 SKU、數量及需求重量。",
        fax_order_status_conflict: "目前訂單狀態無法預留，請重新讀取。",
        fax_order_not_found: "找不到此傳真訂單，請重新讀取。",
        fax_stock_unavailable: "無法核對部分商品庫存，請重新讀取。",
        invalid_fax_order: "傳真訂單編號格式不正確，請重新讀取。",
        order_link_conflict: "這份傳真已連到其他訂單或來源編號不一致，請重新讀取。",
        order_migration_required: "傳真建單資料表尚未安裝。",
        feature_disabled: "此功能尚未開放。",
      };
      faxReservationMessage = {id, error: true, text: (data.error === "accounting_price_invalid" ? data.detail : messages[data.error]) ?? "無法確認預留結果，請重新讀取後再試。"};
    } else {
      faxReservationMessage = {id, text: data.already_reserved ? "整張訂單已預留，請查閱既有結果。" : "已完成整單預留。"};
    }
    await request();
  } catch {
    faxReservationMessage = {id, error: true, text: "目前無法確認最新狀態，請按「重新讀取」核對結果。"};
  } finally {
    reservingFaxOrder = null;
    render();
  }
}

async function submitFaxCancel(id) {
  if (reservingFaxOrder !== null) return;
  reservingFaxOrder = id;
  faxReservationMessage = null;
  render();
  try {
    const response = await fetch("fax-api.php?action=cancel-fax", {
      method: "POST", headers: {"Content-Type": "application/json"},
      body: JSON.stringify({order_id: id}),
    });
    const data = await response.json();
    if (!response.ok || data.status !== "cancelled") {
      const messages = {
        fax_order_status_conflict: "這張訂單已出貨或狀態已變更，無法取消。請重新讀取。",
        fax_order_not_found: "找不到此傳真訂單，請重新讀取。",
        fax_order_source_mismatch: "訂單與傳真來源不一致，請重新讀取。",
        invalid_fax_order: "傳真訂單編號格式不正確，請重新讀取。",
      };
      faxReservationMessage = {id, error: true, text: messages[data.error] ?? "無法確認取消結果，請重新讀取後再試。"};
    } else {
      faxReservationMessage = {id, text: data.already_cancelled ? "這張訂單先前已取消。" : "已取消整張傳真訂單並釋放預留。"};
    }
    await request();
  } catch {
    faxReservationMessage = {id, error: true, text: "目前無法確認最新狀態，請按「重新讀取」核對結果。"};
  } finally {
    reservingFaxOrder = null;
    render();
  }
}

document.addEventListener("farm:fax-order-created", event => {
  selectedFaxOrderId = event.detail.order_id;
  request().catch(error => feedback(error.message, true));
});

// 待辦每一筆旁邊的「刪除」：LINE／電話來源標記刪除，傳真待覆核單走整張取消；示範資料不提供。
function withDelete(button, label, onDelete) {
  const item = document.createElement("div");
  item.className = "queue-item";
  const remove = document.createElement("button");
  remove.type = "button";
  remove.className = "queue-delete";
  remove.textContent = "刪除";
  remove.setAttribute("aria-label", "刪除這筆訂單：" + label);
  remove.disabled = reviewSaving || reservingFaxOrder !== null;
  remove.addEventListener("click", event => {
    event.stopPropagation();
    onDelete();
  });
  item.append(button, remove);
  return item;
}

async function dismissSource(source) {
  const text = source.raw_text?.length > 40 ? source.raw_text.slice(0, 40) + "…" : source.raw_text ?? "";
  if (!window.confirm("確定要從待辦刪除這筆訂單？\n\n" + text + "\n\n刪除後不會再出現在待辦清單。")) return;
  reviewSaving = true;
  render();
  try {
    // 合併的草稿：同一筆的每則訊息都刪除
    for (const member of source.merged_sources ?? [{source_id: source.source_id}]) {
      await request({action: "dismiss", source: member.source_id});
    }
    feedback("已從待辦刪除這筆訂單。");
  } catch (error) {
    feedback(error.message, true);
  } finally {
    reviewSaving = false;
    render();
  }
}

async function restoreSource(sourceId) {
  reviewSaving = true;
  render();
  try {
    await request({action: "restore", source: sourceId});
    feedback("已復原，這筆訂單回到接單待辦。");
  } catch (error) {
    feedback(error.message, true);
  } finally {
    reviewSaving = false;
    render();
  }
}

async function saveFilter(payload, message) {
  reviewSaving = true;
  render();
  try {
    await request(payload);
    feedback(message);
  } catch (error) {
    feedback(error.message, true);
  } finally {
    reviewSaving = false;
    render();
  }
}

function renderFiltered() {
  get("filterSummary").textContent = "🚫 過濾區 " + filtered.length + " 筆";
  const input = get("filterKeywords");
  const keywordText = filterKeywords.join("、");
  // 使用者正在改的關鍵字不要被自動更新蓋掉
  if (document.activeElement !== input && filterKeywordsShown !== keywordText) {
    input.value = keywordText;
    filterKeywordsShown = keywordText;
  }
  get("filterKeywordsSave").disabled = reviewSaving;
  get("filterQueue").replaceChildren(...filtered.map(item => {
    const row = document.createElement("li");
    row.className = "trash-item";
    const info = document.createElement("div");
    const meta = document.createElement("small");
    const who = item.sender_code && lineFriendNames[item.sender_code] ? "「" + lineFriendNames[item.sender_code] + "」" : "";
    meta.textContent = (item.channel === "PHONE" ? (item.via === "LINE" ? "LINE 語音" : "電話") : "LINE") + who
      + " · " + String(item.received_at).slice(5, 16)
      + (item.rule && item.rule !== "keyword" ? " · " + item.keyword : " · 關鍵字「" + item.keyword + "」");
    const text = document.createElement("strong");
    const raw = item.raw_text ?? "";
    text.textContent = raw.length > 60 ? raw.slice(0, 60) + "…" : raw;
    info.append(meta, text);
    const keep = document.createElement("button");
    keep.type = "button";
    keep.className = "btn quiet trash-restore";
    keep.textContent = "放回待辦";
    keep.disabled = reviewSaving;
    keep.addEventListener("click", () => saveFilter({action: "filter_keep", source: item.source_id}, "已放回接單待辦。"));
    row.append(info, keep);
    return row;
  }));
}

// 查訂單編號：新號、改號前的舊號（已推播的 YYYYMMDD-NNN、舊內部單號 ORD-…）都找得到（api.php?order_lookup=）。
get("orderLookup")?.addEventListener("submit", async event => {
  event.preventDefault();
  const term = get("orderLookupInput").value.trim();
  const result = get("orderLookupResult");
  if (!term) { result.textContent = "請輸入訂單編號。"; return; }
  result.textContent = "查詢中…";
  try {
    const response = await fetch("api.php?order_lookup=" + encodeURIComponent(term), {cache: "no-store"});
    const data = await response.json();
    if (!response.ok) throw new Error(data.error || "找不到這個訂單編號。");
    const order = data.order;
    const name = String(order.customer_name ?? order.customer_id).replace(/（虛構）$/, "");
    const old = (order.old_numbers ?? []).filter(number => number !== order.order_no);
    result.textContent = (order.order_no ?? order.order_id) + " · " + name + " · " + (STATUS_LABELS[order.status] ?? order.status)
      + " · " + ({LINE: "LINE", PHONE: "電話", FAX: "傳真"}[order.channel] ?? order.channel)
      + " · 接單 " + order.received_date + " · 交貨 " + order.delivery_date
      + (String(order.matched_by).startsWith("old_no") ? "（以舊編號 " + term + " 找到）" : "")
      + (old.length ? " · 舊編號 " + old.join("、") : "")
      + (order.notified_old?.length ? " · 客戶 LINE 收到的是舊編號 " + order.notified_old.join("、") : "");
  } catch (error) {
    result.textContent = error.message;
  }
});

get("filterKeywordsSave").addEventListener("click", () => {
  filterKeywordsShown = null;
  saveFilter({action: "filter_keywords", keywords: get("filterKeywords").value}, "已更新過濾關鍵字。");
});

function renderTrash() {
  get("trashBox").hidden = trash.length === 0;
  get("trashSummary").textContent = "🗑 垃圾桶 " + trash.length + " 筆（點開可復原）";
  get("trashQueue").replaceChildren(...trash.map(item => {
    const demo = inbox.sources.find(source => source.source_id === item.source_id);
    const row = document.createElement("li");
    row.className = "trash-item";
    const info = document.createElement("div");
    const meta = document.createElement("small");
    const channel = demo ? ({LINE:"LINE 示範",PHONE:"電話 · 改單",FAX:"傳真示範"})[demo.channel]
      : item.channel === "PHONE" ? "電話／語音" : "LINE";
    meta.textContent = channel + " · 刪除於 " + String(item.dismissed_at).slice(5, 16);
    const text = document.createElement("strong");
    const raw = (demo ? demo.raw_text : item.raw_text) ?? item.source_id;
    text.textContent = raw.length > 60 ? raw.slice(0, 60) + "…" : raw;
    info.append(meta, text);
    const restore = document.createElement("button");
    restore.type = "button";
    restore.className = "btn quiet trash-restore";
    restore.textContent = "復原";
    restore.disabled = reviewSaving;
    restore.addEventListener("click", () => restoreSource(item.source_id));
    row.append(info, restore);
    return row;
  }));
}

function pendingSourceItem(source) {
  const button = sourceButton(source);
  const label = (source.raw_text ?? source.source_id).slice(0, 30);
  return withDelete(button, label, () => dismissSource(source));
}

// ① 接單：各來源一頁，只列該來源收到的訊息；點一筆切到「② 訂單覆核」。
function renderChannels(kindCount) {
  const all = [...liveSources, ...demoSources()];
  for (const [kind, key] of [["phone", "ch-phone"], ["line", "ch-line"], ["voice", "ch-voice"]]) {
    const sources = all.filter(source => sourceKind(source) === kind);
    get(key + "-list").replaceChildren(...sources.map(source => {
      const button = sourceButton(source, true);
      delete button.dataset.briefSource;
      return button;
    }));
    get(key + "-empty").hidden = sources.length > 0;
    get(key + "-count").textContent = kindCount(kind) + " 筆待覆核";
  }
  get("ch-voice-jobs").replaceChildren(...lineAudioJobList.map(job => {
    const row = document.createElement("li");
    row.className = "trash-item";
    const info = document.createElement("div");
    const meta = document.createElement("small");
    meta.textContent = "LINE 語音" + (job.sender_code && lineFriendNames[job.sender_code] ? "「" + lineFriendNames[job.sender_code] + "」" : "")
      + " · " + String(job.received_at).slice(5, 16);
    const text = document.createElement("strong");
    text.textContent = job.status === "failed" ? "無法轉寫：" + (job.last_error ?? "原因不明") + "，請直接聯絡客戶。" : "轉文字中…";
    info.append(meta, text);
    row.append(info);
    return row;
  }));
  get("chFaxCount").textContent = kindCount("fax") + " 筆待覆核";
}

function renderQueues() {
  const pending = faxPendingOrders.map(order => withDelete(faxOrderButton(order), "傳真 " + order.original_name, () => {
    if (window.confirm("確定要刪除這張傳真訂單？（會整張取消）")) submitFaxCancel(order.order_id);
  }));
  const pendingKinds = faxPendingOrders.map(() => "fax");
  const shipped = [];
  const reserved = new Map();
  for (const source of [...liveSources, ...demoSources()]) {
    const id = docId(source);
    const status = orders.get(id)?.status;
    if (status === "reserved") {
      if (!reserved.has(id)) reserved.set(id, []);
      reserved.get(id).push(source);
    } else if (status === "shipped") {
      shipped.push(sourceButton(source));
    } else {
      pending.push(pendingSourceItem(source));
      pendingKinds.push(sourceKind(source));
    }
  }
  // 依來源篩選（只影響顯示；筆數徽章仍是全部來源）
  const kindCount = kind => pendingKinds.filter(item => item === kind).length;
  get("queueFilter").replaceChildren(...["all", ...Object.keys(SOURCE_KINDS)].map(kind => {
    const chip = document.createElement("button");
    chip.type = "button";
    chip.className = "filter-chip" + (kind === "all" ? "" : " tag-" + kind);
    chip.setAttribute("aria-pressed", String(queueSourceFilter === kind));
    chip.textContent = (kind === "all" ? "全部" : SOURCE_KINDS[kind]) + " " + (kind === "all" ? pending.length : kindCount(kind));
    chip.addEventListener("click", () => { queueSourceFilter = kind; renderQueues(); });
    return chip;
  }));
  const shown = pending.filter((item, index) => queueSourceFilter === "all" || pendingKinds[index] === queueSourceFilter);
  get("queue").replaceChildren(...shown);
  get("queueEmpty").hidden = shown.length > 0;
  get("queueEmpty").textContent = queueSourceFilter === "all" ? "目前沒有待覆核的訂單。"
    : "目前沒有" + SOURCE_KINDS[queueSourceFilter] + "的待覆核訂單。";
  get("queueCount").textContent = pending.length + " 筆";
  renderChannels(kindCount);
  get("shippedBox").hidden = shipped.length === 0;
  get("shippedSummary").textContent = "已出貨 " + shipped.length + " 筆（點開查看）";
  get("shippedQueue").replaceChildren(...shipped);
  renderTrash();
  renderFiltered();
  const reservedCount = reserved.size + faxReservedOrders.length;
  get("reservedEmpty").hidden = reservedCount > 0;
  get("reservedCount").hidden = reservedCount === 0;
  get("reservedCount").textContent = reservedCount + " 筆";
  get("reservedQueue").replaceChildren(...[...reserved].map(([id, sources]) => {
    const order = orders.get(id);
    const customer = customers.find(item => item.customer_id === sources[0].customer_id);
    const card = document.createElement("li");
    card.className = "reserved-order";
    const title = document.createElement("h3");
    title.textContent = customer?.display_name ?? id;
    if (order.order_no) {
      const number = document.createElement("span");
      number.className = "order-no";
      number.textContent = order.order_no;
      title.append(" ", number);
    }
    const details = document.createElement("p");
    details.className = "caption";
    details.textContent = order.lines.map(item => display(item.sku) + " × " + Number(item.quantity) + " "
      + products.get(item.sku).source_unit).join("、") + " · " + order.date + " 交貨";
    card.append(title, details, ...sources.map(source => sourceButton(source, true)));
    return card;
  }), ...faxReservedOrders.map(order => {
    const card = document.createElement("li");
    card.className = "reserved-order";
    card.append(faxOrderButton(order));
    return card;
  }));
}

function render() {
  const faxOrder = shownFaxOrders().find(order => order.order_id === selectedFaxOrderId);
  get("review").hidden = Boolean(faxOrder);
  get("faxPendingOrderDetails").hidden = !faxOrder;
  if (faxOrder) {
    renderFaxPendingOrder(faxOrder);
    renderQueues();
    renderStock();
    renderSummary();
    return;
  }
  const id = docId(selected);
  const order = orders.get(id);
  const status = statusOf(selected);
  get("status").textContent = STATUS_LABELS[status] +
    (status === "pending" && !selected.live && !drafts[selected.source_id] ? "（需先向客戶確認）" : "");
  get("status").className = "pill badge badge-" + status;
  get("confirm").textContent = selected.unsent_at ? "訊息已收回" : status === "shipped" ? "已出貨"
    : selected === phone && status === "pending" && order?.status === "reserved" ? "套用改單並更新預留"
    : status === "reserved" ? "更新預留" : status === "cancelled" ? "重新預留" : "確認並預留";
  updateReviewButtons(order);
  get("cancel").hidden = order?.status !== "reserved";
  renderQueues();
  const customer = customers.find(item => item.customer_id === selected.customer_id);
  const isAudio = selected.live && selected.channel === "PHONE";
  const origin = isAudio && selected.via === "LINE" ? "LINE 語音 · " + selected.received_at.slice(0, 16)
    : isAudio ? "電話錄音 · " + selected.call_date
    : selected.live ? "LINE · " + selected.received_at.slice(0, 16) : selected.source_id;
  const sender = !selected.sender_code || selected.customer_id ? "" : lineFriendNames[selected.sender_code]
    ? " · LINE 名稱「" + lineFriendNames[selected.sender_code] + "」" : " · 聯絡代碼 " + selected.sender_code;
  get("metadata").textContent = (customer?.display_name ?? "請選擇客戶") + " · " + origin + sender;
  let notice = get("orderNotification");
  if (!notice) {
    notice = document.createElement("div"); notice.id = "orderNotification";
    get("metadata").after(notice);
  }
  notice.replaceChildren();
  if (order?.order_no && !order?.notification) {
    const label = document.createElement("p");
    label.textContent = "訂單編號：" + order.order_no;
    notice.append(label);
  }
  if (order?.notification) {
    const n = order.notification;
    const label = document.createElement("p");
    label.textContent = "訂單編號：" + (order.order_no ?? n.public_number) + " · " + (n.status === "sent" ? "LINE 確認通知已送出" : n.error_text || "LINE 確認通知待送出");
    // 改號前已推播給客戶的舊編號：客戶手上是舊號（不會自動再推播新號）
    if (order.notified_old?.length) label.textContent += "（客戶 LINE 收到的是舊編號 " + order.notified_old.join("、") + "）";
    notice.append(label);
    if (n.status !== "sent" && order.status === "reserved") {
      const retry = document.createElement("button"); retry.type = "button"; retry.textContent = "重試 LINE 通知";
      retry.addEventListener("click", async () => {
        retry.disabled = true;
        await save({action:"retry-order-notification", source:id}, "已重新檢查通知狀態，訂單預留不變。");
      });
      notice.append(retry);
    }
  }
  get("original").textContent = selected.unsent_at ? "客戶已收回這則 LINE 訊息。" : selected.raw_text;
  renderDraftInfo(order);
  const player = get("voiceAudio");
  const audioUrl = isAudio && Number(selected.has_audio) ? "voice-audio.php?source_id=" + encodeURIComponent(selected.source_id) : "";
  player.hidden = !audioUrl;
  if (player.dataset.src !== audioUrl) {
    player.dataset.src = audioUrl;
    if (audioUrl) player.src = audioUrl; else player.removeAttribute("src");
  }
  const heard = (selected.lines ?? []).filter(item => item.quantity && item.source_unit);
  const shownQuantity = !selected.live ? ""
    : (selected.lines?.length ?? 0) > 1 ? "辨識的品項：" + selected.lines.map(item => (item.name ?? "未確認商品")
      + (item.quantity && item.source_unit ? " " + Number(item.quantity) + " " + item.source_unit : "")).join("、") + "。 "
    : heard.length ? "辨識的數量：" + Number(heard[0].quantity) + " " + heard[0].source_unit + "。 "
    : selected.quantity && selected.source_unit ? "辨識的數量：" + Number(selected.quantity) + " " + selected.source_unit + "。 " : "";
  const showNote = selected.live && !!selected.review_note && status === "pending";
  get("voiceReviewNote").hidden = !showNote;
  get("voiceReviewNote").textContent = showNote ? shownQuantity + selected.review_note : "";
  get("orderCustomerField").hidden = !selected.live;
  get("orderCustomer").disabled = !selected.live || !!selected.unsent_at || order?.status === "shipped";
  if (!reviewDirty) get("orderCustomer").value = selected.customer_id ?? "";
  if (selected.attachment_path) {
    const image = document.createElement("img");
    image.src = selected.attachment_path;
    image.alt = "傳真原始附件";
    get("original").append(image);
  }
  const draft = selected === phone && order?.source !== phone.source_id ? drafts[phone.source_id]
    : order ?? drafts[selected.source_id] ?? (selected.live ? liveDraft(selected) : {});
  if (!reviewDirty || !lineRows().length) {
    setLines(draftLines(draft));
    get("date").value = draft.date ?? "";
  }
  if (!reviewDirty) renderAddress(order, true);
  else renderAddress(order, false);
  updateFields();
  renderStock();
  renderSummary();
  // line-links.js：顯示「依 LINE 綁定自動帶入」與更新綁定的提示。
  document.dispatchEvent(new CustomEvent("farm:render", {detail:{selected, order}}));
}
function stockLevel(product) {
  const available = opening.get(product.sku_id) - heldBySku.get(product.sku_id);
  const unit = product.mode === "fixed" && Number(product.factor) > 0 ? Math.round(Number(product.factor) * 1000) : 1000;
  return available < unit ? "out" : available < unit * 3 ? "low" : "ok";
}
function renderSummary() {
  if (get("summary").dataset.briefScope) return;
  const sources = [...liveSources, ...demoSources()];
  get("sumPending").textContent = sources.filter(source => statusOf(source) === "pending").length + faxPendingOrders.length;
  const reserved = [...orders.values()].filter(order => order.status === "reserved").concat(faxReservedOrders);
  get("sumReserved").textContent = reserved.length;
  const today = new Intl.DateTimeFormat("sv-SE",{timeZone:"Asia/Taipei"}).format(new Date());
  get("sumToShip").textContent = reserved.filter(order => {
    const due = order.delivery_date || order.date;
    return due && due <= today;
  }).length;
  get("sumToShipNote").textContent = "筆交貨日已到（共 " + reserved.length + " 筆可出貨）";
  const levels = master.products.map(stockLevel);
  const out = levels.filter(level => level === "out").length;
  get("sumShort").textContent = out;
  get("sumShortNote").textContent = "項可用不到 1 單位" + (levels.includes("low") ? "，另 " + levels.filter(level => level === "low").length + " 項偏低" : "");
  get("sumShortItem").classList.toggle("alert", out > 0);
}
function renderStock() {
  const category = get("stockCategory").value;
  const rank = {out:0, low:1, ok:2};
  // 不足、偏低的品項排在最前面，其餘維持商品編號順序。
  const items = master.products.filter(product => !category || product.category === category)
    .map((product, index) => ({product, index, level:rank[stockLevel(product)]}))
    .sort((a, b) => a.level - b.level || a.index - b.index).map(item => item.product);
  get("stock").replaceChildren(...items.map(product => {
    const sku = product.sku_id;
    const row = document.createElement("tr");
    const onHand = opening.get(sku);
    const held = heldBySku.get(sku);
    const amounts = [onHand, held, onHand - held].map(amount => stockAmount(amount, product));
    const values = [display(sku), product.category, product.barcode, ...amounts];
    for (const value of values) row.insertCell().textContent = value;
    const level = stockLevel(product);
    if (level !== "ok") {
      row.className = "stock-" + level;
      const tag = document.createElement("span");
      tag.className = "stock-tag";
      tag.textContent = level === "out" ? "不足" : "偏低";
      row.lastChild.prepend(tag, " ");
    }
    return row;
  }));
}
get("stockCategory").addEventListener("change", renderStock);
get("addLine").addEventListener("click", () => {
  reviewDirty = true;
  const row = addLineRow();
  updateFields();
  row.querySelector(".line-sku").focus();
});
get("review").addEventListener("input", () => {
  reviewDirty = true;
  updateAvailability();
});
// 合併的 LINE 訊息（可展開原文、從某一則拆開）與客戶「確認」狀態
function renderDraftInfo(order) {
  const box = get("draftInfo");
  box.replaceChildren();
  const pending = order?.status !== "reserved" && order?.status !== "shipped";
  if (selected.customer_confirmed_at) {
    const ok = document.createElement("p");
    ok.className = "confirm-tag" + (selected.changed_after_confirm ? " stale" : "");
    ok.textContent = selected.changed_after_confirm
      ? "客戶曾回覆「確認」（" + String(selected.customer_confirmed_at).slice(5, 16) + "），之後又傳了修正，請再核對。"
      : "✓ 客戶已確認（" + String(selected.customer_confirmed_at).slice(5, 16) + " 回覆「確認」）";
    box.append(ok);
  }
  if (selected.merged_count > 1) {
    const details = document.createElement("details");
    details.className = "merged-box";
    const summary = document.createElement("summary");
    summary.textContent = "合併 " + selected.merged_count + " 則訊息（點開看原文）";
    const list = document.createElement("ol");
    selected.merged_sources.forEach((member, index) => {
      const item = document.createElement("li");
      const when = document.createElement("small");
      when.textContent = String(member.received_at).slice(5, 16) + " ";
      const text = document.createElement("span");
      text.textContent = member.raw_text ?? "";
      item.append(when, text);
      if (index > 0 && pending && selected.live) {
        const split = document.createElement("button");
        split.type = "button";
        split.className = "btn-link";
        split.textContent = "從這則拆開成另一筆";
        split.addEventListener("click", () => saveFilter({action: "draft_split", source: member.source_id}, "已拆開，從這則起變成另一筆待覆核。"));
        item.append(" ", split);
      }
      list.append(item);
    });
    details.append(summary, list);
    box.append(details);
  }
  if (selected.live && draftSplits.has(selected.source_id) && pending) {
    const undo = document.createElement("button");
    undo.type = "button";
    undo.className = "btn-link";
    undo.textContent = "這筆是手動拆開的，改回與前一則合併";
    undo.addEventListener("click", () => saveFilter({action: "draft_unsplit", source: selected.source_id}, "已改回合併。"));
    box.append(undo);
  }
  box.hidden = !box.childElementCount;
}
// 送貨地址：客戶主檔的地址（預設排第一）或手動輸入；訂單已有地址就顯示訂單的
function reviewCustomerId(order) {
  return get("orderCustomer").value || order?.customer_id || selected.customer_id || "";
}
function renderAddress(order, reset) {
  const field = get("orderAddressField");
  field.hidden = Boolean(selectedFaxOrderId);
  const customer = reviewCustomerId(order);
  const list = customerAddressMap[customer] ?? [];
  const select = get("orderAddress");
  const text = get("orderAddressText");
  const previous = select.value;
  select.replaceChildren(...list.map(address => new Option((address.label ? address.label + "：" : "") + address.address
    + (address.is_default ? "（預設）" : ""), String(address.address_id))), new Option("其他地址（手動輸入）", "manual"));
  if (reset) {
    // 已存的訂單地址優先；還沒預留：客戶有預設地址一律先帶預設（訊息裡寫的地址只當提示，可一鍵改用）
    const typed = order?.delivery_address_id ? null : order?.delivery_address ?? (list.length ? null : selected.delivery_address_text) ?? null;
    if (order?.delivery_address_id && list.some(a => a.address_id === order.delivery_address_id)) select.value = String(order.delivery_address_id);
    else if (typed) { select.value = "manual"; text.value = typed; }
    else if (list.length) select.value = String(list[0].address_id);
    else { select.value = "manual"; text.value = ""; }
  } else if ([...select.options].some(o => o.value === previous)) {
    select.value = previous;
  }
  text.hidden = select.value !== "manual";
  const locked = order?.status === "shipped" || !!selected.unsent_at;
  select.disabled = text.disabled = locked;
  const hint = get("orderAddressHint");
  const mentioned = (selected.delivery_address_text ?? "").trim();
  hint.textContent = !customer ? "先選客戶，才會列出客戶的送貨地址。"
    : list.length ? "" : "這位客戶還沒有存送貨地址，可以手動輸入，或到「設定 › 客戶送貨地址」新增。";
  const usingMentioned = select.value === "manual" && text.value.trim() === mentioned;
  if (customer && list.length && mentioned && !usingMentioned && !list.some(a => a.address === mentioned)) {
    hint.append("訊息內提到地址：" + mentioned + " ");
    const use = document.createElement("button");
    use.type = "button";
    use.className = "address-use";
    use.textContent = "改用這個地址";
    use.disabled = locked;
    use.addEventListener("click", () => {
      reviewDirty = true;
      select.value = "manual";
      text.value = mentioned;
      renderAddress(order, false);
    });
    hint.append(use);
  }
}
function addressPayload() {
  const value = get("orderAddress").value;
  return value === "manual" ? {delivery_address: get("orderAddressText").value.trim()} : value ? {delivery_address_id: Number(value)} : {};
}
get("orderAddress").addEventListener("change", () => {
  reviewDirty = true;
  get("orderAddressText").hidden = get("orderAddress").value !== "manual";
  if (get("orderAddress").value === "manual") get("orderAddressText").focus();
});
get("orderCustomer").addEventListener("change", () => renderAddress(orders.get(docId(selected)), true));

async function save(data, message) {
  if (reviewSaving || (data.action === "reserve" && get("confirm").disabled)) return;
  reviewSaving = true;
  updateReviewButtons(orders.get(docId(selected)));
  try {
    await request({source:selected.source_id, ...data});
    reviewDirty = false;
    render();
    feedback(message);
  } catch (error) {
    feedback(error.message, true);
  } finally {
    reviewSaving = false;
    updateReviewButtons(orders.get(docId(selected)));
  }
}
get("review").addEventListener("submit", event => {
  event.preventDefault();
  const fail = (message, field) => {
    feedback(message, true);
    field.focus();
  };
  if (!get("orderCustomer").disabled && !get("orderCustomer").validity.valid) {
    return fail("請先選擇這筆需求對應的客戶。", get("orderCustomer"));
  }
  const rows = lineRows();
  for (const [index, row] of rows.entries()) {
    const {sku, quantity, weight, product} = rowFields(row);
    const label = rows.length > 1 ? "第 " + (index + 1) + " 項：" : "";
    if (!product) return fail(label + "請先選擇商品與包裝規格，例如「高麗菜 · 5 kg／箱」。", sku);
    const problem = quantityProblem(product, quantity.valueAsNumber);
    if (problem) return fail(label + problem, quantity);
    if (!weight.disabled && !weight.validity.valid) {
      return fail(label + "此商品需要實秤。請輸入這個品項的總重量（kg），介於 0.001 到 999999，最多三位小數。", weight);
    }
    const earlier = duplicateOf(rows, index);
    if (earlier >= 0) return fail(label + "和第 " + (earlier + 1) + " 項是同一個商品，請合併成一列。", sku);
    const shortage = stockProblem(product, row);
    if (shortage) return fail(label + shortage, quantity);
  }
  if (!get("date").validity.valid) {
    return fail("請填寫有效的交貨日期（" + get("dateHint").textContent + "）。", get("date"));
  }
  save({action:"reserve", customer_id:get("orderCustomer").value, date:get("date").value,
    lines:rows.map(row => {
      const {sku, quantity, weight} = rowFields(row);
      return {sku:sku.value, quantity:quantity.value, weight:weight.disabled ? "" : weight.value};
    }), pricing:accounting.pricing(), ...addressPayload(),
    merged_sources:(selected.merged_sources ?? []).map(member => member.source_id)}, "已將預留寫入資料庫。");
});
get("cancel").addEventListener("click", () => save({action:"cancel"}, "已取消訂單並釋放預留。"));
function reloadStatus(message, error = false) {
  get("reloadStatus").textContent = message;
  get("reloadStatus").classList.toggle("error", error);
}
async function refreshAutomatically() {
  if (document.hidden || activeRequests || reservingFaxOrder !== null) return;
  try {
    if (await request(undefined, {automatic:true}) && autoRefreshFailed) {
      autoRefreshFailed = false;
      reloadStatus("已恢復自動更新。");
    }
  } catch {
    if (!autoRefreshFailed) reloadStatus("暫時無法自動更新，稍後會重試。", true);
    autoRefreshFailed = true;
  }
}
get("reset").addEventListener("click", () => {
  reloadStatus("讀取中…");
  request().then(() => {
    autoRefreshFailed = false;
    reloadStatus("已重新讀取資料庫（" + new Date().toLocaleTimeString("zh-TW", {hour12:false}) + "）。");
  }).catch(error => reloadStatus(error.message, true));
});
get("confirm").disabled = true;
document.addEventListener("DOMContentLoaded", () => {
  request().catch(error => {
    autoRefreshFailed = true;
    reloadStatus(error.message, true);
  });
  window.setInterval(refreshAutomatically, AUTO_REFRESH_INTERVAL);
  document.addEventListener("visibilitychange", refreshAutomatically);
});
