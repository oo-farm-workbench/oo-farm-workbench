const shipOrder = get("shipOrder");
// 可出貨的訂單：LINE／電話／示範的已預留訂單，加上單品項的已預留傳真訂單。
const shipOrders = new Map();
const shipForm = get("shipForm");
let shipmentPhoto;
let uploadVersion = 0;
let shipping = false;
const shippingSamples = {
  "SKU-A": {
    "file": "label-5kg.png",
    "lot": "LOT-A01"
  },
  "SKU-B": {
    "file": "label-3kg.png",
    "lot": "LOT-B01"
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
  "SKU-017": {file:"label-sku-017.png", lot:"LOT-017-01"},
  "SKU-018": {file:"label-sku-018.png", lot:"LOT-018-01"},
  "SKU-019": {file:"label-sku-019.png", lot:"LOT-019-01"},
  "SKU-020": {file:"label-sku-020.png", lot:"LOT-020-01"},
  "SKU-021": {file:"label-sku-021.png", lot:"LOT-021-01"},
  "SKU-022": {file:"label-sku-022.png", lot:"LOT-022-01"},
  "SKU-023": {file:"label-sku-023.png", lot:"LOT-023-01"},
  "SKU-024": {file:"label-sku-024.png", lot:"LOT-024-01"},
  "SKU-025": {file:"label-sku-025.png", lot:"LOT-025-01"},
  "SKU-026": {file:"label-sku-026.png", lot:"LOT-026-01"},
  "SKU-027": {file:"label-sku-027.png", lot:"LOT-027-01"},
  "SKU-028": {file:"label-sku-028.png", lot:"LOT-028-01"},
  "SKU-029": {file:"label-sku-029.png", lot:"LOT-029-01"},
  "SKU-030": {file:"label-sku-030.png", lot:"LOT-030-01"},
  "SKU-031": {file:"label-sku-031.png", lot:"LOT-031-01"},
  "SKU-032": {file:"label-sku-032.png", lot:"LOT-032-01"},
  "SKU-033": {file:"label-sku-033.png", lot:"LOT-033-01"},
  "SKU-034": {file:"label-sku-034.png", lot:"LOT-034-01"},
  "SKU-035": {file:"label-sku-035.png", lot:"LOT-035-01"},
  "SKU-036": {file:"label-sku-036.png", lot:"LOT-036-01"},
  "SKU-037": {file:"label-sku-037.png", lot:"LOT-037-01"},
  "SKU-038": {file:"label-sku-038.png", lot:"LOT-038-01"},
  "SKU-039": {file:"label-sku-039.png", lot:"LOT-039-01"},
  "SKU-040": {file:"label-sku-040.png", lot:"LOT-040-01"},
  "SKU-041": {file:"label-sku-041.png", lot:"LOT-041-01"},
  "SKU-042": {file:"label-sku-042.png", lot:"LOT-042-01"},
  "SKU-043": {file:"label-sku-043.png", lot:"LOT-043-01"},
  "SKU-044": {file:"label-sku-044.png", lot:"LOT-044-01"},
  "SKU-045": {file:"label-sku-045.png", lot:"LOT-045-01"},
  "SKU-046": {file:"label-sku-046.png", lot:"LOT-046-01"},
  "SKU-047": {file:"label-sku-047.png", lot:"LOT-047-01"},
  "SKU-048": {file:"label-sku-048.png", lot:"LOT-048-01"}
};

function shipMessage(text, error = false) {
  const status = get("shipFeedback");
  status.textContent = text;
  status.classList.toggle("error", error);
}

function shipmentCheck() {
  const order = shipOrders.get(shipOrder.value);
  const product = order && products.get(order.sku);
  const scanned = shipmentPhoto?.barcode;
  const sampleLot = shippingSamples[order?.sku]?.lot;
  get("shipLotHint").textContent = sampleLot
    ? "請看標籤上印的「批次」。這個商品的範例標籤印的是 " + sampleLot + "。"
    : "請看實體標籤上的「批次」或 LOT，再手動填入。";
  get("shipDemo").hidden = !shippingSamples[order?.sku];
  let problem = "";
  get("shipExpected").textContent = product
    ? display(order.sku) + " × " + Number(order.quantity) + " " + product.source_unit + "（" + Number(order.quantity_kg) + " kg）"
    : "目前沒有已預留的示範訂單。";
  get("shipQtyLabel").textContent = product ? "實出數量（" + product.source_unit + "）" : "實出數量";
  const weighted = product?.mode === "actual_weight";
  get("shipWeightLabel").hidden = !weighted;
  get("shipWeight").required = weighted;
  get("shipScanned").textContent = scanned
    ? ([...products.values()].find(item => item.barcode === scanned)?.name ?? "未知商品") + " · " + scanned
    : "尚未讀到商品條碼";
  if (shipmentPhoto && !scanned) problem = "照片讀不到條碼。請重拍，讓標籤完整入鏡並保持清晰。";
  else if (scanned && product && scanned !== product.barcode) problem = "掃到的條碼與訂單規格不符，請換貨後重拍。";
  else if (order && get("shipQty").value && Number(get("shipQty").value) !== Number(order.quantity)) problem = "實出數量與訂單不符。";
  else if (weighted && get("shipWeight").value && Number(get("shipWeight").value) !== Number(order.quantity_kg)) problem = "實秤重量與訂單不符。";
  get("shipQty").step = isWholeUnit(product) ? "1" : "0.001";
  get("shipQty").min = isWholeUnit(product) ? "1" : "0.001";
  get("shipSubmit").disabled = shipping || !order || !scanned || !!problem || !shipForm.checkValidity();
  shipMessage(problem || (scanned && order ? "條碼核對通過，請確認實出量與批次。" : ""), !!problem);
  let blocker = "";
  if (!order) blocker = "還不能出貨：目前沒有已預留的訂單。請先在 ① 訂單覆核按「確認並預留」。";
  else if (!shipmentPhoto) blocker = "還不能出貨：請上傳或拍攝貨品標籤照片，或按「試掃這張訂單的範例標籤」。";
  else if (problem) blocker = "還不能出貨：" + problem;
  else if (!get("shipLot").validity.valid) blocker = "還不能出貨：請填批次編號（照標籤上印的「批次」）。";
  else if (!get("shipQty").validity.valid) blocker = "還不能出貨：請填實出數量，應為 " + Number(order.quantity) + " " + product.source_unit + "。";
  else if (!get("shipOperator").value.trim()) blocker = "還不能出貨：請選擇確認人。";
  else if (!get("shipWeight").validity.valid) blocker = "還不能出貨：這個商品要實秤，請填實秤重量（kg）。";
  showHint("shipHint", shipping ? "" : blocker);
}

document.addEventListener("farm:state", event => {
  const previous = shipOrder.value;
  const faxSingleLine = (event.detail.fax_reserved_orders ?? []).filter(order => order.lines.length === 1)
    .map(order => ({id: order.source_id, sku: order.lines[0].sku_id, quantity: order.lines[0].quantity,
      quantity_kg: order.lines[0].quantity_kg, status: "reserved", fax: true}));
  const reserved = [...event.detail.orders.filter(order => order.status === "reserved"), ...faxSingleLine];
  shipOrders.clear();
  for (const order of reserved) shipOrders.set(order.id, order);
  shipOrder.replaceChildren(...reserved.map(order => new Option((order.fax ? "傳真 " : "") + order.id + " · " + display(order.sku), order.id)));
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
  const history = event.detail.shipments.map(shipment => {
    const entry = document.createElement("li");
    const photo = document.createElement("a");
    photo.href = "api.php?shipment_photo=" + encodeURIComponent(shipment.order_id);
    photo.target = "_blank";
    photo.rel = "noopener";
    photo.textContent = "查看佐證照片";
    entry.append(shipment.order_id + " · " + display(shipment.sku_id) + " · " +
      Number(shipment.quantity_kg) + " kg · 批次 " + shipment.lot_reference + " · " +
      shipment.operator_name + " · " + shipment.shipped_at + "　", photo);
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
    if (!["image/png", "image/jpeg"].includes(file.type) || file.size > 2097152) {
      shipMessage("請上傳最大 2 MB 的 PNG 或 JPEG 照片。", true);
      return;
    }
    shipMessage("正在讀取照片上的條碼…");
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
    if (version !== uploadVersion) return;
    let barcode;
    try {
      barcode = readBarcode(image, image.naturalWidth, image.naturalHeight);
    } catch {
      // A photo may be valid even if no Code 128 barcode is readable.
    }
    shipmentPhoto = {barcode, data:url.split(",", 2)[1]};
    get("shipPreview").src = url;
    get("shipPreview").hidden = false;
    shipmentCheck();
  } catch {
    if (version === uploadVersion) shipMessage("無法開啟出貨照片，請重新上傳。", true);
  }
}
get("shipDemo").addEventListener("click", () => {
  const sample = shippingSamples[shipOrders.get(shipOrder.value)?.sku]?.file;
  if (!sample) return;
  get("shipPhoto").value = "";
  scanShipmentFile(undefined, async () => {
    const response = await fetch("attachments/" + sample);
    if (!response.ok) throw new Error("Sample label unavailable");
    return response.blob();
  });
});
shipForm.addEventListener("submit", async event => {
  event.preventDefault();
  shipmentCheck();
  if (get("shipSubmit").disabled) return;
  shipping = true;
  get("shipSubmit").disabled = true;
  let message;
  let failed = false;
  try {
    await request({action:"ship", source:shipOrder.value, barcode:shipmentPhoto.barcode,
      photo:shipmentPhoto.data, lot:get("shipLot").value, quantity:get("shipQty").value,
      weight:get("shipWeight").value, operator:get("shipOperator").value});
    resetShipmentForm();
    message = "已扣除庫存、釋放預留並儲存出貨照片。";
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
