// Estimates are integer cents. PHP recalculates and locks each amount from database quantities.
const accounting = (() => {
  let state = null;
  const drafts = new Map();
  const labels = {kg:"公斤",box:"箱",bag:"袋"};

  function element(tag, text) {
    const node = document.createElement(tag);
    if (text !== undefined) node.textContent = text;
    return node;
  }

  function control(container, label, node) {
    const wrapper = element("label",label);
    wrapper.append(node);
    container.append(wrapper);
    return node;
  }

  function bases(product) {
    const packageBasis = product?.mode === "fixed" && {"箱":"box","袋":"bag"}[product.source_unit];
    return [packageBasis || "kg"];
  }

  function basisSelect(product, value) {
    const field = element("select");
    for (const code of bases(product)) field.add(new Option("每" + labels[code],code));
    if (bases(product).includes(value)) field.value = value;
    return field;
  }

  function scaled(value, precision, digits) {
    const parts = String(value ?? "").match(new RegExp("^(\\d{1," + digits + "})(?:\\.(\\d{1," + precision + "}))?$"));
    return parts ? BigInt(parts[1] + (parts[2] ?? "").padEnd(precision,"0")) : null;
  }

  function cents(price, quantity) {
    const rate = scaled(price,4,10);
    const units = scaled(quantity,3,9);
    return rate && units ? (rate * units + 50000n) / 100000n : null;
  }

  // 90.0000 → 90；12.5000 → 12.5（後端兩種寫法都收）
  function plain(value) {
    const text = String(value ?? "");
    return text.includes(".") ? text.replace(/0+$/,"").replace(/\.$/,"") : text;
  }

  function money(value) {
    return "NT$ " + value / 100n + "." + String(value % 100n).padStart(2,"0");
  }

  function orderPanel(host, orderId, lines, status) {
    host.hidden = !state || status === "shipped";
    if (host.hidden || lines.length === 0) {
      host.replaceChildren();
      delete host.dataset.key;
      return;
    }
    const lock = state.locked[orderId];
    const key = JSON.stringify([orderId,status,lock?.revision ?? 0,lines.map(line =>
      [line.sku_id,state.prices[line.sku_id]?.price_id])]);
    if (host.dataset.key === key && host.refreshAccounting) {
      host.refreshAccounting(lines);
      return;
    }
    host.dataset.key = key;
    host.replaceChildren(element("legend","交易售價（模擬）"));
    const note = element("p",status === "reserved"
      ? (lock ? "已鎖定版本 " + lock.revision + "。照價目表不用另外確認；要改價才填原因。"
              : "此單還沒有價格版本：出貨時會自動依價目表鎖定，也可以現在按「依價目表鎖定售價」。")
      : "已自動帶入價目表售價，按「確認並預留」就會鎖定。要改價再改單價並填原因。");
    note.className = "caption";
    host.append(note);
    const previous = drafts.get(key);
    const fields = lines.map((line,index) => {
      const product = products.get(line.sku_id);
      const defaultPrice = state.prices[line.sku_id];
      const old = lock?.lines[index]?.sku_id === line.sku_id && status === "reserved" ? lock.lines[index] : null;
      const row = element("div");
      row.className = "fields";
      const unit = control(row,(product ? display(line.sku_id) : "請先選擇商品") + " · 計價單位",
        basisSelect(product,previous?.lines[index]?.basis ?? old?.basis ?? defaultPrice?.basis));
      const input = control(row,"確認單價",element("input"));
      input.inputMode = "decimal";
      input.value = plain(previous?.lines[index]?.unit_price ?? old?.unit_price ?? defaultPrice?.unit_price ?? "");
      const estimate = element("p");
      estimate.className = "caption";
      host.append(element("p",defaultPrice ? "價目表 " + plain(defaultPrice.unit_price) + " 元／" + labels[defaultPrice.basis]
        : "此商品尚無有效的預設售價。"),row,estimate);
      return {unit,input,estimate,defaultPrice,sku:line.sku_id};
    });
    const total = element("p");
    total.setAttribute("aria-live","polite");
    host.append(total);
    const operator = control(host,"價格確認人（選填）",element("input"));
    operator.maxLength = 80;
    operator.placeholder = "留空記為「" + (state.default_operator ?? "價目表預設") + "」";
    operator.value = previous?.operator ?? "";
    const reason = control(host,"改價原因（只有改價時必填）",element("textarea"));
    reason.placeholder = "照價目表不用填";
    reason.rows = 1;
    reason.maxLength = 500;
    reason.value = previous?.reason ?? "";
    const collect = () => ({
      expected_revision: lock?.revision ?? 0, operator:operator.value, reason:reason.value,
      lines:fields.map(row => ({sku_id:row.sku, basis:row.unit.value,
        unit_price:row.input.value.trim(), default_price_id:row.defaultPrice?.price_id ?? null}))
    });
    host.collectAccounting = collect;
    let quantities = lines;
    const update = () => {
      let sum = 0n;
      let complete = true;
      fields.forEach((row,index) => {
        const q = quantities[index];
        const amount = cents(row.input.value.trim(),row.unit.value === "kg" ? q.quantity_kg : q.quantity);
        if (amount === null) complete = false;
        else sum += amount;
        row.estimate.textContent = (q.quantity || "—") + " " + (products.get(row.sku)?.source_unit ?? "") + " · 預估小計 " + (amount === null ? "待確認" : money(amount));
      });
      total.textContent = "預估總額 " + (complete ? money(sum) : "待確認");
      const edited = fields.some((row,index) => {
        const base = old => old && row.unit.value === old.basis && scaled(row.input.value.trim(),4,10) === scaled(old.unit_price,4,10);
        return row.input.value.trim() !== "" && !base(row.defaultPrice) && !base(lock?.lines[index]);
      });
      reason.required = edited;
      reason.closest("label").classList.toggle("error", edited && !reason.value.trim());
      host.dataset.priceEdited = edited ? "1" : "";
    };
    host.refreshAccounting = updated => { quantities = updated; update(); };
    // Assign one listener for this host even when the order changes.
    host.oninput = () => { drafts.set(key,collect()); update(); };
    if (status === "reserved") {
      const confirm = element("button",lock ? "重新確認交易價格" : "依價目表鎖定售價");
      confirm.type = "button";
      confirm.className = "btn quiet";
      const feedback = element("p");
      feedback.setAttribute("role","status");
      feedback.className = "acc-price-status";
      confirm.addEventListener("click", async () => {
        confirm.disabled = true;
        try {
          await request({action:"accounting-confirm-reserved",order_id:orderId,pricing:collect()});
          const currentRoot = document.getElementById("accountingOrderPricing");
          const status = (currentRoot === host ? currentRoot : get("faxPendingOrderDetails")).querySelector(".acc-price-status");
          if (status) status.textContent = "交易價格已保存。";
        } catch (error) {
          feedback.textContent = error.message;
        } finally {
          confirm.disabled = false;
        }
      });
      host.append(confirm,feedback);
    }
    update();
  }

  function review() {
    const sourceId = docId(selected);
    const order = orders.get(sourceId);
    const lines=lineRows().map(row=>{
      const {sku,quantity,product}=rowFields(row);
      const grams=requestedGrams(product,row);
      return {sku_id:sku.value,quantity:quantity.value,quantity_kg:Number.isFinite(grams)?(grams/1000).toFixed(3):""};
    });
    orderPanel(get("accountingOrderPricing"),"ORD-" + sourceId,lines,order?.status ?? "pending");
  }

  function fax(container, order) {
    if (!state) return null;
    const panel = element("fieldset");
    panel.className = "fax-fold";
    container.append(panel);
    orderPanel(panel,order.order_id,order.lines,order.status);
    return panel;
  }

  function receiptProduct() {
    const select = get("accPurchaseBasis");
    const sku = get("receiptSku").value;
    if (select.dataset.sku !== sku) {
      select.dataset.sku = sku;
      select.replaceChildren(...bases(products.get(sku)).map(code => new Option("每" + labels[code],code)));
      const price = get("accPurchasePrice");
      // 換商品：上一個商品自動帶的價格清掉，下面重新帶這個商品的模擬進價；手動填的保留。
      if (price.dataset.auto === price.value) price.value = "";
    }
    {
      // 採購單價空著（或仍是自動帶的）就帶這個商品的模擬進價，可改。
      const price = get("accPurchasePrice");
      const simulated = state?.purchase_prices?.[sku];
      if (simulated && bases(products.get(sku)).includes(simulated.basis) && document.activeElement !== price
        && (!price.value.trim() || price.dataset.auto === price.value)) {
        select.value = simulated.basis;
        price.value = plain(simulated.unit_price);
        price.dataset.auto = price.value;
      }
    }
    const product = products.get(sku);
    const count = get("receiptQty").value;
    const weight = product?.mode === "actual_weight" ? get("receiptWeight").value
      : product && count ? (Number(count) * Number(product.factor)).toFixed(3) : "";
    const amount = cents(get("accPurchasePrice").value,select.value === "kg" ? weight : count);
    // 採購單價自動帶 product_purchase_prices 模擬進價（售價×0.6，migrations/019），可改；售價只當參考。
    const sale = state?.prices?.[sku];
    const simulated = state?.purchase_prices?.[sku];
    const price = get("accPurchasePrice");
    const auto = simulated && price.value && price.dataset.auto === price.value
      ? " · 已帶入模擬進價 " + plain(simulated.unit_price) + " 元／" + labels[simulated.basis] + "（可改）" : "";
    const reference = sale && sale.basis === select.value
      ? " · 參考售價 " + plain(sale.unit_price) + " 元／" + labels[sale.basis] : "";
    get("accPurchaseEstimate").textContent = "採購預估 " + (amount === null ? "待確認" : money(amount)) + auto + reference;
  }

  // 依標籤上印的供應商編號帶入；使用者自己選過別家就不蓋掉。
  function suggestSupplier(id) {
    const supplier = get("accSupplier");
    if (!state || !id || !state.suppliers.some(row => row.supplier_id === id)) return false;
    if (supplier.value && supplier.dataset.auto !== supplier.value) return false;
    supplier.value = id;
    supplier.dataset.auto = id;
    supplierHint();
    return true;
  }

  function supplierHint() {
    const hint = get("accSupplierHint");
    const supplier = get("accSupplier");
    let text = "";
    if (state && !state.suppliers.length) {
      text = "尚未建立供應商：帳務模組已開啟，入庫時一定要選供應商（才會產生應付帳款），所以目前無法入庫。請先建立供應商資料（migrations/018-demo-suppliers.sql）。";
    } else if (state && supplier.value && supplier.dataset.auto === supplier.value) {
      text = "已依標籤上的供應商編號 " + supplier.value + " 帶入，可改選。";
    }
    hint.textContent = text;
    hint.hidden = !text;
    hint.classList.toggle("error", Boolean(state && !state.suppliers.length));
  }

  // 帳務開啟時「確認進貨並入庫」為什麼不能按；沒開帳務回空字串。
  function receiptBlocker() {
    if (!state) return "";
    if (!state.suppliers.length) return "還不能入庫：尚未建立供應商，帳務模組開啟時入庫必須選供應商。";
    if (!get("accSupplier").value) return "還不能入庫：請在「採購價格」選擇供應商（標籤上印的供應商編號）。";
    if (!get("accPurchasePrice").value.trim()) return "還不能入庫：請填實際採購單價。";
    return "";
  }

  function receipt() {
    if (!state) return {};
    return {supplier_id:get("accSupplier").value, purchase_basis:get("accPurchaseBasis").value,
      purchase_price:get("accPurchasePrice").value.trim()};
  }

  function shipment(order, fieldsFor) {
    const message=get("accShipment");
    message.hidden=!state || !order;
    if (message.hidden) return "";
    const lock=state.locked["ORD-"+order.id];
    const lookup=new Map((lock?.lines??[]).map(line=>[Number(line.line_no),line]));
    let pending=false;
    if (!lock) {
      // 舊預留單沒有價格快照：出貨時後端依價目表自動鎖定（accountingEnsureDefaultPrices）。
      if (order.lines.some(line=>!state.prices[line.sku])) {
        message.replaceChildren("有品項沒有價目表價格，請先到「商品價目」補上。");
        return "有品項沒有價目表價格。";
      }
      order.lines.forEach(line=>lookup.set(line.line_no,{...state.prices[line.sku],sku_id:line.sku}));
      pending=true;
    } else if (lookup.size!==order.lines.length || order.lines.some(line=>lookup.get(line.line_no)?.sku_id!==line.sku)) {
      const link=element("a","回已預留清單重新確認");
      link.href="#reserved-orders";
      message.replaceChildren("訂單在鎖價後有變動。",link);
      return "請先重新確認整單售價。";
    }
    const rows=element("ul");
    let total=0n;
    let complete=true;
    for(const line of order.lines){
      const price=lookup.get(line.line_no), fields=fieldsFor(line.line_no), product=products.get(line.sku);
      const quantity=fields?.quantity.value??"";
      const kg=fields?.weight?.value??(quantity && product ? (Number(quantity)*Number(product.factor)).toFixed(3):"");
      const billed=price.basis==="kg"?kg:quantity;
      const amount=cents(price.unit_price,billed);
      if(amount===null)complete=false;
      else total+=amount;
      rows.append(element("li",display(line.sku)+" · 實出 "+(billed || "—")+" "+labels[price.basis]+
        " × "+plain(price.unit_price)+" 元 · "+(amount===null?"待確認":money(amount))));
    }
    message.replaceChildren(element("strong",(pending?"價目表售價（出貨時自動鎖定）":"鎖定價格版本 "+lock.revision)+
      " · 整單出貨金額 "+(complete?money(total):"待確認")),rows);
    return "";
  }

  get("review").addEventListener("input",review);
  document.addEventListener("farm:render",review);

  function updateState(next) {
    state = next ?? null;
    get("accountingLedger").hidden = get("accPurchaseFields").hidden = !state;
    const supplier = get("accSupplier");
    const selectedSupplier = supplier.value;
    supplier.required = get("accPurchasePrice").required = Boolean(state);
    if (!state) return;
    supplier.replaceChildren(new Option("選擇供應商",""),
      ...state.suppliers.map(row => new Option(row.display_name,row.supplier_id)));
    supplier.value = selectedSupplier;
    if (supplier.value !== selectedSupplier) delete supplier.dataset.auto;
    supplier.disabled = !state.suppliers.length;
    supplierHint();
    document.dispatchEvent(new CustomEvent("accounting:state",{detail:state}));
    receiptProduct();
  }

  get("accSupplier").addEventListener("change", () => {
    delete get("accSupplier").dataset.auto;
    supplierHint();
  });

  return {fax,review,receipt,shipment,updateState,receiptProduct,suggestSupplier,receiptBlocker,
    pricing:() => state ? get("accountingOrderPricing").collectAccounting?.() : undefined};
})();
