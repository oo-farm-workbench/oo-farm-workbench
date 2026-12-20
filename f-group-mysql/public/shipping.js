const shipOrder = get("shipOrder");
// 可出貨的訂單：LINE／電話／示範與傳真的已預留訂單（多品項整單出貨）。
const shipOrders = new Map();
const shipForm = get("shipForm");
let shipmentPhoto;
let uploadVersion = 0;
let shipping = false;
// 範例標籤；supplier＝標籤上印的「供應商」編號（label-5kg、label-3kg、label-sku-017～048 印 SUP-01，其他範例標籤沒有印）。
const shippingSamples = {
  "SKU-A": {
    "file": "label-5kg.png",
    "lot": "LOT-A01",
    "supplier": "SUP-01"
  },
  "SKU-B": {
    "file": "label-3kg.png",
    "lot": "LOT-B01",
    "supplier": "SUP-01"
  },
  "SKU-C": {
    "file": "label-qingjiangcai.png",
    "lot": "LOT-C01"
  },
  "SKU-D": {
    "file": "label-xiaobaicai.png",
    "lot": "LOT-D01"
  },
  "SKU-E": {
    "file": "label-white-radish.png",
    "lot": "LOT-E01"
  },
  "SKU-F": {
    "file": "label-carrot.png",
    "lot": "LOT-F01"
  },
  "SKU-G": {
    "file": "label-tomato.png",
    "lot": "LOT-G01"
  },
  "SKU-H": {
    "file": "label-cucumber.png",
    "lot": "LOT-H01"
  },
  "SKU-I": {
    "file": "label-baby-corn.png",
    "lot": "LOT-I01"
  },
  "SKU-J": {
    "file": "label-sweet-potato.png",
    "lot": "LOT-J01"
  },
  "SKU-K": {
    "file": "label-banana.png",
    "lot": "LOT-K01"
  },
  "SKU-L": {
    "file": "label-guava.png",
    "lot": "LOT-L01"
  },
  "SKU-M": {
    "file": "label-pineapple.png",
    "lot": "LOT-M01"
  },
  "SKU-N": {
    "file": "label-orange.png",
    "lot": "LOT-N01"
  },
  "SKU-O": {
    "file": "label-dragon-fruit.png",
    "lot": "LOT-O01"
  },
  "SKU-P": {
    "file": "label-papaya.png",
    "lot": "LOT-P01"
  },
  "SKU-017": {file:"label-sku-017.png", lot:"LOT-017-01", supplier:"SUP-01"},
  "SKU-018": {file:"label-sku-018.png", lot:"LOT-018-01", supplier:"SUP-01"},
  "SKU-019": {file:"label-sku-019.png", lot:"LOT-019-01", supplier:"SUP-01"},
  "SKU-020": {file:"label-sku-020.png", lot:"LOT-020-01", supplier:"SUP-01"},
  "SKU-021": {file:"label-sku-021.png", lot:"LOT-021-01", supplier:"SUP-01"},
  "SKU-022": {file:"label-sku-022.png", lot:"LOT-022-01", supplier:"SUP-01"},
  "SKU-023": {file:"label-sku-023.png", lot:"LOT-023-01", supplier:"SUP-01"},
  "SKU-024": {file:"label-sku-024.png", lot:"LOT-024-01", supplier:"SUP-01"},
  "SKU-025": {file:"label-sku-025.png", lot:"LOT-025-01", supplier:"SUP-01"},
  "SKU-026": {file:"label-sku-026.png", lot:"LOT-026-01", supplier:"SUP-01"},
  "SKU-027": {file:"label-sku-027.png", lot:"LOT-027-01", supplier:"SUP-01"},
  "SKU-028": {file:"label-sku-028.png", lot:"LOT-028-01", supplier:"SUP-01"},
  "SKU-029": {file:"label-sku-029.png", lot:"LOT-029-01", supplier:"SUP-01"},
  "SKU-030": {file:"label-sku-030.png", lot:"LOT-030-01", supplier:"SUP-01"},
  "SKU-031": {file:"label-sku-031.png", lot:"LOT-031-01", supplier:"SUP-01"},
  "SKU-032": {file:"label-sku-032.png", lot:"LOT-032-01", supplier:"SUP-01"},
  "SKU-033": {file:"label-sku-033.png", lot:"LOT-033-01", supplier:"SUP-01"},
  "SKU-034": {file:"label-sku-034.png", lot:"LOT-034-01", supplier:"SUP-01"},
  "SKU-035": {file:"label-sku-035.png", lot:"LOT-035-01", supplier:"SUP-01"},
  "SKU-036": {file:"label-sku-036.png", lot:"LOT-036-01", supplier:"SUP-01"},
  "SKU-037": {file:"label-sku-037.png", lot:"LOT-037-01", supplier:"SUP-01"},
  "SKU-038": {file:"label-sku-038.png", lot:"LOT-038-01", supplier:"SUP-01"},
  "SKU-039": {file:"label-sku-039.png", lot:"LOT-039-01", supplier:"SUP-01"},
  "SKU-040": {file:"label-sku-040.png", lot:"LOT-040-01", supplier:"SUP-01"},
  "SKU-041": {file:"label-sku-041.png", lot:"LOT-041-01", supplier:"SUP-01"},
  "SKU-042": {file:"label-sku-042.png", lot:"LOT-042-01", supplier:"SUP-01"},
  "SKU-043": {file:"label-sku-043.png", lot:"LOT-043-01", supplier:"SUP-01"},
  "SKU-044": {file:"label-sku-044.png", lot:"LOT-044-01", supplier:"SUP-01"},
  "SKU-045": {file:"label-sku-045.png", lot:"LOT-045-01", supplier:"SUP-01"},
  "SKU-046": {file:"label-sku-046.png", lot:"LOT-046-01", supplier:"SUP-01"},
  "SKU-047": {file:"label-sku-047.png", lot:"LOT-047-01", supplier:"SUP-01"},
  "SKU-048": {file:"label-sku-048.png", lot:"LOT-048-01", supplier:"SUP-01"}
};

