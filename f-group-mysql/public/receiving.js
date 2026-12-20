const receiptForm = get("receiptForm");
const receiptSku = get("receiptSku");
const receiptFile = get("receiptFile");
const receiptFileName = get("receiptFileName");
let receiptEvidence;
let receiptScanVersion = 0;
let receiptSaving = false;
let receiptId;

function receiptMessage(text, error = false) {
  const result = get("receiptFeedback");
  result.textContent = text;
  result.classList.toggle("error", error);
}

function showReceiptFileName(name = "") {
  receiptFileName.textContent = name;
  receiptFileName.hidden = !name;
}

const receiptLabelDialog = get("receiptLabelDialog");
const receiptLabelSearch = get("receiptLabelSearch");
const receiptLabelList = get("receiptLabelList");
const receiptLabelStatus = get("receiptLabelStatus");
let receiptLabelChoices = [];
let receiptLabelRequest = 0;

function renderReceiptLabelChoices() {
  const query = receiptLabelSearch.value.trim().toLocaleLowerCase();
  const matches = receiptLabelChoices.filter(entry => entry.search.includes(query));
  receiptLabelStatus.textContent = matches.length ? matches.length + " 個檔案" : "找不到符合的照片。";
  receiptLabelList.replaceChildren(...matches.map(entry => {
    const item = document.createElement("li");
    const button = document.createElement("button");
    button.type = "button";
    button.textContent = entry.title;
    if (entry.title !== entry.name) {
      const name = document.createElement("small");
      name.textContent = entry.name;
      button.append(name);
    }
    button.addEventListener("click", () => {
      receiptLabelDialog.close();
      receiptFile.value = "";
      showReceiptFileName(entry.name);
      scanReceipt(async () => {
        const response = await fetch("receipt-labels.php?file=" + encodeURIComponent(entry.name));
        if (!response.ok) throw new Error("Label unavailable");
        return response.blob();
      }, entry.supplier);
    });
    item.append(button);
    return item;
  }));
}

get("receiptChooseFile").addEventListener("click", async () => {
  if (receiptLabelDialog.open) return;
  const request = ++receiptLabelRequest;
  receiptLabelChoices = [];
  receiptLabelSearch.value = "";
  receiptLabelSearch.disabled = true;
  receiptLabelList.replaceChildren();
  receiptLabelStatus.textContent = "正在讀取標籤資料夾…";
  receiptLabelDialog.showModal();
  try {
    const response = await fetch("receipt-labels.php");
    if (!response.ok) throw new Error("Label folder unavailable");
    const files = await response.json();
    if (request !== receiptLabelRequest) return;
    const samplesByFile = new Map(Object.entries(shippingSamples).map(([sku, sample]) => [sample.file, sku]));
    receiptLabelChoices = files.map(name => {
      const sku = samplesByFile.get(name);
      const product = products.get(sku);
      const title = product ? display(sku) : name;
      return {name, title, supplier:shippingSamples[sku]?.supplier, selected:sku === receiptSku.value, search:[title, name, product?.barcode].join(" ").toLocaleLowerCase()};
    }).sort((a, b) => Number(b.selected) - Number(a.selected) || a.title.localeCompare(b.title, "zh-Hant"));
    receiptLabelSearch.disabled = false;
    renderReceiptLabelChoices();
  } catch {
    if (request === receiptLabelRequest) {
      receiptLabelStatus.textContent = "讀不到標籤資料夾。請關閉後重試，或使用「上傳其他照片」。";
    }
  }
});

receiptLabelSearch.addEventListener("input", renderReceiptLabelChoices);
get("receiptCloseLabels").addEventListener("click", () => receiptLabelDialog.close());
get("receiptUploadOther").addEventListener("click", () => {
  receiptFile.value = "";
  receiptFile.click();
});

function validateReceipt() {
  accounting.receiptProduct();
  const product = products.get(receiptSku.value);
  const scanned = receiptEvidence?.barcode;
  const sample = shippingSamples[receiptSku.value];
  get("receiptDemo").hidden = !sample;
  get("receiptLotHint").textContent = sample
    ? "請照標籤填批次。此商品的範例標籤印著 " + sample.lot + "。"
    : "請照標籤上印的「批次」填寫。";
  const weighted = product?.mode === "actual_weight";
  get("receiptWeightLabel").hidden = !weighted;
  get("receiptWeight").required = weighted;
  get("receiptQtyLabel").textContent = product ? "實收數量（" + product.source_unit + "）" : "實收數量";
  const qty = get("receiptQty");
  qty.step = isWholeUnit(product) ? "1" : "0.001";
  qty.min = isWholeUnit(product) ? "1" : "0.001";
  const ready = !!product && scanned === product.barcode;
  let status = "請掃描進貨標籤。";
  if (receiptEvidence) {
    if (!scanned) status = "照片讀不到條碼，請使用清楚的標籤。";
    else if (!product) status = "已讀到 " + scanned + "，請選擇要入庫的商品。";
    else if (!ready) status = "掃到 " + scanned + "，與選取的商品規格不符。";
    else status = "已核對 " + display(product.sku_id) + " · " + scanned;
  }
  get("receiptScanned").textContent = status;
  get("receiptScanned").classList.toggle("error", !!receiptEvidence && !ready);
  const blocker = receiptBlocker(product, scanned, ready);
  get("receiptSubmit").disabled = receiptSaving || !ready || !receiptForm.checkValidity() || !!blocker;
  showHint("receiptHint", receiptSaving ? "" : blocker);
}
// 說明「確認進貨並入庫」為什麼還不能按。
function receiptBlocker(product, scanned, ready) {
  if (!product) return "還不能入庫：請先選「預計入庫商品」。";
  if (!receiptEvidence) return "還不能入庫：請按「選擇檔案」或「試掃此商品的範例標籤」讀取進貨標籤。";
  if (!scanned) return "還不能入庫：照片讀不到條碼，請換一張清楚的標籤照片。";
  if (!ready) return "還不能入庫：掃到的條碼和選取的商品不同，請確認商品或重新掃描。";
  if (!get("receiptLot").validity.valid) return "還不能入庫：請填批次編號（英數、連字號或底線），照標籤上印的填。";
  const qty = get("receiptQty");
  if (!qty.validity.valid) {
    return isWholeUnit(product) ? "還不能入庫：實收數量請填整數（以整" + product.source_unit + "計）。"
      : "還不能入庫：請填實收數量（0.001 到 999999）。";
  }
  if (!get("receiptOperator").value.trim()) return "還不能入庫：請選擇確認人。";
  if (!get("receiptWeight").validity.valid) return "還不能入庫：這個商品要實秤，請填實收總重量（kg）。";
  return accounting.receiptBlocker();
}

