(() => {
  const workspace = get("accountingLedger");
  const tabs = [...workspace.querySelectorAll(':scope > .acc-tabs [role="tab"]')];
  const kinds = {accOverview:"",accReceivable:"receivable",accPayable:"payable"};
  const destinations={accOverview:["accOverviewRows","accPrev","accNext","accPageText"]};
  const basisNames = {kg:"公斤",box:"箱",bag:"袋"};
  const tabTitles = {receivable:"銷售",payable:"採購"};
  const taipei = new Intl.DateTimeFormat("zh-TW",{timeZone:"Asia/Taipei",dateStyle:"medium",timeStyle:"short"});
  const integer = new Intl.NumberFormat("zh-TW",{maximumFractionDigits:0});
  let currentTab = "accOverview";
  let values = null;
  let page = 1;
  let activeEdit = null;
  let listRequest;
  let detailRequest;

  function node(tag,text) {
    const element = document.createElement(tag);
    if (text !== undefined) element.textContent = text;
    return element;
  }

  function money(value, unitPrice=false) {
    const match = String(value ?? "").match(/^(-?)(\d+)(?:\.(\d{1,4}))?$/);
    if (!match) return "—";
    const fraction = (match[3] ?? "").padEnd(2,"0");
    return (match[1] ? "−" : "") + "NT$ " + integer.format(BigInt(match[2])) + "." + (unitPrice ? fraction : fraction.slice(0,2));
  }

  function button(label,callback) {
    const control = node("button",label);
    control.type = "button";
    control.className = "btn quiet";
    control.addEventListener("click",callback);
    return control;
  }

  function table(headers, rows, empty) {
    const wrap = node("div");
    wrap.className = "table-wrap";
    const tbl = node("table");
    tbl.className = "acc-table";
    const header = tbl.createTHead().insertRow();
    for (const title of headers) {
      const th = node("th",title);
      th.scope = "col";
      header.append(th);
    }
    const body = tbl.createTBody();
    for (const cells of rows) {
      const row = body.insertRow();
      for (const value of cells) row.insertCell().append(value);
    }
    if (!rows.length) {
      const cell = body.insertRow().insertCell();
      cell.colSpan = headers.length;
      cell.textContent = empty;
    }
    wrap.append(tbl);
    return wrap;
  }

  async function query(params,signal) {
    const response = await fetch("accounting-api.php?" + new URLSearchParams(params),{signal,cache:"no-store"});
    const data = await response.json();
    if (!response.ok) throw new Error(data.error ?? "無法取得帳務資料。");
    return data;
  }

  function month(data) {
    get("accMonthTitle").textContent = data.chart_month + " 銷售與採購";
    get("accSales").textContent = money(data.totals.sales);
    get("accPurchases").textContent = money(data.totals.purchases);
    // Use integer cents for axis values. Floating point is used only for final CSS percentages.
    const currency = new Intl.NumberFormat("zh-TW",{notation:"compact",maximumFractionDigits:1});
    const maximum = data.days.reduce((max, day) => {
      const dailyMax = [cents(day.sales),cents(day.purchases)].reduce((a,b)=>b>a?b:a,0n);
      return dailyMax>max?dailyMax:max;
    },0n);
    const target = (maximum+399n)/400n || 1n;
    const power = 10n ** BigInt(String(target).length-1);
    const step = [1n,2n,5n,10n].map(x=>x*power).find(x=>x>=target);
    const scale = 400n * step;
    const axis = [4n,3n,2n,1n,0n].map(n=>{
      const value=n*step;
      const tick=node("span","NT$ "+(value>=1000000n?currency.format(value):integer.format(value)));
      tick.title="NT$ "+integer.format(value);
      return tick;
    });
    get("accChartAxis").replaceChildren(...axis);
    const detail=get("accChartDetail");
    detail.textContent=maximum>0n?"選擇日期以查看銷售及採購金額。":"本月沒有銷售或採購金額。";
    const chart = data.days.map(day => {
      const label=day.day+" · 銷售 "+money(day.sales)+" · 採購 "+money(day.purchases);
      const current = node("button");
      current.type="button";
      current.className = "acc-day";
      current.title=label;
      current.setAttribute("aria-label",label);
      for(const event of ["mouseenter","focus","click"]) current.addEventListener(event,()=>{detail.textContent=label;});
      const bars = node("span");
      bars.className = "acc-bars";
      bars.setAttribute("aria-hidden","true");
      for (const value of [day.sales,day.purchases]) {
        const bar = node("span");
        bar.style.height = (Number((cents(value)??0n)*10000n/scale)/100) + "%";
        bars.append(bar);
      }
      current.append(bars,node("span",String(Number(day.day.slice(-2)))));
      return current;
    });
    get("accChart").replaceChildren(...chart);
    get("accChartRows").replaceChildren(...data.days.map(day => {
      const row = node("tr");
      for (const text of [day.day,money(day.sales),money(day.purchases)]) row.append(node("td",text));
      return row;
    }));
  }

  function ledger(data) {
    const [root,prev,next,pageText] = destinations[currentTab];
    const header=["日期","類型","客戶／供應商","原始單號","金額","明細"];
    const rows = data.documents.map(row => {
      const party = row.party_name ?? "—";
      const source = node("span",row.shipment_order_id ?? row.receipt_id);
      source.className = "acc-source";
      const amount = node("span",money(row.total_amount));
      amount.className = "acc-amount";
      const detail = button("查看",() => showDetail(row.document_id));
      return [row.transaction_date,tabTitles[row.kind],party,source,amount,detail];
    });
    get(root).replaceChildren(table(header,rows,"這個區間沒有帳務交易。"));
    get(prev).disabled = data.page <= 1;
    get(next).disabled = data.page * data.per_page >= data.total;
    const demoSales = data.demo_sales ?? [];
    get("accDemoSales").hidden = demoSales.length === 0;
    get("accDemoSalesRows").replaceChildren(pagedTable(
      ["參考日期","原始訂單","客戶","品項","試算金額"],demoSales,"",row=>[
        row.date,row.order_id,row.party_name ?? "—",row.items.join("、"),
        row.unpriced ? "待確認價格" : money(signedDecimal(BigInt(row.amount_cents))),
      ]
    ));
    get(pageText).textContent = data.total ? "第 " + data.page + " 頁 · 共 " + data.total + " 筆" : "共 0 筆";
  }

  async function refresh() {
    if (!values) return;
    if (currentTab !== "accOverview") { await cashView(); return; }
    listRequest?.abort();
    listRequest = new AbortController();
    const active = listRequest;
    const panel = currentTab;
    const exportButton=get("accExportTransactions");
    exportButton.disabled=true;
    get("accOverviewStatus").textContent="載入交易…";
    const params={action:"overview",demo_sales:"1",page,kind:get("accTransactionKind").value,source:get("accSource").value.trim()};
    if (get("accChartMonth").value) params.chart_month=get("accChartMonth").value;
    if (get("accFrom").value) params.from=get("accFrom").value;
    if (get("accTo").value) params.to=get("accTo").value;
    try {
      const data = await query(params,active.signal);
      if (listRequest !== active || panel !== currentTab) return;
      page = data.page;
      if (!get("accFrom").value) get("accFrom").value = data.from;
      if (!get("accTo").value) get("accTo").value = data.to;
      if (!get("accMonthlyMonth").value) get("accMonthlyMonth").value = data.month;
      if (!get("accChartMonth").value) get("accChartMonth").value=data.chart_month;
      const [ar,ap]=await Promise.all(["receivable","payable"].map(kind=>query({action:"cash-summary",kind},active.signal)));
      if(listRequest!==active || panel!==currentTab)return;
      for(const [id,value] of [["accOpenAR",ar.summary.current_balance],["accOpenAP",ap.summary.current_balance],["accCashAR",ar.summary.payments],["accCashAP",ap.summary.payments]])get(id).textContent=money(value);
      const net=summary=>money(signedDecimal(cents(summary.payments)-cents(summary.reversals)));
      get("accCashNote").textContent="未結清為全期餘額。本月實收、實付為正向合計。收款沖回 "+money(ar.summary.reversals)+
        "、淨收款 "+net(ar.summary)+"；付款沖回 "+money(ap.summary.reversals)+"、淨付款 "+net(ap.summary)+"。";
      month(data);
      ledger(data);
      exportButton.onclick=()=>downloadCsv("transactions",{...params,from:data.from,to:data.to},"accOverviewStatus");
      exportButton.disabled=false;
      get("accOverviewStatus").textContent="";
    } catch (error) {
      if (error.name === "AbortError" || panel !== currentTab) return;
      get("accOverviewStatus").textContent=error.message;
    }
  }

  function signedDecimal(value) {
    const absolute=value<0n?-value:value;
    return (value<0n?"-":"")+absolute/100n+"."+String(absolute%100n).padStart(2,"0");
  }

  async function downloadCsv(report,filters,statusId) {
    const status=get(statusId);
    status.textContent="正在產生 CSV…";
    try {
      const response=await fetch("accounting-api.php?"+new URLSearchParams({...filters,action:"csv",report}),{cache:"no-store"});
      if(!response.ok) throw new Error((await response.json()).error??"無法匯出報表。");
      const file=await response.blob();
      const url=URL.createObjectURL(file);
      const item=node("a");
      item.href=url;
      item.download=response.headers.get("Content-Disposition")?.match(/filename="([^"]+)"/)?.[1]??"accounting.csv";
      item.click();
      setTimeout(()=>URL.revokeObjectURL(url),1000);
      status.textContent="CSV 已下載。";
    } catch(error) {
      status.textContent=error.message;
    }
  }

  function pagedTable(headers,rows,empty,renderRow) {
    const wrap=node("div");
    const controls=node("div");controls.className="acc-pages";
    const content=node("div"),status=node("span");
    status.setAttribute("role","status");
    const size=20,total=Math.max(1,Math.ceil(rows.length/size));
    let page=0;
    const prev=button("上一頁",()=>render(page-1)),next=button("下一頁",()=>render(page+1));
    function render(index) {
      page=index;
      content.replaceChildren(table(headers,rows.slice(page*size,(page+1)*size).map(renderRow),empty));
      status.textContent="第 "+(page+1)+"／"+total+" 頁 · 共 "+rows.length+" 筆";
      prev.disabled=page===0; next.disabled=page===total-1;
    }
    controls.append(prev,status,next);wrap.append(content);
    if(total>1)wrap.append(controls);
    render(0);
    return wrap;
  }

  get("accExportPrices").onclick=()=>downloadCsv("prices",{search:get("accSearch").value,category:get("accCategory").value},"accPriceExportStatus");
  get("accExportAllPrices").onclick=()=>downloadCsv("prices",{},"accPriceExportStatus");

  function link(title,href) {
    const item = node("a",title);
    item.href = href;
    item.target = "_blank";
    item.rel = "noopener";
    return item;
  }

  async function showDetail(id) {
    const dialog = get("accDetailDialog");
    const body = get("accDetailBody");
    detailRequest?.abort();
    detailRequest = new AbortController();
    dialog.showModal();
    body.replaceChildren(node("p","載入交易明細…"));
    try {
      const data = await query({action:"detail",id},detailRequest.signal);
      const source = data.shipment_order_id ?? data.receipt_id;
      const photo = data.shipment_order_id ? "shipment_photo" : "receipt_photo";
      const sources = node("p");
      sources.append(link(data.shipment_order_id ? "查看出貨佐證" : "查看進貨佐證",
        "api.php?" + new URLSearchParams({[photo]:source})));
      if (data.fax_id) sources.append(" · ",link("查看傳真原件及來源","?" + new URLSearchParams({fax:data.fax_id}) + "#fax"));
      body.replaceChildren(
        node("p",[data.transaction_date,tabTitles[data.kind],data.party_name ?? "—",data.is_simulated ? "模擬" : ""].filter(Boolean).join(" · ")),
        node("p","原始單號 " + source),
        node("p","批次 " + (data.lot_reference ?? "—") + " · 登記人 " + data.operator_label),
        sources,
        table(["商品","規格","計價量","單價","小計"],data.lines.map(line => [
          line.sku_id + " " + (line.name ?? ""),line.specification,
          line.billed_quantity + " " + basisNames[line.basis],money(line.unit_price,true),money(line.amount)
        ]),"沒有交易明細。"),node("p","總金額 " + money(data.total_amount)));
    } catch (error) {
      if (error.name !== "AbortError") body.replaceChildren(node("p",error.message));
    }
  }

  function editPrice(sku) {
    const product = products.get(sku);
    const current = values.prices[sku];
    const options = [product.mode === "fixed" ? ({"箱":"box","袋":"bag"}[product.source_unit] ?? "kg") : "kg"];
    activeEdit = {sku,version:current?.price_id ?? "0"};
    get("accPriceTitle").textContent = "編輯售價 · " + sku + " " + product.name;
    get("accBasis").replaceChildren(...options.map(option => new Option("每" + basisNames[option],option)));
    get("accBasis").value = options[0];
    get("accPrice").value = current?.unit_price ?? "";
    get("accPriceStatus").textContent = "";
    get("accPriceDialog").showModal();
  }

  function prices() {
    if (!values) return;
    const search = get("accSearch").value.trim().toLowerCase();
    const category = get("accCategory").value;
    const rows = master.products.filter(p => (!category || p.category === category)
      && (!search || (p.sku_id + " " + p.name).toLowerCase().includes(search)));
    get("accPriceCount").textContent = rows.length + " 項";
    get("accPriceRows").replaceChildren(...rows.map(product => {
      const quote = values.prices[product.sku_id];
      const effective = quote ? taipei.format(new Date(quote.effective_from.replace(" ","T").slice(0,23) + "Z")) : "—";
      const row = node("tr");
      for (const v of [product.sku_id,product.name,product.spec,quote ? "每" + basisNames[quote.basis] : "—",
        money(quote?.unit_price,true),effective,quote ? "第 " + quote.revision + " 版" : "—",
        button("編輯",() => editPrice(product.sku_id))]) row.insertCell().append(v);
      return row;
    }));
  }

  const cashStatus={unpaid:"未付款",partial:"部分付款",settled:"已結清"};
  const methods={cash:"現金",transfer:"銀行轉帳",other:"其他"};
  let cashSequence=0;
  let lastPayload="", paymentKey="";
  function cashInput(label,control,parent) {
    const field=node("label",label);
    field.append(control);
    parent.append(field);
    return control;
  }
  function formInput(parent,label,type="text") {
    const input=node("input"); input.type=type;
    return cashInput(label,input,parent);
  }
  async function cashPost(action,payload) {
    const response=await fetch("accounting-api.php?action="+action,{
      method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify(payload)
    });
    const data=await response.json();
    if (!response.ok) throw new Error(data.error||"登錄失敗");
    return data;
  }
  function cashHistory(events,enableReverse) {
    const renderEvent=e=>{
      const action=node("span");
      if(enableReverse && !e.reversal_id && e.event_type==="payment") action.append(button("整筆沖回",()=>{
        const dialog=get("accReverseDialog");
        const form=dialog.querySelector("form");
        form.reset(); form.dataset.payment=e.payment_id;
        get("accReverseTitle").textContent="沖回 P-"+e.payment_id+" 全額 "+money(e.payment_total);
        get("accReverseStatus").textContent=""; dialog.showModal();
      }));
      const reference=button(e.shipment_order_id??e.receipt_id,()=>showDetail(e.document_id));
      return [e.effective_date,"P-"+e.payment_id,e.event_type==="payment"?"收付款":"沖回 R-"+e.reversal_id,
        reference,money(e.applied),methods[e.method],e.operator_label,
        e.recorded_utc+" UTC",[e.note,e.entry_reason,e.reversal_reason,e.approver_label].filter(Boolean).join(" · "),action];
    };
    return pagedTable(["日期","付款單號","異動","交易來源","本筆分配","方式","登錄人","登錄時間","備註／原因／模擬核准人","操作"],events,"尚無收付款紀錄。",renderEvent);
  }
  get("accReverseDialog").querySelector("form").addEventListener("submit",async event=>{
    event.preventDefault();
    const form=event.currentTarget,submit=event.submitter;
    submit.disabled=true;
    try {
      await cashPost("reverse",{payment_id:form.dataset.payment,operator:form.elements.operator.value,
        approver:form.elements.approver.value,reason:form.elements.reason.value});
      get("accReverseDialog").close(); await cashView();
    } catch(e){get("accReverseStatus").textContent=e.message;}
    finally {submit.disabled=false;}
  });
  get("accReverseClose").onclick=()=>get("accReverseDialog").close();
  function cents(text) {
    if(!/^\d+(\.\d{1,2})?$/.test(text)) return null;
    const [i,f=""]=text.split(".");
    return BigInt(i)*100n+BigInt(f.padEnd(2,"0"));
  }
  function payForm(data,kind,party) {
    const form=node("form"), controls=node("div"); controls.className="acc-controls";
    form.append(node("h4",kind==="receivable"?"收款登記":"付款登記"),controls);
    const amount=formInput(controls,"本次總金額"); amount.required=true;amount.inputMode="decimal";
    const date=formInput(controls,"收付款日期","date");date.value=data.today;date.max=data.today;date.required=true;
    const method=cashInput("方式",node("select"),controls);
    for(const [key,name] of Object.entries(methods))method.add(new Option(name,key));
    const operator=formInput(controls,"登錄人（自填）");operator.required=true;
    const note=formInput(controls,"備註"),reason=formInput(controls,"補登原因（過往日期必填）");
    const open=data.documents.filter(d=>d.status!=="settled");
    const allocations=open.map(doc=>{
      const input=node("input");input.inputMode="decimal";input.setAttribute("aria-label","分配至 "+doc.source);
      return {doc,input};
    });
    const distribute=()=>{
      let left=cents(amount.value)??0n;
      for(const {doc,input} of allocations){
        const limit=cents(doc.outstanding);
        const part=left<limit?left:limit;
        input.value=part?(part/100n)+"."+String(part%100n).padStart(2,"0"):"";
        left-=part;
      }
    };
    amount.addEventListener("change",distribute);
    form.append(button("依日期由舊至新分配",distribute),
      table(["原始單號","日期","未結清","本次分配（可調整）"],allocations.map(({doc,input})=>
        [doc.source,doc.transaction_date,money(doc.outstanding),input]),"無待結清帳款。"));
    const save=node("button","確認登錄"),msg=node("p");save.className="btn";save.disabled=!open.length;
    msg.setAttribute("role","status");form.append(save,msg);
    form.onsubmit=async event=>{
      event.preventDefault();save.disabled=true;
      const payload={kind,party,date:date.value,amount:amount.value,method:method.value,operator:operator.value,
        note:note.value,reason:reason.value,allocations:allocations.filter(a=>a.input.value && cents(a.input.value)!==0n)
          .map(a=>({document_id:a.doc.document_id,amount:a.input.value}))};
      const signature=JSON.stringify(payload);
      if (lastPayload!==signature){lastPayload=signature;paymentKey=crypto.randomUUID();}
      try{
        const result=await cashPost("pay",{...payload,key:paymentKey});
        lastPayload=""; await cashView();
        get(kind==="receivable"?"accReceivableMessage":"accPayableMessage").textContent="已登錄 P-"+result.payment_id;
      }catch(e){msg.textContent=e.message;}
      finally{save.disabled=false;}
    };
    return form;
  }
  async function cashView(){
    const seq=++cashSequence;
    const monthly=currentTab==="accMonthly";
    const kind=monthly?get("accMonthlyKind").value:kinds[currentTab];
    if(!kind)return;
    const prefix=monthly?"accMonthly":currentTab;
    const selector=get(prefix+"Party"),root=get(prefix+"Rows");
    const party=selector.value, monthValue=get("accMonthlyMonth").value;
    const params={action:monthly?"statement":"balances",kind,party};
    const exports=monthly?[get("accExportStatement")]:[get(prefix+"Export"),get(prefix+"ExportPayments")];
    exports.forEach(control=>control.disabled=true);
    const message=get(prefix+"Message");
    message.textContent="載入中…";
    if(monthly){
      get("accPrintStatement").hidden=true;
      if(monthValue)params.month=monthValue;
    }else{
      for(const [key,suffix] of [["from","From"],["to","To"],["status","Status"],["search","Search"]])
        params[key]=get(prefix+suffix).value.trim();
    }
    try{
      const data=await query(params);
      if(seq!==cashSequence || (monthly?"accMonthly":prefix)!==currentTab)return;
      selector.replaceChildren(new Option(monthly?"請選擇對象":"全部對象",""),...data.parties.map(p=>new Option(p.party_name+" · "+p.party_id,p.party_id)));
      selector.value=party;
      message.textContent="";
      if(monthly){
        if(!monthValue)get("accMonthlyMonth").value=data.month;
        if(!party){root.replaceChildren(node("p","請選擇對帳對象。"));return;}
        const filters={kind,party,month:data.month};
        exports[0].onclick=()=>downloadCsv("statement",filters,prefix+"Message");
        exports[0].disabled=false;
        const printLink=get("accPrintStatement");
        printLink.href="accounting-api.php?"+new URLSearchParams({...filters,action:"print"});
        printLink.hidden=false;
        const cards=node("div");cards.className="acc-cards";
        for(const [k,title] of Object.entries({opening:"期初未結清",charges:"本月新增帳款",payments:"本月收付款",reversals:"本月沖回",closing:data.provisional?"本月暫計餘額":"期末未結清",current_balance:"目前未結清"})){
          const card=node("div");card.append(node("span",title),node("strong",money(data.summary[k])));cards.append(card);
        }
        root.replaceChildren(node("p","產生時間／目前餘額查詢時間 "+data.generated_at+"（台北）"+(data.provisional?"。本月尚未結束或尚未開始，金額為截至查詢時間的暫計結果。":"。期末餘額以當月底為截點。")),cards,pagedTable(["交易日期","來源單號及品項明細","交易金額"],data.documents,"本月沒有新增帳款。",
          d=>[d.transaction_date,button(d.source,()=>showDetail(d.document_id)),money(d.total_amount)]),cashHistory(data.events,false));
        return;
      }
      exports[0].onclick=()=>downloadCsv("balances",params,prefix+"Message");
      exports[1].onclick=()=>downloadCsv("payments",params,prefix+"Message");
      exports.forEach(control=>control.disabled=false);
      const docs=data.documents;
      root.replaceChildren(pagedTable(["對象","日期","來源單號及品項明細","帳款金額","已收／付","未收／付","狀態","登錄及歷史"],
        docs,"沒有符合條件的帳款。",d=>[d.party_name,d.transaction_date,button(d.source,()=>showDetail(d.document_id)),money(d.total_amount),money(d.paid),
          money(d.outstanding),cashStatus[d.status],button("選取對象",()=>{selector.value=d.party_id;cashView();})]));
      if(party)root.append(payForm(data,kind,party));
      root.append(node("h4","收付款及沖回紀錄"),cashHistory(data.events,Boolean(party)));
    }catch(e){if(seq===cashSequence){message.textContent=e.message;root.replaceChildren();}}
  }
  for(const prefix of ["accReceivable","accPayable","accMonthly"]){
    get(prefix+"Party").onchange=cashView;
    if(prefix!=="accMonthly"){
      get(prefix+"Search").oninput=cashView;
      for(const suffix of ["Status","From","To"])get(prefix+suffix).onchange=cashView;
    }
  }
  get("accMonthlyKind").onchange=()=>{get("accMonthlyParty").value="";cashView();};
  get("accMonthlyMonth").onchange=cashView;

  function openTab(tab) {
    currentTab = tab.getAttribute("aria-controls");
    for (const candidate of tabs) {
      const active = candidate === tab;
      candidate.setAttribute("aria-selected",String(active));
      candidate.tabIndex = active ? 0 : -1;
      get(candidate.getAttribute("aria-controls")).hidden = !active;
    }
    listRequest?.abort();
    page = 1;
    if (currentTab === "accPrices") prices();
    else refresh();
  }

  tabs.forEach((tab,index) => {
    tab.addEventListener("click",() => openTab(tab));
    tab.addEventListener("keydown",event => {
      const next = {ArrowLeft:(index+tabs.length-1)%tabs.length,ArrowRight:(index+1)%tabs.length,
        Home:0,End:tabs.length-1}[event.key];
      if (next === undefined) return;
      event.preventDefault();
      tabs[next].focus();
      openTab(tabs[next]);
    });
  });
  get("accChartMonth").addEventListener("change",refresh);
  get("accFilter").addEventListener("submit",event => {event.preventDefault();page=1;refresh();});
  for (const [,prev,next] of Object.values(destinations)) {
    get(prev).addEventListener("click",() => {page--;refresh();});
    get(next).addEventListener("click",() => {page++;refresh();});
  }
  get("accSearch").addEventListener("input",prices);
  get("accCategory").addEventListener("change",prices);
  get("accClosePrice").addEventListener("click",() => get("accPriceDialog").close());
  get("accCloseDetail").addEventListener("click",() => get("accDetailDialog").close());
  get("accDetailDialog").addEventListener("close",() => detailRequest?.abort());
  get("accountingPriceForm").addEventListener("submit",async event => {
    event.preventDefault();
    if (!activeEdit) return;
    const submit = event.submitter;
    if (submit) submit.disabled = true;
    try {
      await request({action:"accounting-price",sku:activeEdit.sku,basis:get("accBasis").value,
        unit_price:get("accPrice").value.trim(),operator:get("accPriceOperator").value,
        expected_price_id:activeEdit.version});
      activeEdit.version = values.prices[activeEdit.sku]?.price_id ?? "0";
      get("accPriceStatus").textContent = "已保存售價版本。";
    } catch (error) {
      get("accPriceStatus").textContent = error.message;
    } finally {
      if (submit) submit.disabled = false;
    }
  });

  document.addEventListener("accounting:state",event => {
    values = event.detail;
    if (!values) return;
    const category = get("accCategory");
    const selected = category.value;
    category.replaceChildren(new Option("全部類別",""), ...[...new Set(master.products.map(p => p.category))]
      .map(name => new Option(name,name)));
    category.value = selected;
    if (currentTab === "accPrices") prices();
    else refresh();
  });
})();
