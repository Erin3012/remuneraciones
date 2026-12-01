<?php
declare(strict_types=1);
require_once __DIR__.'/CompanyLoanSchedule.php';

function companyLoanRequireTables(): void {
    global $periodService;
    if (!$periodService->tableExists('company_loans') || !$periodService->tableExists('company_loan_installments')) {
        throw new RuntimeException('Falta instalar el módulo de préstamos. Ejecuta database/migration_company_loans.sql en la base de datos.');
    }
}

if ($user && in_array($page,['loans','loan-create','loan-cancel','loan-postpone'],true)) {
    try { companyLoanRequireTables(); } catch (Throwable $e) { periodError($e,503); }
    $_SESSION['loan_csrf']??=bin2hex(random_bytes(32));
    $period=(string)($_REQUEST['period']??($_GET['period']??''));
    if ($period==='') $period=(string)($pdo->query('SELECT period FROM global_parameter_versions ORDER BY period DESC LIMIT 1')->fetchColumn()?:date('Y-m'));
    try { PayrollPeriods::validatePeriod($period); } catch(Throwable $e) { periodError($e); }

    if ($_SERVER['REQUEST_METHOD']==='POST' && in_array($page,['loan-create','loan-cancel','loan-postpone'],true)) {
        try {
            if (empty($_SESSION['loan_csrf']) || !hash_equals($_SESSION['loan_csrf'],(string)($_POST['csrf']??''))) throw new RuntimeException('El formulario venció. Recarga la página.');
            periodRequireAdministrator();
            $period=(string)($_POST['period']??'');PayrollPeriods::validatePeriod($period);
            $companyId=(int)$user['company_id'];
            $periodService->attendanceEditable($period,function() use ($pdo,$period,$companyId,$page,$user,$periodService) {
                if ($page==='loan-cancel') {
                    $loanId=(int)($_POST['loan_id']??0);
                    $q=$pdo->prepare('SELECT id,employee_id,status FROM company_loans WHERE id=? AND company_id=? FOR UPDATE');$q->execute([$loanId,$companyId]);$loan=$q->fetch();
                    if (!$loan || $loan['status']!=='active') throw new RuntimeException('El préstamo no existe o ya no está activo.');
                    $pdo->prepare("UPDATE company_loan_installments SET status='cancelled' WHERE loan_id=? AND status='pending'")->execute([$loanId]);
                    $pdo->prepare("UPDATE company_loans SET status='cancelled' WHERE id=? AND company_id=?")->execute([$loanId,$companyId]);
                    $payload=['loan_id'=>$loanId,'period'=>$period,'employee_id'=>(int)$loan['employee_id']];
                    $pdo->prepare('INSERT INTO audit_logs(company_id,user_id,action,entity_type,entity_id,payload_json) VALUES(?,?,?,?,?,?)')->execute([$companyId,(int)$user['id'],'company-loan-cancel','company_loan',$loanId,json_encode($payload,JSON_THROW_ON_ERROR)]);
                    return;
                }

                if ($page==='loan-postpone') {
                    $loanId=(int)($_POST['loan_id']??0);
                    $q=$pdo->prepare('SELECT id,employee_id,status FROM company_loans WHERE id=? AND company_id=? FOR UPDATE');$q->execute([$loanId,$companyId]);$loan=$q->fetch();
                    if(!$loan||$loan['status']!=='active')throw new RuntimeException('El préstamo no existe o no tiene cuotas pendientes.');
                    $q=$pdo->prepare("SELECT id,installment_number,due_period,status FROM company_loan_installments WHERE loan_id=? AND status='pending' AND due_period>=? ORDER BY due_period,installment_number FOR UPDATE");$q->execute([$loanId,$period]);
                    $moves=CompanyLoanSchedule::postponePending($q->fetchAll(),$period);
                    $affectedPeriods=array_values(array_unique(array_merge(array_column($moves,'old_due_period'),array_column($moves,'new_due_period'))));sort($affectedPeriods,SORT_STRING);
                    foreach($affectedPeriods as $affectedPeriod){$closed=$pdo->prepare('SELECT closed_at FROM global_period_closures WHERE period=? FOR UPDATE');$closed->execute([$affectedPeriod]);if($closed->fetchColumn())throw new RuntimeException('No se puede postergar: el período '.$affectedPeriod.' está cerrado. Reábrelo antes de cambiar las cuotas.');}
                    $update=$pdo->prepare('UPDATE company_loan_installments SET due_period=? WHERE id=? AND loan_id=? AND status=\'pending\'');
                    foreach($moves as $move)$update->execute([$move['new_due_period'],$move['id'],$loanId]);
                    $payload=['loan_id'=>$loanId,'employee_id'=>(int)$loan['employee_id'],'from_period'=>$period,'moved_installments'=>$moves];
                    $pdo->prepare('INSERT INTO audit_logs(company_id,user_id,action,entity_type,entity_id,payload_json) VALUES(?,?,?,?,?,?)')->execute([$companyId,(int)$user['id'],'company-loan-postpone','company_loan',$loanId,json_encode($payload,JSON_THROW_ON_ERROR)]);
                    return;
                }

                $employeeId=(int)($_POST['employee_id']??0);$principalRaw=(string)($_POST['principal']??'');$mode=(string)($_POST['schedule_mode']??'count');
                $startPeriod=trim((string)($_POST['start_period']??$period));
                PayrollPeriods::validatePeriod($startPeriod);
                if($startPeriod<$period)throw new RuntimeException('El inicio del descuento debe ser el período seleccionado o uno posterior.');
                $startClosure=$pdo->prepare('SELECT closed_at FROM global_period_closures WHERE period=? FOR UPDATE');$startClosure->execute([$startPeriod]);$startClosureRow=$startClosure->fetch();
                if($startClosureRow&&$startClosureRow['closed_at'])throw new RuntimeException('El período '.$startPeriod.' está cerrado. Reábrelo antes de programar el inicio del descuento.');
                if (!preg_match('/^[1-9]\d{0,13}$/D',$principalRaw)) throw new RuntimeException('El monto total debe ser un número entero de pesos mayor que cero.');
                $principal=(int)$principalRaw;if ($principal>9000000000000) throw new RuntimeException('El monto total supera el máximo permitido.');
                $lastDay=date('Y-m-t',strtotime($startPeriod.'-01'));$q=$pdo->prepare("SELECT id FROM employees WHERE id=? AND company_id=? AND (status='Activo' OR termination_date BETWEEN ? AND ?) AND (hire_date IS NULL OR hire_date<=?) AND (termination_date IS NULL OR termination_date>=?)");$q->execute([$employeeId,$companyId,$startPeriod.'-01',$lastDay,$lastDay,$startPeriod.'-01']);
                if (!$q->fetchColumn()) throw new RuntimeException('Selecciona un trabajador activo de esta empresa.');
                if ($mode==='count') {
                    $count=(int)($_POST['installment_count']??0);if ($count<1||$count>120) throw new RuntimeException('El número de cuotas debe estar entre 1 y 120.');
                    $installment=(int)ceil($principal/$count);
                } elseif ($mode==='amount') {
                    $raw=(string)($_POST['installment_amount']??'');if (!preg_match('/^[1-9]\d{0,13}$/D',$raw)) throw new RuntimeException('El valor de cuota debe ser un número entero de pesos mayor que cero.');
                    $installment=(int)$raw;if ($installment>$principal) throw new RuntimeException('El valor de la cuota no puede superar el monto del préstamo.');
                    $count=(int)ceil($principal/$installment);if ($count>120) throw new RuntimeException('El plan supera las 120 cuotas. Aumenta el valor de la cuota.');
                } else throw new RuntimeException('Selecciona cómo quieres definir las cuotas.');
                $notes=trim((string)($_POST['notes']??''));if (mb_strlen($notes)>500) throw new RuntimeException('La observación admite hasta 500 caracteres.');
                $pdo->prepare("INSERT INTO company_loans(company_id,employee_id,principal,installment_amount,installment_count,start_period,status,notes,created_by) VALUES(?,?,?,?,?,?,'active',?,?)")->execute([$companyId,$employeeId,$principal,$installment,$count,$startPeriod,$notes?:null,(int)$user['id']]);
                $loanId=(int)$pdo->lastInsertId();$remaining=$principal;$date=DateTimeImmutable::createFromFormat('!Y-m-d',$startPeriod.'-01');$insert=$pdo->prepare("INSERT INTO company_loan_installments(loan_id,employee_id,installment_number,due_period,amount) VALUES(?,?,?,?,?)");
                for($n=1;$n<=$count;$n++){$amount=min($installment,$remaining);$due=$date->modify('+'.($n-1).' months')->format('Y-m');$insert->execute([$loanId,$employeeId,$n,$due,$amount]);$remaining-=$amount;}
                $payload=['loan_id'=>$loanId,'employee_id'=>$employeeId,'principal'=>$principal,'installment_amount'=>$installment,'installment_count'=>$count,'start_period'=>$startPeriod];
                $pdo->prepare('INSERT INTO audit_logs(company_id,user_id,action,entity_type,entity_id,payload_json) VALUES(?,?,?,?,?,?)')->execute([$companyId,(int)$user['id'],'company-loan-create','company_loan',$loanId,json_encode($payload,JSON_THROW_ON_ERROR)]);
            });
            $_SESSION['flash']=match($page){'loan-cancel'=>'Préstamo cancelado. Las cuotas ya liquidadas se conservaron.','loan-postpone'=>'Cuotas pendientes postergadas un mes. Las ya descontadas no se modificaron.','loan-create'=>'Préstamo registrado. Calcula el período inicial para aplicar automáticamente la primera cuota.',default=>'Cambio guardado.'};
            go('loans&period='.rawurlencode($period));
        } catch(Throwable $e) { periodError($e); }
    }

    if ($page==='loans') {
        $companyId=(int)$user['company_id'];
        $q=$pdo->prepare('SELECT l.*,e.rut,e.full_name,(SELECT COALESCE(SUM(i.amount),0) FROM company_loan_installments i WHERE i.loan_id=l.id AND i.status="paid") paid_total,(SELECT COALESCE(SUM(i.amount),0) FROM company_loan_installments i WHERE i.loan_id=l.id AND i.status="pending") pending_total,(SELECT COUNT(*) FROM company_loan_installments i WHERE i.loan_id=l.id AND i.status="paid") paid_count,(SELECT COUNT(*) FROM company_loan_installments i WHERE i.loan_id=l.id AND i.status="pending") pending_count FROM company_loans l JOIN employees e ON e.id=l.employee_id WHERE l.company_id=? ORDER BY FIELD(l.status,"active","completed","cancelled"),e.full_name,l.created_at DESC');$q->execute([$companyId]);$loans=$q->fetchAll();
        $installmentsByLoan=[];if($loans){$ids=array_map(static fn($l)=>(int)$l['id'],$loans);$marks=implode(',',array_fill(0,count($ids),'?'));$q=$pdo->prepare("SELECT loan_id,installment_number,due_period,amount,status FROM company_loan_installments WHERE loan_id IN ($marks) ORDER BY due_period,installment_number");$q->execute($ids);foreach($q->fetchAll() as $i)$installmentsByLoan[(int)$i['loan_id']][]=$i;}
        $employeesQuery=$pdo->prepare("SELECT id,rut,full_name FROM employees WHERE company_id=? AND (status='Activo' OR termination_date BETWEEN ? AND ?) AND (hire_date IS NULL OR hire_date<=?) AND (termination_date IS NULL OR termination_date>=?) ORDER BY full_name");$employeesQuery->execute([$companyId,$period.'-01',date('Y-m-t',strtotime($period.'-01')),date('Y-m-t',strtotime($period.'-01')),$period.'-01']);$options='';foreach($employeesQuery->fetchAll() as $e)$options.='<option value="'.(int)$e['id'].'">'.h($e['full_name'].' · '.$e['rut']).'</option>';
        $renderLoanRows=static function(array $items,bool $historyMode=false) use ($installmentsByLoan,$period): string {
            $rows='';
            foreach($items as $loan){
                $loanId=(int)$loan['id'];$remaining=max(0,(int)$loan['pending_total']);$state=['active'=>'Vigente','completed'=>'Pagado','cancelled'=>'Cancelado'][$loan['status']]??$loan['status'];$loanInstallments=$installmentsByLoan[$loanId]??[];
                $pending=array_values(array_filter($loanInstallments,static fn($i)=>$i['status']==='pending'));
                $current=array_values(array_filter($pending,static fn($i)=>$i['due_period']===$period));
                $next=$current[0]??($pending[0]??null);
                $installmentLabel=$next?(int)$next['installment_number'].' de '.(int)$loan['installment_count']:($historyMode?(int)($loan['paid_count']??0).' de '.(int)$loan['installment_count'].' pagadas':'Sin cuotas pendientes');
                $amountLabel=$next?'$'.number_format((int)$next['amount'],0,',','.'): '—';
                $plan='';foreach($loanInstallments as $i){$installmentState=['pending'=>'Pendiente','paid'=>'Descontada','cancelled'=>'Cancelada'][$i['status']]??$i['status'];$plan.='<tr><td>'.(int)$i['installment_number'].'</td><td>'.h($i['due_period']).'</td><td>$'.number_format((int)$i['amount'],0,',','.').'</td><td>'.h($installmentState).'</td></tr>';}
                $details='<details class="loan-installments"><summary>Ver '.(int)$loan['installment_count'].' cuotas</summary><div class="table-scroll"><table><thead><tr><th>N.º</th><th>Período</th><th>Monto</th><th>Estado</th></tr></thead><tbody>'.$plan.'</tbody></table></div>'.(!empty($loan['notes'])?'<p>'.h($loan['notes']).'</p>':'').'</details>';
                $actions=$details;
                if(!$historyMode&&$loan['status']==='active'&&periodAdministrator()){
                    $pendingFromPeriod=array_filter($pending,static fn($i)=>$i['due_period']>=$period);
                    if($pendingFromPeriod)$actions.='<form class="inline-form loan-postpone-form" method="post" action="?page=loan-postpone" onsubmit="return confirm(\'Se moverán un mes todas las cuotas pendientes desde '.$period.'. Las cuotas ya descontadas quedarán intactas. ¿Continuar?\')"><input type="hidden" name="csrf" value="'.h($_SESSION['loan_csrf']).'"><input type="hidden" name="period" value="'.h($period).'"><input type="hidden" name="loan_id" value="'.$loanId.'"><button class="secondary">Postergar</button></form>';
                    $actions.='<form class="inline-form" method="post" action="?page=loan-cancel" onsubmit="return confirm(\'¿Cancelar las cuotas pendientes de este préstamo?\')"><input type="hidden" name="csrf" value="'.h($_SESSION['loan_csrf']).'"><input type="hidden" name="period" value="'.h($period).'"><input type="hidden" name="loan_id" value="'.$loanId.'"><button class="secondary">Cancelar</button></form>';
                }
                $rows.='<tr><td><strong>'.h($loan['full_name']).'</strong><small>'.h($loan['rut']).'</small></td><td><strong>Préstamo empresa</strong><small>Monto original $'.number_format((int)$loan['principal'],0,',','.').($historyMode?' · '.$state:'').'</small></td><td><strong>'.$installmentLabel.'</strong><small>'.$amountLabel.'</small></td><td><strong>$'.number_format($remaining,0,',','.').'</strong></td><td>'.$actions.'</td></tr>';
            }
            return $rows;
        };
        $currentLoans=array_values(array_filter($loans,static fn($loan)=>$loan['status']==='active'));
        $historyLoans=array_values(array_filter($loans,static fn($loan)=>$loan['status']!=='active'));
        $activeRows=$renderLoanRows($currentLoans);$historyRows=$renderLoanRows($historyLoans,true);
        $flash=isset($_SESSION['flash'])?'<p class="notice">'.h($_SESSION['flash']).'</p>':'';unset($_SESSION['flash']);$form='';
        if(periodAdministrator())$form='<dialog class="entry-dialog loan-entry-dialog" id="loan-entry-dialog" aria-labelledby="loan-entry-title"><section class="card"><div class="head loan-entry-heading"><div><p class="eyebrow">DESCUENTOS · PRÉSTAMOS</p><h2 id="loan-entry-title">Registrar préstamo</h2></div><button type="button" class="secondary" data-loan-dialog-close>Cerrar</button></div><p class="muted">El descuento comenzará en el mes que indiques. Por defecto se usa el período seleccionado ('.h($period).').</p><form method="post" action="?page=loan-create" class="grid loan-entry-form"><input type="hidden" name="csrf" value="'.h($_SESSION['loan_csrf']).'"><input type="hidden" name="period" value="'.h($period).'"> <label>Trabajador<select name="employee_id" required><option value="">Seleccionar trabajador</option>'.$options.'</select></label><label>Monto total ($)<input name="principal" type="number" min="1" step="1" required></label><label>Inicio del descuento<input name="start_period" type="month" min="'.h($period).'" value="'.h($period).'" required></label><label>Definir cuotas<select name="schedule_mode" id="loan-schedule-mode"><option value="count">Por número de cuotas</option><option value="amount">Por valor mensual</option></select></label><label class="loan-count-field">Cantidad de cuotas<input name="installment_count" type="number" min="1" max="120" step="1" value="1" required></label><label class="loan-amount-field" hidden>Valor de cada cuota ($)<input name="installment_amount" type="number" min="1" step="1"></label><label>Observación<input name="notes" maxlength="500" placeholder="Opcional"></label><div class="loan-form-actions"><button type="button" class="secondary" data-loan-dialog-close>Cancelar</button><button class="primary">Crear préstamo y cuotas</button></div></form></section></dialog>';
        $historySection=$historyLoans?'<details class="loan-history"><summary>Historial de cuotas y préstamos terminados · '.count($historyLoans).'</summary><div class="table-scroll loan-table-scroll"><table class="loan-schedule-table"><thead><tr><th>Trabajador</th><th>Préstamo</th><th>Cuota</th><th>Saldo</th><th>Detalle</th></tr></thead><tbody>'.$historyRows.'</tbody></table></div></details>':'';
        $body='<div class="head loan-page-heading"><div><p class="eyebrow">DESCUENTOS · CUOTAS DEL MES</p><h1>Préstamos empresa</h1><p class="muted">Cuotas programadas y saldo pendiente. Período seleccionado: <strong>'.h($period).'</strong>.</p></div><div class="loan-page-actions">'.(periodAdministrator()?'<button type="button" class="primary" data-loan-dialog-open>+ Registrar préstamo</button>':'').'<form method="get"><input type="hidden" name="page" value="loans"><label>Período<input type="month" name="period" value="'.h($period).'" required></label><button class="secondary">Ver período</button></form></div></div>'.$flash.'<section class="card loan-schedule-section"><div class="head"><div><p class="eyebrow">DETALLE DE REGISTROS</p><h2>Cuotas de '.h($period).'</h2></div></div><div class="table-scroll loan-table-scroll"><table class="loan-schedule-table"><thead><tr><th>Trabajador</th><th>Préstamo</th><th>Cuota actual</th><th>Saldo</th><th>Acciones</th></tr></thead><tbody>'.($activeRows?:'<tr><td colspan="5">No hay préstamos vigentes registrados.</td></tr>').'</tbody></table></div>'.$historySection.'</section><p class="loan-schedule-note">Las cuotas pendientes se incorporan al descuento “Préstamo empresa” al calcular el período. “Postergar” mueve un mes las cuotas pendientes desde '.$period.'; las cuotas ya descontadas no cambian. La postergación se bloquea si algún período afectado está cerrado y queda registrada en auditoría.</p>'.$form.'<link rel="stylesheet" href="loan-ui.css?v=20261029-2">'.($form?'<script src="loan-dialog.js?v=20261029-1" defer></script>':'');
        layout('Préstamos empresa',$body);exit;
    }
}