function shipMessage(text, error = false) {
  const status = get("shipFeedback");
  status.textContent = text;
  status.classList.toggle("error", error);
}

// 整單出貨：每個品項各自核對條碼、批次、實出數量；出貨照片與確認人整單共用一份。
const lineScans = new Map();     // line_no → 已核對通過的條碼
const lineProblems = new Map();  // line_no → 這個品項掃描時的問題
let shownShipKey = "";
let lineVersion = 0;
const currentShipOrder = () => shipOrders.get(shipOrder.value);
const unitOf = item => products.get(item.sku)?.source_unit ?? "";
const lineText = item => display(item.sku) + " × " + Number(item.quantity) + " " + unitOf(item) + "（" + Number(item.quantity_kg) + " kg）";
function shipLineFields(lineNo) {
  const row = get("shipLines").querySelector('[data-line="' + lineNo + '"]');
  return row && {row, lot:row.querySelector(".ship-lot"), quantity:row.querySelector(".ship-qty"),
    weight:row.querySelector(".ship-weight"), state:row.querySelector(".ship-line-state")};
}
const sampleLoader = sku => async () => {
  const response = await fetch("attachments/" + shippingSamples[sku].file);
  if (!response.ok) throw new Error("Sample label unavailable");
  return response.blob();
};

