<?php
declare(strict_types=1);

/** Dated partial-hour absences; monthly hours feed the existing payroll deduction. */
final class UnworkedHoursController {
    private const REASONS = [
        'late_arrival' => 'Atraso',
        'early_departure' => 'Salida anticipada',
        'other' => 'Otro tiempo no trabajado',
    ];

    public function __construct(private PDO $pdo, private PayrollPeriods $periodService) {}

    public function dispatch(string $page, array $user): bool {
        if (!in_array($page, ['unworked-hours','unworked-hours-save','unworked-hours-delete'], true)) return false;
        if (!in_array($user['role'] ?? '', ['admin','operator'], true)) $this->fail('Tu rol no puede administrar horas no trabajadas.',403);
        if (!$this->periodService->tableExists('unworked_hours_entries')) $this->fail('Falta aplicar database/migration_unworked_hours.sql antes de usar este módulo.',503);
        if ($page==='unworked-hours-save') $this->save($user);
        if ($page==='unworked-hours-delete') $this->delete($user);
        $this->render($user);
    }

    private function fail(string $message,int $status=422): never {
        http_response_code($status);
        layout('Horas no trabajadas','<section class="card"><h1>No se pudo completar la acción</h1><p class="error">'.h($message).'</p><a class="button secondary" href="?page=unworked-hours">Volver al módulo</a></section>');
        exit;
    }

    private function csrf(): void {
        if (empty($_SESSION['period_csrf'])||!hash_equals((string)$_SESSION['period_csrf'],(string)($_POST['csrf']??''))) throw new RuntimeException('La sesión venció. Recarga Horas no trabajadas.');
    }

