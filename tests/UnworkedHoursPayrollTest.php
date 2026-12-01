<?php
declare(strict_types=1);
require_once __DIR__.'/../app/PayrollPeriods.php';

function unworkedHoursCheck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}

unworkedHoursCheck(PayrollPeriods::effectiveAbsentHours(1.25,2.25,2)===2.25,'Dated records must take precedence over legacy manual hours and avoid duplicate discounts.');
unworkedHoursCheck(PayrollPeriods::effectiveAbsentHours(1.25,0,0)===1.25,'Existing manual hours must remain effective until dated records are entered.');
unworkedHoursCheck(PayrollPeriods::effectiveAbsentHours(0,0,0)===0.0,'No entries must preserve the zero-hours calculation.');
$blocked=false;try{PayrollPeriods::effectiveAbsentHours(0,744.01,1);}catch(RuntimeException){$blocked=true;}
unworkedHoursCheck($blocked,'Registered hours above the monthly safety limit must be rejected.');

echo "Unworked-hours payroll integration tests passed\n";
