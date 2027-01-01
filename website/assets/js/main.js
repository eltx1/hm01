(() => {
  const year = document.getElementById("year");
  if (year) year.textContent = new Date().getFullYear();

  // Example inputs stay local. The calculation is independent of the publisher ledger.
  const calculator = document.querySelector("[data-calculator]");
  if (calculator) {
    const earnings = calculator.querySelector("#revenue");
    const impressions = calculator.querySelector("#impressions");
    const result = calculator.querySelector("output");
    const dollars = new Intl.NumberFormat("en-US", { style: "currency", currency: "USD", maximumFractionDigits: 4 });
    calculator.hidden = false;
    calculator.addEventListener("input", () => {
      if (!earnings.validity.valid || !impressions.validity.valid) {
        result.value = "Check the amounts. Use nonnegative earnings and a whole number of impressions above zero.";
      } else if (!earnings.value || !impressions.value) {
        result.value = "Enter both values to calculate eCPM.";
      } else {
        const rate = earnings.valueAsNumber * 1000 / impressions.valueAsNumber;
        result.value = "Your eCPM is " + (rate > 0 && rate < .0001 ? "under $0.0001" : dollars.format(rate)) + ".";
      }
    });
  }

  if (navigator.clipboard?.writeText) {
    for (const button of document.querySelectorAll("[data-copy]")) {
      button.hidden = false;
      const prompt = button.closest(".prompt");
      const status = prompt.querySelector(".copy-status");
      button.addEventListener("click", async () => {
        try {
          await navigator.clipboard.writeText(prompt.querySelector("blockquote").textContent);
          status.textContent = "Prompt copied.";
        } catch {
          status.textContent = "Select the prompt text above and copy it manually.";
        }
      });
    }
  }
})();
