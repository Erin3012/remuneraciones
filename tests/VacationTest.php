<?php
declare(strict_types=1);
require_once __DIR__.'/../app/Vacation.php';

$cases=[
    ['2026-09-30','2026-10-02',['2026-09'=>1,'2026-10'=>2]],
    ['2026-12-30','2027-01-02',['2026-12'=>2,'2027-01'=>2]],
    ['2028-02-28','2028-03-01',['2028-02'=>2,'2028-03'=>1]],
];
foreach($cases as [$start,$end,$expected]){$actual=[];foreach(Vacation::segments($start,$end) as $month=>$segment)$actual[$month]=$segment['calendar_dates'];if($actual!==$expected)throw new RuntimeException('Distribución de fechas incorrecta para '.$start.' a '.$end.'.');if(array_sum($actual)!==(int)(new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days+1)throw new RuntimeException('Las fechas mensuales no suman el rango inclusivo.');}
foreach([['2026-02-30','2026-03-01'],['2026/09/01','2026-09-02'],['2026-10-02','2026-10-01']] as [$start,$end]){try{Vacation::segments($start,$end);throw new RuntimeException('Se aceptó un rango de fechas inválido.');}catch(RuntimeException $e){if($e->getMessage()==='Se aceptó un rango de fechas inválido.')throw $e;}}
try{Vacation::segments('2026-01-01','2027-01-02');throw new RuntimeException('Se aceptó un rango mayor a 366 días.');}catch(RuntimeException $e){if($e->getMessage()==='Se aceptó un rango mayor a 366 días.')throw $e;}
echo "VacationTest OK\n";
