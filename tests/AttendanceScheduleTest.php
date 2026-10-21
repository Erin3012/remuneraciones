<?php
declare(strict_types=1);
require_once __DIR__.'/../app/AttendanceSchedule.php';

$monday=AttendanceSchedule::fixedShift('2026-10-05');
$wednesday=AttendanceSchedule::fixedShift('2026-10-07');
if(AttendanceSchedule::paidHours($monday['start_at'],$monday['end_at'],$monday['break_minutes'])!==9.0)throw new RuntimeException('Lunes debe tener 9 horas efectivas.');
if(AttendanceSchedule::paidHours($wednesday['start_at'],$wednesday['end_at'],$wednesday['break_minutes'])!==8.0)throw new RuntimeException('Miércoles debe tener 8 horas efectivas.');
$week=0;foreach(['2026-10-05','2026-10-06','2026-10-07','2026-10-08','2026-10-09'] as $date){$shift=AttendanceSchedule::fixedShift($date);$week+=AttendanceSchedule::paidHours($shift['start_at'],$shift['end_at'],$shift['break_minutes']);}
if($week!==42.0)throw new RuntimeException('La jornada semanal efectiva debe sumar 42 horas.');
if(AttendanceSchedule::fixedShift('2026-10-10')!==null)throw new RuntimeException('Sábado no debe crear turno fijo automáticamente.');
$employee=['id'=>7,'status'=>'Activo','hire_date'=>'2026-01-01','termination_date'=>null,'shift_type'=>'variable','shift_effective_from'=>'2026-10-01'];
$assignment=['employee_id'=>7,'work_date'=>'2026-10-10','shift_kind'=>'night','start_at'=>'2026-10-10 22:00:00','end_at'=>'2026-10-11 06:00:00','break_minutes'=>60,'compensatory_rest_date'=>'2026-10-12'];
$roster=AttendanceSchedule::roster([$employee],[$assignment],'2026-10-10');if(($roster[7]['scheduled_hours']??null)!==7.0)throw new RuntimeException('Turno nocturno que cruza medianoche debe descontar la colación.');
$rest=AttendanceSchedule::roster([$employee],[$assignment],'2026-10-12');if(($rest[7]['status']??'')!=='compensatory_rest')throw new RuntimeException('El día asociado debe ser descanso compensatorio.');
if(!AttendanceSchedule::isSameWeek('2026-10-10','2026-10-12'))throw new RuntimeException('Las fechas de turno y descanso deberían estar en la misma semana.');
$historicalEmployee=['id'=>8,'status'=>'Inactivo','hire_date'=>'2026-01-01','termination_date'=>'2026-10-30','shift_type'=>'fixed','shift_effective_from'=>'2026-10-16'];
$historical=AttendanceSchedule::roster([$historicalEmployee],[],'2026-02-02',true);if(!isset($historical[8]))throw new RuntimeException('La inferencia histórica debe considerar fecha de ingreso y no estado actual o fecha efectiva reciente.');
if(AttendanceSchedule::roster([$historicalEmployee],[],'2026-11-02',true))throw new RuntimeException('No se debe inferir asistencia después de la fecha de término.');
echo "AttendanceScheduleTest OK\n";
