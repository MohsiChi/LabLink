"use strict";

document.addEventListener("change", (event) => {
  const condition = event.target;
  if (!condition.matches("[data-return-condition]")) return;
  const reason = condition.form.querySelector("[name=reason]");
  reason.required = condition.value === "DAMAGED";
  reason.closest("label").hidden = !reason.required;
});
