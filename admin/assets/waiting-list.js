(() => {
  "use strict";
  const dialog = document.getElementById("waitingEditor");
  const form = document.getElementById("waitingEditorForm");
  if (!dialog || !form) return;
  const fields = {
    id: document.getElementById("waitingId"),
    customer_id: document.getElementById("waitingCustomer"),
    service_id: document.getElementById("waitingService"),
    date_from: document.getElementById("waitingDateFrom"),
    date_to: document.getElementById("waitingDateTo"),
    time_from: document.getElementById("waitingTimeFrom"),
    time_to: document.getElementById("waitingTimeTo")
  };

  function openEditor(data = null) {
    form.reset();
    fields.id.value = data?.id || 0;
    document.getElementById("waitingEditorTitle").textContent = data ? "ویرایش درخواست انتظار" : "افزودن درخواست انتظار";
    if (data) Object.entries(fields).forEach(([key, field]) => { if (key !== "id" && key in data) field.value = data[key] ?? ""; });
    dialog.showModal();
    fields.customer_id.focus();
  }

  document.querySelectorAll(".open-waiting-editor").forEach(button => button.addEventListener("click", () => openEditor()));
  document.querySelectorAll(".edit-waiting").forEach(button => button.addEventListener("click", () => {
    const encoded = button.closest("tr")?.dataset.waiting;
    if (!encoded) return;
    try { openEditor(JSON.parse(encoded)); }
    catch { AdminUI.toast("اطلاعات این درخواست قابل ویرایش نیست؛ صفحه را تازه‌سازی کنید.", "error"); }
  }));
  document.querySelectorAll("[data-close-waiting]").forEach(button => button.addEventListener("click", () => dialog.close()));
  document.querySelectorAll(".delete-waiting-form").forEach(deleteForm => deleteForm.addEventListener("submit", event => {
    if (!window.confirm("این درخواست برای همیشه از جدول لیست انتظار حذف شود؟ این عملیات در تاریخچه ثبت می‌شود.")) event.preventDefault();
  }));
  document.querySelectorAll(".inline-status-form select").forEach(select => {
    select.addEventListener("focus", () => { select.dataset.previous = select.value; });
    select.addEventListener("change", () => select.form.requestSubmit());
  });
  document.querySelectorAll(".inline-status-form").forEach(statusForm => statusForm.addEventListener("submit", event => {
    const select = statusForm.querySelector("select");
    if (!window.confirm(`وضعیت درخواست به «${select.options[select.selectedIndex].text}» تغییر کند؟`)) {
      event.preventDefault();
      if (select.dataset.previous) select.value = select.dataset.previous;
    }
  }));
})();
