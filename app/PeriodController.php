<?php
declare(strict_types=1);
require_once __DIR__.'/PayrollPeriods.php';

function periodAdministrator(): bool {
    global $user;
    return ($user['role']??'')==='admin' || ($user['global_role']??'')==='admin';
}

function periodRequireAdministrator(): void {
    if (!periodAdministrator()) periodError(new RuntimeException('Solo el administrador puede realizar esta acción.'),403);
}

function periodEmployees(string $period,int $companyId): array {
    global $periodService,$pdo;
    if ($periodService->isClosed($period)) {
        $data=$periodService->data($companyId,$period);
        return $data['all_employees']??array_column($data['workers'],'employee');
    }
    $q=$pdo->prepare('SELECT * FROM employees WHERE company_id=? ORDER BY full_name');$q->execute([$companyId]);return $q->fetchAll();
}

function periodAttendance(string $table,string $period,int $companyId): array {
    global $periodService,$pdo;
    if (!in_array($table,['attendance_records','attendance_days','employee_shift_assignments'],true)) throw new LogicException('Tabla de asistencia inválida.');
    if ($periodService->isClosed($period)) return $periodService->data($companyId,$period)[$table]??[];
    if (!$periodService->tableExists($table)) return [];
    if($table==='employee_shift_assignments'){$q=$pdo->prepare('SELECT * FROM employee_shift_assignments WHERE company_id=? AND ((work_date BETWEEN ? AND LAST_DAY(?)) OR (compensatory_rest_date BETWEEN ? AND LAST_DAY(?)))');$q->execute([$companyId,$period.'-01',$period.'-01',$period.'-01',$period.'-01']);return $q->fetchAll();}
    $q=$pdo->prepare("SELECT * FROM $table WHERE company_id=? AND work_date BETWEEN ? AND LAST_DAY(?)");$q->execute([$companyId,$period.'-01',$period.'-01']);return $q->fetchAll();
}

function periodError(Throwable $error,int $status=422): never {
    http_response_code($status);
    layout('Períodos globales','<section class="card"><h1>No se pudo completar la acción</h1><p class="error">'.h($error->getMessage()).'</p><a class="button secondary" href="?page=parameters">Parámetros Previred</a></section>');exit;
}

