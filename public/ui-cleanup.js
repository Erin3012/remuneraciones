document.addEventListener('DOMContentLoaded', function () {
  var page = document.body.className;
  var remove = function (selector) {
    document.querySelectorAll(selector).forEach(function (element) {
      element.remove();
    });
  };

  if (page.indexOf('page-variables-grid') !== -1) {
    remove('.head, .excel-toolbar');
    var tableCard = document.querySelector('.excel-wrap');
    var next = tableCard && tableCard.nextElementSibling;
    while (next && next.matches('section.card')) {
      var current = next;
      next = next.nextElementSibling;
      current.remove();
    }
  }

  if (page.indexOf('page-employees') !== -1) {
    remove('main > .head > div:first-child');
  }

  if (page.indexOf('page-shift-planning') !== -1) {
    remove('main > .attendance-heading > div:first-child');
  }

  if (page.indexOf('page-attendance ') !== -1 || page.endsWith('page-attendance')) {
    remove('.attendance-heading, .attendance-metrics');

    var attendanceForm = document.querySelector('.attendance-novelty-form');
    var noveltyList = document.querySelector('.attendance-novelty-list');
    var listHeading = noveltyList && noveltyList.querySelector('.attendance-section-heading');
    if (attendanceForm && noveltyList && listHeading) {
      var stylesheet = document.createElement('link');
      stylesheet.rel = 'stylesheet';
      stylesheet.href = 'attendance-dialog.css?v=20261029';
      document.head.append(stylesheet);

      var dialog = document.createElement('dialog');
      dialog.className = 'entry-dialog attendance-entry-dialog';
      dialog.setAttribute('aria-label', 'Registrar novedad de asistencia');
      document.body.append(dialog);
      dialog.append(attendanceForm);

      var closeButton = document.createElement('button');
      closeButton.type = 'button';
      closeButton.className = 'secondary attendance-dialog-close';
      closeButton.textContent = 'Cerrar';
      closeButton.setAttribute('data-entry-close', '');
      attendanceForm.querySelector('.attendance-section-heading')?.append(closeButton);
      closeButton.addEventListener('click', function () { dialog.close(); });

      var openButton = document.createElement('button');
      openButton.type = 'button';
      openButton.className = 'button primary';
      openButton.textContent = 'Ingresar novedad';
      var disabledInputs = attendanceForm.querySelector('form button[type="submit"]:disabled, select:disabled, input:not([type="date"]):disabled');
      var noWorker = !document.querySelector('.attendance-worker-picker select')?.value;
      openButton.disabled = Boolean(disabledInputs || noWorker);
      if (disabledInputs) openButton.title = 'El día o período está bloqueado.';
      if (noWorker) openButton.title = 'Primero selecciona un trabajador.';
      listHeading.append(openButton);
      openButton.addEventListener('click', function () { dialog.showModal(); });

      dialog.addEventListener('click', function (event) {
        if (event.target === dialog) dialog.close();
      });
      if (new URLSearchParams(window.location.search).has('work_date')) dialog.showModal();
    }
  }

  if (page.indexOf('page-attendance-summary') !== -1) {
    remove('.attendance-heading, .attendance-metrics');
  }

  if (page.indexOf('page-medical-leaves') !== -1) {
    remove('.attendance-heading > div:first-child');
    remove('.medical-leave-actions a[href*="page=attendance"]');
  }

  if (page.indexOf('page-vacations') !== -1) {
    remove('.attendance-heading-actions');
    var vacationForm = document.querySelector('.vacation-form');
    var vacationTable = document.querySelector('.vacation-table');
    var recordsCard = vacationTable && vacationTable.closest('section.card');
    if (vacationForm && recordsCard) {
      var dialog = document.createElement('dialog');
      dialog.className = 'entry-dialog vacation-entry-dialog';
      dialog.setAttribute('aria-label', 'Registrar vacaciones');
      document.body.append(dialog);
      dialog.append(vacationForm);

      var actions = vacationForm.querySelector('.form-actions');
      if (actions) {
        var cancelButton = document.createElement('button');
        cancelButton.type = 'button';
        cancelButton.className = 'secondary';
        cancelButton.textContent = 'Cancelar';
        cancelButton.setAttribute('data-vacation-close', '');
        actions.prepend(cancelButton);
        cancelButton.addEventListener('click', function () { dialog.close(); });
      }

      var title = recordsCard.querySelector('h2');
      var description = title && title.nextElementSibling;
      var heading = document.createElement('div');
      heading.className = 'vacation-list-heading';
      if (title) heading.append(title);
      if (description && description.matches('p')) heading.append(description);

      var openButton = document.createElement('button');
      openButton.type = 'button';
      openButton.className = 'button primary';
      openButton.textContent = 'Ingresar nuevo período';
      heading.append(openButton);
      recordsCard.insertBefore(heading, recordsCard.firstChild);
      openButton.addEventListener('click', function () { dialog.showModal(); });

      dialog.addEventListener('click', function (event) {
        if (event.target === dialog) dialog.close();
      });
      var query = new URLSearchParams(window.location.search);
      if (query.has('edit') || (query.has('start_date') && query.has('end_date'))) dialog.showModal();

      var stylesheet = document.createElement('link');
      stylesheet.rel = 'stylesheet';
      stylesheet.href = 'vacation-dialog.css?v=20261030';
      document.head.append(stylesheet);
    }
  }
});
