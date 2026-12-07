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
let customers = master.customers;
let selected = line;
let reviewSaving = false;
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
    orders.set(order.id, {...order, weight: order.quantity_kg,
      source: order.id === line.source_id && order.channel === "PHONE" ? phone.source_id : order.id});
  }
  liveSources = [
    ...(state.line_sources ?? []).map(source => ({...source, channel:"LINE", live:true})),
    ...(state.phone_sources ?? []).map(source => ({...source, channel:"PHONE", live:true})),
  ].sort((a,b) => b.received_at.localeCompare(a.received_at));
  if (selected.live) selected = liveSources.find(source => source.source_id === selected.source_id) ?? line;
  customers = state.customers ?? master.customers;
  get("orderCustomer").replaceChildren(new Option("請選擇訂購客戶", ""),
    ...customers.map(customer => new Option(customer.display_name + " · " + customer.customer_id, customer.customer_id)));
  get("lineStatus").textContent = state.line_ready
    ? "LINE 收件已啟用。按「重新讀取」查看最新訊息。"
    : "LINE 官方帳號尚未連線。下方可操作示範訂單。";
  get("sku").replaceChildren(new Option("請選擇商品", ""));
  for (const category of new Set(master.products.map(product => product.category))) {
    const group = document.createElement("optgroup");
    group.label = category;
    for (const product of master.products.filter(item => item.category === category)) {
      group.append(new Option(display(product.sku_id), product.sku_id));
    }
    get("sku").append(group);
  }
  render();
  document.dispatchEvent(new CustomEvent("farm:state", {detail:state}));
}
async function request(payload) {
  let response;
  try {
    response = await fetch("api.php", payload ? {
      method:"POST", headers:{"Content-Type":"application/json"}, body:JSON.stringify(payload)
    } : undefined);
  } catch {
    throw new Error("連不到工作台伺服器。請確認本機服務正在執行，再按「重新讀取」核對訂單狀態。");
  }
  const state = await response.json().catch(() => null);
  if (!response.ok || !state) {
    throw new Error(state?.error ?? "伺服器回應異常（HTTP " + response.status + "）。請按「重新讀取」核對訂單狀態後再試。");
  }
  loadState(state);
}
function updateFields() {
  const rule = rules.get(get("sku").value);
  const weighted = rule?.mode === "actual_weight";
  get("weightField").hidden = !weighted;
  get("weight").required = weighted;
  get("weight").disabled = !weighted;
  get("quantityLabel").textContent = rule ? "訂購數量（" + rule.source_unit + "）" : "訂購數量";
}
function updateReviewButtons(order) {
  get("confirm").disabled = reviewSaving || !!selected.unsent_at || order?.status === "shipped";
  get("cancel").disabled = reviewSaving;
}

