(() => {
  const orderActions = document.getElementById("faxOrderActions");
  const orderCreator = document.getElementById("faxOrderCreator");
  const orderCreate = document.getElementById("faxOrderCreate");
  const orderStatus = document.getElementById("faxOrderStatus");
  const orderLink = document.getElementById("faxOrderLink");
  const deepLink = new URLSearchParams(location.search);
  const section = document.getElementById("faxReview");
  const form = document.getElementById("faxReviewForm");
  const text = document.getElementById("faxReviewStatus");
  const rows = document.getElementById("faxReviewLines");
  const resolutions = document.getElementById("faxReviewResolutions");
  const saveButton = document.getElementById("faxReviewSave");
  const reloadButton = document.getElementById("faxReviewReload");
  const editorFields = document.getElementById("faxReviewFields");
  const versionSelect = document.getElementById("faxReviewVersion");
  const versionPreview = document.getElementById("faxReviewVersionPreview");
  const messages = {
    missing_customer: "請選擇客戶", unknown_customer: "客戶未配對", required_date: "請填寫日期",
    delivery_out_of_range: "交貨日期不在後端提供的接單日起一年內",
    whole_unit_required: "固定規格的箱裝及袋裝數量必須為整數",
    duplicate_sku: "同單 SKU 重複，須逐列核對，不能確認完成",
    invalid_date: "日期不合法", required_sku: "請選擇 SKU", unknown_product: "商品未配對",
    missing_package: "缺少包裝規格", package_conflict: "包裝規格與主檔衝突",
    missing_unit: "缺少訂購單位", unit_conflict: "訂購單位與主檔不符",
    missing_quantity: "缺少數量", invalid_quantity: "數量不合法",
    missing_actual_weight: "缺少文件實重", invalid_actual_weight: "重量不合法",
    actual_weight_conflict: "文件實重與固定規格換算不一致", invalid_conversion: "需求重量不合法",
    confirm_changed_package_quantity: "SKU、規格或單位已變更，請重新核對數量",
    unresolved_source_issue: "請填寫原始異常的處理原因",
    confirm_actual_weight: "請核對文件實重",
    required_operator: "請填寫核對者", required_reason: "請填寫修正原因",
  };
  const labels = {
    customer_name: "客戶", order_date: "訂單日期", delivery_date: "交貨日期",
    product_name: "商品", package_spec: "包裝規格", unit: "訂購單位", quantity: "數量",
    actual_weight_kg: "文件實重", sku_id: "商品 SKU", notes: "備註",
  };
  const rebaseButton = document.getElementById("faxReviewRebase");
  const manualButton = document.getElementById("faxReviewManual");
  const addLine = document.getElementById("faxReviewAddLine");
  const sourceLabel = entry => entry.source_type === "MANUAL" ? "人工輸入" : "AI 第 " + entry.source_attempt + " 次";
  // 主檔比對狀態（顯示在對應欄位下方）
  const matchHints = {
    missing_customer: "原稿沒有客戶名稱", unknown_customer: "主檔找不到這個客戶", ambiguous_customer: "有多個客戶候選",
    missing_product: "原稿沒有商品名稱", unknown_product: "主檔找不到這個商品", ambiguous_product: "有多個 SKU 候選",
    missing_package: "原稿沒有包裝規格", package_conflict: "包裝規格與主檔不符", missing_unit: "原稿沒有單位",
    unit_conflict: "單位與主檔不符", source_uncertain: "原稿欄位待確認",
  };
  const columnLabels = ["明細", "商品 SKU", "包裝規格", "單位", "數量", "文件實重 kg", "數量確認", "需求 kg"];
  const badge = document.getElementById("faxBadge");
  const customerHint = document.getElementById("faxCustomerHint");

  rebaseButton.addEventListener("click", () => {
    if (!active?.state.result || active.conflict || !window.confirm("將以最新 AI 結果開始核對，先前保存版本仍可查看。")) return;
    active.source = active.state.result;
    active.dirty = true;
    active.pending = null;
    drawEditor(active.source);
    updateSaveButtons();
    validate();
  });

  manualButton.addEventListener("click", async () => {
    const context = active;
    if (!context || context.loading || context.saving || context.conflict) return;
    if (context.dirty && !window.confirm("切換來源會捨棄尚未保存的輸入。已保存的版本會保留。")) return;
    manualButton.disabled = true;
    try {
      const source = await reviewRequest("manual-review", context);
      if (context !== active) return;
      context.source = source;
      context.dirty = true;
      context.pending = null;
      context.orderError = "";
      drawEditor(source);
      form.hidden = false;
      updateSaveButtons();
      validate();
    } catch {
      if (context === active) document.getElementById("faxReviewSource").textContent = "無法載入人工輸入表單，請重新讀取。";
    } finally {
      manualButton.disabled = false;
    }
  });

  function redrawManualLines(index) {
    const draft = collect();
    if (index === undefined) draft.lines.push({});
    else draft.lines.splice(index, 1);
    drawEditor(active.source, draft);
    form.dispatchEvent(new Event("input"));
    rows.querySelectorAll("select")[Math.min(index ?? draft.lines.length - 1, draft.lines.length - 1)]?.focus();
  }

  addLine.addEventListener("click", () => {
    if (active?.source?.manual && active.lineInputs.length < 100) redrawManualLines();
  });

  let active = null;
  let renderVersion = 0;
  let requestVersion = 0;
  let timer = 0;

  function setStatus(message, error = false) {
    text.textContent = message;
    text.classList.toggle("error", error);
  }

  function optionList(select, catalog, candidates, idField, caption, emptyLabel) {
    select.replaceChildren(new Option(emptyLabel, ""));
    const suggested = new Set(candidates.map(row => row[idField]));
    for (const [name, options] of [
      ["比對候選", catalog.filter(row => suggested.has(row[idField]))],
      ["其他主檔項目", catalog.filter(row => !suggested.has(row[idField]))],
    ]) {
      if (!options.length) continue;
      const group = document.createElement("optgroup");
      group.label = name;
      for (const row of options) group.append(new Option(caption(row), row[idField]));
      select.append(group);
    }
  }

  // 整張單都沒有秤重商品（也沒有原稿實重）時，整欄「文件實重 kg」連表頭一起隱藏。
  function syncWeightColumn() {
    const any = (active?.lineInputs ?? []).map(line => line.syncWeight()).some(Boolean);
    rows.closest("table")?.classList.toggle("fax-no-weight", !any);
  }

  function inputField(kind, label, value) {
    const element = document.createElement(kind);
    element.setAttribute("aria-label", label);
    if (kind === "input") {
      element.type = "text";
      element.value = value ?? "";
    }
    return element;
  }

  function fieldValue(key, fallback = "") {
    return form.elements.namedItem(key).value || fallback;
  }

  function collect() {
    const lines = active.lineInputs.map(({sku, spec, unit, quantity, actual, confirmed, actualConfirmed}) => ({
      sku_id: sku.value, package_spec: spec.value, unit: unit.value, quantity: quantity.value,
      actual_weight_kg: actual.value, quantity_confirmed: confirmed.checked,
      actual_weight_confirmed: actualConfirmed.checked,
    }));
    return {
      customer_id: fieldValue("customer_id"), order_date: fieldValue("order_date"),
      delivery_date: fieldValue("delivery_date"), notes: fieldValue("notes"),
      operator: fieldValue("operator"), reason: fieldValue("reason"), lines,
      resolutions: Object.fromEntries(active.resolutionInputs.map(([id, input]) => [id, input.value])),
    };
  }

  function renderAudit() {
    const list = document.getElementById("faxReviewAudit");
    list.replaceChildren();
    versionSelect.replaceChildren(new Option("選擇歷史版本", ""));
    for (const entry of active.revisions) {
      const item = document.createElement("li");
      const stamp = new Date(entry.saved_at).toLocaleString("zh-TW");
      item.textContent = [
        "版本 " + entry.revision, sourceLabel(entry), "核對者（自行填寫）" + entry.editor_label,
        stamp, entry.ready ? "欄位核對完整" : "仍待核對", entry.reason,
      ].filter(Boolean).join(" · ");
      list.append(item);
      versionSelect.append(new Option("版本 " + entry.revision + " · " + stamp, String(entry.revision)));
    }
    versionSelect.disabled = !active.revisions.length;
    document.getElementById("faxReviewNoAudit").hidden = Boolean(active.revisions.length);
  }

  function drawEditor(source, draft) {
    document.getElementById("fax").classList.toggle("fax-manual-mode", source.manual === true);
    const catalog = source.review_catalog;
    const matches = source.master_data ?? {customer: {candidates: []}, lines: []};
    const extracted = source.extracted ?? {items: []};
    const bounds = source.date_bounds;
    document.getElementById("faxReviewSource").textContent =
      source.manual ? "來源：人工輸入，請對照左側原稿填寫" :
        "來源：AI 第 " + source.attempt + " 次辨識（" + (source.provider === "gemini" ? "Gemini" : "離線測試") + "），請對照左側原稿";
    document.getElementById("faxReviewReasonLabel").textContent =
      source.manual ? "人工接續原因（必填）" : "修正原因";
    const delivery = form.elements.namedItem("delivery_date");
    delivery.min = bounds.min_delivery_date;
    delivery.max = bounds.max_delivery_date;
    document.getElementById("faxReviewDateBounds").textContent =
      "可選 " + delivery.min + " ～ " + delivery.max + "（收件 " + bounds.received_at.replace("T", " ").slice(0, 16) + "）";
    const customer = form.elements.namedItem("customer_id");
    optionList(customer, catalog.customers, matches.customer.candidates, "customer_id",
      row => row.customer_id + " " + row.display_name, "請選擇客戶");
    customer.value = draft?.customer_id ?? matches.customer.customer?.customer_id ?? "";
    const customerMatch = matches.customer;
    const candidateNames = (customerMatch.candidates ?? []).map(row => row.customer_id + " " + row.display_name);
    customerHint.dataset.base = customerMatch.customer || !customerMatch.status ? "" : [
      (extracted.customer_name ? "原稿「" + extracted.customer_name + "」：" : "") + (matchHints[customerMatch.status] ?? "待確認"),
      candidateNames.length ? "候選 " + candidateNames.join("、") + "（列在選單最上方）" : "",
    ].filter(Boolean).join("；");
    customerHint.textContent = customerHint.dataset.base;
    customerHint.className = "field-hint candidate";
    for (const field of ["order_date", "delivery_date", "notes", "operator", "reason"]) {
      form.elements.namedItem(field).value = draft?.[field] ?? extracted[field] ?? "";
    }
    rows.replaceChildren();
    const items = source.manual ? (draft?.lines ?? [{}]) : (extracted.items.length ? extracted.items : [{}]);
    addLine.hidden = !source.manual;
    addLine.disabled = items.length >= 100;
    active.lineInputs = items.map((item, index) => {
      const line = index + 1;
      const proposal = draft?.lines[index];
      const match = matches.lines[index];
      const row = document.createElement("tr");
      const cells = [];
      const append = content => {
        const cell = document.createElement("td");
        cell.dataset.label = columnLabels[cells.length];
        cell.append(content);
        row.append(cell);
        cells.push(cell);
      };
      append(String(line));
      const sku = inputField("select", "明細 " + line + " 的 SKU");
      optionList(sku, catalog.products, match?.candidates ?? [], "sku_id",
        product => [product.sku_id, product.name, product.specification].join(" · "), "請選擇商品 SKU");
      sku.value = proposal?.sku_id ?? match?.product?.sku_id ?? "";
      const detail = document.createElement("small");
      const matchNote = match && match.status !== "matched" && matchHints[match.status]
        ? "原稿" + (item.product_name ? "「" + item.product_name + "」" : "") + "：" + matchHints[match.status] : "";
      const showSpec = () => {
        const selected = catalog.products.find(product => product.sku_id === sku.value);
        detail.textContent = [selected ? "主檔 " + selected.specification + " · " + selected.source_unit : "", matchNote]
          .filter(Boolean).join("　");
      };
      showSpec();
      append(sku);
      cells[1].append(detail);
      const spec = inputField("input", "明細 " + line + " 的包裝規格", proposal?.package_spec ?? item.package_spec);
      spec.maxLength = 180;
      const unit = inputField("input", "明細 " + line + " 的訂購單位", proposal?.unit ?? item.unit);
      unit.maxLength = 32;
      const quantity = inputField("input", "明細 " + line + " 的訂購數量", proposal?.quantity ?? item.quantity);
      const actual = inputField("input", "明細 " + line + " 的文件實重（kg）", proposal?.actual_weight_kg ?? item.actual_weight_kg);
      for (const field of [quantity, actual]) {
        field.maxLength = 32;
        field.inputMode = "decimal";
      }
      for (const field of [spec, unit, quantity, actual]) append(field);
      const actualLabel = document.createElement("label");
      actualLabel.className = "fax-check";
      const actualConfirmed = document.createElement("input");
      actualConfirmed.type = "checkbox";
      actualConfirmed.checked = proposal?.actual_weight_confirmed ?? false;
      actualLabel.append(actualConfirmed, "實重已核對");
      cells[5].append(actualLabel);
      actual.addEventListener("input", () => { actualConfirmed.checked = false; });
      const confirmation = document.createElement("label");
      confirmation.className = "fax-check";
      confirmation.title = "已按所選規格重新核對數量";
      const confirmed = document.createElement("input");
      confirmed.type = "checkbox";
      confirmed.checked = proposal?.quantity_confirmed ?? false;
      confirmed.setAttribute("aria-label", "明細 " + line + " 已按所選規格重新核對數量");
      confirmation.append(confirmed, "已核對");
      append(confirmation);
      const weight = document.createElement("output");
      weight.textContent = "—";
      append(weight);
      // 文件實重只給秤重計價（conversion_mode=actual_weight）商品用；固定規格商品不顯示，
      // 除非原稿已辨識出實重（後端仍會檢查，要讓人看得到才能核對或清掉）。
      const syncWeight = () => {
        const selected = catalog.products.find(product => product.sku_id === sku.value);
        const show = selected?.conversion_mode === "actual_weight" || actual.value.trim() !== "";
        cells[5].classList.toggle("weight-off", !show);
        return show;
      };
      sku.addEventListener("change", () => { showSpec(); confirmed.checked = false; syncWeight(); syncWeightColumn(); });
      if (source.manual && items.length > 1) {
        const remove = document.createElement("button");
        remove.type = "button";
        remove.className = "btn-link";
        remove.textContent = "移除";
        remove.setAttribute("aria-label", "移除明細 " + line);
        remove.addEventListener("click", () => redrawManualLines(index));
        cells[0].append(" ", remove);
      }
      for (const field of [spec, unit, quantity]) field.addEventListener("input", () => { confirmed.checked = false; });
      rows.append(row);
      const fieldCells = {sku_id: cells[1], package_spec: cells[2], unit: cells[3], quantity: cells[4], actual_weight_kg: cells[5]};
      const fieldInputs = {sku_id: sku, package_spec: spec, unit, quantity, actual_weight_kg: actual};
      return {sku, spec, unit, quantity, actual, confirmed, actualConfirmed, weight, fieldCells, fieldInputs, syncWeight};
    });
    syncWeightColumn();
    resolutions.replaceChildren();
    active.resolutionInputs = (source.display_issues ?? []).map(issue => {
      const label = document.createElement("label");
      const number = issue.line_number ? "明細 " + issue.line_number + " · " : "";
      const input = inputField("input", "異常處理原因", draft?.resolutions?.[issue.id]);
      input.setAttribute("aria-label", "處理原因：" + issue.reason);
      input.maxLength = 500;
      const hint = document.createElement("span");
      hint.className = "field-hint error";
      label.append(number + (labels[issue.field] ?? issue.field) + " · " + issue.reason, input, hint);
      resolutions.append(label);
      input.dataset.issueKey = issue.field + ":" + (issue.line_number ?? "");
      return [issue.id, input];
    });
    document.getElementById("faxReviewResolutionSection").hidden = !active.resolutionInputs.length;
    document.getElementById("faxReviewIssues").replaceChildren();
    renderAudit();
  }

  async function reviewRequest(action, context, {attempt, revision, body} = {}) {
    const query = new URLSearchParams({action, id: context.id});
    if (attempt) query.set("attempt", attempt);
    if (body && context.source?.manual) query.set("source", "manual");
    if (revision) query.set("revision", revision);
    const options = {cache: "no-store"};
    if (body) Object.assign(options, {
      method: "POST", headers: {"Content-Type": "application/json"}, body: JSON.stringify(body),
    });
    const response = await fetch("fax-api.php?" + query, options);
    const data = await response.json();
    if (!response.ok) {
      const error = new Error(data.error ?? "request_failed");
      error.detail = data.detail ?? "";
      throw error;
    }
    return data;
  }

  // 後端錯誤代碼（invalid_review、order_link_conflict）附帶的 detail：欄位或原因。
  const detailFields = {
    customer_id: "客戶", order_date: "訂單日期", delivery_date: "交貨日期", notes: "備註", operator: "核對者",
    reason: "修正原因", resolution: "異常處理原因", sku_id: "商品 SKU", package_spec: "包裝規格",
    unit: "訂購單位", quantity: "數量", actual_weight_kg: "文件實重",
  };
  const detailReasons = {
    content_type: "請求不是 JSON 格式", too_large: "資料超過 256 KB", json_syntax: "JSON 語法錯誤",
    json_not_object: "內容不是 JSON 物件", source_mode: "來源參數錯誤（AI／人工）", resolutions: "異常處理原因格式錯誤",
    request_id: "保存請求缺少識別碼", expected_revision: "保存請求的版本號無效", draft: "保存請求缺少草稿內容",
    document_linked: "這份傳真已連到其他訂單", source_id_mismatch: "傳真來源編號與訂單不一致",
    document_link_failed: "傳真文件無法連到新訂單（可能已在其他分頁建單）", link_missing: "建單後找不到連結紀錄",
  };
  function errorDetail(detail) {
    if (!detail) return "";
    const [key, extra] = String(detail).split(":");
    if (key === "line_count") return "品項列數與來源不符（應為 " + extra + " 列）";
    if (key === "line_format") return "第 " + extra + " 列格式錯誤";
    if (detailReasons[key]) return detailReasons[key];
    const line = key.match(/^lines\.(\d+)\.(\w+)$/);
    const field = line ? "第 " + line[1] + " 列「" + (detailFields[line[2]] ?? line[2]) + "」"
      : "「" + (detailFields[key] ?? key) + "」";
    return field + "不是文字或超過 " + extra + " 字";
  }
  function errorText(error) {
    if (error?.message === "invalid_review") {
      return "核對資料格式不正確：" + (errorDetail(error.detail) || "請重新載入後再試") + "。";
    }
    if (error?.message === "order_link_conflict") {
      return "建單連結衝突：" + (errorDetail(error.detail) || "這份傳真已連到其他訂單") + "。請重新載入查看狀態。";
    }
    return "";
  }

  // 清掉上一輪標在欄位旁的錯誤
  function clearInlineIssues() {
    for (const node of form.querySelectorAll(".inline-issue")) node.remove();
    for (const node of form.querySelectorAll("[aria-invalid]")) node.removeAttribute("aria-invalid");
    for (const hint of form.querySelectorAll("[data-issue]")) { hint.textContent = ""; hint.classList.remove("error"); }
    for (const [, input] of active?.resolutionInputs ?? []) input.nextElementSibling.textContent = "";
    customerHint.textContent = customerHint.dataset.base ?? "";
    customerHint.className = "field-hint candidate";
  }

  // 把驗證問題放到對應欄位下方；找不到欄位的才列在下方清單
  function placeIssue(issue, message) {
    if (issue.code === "unresolved_source_issue") {
      const input = active.resolutionInputs.map(([, field]) => field)
        .find(field => field.dataset.issueKey === issue.field + ":" + (issue.line_number ?? ""));
      if (input) {
        input.setAttribute("aria-invalid", "true");
        input.nextElementSibling.textContent = message;
        return true;
      }
      return false;
    }
    if (issue.line_number) {
      const line = active.lineInputs[issue.line_number - 1];
      const cell = line?.fieldCells[issue.field];
      if (!cell) return false;
      line.fieldInputs[issue.field].setAttribute("aria-invalid", "true");
      if (issue.field === "actual_weight_kg") {
        cell.classList.remove("weight-off");
        rows.closest("table")?.classList.remove("fax-no-weight");
      }
      const hint = document.createElement("span");
      hint.className = "field-hint error inline-issue";
      hint.textContent = message;
      cell.append(hint);
      return true;
    }
    if (issue.field === "customer_name") {
      form.elements.namedItem("customer_id").setAttribute("aria-invalid", "true");
      customerHint.textContent = [message, customerHint.dataset.base].filter(Boolean).join("。");
      customerHint.className = "field-hint error";
      return true;
    }
    const element = form.elements.namedItem(issue.field);
    if (!element) return false;
    element.setAttribute("aria-invalid", "true");
    const hint = element.parentElement.querySelector("[data-issue]");
    if (hint) {
      hint.textContent = message;
      hint.classList.add("error");
    } else {
      const extra = document.createElement("span");
      extra.className = "field-hint error inline-issue";
      extra.textContent = message;
      element.parentElement.append(extra);
    }
    return true;
  }

  function showValidation(result) {
    for (const [index, line] of result.draft.lines.entries()) {
      active.lineInputs[index].weight.textContent = line.required_weight_kg ?? "—";
    }
    clearInlineIssues();
    const list = document.getElementById("faxReviewIssues");
    list.replaceChildren();
    for (const issue of result.issues) {
      const message = messages[issue.code] ?? issue.code;
      if (placeIssue(issue, message)) continue;
      const entry = document.createElement("li");
      const line = issue.line_number ? "明細 " + issue.line_number + " · " : "";
      entry.textContent = line + (labels[issue.field] ? labels[issue.field] + " · " : "") + message;
      list.append(entry);
    }
    active.ready = result.ready;
    updateBadge();
    const saved = !active.dirty && active.revision > 0;
    if (result.ready && saved) return active.orderState?.order ? "核對完成。" : "核對完成，可以建立待覆核訂單。";
    return result.ready ? "核對完成。保存後即可建立待覆核訂單。"
      : "還有 " + result.issues.length + " 項待確認（已標在欄位下方），可先保存草稿。";
  }

  function updateBadge() {
    const context = active;
    const order = context?.orderState?.order;
    let label = "";
    let tone = "pending";
    if (!context || context.loading) label = "";
    else if (context.state?.run?.status === "processing") label = "辨識中";
    else if (order) {
      label = "訂單" + (orderStatusLabels[order.status] ?? order.status);
      tone = order.status;
    } else if (!context.source) label = context.state?.online_enabled ? "待辨識" : "待人工輸入";
    else if (context.ready && !context.dirty && context.revision > 0) {
      label = "可建單";
      tone = "reserved";
    } else label = "待核對";
    badge.hidden = !label;
    badge.textContent = label;
    badge.className = "badge badge-" + tone;
  }

  const orderMessages = {
    review_not_ready: "請保存一個核對完成的版本，並處理上方阻擋項目。",
    review_source_processing: "新的辨識正在進行。請等待結果後再確認。",
    review_source_outdated: "已有更新的成功辨識結果。請使用最新結果重新核對並保存。",
    review_signature_missing: "目前版本缺少主檔快照。請重新核對並保存。",
    review_master_changed: "客戶或商品主檔已變更。請重新載入、核對並保存新版本。",
    review_version_conflict: "其他分頁已保存新版，請重新載入核對版本。",
    order_migration_required: "待覆核建單尚未啟用。",
    order_creator_required: "請填寫建單人。",
    order_master_changed: "客戶或商品主檔已變更，這張訂單無法預留。請在上方重新核對並保存新版本，再按「以新版本重新送出」。",
    order_cancelled: "訂單已取消。如需恢復或修改，請保存新的核對版本後重新送出。",
    order_not_resubmittable: "訂單已預留或已出貨，不能直接改單。已預留的請先在訂單詳情取消。",
  };
  const orderStatusLabels = {pending: "待覆核", reserved: "已預留", cancelled: "已取消", shipped: "已出貨"};
  const orderCreateLabel = orderCreate.textContent;

  function renderOrderAction() {
    const context = active;
    orderActions.hidden = !context?.source;
    const state = context?.orderState;
    orderLink.hidden = !state?.order;
    orderCreator.disabled = Boolean((state?.order && !state.resubmit) || context?.creatingOrder);
    // 已建單且不能重新送出時，不再顯示建單欄位，只留狀態與連結
    const locked = Boolean(state?.order && !state.resubmit);
    orderCreator.closest("label").hidden = locked;
    orderCreate.hidden = locked;
    // 同一時間只有一個主要按鈕：可建單（或可重新送出）時是建單，否則是保存
    const orderStage = Boolean(state?.enabled && state.revision === context?.revision && !context?.dirty);
    orderCreate.classList.toggle("quiet", !orderStage);
    saveButton.classList.toggle("quiet", orderStage || saveButton.disabled);
    orderCreate.textContent = state?.resubmit ? "以新版本重新送出" : orderCreateLabel;
    orderCreate.disabled = !(state?.enabled && state.revision === context.revision &&
      !context.dirty && !context.saving && !context.conflict && !context.creatingOrder &&
      (context.source.manual || context.state.run?.status !== "processing") && orderCreator.value.trim());
    if (state?.order) {
      orderLink.textContent = "查看共用訂單";
      orderLink.href = "?" + new URLSearchParams({"fax-order": state.order.order_id}) + "#reviewHeading";
      let followUp = "";
      if (context?.creatingOrder) followUp = "正在以新版本重新送出。";
      else if (context?.orderError) followUp = context.orderError;
      else if (state.resubmit && (context?.dirty || context?.saving)) followUp = "請先保存本次核對修正。";
      else if (state.resubmit && state.revision !== context?.revision) followUp = orderMessages.review_version_conflict;
      else if (state.resubmit && state.enabled) followUp = "核對版本 " + state.revision + " 可重新送出；送出後訂單回到待覆核，需重新整單預留。";
      else if (state.reason && state.reason !== "order_exists") followUp = orderMessages[state.reason] ?? "目前無法重新送出。";
      orderStatus.textContent = (state.order.order_no ?? state.order.order_id) + " · " +
        (orderStatusLabels[state.order.status] ?? state.order.status) +
        " · 建單版本 " + state.order.review_revision_no + (followUp ? "。" + followUp : "");
    } else if (context?.creatingOrder) {
      orderStatus.textContent = "正在建立待覆核訂單。";
    } else if (context?.orderError) {
      orderStatus.textContent = context.orderError;
    } else if (context?.dirty || context?.saving) {
      orderStatus.textContent = "請先保存本次核對修正。";
    } else if (context?.conflict || (state?.revision != null && state.revision !== context?.revision)) {
      orderStatus.textContent = orderMessages.review_version_conflict;
    } else if (state?.enabled) {
      orderStatus.textContent = "已符合建單條件。建單後可在共用待覆核清單查看。";
    } else {
      orderStatus.textContent = state ? (orderMessages[state.reason] ?? "目前無法建單。") : "正在確認建單條件。";
    }
    updateBadge();
  }

  async function loadOrderAction(context) {
    const requestId = context.orderRequest = (context.orderRequest ?? 0) + 1;
    try {
      const state = await reviewRequest("order-status", context);
      if (active === context && context.orderRequest === requestId) {
        context.orderState = state;
        renderOrderAction();
      }
    } catch {
      if (active === context && context.orderRequest === requestId) {
        context.orderError = "無法確認建單條件，請重新載入。";
        context.orderState = null;
        renderOrderAction();
      }
    }
  }

  orderCreator.addEventListener("input", renderOrderAction);
  orderCreate.addEventListener("click", async () => {
    const context = active;
    if (!context || orderCreate.disabled) return;
    context.creatingOrder = true;
    context.orderError = "";
    context.orderRequest++;
    renderOrderAction();
    try {
      const result = await reviewRequest("create-pending-order", context, {
        body: {revision: context.revision, creator_label: orderCreator.value.trim()},
      });
      context.orderState = {order: result.order};
      if (result.resubmitted) loadOrderAction(context);
      document.dispatchEvent(new CustomEvent("farm:fax-order-created", {detail: result.order}));
    } catch (error) {
      context.orderError = orderMessages[error.message] ?? (errorText(error) || "建單結果未確認。請查閱狀態後再試。");
      await loadOrderAction(context);
    } finally {
      context.creatingOrder = false;
      if (active === context) renderOrderAction();
    }
  });

  function updateSaveButtons() {
    const disabled = !active?.source || active.saving || active.conflict;
    saveButton.disabled = disabled || (!active.dirty && active.revision > 0);
    reloadButton.hidden = !active?.conflict;
    rebaseButton.hidden = !active?.state.result || active.saving || active.conflict
      || active.source?.attempt === active.state.result.attempt;
    manualButton.hidden = !active || active.loading || active.source?.manual === true;
    // 沒有辨識結果時，改為人工輸入就是下一步，用主要按鈕樣式
    manualButton.className = active?.source ? "btn-link" : "btn";
    manualButton.disabled = Boolean(active?.saving || active?.conflict);
    renderOrderAction();
  }

  async function validate() {
    const context = active;
    if (!context?.source || context.saving) return;
    const version = ++requestVersion;
    try {
      const result = await reviewRequest("validate-review", context, {attempt: context.source.attempt, body: collect()});
      if (version !== requestVersion || context !== active) return;
      const status = showValidation(result);
      setStatus(context.conflict ? "其他分頁已保存較新版本。請重新載入最新版本後再修改。" : status,
        context.conflict || !result.ready);
    } catch (error) {
      if (version === requestVersion && context === active) setStatus(errorText(error) || "目前無法驗證人工資料，請稍後再試。", true);
    }
  }

  async function saveReview() {
    const context = active;
    if (!context?.source || context.saving || context.conflict || (!context.dirty && context.revision > 0)) return;
    requestVersion++;
    const draft = collect();
    const signature = JSON.stringify([context.revision, context.source.attempt, draft]);
    if (context.pending?.signature !== signature) {
      const id = Array.from(crypto.getRandomValues(new Uint8Array(16)), n => n.toString(16).padStart(2, "0")).join("");
      context.pending = {signature, id};
    }
    context.saving = true;
    editorFields.disabled = true;
    updateSaveButtons();
    setStatus("正在保存人工修正版。");
    try {
      const saved = await reviewRequest("save-review", context, {
        attempt: context.source.attempt,
        body: {expected_revision: context.revision, request_id: context.pending.id, draft},
      });
      if (active !== context) return;
      context.revision = saved.revision;
      context.revisions = [saved, ...context.revisions.filter(entry => entry.revision !== saved.revision)];
      context.pending = null;
      context.dirty = false;
      context.ready = saved.ready;
      renderAudit();
      context.orderError = "";
      loadOrderAction(context);
      setStatus("已保存版本 " + saved.revision + "。" + showValidation(saved), !saved.ready);
    } catch (error) {
      if (active !== context) return;
      context.conflict = ["review_version_conflict", "review_request_conflict"].includes(error.message);
      const message = {
        review_operator_required: "請填寫自行申報的核對者，再保存版本。",
        review_reason_required: context.source.manual ? "請填寫人工接續原因，再保存版本。" : "請填寫修正原因，再保存版本。",
        review_version_conflict: "其他分頁已保存較新版本。本分頁輸入仍在，請比對後重新載入最新版本。",
        review_request_conflict: "此保存請求與既有版本衝突。請重新載入最新版本。",
      };
      setStatus(message[error.message] ?? (errorText(error) || "保存結果暫未確認。可用相同內容再按保存，避免重複新增版本。"), true);
    } finally {
      context.saving = false;
      if (active === context) {
        editorFields.disabled = false;
        updateSaveButtons();
      }
    }
  }

  async function render(state, force = false) {
    if (!state?.document) {
      renderVersion++;
      requestVersion++;
      active = null;
      document.getElementById("fax").classList.remove("fax-manual-mode");
      renderOrderAction();
      manualButton.hidden = true;
      section.hidden = true;
      form.hidden = true;
      document.getElementById("faxReviewDateBounds").textContent = "";
      versionPreview.textContent = "";
      document.getElementById("faxReviewAudit").replaceChildren();
      versionSelect.replaceChildren(new Option("選擇歷史版本", ""));
      versionSelect.disabled = true;
      document.getElementById("faxReviewNoAudit").hidden = true;
      document.getElementById("faxReviewSource").textContent =
        "";
      return;
    }
    const id = state.document.id;
    if (!force && active?.id === id && (active.loading || (active.source &&
        (active.source.manual || active.source.attempt === state.result?.attempt || active.dirty || active.revisions.length)))) {
      active.state = state;
      if (!active.loading) {
        updateSaveButtons();
        loadOrderAction(active);
      }
      return;
    }

    const version = ++renderVersion;
    requestVersion++;
    const context = {id, state, loading: true};
    active = context;
    document.getElementById("fax").classList.remove("fax-manual-mode");
    orderCreator.value = "";
    renderOrderAction();
    section.hidden = false;
    form.hidden = true;
    manualButton.hidden = true;
    document.getElementById("faxReviewSource").textContent = "正在讀取已保存版本。";
    try {
      const history = await reviewRequest("review-history", context);
      let source = state.result;
      if (history.latest?.source_type === "MANUAL") {
        source = await reviewRequest("manual-review", context);
      } else if (history.latest && history.latest.source_attempt !== source?.attempt) {
        source = await reviewRequest("review-source", context, {attempt: history.latest.source_attempt});
      }
      if (version !== renderVersion) return;
      Object.assign(context, {source, revisions: history.revisions, revision: history.latest?.revision ?? 0, dirty: false, loading: false});
      versionPreview.textContent = "";
      editorFields.disabled = false;
      form.hidden = !source;
      if (source) {
        drawEditor(source, history.latest?.draft);
        setStatus("正在驗證人工資料。");
        validate();
      } else {
        document.getElementById("faxReviewSource").textContent = "尚無成功辨識。可對照原件改為人工輸入。";
        document.getElementById("faxReviewDateBounds").textContent = "";
        renderAudit();
      }
      updateSaveButtons();
      loadOrderAction(context);
      const linkedRevision = deepLink.get("review");
      if (deepLink.get("fax") === id && context.revisions.some(entry => String(entry.revision) === linkedRevision)) {
        versionSelect.value = linkedRevision;
        versionSelect.dispatchEvent(new Event("change"));
      }
    } catch {
      if (version === renderVersion) {
        active = null;
        document.getElementById("faxReviewSource").textContent = "無法讀取已保存版本。請重新選擇傳真或重新整理。";
      }
    }
  }

  versionSelect.addEventListener("change", async () => {
    const context = active;
    const selected = versionSelect.value;
    versionPreview.textContent = "";
    if (!selected || !context?.source) return;
    try {
      const version = await reviewRequest("review-version", context, {revision: selected});
      if (active !== context || versionSelect.value !== selected) return;
      const data = version.draft;
      versionPreview.textContent = [
        "版本 " + version.revision + " · " + sourceLabel(version),
        "核對者（自行填寫）：" + version.editor_label,
        "修正原因：" + (version.reason || "—"),
        "客戶代碼：" + (data.customer_id || "—") + " · 訂單日期：" + (data.order_date || "—") +
          " · 交貨日期：" + (data.delivery_date || "—"),
        "備註：" + (data.notes || "—"),
        ...data.lines.map((line, index) => [
          "明細 " + (index + 1), line.sku_id || "未選 SKU", line.package_spec || "未填規格",
          (line.quantity || "—") + " " + (line.unit || ""), "需求重量 " + (line.required_weight_kg ?? "—") + " kg",
          "文件實重 " + (line.actual_weight_kg || "—") + " kg",
        ].join(" · ")),
        ...Object.values(data.resolutions ?? {}).filter(Boolean).map(reason => "異常處理：" + reason),
      ].join("\n");
    } catch {
      if (active === context && versionSelect.value === selected) versionPreview.textContent = "無法載入此版本。";
    }
  });

  reloadButton.addEventListener("click", () => {
    if (active && window.confirm("重新載入會清除本分頁尚未保存的輸入。確定載入最新版本？")) render(active.state, true);
  });
  form.addEventListener("input", () => {
    if (!active?.source || active.saving) return;
    active.dirty = true;
    requestVersion++;
    active.orderError = "";
    for (const line of active.lineInputs) line.weight.textContent = "—";
    updateSaveButtons();
    setStatus("正在重新核對，修正尚未保存。");
    window.clearTimeout(timer);
    timer = window.setTimeout(validate, 250);
  });
  form.addEventListener("submit", event => {
    event.preventDefault();
    window.clearTimeout(timer);
    saveReview();
  });

  window.faxReview = {render, hasDraft: id => active?.id === id && (active.dirty || Boolean(active.revisions?.length))};
})();
