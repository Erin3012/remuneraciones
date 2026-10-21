<?php
declare(strict_types=1);
require_once __DIR__.'/AttendanceSchedule.php';

final class AttendanceQrPilotController {
    private const ZONE = 'America/Santiago';

    public static function normalizeRut(string $rut): ?string {
        $rut = self::storedRut($rut);
        if ($rut === '') return null;
        return $rut;
    }

    public static function storedRut(string $rut): string {
        return strtoupper((string)preg_replace('/[.\-\s]/u', '', trim($rut)));
    }

    public static function now(): DateTimeImmutable {
        return new DateTimeImmutable('now', new DateTimeZone(self::ZONE));
    }

    private static function isHttpsRequest(): bool {
        return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }

    public static function isEmployeeCurrent(array $employee, string $date): bool {
        return ($employee['status'] ?? '') === 'Activo'
            && (empty($employee['hire_date']) || $employee['hire_date'] <= $date)
            && (empty($employee['termination_date']) || $employee['termination_date'] >= $date);
    }

    public function dispatch(string $page, ?array $user): bool {
        if ($page === 'attendance-qr-pilot') {
            if (!$user) go('login');
            $this->manager($user);
            return true;
        }
        if ($page === 'attendance-qr-public') {
            $this->publicForm();
            return true;
        }
        if ($page === 'attendance-qr-submit') {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $this->publicForm('Solicitud inválida. Escanea nuevamente el QR.',true);
            $this->submitMark();
        }
        if (in_array($page, ['attendance-qr-create','attendance-qr-revoke'], true) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            if (!$user) go('login');
            $this->manageAction($page, $user);
            return true;
        }
        return false;
    }

    private function manager(array $user): void {
        global $pdo;
        header('Cache-Control: no-store, private');
        $_SESSION['attendance_qr_csrf'] ??= bin2hex(random_bytes(32));
        $companyId = (int)$user['company_id']; $now = self::now(); $today = $now->format('Y-m-d');
        $schemaReady = true;
        try { $q = $pdo->prepare('SELECT s.*,u.name AS creator_name FROM attendance_qr_pilot_sessions s LEFT JOIN users u ON u.id=s.created_by WHERE s.company_id=? AND s.work_date=? AND s.revoked_at IS NULL ORDER BY s.id DESC LIMIT 1'); $q->execute([$companyId,$today]); $active = $q->fetch(); }
        catch (Throwable $e) { $active = false; $schemaReady = false; }
        $plain = (string)($_SESSION['attendance_qr_plain_token'] ?? ''); unset($_SESSION['attendance_qr_plain_token']);
        $flash = isset($_SESSION['attendance_qr_flash']) ? '<p class="'.(!empty($_SESSION['attendance_qr_error'])?'error':'notice').'">'.h($_SESSION['attendance_qr_flash']).'</p>' : '';
        unset($_SESSION['attendance_qr_flash'],$_SESSION['attendance_qr_error']);
        $csrf = h($_SESSION['attendance_qr_csrf']);
        $status = $active && new DateTimeImmutable((string)$active['expires_at'],new DateTimeZone(self::ZONE)) > $now
            ? '<div class="qr-pilot-state"><strong>QR vigente para hoy</strong><span>Vence '.h((new DateTimeImmutable((string)$active['expires_at'],new DateTimeZone(self::ZONE)))->format('H:i')).' · creado por '.h($active['creator_name'] ?? 'usuario autorizado').'</span><small>Por seguridad, el código no se puede recuperar. Renueva el QR si necesitas volver a mostrarlo.</small></div>'
            : '<div class="qr-pilot-state is-inactive"><strong>No hay un QR vigente</strong><span>Genera uno para registrar ingresos de hoy en la asistencia.</span></div>';
        $qr = '';
        if ($plain !== '') {
            $qr = '<section class="qr-pilot-code"><h2>QR diario listo</h2><p>Muéstralo a los trabajadores para registrar su ingreso. El enlace contiene una clave temporal: no lo publiques ni lo compartas fuera del lugar de trabajo.</p><div id="attendance-pilot-qr" role="img" aria-label="Código QR diario de asistencia"></div><p class="muted">Vigente solo hoy, hasta las 23:59 hora de Chile.</p><button type="button" class="secondary" id="attendance-pilot-print">Imprimir QR</button></section><script src="assets/qrcode.min.js"></script><script>(function(){var u=new URL("index.php",location.href);u.search="?page=attendance-qr-public";u.hash="token="+'.json_encode($plain,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT).';new QRCode(document.getElementById("attendance-pilot-qr"),{text:u.href,width:260,height:260,colorDark:"#111214",colorLight:"#ffffff",correctLevel:QRCode.CorrectLevel.M});document.getElementById("attendance-pilot-print").addEventListener("click",function(){window.print();});})();</script>';
        }
        $createLabel = $active ? 'Renovar QR de hoy' : 'Generar QR de hoy';
        $setupWarning = $schemaReady ? '' : '<p class="error">Antes de generar el QR, ejecuta la migración <code>database/migration_attendance_qr_pilot.sql</code> en esta base de datos.</p>';
        $body = '<div class="attendance-heading"><div><p class="eyebrow">ASISTENCIA QR · '.h($now->format('d/m/Y')).'</p><h1>Marcación QR</h1><p class="muted">Las marcas de ingreso se guardan en Registrar asistencia y en el Libro de asistencia. No cambian los días pagados ni las remuneraciones.</p></div><a class="button secondary" href="?page=attendance">Volver a Registrar asistencia</a></div>'.$flash.$setupWarning
            .'<section class="card qr-pilot-warning"><strong>Importante</strong><p>El libro firmado sigue siendo el respaldo vigente hasta validar los requisitos aplicables. El RUT escrito no confirma por sí solo la identidad de quien usa el celular.</p></section>'
            .'<section class="card qr-pilot-panel"><h2>QR del día</h2>'.$status.'<div class="qr-pilot-actions"><form method="post" action="?page=attendance-qr-create"><input type="hidden" name="csrf" value="'.$csrf.'"><button'.(!$schemaReady?' disabled':'').'>'.h($createLabel).'</button></form>'.($active?'<form method="post" action="?page=attendance-qr-revoke" onsubmit="return confirm(\'¿Revocar el QR actual? Dejará de funcionar inmediatamente.\')"><input type="hidden" name="csrf" value="'.$csrf.'"><button class="secondary">Revocar QR</button></form>':'').'</div>'.$qr.'</section>';
        layout('Marcación QR',$body);
    }

