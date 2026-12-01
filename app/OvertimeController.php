<?php
declare(strict_types=1);

/** Registro mensual de horas extra por trabajador y fecha. Los totales del mes alimentan el cálculo de remuneraciones. */
final class OvertimeController {
    private const MAX_DAILY_HOURS = 24;

    public function __construct(private PDO $pdo, private PayrollPeriods $periodService) {}

    public function dispatch(string $page, array $user): bool {
        if (!in_array($page, ['overtime', 'overtime-save', 'overtime-delete'], true)) return false;
        if (!in_array($user['role'] ?? '', ['admin', 'operator'], true)) $this->fail('No tienes permisos para registrar horas extra.', 403);
        if (!$this->periodService->tableExists('overtime_entries')) $this->fail('Falta aplicar database/migration_overtime_entries.sql antes de usar este módulo.', 503);
        if (!$this->periodService->columnExists('overtime_entries','agreed_overtime_hours') || !$this->periodService->columnExists('overtime_entries','agreed_overtime_hour_value')) $this->fail('Falta aplicar database/migration_overtime_agreed.sql para habilitar las horas pactadas.', 503);
        if ($page === 'overtime-save') $this->save($user);
        elseif ($page === 'overtime-delete') $this->delete($user);
        else $this->render($user);
        return true;
    }

    private function fail(string $message, int $status = 422): never {
        http_response_code($status);
        layout('Horas extra', '<section class="card"><h1>No se pudo completar la acción</h1><p class="error">'.h($message).'</p><a class="button secondary" href="?page=overtime">Volver a horas extra</a></section>');
        exit;
    }

    private function csrf(): void {
        if (empty($_SESSION['period_csrf']) || !hash_equals((string)$_SESSION['period_csrf'], (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('La sesión del formulario venció. Recarga Horas extra.');
    }

    private function render(array $user): never {
        $_SESSION['period_csrf'] ??= bin2hex(random_bytes(24));
        $companyId = (int)$user['company_id'];
        $period = (string)($_GET['period'] ?? date('Y-m'));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $period)) $period = date('Y-m');
        $first = $period.'-01';
        $last = date('Y-m-t', strtotime($first));
        $term = trim((string)($_GET['q'] ?? ''));
        $editId = (int)($_GET['edit'] ?? 0);
        $editing = null;

        $q = $this->pdo->prepare('SELECT id,full_name,rut FROM employees WHERE company_id=? ORDER BY full_name');
        $q->execute([$companyId]);
        $employees = $q->fetchAll();

        if ($editId) {
            $q = $this->pdo->prepare('SELECT * FROM overtime_entries WHERE id=? AND company_id=?');
            $q->execute([$editId, $companyId]);
            $editing = $q->fetch();
            if (!$editing) $this->fail('El registro no existe o no pertenece a la empresa seleccionada.', 404);
        }

        $selectedEmployee = (int)($editing['employee_id'] ?? ($_GET['employee_id'] ?? 0));
        $selectedDate = (string)($editing['work_date'] ?? ($_GET['work_date'] ?? $first));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $selectedDate)) $selectedDate = $first;

        $options = '<option value="">Selecciona un trabajador</option>';
        foreach ($employees as $employee) {
            $id = (int)$employee['id'];
            $options .= '<option value="'.$id.'"'.($selectedEmployee === $id ? ' selected' : '').'>'.h($employee['full_name'].' · '.$employee['rut']).'</option>';
        }

        $closed = $this->isClosed($period);
        $flash = isset($_SESSION['flash']) ? '<p class="notice">'.h($_SESSION['flash']).'</p>' : '';
        unset($_SESSION['flash']);
        $closedNotice = $closed ? '<p class="error">El período '.h($period).' está cerrado. Un administrador debe reabrirlo para registrar o editar horas extra.</p>' : '';

