// LINE 帳號 ↔ 客戶對應（api.php action=line_link／line_unlink，資料見 lib/line-customer.php）。
// 1. 覆核區：LINE／LINE 語音的單依綁定自動帶入客戶時顯示提示；選了和綁定不同的客戶時，提供「更新這個 LINE 帳號的對應客戶」。
// 2. 接單待辦下方的「LINE 帳號綁定」：列出已綁定／待人工確認的帳號，可改對應客戶或解除綁定。
let lineLinks = [];
let lineLinkPending = [];
let lineLinkCustomers = [];
let lineLinkSelected = null;
let lineLinkOrder = null;
let lineLinkSaving = false;
const LINE_LINK_SOURCES = {follow:"客戶加好友綁定", workbench:"工作台記住"};
const lineCustomerName = id => {
  const customer = lineLinkCustomers.find(item => item.customer_id === id);
  return customer ? customer.display_name + " · " + id : id;
};
const lineLinkOf = sender => lineLinks.find(link => link.sender_code === sender);

async function saveLineLink(payload, message) {
  if (lineLinkSaving) return;
  lineLinkSaving = true;
  renderLineLinks();
  renderLineLinkHint();
  try {
    await request(payload);
    feedback(message);
  } catch (error) {
    feedback(error.message, true);
  } finally {
    lineLinkSaving = false;
    renderLineLinks();
    renderLineLinkHint();
  }
}

function customerSelect(value) {
  const select = document.createElement("select");
  select.append(new Option("請選擇客戶", ""), ...lineLinkCustomers.map(customer =>
    new Option(customer.display_name + " · " + customer.customer_id, customer.customer_id)));
  select.value = value ?? "";
  select.disabled = lineLinkSaving;
  return select;
}

function lineLinkRow(sender, meta, title, customerId, buttons) {
  const row = document.createElement("li");
  row.className = "trash-item line-link-item";
  const info = document.createElement("div");
  const small = document.createElement("small");
  small.textContent = meta;
  const strong = document.createElement("strong");
  strong.textContent = title;
  info.append(small, strong);
  const select = customerSelect(customerId);
  select.setAttribute("aria-label", "LINE 聯絡代碼 " + sender + " 對應的客戶");
  const actions = document.createElement("div");
  actions.className = "line-link-actions";
  actions.append(select, ...buttons(select));
  row.append(info, actions);
  return row;
}

function lineLinkButton(label, onClick, quiet = true) {
  const button = document.createElement("button");
  button.type = "button";
  button.className = quiet ? "btn quiet trash-restore" : "btn trash-restore";
  button.textContent = label;
  button.disabled = lineLinkSaving;
  button.addEventListener("click", onClick);
  return button;
}

function renderLineLinks() {
  const box = get("lineLinkBox");
  if (!box) return;
  const manual = lineLinkPending.filter(item => item.status === "manual");
  box.hidden = lineLinks.length === 0 && lineLinkPending.length === 0;
  get("lineLinkSummary").textContent = "🔗 LINE 帳號綁定 " + lineLinks.length + " 個"
    + (manual.length ? "（" + manual.length + " 個待人工確認）" : "");
  const pendingRows = lineLinkPending.map(item => lineLinkRow(item.sender_code,
    (item.status === "manual" ? "待人工確認" : "等待客戶回覆店名") + " · 聯絡代碼 " + item.sender_code
      + " · " + String(item.updated_at).slice(5, 16),
    item.last_text ? "客戶回覆：" + item.last_text : "尚未回覆", "",
    select => [lineLinkButton("綁定", () => {
      if (!select.value) { feedback("請先選擇要對應的客戶。", true); select.focus(); return; }
      saveLineLink({action:"line_link", sender_code:item.sender_code, customer_id:select.value},
        "已綁定 LINE 帳號：" + lineCustomerName(select.value) + "。");
    }, false), ...(item.status === "manual" ? [lineLinkButton("略過", () =>
      saveLineLink({action:"line_unlink", sender_code:item.sender_code}, "已從待人工確認移除。"))] : [])]));
  const linkRows = lineLinks.map(link => lineLinkRow(link.sender_code,
    "聯絡代碼 " + link.sender_code + " · " + (LINE_LINK_SOURCES[link.source] ?? link.source)
      + " · " + String(link.updated_at ?? link.confirmed_at).slice(5, 16),
    link.display_name + " · " + link.customer_id, link.customer_id,
    select => [lineLinkButton("改對應", () => {
      if (!select.value || select.value === link.customer_id) { feedback("請先選擇新的對應客戶。", true); select.focus(); return; }
      saveLineLink({action:"line_link", sender_code:link.sender_code, customer_id:select.value},
        "已把這個 LINE 帳號改對應到 " + lineCustomerName(select.value) + "。");
    }), lineLinkButton("解除綁定", () => {
      if (!window.confirm("確定要解除這個 LINE 帳號（" + link.sender_code + "）和「" + link.display_name
        + "」的綁定？\n\n之後這個帳號的訂單不會再自動帶入客戶，已建立的訂單不受影響。")) return;
      saveLineLink({action:"line_unlink", sender_code:link.sender_code}, "已解除綁定。");
    })]));
  get("lineLinkList").replaceChildren(...pendingRows, ...linkRows);
}

function renderLineLinkHint() {
  const hint = get("lineLinkHint");
  if (!hint) return;
  const source = lineLinkSelected;
  const field = get("orderCustomer");
  const link = source?.live && source.sender_code ? lineLinkOf(source.sender_code) : null;
  const parts = [];
  let update = null;
  if (source?.customer_from_link && field.value === source.customer_id) {
    parts.push("依 LINE 綁定自動帶入客戶。");
    if (source.customer_link_conflict) {
      parts.push("訊息內容提到的是 " + lineCustomerName(source.customer_link_conflict) + "，請確認。");
    }
  }
  if (link && field.value && field.value !== link.customer_id && lineLinkOrder?.status !== "shipped") {
    parts.push("這個 LINE 帳號綁定的是 " + lineCustomerName(link.customer_id) + "，這張單選的是 "
      + lineCustomerName(field.value) + "。預留不會改變綁定。");
    update = lineLinkButton("更新這個 LINE 帳號的對應客戶", () => {
      const customer = get("orderCustomer").value;
      if (!window.confirm("把這個 LINE 帳號（" + link.sender_code + "）改對應到「" + lineCustomerName(customer)
        + "」？\n\n之後這個帳號的新訂單會自動帶入這個客戶。")) return;
      saveLineLink({action:"line_link", sender_code:link.sender_code, customer_id:customer},
        "已更新這個 LINE 帳號的對應客戶：" + lineCustomerName(customer) + "。");
    });
  }
  hint.hidden = parts.length === 0;
  const text = document.createElement("span");
  text.textContent = parts.join(" ");
  hint.replaceChildren(text, ...(update ? [update] : []));
}

document.addEventListener("farm:state", ({detail}) => {
  lineLinks = detail.line_links ?? [];
  lineLinkPending = detail.line_link_pending ?? [];
  lineLinkCustomers = detail.customers ?? [];
  renderLineLinks();
  renderLineLinkHint();
});
document.addEventListener("farm:render", ({detail}) => {
  lineLinkSelected = detail.selected;
  lineLinkOrder = detail.order ?? null;
  renderLineLinkHint();
});
document.addEventListener("DOMContentLoaded", () => {
  get("orderCustomer").addEventListener("change", renderLineLinkHint);
});
