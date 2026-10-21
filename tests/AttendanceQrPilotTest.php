<?php
declare(strict_types=1);
require_once __DIR__.'/../app/AttendanceQrPilotController.php';

$valid = ['123456785','11111114','15432100K','154321004'];
foreach ($valid as $rut) {
    if (AttendanceQrPilotController::normalizeRut($rut) === null) throw new RuntimeException('RUT válido rechazado: '.$rut);
}
foreach (['12.345.678-5','1234567','15432100K'] as $rut) {
    if (AttendanceQrPilotController::normalizeRut($rut) === null) throw new RuntimeException('Se rechazó un RUT no vacío que debe compararse con la ficha: '.$rut);
}
if (AttendanceQrPilotController::normalizeRut('') !== null) throw new RuntimeException('Se aceptó un RUT vacío.');
if (AttendanceQrPilotController::storedRut('12.345.678-5') !== '123456785') throw new RuntimeException('Normalización del RUT guardado incorrecta.');
if (AttendanceQrPilotController::isEmployeeCurrent(['status'=>'Activo','hire_date'=>'2026-10-09','termination_date'=>null],'2026-10-08')) throw new RuntimeException('Se aceptó antes de fecha de ingreso.');
if (!AttendanceQrPilotController::isEmployeeCurrent(['status'=>'Activo','hire_date'=>'2026-10-08','termination_date'=>'2026-10-08'],'2026-10-08')) throw new RuntimeException('No se aceptó la fecha de ingreso/término inclusiva.');
if (AttendanceQrPilotController::isEmployeeCurrent(['status'=>'Inactivo','hire_date'=>null,'termination_date'=>null],'2026-10-08')) throw new RuntimeException('Se aceptó trabajador inactivo.');
echo "AttendanceQrPilotTest OK\n";