        $form = '<section class="card overtime-form"><div class="head"><div><p class="eyebrow">REGISTRO DE HORAS EXTRA</p><h2>'.($editing ? 'Editar horas extra' : 'Registrar horas extra').'</h2><p class="muted">Completa solo el tipo de hora que corresponda. El total del mes se suma al cálculo de remuneraciones.</p></div></div>'
            .$closedNotice
            .'<form method="post" action="?page=overtime-save">'
            .'<input type="hidden" name="csrf" value="'.h($_SESSION['period_csrf']).'">'
            .'<input type="hidden" name="id" value="'.(int)($editing['id'] ?? 0).'">'
            .'<div class="medical-leave-fields overtime-entry-fields">'
            .'<label>Trabajador<select name="employee_id" required>'.$options.'</select></label>'
            .'<label>Fecha<input type="date" name="work_date" value="'.h($selectedDate).'" required></label>'
            .'<label>HH.EE. 50%<input type="number" name="overtime_50_hours" min="0" max="24" step="0.25" value="'.h((string)($editing['overtime_50_hours'] ?? '0')).'" required></label>'
            .'<label>HH.EE. 100%<input type="number" name="overtime_100_hours" min="0" max="24" step="0.25" value="'.h((string)($editing['overtime_100_hours'] ?? '0')).'" required></label>'
            .'<label>HH.EE. pactadas (horas)<input type="number" name="agreed_overtime_hours" min="0" max="24" step="0.25" value="'.h((string)($editing['agreed_overtime_hours'] ?? '0')).'" aria-describedby="agreed-overtime-help" required></label>'
            .'<label>Valor acordado por hora ($)<input type="number" name="agreed_overtime_hour_value" min="0" max="999999999" step="1" value="'.h((string)(int)round((float)($editing['agreed_overtime_hour_value'] ?? 0))).'" aria-describedby="agreed-overtime-help" required></label>'
            .'<small id="agreed-overtime-help" class="overtime-help">Se calcula como horas pactadas × valor acordado por hora; no aplica automáticamente el recargo de 50% o 100%.</small>'
            .'<label>Observaciones<input type="text" name="notes" maxlength="255" value="'.h((string)($editing['notes'] ?? '')).'"></label>'
            .'</div>'
            .'<div class="form-actions">'.(!$editing ? '<button type="button" class="secondary" data-entry-close>Cancelar</button>' : '').'<button type="submit"'.($closed ? ' disabled' : '').'>'.($editing ? 'Guardar cambios' : 'Guardar horas extra').'</button>'
            .($editing ? '<a class="button secondary" href="?page=overtime&period='.h($period).'">Cancelar edición</a>' : '')
            .'</div></form></section>';
        $form = '<dialog class="entry-dialog" id="overtime-entry-dialog" aria-label="Registro de horas extra"'.($editing ? ' data-auto-open="1"' : '').'>'.$form.'</dialog>';

        $q = $this->pdo->prepare('SELECT oe.*,e.full_name,e.rut FROM overtime_entries oe JOIN employees e ON e.id=oe.employee_id WHERE oe.company_id=? AND oe.work_date BETWEEN ? AND ? ORDER BY oe.work_date DESC,e.full_name,oe.id DESC');
        $q->execute([$companyId, $first, $last]);
        $entries = $q->fetchAll();

        $totals = [];
        foreach ($entries as $entry) {
            $id = (int)$entry['employee_id'];
            $totals[$id] ??= ['rut' => $entry['rut'], 'name' => $entry['full_name'], 'h50' => 0.0, 'h100' => 0.0, 'agreed_hours' => 0.0, 'agreed_amount' => 0.0, 'hour_values' => []];
            $totals[$id]['h50'] += (float)$entry['overtime_50_hours'];
            $totals[$id]['h100'] += (float)$entry['overtime_100_hours'];
            $totals[$id]['agreed_hours'] += (float)$entry['agreed_overtime_hours'];
            $totals[$id]['agreed_amount'] += (float)$entry['agreed_overtime_hours'] * (float)$entry['agreed_overtime_hour_value'];
            if ((float)$entry['agreed_overtime_hours'] > 0) $totals[$id]['hour_values'][(string)(int)round((float)$entry['agreed_overtime_hour_value'])] = true;
        }
        $summary = '';
        foreach ($totals as $total) {
            $hourValues = array_keys($total['hour_values']);
            sort($hourValues, SORT_NUMERIC);
            $hourValueText = $hourValues ? implode(' · ', array_map(static fn($value) => '$'.number_format((float)$value, 0, ',', '.'), $hourValues)) : '—';
            $summary .= '<tr><td>'.h($total['rut']).'</td><td>'.h($total['name']).'</td><td>'.h(number_format($total['h50'], 2, ',', '.')).'</td><td>'.h(number_format($total['h100'], 2, ',', '.')).'</td><td>'.h(number_format($total['agreed_hours'], 2, ',', '.')).'</td><td title="Valores pactados por hora usados en el mes; revisa el detalle para ver las fechas">'.h($hourValueText).'</td><td>$'.h(number_format($total['agreed_amount'], 0, ',', '.')).'</td></tr>';
        }

