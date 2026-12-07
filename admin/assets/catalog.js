(() => {
  "use strict";
  if (document.body.dataset.page !== "catalog") return;
  const { request, toast } = AdminUI;
  const modal = document.getElementById("actionModal");
  const content = document.getElementById("modalContent");
  const esc = value => String(value ?? "").replace(/[&<>'"]/g, char => ({ "&":"&amp;", "<":"&lt;", ">":"&gt;", "'":"&#39;", '"':"&quot;" })[char]);
  const close = () => { modal.hidden = true; };
  document.querySelectorAll("[data-close-modal]").forEach(element => element.addEventListener("click", close));

  // Ready-made durations; "custom" keeps any other value the service already has.
  const DURATION_PRESETS = [
    { value:30, label:"۳۰ دقیقه (نیم‌ساعت)" },
    { value:60, label:"۶۰ دقیقه (یک ساعت)" },
    { value:90, label:"۹۰ دقیقه (یک و نیم ساعت)" },
    { value:120, label:"۱۲۰ دقیقه (دو ساعت)" },
  ];
  const MAX_TIME_RANGES = 6;
  const fa = value => String(value ?? "").replace(/\d/g, digit => "۰۱۲۳۴۵۶۷۸۹"[Number(digit)]);
  const isClock = value => /^([01]\d|2[0-3]):[0-5]\d$/.test(String(value ?? "").trim());
  const toMinutes = value => Number(value.slice(0, 2)) * 60 + Number(value.slice(3, 5));

  function durationOptions(minutes) {
    const current = Number(minutes) > 0 ? Number(minutes) : 60;
    const known = DURATION_PRESETS.some(preset => preset.value === current);
    const options = DURATION_PRESETS.map(preset => `<option value="${preset.value}" ${current === preset.value ? "selected" : ""}>${preset.label}</option>`);
    options.push(`<option value="custom" ${known ? "" : "selected"}>مدت دلخواه…</option>`);
    return options.join("");
  }

  function rangeRow(range = {}, index = 0) {
    return `
      <div class="time-range-row" data-range-row>
        <div class="time-range-inputs">
          <span class="time-range-label">بازه ${fa(index + 1)}</span>
          <input type="time" class="range-start" name="range_start[]" step="900" dir="ltr" value="${esc(range.start || "")}" aria-label="ساعت شروع بازه ${fa(index + 1)}">
          <span class="time-range-sep">تا</span>
          <input type="time" class="range-end" name="range_end[]" step="900" dir="ltr" value="${esc(range.end || "")}" aria-label="ساعت پایان بازه ${fa(index + 1)}">
        </div>
        <button class="mini-button danger remove-range" type="button" data-remove-range>حذف بازه</button>
      </div>`;
  }

  function open(item = {}) {
    const pricingMode = item.pricing_mode === "call" ? "call" : "fixed";
    const ranges = Array.isArray(item.allowed_time_ranges) ? item.allowed_time_ranges.filter(range => range && range.start && range.end) : [];
    const restricted = ranges.length > 0;
    content.innerHTML = `
      <h2 class="modal-title">${item.id ? "ویرایش خدمت" : "افزودن خدمت"}</h2>
      <p class="modal-subtitle">خدمت می‌تواند قیمت ثابت داشته باشد یا با برچسب «برای هماهنگی تماس بگیرید» بدون بیعانه نمایش داده شود. مدت خدمت و محدودیت ساعتی، ساعت‌های آزاد فرم رزرو را می‌سازند.</p>
      <form id="catalogForm" class="form-grid">
        <input type="hidden" name="id" value="${item.id || ""}">
        <div class="form-field wide"><label>نام خدمت</label><input name="name" required maxlength="100" value="${esc(item.name || "")}"></div>
        <div class="form-field"><label>نوع قیمت‌گذاری</label><select name="pricing_mode" id="servicePricingMode"><option value="fixed" ${pricingMode === "fixed" ? "selected" : ""}>قیمت ثابت</option><option value="call" ${pricingMode === "call" ? "selected" : ""}>برای هماهنگی تماس بگیرید</option></select></div>
        <div class="form-field" id="servicePriceField"><label>قیمت (تومان)</label><input name="price_toman" type="number" min="0" value="${item.price_toman ?? ""}"></div>
        <div class="form-field" id="serviceDepositField"><label>درصد بیعانه</label><input name="deposit_percent" type="number" min="0" max="100" placeholder="خالی = پیش‌فرض" value="${item.deposit_percent ?? ""}"></div>
        <div class="form-field"><label for="serviceDurationPreset">مدت خدمت</label><select id="serviceDurationPreset">${durationOptions(item.duration_minutes)}</select></div>
        <div class="form-field" id="serviceDurationCustomField"><label for="serviceDurationCustom">مدت دلخواه (دقیقه)</label><input id="serviceDurationCustom" name="duration_minutes" type="number" min="5" max="720" step="5" required value="${item.duration_minutes || 60}"></div>
        <div class="form-field"><label>بافر بعد از نوبت (دقیقه)</label><input name="buffer_minutes" type="number" min="0" max="180" step="5" value="${item.buffer_minutes || 0}"></div>
        <div class="form-field wide"><p class="field-note" id="serviceDurationNote"></p></div>
        <div class="form-field wide">
          <div class="time-restriction-box">
            <label class="checkbox-row" for="serviceTimeRestricted">
              <input id="serviceTimeRestricted" name="time_restriction_enabled" type="checkbox" value="1" ${restricted ? "checked" : ""}>
              <span><strong>این خدمت محدود به ساعات خاصی است</strong><small>اگر فعال نشود، خدمت در تمام ساعات کاری قابل رزرو است.</small></span>
            </label>
            <div id="serviceTimeRanges" class="time-range-list" ${restricted ? "" : "hidden"}>
              <div id="timeRangeRows"></div>
              <div class="time-range-actions">
                <button class="mini-button" id="addTimeRange" type="button">افزودن بازه ساعتی</button>
                <small>حداکثر ${fa(MAX_TIME_RANGES)} بازه؛ ساعت شروع باید قبل از ساعت پایان باشد (فرمت HH:MM).</small>
              </div>
              <p class="field-note" id="timeRangePreview"></p>
            </div>
          </div>
        </div>
        <div class="form-field wide"><label>توضیحات</label><textarea name="description" maxlength="1000">${esc(item.description || "")}</textarea></div>
        <div class="form-field"><label>وضعیت</label><select name="active"><option value="1" ${item.active === 0 ? "" : "selected"}>فعال</option><option value="0" ${item.active === 0 ? "selected" : ""}>غیرفعال</option></select></div>
        <div class="form-field wide"><button class="form-submit" type="submit">ذخیره خدمت</button></div>
      </form>`;
    const form = document.getElementById("catalogForm");
    const mode = document.getElementById("servicePricingMode");
    const priceField = document.getElementById("servicePriceField");
    const depositField = document.getElementById("serviceDepositField");
    const syncPricing = () => {
      const call = mode.value === "call";
      priceField.hidden = call;
      depositField.hidden = call;
      priceField.querySelector("input").required = !call;
      if (call) {
        priceField.querySelector("input").value = "0";
        depositField.querySelector("input").value = "0";
      }
    };
    mode.addEventListener("change", syncPricing);
    syncPricing();

    // --- duration: ready-made presets plus manual entry ---------------------
    const preset = document.getElementById("serviceDurationPreset");
    const durationCustomField = document.getElementById("serviceDurationCustomField");
    const durationInput = document.getElementById("serviceDurationCustom");
    const durationNote = document.getElementById("serviceDurationNote");
    const syncDuration = () => {
      durationCustomField.hidden = preset.value !== "custom";
      const minutes = Number(durationInput.value) || 0;
      const label = minutes >= 60 && minutes % 60 === 0 ? `${fa(minutes / 60)} ساعت` : `${fa(minutes)} دقیقه`;
      durationNote.textContent = minutes > 0
        ? `هر نوبت ${label} طول می‌کشد؛ اگر محدودیت ساعتی فعال شود، ساعت‌های آزاد با گام ${fa(minutes)} دقیقه ساخته می‌شوند و در غیر این صورت با گام تعریف‌شده در شیفت کاری (به‌علاوه بافر خدمت).`
        : "مدت خدمت باید بین ۵ تا ۷۲۰ دقیقه باشد.";
    };
    preset.addEventListener("change", () => {
      if (preset.value !== "custom") durationInput.value = preset.value;
      syncDuration();
    });
    durationInput.addEventListener("input", () => {
      const match = DURATION_PRESETS.find(entry => entry.value === Number(durationInput.value));
      preset.value = match ? String(match.value) : "custom";
      syncDuration();
    });
    syncDuration();

    // --- per-service daily time restriction ---------------------------------
    const restrictedToggle = document.getElementById("serviceTimeRestricted");
    const rangeBox = document.getElementById("serviceTimeRanges");
    const rowsWrap = document.getElementById("timeRangeRows");
    const addButton = document.getElementById("addTimeRange");
    const preview = document.getElementById("timeRangePreview");
    const rowCount = () => rowsWrap.querySelectorAll("[data-range-row]").length;
    const renumber = () => {
      rowsWrap.querySelectorAll("[data-range-row]").forEach((row, index) => {
        row.querySelector(".time-range-label").textContent = `بازه ${fa(index + 1)}`;
        row.querySelector(".range-start").setAttribute("aria-label", `ساعت شروع بازه ${fa(index + 1)}`);
        row.querySelector(".range-end").setAttribute("aria-label", `ساعت پایان بازه ${fa(index + 1)}`);
      });
      addButton.disabled = rowCount() >= MAX_TIME_RANGES;
    };
    const collectRanges = () => [...rowsWrap.querySelectorAll("[data-range-row]")].map(row => ({
      start: row.querySelector(".range-start").value.trim(),
      end: row.querySelector(".range-end").value.trim(),
    }));
    const syncRanges = () => {
      const valid = collectRanges().filter(range => isClock(range.start) && isClock(range.end) && toMinutes(range.start) < toMinutes(range.end));
      preview.textContent = !restrictedToggle.checked ? "" : (valid.length
        ? `این خدمت فقط بین ${valid.map(range => `${range.start} تا ${range.end}`).join(" و ")} قابل رزرو است و بقیه ساعت‌های کاری بسته نمایش داده می‌شوند.`
        : "هنوز بازه معتبری وارد نشده است؛ ساعت شروع باید قبل از ساعت پایان باشد.");
    };
    const addRow = (range = {}) => {
      if (rowCount() >= MAX_TIME_RANGES) { toast(`حداکثر ${fa(MAX_TIME_RANGES)} بازه ساعتی مجاز است.`, "error"); return null; }
      rowsWrap.insertAdjacentHTML("beforeend", rangeRow(range, rowCount()));
      const row = rowsWrap.lastElementChild;
      row.querySelector("[data-remove-range]").addEventListener("click", () => { row.remove(); renumber(); syncRanges(); });
      row.querySelectorAll("input[type=time]").forEach(input => input.addEventListener("change", syncRanges));
      renumber();
      syncRanges();
      return row;
    };
    const syncRestriction = () => {
      rangeBox.hidden = !restrictedToggle.checked;
      if (restrictedToggle.checked && !rowCount()) addRow({ start:"10:00", end:"14:00" });
      syncRanges();
    };
    restrictedToggle.addEventListener("change", syncRestriction);
    addButton.addEventListener("click", () => addRow());
    ranges.forEach(range => addRow(range));
    syncRestriction();

    form.addEventListener("submit", async event => {
      event.preventDefault();
      const button = event.currentTarget.querySelector("button[type=submit]");
      const values = Object.fromEntries(new FormData(event.currentTarget).entries());
      const rawRanges = collectRanges();
      if (restrictedToggle.checked) {
        if (!rawRanges.length) { toast("حداقل یک بازه ساعتی وارد کنید.", "error"); return; }
        if (rawRanges.some(range => !range.start || !range.end)) { toast("ساعت شروع و پایان هر بازه را کامل وارد کنید.", "error"); return; }
        if (rawRanges.some(range => !isClock(range.start) || !isClock(range.end))) { toast("ساعت شروع و پایان هر بازه باید با فرمت HH:MM و معتبر باشد.", "error"); return; }
        if (rawRanges.some(range => toMinutes(range.start) >= toMinutes(range.end))) { toast("ساعت شروع باید قبل از ساعت پایان باشد.", "error"); return; }
      }
      const payload = {
        action: "save",
        ...values,
        time_restriction_enabled: restrictedToggle.checked ? 1 : 0,
        allowed_time_ranges: restrictedToggle.checked ? rawRanges : [],
      };
      delete payload["range_start[]"];
      delete payload["range_end[]"];
      button.disabled = true;
      try {
        const result = await request("/admin/api/catalog.php", { method:"POST", body:JSON.stringify(payload) });
        toast(result.message);
        setTimeout(() => location.reload(), 400);
      } catch (error) {
        toast(error.message, "error");
        button.disabled = false;
      }
    });
    modal.hidden = false;
  }

  document.getElementById("newService")?.addEventListener("click", () => open());
  document.querySelectorAll(".edit-service").forEach(button => button.addEventListener("click", () => open(JSON.parse(button.dataset.item))));
  document.querySelectorAll(".delete-item").forEach(button => button.addEventListener("click", async () => {
    if (!confirm("این خدمت غیرفعال و به‌صورت منطقی حذف شود؟ نوبت‌های قبلی حفظ می‌شوند.")) return;
    try {
      const result = await request("/admin/api/catalog.php", { method:"POST", body:JSON.stringify({ action:"delete", id:button.dataset.id }) });
      toast(result.message);
      setTimeout(() => location.reload(), 400);
    } catch (error) { toast(error.message, "error"); }
  }));
  if (new URLSearchParams(location.search).get("action") === "service") open();
})();
