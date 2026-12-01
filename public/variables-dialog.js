document.addEventListener('DOMContentLoaded', function () {
  const table = document.querySelector('.excel-wrap table.excel-grid');
  if (!table) return;

  document.querySelector('.head')?.remove();
  document.querySelector('.excel-toolbar')?.remove();

  const stylesheet = document.createElement('link');
  stylesheet.rel = 'stylesheet';
  stylesheet.href = 'variables-dialog.css';
  document.head.append(stylesheet);

  const saveGridButton = document.querySelector('[form="excel-grid-form"]');
  if (saveGridButton) saveGridButton.hidden = true;
  const toolbar = document.querySelector('.excel-toolbar');
  if (toolbar) toolbar.innerHTML = '<strong>Consulta del período:</strong><span>Los importes de esta tabla son de solo lectura.</span><span class="muted">Usa “Editar mes” en la fila del trabajador para ingresar o modificar sus variables.</span>';
  const headerRow = table.tHead && table.tHead.rows[0];
  if (!headerRow) return;
  const actionHeader = document.createElement('th');
  actionHeader.textContent = 'Acción';
  headerRow.insertBefore(actionHeader, headerRow.firstElementChild);

  const dialog = document.createElement('dialog');
  dialog.className = 'entry-dialog variables-entry-dialog';
  dialog.setAttribute('aria-labelledby', 'variables-dialog-title');
  document.body.append(dialog);

  Array.from(table.tBodies[0].rows).forEach(function (row) {
    const workerName = row.cells[1] ? row.cells[1].textContent.trim() : 'Trabajador';
    const workerId = row.querySelector('input[name="worker_ids[]"]');
    const actionCell = row.insertCell(0);
    const editButton = document.createElement('button');
    editButton.type = 'button';
    editButton.className = 'button primary variables-edit-button';
    editButton.textContent = document.body.classList.contains('period-locked') ? 'Período cerrado' : 'Editar mes';
    editButton.setAttribute('aria-label', 'Editar variables mensuales de ' + workerName);

    const editableInputs = Array.from(row.querySelectorAll('input[form="excel-grid-form"][type="number"]'));
    const locked = document.body.classList.contains('period-locked') || editableInputs.some(input => input.disabled);
    if (locked) {
      editButton.disabled = true;
      editButton.title = 'El período está cerrado y no admite modificaciones.';
    }

    editableInputs.forEach(function (input) {
      const display = document.createElement('span');
      display.className = 'variables-readonly-value';
      const value = input.value.trim();
      display.textContent = value === '' ? 'Según ficha' : '$' + Number(value).toLocaleString('es-CL', { maximumFractionDigits: 0 });
      display.title = input.getAttribute('aria-label') || '';
      const cell = input.closest('td');
      if (cell) {
        cell.classList.remove('excel-input');
        cell.classList.add('variables-readonly-cell');
      }
      input.replaceWith(display);
    });

    editButton.addEventListener('click', function () {
      if (!workerId) return;
      dialog.replaceChildren();
      const card = document.createElement('section');
      card.className = 'card';
      const heading = document.createElement('div');
      heading.className = 'head';
      heading.innerHTML = '<div><p class="eyebrow">VARIABLES Y CÁLCULOS · ' + escapeHtml(document.querySelector('.head .muted strong')?.textContent || '') + '</p><h2 id="variables-dialog-title">' + escapeHtml(workerName) + '</h2></div>';
      const closeTop = document.createElement('button');
      closeTop.type = 'button';
      closeTop.className = 'secondary';
      closeTop.textContent = 'Cerrar';
      closeTop.setAttribute('data-variables-close', '');
      closeTop.setAttribute('aria-label', 'Cerrar formulario de ' + workerName);
      heading.append(closeTop);

      const intro = document.createElement('p');
      intro.className = 'muted';
      intro.textContent = 'Edita los datos manuales de este trabajador para el período seleccionado. Los campos automáticos se administran en sus módulos.';

      const form = document.createElement('form');
      form.method = 'post';
      form.action = '?page=variables-save';
      form.className = 'variables-entry-form';
      const periodId = document.querySelector('#excel-grid-form input[name="period_id"]');
      const period = document.querySelector('#excel-grid-form input[name="period"]');
      [periodId, period].forEach(function (source) {
        if (!source) return;
        const hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = source.name;
        hidden.value = source.value;
        form.append(hidden);
      });
      const workerInput = document.createElement('input');
      workerInput.type = 'hidden';
      workerInput.name = 'worker_ids[]';
      workerInput.value = workerId.value;
      form.append(workerInput);

      const fields = document.createElement('div');
      fields.className = 'variables-entry-fields';
      editableInputs.forEach(function (source) {
        const input = source.cloneNode(true);
        input.removeAttribute('form');
        input.disabled = false;
        const field = document.createElement('label');
        const label = source.getAttribute('aria-label') || source.name.split('[')[0];
        field.append(document.createTextNode(label.replace(new RegExp('\\s+' + escapeRegExp(workerName) + '$'), '')));
        field.append(input);
        if (source.placeholder === 'Usar ficha') {
          const note = document.createElement('small');
          note.className = 'muted';
          note.textContent = 'Déjalo vacío para usar el monto registrado en la ficha del trabajador; ingresa 0 para no pagar este concepto este mes.';
          field.append(note);
        }
        fields.append(field);
      });
      form.append(fields);

      const actions = document.createElement('div');
      actions.className = 'form-actions';
      const cancel = document.createElement('button');
      cancel.type = 'button';
      cancel.className = 'secondary';
      cancel.textContent = 'Cancelar';
      cancel.setAttribute('data-variables-close', '');
      const submit = document.createElement('button');
      submit.type = 'submit';
      submit.className = 'primary';
      submit.textContent = 'Guardar variables';
      actions.append(cancel, submit);
      form.append(actions);
      card.append(heading, intro, form);
      dialog.append(card);
      dialog.querySelectorAll('[data-variables-close]').forEach(button => button.addEventListener('click', () => dialog.close()));
      dialog.showModal();
    });
    actionCell.append(editButton);
  });

  dialog.addEventListener('click', event => {
    if (event.target === dialog) dialog.close();
  });

  function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, character => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[character]));
  }
  function escapeRegExp(value) {
    return String(value).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  }
});