        $visible = $term === '' ? $entries : array_values(array_filter($entries, static fn($x) => stripos($x['full_name'].' '.$x['rut'], $term) !== false));
        $rows = '';
        foreach ($visible as $entry) {
            $agreedAmount=(float)$entry['agreed_overtime_hours']*(float)$entry['agreed_overtime_hour_value'];
            $agreedHourValue = (float)$entry['agreed_overtime_hours'] > 0 ? '$'.number_format((float)$entry['agreed_overtime_hour_value'], 0, ',', '.') : '—';
            $rows .= '<tr><td>'.h($entry['rut']).'</td><td>'.h($entry['full_name']).'</td><td>'.h(date('d/m/Y', strtotime((string)$entry['work_date']))).'</td><td>'.h(number_format((float)$entry['overtime_50_hours'], 2, ',', '.')).'</td><td>'.h(number_format((float)$entry['overtime_100_hours'], 2, ',', '.')).'</td><td>'.h(number_format((float)$entry['agreed_overtime_hours'], 2, ',', '.')).'</td><td>'.h($agreedHourValue).'</td><td>$'.h(number_format($agreedAmount, 0, ',', '.')).'</td><td>'.h($entry['notes'] ?: '—').'</td>'
                .'<td><a class="button secondary" href="?page=overtime&period='.h($period).'&edit='.(int)$entry['id'].'">Editar</a>'
                .'<form method="post" action="?page=overtime-delete" class="inline-form" onsubmit="return confirm(\'¿Eliminar este registro de horas extra?\')">'
                .'<input type="hidden" name="csrf" value="'.h($_SESSION['period_csrf']).'"><input type="hidden" name="id" value="'.(int)$entry['id'].'">'
                .'<button type="submit" class="secondary"'.($closed ? ' disabled' : '').'>Eliminar</button></form></td></tr>';
        }
        $table = $rows
            ? '<table><thead><tr><th>RUT</th><th>Trabajador</th><th>Fecha</th><th>HH.EE. 50%</th><th>HH.EE. 100%</th><th>Pactadas (hrs)</th><th>Valor pactado por hora</th><th>Monto pactado</th><th>Observaciones</th><th></th></tr></thead><tbody>'.$rows.'</tbody></table>'
            : '<p class="muted">No hay horas extra registradas para este mes.</p>';
        $totalsTable = $summary
            ? '<h3>Total del mes que se suma a la liquidación</h3><table><thead><tr><th>RUT</th><th>Trabajador</th><th>HH.EE. 50%</th><th>HH.EE. 100%</th><th>Pactadas (hrs)</th><th>Valor(es) pactado(s) por hora</th><th>Monto pactado</th></tr></thead><tbody>'.$summary.'</tbody></table>'
            : '';

        $search = '<section class="card medical-leave-search"><form method="get" action="index.php"><input type="hidden" name="page" value="overtime"><label>Mes que deseas revisar<input type="month" name="period" value="'.h($period).'" onchange="this.form.submit()"></label><label>Buscar trabajador<input type="search" name="q" value="'.h($term).'" placeholder="Nombre o RUT"></label><button type="submit">Buscar</button>'.($term !== '' ? '<a class="button secondary" href="?page=overtime&period='.h($period).'">Limpiar</a>' : '').'</form></section>';