// 讀照片與條碼；讀不到條碼時 barcode 為 undefined（照片本身仍可當佐證）。
async function readLabelPhoto(file) {
  if (!["image/png", "image/jpeg"].includes(file.type) || file.size > 2097152) {
    throw new Error("請上傳最大 2 MB 的 PNG 或 JPEG 照片。");
  }
  const reader = new FileReader();
  const url = await new Promise((resolve, reject) => {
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
  let barcode;
  try {
    barcode = readBarcode(image, image.naturalWidth, image.naturalHeight);
  } catch {
    // A photo may be valid even if no Code 128 barcode is readable.
  }
  return {barcode, url, data:url.split(",", 2)[1]};
}

function useShipmentPhoto(photo) {
  shipmentPhoto = photo;
  get("shipPreview").src = photo.url;
  get("shipPreview").hidden = false;
  // 照片上的條碼直接核對對應的品項。
  for (const item of currentShipOrder()?.lines ?? []) {
    if (photo.barcode && products.get(item.sku)?.barcode === photo.barcode) {
      lineScans.set(item.line_no, photo.barcode);
      lineProblems.delete(item.line_no);
    }
  }
}

function renderShipLines() {
  const order = currentShipOrder();
  const key = order ? order.id + JSON.stringify(order.lines) : "";
  if (key === shownShipKey) return;
  shownShipKey = key;
  lineVersion++;
  lineScans.clear();
  lineProblems.clear();
  const multi = (order?.lines.length ?? 0) > 1;
  get("shipLines").replaceChildren(...(order?.lines ?? []).map((item, index) => {
    const product = products.get(item.sku);
    const row = document.createElement("li");
    row.className = "ship-line";
    row.dataset.line = item.line_no;
    const title = document.createElement("h4");
    const state = document.createElement("span");
    state.className = "ship-line-state";
    state.setAttribute("role", "status");
    title.append((multi ? (index + 1) + ". " : "") + lineText(item), state);
    row.append(title);
    if (multi) {
      const actions = document.createElement("div");
      actions.className = "actions";
      const file = document.createElement("input");
      Object.assign(file, {type:"file", accept:"image/png,image/jpeg", hidden:true});
      file.setAttribute("capture", "environment");
      file.addEventListener("change", () => scanLineFile(item, file.files[0]));
      const scan = document.createElement("button");
      scan.type = "button";
      scan.className = "btn quiet";
      scan.textContent = "掃描此品項標籤";
      scan.setAttribute("aria-label", "掃描第 " + (index + 1) + " 項標籤：" + display(item.sku));
      scan.addEventListener("click", () => file.click());
      actions.append(scan, file);
      if (shippingSamples[item.sku]) {
        const demo = document.createElement("button");
        demo.type = "button";
        demo.className = "btn quiet";
        demo.textContent = "試掃範例標籤";
        demo.setAttribute("aria-label", "試掃第 " + (index + 1) + " 項的範例標籤");
        demo.addEventListener("click", () => scanLineFile(item, undefined, sampleLoader(item.sku)));
        actions.append(demo);
      }
      row.append(actions);
    }
    const fields = document.createElement("div");
    fields.className = "fields";
    const lotLabel = document.createElement("label");
    const lot = document.createElement("input");
    Object.assign(lot, {className:"ship-lot", required:true, maxLength:64, pattern:"[A-Za-z0-9_\\-]{1,64}",
      placeholder:"請照商品標籤的「批次」填寫"});
    lotLabel.append("批次編號", lot);
    const quantityLabel = document.createElement("label");
    const quantity = document.createElement("input");
    Object.assign(quantity, {className:"ship-qty", type:"number", max:"999999", required:true, inputMode:"decimal",
      step:isWholeUnit(product) ? "1" : "0.001", min:isWholeUnit(product) ? "1" : "0.001"});
    quantityLabel.append("實出數量（" + product.source_unit + "）", quantity);
    fields.append(lotLabel, quantityLabel);
    if (product.mode === "actual_weight") {
      const weightLabel = document.createElement("label");
      const weight = document.createElement("input");
      Object.assign(weight, {className:"ship-weight", type:"number", min:"0.001", max:"999999", step:"0.001",
        required:true, inputMode:"decimal"});
      weightLabel.append("實秤重量（kg）", weight);
      fields.append(weightLabel);
    }
    row.append(fields);
    const sampleLot = shippingSamples[item.sku]?.lot;
    if (sampleLot) {
      const hint = document.createElement("p");
      hint.className = "caption";
      hint.textContent = "這個商品的範例標籤印的批次是 " + sampleLot + "。";
      row.append(hint);
    }
    return row;
  }));
}

async function scanLineFile(item, file, loadSample) {
  const version = lineVersion;
  lineProblems.delete(item.line_no);
  shipmentCheck();
  try {
    if (loadSample) file = await loadSample();
    if (!file) return;
    shipMessage("正在讀取照片上的條碼…");
    const photo = await readLabelPhoto(file);
    if (version !== lineVersion) return;
    if (!photo.barcode) {
      lineScans.delete(item.line_no);
      lineProblems.set(item.line_no, "照片讀不到條碼。請重拍，讓標籤完整入鏡並保持清晰。");
    } else if (photo.barcode !== products.get(item.sku)?.barcode) {
      lineScans.delete(item.line_no);
      lineProblems.set(item.line_no, "掃到的條碼與這個品項不符，請換貨後重拍。");
    } else {
      lineScans.set(item.line_no, photo.barcode);
      // 還沒有整單照片時，第一張核對通過的標籤照片就當出貨照片。
      if (!shipmentPhoto) useShipmentPhoto(photo);
    }
  } catch (error) {
    if (version === lineVersion) lineProblems.set(item.line_no, error.message?.startsWith("請") ? error.message : "無法開啟照片，請重新上傳。");
  }
  if (version === lineVersion) shipmentCheck();
}

function shipmentCheck() {
  renderShipLines();
  const order = currentShipOrder();
  const lines = order?.lines ?? [];
  const multi = lines.length > 1;
  const scanned = shipmentPhoto?.barcode;
  get("shipDemo").hidden = !lines.some(item => shippingSamples[item.sku]);
  get("shipDemo").textContent = multi ? "用範例標籤當整單照片" : "試掃這張訂單的範例標籤";
  get("shipExpected").textContent = order ? lines.map((item, index) => (multi ? (index + 1) + ". " : "") + lineText(item)).join("；")
    + "　送貨地址：" + (order.address ?? "未指定（請向客戶確認）") : "目前沒有已預留的訂單。";
  get("shipScanned").textContent = scanned
    ? ([...products.values()].find(item => item.barcode === scanned)?.name ?? "未知商品") + " · " + scanned
    : "尚未讀到商品條碼";
  let firstProblem = "";
  if (shipmentPhoto && !scanned && !multi) firstProblem = "照片讀不到條碼。請重拍，讓標籤完整入鏡並保持清晰。";
  else if (scanned && order && !lines.some(item => products.get(item.sku)?.barcode === scanned)) {
    firstProblem = multi ? "照片上的條碼不屬於這張訂單的任何品項，請換貨後重拍。" : "掃到的條碼與訂單規格不符，請換貨後重拍。";
  }
  let lineBlocker = "";
  for (const [index, item] of lines.entries()) {
    const fields = shipLineFields(item.line_no);
    if (!fields) continue;
    const label = multi ? "第 " + (index + 1) + " 項：" : "";
    let problem = lineProblems.get(item.line_no) ?? "";
    if (!problem && fields.quantity.value && Number(fields.quantity.value) !== Number(item.quantity)) problem = "實出數量與訂單不符。";
    else if (!problem && fields.weight?.value && Number(fields.weight.value) !== Number(item.quantity_kg)) problem = "實秤重量與訂單不符。";
    const verified = lineScans.has(item.line_no);
    fields.state.textContent = problem || (verified ? "✓ 條碼已核對" : multi ? "條碼未核對" : "");
    fields.state.classList.toggle("error", !!problem);
    const filled = fields.lot.validity.valid && fields.quantity.validity.valid && (!fields.weight || fields.weight.validity.valid);
    fields.row.classList.toggle("ok", verified && !problem && filled);
    if (problem && !firstProblem) firstProblem = label + problem;
    if (lineBlocker) continue;
    if (!verified && multi) lineBlocker = label + "還沒核對條碼，請按「掃描此品項標籤」或「試掃範例標籤」。";
    else if (!fields.lot.validity.valid) lineBlocker = label + "請填批次編號（照標籤上印的「批次」）。";
    else if (!fields.quantity.validity.valid) lineBlocker = label + "請填實出數量，應為 " + Number(item.quantity) + " " + unitOf(item) + "。";
    else if (fields.weight && !fields.weight.validity.valid) lineBlocker = label + "這個商品要實秤，請填實秤重量（kg）。";
  }
  const allVerified = lines.length > 0 && lines.every(item => lineScans.has(item.line_no));
  shipMessage(firstProblem || (allVerified ? "條碼核對通過，請確認實出量與批次。" : ""), !!firstProblem);
  let blocker = "";
  if (!order) blocker = "還不能出貨：目前沒有已預留的訂單。請先在 ① 訂單覆核按「確認並預留」。";
  else if (!shipmentPhoto) blocker = multi ? "還不能出貨：請上傳或拍攝整單出貨照片，或逐項按「試掃範例標籤」。"
    : "還不能出貨：請上傳或拍攝貨品標籤照片，或按「試掃這張訂單的範例標籤」。";
  else if (firstProblem) blocker = "還不能出貨：" + firstProblem;
  else if (lineBlocker) blocker = "還不能出貨：" + lineBlocker;
  else if (!get("shipOperator").value.trim()) blocker = "還不能出貨：請選擇確認人。";
  const pricingProblem = accounting.shipment(order, shipLineFields);
  blocker ||= pricingProblem;
  get("shipSubmit").disabled = shipping || !order || !!blocker || !shipForm.checkValidity();
  showHint("shipHint", shipping ? "" : blocker);
}

document.addEventListener("farm:state", event => {
  const previous = shipOrder.value;
  // 送貨地址：訂單選的地址，沒有就用客戶預設地址（傳真單）
  const addressBook = event.detail.customer_addresses ?? {};
  const addressOf = order => order.delivery_address ?? (addressBook[order.customer_id]?.[0]
    ? addressBook[order.customer_id][0].address + "（客戶預設）" : null);
  const normalize = (id, lines, fax, number, address = null) => ({id, fax, number, address, status:"reserved", lines:lines.map(item => ({line_no:Number(item.line_no),
    sku:item.sku ?? item.sku_id, quantity:item.quantity, quantity_kg:item.quantity_kg}))});
  const reserved = [
    ...event.detail.orders.filter(order => order.status === "reserved")
      .map(order => normalize(order.id, order.lines ?? [{line_no:1, ...order}], false, order.order_no, addressOf(order))),
    ...(event.detail.fax_reserved_orders ?? []).map(order => normalize(order.source_id, order.lines, true, order.order_no, addressOf(order))),
  ];
  shipOrders.clear();
  for (const order of reserved) shipOrders.set(order.id, order);
  shipOrder.replaceChildren(...reserved.map(order => new Option((order.fax ? "傳真 " : "") + (order.number ?? order.id) + " · "
    + display(order.lines[0].sku) + (order.lines.length > 1 ? " 等 " + order.lines.length + " 項" : ""), order.id)));
  if (reserved.some(order => order.id === previous)) shipOrder.value = previous;
  get("shipSampleLinks").replaceChildren(...Object.entries(shippingSamples).filter(([sku]) => products.has(sku)).map(([sku, sample]) => {
    const item = document.createElement("li");
    const link = document.createElement("a");
    link.href = "attachments/" + sample.file;
    link.download = sample.file;
    link.textContent = display(sku);
    item.append(link);
    return item;
  }));
  // 出貨紀錄一個品項一列，這裡依訂單合併成一筆。
  const grouped = new Map();
  for (const shipment of event.detail.shipments) {
    if (!grouped.has(shipment.order_id)) grouped.set(shipment.order_id, []);
    grouped.get(shipment.order_id).push(shipment);
  }
  const history = [...grouped].map(([orderId, rows]) => {
    const entry = document.createElement("li");
    const photo = document.createElement("a");
    photo.href = "api.php?shipment_photo=" + encodeURIComponent(orderId);
    photo.target = "_blank";
    photo.rel = "noopener";
    photo.textContent = "查看佐證照片";
    entry.append((rows[0].order_no ?? orderId) + " · " + rows.map(shipment => display(shipment.sku_id) + " · " +
      Number(shipment.quantity_kg) + " kg · 批次 " + shipment.lot_reference).join("；") + " · " +
      rows[0].operator_name + " · " + rows[0].shipped_at + (rows[0].delivery_address ? " · 送 " + rows[0].delivery_address : "") + "　", photo);
    return entry;
  });
  if (!history.length) {
    const entry = document.createElement("li");
    entry.textContent = "尚無出貨紀錄。";
    history.push(entry);
  }
  get("shippingHistory").replaceChildren(...history);
  if (previous && previous !== shipOrder.value) resetShipmentForm();
  shipmentCheck();
});

function resetShipmentForm() {
  stopShipmentCamera();
  uploadVersion++;
  shipmentPhoto = undefined;
  shipForm.reset();
  shownShipKey = "";
  get("shipPreview").hidden = true;
  get("shipPreview").removeAttribute("src");
}

shipOrder.addEventListener("change", () => {
  resetShipmentForm();
  shipmentCheck();
});
shipForm.addEventListener("input", shipmentCheck);
get("shipPhoto").addEventListener("change", event => {
  scanShipmentFile(event.target.files[0]);
});

async function scanShipmentFile(file, loadSample) {
  stopShipmentCamera();
  const version = ++uploadVersion;
  shipmentPhoto = undefined;
  get("shipPreview").hidden = true;
  shipmentCheck();
  if (!file && !loadSample) return;
  try {
    if (loadSample) file = await loadSample();
    if (version !== uploadVersion) return;
    shipMessage("正在讀取照片上的條碼…");
    const photo = await readLabelPhoto(file);
    if (version !== uploadVersion) return;
    useShipmentPhoto(photo);
    shipmentCheck();
  } catch (error) {
    if (version === uploadVersion) shipMessage(error.message?.startsWith("請") ? error.message : "無法開啟出貨照片，請重新上傳。", true);
  }
}
get("shipDemo").addEventListener("click", () => {
  const lines = currentShipOrder()?.lines ?? [];
  const item = lines.find(line => shippingSamples[line.sku] && !lineScans.has(line.line_no))
    ?? lines.find(line => shippingSamples[line.sku]);
  if (!item) return;
  get("shipPhoto").value = "";
  scanShipmentFile(undefined, sampleLoader(item.sku));
});
shipForm.addEventListener("submit", async event => {
  event.preventDefault();
  shipmentCheck();
  if (get("shipSubmit").disabled) return;
  const order = currentShipOrder();
  shipping = true;
  get("shipSubmit").disabled = true;
  let message;
  let failed = false;
  try {
    await request({action:"ship", source:order.id, photo:shipmentPhoto.data, operator:get("shipOperator").value,
      lines:order.lines.map(item => {
        const fields = shipLineFields(item.line_no);
        return {line_no:item.line_no, barcode:lineScans.get(item.line_no), lot:fields.lot.value,
          quantity:fields.quantity.value, weight:fields.weight?.value ?? ""};
      })});
    resetShipmentForm();
    message = order.lines.length > 1 ? "整單 " + order.lines.length + " 個品項已出貨：已扣除庫存、釋放預留並儲存出貨照片。"
      : "已扣除庫存、釋放預留並儲存出貨照片。";
  } catch (error) {
    failed = true;
    message = error.message;
  } finally {
    shipping = false;
    shipmentCheck();
    shipMessage(message, failed);
  }
});

const shipVideo = get("shipVideo");
const shipCamera = get("shipCamera");
const shipCapture = get("shipCapture");
let shipStream;
let cameraVersion = 0;
let cameraOpening = false;
function stopShipmentCamera() {
  cameraVersion++;
  cameraOpening = false;
  shipStream?.getTracks().forEach(track => track.stop());
  shipStream = undefined;
  shipVideo.srcObject = null;
  shipVideo.hidden = true;
  shipCapture.hidden = true;
  shipCamera.textContent = "開啟相機";
}
shipCamera.addEventListener("click", async () => {
  if (shipStream || cameraOpening) {
    stopShipmentCamera();
    return;
  }
  if (!navigator.mediaDevices?.getUserMedia) {
    shipMessage("目前無法開啟相機，請改用上傳照片。", true);
    return;
  }
  const version = ++cameraVersion;
  cameraOpening = true;
  shipCamera.textContent = "關閉相機";
  try {
    const stream = await navigator.mediaDevices.getUserMedia({audio:false, video:{facingMode:{ideal:"environment"}}});
    if (version !== cameraVersion) {
      stream.getTracks().forEach(track => track.stop());
      return;
    }
    cameraOpening = false;
    shipStream = stream;
    shipVideo.srcObject = stream;
    shipVideo.hidden = false;
    await shipVideo.play();
    if (version === cameraVersion) shipCapture.hidden = false;
  } catch {
    if (version !== cameraVersion) return;
    stopShipmentCamera();
    shipMessage("相機無法開啟，請確認權限或改用上傳照片。", true);
  }
});
shipCapture.addEventListener("click", () => {
  if (!shipVideo.videoWidth) return;
  const version = cameraVersion;
  const frame = document.createElement("canvas");
  const scale = Math.min(1, 1500 / Math.max(shipVideo.videoWidth, shipVideo.videoHeight));
  frame.width = Math.max(1, Math.round(shipVideo.videoWidth * scale));
  frame.height = Math.max(1, Math.round(shipVideo.videoHeight * scale));
  frame.getContext("2d").drawImage(shipVideo, 0, 0, frame.width, frame.height);
  frame.toBlob(blob => {
    if (version !== cameraVersion) return;
    if (!blob) {
      shipMessage("拍照失敗，請再試一次。", true);
      return;
    }
    get("shipPhoto").value = "";
    scanShipmentFile(blob);
  }, "image/jpeg", .86);
});
window.addEventListener("pagehide", stopShipmentCamera);
