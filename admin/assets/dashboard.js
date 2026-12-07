(() => {
  "use strict";
  if (document.body.dataset.page !== "dashboard") return;
  const { request, toast } = window.AdminUI;
  const nf = new Intl.NumberFormat("fa-IR");
  const $ = id => document.getElementById(id);
  const statusLabels = { confirmed:"تأیید شده",pending_review:"در انتظار تأیید",rejected:"رد شده",cancelled:"لغو شده",completed:"انجام شده",no_show:"عدم مراجعه",expired:"منقضی شده" };
  const statusColors = { confirmed:"#72c9a7",pending_review:"#f2bd6b",rejected:"#d95778",cancelled:"#ed7894",completed:"#86bff0",no_show:"#a9a7b2",expired:"#8a8792" };
  const statMeta = { appointments: { money: false }, customers: { money: false }, revenue: { money: true }, receipts: { money: false } };
  let currentPayload = null;
  let selectedDate = null;
  let customerRange = 7;
  let revenueGroup = "daily";

  const money = value => `${nf.format(Number(value) || 0)} تومان`;
  const countText = value => `${nf.format(Number(value) || 0)} نوبت`;
  const escapeHtml = value => String(value ?? "").replace(/[&<>'"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));

  async function loadDashboard(date = selectedDate, quiet = false) {
    try {
      const params = new URLSearchParams({ range: customerRange, revenue_group: revenueGroup });
      if (date) params.set("date", date);
      const result = await request(`/admin/api/dashboard.php?${params}`);
      currentPayload = result.data;
      selectedDate = result.data.selected_date;
      render(result.data);
    } catch (error) {
      if (!quiet) toast(error.message, "error");
      renderFatal(error.message);
    }
  }

  function render(data) {
    renderStats(data.stats);
    renderAttention(data.attention);
    renderDayTabs(data.three_days, data.selected_date);
    renderAppointments(data.appointments, data.selected_date);
    renderLineChart($("customerChart"), data.customers_chart, "مشتری", "#9a73ae", false);
    renderLineChart($("revenueChart"), data.revenue_chart, "تومان", "#75b9ec", true);
    renderDonut(data.appointment_status);
    renderPerformance(data.performance);
    renderReceipts(data.pending_receipts);
    renderCustomers(data.recent_customers);
    const count = $("notificationCount");
    if (data.unread_notifications > 0) { count.hidden = false; count.textContent = nf.format(data.unread_notifications); } else count.hidden = true;
  }

  function renderStats(stats) {
    stats.forEach(item => {
      const card = document.querySelector(`[data-stat="${item.key}"]`);
      if (!card) return;
      const value = card.querySelector(".stat-value");
      value.textContent = statMeta[item.key].money ? money(item.value) : nf.format(item.value);
      value.classList.remove("skeleton-text");
      const change = card.querySelector(".stat-change");
      change.classList.remove("skeleton-line", "is-positive", "is-negative", "is-neutral");
      if (item.change === null) {
        change.textContent = "داده قبلی ندارد";
        change.classList.add("is-neutral");
      } else {
        const positive = item.change > 0;
        const negative = item.change < 0;
        change.textContent = `${positive ? "+" : ""}${nf.format(item.change)}٪ نسبت به دیروز`;
        change.classList.add(positive ? "is-positive" : negative ? "is-negative" : "is-neutral");
      }
    });
  }

  function renderAttention(attention = {}) {
    const values = {
      pendingFinalizationCount: attention.pending_finalizations || 0,
    };
    Object.entries(values).forEach(([id, value]) => {
      const el = $(id);
      if (el) el.textContent = nf.format(value);
    });
  }

  function renderDayTabs(days, activeDate) {
    const root = $("dayTabs"); root.replaceChildren();
    days.forEach(day => {
      const button = document.createElement("button");
      button.type = "button"; button.className = `day-tab${day.date === activeDate ? " is-active" : ""}`;
      button.setAttribute("role", "tab"); button.setAttribute("aria-selected", String(day.date === activeDate));
      button.innerHTML = `<span class="day-tab-copy"><strong>${escapeHtml(day.label)}</strong><span>${escapeHtml(day.jalali)}</span></span><span class="day-tab-count">${countText(day.count)}</span>`;
      button.addEventListener("click", () => loadDashboard(day.date));
      root.append(button);
    });
  }

  function emptyBlock(title, text) {
    return `<div class="empty-block"><span><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M8 3v4M16 3v4M3 10h18"/></svg></span><strong>${escapeHtml(title)}</strong><p>${escapeHtml(text)}</p></div>`;
  }

  function renderAppointments(items, date) {
    const root = $("appointmentList");
    const day = currentPayload?.three_days.find(item => item.date === date);
    $("selectedDayTitle").textContent = day ? `نوبت‌های ${day.label}` : "نوبت‌های روز انتخاب‌شده";
    $("selectedDayCount").textContent = countText(items.length);
    const filter = new URLSearchParams(location.search).get("status");
    const visible = filter ? items.filter(item => item.status === filter) : items;
    if (!visible.length) { root.innerHTML = emptyBlock("نوبتی ثبت نشده است", day ? `برای ${day.label} نوبتی در پایگاه‌داده وجود ندارد.` : "برای این تاریخ نوبتی ثبت نشده است."); return; }
    root.replaceChildren();
    visible.forEach(item => {
      const row = document.createElement("article"); row.className = "appointment-row";
      row.innerHTML = `<strong class="appointment-time">${escapeHtml(item.start_time)}</strong><div class="appointment-person"><span class="small-avatar">${escapeHtml(item.customer_name.trim().slice(0,1))}</span><span><strong>${escapeHtml(item.customer_name)}</strong><small>${escapeHtml(item.phone)}</small></span></div><div class="appointment-meta"><strong>${escapeHtml(item.service_name)}</strong><small>خدمت</small></div><div class="appointment-meta appointment-payment"><strong>${escapeHtml(item.payment_method === 'bale_pay' ? 'بله‌پی' : item.payment_method === 'card_transfer' ? 'کارت‌به‌کارت' : 'بدون پرداخت')}</strong><small>روش پرداخت</small></div><span class="status-badge status-${item.status}">${statusLabels[item.status] || item.status}</span><button class="row-menu" type="button" aria-label="مدیریت نوبت"><svg viewBox="0 0 24 24"><circle cx="5" cy="12" r="1" fill="currentColor"/><circle cx="12" cy="12" r="1" fill="currentColor"/><circle cx="19" cy="12" r="1" fill="currentColor"/></svg></button>`;
      row.querySelector(".row-menu").addEventListener("click", () => openAppointment(item));
      root.append(row);
    });
  }

  function openAppointment(item) {
    const modal = $("actionModal"); const content = $("modalContent");
    content.innerHTML = `<h2 id="modalTitle" class="modal-title">مدیریت نوبت</h2><p class="modal-subtitle">کد پیگیری ${escapeHtml(item.tracking_code)}</p><div class="modal-appointment"><div><span>مشتری</span><strong>${escapeHtml(item.customer_name)}</strong></div><div><span>شماره موبایل</span><strong dir="ltr">${escapeHtml(item.phone)}</strong></div><div><span>ساعت</span><strong dir="ltr">${escapeHtml(item.start_time)} تا ${escapeHtml(item.end_time)}</strong></div><div><span>روش پرداخت</span><strong>${escapeHtml(item.payment_method === 'bale_pay' ? 'بله‌پی' : item.payment_method === 'card_transfer' ? 'کارت‌به‌کارت' : 'بدون پرداخت')}</strong></div><div><span>خدمت</span><strong>${escapeHtml(item.service_name)}</strong></div><div><span>وضعیت</span><strong>${statusLabels[item.status] || item.status}</strong></div></div><div class="modal-actions"><button class="primary" data-status="confirmed">تأیید نوبت</button><button data-reschedule>تغییر نوبت</button><button data-status="completed">علامت‌گذاری انجام شده</button><button data-status="no_show">عدم مراجعه</button><button class="danger" data-status="cancelled">لغو نوبت</button></div>`;
    content.querySelectorAll("[data-status]").forEach(button => button.addEventListener("click", () => updateAppointment(item.id, button.dataset.status)));
    content.querySelector("[data-reschedule]")?.addEventListener("click", () => showReschedule(item));
    modal.hidden = false;
  }

  async function showReschedule(item) {
    const content = $("modalContent");
    content.innerHTML = '<h2 class="modal-title">تغییر زمان نوبت</h2><p class="modal-subtitle">در حال دریافت ظرفیت‌های واقعی…</p>';
    try {
      const config = await request('/admin/api/calendar.php?action=options');
      content.innerHTML = `<h2 id="modalTitle" class="modal-title">تغییر زمان نوبت</h2><p class="modal-subtitle">تاریخ و ساعت جدید با سامانه ظرفیت‌سنجی دوباره بررسی می‌شود.</p><form id="rescheduleForm" class="form-grid"><div class="form-field wide"><label>تاریخ جدید</label><select id="rescheduleDate">${config.dates.map(d=>`<option value="${d.iso}">${escapeHtml(d.label)} · ${escapeHtml(d.jalali)}</option>`).join('')}</select></div><div class="form-field wide"><label>ساعت آزاد</label><select id="rescheduleTime"><option value="">در حال دریافت…</option></select></div><div class="form-field wide"><button class="form-submit" type="submit">ثبت تغییر نوبت</button></div></form>`;
      const dateSelect = $("rescheduleDate"), timeSelect = $("rescheduleTime");
      const loadTimes = async () => {
        timeSelect.innerHTML = '<option value="">در حال دریافت…</option>';
        const params = new URLSearchParams({ date: dateSelect.value, service_id: item.service_id });
        const result = await request(`/api/slots.php?${params}`);
        const free = result.slots.filter(slot => slot.available);
        timeSelect.innerHTML = free.length ? free.map(slot=>`<option value="${slot.time}">${slot.time}</option>`).join('') : '<option value="">ساعت آزادی وجود ندارد</option>';
      };
      dateSelect.addEventListener('change', () => loadTimes().catch(error => toast(error.message,'error')));
      await loadTimes();
      $("rescheduleForm").addEventListener('submit', async event => {
        event.preventDefault(); if (!timeSelect.value) return toast('یک ساعت آزاد انتخاب کنید.','error');
        try { await request('/admin/api/action.php',{method:'POST',body:JSON.stringify({action:'appointment_reschedule',appointment_id:item.id,date:dateSelect.value,time:timeSelect.value})}); closeModal(); toast('زمان نوبت تغییر کرد.'); await loadDashboard(selectedDate,true); }
        catch(error){ toast(error.message,'error'); }
      });
    } catch(error) { content.innerHTML = `<h2 class="modal-title">تغییر زمان نوبت</h2><p class="modal-subtitle">${escapeHtml(error.message)}</p>`; }
  }

  async function updateAppointment(id, status) {
    const reason = status === 'cancelled' ? (window.prompt('علت لغو نوبت را وارد کنید:','')?.trim() || '') : '';
    if (status === 'cancelled' && reason.length < 2) return toast('علت لغو الزامی است.','error');
    try {
      await request("/admin/api/action.php", { method: "POST", body: JSON.stringify({ action: "appointment_status", appointment_id: id, status, reason }) });
      closeModal(); toast("وضعیت نوبت با موفقیت به‌روزرسانی شد."); await loadDashboard(selectedDate, true);
    } catch (error) { toast(error.message, "error"); }
  }

  function closeModal() { $("actionModal").hidden = true; }
  document.querySelectorAll("[data-close-modal]").forEach(el => el.addEventListener("click", closeModal));

  function renderLineChart(container, series, unit, color, area) {
    const points = series?.points || [];
    const hasData = points.some(point => Number(point.value) > 0);
    if (!points.length || !hasData) { container.innerHTML = `<div class="chart-empty"><span>هنوز داده‌ای برای نمایش این نمودار وجود ندارد.</span></div>`; return; }
    const width = 620, height = 230, left = 44, right = 14, top = 18, bottom = 35;
    const max = Math.max(...points.map(p => Number(p.value)), 1);
    const chartW = width-left-right, chartH = height-top-bottom;
    const coords = points.map((p,i) => ({ x:left+(points.length===1?chartW/2:i*chartW/(points.length-1)), y:top+chartH-(Number(p.value)/max)*chartH, ...p }));
    const line = smoothPath(coords);
    const gradientId = `g${Math.random().toString(36).slice(2)}`;
    const areaPath = `${line} L ${coords.at(-1).x} ${top+chartH} L ${coords[0].x} ${top+chartH} Z`;
    const grid = [0,.25,.5,.75,1].map(r => { const y=top+chartH*r; const val=Math.round(max*(1-r)); return `<line class="chart-grid-line" x1="${left}" y1="${y}" x2="${width-right}" y2="${y}"/><text class="chart-axis-label" x="${left-8}" y="${y+3}" text-anchor="end">${shortNumber(val)}</text>`; }).join("");
    const labelEvery = Math.max(1,Math.ceil(points.length/6));
    const labels = coords.map((p,i)=>i%labelEvery===0||i===coords.length-1?`<text class="chart-axis-label" x="${p.x}" y="${height-8}" text-anchor="middle">${escapeHtml(p.label)}</text>`:"").join("");
    const dots = coords.map((p,i)=>`<circle class="chart-dot" data-i="${i}" cx="${p.x}" cy="${p.y}" r="3.5"/>`).join("");
    container.style.setProperty("--chart-color",color);
    container.innerHTML = `<svg viewBox="0 0 ${width} ${height}" preserveAspectRatio="none"><defs><linearGradient id="${gradientId}" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="${color}" stop-opacity=".28"/><stop offset="1" stop-color="${color}" stop-opacity="0"/></linearGradient></defs>${grid}${area?`<path d="${areaPath}" fill="url(#${gradientId})"/>`:""}<path class="chart-line" d="${line}"/>${dots}${labels}</svg>`;
    const tooltip = document.createElement("div"); tooltip.className="chart-tooltip"; tooltip.hidden=true; container.append(tooltip);
    container.querySelectorAll(".chart-dot").forEach(dot => {
      const show=()=>{const p=coords[Number(dot.dataset.i)];tooltip.innerHTML=`<strong>${escapeHtml(p.label)}</strong><span>${unit==="تومان"?money(p.value):`${nf.format(p.value)} ${unit}`}</span>`;tooltip.hidden=false;tooltip.style.left=`${dot.cx.baseVal.value/width*100}%`;tooltip.style.top=`${dot.cy.baseVal.value/height*100}%`;};
      dot.addEventListener("mouseenter",show);dot.addEventListener("focus",show);dot.addEventListener("mouseleave",()=>tooltip.hidden=true);
    });
  }

  function smoothPath(points) {
    if (points.length === 1) return `M ${points[0].x} ${points[0].y}`;
    return points.reduce((path,p,i)=>{if(i===0)return`M ${p.x} ${p.y}`;const prev=points[i-1];const cx=(prev.x+p.x)/2;return`${path} C ${cx} ${prev.y}, ${cx} ${p.y}, ${p.x} ${p.y}`;},"");
  }
  function shortNumber(value){if(value>=1000000)return`${nf.format(Math.round(value/100000)/10)}م`;if(value>=1000)return`${nf.format(Math.round(value/100)/10)}ه`;return nf.format(value)}

  function renderDonut(values) {
    const total = Object.values(values).reduce((sum,value)=>sum+Number(value),0); $("donutTotal").textContent=nf.format(total);
    const circumference=2*Math.PI*45;let offset=0;const group=$("donutSegments");group.replaceChildren();const legend=$("statusLegend");legend.replaceChildren();
    Object.keys(statusLabels).forEach(key=>{const value=Number(values[key]||0);const ratio=total?value/total:0;if(value>0){const circle=document.createElementNS("http://www.w3.org/2000/svg","circle");circle.setAttribute("class","donut-segment");circle.setAttribute("cx","60");circle.setAttribute("cy","60");circle.setAttribute("r","45");circle.setAttribute("stroke",statusColors[key]);circle.setAttribute("stroke-dasharray",`${ratio*circumference} ${circumference}`);circle.setAttribute("stroke-dashoffset",String(-offset*circumference));group.append(circle);offset+=ratio;}const row=document.createElement("div");row.className="legend-row";row.innerHTML=`<i class="legend-dot" style="background:${statusColors[key]}"></i><span>${statusLabels[key]}</span><strong>${total?nf.format(Math.round(ratio*100)):"۰"}٪</strong>`;legend.append(row);});
  }

  function renderPerformance(data){document.querySelectorAll("[data-performance]").forEach(el=>{const key=el.dataset.performance;el.textContent=key==="revenue"?money(data[key]):key.includes("rate")?`${nf.format(data[key])}٪`:nf.format(data[key]);});}

  function renderReceipts(items){const root=$("receiptList");if(!items.length){root.innerHTML=emptyBlock("رسیدی در انتظار نیست","همه رسیدهای ثبت‌شده بررسی شده‌اند.");return;}root.replaceChildren();items.forEach(item=>{const row=document.createElement("div");row.className="data-row";row.innerHTML=`<span class="small-avatar">${escapeHtml(item.customer_name.trim().slice(0,1))}</span><div class="data-main"><strong>${escapeHtml(item.customer_name)}</strong><span>${escapeHtml(item.tracking_code)} · ${escapeHtml(item.appointment_date)}</span>${Number(item.is_suspicious)?'<em class="suspicious-badge">مشکوک / نیازمند بررسی</em>':''}</div><div class="data-side"><strong>${money(item.amount_toman)}</strong><button class="review-button" type="button">بررسی رسید</button></div>`;row.querySelector(".review-button").addEventListener("click",()=>openReceipt(item));root.append(row);});}
  function openReceipt(item){const modal=$("actionModal");$("modalContent").innerHTML=`<h2 id="modalTitle" class="modal-title">بررسی رسید پرداخت</h2><p class="modal-subtitle">${escapeHtml(item.customer_name)} · ${escapeHtml(item.tracking_code)}</p><div class="modal-appointment"><div><span>مبلغ</span><strong>${money(item.amount_toman)}</strong></div><div><span>تاریخ نوبت</span><strong>${escapeHtml(item.appointment_date)}</strong></div></div><div class="modal-actions"><a class="form-submit" style="display:grid;place-items:center" target="_blank" href="${AdminUI.url(`/admin/receipt.php?id=${item.id}`)}">مشاهده تصویر رسید</a><button class="primary" data-receipt="approved">تأیید رسید</button><button class="danger" data-receipt="rejected">رد رسید</button></div>`;modal.querySelectorAll("[data-receipt]").forEach(btn=>btn.addEventListener("click",()=>reviewReceipt(item.id,btn.dataset.receipt)));modal.hidden=false;}
  async function reviewReceipt(id,status){try{await request("/admin/api/action.php",{method:"POST",body:JSON.stringify({action:"receipt_review",receipt_id:id,status})});closeModal();toast(status==="approved"?"رسید تأیید شد.":"رسید رد شد.");await loadDashboard(selectedDate,true);}catch(error){toast(error.message,"error")}}

  function renderCustomers(items){const root=$("customerList");if(!items.length){root.innerHTML=emptyBlock("هنوز مشتری‌ای ثبت نشده است","با اولین رزرو، پرونده مشتری در این بخش نمایش داده می‌شود.");return;}root.replaceChildren();items.forEach(item=>{const row=document.createElement("div");row.className="data-row";row.innerHTML=`<span class="small-avatar">${escapeHtml(item.name.trim().slice(0,1))}</span><div class="data-main"><strong>${escapeHtml(item.name)}</strong><span dir="ltr">${escapeHtml(maskPhone(item.phone))}</span></div><div class="data-side"><strong>${nf.format(item.total_appointments)} مراجعه</strong><span>${item.last_visit?`آخرین مراجعه: ${escapeHtml(item.last_visit)}`:"هنوز مراجعه تکمیل‌شده ندارد"}</span></div>`;root.append(row);});}
  function maskPhone(phone){return phone?.length===11?`${phone.slice(0,4)}*******`:phone||""}
  function renderFatal(message){["appointmentList","receiptList","customerList"].forEach(id=>{const el=$(id);if(el)el.innerHTML=emptyBlock("دریافت اطلاعات ممکن نشد",message);});}

  $("customerRange")?.addEventListener("change",e=>{customerRange=Number(e.target.value);loadDashboard(selectedDate,true)});
  $("revenueGroup")?.addEventListener("click",e=>{const button=e.target.closest("button[data-group]");if(!button)return;revenueGroup=button.dataset.group;document.querySelectorAll("#revenueGroup button").forEach(b=>b.classList.toggle("is-active",b===button));loadDashboard(selectedDate,true)});
  window.addEventListener("admin-theme-change",()=>currentPayload&&render(currentPayload));
  loadDashboard();
})();
