(() => {
  const byId=id=>document.getElementById(id);
  const root=byId("dailyBrief");
  if(!root)return;
  const status=byId("briefStatus"), details=byId("briefDetails"), rows=byId("briefRows");
  const generate=byId("briefGenerate"), reload=byId("briefReload");
  const filters=[["briefOwner","owner"],["briefRole","role"],["briefRank","rank"]];
  const labels={pending:"待覆核",reserved:"待揀貨／出貨",failed:"失敗",retry:"等待重試",
    manual:"需人工處理",short:"庫存不足",ready:"待建單",draft:"核對中",completed_review_needed:"待核對",
    processing:"辨識中",unread:"待辨識"};
  const title={review:"訂單覆核",check:"人工核對",create:"傳真建單",pick:"揀貨與出貨",stock:"庫存不足",
    shortage:"交貨缺料",recognition:"辨識失敗",audio:"語音轉寫",file:"附件接收",binding:"客戶綁定",broadcast:"群發異常"};
  const ranks=["優先處理","今日處理","待確認","一般待辦"];
  let data=null,busy=false,queued=false,category=null,limit=12;
  function el(tag,text,cls){
    const node=document.createElement(tag);
    if(text!==undefined)node.textContent=text;
    if(cls)node.className=cls;
    return node;
  }
  function link(text,action){
    const button=el("button",text,"brief-link");
    button.type="button";button.onclick=action;return button;
  }
  const field=(t,key)=>t[key]||"待指派";
  const historyBox=byId("briefHistory");
  historyBox.checked=false;
  function counters(plan){
    const counts=plan?.currentStatistics;
    const values={sumPending:counts?.pending,sumReserved:counts?.reserved,sumToShip:counts?.due,sumShort:counts?.stock};
    byId("summary").dataset.briefScope="active";
    for(const [id,n] of Object.entries(values))byId(id).textContent=plan?n:"–";
    byId("sumToShipNote").textContent=plan?"筆交貨日已到（共 "+counts.reserved+" 筆已預留）":"筆交貨日已到";
    byId("sumShortNote").textContent="項可用不到 1 單位";
    byId("sumShortItem").classList.toggle("alert",counts?.stock>0);
  }
  function setup(){
    for(const [id,key] of filters){
      const select=byId(id),old=select.value;
      const values=new Set(data.tasks.map(t=>field(t,key)));
      select.replaceChildren(new Option("全部",""),...[...values].map(v=>new Option(v,v)));
      if(values.has(old))select.value=old;
      select.onchange=()=>{category=null;limit=12;render();};
    }
  }
  function trace(t){
    const info=el("details");
    info.append(el("summary","查看來源 · "+t.source));
    info.append(el("p",[t.order,t.status,t.due&&"交貨日 "+t.due,t.revision&&"核對版 "+t.revision,
      t.attempt&&"辨識次序 "+t.attempt].filter(Boolean).join("　")));
    for(const line of [...t.lines,...t.notes])info.append(el("p",line));
    if(t.fax){
      const anchor=el("a","查看原件與核對紀錄 ↗","brief-link");
      const query=new URLSearchParams({fax:t.fax});
      if(t.revision)query.set("review",t.revision);
      anchor.href="?"+query+"#fax";anchor.target="_blank";anchor.rel="noopener";info.append(anchor);
    }else if(t.area==="stock"){
      info.append(link("前往庫存表",()=>{window.farmNav?.show("inventory");byId("inventory").scrollIntoView();}));
    }else if(t.status==="reserved"&&!t.seed){
      const anchor=el("a","前往揀貨及出貨","brief-link");anchor.href="#shipping";info.append(anchor);
    }else if(t.area==="orders"&&!t.seed){
      info.append(link("查看接單來源",()=>{
        const button=[...document.querySelectorAll("[data-brief-source]")].find(b=>b.dataset.briefSource===t.source);
        if(button){window.farmNav?.show(button.closest(".page")?.dataset.page??"orders");button.scrollIntoView({block:"center"});button.focus({preventScroll:true});}
        else status.textContent="來源未列於目前佇列，請更新待辦或依來源 ID 查閱。";
      }));
    }
    return info;
  }
  function render(){
    const tasks=data.tasks.filter(t=>filters.every(([id,k])=>!byId(id).value||byId(id).value===field(t,k)));
    const highlights=byId("briefHighlights");
    const historicalCards=byId("briefHistoricalCards");
    highlights.replaceChildren();historicalCards.replaceChildren();rows.replaceChildren();
    const groups=data.groups??[];
    const statistics=data.statistics;
    const first=data.tasks.find(t=>!t.seed);
    const distribution=scope=>ranks.filter(rank=>scope.ranks[rank])
      .map(rank=>rank+" "+scope.ranks[rank]+" 項").join("、");
    byId("briefHistorical").hidden=!statistics.historical.count;
    byId("briefHistoricalSummary").textContent="僅供系統測試與展示 · 共 "+statistics.historical.count
      +" 項。"+distribution(statistics.historical)+"。";
    const baseline=first?.blocked
      ?"可先處理"+title[first.kind]+"，再依交期安排其餘工作。"
      :first?.rank==="今日處理"?"今天到期的工作可先處理，其餘依原流程接續。":"";
    byId("briefOverview").textContent=statistics.current.count
      ?"目前有 "+statistics.current.count+" 項未完成工作。"+distribution(statistics.current)+"。"
        +((data.overview??baseline)?" "+(data.overview??baseline):"")
      :"目前無待辦事項";
    const matches=category?tasks.filter(t=>category.members.includes(t.key)):tasks;
    const categoryLabel=byId("briefCategory");
    categoryLabel.hidden=!category;
    categoryLabel.replaceChildren();
    if(category)categoryLabel.append("顯示 "+title[category.kind]+"　",link("清除分類",()=>{
      category=null;limit=12;render();
    }));
    details.querySelector("summary").textContent="完整待辦與來源（"+matches.length+" 項）";
    const more=byId("briefMore");
    more.hidden=matches.length<=limit;
    more.onclick=()=>{limit+=12;render();rows.children[limit-12]?.focus();};
    for(const t of matches.slice(0,limit)){
      const line=el("div",undefined,"brief-line");
      line.tabIndex=-1;
      const rank=el("span",t.rank);rank.dataset.rank=t.rank;
      line.append(rank,el("strong",channelName(t.channel)+" · "+title[t.kind]),el("span",labels[t.status]),
        el("span",field(t,"owner")+" ／ 建議"+t.role),el("span",t.reason));
      if(t.seed)line.append(el("small","歷史模擬"));
      line.append(trace(t));rows.append(line);
    }
    if(!tasks.length){highlights.append(el("p","目前篩選條件無符合項目。"));return;}
    for(const group of groups){
      const visible=tasks.filter(t=>group.members.includes(t.key));
      if(!visible.length)continue;
      const card=el("div",undefined,"brief-note");card.dataset.rank=group.rank;
      card.append(el("strong",group.rank+"｜"+title[group.kind]+"（"+group.count+" 筆）"));
      if(group.historical)card.append(el("small","歷史模擬 · 不列為目前營運異常"));
      const advice=group.historical?null:(data.summary??[]).find(g=>g.id===group.id)?.text;
      if(advice)card.append(el("p",advice));
      const merged={};
      for(const [name,count] of Object.entries(group.channels))merged[channelName(name)]=(merged[channelName(name)]??0)+count;
      const channels=Object.entries(merged).map(([name,count])=>name+" "+count+" 筆");
      card.append(el("p",channels.join("、")));
      if(visible.length!==group.count)card.append(el("small","筆數按本分類全範圍計算，明細套用目前篩選。"));
      const notes=[...new Set(visible.flatMap(t=>t.kind==="stock"?[]:t.notes))];
      if(notes.length)card.append(el("p",notes.slice(0,3).join("、")));
      const shortages=(data.shortages??[]).filter(p=>visible.some(t=>p.members.includes(t.key)));
      if(shortages.length){
        const list=el("details");
        list.append(el("summary","商品缺貨與共用庫存（"+shortages.length+" 項）"));
        list.open=shortages.length<=2;
        const kg=g=>g===null?"待確認":(g/1000).toLocaleString("zh-TW",{maximumFractionDigits:3})+" kg";
        for(const p of shortages){
          list.append(el("p",p.name+" "+p.spec+" · 共 "+p.members.length+" 張相關單，需求 "+kg(p.demand)
            +"，可用 "+kg(p.available)+"，合計缺口 "+kg(p.gap)));
        }
        card.append(list);
      }
      card.append(link("查看相關待辦 ↓",()=>{
        category=group;limit=12;render();details.open=true;
        rows.firstElementChild?.focus();
        rows.firstElementChild?.scrollIntoView({block:"center"});
      }));
      (group.historical?historicalCards:highlights).append(card);
    }
  }
  function channelName(channel){
    return channel.replace(/^PHONE/,"LINE 語音").replace(/^FAX/,"傳真");
  }
  async function load(post=false,auto=false){
    if(busy){if(!post)queued=true;return;}
    busy=true;historyBox.disabled=generate.disabled=reload.disabled=true;
    if(!auto)status.textContent=post?"正在整理工作摘要…":"正在更新待辦…";
    try{
      const response=await fetch("daily-brief.php?history="+(historyBox.checked?"1":"0"),post?{method:"POST",headers:{"Content-Type":"application/json"},
        body:JSON.stringify({digest:data.aiDigest,redo:Boolean(data.summary)})}:{cache:"no-store"});
      if(response.status===403){
        data=null;
        root.hidden=true;
        byId("briefScope").hidden=true;
        delete byId("summary").dataset.briefScope;
        if(typeof renderSummary==="function")renderSummary();
        return;
      }
      if(!response.ok)throw Error();
      root.hidden=false;
      byId("briefScope").hidden=false;
      const next=await response.json();
      const fresh=data?.generated && Math.abs(Date.now()/1000-data.generated)<600;
      if(auto&&next.digest===data?.digest&&next.enabled===data.enabled&&(!data.summary||fresh))return;
      if(!post&&next.enabled&&next.aiDigest===data?.aiDigest&&data.summary&&fresh)Object.assign(next,{summary:data.summary,overview:data.overview,state:data.state==="generated"?"cached":data.state,cached:true,generated:data.generated});
      if(data?.digest!==next.digest){category=null;limit=12;}
      data=next;
      counters(data);
      byId("briefRange").textContent=historyBox.checked?"全部作業 · 含歷史種子單":"目前作業 · 不含歷史種子單";
      byId("briefMeta").textContent=data.date+" · "+(historyBox.checked?"包含歷史模擬":"目前作業")+
        (data.generated?" · 最後產生 "+new Date(data.generated*1000).toLocaleString("zh-TW",{timeZone:"Asia/Taipei"}):" · 尚未產生 AI 摘要");
      byId("briefWork").hidden=!data.tasks.length;
      generate.textContent=data.summary?"重新產生":"產生摘要";
      if(!data.tasks.length){status.textContent="無可彙整紀錄";rows.replaceChildren();return;}
      const errors={local_quota:"已達本機限額",busy:"請稍後再試",invalid_brief:"來源或內容未通過驗證",timeout:"模型逾時",invalid_request:"模型拒絕請求"};
      status.textContent=({empty:"目前無待辦事項 · 歷史模擬僅供展示",disabled:"系統規則整理 · 線上 AI 未啟用",ready:"系統規則整理 · 可手動產生 AI 摘要",
        generated:"Gemini 摘要 · 優先程度由系統判定",cached:"Gemini 摘要 · 快取",test:"離線模擬摘要 · 未呼叫 Gemini",
        partial:"部分 AI 內容未通過驗證 · 僅顯示通過的建議"+(data.cached?" · 快取":""),
        stale:"待辦已有異動，已更新清單，請重新產生。",fallback:(errors[data.reason]||"AI 暫時無法完成")+"，仍可查閱原始待辦。"
      })[data.state]||"系統規則整理";
      setup();render();
    }catch{
      if(post&&data&&queued===false){
        queued=true;
        data=null;
        status.textContent="摘要無法完成，正在重新確認授權及原始待辦。";
        return;
      }
      counters(null);data=null;rows.replaceChildren();byId("briefHighlights").replaceChildren();
      byId("briefWork").hidden=true;status.textContent="待辦查詢無法完成，請更新待辦或使用原工作台。";
    }finally{
      busy=false;historyBox.disabled=reload.disabled=false;generate.disabled=!data?.enabled||!data?.currentStatistics.total;
      if(queued){queued=false;load(false,true);}
    }
  }
  historyBox.onchange=()=>{
    counters(null);
    byId("briefWork").hidden=true;
    byId("briefRange").textContent="正在切換統計範圍…";
    for(const [id] of filters)byId(id).value="";
    load();
  };
  generate.onclick=()=>load(true);reload.onclick=()=>load();
  document.addEventListener("farm:state",()=>load(false,true));
  window.addEventListener("focus",()=>{if(data?.summary)load(false,true);});
  window.setInterval(()=>{if(data?.summary&&!document.hidden)load(false,true);},30000);
  load();
})();
