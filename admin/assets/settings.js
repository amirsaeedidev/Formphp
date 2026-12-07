(() => {
  "use strict";
  if (document.body.dataset.page !== "settings") return;
  const { request, toast, csrf } = window.AdminUI;
  const logoInput = document.getElementById("cardLogoInput");
  const logoPreview = document.getElementById("cardLogoPreview");
  const logoEmpty = document.getElementById("cardLogoEmpty");
  const removeLogo = document.getElementById("removeCardLogo");
  const objectUrls = new Set();

  function objectPreview(file) {
    const url = URL.createObjectURL(file); objectUrls.add(url); return url;
  }
  function showLogo(url) {
    if (logoPreview) { if (url) logoPreview.src = url; else logoPreview.removeAttribute("src"); logoPreview.hidden = !url; }
    if (logoEmpty) logoEmpty.hidden = !!url;
    if (removeLogo) removeLogo.hidden = !url;
  }
  logoInput?.addEventListener("change", () => {
    const file = logoInput.files?.[0]; if (!file) return;
    if (logoPreview) { logoPreview.src = objectPreview(file); logoPreview.hidden = false; }
    if (logoEmpty) logoEmpty.hidden = true;
  });

  async function multipart(endpoint, body) {
    const response = await fetch(endpoint, { method:"POST", headers:{ Accept:"application/json", "X-CSRF-Token":csrf }, body });
    const result = await response.json().catch(() => null);
    if (response.status === 401) { location.reload(); throw new Error("نشست شما منقضی شده است."); }
    if (!response.ok || !result?.success) throw new Error(result?.message || "عملیات بارگذاری انجام نشد.");
    return result;
  }

  async function uploadCardLogo(form, file) {
    const body = new FormData(); body.append("action", "upload"); body.append("card_logo", file, file.name);
    const result = await multipart(form.dataset.logoEndpoint, body);
    showLogo(result.logo_url || ""); logoInput.value = ""; return result;
  }
  removeLogo?.addEventListener("click", async () => {
    removeLogo.disabled = true;
    try {
      const endpoint = removeLogo.closest("form")?.dataset.logoEndpoint;
      const result = await request(endpoint, { method:"POST", body:JSON.stringify({ action:"remove" }) });
      showLogo(""); if (logoInput) logoInput.value = ""; toast(result.message);
    } catch (error) { toast(error.message, "error"); }
    finally { removeLogo.disabled = false; }
  });

  document.querySelectorAll(".branding-asset-form").forEach(form => {
    const asset = form.dataset.asset;
    const input = form.querySelector("[data-asset-input]");
    const preview = form.querySelector("[data-asset-preview]");
    const empty = form.querySelector("[data-asset-empty]");
    const remove = form.querySelector("[data-remove-asset]");
    input.addEventListener("change", () => {
      const file = input.files?.[0]; if (!file) return;
      preview.src = objectPreview(file); preview.hidden = false; if (empty) empty.hidden = true;
    });
    form.addEventListener("submit", async event => {
      event.preventDefault(); const file = input.files?.[0]; const button = event.submitter;
      if (!file) return toast("ابتدا تصویر را انتخاب کنید.", "error");
      button.disabled = true;
      try {
        const body = new FormData(); body.append("action", "upload"); body.append("asset", asset); body.append("asset_file", file, file.name);
        const result = await multipart(form.dataset.endpoint, body);
        preview.src = result.url; preview.hidden = false; if (empty) empty.hidden = true; remove.hidden = false; input.value = ""; toast(result.message);
        setTimeout(() => location.reload(), 450);
      } catch (error) { toast(error.message, "error"); }
      finally { button.disabled = false; }
    });
    remove.addEventListener("click", async () => {
      remove.disabled = true;
      try {
        const result = await request(form.dataset.endpoint, { method:"POST", body:JSON.stringify({ action:"remove", asset }) });
        if (result.url) { preview.src = result.url; preview.hidden = false; } else { preview.removeAttribute("src"); preview.hidden = true; if (empty) empty.hidden = false; }
        remove.hidden = true; input.value = ""; toast(result.message);
        setTimeout(() => location.reload(), 450);
      } catch (error) { toast(error.message, "error"); }
      finally { remove.disabled = false; }
    });
  });

  const locationMapForm = document.getElementById("locationMapForm");
  const locationMapInput = document.getElementById("locationMapInput");
  const locationMapPreview = document.getElementById("locationMapPreview");
  const locationMapEmpty = document.getElementById("locationMapEmpty");
  const removeLocationMap = document.getElementById("removeLocationMap");
  locationMapInput?.addEventListener("change", () => {
    const file=locationMapInput.files?.[0];if(!file)return;
    locationMapPreview.src=objectPreview(file);locationMapPreview.hidden=false;locationMapEmpty.hidden=true;
  });
  locationMapForm?.addEventListener("submit", async event => {
    event.preventDefault();const file=locationMapInput.files?.[0],button=event.submitter;
    if(!file)return toast("ابتدا تصویر موقعیت را انتخاب کنید.","error");
    button.disabled=true;
    try{const body=new FormData();body.append("action","upload");body.append("location_map_file",file,file.name);const result=await multipart(locationMapForm.dataset.endpoint,body);locationMapPreview.src=result.url;locationMapPreview.hidden=false;locationMapEmpty.hidden=true;removeLocationMap.hidden=false;locationMapInput.value="";toast(result.message);setTimeout(()=>location.reload(),450)}
    catch(error){toast(error.message,"error");button.disabled=false;}
  });
  removeLocationMap?.addEventListener("click",async()=>{
    removeLocationMap.disabled=true;
    try{const result=await request(locationMapForm.dataset.endpoint,{method:"POST",body:JSON.stringify({action:"remove"})});locationMapPreview.removeAttribute("src");locationMapPreview.hidden=true;locationMapEmpty.hidden=false;removeLocationMap.hidden=true;locationMapInput.value="";toast(result.message);}
    catch(error){toast(error.message,"error");removeLocationMap.disabled=false;}
  });

  document.querySelectorAll(".ajax-form").forEach(form => form.addEventListener("submit", async event => {
    event.preventDefault(); const button = form.querySelector("button[type=submit]"); button.disabled = true;
    const values = {}; const data = new FormData(form);
    for (const [name, value] of data.entries()) {
      if (value instanceof File) continue;
      const match = name.match(/^hours\[(\d+)]\[(\w+)]$/);
      if (match) { values.hours ??= {}; values.hours[match[1]] ??= {}; values.hours[match[1]][match[2]] = value; }
      else values[name] = value;
    }
    form.querySelectorAll('input[type="checkbox"][name^="hours"]').forEach(input => {
      const match = input.name.match(/^hours\[(\d+)]\[(\w+)]$/); values.hours ??= {}; values.hours[match[1]] ??= {}; values.hours[match[1]][match[2]] = input.checked ? 1 : 0;
    });
    try {
      if (form.dataset.type === "receipt_cleanup" && !confirm("آیا از پاکسازی رسیدهای قدیمی اطمینان دارید؟ این عمل غیرقابل بازگشت است.")) { button.disabled = false; return; }
      let uploadResult = null;
      if (form.dataset.type === "payment" && logoInput?.files?.[0]) uploadResult = await uploadCardLogo(form, logoInput.files[0]);
      const result = await request(form.dataset.endpoint, { method:"POST", body:JSON.stringify({ type:form.dataset.type, values }) });
      toast(uploadResult ? `${result.message} لوگوی کارت نیز به‌روزرسانی شد.` : result.message);
      if (form.dataset.type === "password") form.reset();
      if (form.dataset.type === "sms") { ["sms_username","sms_api_key","sms_password"].forEach(name => { if(form.elements[name]) form.elements[name].value = ""; }); setTimeout(() => location.reload(),800); }
      if (result.reload || form.dataset.type === "receipt_cleanup") setTimeout(() => location.reload(), 800);
    } catch (error) { toast(error.message, "error"); }
    finally { button.disabled = false; }
  }));

  function confirmBackupAction(action) {
    const dialog = document.getElementById("backupActionDialog");
    if (!dialog?.showModal) return Promise.resolve("");
    document.getElementById("backupDialogTitle").textContent = action === "delete" ? "حذف فایل پشتیبان" : "بازیابی دیتابیس";
    document.getElementById("backupDialogMessage").textContent = action === "delete" ? "این فایل برای همیشه حذف می‌شود. رمز فعلی را وارد کنید." : "پیش از جایگزینی دیتابیس، یک نسخه ایمنی خودکار ساخته می‌شود. رمز فعلی را وارد کنید.";
    const password = document.getElementById("backupDialogPassword"); password.value = ""; dialog.returnValue = "cancel"; dialog.showModal(); password.focus();
    return new Promise(resolve => dialog.addEventListener("close", () => resolve(dialog.returnValue === "confirm" ? password.value : ""), { once:true }));
  }
  async function backupAction(action, file, button) {
    const password = await confirmBackupAction(action);
    if (!password) return;
    button.disabled = true;
    try {
      const result = await request("/admin/api/backup.php", { method:"POST", body:JSON.stringify({ action:action === "delete" ? "delete" : "restore_existing", file, current_password:password }) });
      toast(result.message);
      if (result.redirect) setTimeout(() => location.assign(result.redirect), 900); else setTimeout(() => location.reload(), 600);
    } catch (error) { toast(error.message, "error"); button.disabled = false; }
  }
  document.querySelectorAll(".backup-item").forEach(item => {
    item.querySelector(".restore-backup")?.addEventListener("click", event => backupAction("restore", item.dataset.backup, event.currentTarget));
    item.querySelector(".delete-backup")?.addEventListener("click", event => backupAction("delete", item.dataset.backup, event.currentTarget));
  });

  document.getElementById("uploadBackupForm")?.addEventListener("submit", async event => {
    event.preventDefault(); const file = document.getElementById("backupUploadInput").files?.[0]; const password = document.getElementById("backupUploadPassword").value; const button = event.submitter;
    if (!file || !password) return toast("فایل پشتیبان و رمز فعلی را کامل کنید.", "error");
    if (!confirm("فایل ابتدا اعتبارسنجی و سپس جایگزین دیتابیس فعلی شود؟ یک نسخه پیش از بازیابی خودکار ساخته می‌شود.")) return;
    button.disabled = true;
    try {
      const body = new FormData(); body.append("action", "upload_restore"); body.append("current_password", password); body.append("backup_file", file, file.name);
      const result = await multipart(event.currentTarget.dataset.endpoint, body); toast(result.message); setTimeout(() => location.assign(result.redirect), 900);
    } catch (error) { toast(error.message, "error"); button.disabled = false; }
  });

  window.addEventListener("beforeunload", () => objectUrls.forEach(url => URL.revokeObjectURL(url)));
})();

