(() => {
  "use strict";
  const UI = window.AdminUI;
  if (!UI) return;
  const $ = id => document.getElementById(id);
  const fa = value => new Intl.NumberFormat("fa-IR", { useGrouping: false }).format(Number(value || 0));
  const esc = value => String(value ?? "").replace(/[&<>'"]/g, char => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", "'": "&#39;", '"': "&quot;" })[char]);
  const state = {
    jy: Number(document.body.dataset.jy), jm: Number(document.body.dataset.jm),
    today: document.body.dataset.today, weekly: null, month: null, day: null,
    selectedDate: document.body.dataset.selectedDate || document.body.dataset.today, selectedTimes: new Set(), busy: false
  };
  const statusLabels = { available: "آزاد", blocked: "بسته مدیر", reserved: "رزرو شده", past: "گذشته" };

  function icon(name) {
    const paths = {
      calendar: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/>',
      check: '<path d="m5 12 4 4L19 6"/><circle cx="12" cy="12" r="9"/>',
      lock: '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
      done: '<path d="m4 12 4 4 5-6"/><path d="m11 14 2 2 7-9"/>'
    };
    return `<svg viewBox="0 0 24 24" aria-hidden="true">${paths[name] || paths.calendar}</svg>`;
  }

  async function api(query = {}) {
    const params = new URLSearchParams(query);
    return UI.request(`/admin/api/schedule.php?${params}`);
  }

  function setBusy(button, busy, label = "در حال انجام…") {
    if (!button) return;
    if (busy) {
      button.dataset.originalHtml = button.innerHTML;
      button.disabled = true;
      button.innerHTML = `<span class="button-spinner" aria-hidden="true"></span><span>${label}</span>`;
    } else {
      button.disabled = false;
      if (button.dataset.originalHtml) button.innerHTML = button.dataset.originalHtml;
      delete button.dataset.originalHtml;
    }
  }

  function confirmAction(message, details = []) {
    const dialog = $("scheduleConfirm");
    if (!dialog?.showModal) return Promise.resolve(window.confirm(message));
    $("confirmMessage").textContent = message;
    const detailBox = $("confirmDetails");
    if (details.length) {
      detailBox.hidden = false;
      detailBox.innerHTML = details.slice(0, 12).map(item => {
        const date = item.date ? `${esc(item.date)} · ` : "";
        const time = item.time ? `${esc(item.time)} · ` : "";
        const code = item.tracking_code ? `کد ${esc(item.tracking_code)}` : "رزرو موجود";
        return `<div>${date}${time}${code}</div>`;
      }).join("");
    } else { detailBox.hidden = true; detailBox.innerHTML = ""; }
    dialog.returnValue = "cancel";
    dialog.showModal();
    return new Promise(resolve => dialog.addEventListener("close", () => resolve(dialog.returnValue === "confirm"), { once: true }));
  }

  async function mutate(payload, button, busyLabel = "در حال ذخیره…") {
    if (state.busy) return null;
    state.busy = true; setBusy(button, true, busyLabel);
    try {
      try {
        return await UI.request("/admin/api/schedule.php", { method: "POST", body: JSON.stringify(payload) });
      } catch (error) {
        if (error.status === 409 && error.data?.requires_confirmation) {
          const accepted = await confirmAction(error.data.message, error.data.affected || []);
          if (!accepted) return null;
          return await UI.request("/admin/api/schedule.php", { method: "POST", body: JSON.stringify({ ...payload, confirm_existing: true }) });
        }
        throw error;
      }
    } finally { state.busy = false; setBusy(button, false); }
  }

  function renderSummary(overview) {
    const cards = $("scheduleSummary").querySelectorAll(".summary-card");
    const values = [
      [overview.today_bookings, "ثبت‌شده در این تاریخ"], [overview.available_slots, "قابل رزرو از اکنون"],
      [overview.closed_slots, "مسدود در برنامه"], [overview.completed_bookings, "با وضعیت انجام‌شده"]
    ];
    cards.forEach((card, index) => {
      card.classList.remove("is-loading");
      card.querySelector(".summary-icon").innerHTML = icon(card.querySelector(".summary-icon").dataset.icon);
      card.querySelector("strong").textContent = fa(values[index][0]);
      card.querySelector("p").textContent = values[index][1];
    });
  }

  function minutes(time) {
    if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(time || "")) return NaN;
    const [hour, minute] = time.split(":").map(Number); return hour * 60 + minute;
  }
  function slotCount(start, end, interval) {
    const diff = minutes(end) - minutes(start), step = Number(interval);
    if (!(diff > 0) || !(step > 0)) return 0;
    return Math.ceil(diff / step);
  }

  function readDayCard(card) {
    const mode = card.querySelector(".day-mode").value;
    const shifts = [{ start: card.querySelector(".day-start").value, end: card.querySelector(".day-end").value }];
    if (mode === "split") shifts.push({ start: card.querySelector(".day-second-start").value, end: card.querySelector(".day-second-end").value });
    return { active: card.querySelector(".day-active").checked, mode, shifts, interval: card.querySelector(".day-interval").value };
  }

  function renderWeekly(weekly) {
    state.weekly = weekly;
    $("defaultStart").value = weekly.defaults.start;
    $("defaultEnd").value = weekly.defaults.end;
    $("defaultInterval").value = weekly.defaults.interval;
    $("advanceDays").value = weekly.defaults.advance_days;
    $("publicBookingDays").value = weekly.defaults.public_booking_days;
    $("weeklyDays").innerHTML = weekly.days.map(day => `
      <article class="weekday-card ${day.active ? "" : "is-disabled"}" data-day="${day.day}">
        <div class="weekday-card-head"><div class="weekday-name"><strong>${esc(day.name)}</strong><small>${day.active ? (day.mode === "split" ? "فعال · دو بازه" : "فعال · یکسره") : "غیرفعال"}</small></div>
          <label class="day-toggle" aria-label="فعال‌سازی ${esc(day.name)}"><input class="day-active" type="checkbox" ${day.active ? "checked" : ""}><span></span></label></div>
        <label class="schedule-mode-field"><span>نوع ساعت کاری</span><select class="day-mode"><option value="single" ${day.mode === "split" ? "" : "selected"}>یکسره</option><option value="split" ${day.mode === "split" ? "selected" : ""}>دو بازه با زمان استراحت</option></select></label>
        <div class="weekday-fields">
          <div class="shift-group"><b>بازه اول</b><div class="shift-time-pair"><div class="compact-field"><label>از ساعت</label><input class="day-start" type="time" value="${esc(day.start)}" required></div><div class="compact-field"><label>تا ساعت</label><input class="day-end" type="time" value="${esc(day.end)}" required></div></div></div>
          <div class="shift-group second-shift" ${day.mode === "split" ? "" : "hidden"}><b>بازه دوم</b><div class="shift-time-pair"><div class="compact-field"><label>از ساعت</label><input class="day-second-start" type="time" value="${esc(day.second_start || "14:00")}" required></div><div class="compact-field"><label>تا ساعت</label><input class="day-second-end" type="time" value="${esc(day.second_end || "20:00")}" required></div></div></div>
          <div class="compact-field interval-field"><label>فاصله شروع نوبت‌ها (دقیقه)</label><input class="day-interval" type="number" min="5" max="720" step="5" inputmode="numeric" value="${day.interval}"></div>
        </div>
        <div class="slot-count"><strong>${fa(day.slot_count)}</strong><span>${day.active ? "نوبت قابل تولید در بازه‌ها" : "بدون نوبت عمومی"}</span></div>
      </article>`).join("");
    updateCopyTargets();
  }

  function updateWeekCard(card) {
    const day = readDayCard(card), split = day.mode === "split";
    card.classList.toggle("is-disabled", !day.active);
    card.querySelector(".second-shift").hidden = !split;
    card.querySelector(".weekday-name small").textContent = day.active ? (split ? "فعال · دو بازه" : "فعال · یکسره") : "غیرفعال";
    let count = 0;
    if (day.active) day.shifts.forEach(shift => { count += slotCount(shift.start, shift.end, day.interval); });
    card.querySelector(".slot-count strong").textContent = fa(count);
    card.querySelector(".slot-count span").textContent = day.active ? "نوبت قابل تولید در بازه‌ها" : "بدون نوبت عمومی";
  }

  function validateDay(day) {
    const validTime = value => /^([01]\d|2[0-3]):[0-5]\d$/.test(value || "");
    if (Number(day.interval) < 5 || Number(day.interval) > 720) return false;
    if (day.shifts.some(shift => !validTime(shift.start) || !validTime(shift.end) || minutes(shift.start) >= minutes(shift.end))) return false;
    return day.shifts.length < 2 || minutes(day.shifts[0].end) <= minutes(day.shifts[1].start);
  }

  function collectWeekly() {
    const days = {};
    document.querySelectorAll(".weekday-card").forEach(card => { days[card.dataset.day] = readDayCard(card); });
    const schedule = {
      days, default_start: $("defaultStart").value, default_end: $("defaultEnd").value,
      default_interval: $("defaultInterval").value, advance_days: $("advanceDays").value,
      public_booking_days: $("publicBookingDays").value
    };
    if (Object.values(days).some(day => !validateDay(day))) throw new Error("بازه‌های کاری باید معتبر، مرتب و بدون هم‌پوشانی باشند.");
    if (minutes(schedule.default_start) >= minutes(schedule.default_end) || Number(schedule.default_interval) < 5 || Number(schedule.default_interval) > 720) throw new Error("تنظیمات پیش‌فرض معتبر نیست.");
    if (Number(schedule.advance_days) < 2 || Number(schedule.advance_days) > 365) throw new Error("افق مدیریت باید بین ۲ تا ۳۶۵ روز باشد.");
    if (Number(schedule.public_booking_days) < 3 || Number(schedule.public_booking_days) > 10) throw new Error("تعداد روزهای فرم رزرو باید بین ۳ تا ۱۰ روز باشد.");
    return schedule;
  }

  function renderMonth(month) {
    state.month = month; state.jy = month.jy; state.jm = month.jm;
    $("scheduleMonthLabel").textContent = month.label;
    const labels = { open: "باز", reserved: "رزرو", blocked: "بسته محدود", closed: "تعطیل" };
    const spacers = Array.from({ length: month.first_offset }, () => '<span class="calendar-spacer" aria-hidden="true"></span>').join("");
    $("scheduleCalendarGrid").innerHTML = spacers + month.days.map(day => {
      const selected = day.iso === state.selectedDate;
      const stateText = day.appointment_count > 0 ? `${fa(day.appointment_count)} رزرو${day.status === "closed" ? " · بسته" : ""}` : labels[day.status];
      return `<button type="button" class="schedule-day ${day.is_today ? "is-today" : ""} ${day.is_past ? "is-past" : ""} ${selected ? "is-selected" : ""}" data-date="${day.iso}" data-status="${day.status}" aria-label="${fa(day.day)} ${esc(month.month_name)}، ${esc(stateText)}"><span class="schedule-day-number">${fa(day.day)}</span><span class="schedule-day-state">${esc(stateText)}</span></button>`;
    }).join("");
  }

  function renderDay(day) {
    state.day = day; state.selectedDate = day.iso; state.selectedTimes.clear();
    document.querySelectorAll(".schedule-day").forEach(element => element.classList.toggle("is-selected", element.dataset.date === day.iso));
    $("selectedDateSource").textContent = day.source_label;
    $("selectedDateLabel").textContent = day.jalali.label;
    $("selectedDateMeta").textContent = day.closed ? (day.explicitly_closed ? "این تاریخ به‌صورت اختصاصی بسته است." : "در برنامه هفتگی ساعت فعالی ندارد.") : `${fa(day.stats.total)} شروع زمانی در این روز`;
    const dayButton = $("toggleDayClosed");
    dayButton.disabled = !day.within_mutation_window;
    dayButton.textContent = day.explicitly_closed ? "بازکردن روز" : "بستن کامل روز";
    dayButton.classList.toggle("is-open", day.explicitly_closed);
    history.replaceState(null, "", `${location.pathname}?date=${encodeURIComponent(day.iso)}#bookingCalendar`);

    const shift = day.override?.start ? { shift_start: day.override.start, shift_end: day.override.end, slot_interval_minutes: day.override.interval } : (day.effective_shifts[0] || {
      shift_start: state.weekly?.defaults.start || "09:00", shift_end: state.weekly?.defaults.end || "22:00", slot_interval_minutes: state.weekly?.defaults.interval || 60
    });
    const mutable = day.within_mutation_window;
    const override = `
      <section class="override-box"><div class="override-title"><strong>ساعات موقت همین تاریخ</strong><span>${day.override ? "استثنا فعال است" : "اختیاری"}</span></div>
        <div class="override-fields"><div class="override-field"><label>شروع</label><input id="overrideStart" type="time" value="${esc(shift.shift_start)}" ${mutable ? "" : "disabled"}></div>
        <div class="override-field"><label>پایان</label><input id="overrideEnd" type="time" value="${esc(shift.shift_end)}" ${mutable ? "" : "disabled"}></div>
        <div class="override-field"><label>فاصله (دقیقه)</label><input id="overrideInterval" type="number" min="5" max="720" step="5" value="${Number(shift.slot_interval_minutes)}" inputmode="numeric" ${mutable ? "" : "disabled"}></div></div>
        <div class="override-actions"><button id="saveDateOverride" class="soft-action" type="button" ${mutable ? "" : "disabled"}>ذخیره ساعات موقت</button>${day.override ? `<button id="resetDateOverride" class="outline-action" type="button" ${mutable ? "" : "disabled"}>بازگشت به برنامه هفتگی</button>` : ""}</div>
      </section>`;
    const customRows = (day.custom_blocks || []).map(block => `<div class="custom-block-row"><span><strong>${esc(block.start)} تا ${esc(block.end)}</strong><small>${esc(block.reason || "بازه بسته مدیر")}</small></span><button class="outline-action unblock-custom-range" type="button" data-block-id="${Number(block.id)}" ${mutable ? "" : "disabled"}>بازکردن بازه</button></div>`).join("");
    const customRange = `<section class="custom-range-box"><div class="override-title"><strong>بستن ساعت‌های دلخواه همین روز</strong><span>${customRows ? `${fa((day.custom_blocks || []).length)} بازه فعال` : "بدون بازه بسته"}</span></div><p>هر بازه دلخواه را جدا از ساعات هفتگی ببندید؛ رزرو موجود حذف نمی‌شود.</p><div class="custom-range-form"><label>از ساعت<input id="customBlockStart" type="time" value="12:00" ${mutable && !day.explicitly_closed ? "" : "disabled"}></label><label>تا ساعت<input id="customBlockEnd" type="time" value="13:00" ${mutable && !day.explicitly_closed ? "" : "disabled"}></label><button id="saveCustomRange" class="danger-outline" type="button" ${mutable && !day.explicitly_closed ? "" : "disabled"}>بستن این بازه</button></div>${customRows ? `<div class="custom-block-list">${customRows}</div>` : '<div class="custom-block-empty">هنوز ساعت دلخواهی برای این تاریخ بسته نشده است.</div>'}</section>`;
    const closedNote = day.explicitly_closed ? `<div class="date-closed-note"><svg viewBox="0 0 24 24"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg><span>روز بسته است. رزروهای موجود حفظ شده‌اند و رزرو عمومی جدید پذیرفته نمی‌شود.</span></div>` : "";
    const noHours = !day.effective_shifts.length ? `<div class="no-hours-note"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/></svg><span>برای این روز ساعت هفتگی فعالی وجود ندارد. می‌توانید ساعات موقت تعریف کنید.</span></div>` : "";
    const stats = `<div class="date-state-strip"><div class="date-stat"><small>کل ساعت‌ها</small><strong>${fa(day.stats.total)}</strong></div><div class="date-stat"><small>آزاد</small><strong>${fa(day.stats.available)}</strong></div><div class="date-stat"><small>بسته</small><strong>${fa(day.stats.blocked)}</strong></div><div class="date-stat"><small>رزرو</small><strong>${fa(day.stats.reserved)}</strong></div></div>`;
    const slots = day.slots.length ? `
      <div class="slot-toolbar"><span id="selectedSlotsCount">۰ ساعت انتخاب شده</span><button id="selectAllSlots" class="soft-action" type="button" ${mutable && !day.explicitly_closed ? "" : "disabled"}>انتخاب قابل‌مدیریت</button><button id="blockSelectedSlots" class="danger-outline" type="button" disabled>بستن</button><button id="unblockSelectedSlots" class="outline-action" type="button" disabled>بازکردن</button></div>
      <div class="slots-list">${day.slots.map(slot => {
        const detail = slot.has_reservation ? `${esc(slot.appointments[0]?.customer_name || "رزرو موجود")}${slot.is_blocked ? " · هم‌زمان مسدود" : ""}` : slot.off_grid ? "رزرو خارج از الگوی فعلی" : `${esc(slot.time)} تا ${esc(slot.end_time)}`;
        const disabled = !mutable || slot.is_past || day.explicitly_closed;
        return `<label class="slot-card ${slot.is_past ? "is-past" : ""}" data-status="${slot.status}"><input class="slot-check" type="checkbox" value="${esc(slot.time)}" ${disabled ? "disabled" : ""}><span class="slot-time"><strong>${esc(slot.time)}</strong><small>${detail}</small></span><span class="slot-status">${statusLabels[slot.status]}</span>${slot.off_grid ? '<span class="off-grid-note">این رزرو پس از تغییر برنامه حفظ شده است.</span>' : ""}</label>`;
      }).join("")}</div>` : "";
    const bottom = `<div class="date-bottom-actions"><button id="copyDateNextWeek" class="outline-action" type="button" ${mutable ? "" : "disabled"}>اعمال برنامه روی هفته بعد</button><a class="soft-action" href="${UI.url(`/admin/calendar.php?date=${encodeURIComponent(day.iso)}`)}" style="display:grid;place-items:center">مشاهده نوبت‌های روز</a></div>`;
    $("dateEditorBody").innerHTML = stats + closedNote + override + customRange + noHours + slots + bottom;
    bindDayActions();
  }

  function updateSelectedSlots() {
    const checks = [...document.querySelectorAll(".slot-check:checked")];
    state.selectedTimes = new Set(checks.map(input => input.value));
    const count = state.selectedTimes.size;
    if ($("selectedSlotsCount")) $("selectedSlotsCount").textContent = `${fa(count)} ساعت انتخاب شده`;
    [$("blockSelectedSlots"), $("unblockSelectedSlots")].forEach(button => { if (button) button.disabled = count === 0; });
  }

  function bindDayActions() {
    document.querySelectorAll(".slot-check").forEach(input => input.addEventListener("change", updateSelectedSlots));
    $("selectAllSlots")?.addEventListener("click", () => {
      const enabled = [...document.querySelectorAll(".slot-check:not(:disabled)")];
      const shouldCheck = enabled.some(input => !input.checked); enabled.forEach(input => { input.checked = shouldCheck; }); updateSelectedSlots();
    });
    $("blockSelectedSlots")?.addEventListener("click", event => runSlotMutation("block_slots", event.currentTarget));
    $("unblockSelectedSlots")?.addEventListener("click", event => runSlotMutation("unblock_slots", event.currentTarget));
    $("saveDateOverride")?.addEventListener("click", event => saveDateOverride(event.currentTarget));
    $("resetDateOverride")?.addEventListener("click", async event => {
      const accepted = await confirmAction("استثنای این تاریخ حذف شود و دوباره از برنامه هفتگی استفاده کند؟"); if (!accepted) return;
      await runDateMutation({ action: "reset_date_override", date: state.selectedDate }, event.currentTarget);
    });
    $("saveCustomRange")?.addEventListener("click", async event => {
      const start=$("customBlockStart")?.value||"",end=$("customBlockEnd")?.value||"";
      if(!Number.isFinite(minutes(start))||!Number.isFinite(minutes(end))||minutes(start)>=minutes(end))return UI.toast("شروع و پایان بازه دلخواه معتبر نیست.","error");
      await runDateMutation({action:"block_range",date:state.selectedDate,start,end},event.currentTarget);
    });
    document.querySelectorAll(".unblock-custom-range").forEach(button=>button.addEventListener("click",async event=>{
      const accepted=await confirmAction("این بازه دوباره برای رزرو عمومی باز شود؟");if(!accepted)return;
      await runDateMutation({action:"unblock_range",date:state.selectedDate,block_id:Number(event.currentTarget.dataset.blockId)},event.currentTarget);
    }));
    $("copyDateNextWeek")?.addEventListener("click", async event => {
      const accepted = await confirmAction("برنامه این تاریخ روی همان روز در هفته بعد اعمال شود؟ رزروهای موجود مقصد حذف نمی‌شوند."); if (!accepted) return;
      await runDateMutation({ action: "copy_date_next_week", date: state.selectedDate }, event.currentTarget);
    });
  }

  async function runSlotMutation(action, button) {
    if (!state.selectedTimes.size) return;
    try {
      const response = await mutate({ action, date: state.selectedDate, times: [...state.selectedTimes] }, button, action === "block_slots" ? "در حال بستن…" : "در حال بازکردن…");
      if (!response) return; UI.toast(response.message, "success"); renderDay(response.day); await refreshMonthAndOverview();
    } catch (error) { UI.toast(error.message, "error"); }
  }

  async function saveDateOverride(button) {
    const start = $("overrideStart").value, end = $("overrideEnd").value, interval = $("overrideInterval").value;
    if (minutes(start) >= minutes(end) || Number(interval) < 5 || Number(interval) > 720) return UI.toast("ساعت موقت یا فاصله شروع معتبر نیست.", "error");
    await runDateMutation({ action: "save_date_override", date: state.selectedDate, start, end, interval }, button);
  }

  async function runDateMutation(payload, button) {
    try {
      const response = await mutate(payload, button);
      if (!response) return; UI.toast(response.message, "success");
      if (response.day) renderDay(response.day); else await loadDay(state.selectedDate);
      await refreshMonthAndOverview();
    } catch (error) { UI.toast(error.message, "error"); }
  }

  async function refreshMonthAndOverview() {
    const [monthData, overviewData] = await Promise.all([api({ action: "month", jy: state.jy, jm: state.jm }), api({ action: "overview" })]);
    renderMonth(monthData.month); renderSummary(overviewData.overview);
  }

  async function loadDay(date) {
    state.selectedDate = date;
    $("dateEditorBody").innerHTML = '<div class="schedule-loading"><span></span><p>در حال دریافت برنامه روز…</p></div>';
    try { const response = await api({ action: "day", date }); renderDay(response.day); }
    catch (error) { $("dateEditorBody").innerHTML = `<div class="schedule-error"><strong>دریافت برنامه روز ممکن نشد</strong><p>${esc(error.message)}</p><button class="outline-action" type="button" id="retryDay">تلاش دوباره</button></div>`; $("retryDay")?.addEventListener("click", () => loadDay(date)); }
  }

  async function loadMonth() {
    $("scheduleCalendarGrid").innerHTML = '<div class="schedule-loading"><span></span><p>در حال دریافت تقویم…</p></div>';
    try { const response = await api({ action: "month", jy: state.jy, jm: state.jm }); renderMonth(response.month); }
    catch (error) { $("scheduleCalendarGrid").innerHTML = `<div class="schedule-error"><strong>تقویم دریافت نشد</strong><p>${esc(error.message)}</p><button id="retryMonth" class="outline-action" type="button">تلاش دوباره</button></div>`; $("retryMonth")?.addEventListener("click", loadMonth); }
  }

  function moveMonth(delta) {
    state.jm += delta;
    if (state.jm > 12) { state.jm = 1; state.jy += 1; }
    if (state.jm < 1) { state.jm = 12; state.jy -= 1; }
    loadMonth();
  }

  function updateCopyTargets() {
    const source = Number($("copySource").value);
    $("copyTargets").querySelectorAll("input").forEach(input => { input.disabled = Number(input.value) === source; if (input.disabled) input.checked = false; });
    const selected = $("copyTargets").querySelectorAll("input:checked").length;
    if ($("copyTargetSummary")) $("copyTargetSummary").textContent = selected ? `${fa(selected)} روز مقصد انتخاب شده` : "روز مقصد را انتخاب کنید";
    if ($("copyWeekly")) $("copyWeekly").disabled = selected === 0;
  }

  $("weeklyDays").addEventListener("input", event => { const card = event.target.closest(".weekday-card"); if (card) updateWeekCard(card); });
  $("applyDefaults").addEventListener("click", () => {
    const start = $("defaultStart").value, end = $("defaultEnd").value, interval = $("defaultInterval").value;
    if (minutes(start) >= minutes(end) || Number(interval) < 5 || Number(interval) > 720) return UI.toast("مقادیر پیش‌فرض معتبر نیست.", "error");
    document.querySelectorAll(".weekday-card").forEach(card => { if (!card.querySelector(".day-active").checked) return; card.querySelector(".day-start").value = start; card.querySelector(".day-end").value = end; card.querySelector(".day-interval").value = interval; updateWeekCard(card); });
    UI.toast("مقادیر روی روزهای فعال قرار گرفت؛ برای ثبت، برنامه را ذخیره کنید.", "success");
  });
  $("saveWeekly").addEventListener("click", async event => {
    try {
      const response = await mutate({ action: "save_weekly", schedule: collectWeekly() }, event.currentTarget);
      if (!response) return; renderWeekly(response.weekly); UI.toast(response.message, "success");
      if (state.selectedDate) await loadDay(state.selectedDate); await refreshMonthAndOverview();
    } catch (error) { UI.toast(error.message, "error"); }
  });
  $("copySource").addEventListener("change", updateCopyTargets);
  $("copyTargets").addEventListener("change", updateCopyTargets);
  $("selectAllCopyTargets")?.addEventListener("click", () => { $("copyTargets").querySelectorAll("input:not(:disabled)").forEach(input => { input.checked = true; }); updateCopyTargets(); });
  $("clearCopyTargets")?.addEventListener("click", () => { $("copyTargets").querySelectorAll("input").forEach(input => { input.checked = false; }); updateCopyTargets(); });
  $("copyWeekly").addEventListener("click", async event => {
    const source = Number($("copySource").value), targets = [...$("copyTargets").querySelectorAll("input:checked")].map(input => Number(input.value));
    if (!targets.length) return UI.toast("حداقل یک روز مقصد انتخاب کنید.", "error");
    const accepted = await confirmAction(`برنامه ${state.weekly?.days[source]?.name || "روز مبدأ"} روی ${fa(targets.length)} روز انتخابی کپی شود؟`); if (!accepted) return;
    const sourceCard = document.querySelector(`.weekday-card[data-day="${source}"]`);
    if (!sourceCard) return UI.toast("اطلاعات روز مبدأ پیدا نشد.", "error");
    const sourceSchedule = readDayCard(sourceCard);
    if (!validateDay(sourceSchedule)) return UI.toast("ابتدا بازه‌های روز مبدأ را کامل و بدون هم‌پوشانی وارد کنید.", "error");
    try { const response = await mutate({ action: "copy_weekly", source_day: source, target_days: targets, source_schedule: sourceSchedule }, event.currentTarget, "در حال کپی…"); if (!response) return; renderWeekly(response.weekly); UI.toast(response.message, "success"); if (state.selectedDate) await loadDay(state.selectedDate); await refreshMonthAndOverview(); }
    catch (error) { UI.toast(error.message, "error"); }
  });
  $("scheduleCalendarGrid").addEventListener("click", event => { const day = event.target.closest(".schedule-day"); if (day) loadDay(day.dataset.date); });
  $("scheduleNextMonth").addEventListener("click", () => moveMonth(1));
  $("schedulePrevMonth").addEventListener("click", () => moveMonth(-1));
  $("scheduleToday").addEventListener("click", async () => { state.jy = Number(document.body.dataset.todayJy); state.jm = Number(document.body.dataset.todayJm); state.selectedDate = state.today; await loadMonth(); await loadDay(state.today); });
  $("toggleDayClosed").addEventListener("click", async event => {
    if (!state.day) return;
    const opening = state.day.explicitly_closed;
    const accepted = await confirmAction(opening ? "این تاریخ دوباره بر اساس ساعات ذخیره‌شده باز شود؟" : "این تاریخ کامل بسته شود؟ رزروهای موجود حذف یا لغو نخواهند شد.");
    if (!accepted) return;
    await runDateMutation({ action: opening ? "open_day" : "close_day", date: state.day.iso }, event.currentTarget);
  });

  async function initial() {
    document.querySelectorAll(".summary-icon").forEach(element => { element.innerHTML = icon(element.dataset.icon); });
    try {
      const data = await api({ action: "initial", jy: state.jy, jm: state.jm, date: state.selectedDate });
      renderWeekly(data.weekly); renderMonth(data.month); renderSummary(data.overview); renderDay(data.selected_day);
    } catch (error) {
      UI.toast(error.message, "error");
      $("weeklyDays").innerHTML = `<div class="schedule-error"><strong>برنامه هفتگی دریافت نشد</strong><p>${esc(error.message)}</p><button class="outline-action" type="button" onclick="location.reload()">بارگذاری دوباره</button></div>`;
      $("scheduleCalendarGrid").innerHTML = `<div class="schedule-error"><strong>تقویم در دسترس نیست</strong><p>صفحه را دوباره بارگذاری کنید.</p></div>`;
    }
  }
  initial();
})();
