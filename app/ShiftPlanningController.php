<?php
declare(strict_types=1);

final class ShiftPlanningController {
    public function __construct(private PDO $pdo, private PayrollPeriods $periodService) {}

    private function period(): string {
        $period=(string)($_GET['attendance_period']??date('Y-m'));
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$period)?$period:date('Y-m');
    }

    public function saveType(): never {
        global $user;
        try {
            if (empty($_SESSION['period_csrf'])||!hash_equals($_SESSION['period_csrf'],(string)($_POST['csrf']??''))) throw new RuntimeException('La sesión venció. Recarga Configurar turnos e intenta nuevamente.');
            $employeeId=(int)($_POST['employee_id']??0);$type=(string)($_POST['shift_type']??'');$period=(string)($_POST['period']??'');
            if(!in_array($type,['fixed','variable'],true))throw new RuntimeException('Tipo de turno inválido.');
            if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$period))throw new RuntimeException('Mes inválido.');
            $companyId=(int)$user['company_id'];
            $this->periodService->attendanceEditable($period,function()use($employeeId,$type,$companyId){
                $q=$this->pdo->prepare('SELECT shift_type,shift_effective_from FROM employees WHERE id=? AND company_id=? FOR UPDATE');$q->execute([$employeeId,$companyId]);$old=$q->fetch();
                if(!$old)throw new RuntimeException('El trabajador no pertenece a la empresa seleccionada.');
                $effective=($old['shift_type']!==$type||empty($old['shift_effective_from']))?(new DateTimeImmutable('now',new DateTimeZone('America/Santiago')))->format('Y-m-d'):((string)$old['shift_effective_from']);
                $this->pdo->prepare('UPDATE employees SET shift_type=?,shift_effective_from=? WHERE id=? AND company_id=?')->execute([$type,$effective,$employeeId,$companyId]);
            });
            $_SESSION['flash']='Tipo de turno actualizado. Revisa los períodos abiertos antes de recalcular remuneraciones.';
        }catch(Throwable $e){$_SESSION['flash']=$e->getMessage();}
        $period=(string)($_POST['period']??date('Y-m'));$employeeId=(int)($_POST['employee_id']??0);
        header('Location: index.php?page=shift-planning&attendance_period='.rawurlencode($period).'&employee_id='.$employeeId);exit;
    }

    public function render(): never {
        global $user;
        $companyId=(int)$user['company_id'];$period=$this->period();$employeeId=(int)($_GET['employee_id']??0);$first=$period.'-01';$last=date('Y-m-t',strtotime($first));
        $_SESSION['period_csrf']??=bin2hex(random_bytes(24));$csrf=h($_SESSION['period_csrf']);
        $flash=isset($_SESSION['flash'])?'<p class="notice">'.h($_SESSION['flash']).'</p>':'';unset($_SESSION['flash']);
        if(!$this->periodService->tableExists('employee_shift_assignments')){
            layout('Configurar turnos','<div class="attendance-heading"><div><p class="eyebrow">ASISTENCIA · PROGRAMACIÓN</p><h1>Configurar turnos</h1><p class="muted">Programa los horarios por trabajador y fecha.</p></div></div>'.$flash.'<section class="card"><p class="error">La tabla de turnos todavía no está instalada. Aplica <code>database/migration_employee_shifts.sql</code> antes de usar este módulo.</p></section>');exit;
        }
        $q=$this->pdo->prepare('SELECT id,rut,full_name,status,hire_date,termination_date,shift_type,shift_effective_from FROM employees WHERE company_id=? AND status="Activo" ORDER BY full_name');$q->execute([$companyId]);$employees=$q->fetchAll();
        if(!$employeeId&&$employees)$employeeId=(int)$employees[0]['id'];$employee=null;foreach($employees as $e)if((int)$e['id']===$employeeId){$employee=$e;break;}
        $options='';foreach($employees as $e)$options.='<option value="'.(int)$e['id'].'"'.((int)$e['id']===$employeeId?' selected':'').'>'.h($e['full_name'].' · '.$e['rut']).'</option>';
        $locked=$this->periodService->isClosed($period);$closedDays=[];$assignments=[];
        if($locked){$snapshot=$this->periodService->data($companyId,$period);$assignments=$snapshot['employee_shift_assignments']??[];foreach($snapshot['attendance_days']??[] as $day)if(($day['status']??'')==='closed')$closedDays[(string)$day['work_date']]=true;}
        else{
            $q=$this->pdo->prepare('SELECT * FROM employee_shift_assignments WHERE company_id=? AND ((work_date BETWEEN ? AND ?) OR (compensatory_rest_date BETWEEN ? AND ?)) ORDER BY work_date');$q->execute([$companyId,$first,$last,$first,$last]);$assignments=$q->fetchAll();
            $q=$this->pdo->prepare('SELECT work_date FROM attendance_days WHERE company_id=? AND work_date BETWEEN ? AND ? AND status="closed"');$q->execute([$companyId,$first,$last]);foreach($q->fetchAll(PDO::FETCH_COLUMN) as $d)$closedDays[(string)$d]=true;
        }
        $assignByDate=[];$restByDate=[];foreach($assignments as $a){if((int)$a['employee_id']!==$employeeId)continue;$assignByDate[(string)$a['work_date']]=$a;if(!empty($a['compensatory_rest_date']))$restByDate[(string)$a['compensatory_rest_date']]=$a;}
        $typeCard='';$rows='';$dateNames=['','Lunes','Martes','Miércoles','Jueves','Viernes','Sábado','Domingo'];
        if($employee){$variable=($employee['shift_type']??'fixed')==='variable';
            $typeCard='<section class="card shift-type-card"><div><p class="eyebrow">TIPO DE JORNADA</p><h2>'.h($employee['full_name']).'</h2><p class="muted">'.($variable?'Los días sin programación no generan turno esperado.':'Horario base: lunes y martes 08:00–18:00; miércoles a viernes 08:00–17:00, con 60 minutos de colación.').'</p></div><form method="post" action="?page=shift-planning-type-save" class="shift-type-form"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="period" value="'.h($period).'"><input type="hidden" name="employee_id" value="'.$employeeId.'"><label>Tipo de turno<select name="shift_type"'.($locked?' disabled':'').'><option value="fixed"'.(!$variable?' selected':'').'>Fijo · horario base</option><option value="variable"'.($variable?' selected':'').'>Variable · programar por fecha</option></select></label><button'.($locked?' disabled':'').'>Guardar tipo</button></form></section>';
            for($date=$first;$date<=$last;$date=date('Y-m-d',strtotime($date.' +1 day'))){
                $assignment=$assignByDate[$date]??null;$linkedRest=$restByDate[$date]??null;$weekday=(int)date('N',strtotime($date));$fixed=(!$variable&&$date>=((string)($employee['shift_effective_from']??'0001-01-01')))?AttendanceSchedule::fixedShift($date):null;$employed=AttendanceSchedule::employeeEmployedOn($employee,$date);
                $preview=$assignment??$fixed;$isLocked=$locked||isset($closedDays[$date]);$statusText=$employed?'Sin turno programado':'Fuera de vigencia laboral';$shiftText='';
                if($linkedRest){$statusText='Descanso compensatorio';$shiftText='Compensa el turno nocturno del '.date('d/m',strtotime((string)$linkedRest['work_date']));}
                elseif($preview){$startAt=(string)$preview['start_at'];$endAt=(string)$preview['end_at'];$break=(int)($preview['break_minutes']??60);$hours=AttendanceSchedule::paidHours($startAt,$endAt,$break);$kind=(string)($preview['shift_kind']??'fixed');$statusText=$assignment?($kind==='night'?'Turno nocturno':'Turno programado'):'Horario fijo';$shiftText=date('H:i',strtotime($startAt)).'–'.date('d/m H:i',strtotime($endAt)).' · '.number_format($hours,2,',','.').' h netas · '. $break.' min colación';if(!$assignment)$shiftText=date('H:i',strtotime($startAt)).'–'.date('H:i',strtotime($endAt)).' · '.$break.' min colación';}
                $defaultStart=$assignment?date('Y-m-d\TH:i',strtotime((string)$assignment['start_at'])):($fixed?date('Y-m-d\TH:i',strtotime((string)$fixed['start_at'])):$date.'T08:00');$defaultEnd=$assignment?date('Y-m-d\TH:i',strtotime((string)$assignment['end_at'])):($fixed?date('Y-m-d\TH:i',strtotime((string)$fixed['end_at'])):$date.'T17:00');$defaultKind=$assignment?(string)$assignment['shift_kind']:'variable';$defaultBreak=(int)($assignment['break_minutes']??$fixed['break_minutes']??60);$defaultRest=(string)($assignment['compensatory_rest_date']??'');
                $action=$isLocked?'<span class="shift-locked">'.(isset($closedDays[$date])?'Día cerrado':'Período cerrado').'</span>':'<details class="shift-edit"><summary>'.($assignment?'Editar turno':'Programar turno').'</summary><form method="post" action="?page=attendance-shift-save" class="shift-edit-form"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="period" value="'.h($period).'"><input type="hidden" name="work_date" value="'.h($date).'"><input type="hidden" name="employee_id" value="'.$employeeId.'"><input type="hidden" name="return_page" value="shift-planning"><label>Tipo<select name="shift_kind"><option value="variable"'.($defaultKind==='variable'?' selected':'').'>Turno por fecha</option><option value="night"'.($defaultKind==='night'?' selected':'').'>Turno nocturno</option></select></label><label>Inicio<input type="datetime-local" name="start_at" value="'.h($defaultStart).'" required></label><label>Término<input type="datetime-local" name="end_at" value="'.h($defaultEnd).'" required></label><label>Colación (minutos)<input type="number" name="break_minutes" min="0" max="720" step="1" value="'.$defaultBreak.'" required></label><label>Descanso compensatorio (opcional)<input type="date" name="compensatory_rest_date" value="'.h($defaultRest).'" min="'.h($first).'" max="'.h(date('Y-m-d',strtotime($date.' +6 days'))).'"></label><p class="shift-form-help">El turno puede cruzar medianoche (máximo 24 h). Si es nocturno, selecciona la fecha del día siguiente en “Término”. El descanso debe quedar dentro de la misma semana.</p><button>Guardar turno</button></form>'.($assignment?'<form method="post" action="?page=attendance-shift-delete" class="shift-delete-form" onsubmit="return confirm(\'¿Eliminar el turno programado de '.date('d/m',strtotime($date)).'?\')"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="period" value="'.h($period).'\"><input type="hidden" name="work_date" value="'.h($date).'\"><input type="hidden" name="assignment_id" value="'.(int)$assignment['id'].'\"><input type="hidden" name="return_page" value="shift-planning"><input type="hidden" name="employee_id" value="'.$employeeId.'"><button class="secondary">Eliminar turno</button></form>':'').'</details>';
                $rows.='<tr class="'.($isLocked?'shift-row-locked':'').'"><td><strong>'.h($dateNames[$weekday]).' '.date('d/m/Y',strtotime($date)).'</strong></td><td><span class="shift-state '.($assignment?'is-scheduled':($fixed?'is-fixed':($linkedRest?'is-rest':'is-empty'))).'">'.h($statusText).'</span>'.($shiftText?'<small class="shift-subtext">'.h($shiftText).'</small>':'').'</td><td>'.($assignment?'<a href="?page=attendance&attendance_period='.h($period).'&date='.h($date).'">Ver asistencia</a>':'').'</td><td>'.$action.'</td></tr>';
            }
        }
        $body='<div class="attendance-heading"><div><p class="eyebrow">ASISTENCIA · PLANIFICACIÓN</p><h1>Configurar turnos</h1><p class="muted">Asigna horarios por fecha a quienes tienen jornada variable. También puedes registrar turnos excepcionales para una persona con horario fijo.</p></div><div class="attendance-heading-actions"><a class="button secondary" href="?page=attendance&attendance_period='.h($period).'">Registrar asistencia</a></div></div>'.$flash.'<section class="card shift-picker"><form method="get" action="index.php"><input type="hidden" name="page" value="shift-planning"><label>Mes de asistencia<input type="month" name="attendance_period" value="'.h($period).'" onchange="this.form.submit()"></label><label>Trabajador<select name="employee_id" onchange="this.form.submit()" required>'.$options.'</select></label><button>Ver turnos</button></form></section>'.$typeCard.($employee?'<section class="card shift-calendar-card"><div class="attendance-section-heading"><div><p class="eyebrow">'.h($period).'</p><h2>Calendario de turnos</h2><p class="muted">Los fines de semana aparecen también. El horario fijo base se muestra como referencia y solo se guardan las asignaciones que programes.</p></div></div><div class="table-scroll"><table class="shift-calendar"><thead><tr><th>Fecha</th><th>Turno</th><th>Asistencia</th><th>Acción</th></tr></thead><tbody>'.$rows.'</tbody></table></div></section>':'<section class="card">No hay trabajadores en la empresa seleccionada.</section>').'<section class="card shift-help"><h2>Cómo funciona</h2><p>En turnos <strong>variables</strong>, programa cada fecha de trabajo: las fechas sin turno no aparecen como pendientes. Los turnos nocturnos se atribuyen al día en que comienzan; puedes asociar el descanso compensatorio de la misma semana. Los horarios fijos existentes siguen usando el horario base, excepto en las fechas donde guardes un turno específico.</p><p>Los días y períodos cerrados se muestran bloqueados. Cambiar el tipo de turno puede influir en la asistencia de los períodos abiertos; revisa esos meses antes de recalcular remuneraciones.</p></section>';
        layout('Configurar turnos',$body);exit;
    }
}