// Optional Melipayamak test uses the same authenticated service as real notification sends.
(() => {
  'use strict';
  const form = document.getElementById('smsTestForm');
  if (!form) return;
  const mode = form.elements.mode, result = document.getElementById('smsTestResult');
  const update = () => {
    const pattern = mode.value === 'pattern';
    form.querySelectorAll('[data-pattern-test]').forEach(el => { el.hidden = !pattern; });
    form.elements.body_id.required = pattern;
    form.querySelector('[data-sms-test-text-label]').textContent = pattern ? 'فقط مقدارهای پترن به ترتیب، جداشده با ;' : 'متن کامل پیامک';
  };
  mode.addEventListener('change', update); update();
  form.addEventListener('submit', async event => {
    event.preventDefault(); if (!form.reportValidity()) return;
    const button = form.querySelector('button[type="submit"]');button.disabled = true;
    const payload = Object.fromEntries(new FormData(form).entries()); payload.confirm_send = form.elements.confirm_send.checked;
    if (mode.value === 'normal') { delete payload.body_id; delete payload.expected_count; }
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    let received = false;
    result.textContent = 'در حال ارسال؛ تا دریافت نتیجه دوباره کلیک نکنید…';
    try {
      const response = await fetch(form.dataset.endpoint, { method: 'POST', headers: { 'Content-Type':'application/json', Accept:'application/json','X-CSRF-Token':csrf }, body:JSON.stringify(payload) });
      const data = await response.json(); received = true;
      result.textContent = (data.message || 'نتیجه تست قابل خواندن نیست.') + (data.log_id ? ` — لاگ ${data.log_id}` : '');
      if (data.uncertain) result.textContent += ' ارسال خودکار مجدد متوقف شد. پیش از تست تازه، پنل ملی‌پیامک را بررسی کنید.';
      if (data.log_id) { // A completed logical test needs an explicit new confirmation for any NEW send.
        const nonce = crypto.getRandomValues(new Uint8Array(16));
        form.elements.nonce.value = Array.from(nonce, n => n.toString(16).padStart(2,'0')).join('');
        form.elements.confirm_send.checked = false;
      }
    } catch (_) {
      // Retain nonce if HTTP outcome is unknown: repeating the same test cannot cause a second SMS.
      result.textContent = 'پاسخ درخواست مشخص نیست. ابتدا لاگ پیامک و پنل ملی‌پیامک را بررسی کنید؛ شناسه تست برای جلوگیری از ارسال تکراری حفظ شد.';
    } finally { button.disabled = false; }
  });
})();
