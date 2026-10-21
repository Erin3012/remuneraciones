<?php
declare(strict_types=1);
require_once __DIR__.'/../app/MedicalLeave.php';

$cases=[
    ['2026-09-30',1,['2026-09'=>1]],
    ['2026-09-29',5,['2026-09'=>2,'2026-10'=>3]],
    ['2026-12-30',4,['2026-12'=>2,'2027-01'=>2]],
    ['2026-02-01',28,['2026-02'=>28]],
];
foreach($cases as [$start,$days,$expected]){
    $segments=MedicalLeave::segments($start,$days);$actual=[];foreach($segments as $month=>$segment)$actual[$month]=$segment['days'];
    if($actual!==$expected)throw new RuntimeException('Distribución mensual incorrecta para '.$start.'.');
    $total=array_sum($actual);if($total!==$days)throw new RuntimeException('La suma de días por mes no coincide con los días certificados.');
    $allDays=[];foreach($segments as $segment){for($date=$segment['start_date'];$date<=$segment['end_date'];$date=date('Y-m-d',strtotime($date.' +1 day')))$allDays[]=$date;}
    $end=end($allDays);$expectedEnd=date('Y-m-d',strtotime($start.' +'.($days-1).' days'));if($end!==$expectedEnd)throw new RuntimeException('El término inclusivo de la licencia es incorrecto.');
}
foreach(['2026-02-30','2026/09/01','not-a-date'] as $invalid){try{MedicalLeave::segments($invalid,1);throw new RuntimeException('Se aceptó una fecha inválida: '.$invalid);}catch(RuntimeException $e){if(str_contains($e->getMessage(),'Se aceptó'))throw $e;}}
foreach([0,366] as $invalidDays){try{MedicalLeave::segments('2026-09-01',$invalidDays);throw new RuntimeException('Se aceptó una cantidad de días fuera del rango.');}catch(RuntimeException $e){if(str_contains($e->getMessage(),'Se aceptó'))throw $e;}}
if(MedicalLeave::payrollDays(4,['mode'=>'replace','legacy_days'=>3])!==4)throw new RuntimeException('La opción reemplazar debe usar los días certificados.');
if(MedicalLeave::payrollDays(4,['mode'=>'supplement','legacy_days'=>3])!==7)throw new RuntimeException('La opción complementar debe sumar el valor manual previo.');
echo "MedicalLeaveTest OK\n";
