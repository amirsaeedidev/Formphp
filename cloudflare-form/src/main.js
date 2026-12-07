const $ = (id) => document.getElementById(id);
const state = {
  config: null, catalog: null, service: null, date: null, time: null,
  receipt: null, receiptData: null, turnstileId: null, turnstileToken: "",
  busy: false,
};
const money = (value) => new Intl.NumberFormat("fa-IR").format(Number(value || 0)) + " تومان";
const fa = (value) => String(value).replace(/\d/g, (d) => "۰۱۲۳۴۵۶۷۸۹"[Number(d)]);
const en = (value) => String(value).replace(/[۰-۹]/g, (d) => String("۰۱۲۳۴۵۶۷۸۹".indexOf(d))).replace(/[٠-٩]/g, (d) => String("٠١٢٣٤٥٦٧٨٩".indexOf(d)));
const toast = (message) => {
  const el = $("toast"); if (!el) return;
  el.textContent = message; el.classList.add("is-visible");
  setTimeout(() => el.classList.remove("is-visible"), 3200);
};
async function api(path, options = {}) {
  const response = await fetch(path, { ...options, headers: { "content-type": "application/json", ...(options.headers || {}) } });
  const data = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(data.error || data.message || "خطا در ارتباط با سرور");
  return data;
}
function salonDate(date = new Date()) {
  const parts = new Intl.DateTimeFormat("en-CA", { timeZone: state.catalog?.business?.timezone || "Asia/Tehran", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(date);
  const values = Object.fromEntries(parts.map((p) => [p.type, p.value]));
  return `${values.year}-${values.month}-${values.day}`;
}
function addDays(iso, count) {
  const [y,m,d] = iso.split("-").map(Number); const date = new Date(Date.UTC(y,m-1,d+count));
  return date.toISOString().slice(0,10);
}
function formatDate(iso) {
  const date = new Date(iso + "T12:00:00Z");
  return new Intl.DateTimeFormat("fa-IR", { timeZone: "Asia/Tehran", weekday: "short", day: "numeric", month: "short" }).format(date);
}
function applyFormTheme(themeId) {
  const themes = {
    pastel_pink: { brass: "#C45C87", clay: "#A64D72", pine: "#8C4565" },
    cream_brown: { brass: "#C69249", clay: "#9E5541", pine: "#154038" },
    white: { brass: "#64748B", clay: "#475569", pine: "#334155" },
  };
  const theme = themes[themeId] || themes.pastel_pink;
  document.documentElement.style.setProperty("--brass", theme.brass);
  document.documentElement.style.setProperty("--clay", theme.clay);
  document.documentElement.style.setProperty("--pine", theme.pine);
  document.documentElement.dataset.formTheme = themes[themeId] ? themeId : "pastel_pink";
}

function renderBrand(business = {}) {
  applyFormTheme(business.form?.theme_id || "pastel_pink");
  const name = business.name || "آرایشگاه";
  $("brandName").textContent = name; $("pageTitle").textContent = business.form?.title || "نوبت خود را ثبت کنید";
  $("pageSubtitle").textContent = business.form?.subtitle || "خدمت، روز و ساعت مناسب خود را انتخاب کنید.";
  $("brandMark").textContent = name.trim().slice(0,1);
  const logo = safeUrl(business.logo_url); if (logo) $("brandMark").innerHTML = `<img src="${escapeHtml(logo)}" alt="" width="54" height="54">`;
  const instagram = safeUrl(business.instagram_url);
  if (instagram) { $("instagramLink").href = instagram; $("instagramLink").hidden = false; }
  const gallery = Array.isArray(business.gallery) ? business.gallery.filter((x) => safeUrl(typeof x === "string" ? x : x.url)) : [];
  if (gallery.length) {
    $("gallerySection").hidden = false;
    $("galleryGrid").innerHTML = gallery.slice(0,12).map((item) => {
      const url = typeof item === "string" ? item : item.url;
      return `<img src="${escapeHtml(url)}" loading="lazy" alt="تصویر آرایشگاه">`;
    }).join("");
  }
  const location = business.location || {};
  if (location.address) {
    $("locationSection").hidden = false; $("locationAddress").textContent = location.address;
    const lat = Number(location.latitude), lng = Number(location.longitude);
    $("locationLink").href = Number.isFinite(lat) && Number.isFinite(lng) ? `https://www.google.com/maps/dir/?api=1&destination=${lat},${lng}` : `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(location.address)}`;
  }
}
function safeUrl(value) {
  try { const url = new URL(value); return url.protocol === "https:" ? url.href : ""; } catch { return ""; }
}
function escapeHtml(value) {
  return String(value).replace(/[&<>"']/g, (char) => ({ "&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;" }[char]));
}
function renderServices(services = []) {
  const grid = $("serviceGrid");
  if (!services.length) { grid.innerHTML = '<p class="inline-alert">در حال حاضر خدمتی برای رزرو فعال نیست.</p>'; $("bookingUnavailable").hidden = false; $("bookingUnavailable").textContent = "رزرو آنلاین فعلاً در دسترس نیست."; return; }
  grid.innerHTML = services.map((service) => {
    const image = safeUrl(service.image_url);
    return `<button type="button" class="service-card" data-service-id="${escapeHtml(service.id)}" aria-pressed="false">
      <strong>${escapeHtml(service.title || "خدمت")}</strong>
      <span>${escapeHtml(service.description || (fa(service.duration_minutes || 0) + " دقیقه"))}</span>
      <b>${money(service.price_toman)}</b>
      <em class="service-hours">${image ? "دارای تصویر خدمت" : ""}</em>
    </button>`;
  }).join("");
  grid.querySelectorAll("[data-service-id]").forEach((button) => button.addEventListener("click", () => {
    state.service = services.find((s) => String(s.id) === button.dataset.serviceId) || null;
    state.date = null; state.time = null;
    grid.querySelectorAll("button").forEach((b) => { b.setAttribute("aria-pressed", String(b === button)); b.classList.toggle("is-selected", b === button); });
    renderPayment(); renderDates(); renderSlots(); updateSubmit();
    $("serviceError").textContent = "";
  }));
}
function renderPayment() {
  const service = state.service;
  if (!service) { $("paymentSection").hidden = true; return; }
  const deposit = Number(service.deposit_toman || 0);
  $("paymentSection").hidden = deposit <= 0;
  $("receiptError").textContent = "";
  if (deposit <= 0) return;
  $("servicePrice").textContent = money(service.price_toman);
  $("depositPrice").textContent = money(deposit);
  const payment = state.catalog?.business?.payment || {};
  if (payment.enabled !== true) {
    $("uploaderWrap").hidden = false;
    $("uploadArea").hidden = true;
    $("paymentCard").hidden = true;
    $("transferBox").hidden = true;
    $("paymentInstructions").hidden = true;
    $("receiptError").textContent = "اطلاعات پرداخت این سالن هنوز فعال نشده است؛ لطفاً با آرایشگاه تماس بگیرید.";
    return;
  }
  $("uploaderWrap").hidden = false;
  $("uploadArea").hidden = false;
  $("paymentInstructions").hidden = !payment.instructions;
  $("paymentInstructions").textContent = payment.instructions || "";
  if (payment.card_number || payment.sheba) {
    $("paymentCard").hidden = false;
    $("bankName").textContent = payment.bank_name || "اطلاعات واریز";
    $("accountNumberLabel").textContent = payment.card_number ? "شماره کارت" : "شماره شبا";
    $("cardNumber").textContent = payment.card_number || payment.sheba;
    $("cardHolder").textContent = payment.card_holder || payment.account_holder || "—";
    $("copyCard").textContent = payment.card_number ? "کپی شماره کارت" : "کپی شماره شبا";
  } else {
    $("paymentCard").hidden = true;
  }
  $("transferBox").hidden = false; $("rialAmount").textContent = money(deposit * 10).replace(" تومان","");
}
function renderDates() {
  const grid = $("dateGrid"); grid.innerHTML = "";
  if (!state.service) return;
  const today = salonDate();
  const maxDays = Math.min(60, Math.max(1, Number(state.catalog?.max_advance_days || 30)));
  for (let i=0;i<=maxDays;i++) {
    const iso = addDays(today,i); const button = document.createElement("button");
    button.type="button"; button.className="date-card"; button.dataset.date=iso;
    button.setAttribute("aria-pressed","false");
    button.innerHTML = `<span class="date-day">${i===0?"امروز":i===1?"فردا":fa(new Intl.DateTimeFormat("fa-IR",{weekday:"short",timeZone:"Asia/Tehran"}).format(new Date(iso+"T12:00:00Z")))}</span><strong>${formatDate(iso)}</strong>`;
    button.addEventListener("click",()=>{state.date=iso;state.time=null;grid.querySelectorAll("button").forEach(b=>{b.setAttribute("aria-pressed",String(b===button));b.classList.toggle("is-selected",b===button);});renderSlots();});
    grid.append(button);
  }
}
async function renderSlots() {
  const grid=$("timeGrid"); grid.hidden=true; $("emptyState").hidden=false; updateSubmit();
  $("selectedDateLabel").textContent=state.date?formatDate(state.date):"ابتدا خدمت و روز را انتخاب کنید";
  if(!state.service||!state.date) return;
  $("emptyState").hidden=true;$("slotsLoading").hidden=false;
  try {
    const result=await api(`/api/slots?service_id=${encodeURIComponent(state.service.id)}&date=${encodeURIComponent(state.date)}`);
    const slots=result.slots||[];grid.innerHTML="";
    if(!slots.length){grid.innerHTML='<p class="inline-alert">برای این روز ساعت آزادی وجود ندارد.</p>';grid.hidden=false;return;}
    slots.forEach((slot)=>{
      const date=new Date(slot.starts_at);const time=new Intl.DateTimeFormat("fa-IR",{hour:"2-digit",minute:"2-digit",timeZone:"Asia/Tehran"}).format(date);
      const button=document.createElement("button");button.type="button";button.className="time-card";button.disabled=!slot.is_available;button.setAttribute("aria-pressed","false");
      const timeLabel=document.createElement("span");timeLabel.className="slot-time";timeLabel.textContent=time;
      const serviceLabel=document.createElement("span");serviceLabel.className="slot-service";serviceLabel.textContent=state.service.title||"نوبت";
      const priceLabel=document.createElement("span");priceLabel.className="slot-price";priceLabel.textContent=slot.is_available?"آزاد":(slot.reason||"رزرو شده");
      button.append(timeLabel,serviceLabel,priceLabel);
      if(!slot.is_available&&slot.reason==="گذشته")button.classList.add("is-past");
      if(slot.is_available)button.addEventListener("click",()=>{state.time=slot.starts_at;grid.querySelectorAll("button").forEach(b=>{b.setAttribute("aria-pressed",String(b===button));b.classList.toggle("is-selected",b===button);});updateSubmit();});
      grid.append(button);
    });
    grid.hidden=false;
  } catch(error) { $("emptyState").hidden=false; $("emptyState").querySelector("strong").textContent="دریافت ساعت‌ها ناموفق بود"; $("emptyState").querySelector("p").textContent=error.message; toast(error.message); }
  finally { $("slotsLoading").hidden=true; }
  updateSubmit();
}
function updateSubmit() {
  const deposit = Number(state.service?.deposit_toman || 0);
  const paymentReady = deposit <= 0 || state.catalog?.business?.payment?.enabled === true;
  $("submitButton").disabled=state.busy||!state.service||!state.date||!state.time||!state.config?.configured||!state.turnstileToken||!paymentReady;
}
function fileToBase64(file) {
  return new Promise((resolve,reject)=>{const reader=new FileReader();reader.onload=()=>resolve(String(reader.result).split(",")[1]||"");reader.onerror=reject;reader.readAsDataURL(file);});
}
function renderTurnstile() {
  if(!state.config?.turnstileSiteKey||!window.turnstile){$("bookingUnavailable").hidden=false;$("bookingUnavailable").textContent="تأیید امنیتی فرم هنوز پیکربندی نشده است.";return;}
  state.turnstileId=window.turnstile.render("#turnstileContainer",{
    sitekey:state.config.turnstileSiteKey,
    callback:(token)=>{state.turnstileToken=token;updateSubmit();},
    "expired-callback":()=>{state.turnstileToken="";updateSubmit();},
    "error-callback":()=>{state.turnstileToken="";updateSubmit();},
    theme:"light",
  });
}
async function submitBooking(event) {
  event.preventDefault();
  if(state.busy||!state.service||!state.time) return;
  if($("website").value) return;
  const name=$("fullName").value.trim(),phone=en($("phone").value).replace(/\s/g,"");
  if(name.length<2){$("nameError").textContent="نام معتبر وارد کنید.";return;}
  if(phone.replace(/\D/g,"").length<10){$("phoneError").textContent="شماره موبایل معتبر وارد کنید.";return;}
  const deposit=Number(state.service.deposit_toman||0);
  if(deposit>0&&!state.receiptData){$("receiptError").textContent="برای ثبت این خدمت، تصویر رسید بیعانه لازم است.";return;}
  if(!state.turnstileToken){toast("ابتدا تأیید امنیتی را انجام دهید.");return;}
  state.busy=true;$("submitButton").classList.add("is-loading");updateSubmit();
  try {
    const payload={service_id:String(state.service.id),starts_at:state.time,name,phone,note:"",turnstile_token:state.turnstileToken};
    if(state.receiptData){payload.receipt_image_base64=state.receiptData;payload.receipt_mime_type=state.receipt.type;}
    const result=await api("/api/book",{method:"POST",body:JSON.stringify(payload)});
    const reference=result.appointment?.reference||result.appointment?.reference_code||"";
    $("successState").hidden=false;$("successMessage").textContent=result.requires_receipt_review?"رسید شما دریافت شد و پس از بررسی، وضعیت نوبت به‌روزرسانی می‌شود.":"درخواست شما ثبت شد.";
    $("bookingCode").textContent=reference;
    $("bookingForm").querySelectorAll(".form-section,.payment-section,.submit-button,.footer-note").forEach((el)=>el.hidden=true);
    $("successState").scrollIntoView({behavior:"smooth",block:"center"});
    toast("نوبت با موفقیت ثبت شد.");
  } catch(error) {
    toast(error.message==="slot_conflict"?"این ساعت همین حالا رزرو شده؛ ساعت دیگری انتخاب کنید.":error.message);
    state.time=null;renderSlots();
  } finally {
    state.busy=false;$("submitButton").classList.remove("is-loading");
    if(state.turnstileId!==null&&window.turnstile){window.turnstile.reset(state.turnstileId);state.turnstileToken="";}
    updateSubmit();
  }
}
async function submitTracking(event) {
  event.preventDefault();const reference=$("trackingCode").value.trim().toUpperCase();
  try {
    const result=await api("/api/lookup",{method:"POST",body:JSON.stringify({reference,turnstile_token:state.turnstileToken})});
    const item=result.appointments?.[0];if(!item)throw new Error("booking_not_found");
    $("trackingResult").hidden=false;
    $("trackingResult").innerHTML=`<strong>وضعیت: ${escapeHtml(item.status==="confirmed"?"تأیید شده":item.status==="pending"?"در انتظار بررسی":item.status)}</strong><span>${escapeHtml(item.service_title||"")}</span><br><span>${escapeHtml(formatDate(item.starts_at.slice(0,10)))} — ${escapeHtml(new Intl.DateTimeFormat("fa-IR",{hour:"2-digit",minute:"2-digit",timeZone:"Asia/Tehran"}).format(new Date(item.starts_at)))}</span>`;
  } catch(error){$("trackingResult").hidden=false;$("trackingResult").textContent="نوبتی با این کد پیدا نشد یا کد معتبر نیست.";}
  finally{if(state.turnstileId!==null&&window.turnstile){window.turnstile.reset(state.turnstileId);state.turnstileToken="";}updateSubmit();}
}
async function init() {
  $("bookingForm").addEventListener("submit",submitBooking);
  $("trackingForm").addEventListener("submit",submitTracking);
  $("receiptInput").addEventListener("change",async(event)=>{
    const file=event.target.files?.[0];if(!file)return;
    if(!["image/jpeg","image/png","image/webp"].includes(file.type)||file.size>5*1024*1024){$("receiptError").textContent="فقط تصویر JPG، PNG یا WebP تا ۵ مگابایت مجاز است.";event.target.value="";return;}
    state.receipt=file;state.receiptData=await fileToBase64(file);
    $("previewImage").src=URL.createObjectURL(file);$("fileName").textContent=file.name;$("fileMeta").textContent=fa(Math.ceil(file.size/1024))+" کیلوبایت";
    $("receiptPreview").hidden=false;$("uploadArea").hidden=true;$("receiptError").textContent="";
  });
  $("removeReceipt").addEventListener("click",()=>{state.receipt=null;state.receiptData=null;$("receiptInput").value="";$("receiptPreview").hidden=true;$("uploadArea").hidden=false;});
  $("copyCard").addEventListener("click",async()=>{try{await navigator.clipboard.writeText(en($("cardNumber").textContent));toast($("accountNumberLabel").textContent+" کپی شد.");}catch{toast("کپی در این مرورگر در دسترس نیست.");}});
  $("copyAmount").addEventListener("click",async()=>{try{await navigator.clipboard.writeText(en($("rialAmount").textContent));toast("مبلغ کپی شد.");}catch{toast("کپی در این مرورگر در دسترس نیست.");}});
  try {
    state.config=await api("/api/config");
    if(!state.config.configured)throw new Error("فرم در Cloudflare یا Supabase به‌درستی پیکربندی نشده است.");
    const catalog=await api("/api/catalog");state.catalog=catalog;renderBrand(catalog.business||{});renderServices(catalog.services||[]);
    if(window.turnstile)renderTurnstile();else window.addEventListener("load",renderTurnstile,{once:true});
  } catch(error) {
    $("bookingUnavailable").hidden=false;$("bookingUnavailable").textContent=error.message;
    $("serviceGrid").innerHTML="";
  }
}
init();