    private function manageAction(string $page, array $user): never {
        global $pdo;
        if (empty($_SESSION['attendance_qr_csrf']) || !hash_equals((string)$_SESSION['attendance_qr_csrf'],(string)($_POST['csrf']??''))) $this->managerError('La sesión venció. Recarga la página e intenta nuevamente.');
        if ($page === 'attendance-qr-create' && !self::isHttpsRequest()) $this->managerError('Para generar el QR, abre Remuneraciones mediante una conexión HTTPS segura.');
        $companyId = (int)$user['company_id']; $now = self::now(); $today = $now->format('Y-m-d');
        try {
            if ($page === 'attendance-qr-create') {
                $token = bin2hex(random_bytes(32));
                $expires = $now->modify('tomorrow')->setTime(0,0,0)->format('Y-m-d H:i:s');
                $pdo->beginTransaction();
                $q = $pdo->prepare('UPDATE attendance_qr_pilot_sessions SET revoked_at=? WHERE company_id=? AND work_date=? AND revoked_at IS NULL');
                $q->execute([$now->format('Y-m-d H:i:s'),$companyId,$today]);
                $q = $pdo->prepare('INSERT INTO attendance_qr_pilot_sessions(company_id,work_date,token_hash,created_by,expires_at) VALUES(?,?,?,?,?)');
                $q->execute([$companyId,$today,hash('sha256',$token),(int)$user['id'],$expires]);
                $pdo->commit(); $_SESSION['attendance_qr_plain_token'] = $token;
                $_SESSION['attendance_qr_flash'] = 'QR generado. El anterior, si existía, quedó invalidado.';
            } else {
                $q = $pdo->prepare('UPDATE attendance_qr_pilot_sessions SET revoked_at=? WHERE company_id=? AND work_date=? AND revoked_at IS NULL');
                $q->execute([$now->format('Y-m-d H:i:s'),$companyId,$today]);
                unset($_SESSION['attendance_qr_plain_token']); $_SESSION['attendance_qr_flash'] = $q->rowCount() ? 'QR revocado. Ya no acepta nuevas marcas.' : 'No había un QR vigente para revocar.';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $this->managerError('No se pudo actualizar el QR. Ejecuta primero la migración database/migration_attendance_qr_pilot.sql.');
        }
        go('attendance-qr-pilot');
    }

    private function publicForm(?string $message = null, bool $error = false, string $token = '', string $csrf = ''): never {
        global $user;
        if (session_status() === PHP_SESSION_ACTIVE) header('Cache-Control: no-store, private');
        $https = self::isHttpsRequest(); $secureDisabled = $https ? '' : ' disabled';
        if ($csrf === '') { $_SESSION['attendance_qr_public_csrf'] ??= bin2hex(random_bytes(32)); $csrf = (string)$_SESSION['attendance_qr_public_csrf']; }
        $feedback = $message === null ? '' : '<p class="'.($error?'error':'notice').'" role="status">'.h($message).'</p>';
        $body = '<div class="qr-public-wrap"><section class="card qr-public-card"><p class="eyebrow">METALRUBBER · MARCACIÓN QR</p><h1>Registrar asistencia</h1>'.$feedback
            .(!$https?'<p class="error" role="alert">Para enviar el RUT y la marca, esta página debe abrirse con HTTPS.</p>':'')
            .'<form method="post" action="?page=attendance-qr-submit" class="qr-public-form"><input type="hidden" name="token" id="attendance-qr-token" value="'.h($token).'"><input type="hidden" name="csrf" value="'.h($csrf).'"><label for="attendance-qr-rut">RUT, sin puntos ni guion</label><input id="attendance-qr-rut" name="rut" type="text" inputmode="text" autocomplete="off" autocapitalize="characters" placeholder="123456785" maxlength="12" required'.$secureDisabled.'><small>Escribe el RUT tal como aparece en tu ficha, sin puntos ni guion.</small><button name="mark_type" value="entry"'.$secureDisabled.'>Marcar ingreso</button></form></section></div>'
            .'<script>(function(){var token="'.h($token).'";if(!token&&location.hash){var m=location.hash.match(/(?:^#|&)token=([a-f0-9]{64})(?:&|$)/);if(m)token=m[1];}var field=document.getElementById("attendance-qr-token");if(field)field.value=token;if(location.hash)history.replaceState(null,"",location.pathname+location.search);if(!token){document.querySelectorAll(".qr-public-form input,.qr-public-form button").forEach(function(el){el.disabled=true;});var p=document.createElement("p");p.className="error";p.setAttribute("role","alert");p.textContent="El QR no contiene una clave válida. Solicita al supervisor que genere uno nuevo.";document.querySelector(".qr-public-form").prepend(p);}})();</script>';
        $user = null;
        layout('Marcación QR',$body);
        exit;
    }

    private function submitMark(): never {
        global $pdo,$periodService;
        if (!self::isHttpsRequest()) $this->publicForm('Para enviar una marca, abre el QR mediante una conexión HTTPS segura.',true);
        $token = strtolower(trim((string)($_POST['token']??'')));
        $csrf = (string)($_POST['csrf']??''); $rut = (string)($_POST['rut']??''); $type = (string)($_POST['mark_type']??'');
        if (empty($_SESSION['attendance_qr_public_csrf']) || !hash_equals((string)$_SESSION['attendance_qr_public_csrf'],$csrf)) $this->publicForm('La sesión venció. Vuelve a escanear el QR.',true);
        if (!preg_match('/^[a-f0-9]{64}$/D',$token)) $this->publicForm('QR inválido. Vuelve a escanear el código.',true);
        if ($type!=='entry') $this->publicForm('Solo se permite marcar ingreso.',true,$token,$csrf);
        $normalized = self::normalizeRut($rut);
        if ($normalized === null) $this->publicForm('Ingresa el RUT registrado, sin puntos ni guion.',true,$token,$csrf);
        $now = self::now(); $today = $now->format('Y-m-d');
        try {
            $successMessage = $periodService->attendanceEditable(substr($today,0,7),function() use ($pdo,$token,$today,$now,$normalized) {
            $q = $pdo->prepare('SELECT * FROM attendance_qr_pilot_sessions WHERE token_hash=? AND work_date=? AND revoked_at IS NULL LIMIT 1 FOR UPDATE');
            $q->execute([hash('sha256',$token),$today]); $session = $q->fetch();
            if (!$session || new DateTimeImmutable((string)$session['expires_at'],new DateTimeZone(self::ZONE)) <= $now) throw new RuntimeException('Este QR venció o fue revocado. Solicita uno nuevo al supervisor.');
            $q = $pdo->prepare('SELECT id,rut,status,hire_date,termination_date FROM employees WHERE company_id=? AND status=?');
            $q->execute([(int)$session['company_id'],'Activo']); $employee = null;
            foreach ($q->fetchAll() as $candidate) if (hash_equals(self::storedRut((string)$candidate['rut']),$normalized)) { $employee=$candidate; break; }
            if (!$employee || !self::isEmployeeCurrent($employee,$today)) throw new RuntimeException('No encontramos un trabajador vigente con ese RUT. Revisa los datos e intenta nuevamente.');
            $q=$pdo->prepare('SELECT * FROM employees WHERE company_id=?');$q->execute([(int)$session['company_id']]);$allEmployees=$q->fetchAll();$q=$pdo->prepare('SELECT * FROM employee_shift_assignments WHERE company_id=? AND (work_date=? OR compensatory_rest_date=?)');$q->execute([(int)$session['company_id'],$today,$today]);$roster=AttendanceSchedule::roster($allEmployees,$q->fetchAll(),$today);$scheduled=$roster[(int)$employee['id']]??null;if(!$scheduled||($scheduled['status']??'')==='compensatory_rest')throw new RuntimeException('No tienes un turno programado para hoy. Consulta al supervisor.');$recognized=(float)($scheduled['scheduled_hours']??0);
            $q = $pdo->prepare('SELECT status FROM attendance_days WHERE company_id=? AND work_date=? FOR UPDATE');
            $q->execute([(int)$session['company_id'],$today]);if($q->fetchColumn()==='closed')throw new RuntimeException('El día está cerrado. Pide al supervisor que lo reabra antes de marcar.');
            $q = $pdo->prepare('SELECT * FROM attendance_records WHERE company_id=? AND employee_id=? AND work_date=? FOR UPDATE');
            $q->execute([(int)$session['company_id'],(int)$employee['id'],$today]);$official=$q->fetch();
            if ($official && $official['status']!=='present') throw new RuntimeException('Ya existe una excepción registrada para hoy. El supervisor debe revisarla antes de marcar.');
            if ($official && !empty($official['check_in'])) throw new RuntimeException('Ya hay un ingreso en la asistencia oficial. No se reemplazó.');
            if ($official) {
                $pdo->prepare('UPDATE attendance_records SET check_in=?,status=\'present\',is_exception=0,recognized_hours=COALESCE(recognized_hours,?) WHERE id=?')->execute([$now->format('H:i:s'),$recognized,(int)$official['id']]);
            } else {
                $pdo->prepare('INSERT INTO attendance_records(company_id,employee_id,work_date,check_in,status,is_exception,recognized_hours,lunch_amount,snack_amount,notes,created_by) VALUES(?,?,?,?,\'present\',0,?,0,0,\'Marcación QR\',?)')->execute([(int)$session['company_id'],(int)$employee['id'],$today,$now->format('H:i:s'),$recognized,(int)$session['created_by']]);
            }
            $q = $pdo->prepare('INSERT INTO attendance_qr_pilot_marks(session_id,company_id,employee_id,work_date,mark_type,marked_at) VALUES(?,?,?,?,?,?)');
            try { $q->execute([(int)$session['id'],(int)$session['company_id'],(int)$employee['id'],$today,$type,$now->format('Y-m-d H:i:s')]); }
            catch (PDOException $e) { if ($e->getCode()==='23000') throw new RuntimeException('Esta marca ya fue registrada y no se modificó.'); throw $e; }
            return 'Ingreso registrado para el turno programado ('.number_format($recognized,2,',','.').' horas reconocidas) a las '.$now->format('H:i').'.';
            });
            $this->publicForm($successMessage,false,$token,$csrf);
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'El servicio de prueba no está disponible. Informa al supervisor.';
            $this->publicForm($message,true,$token,$csrf);
        }
    }

    private function managerError(string $message): never {
        $_SESSION['attendance_qr_flash']=$message; $_SESSION['attendance_qr_error']=true; go('attendance-qr-pilot');
    }
}