function sourceButton(source, reserved = false) {
  const button = document.createElement("button");
  button.type = "button";
  button.className = "source";
  button.setAttribute("aria-pressed", String(source === selected));
  const channel = document.createElement("small");
  channel.textContent = source.live ? (source.channel === "PHONE" ? "電話錄音 · " + source.call_date : "LINE · " + source.received_at.slice(0, 16))
    : ({LINE:"LINE 示範",PHONE:"電話 · 改單",FAX:"傳真"})[source.channel];
  const original = document.createElement("strong");
  const raw = source.unsent_at ? "客戶已收回這則 LINE 訊息。" : source.raw_text;
  original.textContent = raw.length > 100 ? raw.slice(0, 100) + "…" : raw;
  button.append(channel, original);
  button.addEventListener("click", () => {
    selected = source;
    render();
    if (reserved) get("reviewHeading").focus();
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

function renderQueues() {
  const pending = [];
  const reserved = new Map();
  for (const source of [...liveSources, ...inbox.sources]) {
    const id = docId(source);
    if (orders.get(id)?.status === "reserved") {
      if (!reserved.has(id)) reserved.set(id, []);
      reserved.get(id).push(source);
    } else {
      pending.push(sourceButton(source));
    }
  }
  get("queue").replaceChildren(...pending);
  get("reservedEmpty").hidden = reserved.size > 0;
  get("reservedCount").hidden = reserved.size === 0;
  get("reservedCount").textContent = reserved.size + " 筆";
  get("reservedQueue").replaceChildren(...[...reserved].map(([id, sources]) => {
    const order = orders.get(id);
    const customer = customers.find(item => item.customer_id === sources[0].customer_id);
    const product = products.get(order.sku);
    const card = document.createElement("li");
    card.className = "reserved-order";
    const title = document.createElement("h3");
    title.textContent = customer?.display_name ?? id;
    const details = document.createElement("p");
    details.className = "caption";
    details.textContent = display(order.sku) + " × " + Number(order.quantity) + " " + product.source_unit + " · " + order.date + " 交貨";
    card.append(title, details, ...sources.map(source => sourceButton(source, true)));
    return card;
  }));
}

function render() {
  const id = docId(selected);
  const order = orders.get(id);
  get("status").textContent = order?.status === "shipped" ? "已出貨" : order ? "已預留"
    : selected.live || drafts[selected.source_id] ? "待覆核" : "待確認";
  get("confirm").textContent = selected.unsent_at ? "訊息已收回" : order?.status === "shipped" ? "已出貨"
    : order ? "更新預留" : "確認並預留";
  updateReviewButtons(order);
  get("cancel").hidden = order?.status !== "reserved";
  renderQueues();
  const customer = customers.find(item => item.customer_id === selected.customer_id);
  const isAudio = selected.live && selected.channel === "PHONE";
  const origin = isAudio ? "電話錄音 · " + selected.call_date
    : selected.live ? "LINE · " + selected.received_at.slice(0, 16) : selected.source_id;
  const sender = selected.sender_code ? " · 聯絡代碼 " + selected.sender_code : "";
  get("metadata").textContent = (customer?.display_name ?? "請選擇客戶") + " · " + origin + sender;
  get("original").textContent = selected.unsent_at ? "客戶已收回這則 LINE 訊息。" : selected.raw_text;
  const shownQuantity = isAudio && selected.quantity && selected.source_unit
    ? "辨識的數量：" + Number(selected.quantity) + " " + selected.source_unit + "。 " : "";
  get("voiceReviewNote").hidden = !isAudio;
  get("voiceReviewNote").textContent = isAudio ? shownQuantity + selected.review_note : "";
  get("orderCustomerField").hidden = !selected.live;
  get("orderCustomer").disabled = !selected.live || !!selected.unsent_at || order?.status === "shipped";
  get("orderCustomer").value = selected.customer_id ?? "";
  if (selected.attachment_path) {
    const image = document.createElement("img");
    image.src = selected.attachment_path;
    image.alt = "傳真原始附件";
    get("original").append(image);
  }
  const draft = selected === phone && order?.source !== phone.source_id ? drafts[phone.source_id]
    : order ?? drafts[selected.source_id] ?? (isAudio
      ? {...selected, quantity:products.get(selected.sku)?.source_unit === selected.source_unit ? selected.quantity : ""}
      : {});
  get("sku").value = draft.sku ?? "";
  get("quantity").value = draft.quantity ?? "";
  get("date").value = draft.date ?? "";
  get("weight").value = draft.weight ?? "";
  updateFields();
  renderStock();
}
function renderStock() {
  const category = get("stockCategory").value;
  const items = master.products.filter(product => !category || product.category === category);
  get("stock").replaceChildren(...items.map(product => {
    const sku = product.sku_id;
    const row = document.createElement("tr");
    const onHand = opening.get(sku);
    const held = heldBySku.get(sku);
    const amounts = [onHand, held, onHand - held].map(amount => stockAmount(amount, product));
    const values = [display(sku), product.category, product.barcode, ...amounts];
    for (const value of values) row.insertCell().textContent = value;
    return row;
  }));
}
get("stockCategory").addEventListener("change", renderStock);
get("sku").addEventListener("change", updateFields);
async function save(data, message) {
  if (reviewSaving || (data.action === "reserve" && get("confirm").disabled)) return;
  reviewSaving = true;
  updateReviewButtons(orders.get(docId(selected)));
  try {
    await request({source:selected.source_id, ...data});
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
  const messages = {
    orderCustomer: "請先選擇這筆需求對應的客戶。",
    sku: "請先選擇商品與包裝規格，例如「高麗菜 · 5 kg／箱」。",
    quantity: "請輸入有效的訂購數量，必須介於 0.001 到 999999，最多三位小數。",
    date: "請填寫有效的交貨日期，例如 2026-12-08。",
    weight: "此商品需要實秤。請輸入這張訂單的總重量（kg），介於 0.001 到 999999，最多三位小數。"
  };
  for (const [id, message] of Object.entries(messages)) {
    const field = get(id);
    let valid = field.validity.valid;
    if (id === "quantity") {
      const value = field.valueAsNumber;
      // Arrow keys step by whole units; manually entered quantities can still use up to three decimals.
      valid = value >= 0.001 && value <= 999999 &&
        Math.abs(value - Math.round(value * 1000) / 1000) <= 0.00000001;
    }
    if (!field.disabled && !valid) {
      feedback(message, true);
      field.focus();
      return;
    }
  }
  save({ action:"reserve", customer_id:get("orderCustomer").value, sku:get("sku").value, quantity:get("quantity").value,
    weight:get("weight").value, date:get("date").value }, "已將預留寫入資料庫。");
});
get("cancel").addEventListener("click", () => save({action:"cancel"}, "已取消訂單並釋放預留。"));
get("reset").addEventListener("click", () => {
  request().then(() => feedback("已重新讀取資料庫。")).catch(error => feedback(error.message, true));
});
get("confirm").disabled = true;
document.addEventListener("DOMContentLoaded", () => {
  request().catch(error => feedback(error.message, true));
});