$periodService=new PayrollPeriods($pdo);
require_once __DIR__.'/PreviredParametersReview.php';
if ($user) {
    // Refresh permissions from the database, including the role in the selected company.
    $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND active=1');$q->execute([(int)$user['id']]);$fresh=$q->fetch();
    if (!$fresh) {unset($_SESSION['user']);go('login');}
    $companyId=(int)($user['company_id']??$fresh['company_id']);$role=$fresh['role'];
    if ($periodService->tableExists('user_companies')) {
        $q=$pdo->prepare('SELECT company_id,role FROM user_companies WHERE user_id=? AND active=1 ORDER BY company_id');$q->execute([(int)$fresh['id']]);$memberships=$q->fetchAll();
        if ($memberships) {
            $selected=$memberships[0];foreach ($memberships as $membership) if ((int)$membership['company_id']===$companyId) $selected=$membership;
            $companyId=(int)$selected['company_id'];$role=$selected['role'];
        } else $companyId=(int)$fresh['company_id'];
    }
    if (isset($_SESSION['portal_role'])) {
        $centralRole=(string)$_SESSION['portal_role'];
        $role=in_array($centralRole,['developer','admin'],true)?'admin':'operator';
        $fresh['global_role']=in_array($centralRole,['developer','admin'],true)?'admin':'none';
    }
    $user=array_replace($fresh,['company_id'=>$companyId,'role'=>$role]);$_SESSION['user']=$user;
    if ($page==='parameters-review') (new PreviredParametersReview($pdo))->render();
    $monthlyPages=['parameters','parameters-review','parameters-edit','parameter-advanced','period-new','period-save','parameter-save','parameter-advanced-save','parameter-example','periods','period-status','period-close','period-reopen','variables','variables-grid','variables-save','calculate','payslips','payslips-all','payslips-all-pdf','payslip','payslip-pdf','book','book-excel','summary','lre','loans','loan-create','loan-cancel'];
    if (in_array($page,$monthlyPages,true)) {
        try {$periodService->assertReady();} catch (Throwable $e) {periodError($e,503);}
    }
    if ($_SERVER['REQUEST_METHOD']!=='POST' && in_array($page,['variables-grid','variables','calculate','payslips','payslip','payslip-pdf','payslips-all','payslips-all-pdf','book','book-excel','summary','lre'],true)) {
        $_GET['period']??=(string)($pdo->query('SELECT period FROM global_parameter_versions ORDER BY period DESC LIMIT 1')->fetchColumn()?:'');
        try {$periodService->companyPeriod($companyId,(string)$_GET['period']);} catch (Throwable $e) {periodError($e);}
    }
    // Serialise master-data changes with global close so the snapshot sees complete updates.
    if ($_SERVER['REQUEST_METHOD']==='POST' && in_array($page,['employee-save','employees-grid-save','employee-delete','employee-restore','employee-csv-import','employee-shift-type-save','excel-import','company-save'],true)) {
        try {
            $periodService->assertReady();
            if ($page==='company-save') periodRequireAdministrator();
            if ($page==='excel-import') {
                periodRequireAdministrator();
            }
            $periodService->acquireMutex();
            register_shutdown_function(static function() use ($periodService) {$periodService->releaseMutex();});
            if ($page==='excel-import' && $periodService->isClosed((string)($_POST['period']??''))) throw new RuntimeException('Reabre el período antes de importar sus parámetros.');
        } catch (Throwable $e) {periodError($e,403);}
    }
    if (in_array($page,['company-new','period-new'],true) && !periodAdministrator()) periodError(new RuntimeException('Esta acción está disponible solo para el administrador.'),403);

    if (in_array($page,['period-close','period-reopen','period-status'],true)) {
        if ($_SERVER['REQUEST_METHOD']!=='POST') periodError(new RuntimeException('Usa la acción de Parámetros Previred.'),405);
        try {
            periodRequireAdministrator();
            if ($page==='period-status') throw new RuntimeException('El avance por estados ya no se utiliza. Cierra o reabre el mes desde Parámetros Previred.');
            if (empty($_SESSION['period_csrf'])||!hash_equals($_SESSION['period_csrf'],(string)($_POST['csrf']??''))) throw new RuntimeException('La sesión del formulario venció. Vuelve a Parámetros Previred.');
            $periodService->setClosed((string)($_POST['period']??''),(int)$user['id'],$page==='period-close');
            $_SESSION['flash']=$page==='period-close'?'Período cerrado para todas las empresas.':'Período reabierto para todas las empresas.';go('parameters');
        } catch (Throwable $e) {periodError($e);}
    }
    if ($_SERVER['REQUEST_METHOD']==='POST' && in_array($page,['period-save','parameter-save','parameter-advanced-save','parameter-example'],true)) {
        try {
            periodRequireAdministrator();$period=(string)($_POST['period']??'');PayrollPeriods::validatePeriod($period);
            if ($page==='parameter-example') throw new RuntimeException('Los parámetros de ejemplo ya no se cargan. Guarda los valores Previred del mes.');
            if ($page==='period-save') {
                $q=$pdo->query('SELECT values_json FROM global_parameter_versions ORDER BY period DESC LIMIT 1');$p=json_decode((string)($q->fetchColumn()?:'{}'),true);
                $p['afp_rates']=json_decode((string)($_POST['afp_rates']??'[]'),true,512,JSON_THROW_ON_ERROR);
                $p['tax_brackets']=json_decode((string)($_POST['tax_brackets']??'[]'),true,512,JSON_THROW_ON_ERROR);
                if (!is_array($p['afp_rates'])||!$p['afp_rates']||!is_array($p['tax_brackets'])||!$p['tax_brackets']) throw new RuntimeException('Completa las tasas AFP y los tramos de impuesto único del período.');
            } else $p=$periodService->parameters($period);
            if ($page==='parameter-advanced-save') {
                $rates=json_decode((string)($_POST['afp_rates']??''),true,512,JSON_THROW_ON_ERROR);
                if (!is_array($rates)||!$rates) throw new RuntimeException('Ingresa las tasas AFP.');
                foreach ($rates as $name=>$rate) if (!is_numeric($rate)||(float)$rate<0) throw new RuntimeException('Tasa AFP inválida: '.$name);
                $tax=[];foreach ($_POST['tax_min']??[] as $i=>$min) $tax[]=[(float)$min,(float)($_POST['tax_max'][$i]??0),(float)($_POST['tax_rate'][$i]??0),(float)($_POST['tax_factor'][$i]??0)];
                if (!$tax) throw new RuntimeException('Ingresa los tramos de impuesto único.');$p['afp_rates']=$rates;$p['tax_brackets']=$tax;
            } else {
                foreach (['uf','utm','minimum_wage','afp_cap_uf','unemployment_cap_uf','health_cap','mutual','sis','sc_worker','sc_employer_indefinite','sc_employer_fixed','sanna','reform_afp','reform_ssp','family_allowance'] as $key) {
                    if (!isset($_POST[$key])||!is_numeric($_POST[$key])||(float)$_POST[$key]<0) throw new RuntimeException('Valor inválido: '.$key);
                    $p[$key]=(float)$_POST[$key];
                }
            }
            $periodService->publish($period,$p,(int)$user['id']);$_SESSION['flash']='Parámetros guardados. El período está disponible para todas las empresas.';go('parameters');
        } catch (Throwable $e) {periodError($e);}
    }
    if ($page==='parameters') {
        $_SESSION['period_csrf']??=bin2hex(random_bytes(24));$rows='';
        foreach ($pdo->query('SELECT gp.period,gp.values_json,g.closed_at FROM global_parameter_versions gp JOIN global_period_closures g ON g.period=gp.period ORDER BY gp.period DESC') as $x) {
            $p=json_decode($x['values_json'],true);$closed=(bool)$x['closed_at'];
            $action='<a class="button secondary" href="?page=parameters-review&amp;period='.rawurlencode((string)$x['period']).'">Revisar</a>';
            if ($closed) $action.=' <span class="muted">Cerrado para todas las empresas</span>';
            if (periodAdministrator()) $action.=' <form class="inline-form" method="post" action="?page='.($closed?'period-reopen':'period-close').'"><input type="hidden" name="period" value="'.h($x['period']).'"><input type="hidden" name="csrf" value="'.h($_SESSION['period_csrf']).'"><button type="submit" onclick="return confirm(\''.($closed?'¿Reabrir este mes para todas las empresas?':'¿Cerrar este mes y conservar las liquidaciones de todas las empresas?').'\')">'.($closed?'Reabrir período':'Cerrar período').'</button></form>';
            $rows.='<tr><td>'.h($x['period']).'</td><td>$'.number_format((float)($p['uf']??0),0,',','.').'</td><td>$'.number_format((float)($p['utm']??0),0,',','.').'</td><td>$'.number_format((float)($p['minimum_wage']??0),0,',','.').'</td><td>'.$action.'</td></tr>';
        }
        $flash=isset($_SESSION['flash'])?'<p class="notice">'.h($_SESSION['flash']).'</p>':'';unset($_SESSION['flash']);
        layout('Parámetros Previred','<div class="head"><div><h1>01 · Parámetros Previred</h1><p class="muted">Guardar un mes lo habilita para todas las empresas. El cierre protege su información histórica.</p></div>'.(periodAdministrator()?'<a class="button" href="?page=period-new">Nuevo período</a>':'').'</div>'.$flash.'<section class="card table-scroll"><table><thead><tr><th>Período</th><th>UF</th><th>UTM</th><th>Ingreso mínimo</th><th>Acción</th></tr></thead><tbody>'.$rows.'</tbody></table></section>');exit;
    }
    if ($page==='periods') {
        $available=$pdo->query('SELECT period FROM global_parameter_versions ORDER BY period DESC')->fetchAll(PDO::FETCH_COLUMN);
        $period=in_array($_GET['period']??'',$available,true)?$_GET['period']:($available[0]??'');
        $target=['variables'=>'variables-grid','variables-grid'=>'variables-grid','payslips'=>'payslips','summary'=>'summary','book'=>'book','lre'=>'lre'][$_GET['sheet']??'']??null;
        if ($period && $target) go($target.'&period='.rawurlencode($period));
        $rows='';foreach ($available as $p) $rows.='<tr><td>'.h($p).'</td><td><a href="?page=variables-grid&period='.h($p).'">Variables y cálculos</a> · <a href="?page=payslips&period='.h($p).'">Liquidaciones</a></td></tr>';
        layout('Períodos','<h1>Períodos disponibles</h1><section class="card"><table><tr><th>Período</th><th>Acciones</th></tr>'.$rows.'</table></section>');exit;
    }
    if ($page==='variables-save' && $_SERVER['REQUEST_METHOD']==='POST') {
        try {
            $period=(string)($_POST['period']??'');$pp=$periodService->companyPeriod($companyId,$period);
            if ((int)($_POST['period_id']??0)!==(int)$pp['id']) throw new RuntimeException('El período no corresponde a la empresa seleccionada.');
            $periodService->editable($period,function() use ($pdo,$periodService,$companyId,$period,$pp) {
                $allowed=array_column($periodService->rows($companyId,$period),null,'id');
                $fields=array_merge(PayrollPeriods::VARIABLE_FIELDS,PayrollPeriods::ALLOWANCE_OVERRIDE_FIELDS);$columns=implode(',',$fields);$systemManaged=['medical_leave_days','unpaid_leave_days','absent_hours','overtime_50','overtime_100','agreed_overtime_hours','agreed_overtime_value','advance'];$updates=implode(',',array_map(fn($f)=>in_array($f,$systemManaged,true)?$f.'=payroll_variables.'.$f:$f.'=VALUES('.$f.')',$fields));
                $save=$pdo->prepare('INSERT INTO payroll_variables(period_id,employee_id,'.$columns.') VALUES('.implode(',',array_fill(0,count($fields)+2,'?')).') ON DUPLICATE KEY UPDATE '.$updates);
                $workerIds=$_POST['worker_ids']??array_keys($_POST['medical_leave_days']??[]);
                foreach ($workerIds as $id) {
                    if (!isset($allowed[$id])) throw new RuntimeException('El trabajador no pertenece a esta empresa y período.');
                    $values=[(int)$pp['id'],(int)$id];foreach ($fields as $key) {
                        if (in_array($key,PayrollPeriods::ALLOWANCE_OVERRIDE_FIELDS,true)) {
                            $value=$_POST[$key][$id]??($allowed[$id][$key]??null);
                            $values[]=PayrollPeriods::allowanceOverride($value);continue;
                        }
                        if (in_array($key,$systemManaged,true)) {$managedValue=match($key){'advance'=>(float)($allowed[$id]['advance_legacy']??0),'absent_hours'=>(float)($allowed[$id]['absent_hours_legacy']??0),default=>(float)($allowed[$id][$key]??0)};$values[]=$key==='absent_hours'?PayrollPeriods::absentHours($managedValue):(int)round($managedValue);continue;}
                        if ($key==='absent_hours') {$values[]=PayrollPeriods::absentHours($_POST[$key][$id]??0);continue;}
                        $value=$key==='unpaid_leave_days'?0:($_POST[$key][$id]??0);if (!is_numeric($value)) throw new RuntimeException('Ingresa un valor numérico válido.');$values[]=(int)round((float)$value);
                    }
                    $save->execute($values);
                }
            });go('variables-grid&period='.rawurlencode($period));
        } catch (Throwable $e) {periodError($e);}
    }
    if (in_array($page,['attendance-shift-save','attendance-shift-delete'],true) && $_SERVER['REQUEST_METHOD']==='POST') {
        try {
            if(!ModulePermissions::allowed($pdo,$companyId,(string)$user['role'],'attendance'))throw new RuntimeException('Tu rol no tiene permiso para configurar turnos.',403);
            if (!$periodService->tableExists('employee_shift_assignments')) throw new RuntimeException('Falta la migración de turnos.');
            if (empty($_SESSION['period_csrf'])||!hash_equals($_SESSION['period_csrf'],(string)($_POST['csrf']??''))) throw new RuntimeException('La sesión del formulario venció. Recarga Registrar asistencia.');
            $date=(string)($_POST['work_date']??'');$dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date);if(!$dt||$dt->format('Y-m-d')!==$date)throw new RuntimeException('Fecha del turno inválida.');
            $period=substr($date,0,7);if($period!==(string)($_POST['period']??''))throw new RuntimeException('La fecha de inicio no corresponde al período seleccionado.');
            $periodService->attendanceEditable($period,function()use($pdo,$periodService,$page,$date,$companyId,$user){
                $day=$pdo->prepare('SELECT status FROM attendance_days WHERE company_id=? AND work_date=? FOR UPDATE');$day->execute([$companyId,$date]);if($day->fetchColumn()==='closed')throw new RuntimeException('El día está cerrado. Reábrelo antes de modificar turnos.');
                if($page==='attendance-shift-save'){
                    $employeeId=(int)($_POST['employee_id']??0);$kind=(string)($_POST['shift_kind']??'');if(!in_array($kind,['variable','night'],true))throw new RuntimeException('Tipo de turno inválido.');
                    $parse=function(string $value):DateTimeImmutable{$d=DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i',$value,new DateTimeZone('America/Santiago'));if(!$d||$d->format('Y-m-d\\TH:i')!==$value)throw new RuntimeException('Fecha u hora del turno inválida.');return $d;};
                    $start=$parse((string)($_POST['start_at']??''));$end=$parse((string)($_POST['end_at']??''));if($start->format('Y-m-d')!==$date||$end<=$start||($end->getTimestamp()-$start->getTimestamp())>86400)throw new RuntimeException('El turno debe comenzar en la fecha seleccionada y durar como máximo 24 horas.');
                    $break=filter_var($_POST['break_minutes']??null,FILTER_VALIDATE_INT);$duration=(int)(($end->getTimestamp()-$start->getTimestamp())/60);if($break===false||$break<0||$break>720||$break>$duration)throw new RuntimeException('La colación debe estar entre 0 minutos y la duración del turno.');
                    $rest=trim((string)($_POST['compensatory_rest_date']??''))?:null;if($rest!==null){$rd=DateTimeImmutable::createFromFormat('!Y-m-d',$rest);if(!$rd||$rd->format('Y-m-d')!==$rest||$rest===$date||!AttendanceSchedule::isSameWeek($date,$rest))throw new RuntimeException('El descanso compensatorio debe ser otro día de la misma semana.');$closed=$pdo->prepare('SELECT closed_at FROM global_period_closures WHERE period=? FOR UPDATE');$closed->execute([substr($rest,0,7)]);if($closed->fetchColumn())throw new RuntimeException('El período del descanso compensatorio está cerrado.');$restDay=$pdo->prepare('SELECT status FROM attendance_days WHERE company_id=? AND work_date=? FOR UPDATE');$restDay->execute([$companyId,$rest]);if($restDay->fetchColumn()==='closed')throw new RuntimeException('El día del descanso compensatorio está cerrado. Reábrelo antes de modificar el turno.');$conflict=$pdo->prepare('SELECT id FROM employee_shift_assignments WHERE company_id=? AND employee_id=? AND compensatory_rest_date=? AND work_date<>?');$conflict->execute([$companyId,$employeeId,$rest,$date]);if($conflict->fetchColumn())throw new RuntimeException('Este trabajador ya tiene otro turno asociado a ese descanso.');}
                    $employee=$pdo->prepare('SELECT * FROM employees WHERE id=? AND company_id=?');$employee->execute([$employeeId,$companyId]);$e=$employee->fetch();if(!$e||!AttendanceSchedule::employeeCurrent($e,$date))throw new RuntimeException('El trabajador no está vigente en la fecha del turno.');$restConflict=$pdo->prepare('SELECT id FROM employee_shift_assignments WHERE company_id=? AND employee_id=? AND compensatory_rest_date=? AND work_date<>?');$restConflict->execute([$companyId,$employeeId,$date,$date]);if($restConflict->fetchColumn())throw new RuntimeException('Esta fecha ya está vinculada como descanso compensatorio de otro turno.');
                    $sql='INSERT INTO employee_shift_assignments(company_id,employee_id,work_date,shift_kind,start_at,end_at,break_minutes,compensatory_rest_date,created_by) VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE shift_kind=VALUES(shift_kind),start_at=VALUES(start_at),end_at=VALUES(end_at),break_minutes=VALUES(break_minutes),compensatory_rest_date=VALUES(compensatory_rest_date),created_by=VALUES(created_by)';$pdo->prepare($sql)->execute([$companyId,$employeeId,$date,$kind,$start->format('Y-m-d H:i:s'),$end->format('Y-m-d H:i:s'),$break,$rest,(int)$user['id']]);
                }else{
                    $id=(int)($_POST['assignment_id']??0);$q=$pdo->prepare('SELECT * FROM employee_shift_assignments WHERE id=? AND company_id=? FOR UPDATE');$q->execute([$id,$companyId]);$assignment=$q->fetch();if(!$assignment||$assignment['work_date']!==$date)throw new RuntimeException('El turno ya no existe o corresponde a otra fecha.');
                    if(!empty($assignment['compensatory_rest_date'])){$q=$pdo->prepare('SELECT closed_at FROM global_period_closures WHERE period=?');$q->execute([substr($assignment['compensatory_rest_date'],0,7)]);if($q->fetchColumn())throw new RuntimeException('El período del descanso compensatorio está cerrado.');$q=$pdo->prepare('SELECT status FROM attendance_days WHERE company_id=? AND work_date=? FOR UPDATE');$q->execute([$companyId,$assignment['compensatory_rest_date']]);if($q->fetchColumn()==='closed')throw new RuntimeException('El día del descanso compensatorio está cerrado. Reábrelo antes de eliminar el turno.');}
                    $pdo->prepare('DELETE FROM employee_shift_assignments WHERE id=? AND company_id=?')->execute([$id,$companyId]);
                }
            });$_SESSION['flash']=$page==='attendance-shift-save'?'Turno programado correctamente.':'Turno eliminado.';$returnPage=(string)($_POST['return_page']??'');$employeeId=(int)($_POST['employee_id']??0);if($returnPage==='shift-planning')go('shift-planning&attendance_period='.rawurlencode($period).'&employee_id='.$employeeId);go('attendance&attendance_period='.rawurlencode($period).'&date='.rawurlencode($date));
        }catch(Throwable $e){if((string)($_POST['return_page']??'')==='shift-planning'){$_SESSION['flash']=$e->getMessage();$returnPeriod=(string)($_POST['period']??date('Y-m'));if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$returnPeriod))$returnPeriod=date('Y-m');go('shift-planning&attendance_period='.rawurlencode($returnPeriod).'&employee_id='.(int)($_POST['employee_id']??0));}periodError($e);}
    }
    if ($page==='attendance-worker-month-save' && $_SERVER['REQUEST_METHOD']==='POST') {
        try {
            $period=(string)($_POST['period']??'');PayrollPeriods::validatePeriod($period);$employeeId=(int)($_POST['employee_id']??0);$days=$_POST['days']??[];
            if(!is_array($days)||!$days)throw new RuntimeException('No hay novedades para guardar.');
            if(empty($_SESSION['period_csrf'])||!hash_equals($_SESSION['period_csrf'],(string)($_POST['csrf']??'')))throw new RuntimeException('La sesión del formulario venció. Recarga el módulo de asistencia.');
            $periodService->attendanceEditable($period,function()use($pdo,$period,$periodService,$employeeId,$days,$companyId,$user){
                $q=$pdo->prepare('SELECT * FROM employees WHERE id=? AND company_id=? FOR UPDATE');$q->execute([$employeeId,$companyId]);$employee=$q->fetch();if(!$employee)throw new RuntimeException('El trabajador no pertenece a esta empresa.');
                $assignments=[];$q=$pdo->prepare('SELECT * FROM employee_shift_assignments WHERE company_id=? AND ((work_date BETWEEN ? AND LAST_DAY(?)) OR (compensatory_rest_date BETWEEN ? AND LAST_DAY(?)))');$q->execute([$companyId,$period.'-01',$period.'-01',$period.'-01',$period.'-01']);$assignments=$q->fetchAll();$vacationDates=$periodService->tableExists('vacation_periods')?Vacation::activeDates($pdo,$companyId,$period)['dates']:[];
                $upsert=$pdo->prepare('INSERT INTO attendance_records(company_id,employee_id,work_date,status,absence_reason,is_exception,recognized_hours,lunch_amount,snack_amount,overtime_50_hours,overtime_100_hours,notes,created_by) VALUES(?,?,?, ?,NULL,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),absence_reason=VALUES(absence_reason),is_exception=VALUES(is_exception),lunch_amount=VALUES(lunch_amount),snack_amount=VALUES(snack_amount),overtime_50_hours=VALUES(overtime_50_hours),overtime_100_hours=VALUES(overtime_100_hours),notes=VALUES(notes),created_by=VALUES(created_by)');
                $delete=$pdo->prepare('DELETE FROM attendance_records WHERE company_id=? AND employee_id=? AND work_date=? AND check_in IS NULL AND check_out IS NULL AND recognized_hours IS NULL');$dayLock=$pdo->prepare('SELECT status,day_type FROM attendance_days WHERE company_id=? AND work_date=? FOR UPDATE');
                foreach($days as $date=>$data){$date=(string)$date;$dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date);if(!$dt||$dt->format('Y-m-d')!==$date||substr($date,0,7)!==$period)throw new RuntimeException('Una novedad contiene una fecha inválida o fuera del mes.');if(!is_array($data))throw new RuntimeException('Formato de novedad inválido.');if(isset($vacationDates[$date][$employeeId]))throw new RuntimeException('El '.date('d/m/Y',strtotime($date)).' está cubierto por vacaciones registradas. Corrige primero el período en el menú Vacaciones si es necesario.');
                    $dayLock->execute([$companyId,$date]);$day=$dayLock->fetch();if(($day['status']??'')==='closed')throw new RuntimeException('El día '.$date.' está cerrado. Solo un administrador puede reabrirlo.');
                    $entry=AttendanceSchedule::roster([$employee],$assignments,$date,true)[$employeeId]??null;$existingQ=$pdo->prepare('SELECT * FROM attendance_records WHERE company_id=? AND employee_id=? AND work_date=? FOR UPDATE');$existingQ->execute([$companyId,$employeeId,$date]);$existing=$existingQ->fetch();
                    $weekend=in_array((int)$dt->format('N'),[6,7],true);if(!$entry&&!$existing&&(!$weekend||!AttendanceSchedule::employeeEmployedOn($employee,$date)))throw new RuntimeException('No existe turno ni registro previo para '.$date.'. En fines de semana solo se permiten novedades excepcionales de trabajadores vigentes.');if(($entry['status']??'')==='compensatory_rest')throw new RuntimeException('El descanso compensatorio se determina desde el turno nocturno y no requiere novedad.');
                    $status=(string)($data['status']??'present');if(!in_array($status,['present','absent','permission','vacation','other'],true))throw new RuntimeException('La situación seleccionada no se puede ingresar desde este formulario. Las licencias médicas se mantienen en su registro existente.');
                    if(($day['day_type']??'')==='non_working'&&!$entry&&!$existing&&!$weekend)throw new RuntimeException('Esta fecha está marcada como no laborable y no tiene un turno excepcional asignado.');
                    $amount=static function(string $key)use($data):int{$raw=$data[$key]??'0';if(!is_scalar($raw)||!preg_match('/^\d{1,12}$/D',(string)$raw))throw new RuntimeException('Almuerzo y merienda deben ser pesos enteros no negativos.');return (int)$raw;};
                    $lunch=$amount('lunch_amount');$snack=$amount('snack_amount');
                    // Overtime is now entered only through its dedicated module. Preserve
                    // legacy attendance values when editing other fields so nothing is lost.
                    $ot50=(float)($existing['overtime_50_hours']??0);$ot100=(float)($existing['overtime_100_hours']??0);
                    $notes=trim((string)($data['notes']??''));if(mb_strlen($notes)>255)throw new RuntimeException('La observación no puede superar 255 caracteres.');
                    if($existing&&($existing['status']??'')==='medical_leave')continue;
                    $hasExtra=$lunch||$snack||$ot50||$ot100||$notes!==''||$status!=='present';if(!$hasExtra){if($existing)$delete->execute([$companyId,$employeeId,$date]);continue;}
                    $recognized=$existing['recognized_hours']??null;$upsert->execute([$companyId,$employeeId,$date,$status,$status!=='present'?1:0,$recognized,$lunch,$snack,$ot50,$ot100,$notes?:null,(int)$user['id']]);
                }
            });$_SESSION['flash']='Novedades guardadas. La asistencia normal se infiere desde los turnos y no genera filas artificiales.';go('attendance&attendance_period='.rawurlencode($period).'&employee_id='.$employeeId);
        }catch(Throwable $e){periodError($e);}
    }
    if (in_array($page,['attendance-day-save','attendance-save','attendance-delete','attendance-day-close','attendance-day-reopen'],true) && $_SERVER['REQUEST_METHOD']==='POST') {
        try {
            if (!$periodService->tableExists('attendance_records')) throw new RuntimeException('Falta la migración de asistencia.');
            if (!$periodService->tableExists('employee_shift_assignments')) throw new RuntimeException('Falta la migración de turnos fijos y variables.');
            $date=(string)($_POST['work_date']??'');
            if ($page==='attendance-delete') {$q=$pdo->prepare('SELECT work_date FROM attendance_records WHERE id=? AND company_id=?');$q->execute([(int)($_POST['id']??0),$companyId]);$date=(string)$q->fetchColumn();}
            $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
            if (!$dt||$dt->format('Y-m-d')!==$date) throw new RuntimeException('Fecha de asistencia inválida.');
            $period=substr($date,0,7);if ($period!==(string)($_POST['period']??'')) throw new RuntimeException('La fecha no pertenece al período seleccionado.');
            if (empty($_SESSION['period_csrf'])||!hash_equals($_SESSION['period_csrf'],(string)($_POST['csrf']??''))) throw new RuntimeException('La sesión del formulario venció. Recarga el módulo de asistencia.');
            if ($page==='attendance-day-reopen') periodRequireAdministrator();
            $periodService->attendanceEditable($period,function() use ($pdo,$periodService,$page,$date,$period,$companyId,$user) {
                if (!$periodService->tableExists('attendance_days')) throw new RuntimeException('Falta la migración de calendario de asistencia.');
                $dayQ=$pdo->prepare('SELECT * FROM attendance_days WHERE company_id=? AND work_date=? FOR UPDATE');$dayQ->execute([$companyId,$date]);$day=$dayQ->fetch();
                if (in_array($page,['attendance-day-save','attendance-save','attendance-delete'],true)&&($day['status']??'')==='closed') throw new RuntimeException('Este día está cerrado. Solo un administrador puede reabrirlo antes de editar.');
                if ($page==='attendance-day-close') {
                    if (!$day) {$pdo->prepare("INSERT INTO attendance_days(company_id,work_date,day_type,status) VALUES(?,?,'working','open')")->execute([$companyId,$date]);$dayQ->execute([$companyId,$date]);$day=$dayQ->fetch();}
                    $pdo->prepare("UPDATE attendance_days SET status='closed',closed_by=?,closed_at=NOW() WHERE company_id=? AND work_date=?")->execute([(int)$user['id'],$companyId,$date]);return;
                }
                if ($page==='attendance-day-reopen') {
                    if (!$day||$day['status']!=='closed') throw new RuntimeException('El día no está cerrado.');
                    $pdo->prepare("UPDATE attendance_days SET status='open',closed_by=NULL,closed_at=NULL WHERE company_id=? AND work_date=?")->execute([$companyId,$date]);
                    $log=$pdo->prepare('INSERT INTO audit_logs(company_id,user_id,action,entity_type,entity_id,payload_json) VALUES(?,?,?,?,?,?)');$log->execute([$companyId,(int)$user['id'],'attendance-day-reopen','attendance_day',(int)$day['id'],json_encode(['work_date'=>$date,'previous_closed_at'=>$day['closed_at']],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);return;
                }
                if ($page==='attendance-delete') {$pdo->prepare('DELETE FROM attendance_records WHERE id=? AND company_id=?')->execute([(int)$_POST['id'],$companyId]);return;}
                $q=$pdo->prepare('SELECT * FROM employees WHERE company_id=? ORDER BY full_name');$q->execute([$companyId]);$allEmployees=$q->fetchAll();$q=$pdo->prepare('SELECT * FROM employee_shift_assignments WHERE company_id=? AND (work_date=? OR compensatory_rest_date=?)');$q->execute([$companyId,$date,$date]);$assignments=$q->fetchAll();$roster=AttendanceSchedule::roster($allEmployees,$assignments,$date);$employeeMap=[];foreach($allEmployees as $employee)if(AttendanceSchedule::employeeCurrent($employee,$date))$employeeMap[(int)$employee['id']]=$employee;
                $employees=[];
                if($page==='attendance-day-save'){
                    $requestedDayType=in_array($_POST['day_type']??'', ['working','non_working'],true)?$_POST['day_type']:'working';
                    if($requestedDayType==='non_working')$employees=$employeeMap;else foreach($roster as $id=>$entry)$employees[$id]=$entry['employee'];
                    $q=$pdo->prepare('SELECT DISTINCT e.* FROM attendance_records a JOIN employees e ON e.id=a.employee_id WHERE a.company_id=? AND a.work_date=?');$q->execute([$companyId,$date]);foreach($q->fetchAll() as $employee)$employees[(int)$employee['id']]=$employee;
                }else{
                    $id=(int)($_POST['employee_id']??0);if(!isset($employeeMap[$id]))throw new RuntimeException('El trabajador no está vigente para esta fecha.');$employees=[$id=>$employeeMap[$id]];
                }
                if ($page==='attendance-day-save') {
                    $type=in_array($_POST['day_type']??'', ['working','non_working'],true)?$_POST['day_type']:'working';
                    $pdo->prepare("INSERT INTO attendance_days(company_id,work_date,day_type,status,notes) VALUES(?,?,?,'open',?) ON DUPLICATE KEY UPDATE day_type=VALUES(day_type),notes=VALUES(notes)")->execute([$companyId,$date,$type,trim((string)($_POST['day_notes']??''))?:null]);
                }
                $vacationDates=$periodService->tableExists('vacation_periods')?Vacation::activeDates($pdo,$companyId,$period)['dates']:[];$save=$pdo->prepare('INSERT INTO attendance_records(company_id,employee_id,work_date,check_in,check_out,status,absence_reason,is_exception,recognized_hours,lunch_amount,snack_amount,notes,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE check_in=VALUES(check_in),check_out=VALUES(check_out),status=VALUES(status),absence_reason=VALUES(absence_reason),is_exception=VALUES(is_exception),recognized_hours=VALUES(recognized_hours),lunch_amount=VALUES(lunch_amount),snack_amount=VALUES(snack_amount),notes=VALUES(notes),created_by=VALUES(created_by)');
                $stored=0;
                foreach ($employees as $e) {
                    $id=(int)$e['id'];if(isset($vacationDates[$date][$id]))throw new RuntimeException('El trabajador tiene vacaciones registradas el '.date('d/m/Y',strtotime($date)).'. Corrige primero el período en el menú Vacaciones si es necesario.');$value=static fn($key,$default='')=>$page==='attendance-save'?($_POST[$key]??$default):($_POST[$key][$id]??$default);
                    $rosterEntry=$roster[$id]??null;$defaultStatus=($rosterEntry['status']??'')==='compensatory_rest'?'compensatory_rest':($page==='attendance-day-save'&&($_POST['day_type']??'working')==='non_working'?'not_recorded':'present');$status=$value('status',$defaultStatus);if ($status==='not_recorded'&&$page==='attendance-day-save'&&($_POST['day_type']??'working')==='non_working') {$pdo->prepare('DELETE FROM attendance_records WHERE company_id=? AND employee_id=? AND work_date=?')->execute([$companyId,$id,$date]);continue;}if (!in_array($status,['present','absent','medical_leave','permission','vacation','other','compensatory_rest'],true)) throw new RuntimeException('Situación de asistencia inválida.');if($status==='compensatory_rest'&&($rosterEntry['status']??'')!=='compensatory_rest')throw new RuntimeException('El descanso compensatorio debe provenir de un turno nocturno programado.');
                    $in=$status==='present'?trim((string)$value('check_in')):'';$out=$status==='present'?trim((string)$value('check_out')):'';
                    foreach ([$in,$out] as $time) if ($time!==''&&!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$time)) throw new RuntimeException('Hora inválida.');
                    $overnight=!empty($rosterEntry['shift']['start_at'])&&!empty($rosterEntry['shift']['end_at'])&&substr((string)$rosterEntry['shift']['end_at'],0,10)>substr((string)$rosterEntry['shift']['start_at'],0,10);
                    if ($in!==''&&$out!==''&&$out<=$in&&!$overnight) throw new RuntimeException('La salida debe ser posterior al ingreso.');
                    $recognized=null;if($status==='present'&&isset($_POST['recognized_hours'][$id])){$raw=trim((string)$_POST['recognized_hours'][$id]);if($raw===''){$recognized=$rosterEntry['scheduled_hours']??null;}elseif(!is_numeric($raw)||(float)$raw<0||(float)$raw>24)throw new RuntimeException('Las horas reconocidas deben estar entre 0 y 24.');else $recognized=round((float)$raw,2);}elseif($status==='present')$recognized=$rosterEntry['scheduled_hours']??null;
                    if($status==='compensatory_rest'){$in=$out='';$recognized=null;}
                    $save->execute([$companyId,$id,$date,$in!==''?$in.':00':null,$out!==''?$out.':00':null,$status,trim((string)$value('absence_reason'))?:null,$status!=='present'?1:0,$recognized,max(0,(int)round((float)$value('lunch_amount',0))),max(0,(int)round((float)$value('snack_amount',0))),trim((string)$value('notes'))?:null,(int)$_SESSION['user']['id']]);
                    $stored++;
                }
                if ($page==='attendance-day-save') {
                    $existing=(int)$pdo->query('SELECT COUNT(*) FROM attendance_records WHERE company_id='.(int)$companyId.' AND work_date='.$pdo->quote($date))->fetchColumn();
                    $pending=0;$expectedRoster=$type==='non_working'?array_filter($roster,fn($entry)=>!empty($entry['assignment'])||($entry['status']??'')==='compensatory_rest'):$roster;foreach($expectedRoster as $id=>$entry)if(($entry['status']??'')!=='compensatory_rest'){$check=$pdo->prepare('SELECT 1 FROM attendance_records WHERE company_id=? AND employee_id=? AND work_date=?');$check->execute([$companyId,$id,$date]);if(!$check->fetchColumn())$pending++;}$status=$expectedRoster&&$pending===0?'complete':'open';
                    $pdo->prepare('UPDATE attendance_days SET status=? WHERE company_id=? AND work_date=?')->execute([$status,$companyId,$date]);
                }
            });$_SESSION['flash']=match($page){'attendance-day-close'=>'Día cerrado. Quedó bloqueado para nuevas modificaciones.','attendance-day-reopen'=>'Día reabierto. La acción quedó registrada en auditoría.',default=>'Nómina del día guardada y actualizada.'};go('attendance&attendance_period='.rawurlencode($period).'&date='.rawurlencode($date));
        } catch (Throwable $e) {periodError($e);}
    }
}
require_once __DIR__.'/PayrollReports.php';