        $dialogScript = '<script>(()=>{const d=document.getElementById("overtime-entry-dialog");if(!d)return;document.querySelector("[data-entry-open]")?.addEventListener("click",()=>d.showModal());d.querySelectorAll("[data-entry-close]").forEach(b=>b.addEventListener("click",()=>d.close()));if(d.dataset.autoOpen==="1")d.showModal();})();</script>';
        $newButton = '<button type="button" class="button primary" data-entry-open'.($closed ? ' disabled' : '').'>Ingresar nuevas horas extra</button>';
        $body = '<div class="attendance-heading"><div><p class="eyebrow">REMUNERACIONES · HORAS EXTRA</p><h1>Horas extra</h1><p class="muted">Registra por fecha horas al 50%, al 100% o pactadas. Los recargos se calculan según la regla vigente; las pactadas usan el valor por hora que ingreses. Los totales aparecen en el Libro de asistencia y se suman al cálculo de remuneraciones.</p></div>'.$newButton.'</div>'
            .$flash.$search
            .'<section class="card"><div class="head"><div><p class="eyebrow">DETALLE DE REGISTROS</p><h2>'.h($period).'</h2></div></div>'.$table.'</section>'
            .$form
            .'<section class="card overtime-note"><p><strong>Evita duplicar:</strong> estas horas se suman a las ingresadas manualmente en Variables y cálculos y a las registradas en Asistencia. Ingresa cada hora en un solo lugar.</p></section>'
            .'<section class="card"><div class="head"><div><p class="eyebrow">RESUMEN DEL MES</p><h2>Totales que se suman a la liquidación</h2></div></div>'.$totalsTable.'</section>'.$dialogScript;
        layout('Horas extra', $body);
        exit;
    }

    private function save(array $user): never {
        $companyId = (int)$user['company_id'];
        $redirectPeriod = date('Y-m');
        try {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new RuntimeException('Método no permitido.');
            $this->csrf();
            $id = (int)($_POST['id'] ?? 0);
            $employeeId = (int)($_POST['employee_id'] ?? 0);
            $date = self::workDate((string)($_POST['work_date'] ?? ''));
            $redirectPeriod = substr($date, 0, 7);
            $hours50 = self::hours($_POST['overtime_50_hours'] ?? '0', '50%');
            $hours100 = self::hours($_POST['overtime_100_hours'] ?? '0', '100%');
            $agreedHours = self::hours($_POST['agreed_overtime_hours'] ?? '0', 'pactadas');
            $agreedValue = self::money($_POST['agreed_overtime_hour_value'] ?? '0');
            if ($hours50 + $hours100 + $agreedHours <= 0) throw new RuntimeException('Ingresa horas extra al 50%, al 100% o pactadas.');
            if ($hours50 + $hours100 + $agreedHours > self::MAX_DAILY_HOURS) throw new RuntimeException('El total de horas extra de un día no puede superar 24.');
            if ($agreedHours > 0 && $agreedValue <= 0) throw new RuntimeException('Ingresa el valor acordado por hora para las horas pactadas.');
            if ($agreedHours <= 0) $agreedValue = 0;
            $notes = trim((string)($_POST['notes'] ?? ''));
            if (mb_strlen($notes) > 255) throw new RuntimeException('Las observaciones no pueden superar 255 caracteres.');
            $notes = $notes === '' ? null : $notes;

            $q = $this->pdo->prepare('SELECT id FROM employees WHERE id=? AND company_id=?');
            $q->execute([$employeeId, $companyId]);
            if (!$q->fetch()) throw new RuntimeException('El trabajador no pertenece a la empresa seleccionada.');

            $old = null;
            $this->periodService->acquireMutex();
            try {
                $this->pdo->beginTransaction();
                if ($id) {
                    $q = $this->pdo->prepare('SELECT * FROM overtime_entries WHERE id=? AND company_id=? FOR UPDATE');
                    $q->execute([$id, $companyId]);
                    $old = $q->fetch();
                    if (!$old) throw new RuntimeException('El registro ya no existe o no pertenece a esta empresa.');
                    $this->assertPeriodOpen(substr((string)$old['work_date'], 0, 7));
                }
                $this->assertPeriodOpen($redirectPeriod);
                $dup = $this->pdo->prepare('SELECT id FROM overtime_entries WHERE company_id=? AND employee_id=? AND work_date=? AND id<>? LIMIT 1 FOR UPDATE');
                $dup->execute([$companyId, $employeeId, $date, $id]);
                if ($dup->fetchColumn()) throw new RuntimeException('El trabajador ya tiene horas extra registradas para esa fecha. Edita ese registro.');

                if ($old) {
                    $this->pdo->prepare('UPDATE overtime_entries SET employee_id=?,work_date=?,overtime_50_hours=?,overtime_100_hours=?,agreed_overtime_hours=?,agreed_overtime_hour_value=?,notes=?,updated_by=? WHERE id=? AND company_id=?')
                        ->execute([$employeeId, $date, $hours50, $hours100, $agreedHours, $agreedValue, $notes, (int)$user['id'], $id, $companyId]);
                } else {
                    $this->pdo->prepare('INSERT INTO overtime_entries(company_id,employee_id,work_date,overtime_50_hours,overtime_100_hours,agreed_overtime_hours,agreed_overtime_hour_value,notes,created_by,updated_by) VALUES(?,?,?,?,?,?,?,?,?,?)')
                        ->execute([$companyId, $employeeId, $date, $hours50, $hours100, $agreedHours, $agreedValue, $notes, (int)$user['id'], (int)$user['id']]);
                    $id = (int)$this->pdo->lastInsertId();
                }
                $this->audit($companyId, (int)$user['id'], $old ? 'overtime-edit' : 'overtime-create', $id, [
                    'old' => $old ? self::snapshot($old) : null,
                    'new' => ['employee_id' => $employeeId, 'work_date' => $date, 'overtime_50_hours' => $hours50, 'overtime_100_hours' => $hours100, 'agreed_overtime_hours' => $agreedHours, 'agreed_overtime_hour_value' => $agreedValue, 'notes' => $notes],
                ]);
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            } finally {
                $this->periodService->releaseMutex();
            }
            $_SESSION['flash'] = $old ? 'Horas extra actualizadas.' : 'Horas extra registradas.';
            header('Location: index.php?page=overtime&period='.rawurlencode($redirectPeriod));
            exit;
        } catch (Throwable $e) {
            $this->fail($e->getMessage());
        }
    }

    private function delete(array $user): never {
        $companyId = (int)$user['company_id'];
        $period = date('Y-m');
        try {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new RuntimeException('Método no permitido.');
            $this->csrf();
            $id = (int)($_POST['id'] ?? 0);
            $this->periodService->acquireMutex();
            try {
                $this->pdo->beginTransaction();
                $q = $this->pdo->prepare('SELECT * FROM overtime_entries WHERE id=? AND company_id=? FOR UPDATE');
                $q->execute([$id, $companyId]);
                $old = $q->fetch();
                if (!$old) throw new RuntimeException('El registro ya no existe o no pertenece a esta empresa.');
                $period = substr((string)$old['work_date'], 0, 7);
                $this->assertPeriodOpen($period);
                $this->pdo->prepare('DELETE FROM overtime_entries WHERE id=? AND company_id=?')->execute([$id, $companyId]);
                $this->audit($companyId, (int)$user['id'], 'overtime-delete', $id, ['old' => self::snapshot($old)]);
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            } finally {
                $this->periodService->releaseMutex();
            }
            $_SESSION['flash'] = 'Horas extra eliminadas.';
            header('Location: index.php?page=overtime&period='.rawurlencode($period));
            exit;
        } catch (Throwable $e) {
            $this->fail($e->getMessage());
        }
    }

    private function assertPeriodOpen(string $period): void {
        $q = $this->pdo->prepare('SELECT closed_at FROM global_period_closures WHERE period=? FOR UPDATE');
        $q->execute([$period]);
        $row = $q->fetch();
        if ($row && $row['closed_at']) throw new RuntimeException('El período '.$period.' está cerrado. Un administrador debe reabrirlo antes de registrar o editar horas extra.');
    }

    private function isClosed(string $period): bool {
        $q = $this->pdo->prepare('SELECT closed_at FROM global_period_closures WHERE period=?');
        $q->execute([$period]);
        return (bool)$q->fetchColumn();
    }

    private function audit(int $companyId, int $userId, string $action, int $entityId, array $payload): void {
        $log = $this->pdo->prepare('INSERT INTO audit_logs(company_id,user_id,action,entity_type,entity_id,payload_json) VALUES(?,?,?,?,?,?)');
        $log->execute([$companyId, $userId, $action, 'overtime_entry', $entityId, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }

    private static function snapshot(array $row): array {
        return [
            'employee_id' => (int)$row['employee_id'],
            'work_date' => (string)$row['work_date'],
            'overtime_50_hours' => (float)$row['overtime_50_hours'],
            'overtime_100_hours' => (float)$row['overtime_100_hours'],
            'agreed_overtime_hours' => (float)$row['agreed_overtime_hours'],
            'agreed_overtime_hour_value' => (int)$row['agreed_overtime_hour_value'],
            'notes' => $row['notes'],
        ];
    }

    private static function hours(mixed $value, string $label): float {
        if (!is_scalar($value) || !is_numeric($value)) throw new RuntimeException('Las horas al '.$label.' deben ser un número.');
        $hours = round((float)$value, 2);
        if (!is_finite($hours) || $hours < 0 || $hours > self::MAX_DAILY_HOURS) throw new RuntimeException('Las horas al '.$label.' deben estar entre 0 y 24.');
        return $hours;
    }

    private static function money(mixed $value): int {
        if (!is_scalar($value) || !preg_match('/^\d{1,9}(\.0{1,2})?$/D', (string)$value)) throw new RuntimeException('El valor pactado debe ser un monto entero no negativo en pesos.');
        return (int)$value;
    }

    private static function workDate(string $value): string {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count'])) || $date->format('Y-m-d') !== $value) throw new RuntimeException('La fecha no es válida.');
        return $value;
    }
}