document.addEventListener("farm:state", ({detail}) => {
  const selected = receiptSku.value;
  receiptSku.replaceChildren(new Option("請選擇商品", ""),
    ...detail.products.map(product => new Option(display(product.sku_id), product.sku_id)));
  receiptSku.value = products.has(selected) ? selected : "";
  const history = (detail.receipts ?? []).map(receipt => {
    const entry = document.createElement("li");
    const link = document.createElement("a");
    link.href = "api.php?receipt_photo=" + encodeURIComponent(receipt.receipt_id);
    link.target = "_blank";
    link.rel = "noopener";
    link.textContent = "查看照片";
    entry.append(display(receipt.sku_id) + " · +" + Number(receipt.quantity_kg) + " kg · 批次 " +
      receipt.lot_reference + " · " + receipt.operator_name + " · " + receipt.received_at + "　", link);
    return entry;
  });
  if (!history.length) {
    const entry = document.createElement("li");
    entry.textContent = "尚無進貨紀錄。";
    history.push(entry);
  }
  get("receiptHistory").replaceChildren(...history);
  validateReceipt();
});

// 範例標籤印的供應商編號（例如 SUP-01）：選商品或掃描範例標籤後帶入帳務的供應商欄。
receiptSku.addEventListener("change", () => accounting.suggestSupplier(shippingSamples[receiptSku.value]?.supplier));

async function scanReceipt(loadFile, supplier) {
  const version = ++receiptScanVersion;
  receiptEvidence = undefined;
  const preview = get("receiptPreview");
  preview.hidden = true;
  preview.removeAttribute("src");
  receiptMessage("");
  validateReceipt();
  try {
    const file = await loadFile();
    if (version !== receiptScanVersion || !file) return;
    if (!["image/png", "image/jpeg"].includes(file.type) || file.size > 2097152) {
      receiptMessage("請上傳不超過 2 MB 的 PNG 或 JPEG。", true);
      return;
    }
    const url = await new Promise((resolve, reject) => {
      const reader = new FileReader();
      reader.onload = () => resolve(reader.result);
      reader.onerror = reject;
      reader.readAsDataURL(file);
    });
    const image = new Image();
    await new Promise((resolve, reject) => {
      image.onload = resolve;
      image.onerror = reject;
      image.src = url;
    });
    if (version !== receiptScanVersion) return;
    let barcode;
    try {
      barcode = readBarcode(image, image.naturalWidth, image.naturalHeight);
    } catch {
      // A label can be opened even when the barcode is unreadable.
    }
    receiptEvidence = {barcode, photo:url.split(",", 2)[1]};
    if (barcode) accounting.suggestSupplier(supplier);
    preview.src = url;
    preview.hidden = false;
    validateReceipt();
  } catch {
    if (version === receiptScanVersion) receiptMessage("無法開啟進貨照片，請重新上傳。", true);
  }
}
receiptFile.addEventListener("change", event => {
  const file = event.target.files[0];
  if (file) {
    showReceiptFileName(file.name);
    scanReceipt(() => file);
  }
});
get("receiptDemo").addEventListener("click", () => {
  const sample = shippingSamples[receiptSku.value];
  if (!sample) return;
  receiptFile.value = "";
  showReceiptFileName();
  scanReceipt(async () => {
    const response = await fetch("attachments/" + sample.file);
    if (!response.ok) throw new Error("Label unavailable");
    return response.blob();
  }, sample.supplier);
});
receiptForm.addEventListener("input", validateReceipt);
receiptForm.addEventListener("submit", async event => {
  event.preventDefault();
  validateReceipt();
  if (get("receiptSubmit").disabled) return;
  receiptSaving = true;
  get("receiptSubmit").disabled = true;
  try {
    receiptId ??= crypto.randomUUID();
    await request({action:"receive", receipt_id:receiptId, sku:receiptSku.value,
      quantity:get("receiptQty").value, weight:get("receiptWeight").value, lot:get("receiptLot").value,
      operator:get("receiptOperator").value, ...receiptEvidence, ...accounting.receipt()});
    receiptId = undefined;
    receiptEvidence = undefined;
    receiptScanVersion++;
    receiptForm.reset();
    showReceiptFileName();
    get("receiptPreview").hidden = true;
    get("receiptPreview").removeAttribute("src");
    receiptMessage("已入庫，庫存與進貨照片已寫入資料庫。");
  } catch (error) {
    receiptMessage(error.message, true);
  } finally {
    receiptSaving = false;
    validateReceipt();
  }
});
