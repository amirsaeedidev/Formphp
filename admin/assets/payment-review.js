(() => {
  "use strict";
  const dialog = document.getElementById("receiptReviewDialog");
  if (!dialog) return;
  const image = document.getElementById("receiptDialogImage");
  const note = document.getElementById("receiptReviewNote");
  const warning = document.getElementById("receiptCorrectionWarning");
  const statusLabels = { pending: "در انتظار بررسی", approved: "تأیید شده", rejected: "رد شده" };
  let activeRow = null;
  const rescheduleDialog = document.getElementById("paymentRescheduleDialog");
  const rescheduleForm = document.getElementById("paymentRescheduleForm");
  const rescheduleDate = document.getElementById("paymentRescheduleDate");
  const rescheduleTime = document.getElementById("paymentRescheduleTime");
  const rescheduleFeedback = document.getElementById("rescheduleFeedback");
  let rescheduleTarget = null;

  function setText(id, value) {
    const element = document.getElementById(id);
    if (element) element.textContent = value || "—";
  }

  function openReview(row, preferredStatus = "") {
    activeRow = row;
    const current = row.dataset.receiptStatus || "pending";
    const receiptId = row.dataset.receiptId;
    image.src = AdminUI.url(`/admin/receipt.php?id=${encodeURIComponent(receiptId)}`);
    image.alt = `تصویر بزرگ رسید ${row.dataset.tracking || "پرداخت"}`;
    setText("receiptDialogSubtitle", `کد نوبت ${row.dataset.tracking || "—"}`);
    setText("receiptCustomer", `${row.dataset.customer || "—"} · ${row.dataset.phone || "—"}`);
    setText("receiptAppointment", row.dataset.appointment);
    setText("receiptAmount", row.dataset.amount);
    setText("receiptCurrentStatus", statusLabels[current] || current);
    note.value = row.dataset.note || "";
    warning.hidden = current === "pending";
    dialog.querySelectorAll(".dialog-review").forEach(button => {
      const isCurrent = button.dataset.status === current;
      button.disabled = isCurrent;
      button.classList.toggle("is-current", isCurrent);
      button.classList.toggle("is-preferred", button.dataset.status === preferredStatus && !isCurrent);
    });
    dialog.showModal();
    if (preferredStatus) dialog.querySelector(`.dialog-review[data-status="${preferredStatus}"]:not(:disabled)`)?.focus();
  }

  async function updateAppointment(row, status) {
    const id = Number(row?.dataset.appointmentId || 0);
    if (!id) return AdminUI.toast("شناسه نوبت معتبر نیست.", "error");
    let reason = "";
    if (status === "rejected") {
      reason = window.prompt("علت رد درخواست را وارد کنید:", "")?.trim() || "";
      if (reason.length < 2) return AdminUI.toast("برای رد درخواست، علت را وارد کنید.", "error");
    }
    const message = status === "confirmed"
      ? "این نوبت تأیید و ثبت نهایی شود؟"
      : "این درخواست از لیست انتظار رد شود؟";
    if (!window.confirm(message)) return;
    const button = status === "confirmed" ? row.querySelector(".finalize-appointment") : row.querySelector(".reject-finalization");
    if (button) button.disabled = true;
    try {
      const result = await AdminUI.request("/admin/api/action.php", {
        method: "POST",
        body: JSON.stringify({ action: "appointment_status", appointment_id: id, status, reason })
      });
      AdminUI.toast(status === "confirmed" ? "نوبت مشتری با موفقیت ثبت نهایی شد." : (result.message || "درخواست رد شد."));
      setTimeout(() => location.reload(), 450);
    } catch (error) {
      AdminUI.toast(error.message, "error");
      if (button) button.disabled = false;
    }
  }

  async function openReschedule(row) {
    if (!rescheduleDialog) return;
    rescheduleTarget = {
      appointmentId: Number(row.dataset.appointmentId || 0),
      serviceId: Number(row.dataset.serviceId || 0),
      customer: row.dataset.customer || "مشتری",
      tracking: row.dataset.tracking || "—"
    };
    if (!rescheduleTarget.appointmentId || !rescheduleTarget.serviceId) return AdminUI.toast("اطلاعات نوبت برای تغییر زمان کامل نیست.", "error");
    document.getElementById("rescheduleSubtitle").textContent = `${rescheduleTarget.customer} · کد ${rescheduleTarget.tracking}`;
    rescheduleDate.innerHTML = '<option value="">در حال دریافت تاریخ‌ها…</option>';
    rescheduleTime.innerHTML = '<option value="">ابتدا تاریخ را انتخاب کنید</option>';
    rescheduleFeedback.textContent = "";
    rescheduleDialog.showModal();
    try {
      const config = await AdminUI.request("/admin/api/calendar.php?action=options");
      rescheduleDate.replaceChildren(...config.dates.map(date => {
        const option = document.createElement("option");
        option.value = date.iso;
        option.textContent = `${date.label} · ${date.jalali}`;
        return option;
      }));
      await loadRescheduleTimes();
    } catch (error) {
      rescheduleFeedback.textContent = error.message;
      rescheduleFeedback.classList.add("is-error");
    }
  }

  async function loadRescheduleTimes() {
    if (!rescheduleTarget || !rescheduleDate.value) return;
    rescheduleTime.disabled = true;
    rescheduleTime.innerHTML = '<option value="">در حال دریافت ظرفیت…</option>';
    rescheduleFeedback.textContent = "در حال بررسی ظرفیت واقعی…";
    rescheduleFeedback.classList.remove("is-error");
    try {
      const params = new URLSearchParams({ date: rescheduleDate.value, service_id: String(rescheduleTarget.serviceId) });
      const result = await AdminUI.request(`/api/slots.php?${params}`);
      const free = result.slots.filter(slot => slot.available);
      rescheduleTime.replaceChildren();
      if (!free.length) {
        const option = document.createElement("option");option.value="";option.textContent="ساعت آزادی وجود ندارد";rescheduleTime.append(option);
        rescheduleFeedback.textContent = "برای این تاریخ ظرفیت آزادی باقی نمانده است.";
      } else {
        free.forEach(slot => { const option=document.createElement("option");option.value=slot.time;option.textContent=`${slot.time} تا ${slot.end_time}`;rescheduleTime.append(option); });
        rescheduleFeedback.textContent = `${new Intl.NumberFormat("fa-IR").format(free.length)} ساعت آزاد پیدا شد.`;
      }
    } catch (error) {
      rescheduleTime.innerHTML = '<option value="">دریافت ساعت‌ها ناموفق بود</option>';
      rescheduleFeedback.textContent = error.message;
      rescheduleFeedback.classList.add("is-error");
    } finally { rescheduleTime.disabled = false; }
  }

  document.addEventListener("click", async event => {
    const finalize = event.target.closest(".finalize-appointment");
    if (finalize) { await updateAppointment(finalize.closest("tr"), "confirmed"); return; }
    const reject = event.target.closest(".reject-finalization");
    if (reject) { await updateAppointment(reject.closest("tr"), "rejected"); return; }
    const reschedule = event.target.closest(".reschedule-finalization");
    if (reschedule) { await openReschedule(reschedule.closest("tr")); return; }
    const direct = event.target.closest(".review-direct-payment");
    if (direct) {
      const row = direct.closest("tr[data-payment-id]");
      const status = direct.dataset.status;
      let reviewNote = "";
      if (status === "rejected") {
        reviewNote = window.prompt("علت رد پرداخت را وارد کنید:", "")?.trim() || "";
        if (reviewNote.length < 2) { AdminUI.toast("برای رد پرداخت، علت را وارد کنید.", "error"); return; }
      }
      if (!window.confirm(`وضعیت این پرداخت به «${statusLabels[status]}» تغییر کند؟ نوبت مرتبط نیز هماهنگ می‌شود.`)) return;
      direct.disabled = true;
      try {
        const result = await AdminUI.request("/admin/api/action.php", { method: "POST", body: JSON.stringify({ action: "payment_review", payment_id: Number(row.dataset.paymentId), status, note: reviewNote }) });
        AdminUI.toast(result.message); setTimeout(() => location.reload(), 500);
      } catch (error) { AdminUI.toast(error.message, "error"); direct.disabled = false; }
      return;
    }
    const opener = event.target.closest(".open-receipt, .review-payment");
    if (!opener) return;
    const row = opener.closest("tr[data-receipt-id]");
    if (!row?.dataset.receiptId) return;
    openReview(row, opener.classList.contains("review-payment") ? opener.dataset.status : "");
  });

  dialog.addEventListener("close", () => {
    image.removeAttribute("src");
    activeRow = null;
  });

  rescheduleDate?.addEventListener("change", () => loadRescheduleTimes());
  rescheduleDialog?.addEventListener("close", () => { rescheduleTarget=null;rescheduleFeedback.textContent="";rescheduleFeedback.classList.remove("is-error"); });
  rescheduleForm?.addEventListener("submit", async event => {
    event.preventDefault();
    if (!rescheduleTarget || !rescheduleDate.value || !rescheduleTime.value) return AdminUI.toast("تاریخ و ساعت آزاد را انتخاب کنید.", "error");
    const submit = document.getElementById("savePaymentReschedule");submit.disabled=true;const original=submit.textContent;submit.textContent="در حال ثبت…";
    try {
      const result = await AdminUI.request("/admin/api/action.php", { method:"POST", body:JSON.stringify({ action:"appointment_reschedule", appointment_id:rescheduleTarget.appointmentId, date:rescheduleDate.value, time:rescheduleTime.value }) });
      AdminUI.toast(result.message || "زمان نوبت تغییر کرد.");rescheduleDialog.close();setTimeout(()=>location.reload(),450);
    } catch (error) { AdminUI.toast(error.message,"error");submit.disabled=false;submit.textContent=original; }
  });

  dialog.querySelectorAll(".dialog-review").forEach(button => button.addEventListener("click", async () => {
    if (!activeRow) return;
    const targetStatus = button.dataset.status;
    const currentStatus = activeRow.dataset.receiptStatus || "pending";
    const reviewNote = note.value.trim();
    if (targetStatus === "rejected" && reviewNote.length < 2) {
      AdminUI.toast("برای رد رسید، علت یا توضیح بررسی را وارد کنید.", "error");
      note.focus();
      return;
    }
    if (currentStatus !== "pending" && currentStatus !== targetStatus) {
      const confirmed = window.confirm(`این رسید قبلاً «${statusLabels[currentStatus]}» شده است. با ثبت تصمیم تازه، وضعیت پرداخت و نوبت مرتبط نیز اصلاح می‌شود. ادامه می‌دهید؟`);
      if (!confirmed) return;
    } else if (!window.confirm(`آیا از «${statusLabels[targetStatus]}» کردن این رسید مطمئن هستید؟`)) {
      return;
    }
    const buttons = [...dialog.querySelectorAll(".dialog-review")];
    buttons.forEach(item => item.disabled = true);
    const originalText = button.textContent;
    button.textContent = "در حال ثبت…";
    try {
      const result = await AdminUI.request("/admin/api/action.php", {
        method: "POST",
        body: JSON.stringify({ action: "receipt_review", receipt_id: Number(activeRow.dataset.receiptId), status: targetStatus, note: reviewNote })
      });
      AdminUI.toast(result.message || "وضعیت رسید و تراکنش به‌روزرسانی شد.");
      dialog.close();
      setTimeout(() => location.reload(), 500);
    } catch (error) {
      AdminUI.toast(error.message || "ثبت تصمیم انجام نشد.", "error");
      button.textContent = originalText;
      buttons.forEach(item => { item.disabled = item.dataset.status === currentStatus; });
    }
  }));
})();