    private function render(array $user): never {
        $_SESSION['period_csrf']??=bin2hex(random_bytes(24));
        $company=(int)$user['company_id'];$period=(string)($_GET['period']??$this->currentPeriod());
        if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$period))$period=$this->currentPeriod();
        $payrollReady=true;$periodUnavailableReason='';
        try{$this->periodService->companyPeriod($company,$period);}catch(RuntimeException $e){$payrollReady=false;$periodUnavailableReason=$e->getMessage();}
        $operationalOnly=!$payrollReady&&!$this->globalParametersExist($period);
        if(!$payrollReady&&!$operationalOnly)$periodNotice='<p class="notice">El período todavía no está preparado para liquidaciones. Puedes revisar o registrar horas ahora; el descuento se calculará cuando se carguen los parámetros Previred.</p>';
        $first=$period.'-01';$last=date('Y-m-t',strtotime($first));$term=trim((string)($_GET['q']??''));$editing=null;
        $q=$this->pdo->prepare('SELECT id,full_name,rut FROM employees WHERE company_id=? AND (hire_date IS NULL OR hire_date<=?) AND (termination_date IS NULL OR termination_date>=?) AND (status="Activo" OR termination_date IS NOT NULL) ORDER BY full_name');$q->execute([$company,$last,$first]);$employees=$q->fetchAll();
        $edit=(int)($_GET['edit']??0);
        if($edit){$q=$this->pdo->prepare('SELECT * FROM unworked_hours_entries WHERE id=? AND company_id=?');$q->execute([$edit,$company]);$editing=$q->fetch();if(!$editing)$this->fail('El registro no existe o no pertenece a la empresa seleccionada.',404);}
        $selected=(int)($editing['employee_id']??($_GET['employee_id']??0));$date=(string)($editing['work_date']??($_GET['work_date']??$first));
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date))$date=$first;
        $employeeOptions='<option value="">Selecciona un trabajador</option>';foreach($employees as $e)$employeeOptions.='<option value="'.(int)$e['id'].'"'.($selected===(int)$e['id']?' selected':'').'>'.h($e['full_name'].' · '.$e['rut']).'</option>';
        $reasonOptions='';foreach(self::REASONS as $value=>$label)$reasonOptions.='<option value="'.h($value).'"'.(($editing['reason']??'late_arrival')===$value?' selected':'').'>'.h($label).'</option>';
        $closed=$this->isClosed($period);$flash=isset($_SESSION['flash'])?'<p class="notice">'.h($_SESSION['flash']).'</p>':'';unset($_SESSION['flash']);
        $form='<section class="card unworked-hours-form"><div class="head"><div><p class="eyebrow">REGISTRO DE NOVEDADES</p><h2>'.($editing?'Editar horas no trabajadas':'Registrar horas no trabajadas').'</h2><p class="muted">Ingresa solo las horas parciales que no se trabajaron. El sistema aplicará el descuento de nómina vigente.</p></div></div>'.($closed?'<p class="error">El período '.h($period).' está cerrado. Reábrelo antes de modificar registros.</p>':'').'<form method="post" action="?page=unworked-hours-save"><input type="hidden" name="csrf" value="'.h($_SESSION['period_csrf']).'"><input type="hidden" name="id" value="'.(int)($editing['id']??0).'"><div class="medical-leave-fields unworked-hours-fields"><label>Trabajador<select name="employee_id" required>'.$employeeOptions.'</select></label><label>Fecha<input type="date" name="work_date" value="'.h($date).'" required></label><label>Motivo<select name="reason" required>'.$reasonOptions.'</select></label><label>Horas no trabajadas<input type="number" name="hours" min="0.01" max="24" step="0.01" value="'.h((string)($editing['hours']??'')).'" required><small>Ingresa horas decimales; por ejemplo, 0,5 equivale a media hora.</small></label><label class="unworked-hours-notes">Observación<input type="text" name="notes" maxlength="255" value="'.h((string)($editing['notes']??'' )).'" placeholder="Opcional"></label></div><div class="form-actions">'.(!$editing?'<button type="button" class="secondary" data-entry-close>Cancelar</button>':'').'<button type="submit"'.($closed?' disabled':'').'>'.($editing?'Guardar cambios':'Registrar horas').'</button>'.($editing?'<a class="button secondary" href="?page=unworked-hours&period='.h($period).'">Cancelar</a>':'').'</div></form></section>';
        $form='<dialog class="entry-dialog" id="unworked-entry-dialog" aria-label="Registro de horas no trabajadas"'.($editing?' data-auto-open="1"':'').'>'.$form.'</dialog>';
        $q=$this->pdo->prepare('SELECT u.*,e.full_name,e.rut FROM unworked_hours_entries u JOIN employees e ON e.id=u.employee_id WHERE u.company_id=? AND u.work_date BETWEEN ? AND ? ORDER BY u.work_date DESC,e.full_name,u.id DESC');$q->execute([$company,$first,$last]);$entries=$q->fetchAll();
        $totals=[];foreach($entries as $entry){$id=(int)$entry['employee_id'];$totals[$id]??=['rut'=>$entry['rut'],'name'=>$entry['full_name'],'hours'=>0.0,'count'=>0];$totals[$id]['hours']+=(float)$entry['hours'];$totals[$id]['count']++;}
        $payrollRows=[];if($payrollReady)foreach($this->periodService->rows($company,$period) as $row)$payrollRows[(int)$row['id']]=$row;
        $summary='';foreach($totals as $id=>$total){$calc=json_decode((string)($payrollRows[$id]['calculation_json']??'{}'),true)?:[];$discount=(int)($calc['absentHoursDiscount']??0);$discountCell=$payrollReady?'$'.number_format($discount,0,',','.'):('<span class="muted">Pendiente de parámetros</span>');$summary.='<tr><td>'.h($total['rut']).'</td><td>'.h($total['name']).'</td><td>'.(int)$total['count'].'</td><td>'.h(number_format($total['hours'],2,',','.')).' h</td><td>'.$discountCell.'</td></tr>';}
        $visible=$term===''?$entries:array_values(array_filter($entries,static fn($e)=>stripos($e['full_name'].' '.$e['rut'],$term)!==false));$rows='';
        foreach($visible as $entry)$rows.='<tr><td>'.h($entry['rut']).'</td><td>'.h($entry['full_name']).'</td><td>'.h(date('d/m/Y',strtotime($entry['work_date']))).'</td><td>'.h(self::REASONS[$entry['reason']]??$entry['reason']).'</td><td>'.h(number_format((float)$entry['hours'],2,',','.')).' h</td><td>'.h($entry['notes']?:'—').'</td><td><a class="button secondary" href="?page=unworked-hours&period='.h($period).'&edit='.(int)$entry['id'].'">Editar</a><form method="post" action="?page=unworked-hours-delete" class="inline-form" onsubmit="return confirm(\'¿Eliminar este registro de horas no trabajadas?\')"><input type="hidden" name="csrf" value="'.h($_SESSION['period_csrf']).'"><input type="hidden" name="id" value="'.(int)$entry['id'].'"><button class="secondary"'.($closed?' disabled':'').'>Eliminar</button></form></td></tr>';
        $search='<section class="card unworked-hours-search"><form method="get" action="index.php"><input type="hidden" name="page" value="unworked-hours"><label>Mes de registro<input type="month" name="period" value="'.h($period).'" required></label><label>Buscar trabajador<input type="search" name="q" value="'.h($term).'" placeholder="Nombre o RUT"></label><button>Buscar</button>'.($term!==''?'<a class="button secondary" href="?page=unworked-hours&period='.h($period).'">Limpiar</a>':'').'</form></section>';
        $dialogScript='<script>(()=>{const d=document.getElementById("unworked-entry-dialog");if(!d)return;document.querySelector("[data-entry-open]")?.addEventListener("click",()=>d.showModal());d.querySelectorAll("[data-entry-close]").forEach(b=>b.addEventListener("click",()=>d.close()));if(d.dataset.autoOpen==="1")d.showModal();})();</script>';
        $newButton='<button type="button" class="button primary" data-entry-open'.($closed?' disabled':'').'>Ingresar horas no trabajadas</button>';
        $periodNotice=$operationalOnly?'<p class="notice"><strong>Período actual aún no preparado para liquidaciones.</strong> Puedes registrar las horas de '.h($period).' ahora; el descuento y su resumen monetario estarán disponibles cuando se guarden los parámetros Previred y se prepare el período.</p>':'';
        $body='<div class="attendance-heading"><div><p class="eyebrow">REMUNERACIONES · HORAS NO TRABAJADAS</p><h1>Horas no trabajadas</h1><p class="muted">Registra atrasos, salidas anticipadas u otro tiempo parcial no trabajado. El total se calcula con la fórmula actual y aparece como descuento en Variables y cálculos y en la liquidación. Las ausencias de día completo se registran en Asistencia.</p></div>'.$newButton.'</div>'.$flash.$periodNotice.$search.'<section class="card unworked-hours-register"><div class="head"><div><p class="eyebrow">DETALLE DE REGISTROS</p><h2>'.h($period).'</h2></div></div>'.($rows?'<div class="table-scroll"><table><thead><tr><th>RUT</th><th>Trabajador</th><th>Fecha</th><th>Motivo</th><th>Horas</th><th>Observación</th><th>Acciones</th></tr></thead><tbody>'.$rows.'</tbody></table></div>':'<p class="muted">No hay registros'.($term?' que coincidan con la búsqueda':'').' para este mes.</p>').'</section>'.$form.'<section class="card unworked-hours-summary"><div class="head"><div><p class="eyebrow">RESUMEN DEL MES</p><h2>'.h($period).'</h2></div></div>'.($summary?'<div class="table-scroll"><table><thead><tr><th>RUT</th><th>Trabajador</th><th>Registros</th><th>Horas del módulo</th><th>Descuento de nómina</th></tr></thead><tbody>'.$summary.'</tbody></table></div>':($payrollReady?'<p class="muted">Aún no hay horas no trabajadas registradas este mes.</p>':'<p class="muted">El resumen del descuento aparecerá cuando el período esté preparado para remuneraciones.</p>')).'</section><p class="unworked-hours-rule"><strong>Importante:</strong> al registrar novedades de un trabajador en este mes, estas reemplazan el valor manual histórico de horas faltadas del mismo período, evitando descontarlas dos veces.</p>'.$dialogScript;
        layout('Horas no trabajadas',$body);exit;
    }

    /** Match the default used by the global payroll-period picker. */
    private function currentPeriod(): string {return (new DateTimeImmutable('now',new DateTimeZone('America/Santiago')))->format('Y-m');}

    private function globalParametersExist(string $period): bool {$q=$this->pdo->prepare('SELECT 1 FROM global_parameter_versions WHERE period=?');$q->execute([$period]);return(bool)$q->fetchColumn();}

    private function renderUnavailablePeriod(string $period,string $reason): never {
        $body='<section class="card"><p class="eyebrow">REMUNERACIONES · HORAS NO TRABAJADAS</p><h1>Período no disponible</h1><p class="error">El período '.h($period).' todavía no está preparado para esta empresa. '.h($reason).'</p><p class="muted">Solo puedes registrar novedades del mes actual cuando aún no se han preparado sus parámetros. Para consultar otro mes, primero debe estar habilitado en remuneraciones.</p><div class="form-actions"><a class="button secondary" href="?page=parameters&amp;period='.rawurlencode($period).'">Revisar parámetros Previred</a><a class="button primary" href="?page=unworked-hours">Ir al mes actual</a></div></section>';
        layout('Horas no trabajadas',$body);exit;
    }

    private function save(array $user): never {
        $company=(int)$user['company_id'];$period=date('Y-m');
        try{
            if($_SERVER['REQUEST_METHOD']!=='POST')throw new RuntimeException('Método no permitido.');$this->csrf();
            $id=(int)($_POST['id']??0);$employee=(int)($_POST['employee_id']??0);$date=self::validDate((string)($_POST['work_date']??''));$period=substr($date,0,7);
            $reason=(string)($_POST['reason']??'');if(!isset(self::REASONS[$reason]))throw new RuntimeException('Selecciona un motivo válido.');
            $raw=$_POST['hours']??'';if(!is_scalar($raw)||!is_numeric($raw))throw new RuntimeException('Ingresa una cantidad válida de horas.');$hours=round((float)$raw,2);if(!is_finite($hours)||$hours<=0||$hours>24)throw new RuntimeException('Las horas deben ser mayores que cero y no pueden superar 24 por registro.');
            $notes=trim((string)($_POST['notes']??''));if(mb_strlen($notes)>255)throw new RuntimeException('La observación no puede superar 255 caracteres.');$notes=$notes===''?null:$notes;
            $q=$this->pdo->prepare('SELECT id,status,hire_date,termination_date FROM employees WHERE id=? AND company_id=?');$q->execute([$employee,$company]);$employeeRow=$q->fetch();if(!$employeeRow)throw new RuntimeException('El trabajador no pertenece a la empresa seleccionada.');if(($employeeRow['hire_date']&&$employeeRow['hire_date']>$date)||($employeeRow['termination_date']&&$employeeRow['termination_date']<$date)||($employeeRow['status']!=='Activo'&&!$employeeRow['termination_date']))throw new RuntimeException('La fecha no corresponde a la vigencia laboral del trabajador.');
            $wasEditing=$id>0;
            $operation=function()use($company,$user,$id,$employee,$date,$reason,$hours,$notes){
                $old=null;if($id){$q=$this->pdo->prepare('SELECT * FROM unworked_hours_entries WHERE id=? AND company_id=? FOR UPDATE');$q->execute([$id,$company]);$old=$q->fetch();if(!$old)throw new RuntimeException('El registro ya no existe o no pertenece a esta empresa.');if(substr((string)$old['work_date'],0,7)!==substr($date,0,7))$this->assertPeriodOpen(substr((string)$old['work_date'],0,7));}
                $daily=$this->pdo->prepare('SELECT COALESCE(SUM(hours),0) FROM unworked_hours_entries WHERE company_id=? AND employee_id=? AND work_date=? AND id<>?');$daily->execute([$company,$employee,$date,$id]);if((float)$daily->fetchColumn()+$hours>24)throw new RuntimeException('El total de horas no trabajadas de una persona no puede superar 24 en una fecha.');
                $monthly=$this->pdo->prepare('SELECT COALESCE(SUM(hours),0) FROM unworked_hours_entries WHERE company_id=? AND employee_id=? AND work_date BETWEEN ? AND ? AND id<>?');$monthly->execute([$company,$employee,substr($date,0,7).'-01',date('Y-m-t',strtotime($date)),$id]);if((float)$monthly->fetchColumn()+$hours>744)throw new RuntimeException('El total mensual de horas no puede superar 744.');
                if($old){$this->pdo->prepare('UPDATE unworked_hours_entries SET employee_id=?,work_date=?,reason=?,hours=?,notes=?,updated_by=? WHERE id=? AND company_id=?')->execute([$employee,$date,$reason,$hours,$notes,(int)$user['id'],$id,$company]);}
                else{$this->pdo->prepare('INSERT INTO unworked_hours_entries(company_id,employee_id,work_date,reason,hours,notes,created_by,updated_by) VALUES(?,?,?,?,?,?,?,?)')->execute([$company,$employee,$date,$reason,$hours,$notes,(int)$user['id'],(int)$user['id']]);$id=(int)$this->pdo->lastInsertId();}
                $this->audit($company,(int)$user['id'],$old?'unworked-hours-edit':'unworked-hours-create',$id,['old'=>$old?self::snapshot($old):null,'new'=>['employee_id'=>$employee,'work_date'=>$date,'reason'=>$reason,'hours'=>$hours,'notes'=>$notes]]);
            };
            $this->periodService->attendanceEditable($period,$operation);
            $_SESSION['flash']=$wasEditing?'Registro actualizado.':'Horas no trabajadas registradas.';header('Location: index.php?page=unworked-hours&period='.rawurlencode($period));exit;
        }catch(Throwable $e){$this->fail($e->getMessage());}
    }

    private function delete(array $user): never {
        $company=(int)$user['company_id'];$period=date('Y-m');
        try{
            if($_SERVER['REQUEST_METHOD']!=='POST')throw new RuntimeException('Método no permitido.');$this->csrf();$id=(int)($_POST['id']??0);
            $this->periodService->acquireMutex();try{$this->pdo->beginTransaction();$q=$this->pdo->prepare('SELECT * FROM unworked_hours_entries WHERE id=? AND company_id=? FOR UPDATE');$q->execute([$id,$company]);$old=$q->fetch();if(!$old)throw new RuntimeException('El registro no existe o no pertenece a esta empresa.');$period=substr((string)$old['work_date'],0,7);$this->assertPeriodOpen($period);$this->pdo->prepare('DELETE FROM unworked_hours_entries WHERE id=? AND company_id=?')->execute([$id,$company]);$this->audit($company,(int)$user['id'],'unworked-hours-delete',$id,['old'=>self::snapshot($old)]);$this->pdo->commit();}catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}finally{$this->periodService->releaseMutex();}
            $_SESSION['flash']='Registro eliminado.';header('Location: index.php?page=unworked-hours&period='.rawurlencode($period));exit;
        }catch(Throwable $e){$this->fail($e->getMessage());}
    }

    private function assertPeriodOpen(string $period): void {$q=$this->pdo->prepare('SELECT closed_at FROM global_period_closures WHERE period=? FOR UPDATE');$q->execute([$period]);if($q->fetchColumn())throw new RuntimeException('El período '.$period.' está cerrado. Reábrelo antes de modificar registros.');}
    private function isClosed(string $period): bool {$q=$this->pdo->prepare('SELECT closed_at FROM global_period_closures WHERE period=?');$q->execute([$period]);return(bool)$q->fetchColumn();}
    private function audit(int $company,int $user,string $action,int $id,array $payload): void {$q=$this->pdo->prepare('INSERT INTO audit_logs(company_id,user_id,action,entity_type,entity_id,payload_json) VALUES(?,?,?,?,?,?)');$q->execute([$company,$user,$action,'unworked_hours_entry',$id,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);}
    private static function snapshot(array $row): array {return['employee_id'=>(int)$row['employee_id'],'work_date'=>$row['work_date'],'reason'=>$row['reason'],'hours'=>(float)$row['hours'],'notes'=>$row['notes']];}
    private static function validDate(string $value): string {$date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);$errors=DateTimeImmutable::getLastErrors();if(!$date||($errors&&($errors['warning_count']||$errors['error_count']))||$date->format('Y-m-d')!==$value)throw new RuntimeException('La fecha no es válida.');return$value;}
}
