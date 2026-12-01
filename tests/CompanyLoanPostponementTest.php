<?php
declare(strict_types=1);
require_once __DIR__.'/../app/PayrollPeriods.php';
require_once __DIR__.'/../app/CompanyLoanSchedule.php';

function loanScheduleCheck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}

$schedule=[
    ['id'=>11,'installment_number'=>1,'due_period'=>'2026-09','status'=>'paid'],
    ['id'=>12,'installment_number'=>2,'due_period'=>'2026-10','status'=>'pending'],
    ['id'=>13,'installment_number'=>3,'due_period'=>'2026-11','status'=>'pending'],
];
$moves=CompanyLoanSchedule::postponePending($schedule,'2026-10');
loanScheduleCheck(count($moves)===2,'Only pending installments on/after the selected month should move.');
loanScheduleCheck($moves[0]['id']===12&&$moves[0]['new_due_period']==='2026-11','The selected month installment should be postponed one month.');
loanScheduleCheck($moves[1]['id']===13&&$moves[1]['new_due_period']==='2026-12','Later unpaid installments should move with it.');
loanScheduleCheck($schedule[0]['due_period']==='2026-09'&&$schedule[0]['status']==='paid','Paid installments must remain untouched.');
$yearEnd=CompanyLoanSchedule::postponePending([['id'=>1,'installment_number'=>4,'due_period'=>'2026-12','status'=>'pending']],'2026-12');
loanScheduleCheck($yearEnd[0]['new_due_period']==='2027-01','Postponement must cross the year boundary correctly.');
$blocked=false;try{CompanyLoanSchedule::postponePending([], '2026-10');}catch(RuntimeException){$blocked=true;}
loanScheduleCheck($blocked,'An empty set of installments must not be treated as a successful postponement.');

echo "Company-loan postponement tests passed\n";
