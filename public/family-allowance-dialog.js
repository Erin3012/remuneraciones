(() => {
  const dialog = document.getElementById('family-allowance-dialog');
  if (!dialog) return;

  dialog.querySelectorAll('[data-family-dialog-close]').forEach((button) => {
    button.addEventListener('click', () => dialog.close());
  });

  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  });

  if (dialog.dataset.autoOpen === '1') dialog.showModal();
})();
