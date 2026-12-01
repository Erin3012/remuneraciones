(() => {
  const dialog = document.getElementById('loan-entry-dialog');
  if (!dialog) return;

  document.querySelector('[data-loan-dialog-open]')?.addEventListener('click', () => dialog.showModal());
  dialog.querySelectorAll('[data-loan-dialog-close]').forEach((button) => {
    button.addEventListener('click', () => dialog.close());
  });
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  });

  const mode = dialog.querySelector('#loan-schedule-mode');
  if (!mode) return;
  const countField = dialog.querySelector('.loan-count-field');
  const amountField = dialog.querySelector('.loan-amount-field');
  const updateFields = () => {
    const byCount = mode.value === 'count';
    countField.hidden = !byCount;
    amountField.hidden = byCount;
    countField.querySelector('input').required = byCount;
    amountField.querySelector('input').required = !byCount;
  };
  mode.addEventListener('change', updateFields);
  updateFields();
})();
