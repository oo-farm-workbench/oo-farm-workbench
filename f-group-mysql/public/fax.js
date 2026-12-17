(() => {
  const panel = document.getElementById("fax");
  const form = document.getElementById("faxUploadForm");
  const input = document.getElementById("faxDocument");
  const upload = document.getElementById("faxUpload");
  const start = document.getElementById("faxStart");
  const notice = document.getElementById("faxNotice");
  const result = document.getElementById("faxResult");
  const preview = document.getElementById("faxPreview");
  const download = document.getElementById("faxDownload");
  const library = document.getElementById("faxLibrary");

  const messages = {
    migration_required: "傳真資料表尚未安裝，預覽可使用，文件尚未保存。",
    configuration: "Gemini 或站外儲存尚未設定，請從本機檢查。",
    storage_unavailable: "原始文件暫時無法存取。",
    invalid_upload: "請選擇一份 PDF、JPG 或 PNG 檔案。",
    invalid_file: "無法讀取此文件，請重新掃描或另存。",
    unsupported_file: "僅接受 PDF、JPG 或 PNG 檔案。",
    encrypted_pdf: "請先另存為未加密的 PDF。",
    file_too_large: "檔案超過 8 MiB，請縮小檔案後上傳。",
    invalid_input: "辨識輸入無效，請核對原始文件。",
    local_quota: "已達本機請求上限，請稍後再試。",
    quota_unavailable: "本機額度紀錄暫時無法存取。",
    provider_quota: "Google 額度已用完或請求過於頻繁。",
    billing_required: "Google 回報此請求需要帳單設定，操作已停止。",
    key_or_access: "Google 拒絕存取，請檢查站外金鑰及專案權限。",
    provider_unavailable: "Google 服務暫時無法處理，請稍後手動重試。",
    model_unavailable: "Google 目前無法使用設定的模型。",
    timeout: "辨識逾時，請稍後手動重試。",
    request_failed: "傳真服務暫時無法完成這個操作。",
    invalid_request: "Google 拒絕這份文件或請求格式。",
    transport_error: "無法連上 Gemini，請確認網路連線。",
    invalid_response: "辨識結果未通過格式驗證，請核對文件後重試。",
    incomplete_response: "Google 未完成辨識，請稍後重試。",
    empty_response: "Google 沒有傳回可用結果。",
    integration_database_required: "傳真辨識需使用獨立的整合資料庫。",
    online_disabled: "目前未啟用線上辨識。可上傳文件或查看測試結果。",
    feature_disabled: "此功能預計在後續階段開放。",
    database_unavailable: "傳真資料庫暫時無法使用。",
    local_required: "請從本機的工作台操作。",
    invalid_review: "核對資料格式不正確，請重新載入後再試。",
    order_link_conflict: "這份傳真已連到其他訂單或來源編號不一致，請重新讀取。",
    invalid_attempt: "辨識版本編號無效，請重新讀取。",
    not_found: "找不到這份傳真，請重新讀取。",
  };
  const fields = {
    customer_name: "客戶名稱", order_date: "訂單日期", order_date_label: "原始日期標籤",
    delivery_date: "預計交貨日期", notes: "備註", items: "商品明細",
    product_name: "商品名稱", package_spec: "包裝規格", quantity: "數量",
    unit: "單位", actual_weight_kg: "實重（kg）",
  };
  const issueKinds = {missing: "資料缺漏", unclear: "文件模糊或無法可靠辨識",
    undetermined: "無法判定是缺漏或模糊", ambiguous: "證據有多種解讀", invalid_value: "數量或重量不合法"};
  const lastFaxKey = location.pathname + ":last-fax";
  let state = null;
  let requestedAttempt = null;
  let startingRecognition = false;
  let busy = false;
  let selection = 0;
  let previewUrl = "";
  let pollTimer = 0;

  function endpoint(action, id, attempt) {
    const query = new URLSearchParams({action});
    if (id) query.set("id", id);
    if (attempt) query.set("attempt", String(attempt));
    return "fax-api.php?" + query.toString();
  }

  async function request(action, id, attempt, formData) {
    const method = ["status", "review-documents"].includes(action) ? "GET" : "POST";
    const response = await fetch(endpoint(action, id, attempt), {method, body: formData, cache: "no-store"});
    const data = await response.json().catch(() => null);
    if (!response.ok || !data) throw new Error(messages[data?.error] ?? messages.request_failed);
    return data;
  }

  function setNotice(text, error = false) {
    notice.textContent = text;
    notice.classList.toggle("error", error);
  }

  function updateControls() {
    const processing = state?.run?.status === "processing";
    const available = Boolean(state?.document);
    upload.disabled = busy || !input.files.length;
    start.disabled = busy || processing || !available;
    start.textContent = startingRecognition || processing ? "辨識中"
      : state?.run?.status === "failed" ? "重試辨識"
        : state?.run ? "重新辨識" : "開始 AI 辨識";
    // 還沒辨識時，辨識是這份傳真的下一步；辨識過後降為次要按鈕
    start.classList.toggle("quiet", Boolean(state?.run) || !available || !state?.online_enabled);
    upload.classList.toggle("quiet", upload.disabled);
    panel.setAttribute("aria-busy", String(busy || processing));
    download.hidden = !available;
    if (available) download.href = endpoint("original", state.document.id);
    else download.removeAttribute("href");
  }

  function showPreview(file) {
    preview.replaceChildren();
    if (previewUrl) URL.revokeObjectURL(previewUrl);
    previewUrl = "";
    if (!file || file.size > 8 * 1024 * 1024) return;
    const type = file.type;
    if (!["application/pdf", "image/jpeg", "image/png"].includes(type)) return;
    previewUrl = URL.createObjectURL(file);
    const media = document.createElement(type === "application/pdf" ? "object" : "img");
    if (type === "application/pdf") {
      media.type = type;
      media.data = previewUrl;
      media.setAttribute("aria-label", "傳真 PDF 預覽");
      const link = document.createElement("a");
      link.href = previewUrl;
      link.target = "_blank";
      link.rel = "noopener";
      link.textContent = "以新分頁開啟 PDF";
      media.append(link);
    } else {
      media.alt = "傳真原始圖片預覽";
      media.src = previewUrl;
    }
    preview.append(media);
  }

  function appendCell(row, value) {
    const cell = document.createElement("td");
    cell.textContent = value ?? "待確認";
    row.append(cell);
  }

  const matchStatuses = {
    matched: "已對應", missing_customer: "缺少客戶名稱", unknown_customer: "主檔找不到客戶",
    ambiguous_customer: "有多個客戶候選", missing_product: "缺少商品名稱",
    unknown_product: "主檔找不到商品", missing_package: "缺少包裝規格",
    missing_unit: "缺少訂購單位", package_conflict: "包裝規格與主檔不符",
    unit_conflict: "訂購單位與主檔不符", ambiguous_product: "有多個 SKU 候選",
    source_uncertain: "來源欄位待確認", missing_quantity: "缺少數量",
    invalid_quantity: "數量無法使用", missing_actual_weight: "缺少實際重量",
    invalid_actual_weight: "實際重量無法使用", invalid_conversion: "無法按主檔換算",
    whole_unit_required: "固定箱袋須為整數",
    actual_weight_conflict: "實際重量與固定規格換算不一致",
  };

  function showMasterMatch(match) {
    const section = document.getElementById("faxMasterMatch");
    section.hidden = !match;
    if (!match) return;

    const customer = match.customer;
    const customerNames = customer.candidates.map(row => row.customer_id + " " + row.display_name);
    const customerText = customer.customer ? customerNames[0] : [
      matchStatuses[customer.status], customerNames.length ? "候選 " + customerNames.join("、") : "",
    ].filter(Boolean).join(" · ");
    document.getElementById("faxCustomerMatch").textContent = "客戶：" + customerText;

    const lines = document.getElementById("faxMatchLines");
    lines.replaceChildren();
    for (const line of match.lines) {
      const row = document.createElement("tr");
      const candidates = line.candidates.map(product =>
        [product.sku_id, product.name, product.specification, "交易單位 " + product.source_unit].join(" "));
      const detail = candidates.length ? candidates.join("；") : "—";
      const summary = [matchStatuses[line.status]];
      if (line.duplicate_sku) summary.push("同單 SKU 重複，待核對");
      if (line.weight_status !== "verified" && line.weight_status !== "unmatched_product") {
        summary.push(matchStatuses[line.weight_status]);
      }
      for (const value of [line.line_number, detail, line.required_weight_kg ?? "—",
        line.actual_weight_kg ?? "—", summary.join(" · ")]) {
        appendCell(row, value);
      }
      lines.append(row);
    }
  }

  function showResult(data) {
    result.hidden = !data;
    if (!data) return;
    const value = data.extracted;
    showMasterMatch(data.master_data);
    const facts = document.getElementById("faxFields");
    facts.replaceChildren();
    for (const field of ["customer_name", "order_date", "order_date_label", "delivery_date", "notes"]) {
      const label = document.createElement("dt");
      const entry = document.createElement("dd");
      label.textContent = fields[field];
      entry.textContent = value[field] ?? (field === "notes" ? "—" : "待確認");
      facts.append(label, entry);
    }
    const list = document.getElementById("faxLines");
    list.replaceChildren();
    for (const item of value.items) {
      const row = document.createElement("tr");
      for (const field of ["product_name", "package_spec", "quantity", "unit", "actual_weight_kg"]) {
        const optional = ["package_spec", "actual_weight_kg"].includes(field);
        appendCell(row, item[field] ?? (optional ? "—" : null));
      }
      appendCell(row, [item.page ? "第 " + item.page + " 頁" : "", item.raw_text].filter(Boolean).join(" · ") || "—");
      list.append(row);
    }

    const evidenceList = document.getElementById("faxEvidence");
    evidenceList.replaceChildren();
    for (const evidence of value.evidence) {
      const text = document.createElement("li");
      text.textContent = [fields[evidence.field] ?? evidence.field,
        evidence.page ? "第 " + evidence.page + " 頁" : "", evidence.raw_text].filter(Boolean).join(" · ");
      evidenceList.append(text);
    }
    document.getElementById("faxEvidenceSection").hidden = !evidenceList.childElementCount;

    const issues = document.getElementById("faxIssues");
    issues.replaceChildren();
    for (const issue of data.display_issues) {
      const text = document.createElement("li");
      const context = [
        issue.line_number ? "明細 " + issue.line_number : "",
        issue.pages.length ? "第 " + issue.pages.join("、") + " 頁" : "",
        fields[issue.field] ?? issue.field,
      ].filter(Boolean).join(" · ");
      text.textContent = (issueKinds[issue.kind] ?? "待確認") + " · " + context + "　" + issue.reason;
      issues.append(text);
    }
    document.getElementById("faxNoIssues").hidden = Boolean(issues.childElementCount);
  }

  const provenanceLabels = {
    offline_synthetic: "合成辨識結果",
    offline_replay: "歷史測試重播",
    offline_test: "隔離測試替身",
    gemini: "Gemini",
  };

  function resultProvenance(value) {
    return value ? (provenanceLabels[value.provider] ?? "辨識結果") + " · 第 " + value.attempt + " 次" : "";
  }

  function showRecognitionHistory(next, operation) {
    const history = document.getElementById("faxRunHistory");
    const items = next.run_history ?? [];
    history.replaceChildren();
    for (const entry of items) {
      const row = document.createElement("li");
      const current = entry.attempt === requestedAttempt;
      const label = {completed: "成功", failed: "失敗", processing: "辨識中"}[entry.status];
      const error = entry.error ? " · AI 服務異常：" + (messages[entry.error] ?? messages.request_failed) : "";
      row.textContent = (current ? "本次" : "歷史") + "第 " + entry.attempt + " 次 · " + label + error;
      if (entry.provider) row.append(" · " + (provenanceLabels[entry.provider] ?? "辨識結果"));
      if (entry.status === "completed") {
        const button = document.createElement("button");
        button.type = "button";
        button.className = "btn quiet";
        button.textContent = "查看結果";
        button.addEventListener("click", async () => {
          const version = selection;
          try {
            const response = await fetch(endpoint("result", next.document.id, entry.attempt), {cache: "no-store"});
            if (!response.ok) throw new Error(messages.request_failed);
            const data = await response.json();
            if (version !== selection) return;
            showResult(data.result);
            result.open = true;
            document.getElementById("faxResultProvenance").textContent = resultProvenance(data.result);
          } catch {
            if (version === selection) setNotice(messages.request_failed, true);
          }
        });
        row.append(" ", button);
      }
      history.append(row);
    }
    document.getElementById("faxHistory").hidden = !items.length;
    const provenance = document.getElementById("faxResultProvenance");
    provenance.textContent = resultProvenance(next.result);
    const operationText = document.getElementById("faxOperation");
    if (operation === "upload") {
      operationText.textContent = next.upload_duplicate ? "這份傳真之前上傳過，已載入原本的紀錄。" : "";
    } else if (operation === "restore") {
      operationText.textContent = "";
    }
  }

  function applyState(next, operation) {
    state = next;
    library.value = next.document.id;
    if (operation === "upload") loadLibrary();
    showRecognitionHistory(next, operation);
    window.faxReview.render(next);
    try {
      sessionStorage.setItem(lastFaxKey, state.document.id);
    } catch {}
    showResult(state.result);
    if (!state.run) {
      setNotice(state.online_enabled
        ? "原件已保存。按「開始 AI 辨識」才會送交 Gemini。"
        : "原件已保存。目前是離線模式，可改為人工輸入。");
    } else if (state.run.status === "completed") {
      // 載入舊結果時不再多一行提示，狀態看標題旁的標籤
      setNotice(next.run.attempt === requestedAttempt ? "辨識完成，請對照原稿核對右側表單。" : "");
    } else if (state.run.status === "failed") {
      const previous = state.result ? " 目前顯示上一次成功的結果。" : "";
      const scope = next.run.attempt === requestedAttempt ? "本次" : "歷史";
      setNotice(scope + "辨識失敗 · AI 服務異常：" + (messages[state.run.error] ?? messages.request_failed) + previous, true);
    } else {
      setNotice("辨識中，請稍候。");
      const version = selection;
      pollTimer = window.setTimeout(async () => {
        try {
          const current = await request("status", next.document.id);
          if (version === selection) applyState(current);
        } catch (error) {
          if (version !== selection) return;
          setNotice(error.message, true);
        }
      }, 3000);
    }
    updateControls();
  }

  async function run(action, attempt, formData, pending) {
    const version = selection;
    const id = state?.document?.id;
    busy = true;
    updateControls();
    setNotice(pending);
    try {
      const next = await request(action, id, attempt, formData);
      if (version === selection) applyState(next, action);
    } catch (error) {
      if (version === selection) setNotice(error.message === "Failed to fetch" ? messages.request_failed : error.message, true);
    } finally {
      if (version === selection) {
        busy = false;
        startingRecognition = false;
        updateControls();
      }
    }
  }

  async function loadLibrary() {
    try {
      const data = await request("review-documents");
      const counts = new Map();
      for (const {name} of data.documents) counts.set(name, (counts.get(name) ?? 0) + 1);
      library.replaceChildren(new Option("選擇已保存的傳真", ""),
        ...data.documents.map(({name, id}) =>
          new Option(counts.get(name) > 1 ? name + " · " + id.slice(0, 6) : name, id)));
      library.value = state?.document.id ?? "";
    } catch {
      if (!state) setNotice("無法載入已保存傳真清單。", true);
    }
  }

  async function restoreLastFax(explicitId) {
    let id = explicitId;
    try {
      id ??= sessionStorage.getItem(lastFaxKey);
    } catch {}
    if (!id || !/^[a-f0-9]{24}$/.test(id)) return;

    const version = selection;
    busy = true;
    updateControls();
    try {
      const saved = await request("status", id);
      if (version !== selection) return;
      applyState(saved, "restore");
      const original = await fetch(endpoint("original", id), {cache: "no-store"});
      if (!original.ok) throw new Error(messages.storage_unavailable);
      const file = await original.blob();
      if (version === selection) showPreview(file);
    } catch (error) {
      if (version === selection) setNotice(error.message, true);
    } finally {
      if (version === selection) {
        busy = false;
        updateControls();
      }
    }
  }

  function clearSelection(file = null) {
    selection++;
    window.clearTimeout(pollTimer);
    state = null;
    requestedAttempt = null;
    startingRecognition = false;
    busy = false;
    document.getElementById("faxOperation").textContent = "";
    document.getElementById("faxHistory").hidden = true;
    showResult(null);
    window.faxReview.render(null);
    showPreview(file);
    setNotice(file ? "請確認原始文件後上傳。" : "");
    updateControls();
  }

  input.addEventListener("change", () => {
    library.value = "";
    clearSelection(input.files[0]);
  });
  library.addEventListener("change", () => {
    const id = library.value;
    input.value = "";
    clearSelection();
    if (id) restoreLastFax(id);
  });

  form.addEventListener("submit", event => {
    event.preventDefault();
    if (busy || !input.files.length) return;
    if (input.files[0].size > 8 * 1024 * 1024) {
      setNotice(messages.file_too_large, true);
      return;
    }
    run("upload", null, new FormData(form), "上傳中。");
  });
  start.addEventListener("click", () => {
    if (busy || !state?.document || state.run?.status === "processing") return;
    const previous = state.run?.attempt ?? null;
    if (previous && window.faxReview.hasDraft(state.document.id)
        && !window.confirm("重新辨識將另存 AI 紀錄，已保存的人工核對版本會保留。確定繼續？")) return;
    requestedAttempt = (previous ?? 0) + 1;
    startingRecognition = true;
    run(previous ? "retry" : "recognize", previous, undefined, "辨識中，請稍候。");
  });
  updateControls();
  loadLibrary();
  const explicit = new URLSearchParams(location.search).get("fax");
  if (explicit || location.hash === "#fax") panel.open = true;
  restoreLastFax(explicit ?? undefined);
})();
