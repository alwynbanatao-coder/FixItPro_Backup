(() => {
  const initializeSettlementForms = () => {
    document.querySelectorAll('form[data-settlement-form]').forEach((form) => {
      const settlementType = form.querySelector('[name="settlement_type"]');
      const amount = form.querySelector('[name="settlement_amount"]');
      const notes = form.querySelector('[name="reason"]');
      const amountHelp = form.querySelector('[data-settlement-amount-help]');
      const notesHelp = form.querySelector('[data-settlement-notes-help]');

      if (!settlementType || !amount || !notes || !amountHelp || !notesHelp) {
        return;
      }

      const quoteTotal = form.dataset.quoteTotal;
      const fullNote = form.dataset.fullNote;
      let previousType = settlementType.value;

      const updateSettlementType = () => {
        const isFull = settlementType.value === 'full';

        if (isFull) {
          amount.value = quoteTotal;
          amount.readOnly = true;
          notes.required = false;
          amountHelp.hidden = false;
          notesHelp.hidden = false;
        } else {
          if (previousType === 'full') {
            amount.value = '';
          }
          amount.readOnly = false;
          notes.required = true;
          amountHelp.hidden = true;
          notesHelp.hidden = true;
          if (previousType !== settlementType.value) {
            amount.focus();
          }
        }

        previousType = settlementType.value;
      };

      settlementType.addEventListener('change', updateSettlementType);
      form.addEventListener('submit', () => {
        if (settlementType.value === 'full' && notes.value.trim() === '') {
          notes.value = fullNote;
        }
      });

      updateSettlementType();
    });
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initializeSettlementForms, { once: true });
  } else {
    initializeSettlementForms();
  }
})();
