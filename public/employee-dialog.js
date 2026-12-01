document.addEventListener('DOMContentLoaded', function () {
  const afpCatalog = Array.isArray(window.mrAfpCatalog) ? window.mrAfpCatalog.map(value => String(value).trim()).filter(Boolean) : [];
  const addAfpOptions = (select, selected = '') => {
    const names = [...afpCatalog];
    if (selected && !names.includes(selected)) names.push(selected);
    const placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = 'Seleccionar AFP';
    select.append(placeholder);
    names.forEach(name => {
      const option = document.createElement('option');
      option.value = name;
      option.textContent = name + (afpCatalog.includes(name) ? '' : ' (valor actual)');
      select.append(option);
    });
    select.value = selected;
  };

  let openButton = document.querySelector('[data-worker-dialog-open]');
  if (!openButton) {
    const legacyLink = document.querySelector('a[href*="page=employees"][href*="new=1"]');
    if (legacyLink) {
      openButton = document.createElement('button');
      openButton.type = 'button';
      openButton.className = 'button primary';
      openButton.textContent = 'Agregar trabajador';
      legacyLink.replaceWith(openButton);
      const lastRow = document.querySelector('.employee-grid tbody tr:last-child');
      if (lastRow && Array.from(lastRow.querySelectorAll('input')).every(input => !input.value)) lastRow.remove();
    }
  }
  if (!openButton) return;

  const stylesheet = document.createElement('link');
  stylesheet.rel = 'stylesheet';
  stylesheet.href = 'employee-dialog.css?v=20261030-3';
  document.head.append(stylesheet);

  const dialog = document.createElement('dialog');
  dialog.className = 'entry-dialog worker-entry-dialog';
  dialog.setAttribute('aria-labelledby', 'worker-dialog-title');
  dialog.innerHTML = `
    <section class="card">
      <div class="head">
        <div><p class="eyebrow">BASE DE TRABAJADORES</p><h2 id="worker-dialog-title">Agregar trabajador</h2></div>
        <button type="button" class="secondary" data-worker-dialog-close aria-label="Cerrar formulario">Cerrar</button>
      </div>
      <p class="muted">Completa los datos de identificación y remuneración. Los campos marcados con * son obligatorios.</p>
      <form method="post" action="?page=employee-save" class="worker-entry-form">
        <div class="worker-entry-fields">
          <label>RUT *<input name="rut" autocomplete="off" placeholder="12.345.678-9" required></label>
          <label>Nombre completo *<input name="full_name" autocomplete="name" required></label>
          <label>Fecha de ingreso<input name="hire_date" type="date"></label>
          <label>Cargo<input name="position" placeholder="Cargo"></label>
          <label>Sueldo base *<input name="base_salary" type="number" min="0" step="1" inputmode="numeric" required></label>
          <label>Tipo de contrato<select name="contract_type"><option>Indefinido</option><option>Plazo Fijo</option><option>Obra o Faena</option></select></label>
          <label>Gratificación<select name="gratification_type"><option>Art.50</option><option>Garantizada</option></select></label>
          <label>Institución de salud<select name="health_institution"><option>Fonasa</option><option>Isapre</option></select></label>
          <label>Plan Isapre (UF)<input name="isapre_plan_uf" type="number" min="0" step="0.0001" inputmode="decimal"></label>
          <label>AFP<select name="afp"></select></label>
          <label>Colación mensual<input name="meal_allowance" type="number" min="0" step="1" inputmode="numeric"></label>
          <label>Movilización mensual<input name="transport_allowance" type="number" min="0" step="1" inputmode="numeric"></label>
          <label>Cargas familiares<input name="family_loads" type="number" min="0" step="1" value="0" inputmode="numeric"></label>
          <label>Comuna<input name="commune"></label>
          <label>Región<input name="region"></label>
          <label>Tasa mutual<input name="mutual_rate" type="number" min="0" step="0.00001" inputmode="decimal"></label>
        </div>
        <label class="worker-afp-check"><input type="checkbox" name="contributes_afp" checked> Cotiza AFP</label>
        <div class="form-actions"><button type="button" class="secondary" data-worker-dialog-close>Cancelar</button><button type="submit" class="primary">Guardar trabajador</button></div>
      </form>
    </section>`;
  document.body.append(dialog);
  addAfpOptions(dialog.querySelector('select[name="afp"]'));

  const close = () => dialog.close();
  openButton.addEventListener('click', () => dialog.showModal());
  dialog.querySelectorAll('[data-worker-dialog-close]').forEach(button => button.addEventListener('click', close));
  dialog.addEventListener('click', event => {
    if (event.target === dialog) close();
  });

  const grid = document.querySelector('.employee-grid');
  const gridForm = document.querySelector('#employees-grid-form');
  if (!grid || !gridForm || !grid.tHead || !grid.tBodies[0]) return;

  grid.querySelectorAll('input[name="afp[]"]').forEach(input => {
    const select = document.createElement('select');
    select.name = input.name;
    select.setAttribute('aria-label', 'AFP');
    addAfpOptions(select, input.value.trim());
    input.replaceWith(select);
  });

  const header = grid.tHead.rows[0];
  const editHeader = document.createElement('th');
  editHeader.textContent = 'Editar';
  header.insertBefore(editHeader, header.firstElementChild);
  const saveActions = gridForm.querySelector('.form-actions');
  if (saveActions) saveActions.hidden = true;

  const editDialog = document.createElement('dialog');
  editDialog.className = 'entry-dialog worker-edit-dialog';
  editDialog.setAttribute('aria-labelledby', 'worker-edit-dialog-title');
  editDialog.innerHTML = `
    <section class="card">
      <div class="head worker-edit-heading">
        <div><p class="eyebrow">BASE DE TRABAJADORES</p><h2 id="worker-edit-dialog-title">Editar trabajador</h2></div>
        <button type="button" class="secondary" data-worker-edit-close aria-label="Cerrar edición">Cerrar</button>
      </div>
      <p class="muted">Modifica los datos y guarda. El RUT se mantiene como identificador de la ficha.</p>
      <div class="worker-entry-fields" data-worker-edit-fields></div>
      <div class="form-actions"><button type="button" class="secondary" data-worker-edit-close>Cancelar</button><button type="button" class="primary" data-worker-edit-save>Guardar cambios</button></div>
    </section>`;
  document.body.append(editDialog);

  const valueFor = control => {
    if (control.tagName === 'SELECT') return control.options[control.selectedIndex]?.textContent.trim() || '—';
    if (control.type === 'date' && control.value) {
      const parts = control.value.split('-');
      return parts.length === 3 ? parts.reverse().join('/') : control.value;
    }
    if (control.type === 'checkbox') return control.checked ? 'Sí' : 'No';
    if (control.value === '') return '—';
    if (control.type === 'number') return Number(control.value).toLocaleString('es-CL', { maximumFractionDigits: 4 });
    return control.value;
  };

  const rows = Array.from(grid.tBodies[0].rows);
  let currentBindings = [];
  rows.forEach(row => {
    const originalCells = Array.from(row.cells);
    const controls = originalCells.map(cell => cell.querySelector('input,select')).filter(Boolean);
    if (!controls.length) return;

    const editCell = row.insertCell(0);
    const editButton = document.createElement('button');
    editButton.type = 'button';
    editButton.className = 'button secondary worker-row-edit';
    editButton.textContent = 'Editar';
    const employeeName = row.cells[2]?.querySelector('input')?.value || 'trabajador';
    editButton.setAttribute('aria-label', 'Editar ficha de ' + employeeName);
    editCell.append(editButton);

    controls.forEach(control => {
      const display = document.createElement('span');
      display.className = 'worker-grid-value';
      display.textContent = valueFor(control);
      const cell = control.closest('td');
      if (cell) cell.insertBefore(display, control);
      control.hidden = true;
      control.tabIndex = -1;
    });

    editButton.addEventListener('click', () => {
      const fields = editDialog.querySelector('[data-worker-edit-fields]');
      fields.replaceChildren();
      const bindings = [];
      const rowControls = originalCells.map(cell => cell.querySelector('input,select')).filter(Boolean);
      const offset = header.cells.length - originalCells.length;
      rowControls.forEach(control => {
        const originalCell = control.closest('td');
        const columnIndex = originalCells.indexOf(originalCell);
        const labelText = header.cells[columnIndex + offset]?.textContent.trim() || 'Dato';
        const label = document.createElement('label');
        label.textContent = labelText;
        const clone = control.cloneNode(true);
        clone.hidden = false;
        clone.removeAttribute('name');
        clone.removeAttribute('form');
        clone.id = 'worker-edit-field-' + columnIndex;
        clone.setAttribute('aria-label', labelText);
        if (control.tagName === 'SELECT') clone.selectedIndex = control.selectedIndex;
        else if (control.type === 'checkbox') clone.checked = control.checked;
        else clone.value = control.value;
        if (control.name === 'rut[]') {
          clone.readOnly = true;
          clone.title = 'El RUT identifica esta ficha y no se modifica desde aquí.';
        }
        label.append(clone);
        fields.append(label);
        bindings.push({ control, clone });
      });
      currentBindings = bindings;

      const title = editDialog.querySelector('#worker-edit-dialog-title');
      title.textContent = 'Editar trabajador: ' + employeeName;
      editDialog.dataset.row = String(rows.indexOf(row));
      editDialog.showModal();
    });
  });

  function displayFor(control) {
    return control.closest('td')?.querySelector('.worker-grid-value');
  }

  editDialog.querySelectorAll('[data-worker-edit-close]').forEach(button => button.addEventListener('click', () => editDialog.close()));
  editDialog.querySelector('[data-worker-edit-save]').addEventListener('click', () => {
    currentBindings.forEach(({ control, clone }) => {
      if (control.type === 'checkbox') control.checked = clone.checked;
      else if (control.tagName === 'SELECT') control.selectedIndex = clone.selectedIndex;
      else control.value = clone.value;
      const display = displayFor(control);
      if (display) display.textContent = valueFor(control);
    });
    gridForm.requestSubmit();
  });
  editDialog.addEventListener('click', event => {
    if (event.target === editDialog) editDialog.close();
  });
});
