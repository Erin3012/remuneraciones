<?php
declare(strict_types=1);

/** Monthly advances requested by workers; totals feed the payroll discount. */
final class AdvanceController {
    public function __construct(private PDO $pdo, private PayrollPeriods $periodService) {}

    public function dispatch(string $page, array $user): bool {
        if (!in_array($page, ['advances','advance-save','advance-delete'], true)) return false;
        if (!in_array($user['role'] ?? '', ['admin','operator'], true)) $this->fail('Tu rol no puede administrar anticipos.', 403);
        if (!$this->periodService->tableExists('advance_entries')) $this->fail('Falta aplicar database/migration_advance_entries.sql antes de usar este módulo.', 503);
        if ($page === 'advance-save') $this->save($user);
        if ($page === 'advance-delete') $this->delete($user);
        $this->render($user);
    }

    private function fail(string $message, int $status=422): never {
        http_response_code($status);
        layout('Anticipos','<section class="card"><h1>No se pudo completar la acción</h1><p class="error">'.h($message).'</p><a class="button secondary" href="?page=advances">Volver a anticipos</a></section>');
        exit;
    }

    private function csrf(): void {
        if (empty($_SESSION['period_csrf']) || !hash_equals((string)$_SESSION['period_csrf'], (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('La sesión venció. Recarga el módulo Anticipos.');
    }

    private function render(array $user): never {
        $_SESSION['period_csrf'] ??= bin2hex(random_bytes(24));
        $company=(int)$user['company_id'];$period=(string)($_GET['period']??date('Y-m'));
        if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$period))$period=date('Y-m');
        $first=$period.'-01';$last=date('Y-m-t',strtotime($first));$term=trim((string)($_GET['q']??''));$editing=null;
        $employees=$this->pdo->prepare('SELECT id,full_name,rut FROM employees WHERE company_id=? ORDER BY full_name');$employees->execute([$company]);$employees=$employees->fetchAll();
        $edit=(int)($_GET['edit']??0);
        if($edit){$q=$this->pdo->prepare('SELECT * FROM advance_entries WHERE id=? AND company_id=?');$q->execute([$edit,$company]);$editing=$q->fetch();if(!$editing)$this->fail('El anticipo no existe o no pertenece a la empresa seleccionada.',404);}
        $selected=(int)($editing['employee_id']??($_GET['employee_id']??0));$date=(string)($editing['advance_date']??($_GET['advance_date']??$first));
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date))$date=$first;
        $options='<option value="">Selecciona un trabajador</option>';
        foreach($employees as $e)$options.='<option value="'.(int)$e['id'].'"'.($selected===(int)$e['id']?' selected':'').'>'.h($e['full_name'].' · '.$e['rut']).'</option>';
        $closed=$this->isClosed($period);$flash=isset($_SESSION['flash'])?'<p class="notice">'.h($_SESSION['flash']).'</p>':'';unset($_SESSION['flash']);
        $form='<section class="card advance-form"><div class="head"><div><p class="eyebrow">REMUNERACIONES · ANTICIPOS</p><h2>'.($editing?'Editar anticipo':'Registrar anticipo').'</h2><p class="muted">Cada registro se descuenta automáticamente en la liquidación del mes correspondiente.</p></div></div>'.($closed?'<p class="error">El período '.h($period).' está cerrado. Reábrelo antes de registrar o editar anticipos.</p>':'').'<form method="post" action="?page=advance-save"><input type="hidden" name="csrf" value="'.h($_SESSION['period_csrf']).'"><input type="hidden" name="id" value="'.(int)($editing['id']??0).'"><div class="medical-leave-fields advance-entry-fields"><label>Trabajador<select name="employee_id" required>'.$options.'</select></label><label>Fecha de entrega<input type="date" name="advance_date" value="'.h($date).'" required></label><label>Monto del anticipo ($)<input type="number" name="amount" min="1" max="99999999999999" step="1" value="'.h((string)($editing['amount']??'')).'" required></label><label>Observación<input type="text" name="notes" maxlength="255" value="'.h((string)($editing['notes']??'')).'" placeholder="Opcional"></label></div><div class="form-actions">'.(!$editing?'<button type="button" class="secondary" data-entry-close>Cancelar</button>':'').'<button type="submit"'.($closed?' disabled':'').'>'.($editing?'Guardar cambios':'Registrar anticipo').'</button>'.($editing?'<a class="button secondary" href="?page=advances&period='.h($period).'">Cancelar</a>':'').'</div></form></section>';
        $form='<dialog class="entry-dialog" id="advance-entry-dialog" aria-label="Registro de anticipos"'.($editing?' data-auto-open="1"':'').'>'.$form.'</dialog>';
        $q=$this->pdo->prepare('SELECT a.*,e.full_name,e.rut FROM advance_entries a JOIN employees e ON e.id=a.employee_id WHERE a.company_id=? AND a.advance_date BETWEEN ? AND ? ORDER BY a.advance_date DESC,e.full_name,a.id DESC');$q->execute([$company,$first,$last]);$entries=$q->fetchAll();
        $totals=[];foreach($entries as $e){$id=(int)$e['employee_id'];$totals[$id]??=['rut'=>$e['rut'],'name'=>$e['full_name'],'amount'=>0,'count'=>0];$totals[$id]['amount']+=(int)$e['amount'];$totals[$id]['count']++;}
        $summary='';foreach($totals as $t)$summary.='<tr><td>'.h($t['rut']).'</td><td>'.h($t['name']).'</td><td>'.(int)$t['count'].'</td><td>$'.number_format($t['amount'],0,',','.').'</td></tr>';
        $visible=$term===''?$entries:array_values(array_filter($entries,static fn($e)=>stripos($e['full_name'].' '.$e['rut'],$term)!==false));$rows='';
        foreach($visible as $e)$rows.='<tr><td>'.h($e['rut']).'</td><td>'.h($e['full_name']).'</td><td>'.h(date('d/m/Y',strtotime($e['advance_date']))).'</td><td>$'.number_format((int)$e['amount'],0,',','.').'</td><td>'.h($e['notes']?:'—').'</td><td><a class="button secondary" href="?page=advances&period='.h($period).'&edit='.(int)$e['id'].'">Editar</a><form method="post" action="?page=advance-delete" class="inline-form" onsubmit="return confirm(\'¿Eliminar este anticipo?\')"><input type="hidden" name="csrf" value="'.h($_SESSION['period_csrf']).'"><input type="hidden" name="id" value="'.(int)$e['id'].'"><button class="secondary"'.($closed?' disabled':'').'>Eliminar</button></form></td></tr>';
        $search='<section class="card advance-search"><form method="get" action="index.php"><input type="hidden" name="page" value="advances"><label>Mes de remuneraciones<input type="month" name="period" value="'.h($period).'" required></label><label>Buscar trabajador<input type="search" name="q" value="'.h($term).'" placeholder="Nombre o RUT"></label><button>Buscar</button>'.($term!==''?'<a class="button secondary" href="?page=advances&period='.h($period).'">Limpiar</a>':'').'</form></section>';
        $dialogScript='<script>(()=>{const d=document.getElementById("advance-entry-dialog");if(!d)return;document.querySelector("[data-entry-open]")?.addEventListener("click",()=>d.showModal());d.querySelectorAll("[data-entry-close]").forEach(b=>b.addEventListener("click",()=>d.close()));if(d.dataset.autoOpen==="1")d.showModal();})();</script>';
        $newButton='<button type="button" class="button primary" data-entry-open'.($closed?' disabled':'').'>Ingresar nuevo anticipo</button>';
        $body='<div class="attendance-heading"><div><p class="eyebrow">REMUNERACIONES · ANTICIPOS</p><h1>Anticipos</h1><p class="muted">Registra los montos entregados a cada trabajador. Se suman al descuento “Anticipo” de Variables y cálculos y de su liquidación.</p></div>'.$newButton.'</div>'.$flash.$search.'<section class="card advance-registers"><div class="head"><div><p class="eyebrow">DETALLE DE REGISTROS</p><h2>'.h($period).'</h2></div></div>'.($rows?'<div class="table-scroll"><table><thead><tr><th>RUT</th><th>Trabajador</th><th>Fecha</th><th>Monto</th><th>Observación</th><th>Acciones</th></tr></thead><tbody>'.$rows.'</tbody></table></div>':'<p class="muted">No hay registros'.($term?' que coincidan con la búsqueda':'').' para este mes.</p>').'</section>'.$form.'<section class="card advance-summary"><div class="head"><div><p class="eyebrow">RESUMEN DEL MES</p><h2>'.h($period).'</h2></div></div>'.($summary?'<div class="table-scroll"><table><thead><tr><th>RUT</th><th>Trabajador</th><th>Registros</th><th>Total anticipos</th></tr></thead><tbody>'.$summary.'</tbody></table></div>':'<p class="muted">Aún no hay anticipos registrados este mes.</p>').'</section>'.$dialogScript;
        layout('Anticipos',$body);exit;
    }

    private function save(array $user): never {
        $company=(int)$user['company_id'];$period=date('Y-m');
        try{
            if($_SERVER['REQUEST_METHOD']!=='POST')throw new RuntimeException('Método no permitido.');$this->csrf();
            $id=(int)($_POST['id']??0);$employee=(int)($_POST['employee_id']??0);$date=self::validDate((string)($_POST['advance_date']??''));$period=substr($date,0,7);
            $raw=$_POST['amount']??'';if(!is_scalar($raw)||!preg_match('/^[1-9]\d{0,13}$/D',(string)$raw))throw new RuntimeException('Ingresa un monto entero en pesos mayor que cero.');$amount=(int)$raw;
            $notes=trim((string)($_POST['notes']??''));if(mb_strlen($notes)>255)throw new RuntimeException('La observación no puede superar 255 caracteres.');$notes=$notes===''?null:$notes;
            $q=$this->pdo->prepare('SELECT id FROM employees WHERE id=? AND company_id=?');$q->execute([$employee,$company]);if(!$q->fetchColumn())throw new RuntimeException('El trabajador no pertenece a la empresa seleccionada.');
            $wasEditing=$id>0;
            $this->periodService->attendanceEditable($period,function()use($company,$user,$id,$employee,$date,$amount,$notes){
                $old=null;if($id){$q=$this->pdo->prepare('SELECT * FROM advance_entries WHERE id=? AND company_id=? FOR UPDATE');$q->execute([$id,$company]);$old=$q->fetch();if(!$old)throw new RuntimeException('El registro ya no existe o no pertenece a esta empresa.');if(substr((string)$old['advance_date'],0,7)!==substr($date,0,7))$this->assertPeriodOpen(substr((string)$old['advance_date'],0,7));}
                if($old){$this->pdo->prepare('UPDATE advance_entries SET employee_id=?,advance_date=?,amount=?,notes=?,updated_by=? WHERE id=? AND company_id=?')->execute([$employee,$date,$amount,$notes,(int)$user['id'],$id,$company]);}
                else{$this->pdo->prepare('INSERT INTO advance_entries(company_id,employee_id,advance_date,amount,notes,created_by,updated_by) VALUES(?,?,?,?,?,?,?)')->execute([$company,$employee,$date,$amount,$notes,(int)$user['id'],(int)$user['id']]);$id=(int)$this->pdo->lastInsertId();}
                $this->audit($company,(int)$user['id'],$old?'advance-edit':'advance-create',$id,['old'=>$old?self::snapshot($old):null,'new'=>['employee_id'=>$employee,'advance_date'=>$date,'amount'=>$amount,'notes'=>$notes]]);
            });
            $_SESSION['flash']=$wasEditing?'Anticipo actualizado.':'Anticipo registrado.';header('Location: index.php?page=advances&period='.rawurlencode($period));exit;
        }catch(Throwable $e){$this->fail($e->getMessage());}
    }

    private function delete(array $user): never {
        $company=(int)$user['company_id'];$period=date('Y-m');
        try{
            if($_SERVER['REQUEST_METHOD']!=='POST')throw new RuntimeException('Método no permitido.');$this->csrf();$id=(int)($_POST['id']??0);
            $this->periodService->acquireMutex();try{$this->pdo->beginTransaction();$q=$this->pdo->prepare('SELECT * FROM advance_entries WHERE id=? AND company_id=? FOR UPDATE');$q->execute([$id,$company]);$old=$q->fetch();if(!$old)throw new RuntimeException('El anticipo no existe o no pertenece a esta empresa.');$period=substr((string)$old['advance_date'],0,7);$this->assertPeriodOpen($period);$this->pdo->prepare('DELETE FROM advance_entries WHERE id=? AND company_id=?')->execute([$id,$company]);$this->audit($company,(int)$user['id'],'advance-delete',$id,['old'=>self::snapshot($old)]);$this->pdo->commit();}catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}finally{$this->periodService->releaseMutex();}
            $_SESSION['flash']='Anticipo eliminado.';header('Location: index.php?page=advances&period='.rawurlencode($period));exit;
        }catch(Throwable $e){$this->fail($e->getMessage());}
    }

    private function assertPeriodOpen(string $period): void {$q=$this->pdo->prepare('SELECT closed_at FROM global_period_closures WHERE period=? FOR UPDATE');$q->execute([$period]);if($q->fetchColumn())throw new RuntimeException('El período '.$period.' está cerrado. Reábrelo antes de modificar anticipos.');}
    private function isClosed(string $period): bool {$q=$this->pdo->prepare('SELECT closed_at FROM global_period_closures WHERE period=?');$q->execute([$period]);return(bool)$q->fetchColumn();}
    private function audit(int $company,int $user,string $action,int $id,array $payload): void {$q=$this->pdo->prepare('INSERT INTO audit_logs(company_id,user_id,action,entity_type,entity_id,payload_json) VALUES(?,?,?,?,?,?)');$q->execute([$company,$user,$action,'advance_entry',$id,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);}
    private static function snapshot(array $row): array {return['employee_id'=>(int)$row['employee_id'],'advance_date'=>$row['advance_date'],'amount'=>(int)$row['amount'],'notes'=>$row['notes']];}
    private static function validDate(string $value): string {$date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);$errors=DateTimeImmutable::getLastErrors();if(!$date||($errors&&($errors['warning_count']||$errors['error_count']))||$date->format('Y-m-d')!==$value)throw new RuntimeException('La fecha del anticipo no es válida.');return$value;}
}
