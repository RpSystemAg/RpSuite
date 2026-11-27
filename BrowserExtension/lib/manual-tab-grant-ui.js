// Approval is only possible through Chrome's native context menu.
const button = document.getElementById("approveActiveTabButton");
const output = document.getElementById("approveActiveTabStatus");
button?.addEventListener("click", () => {
  if (output) output.textContent =
    "Clic destro sulla pagina da autorizzare, poi RpSuite: autorizza questa scheda. " +
    "Esegui il collegamento entro 60 secondi.";
});
