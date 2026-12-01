<?php
require_once __DIR__.'/../app/PayrollCalculator.php';
$p=['uf'=>34500,'minimum_wage'=>500000,'afp_cap_uf'=>81.6,'unemployment_cap_uf'=>122.4,'health_cap'=>166320,'mutual'=>.009,'sis'=>.0153,'sc_worker'=>.006,'sc_employer_indefinite'=>.024,'sc_employer_fixed'=>.03,'sanna'=>.0003,'reform_afp'=>.001,'reform_ssp'=>.009,'family_allowance'=>15000,'afp_rates'=>['Modelo'=>.1177],'tax_brackets'=>[[0,941638,0,0]]];
$e=['base_salary'=>850000,'contract_type'=>'Indefinido','gratification_type'=>'Art.50','health_institution'=>'Fonasa','isapre_plan_uf'=>0,'afp'=>'Modelo','meal_allowance'=>0,'transport_allowance'=>0,'family_loads'=>0,'mutual_rate'=>.009,'contributes_afp'=>1];
$v=['medical_leave_days'=>0,'unpaid_leave_days'=>0,'overtime_50'=>0,'overtime_100'=>0,'agreed_overtime_hours'=>0,'agreed_overtime_value'=>0,'taxable_bonus'=>0,'commissions'=>0,'guaranteed_gratification'=>0,'non_taxable_bonus'=>0,'viatico'=>0,'advance'=>0,'company_loan'=>0,'ccaf_loan'=>0,'other_discounts'=>0];
$calculator=new PayrollCalculator();$base=$calculator->calculate($e,$v,$p);$withAdvance=$calculator->calculate($e,array_replace($v,['advance'=>75000]),$p);
assert((int)$withAdvance['advance']===75000);assert($withAdvance['discounts']===$base['discounts']+75000);assert($withAdvance['net']===$base['net']-75000);
$hours=$calculator->calculate($e,array_replace($v,['overtime_50'=>1.25,'attendance_overtime_50'=>2,'overtime_entry_50'=>3.5,'overtime_100'=>.5,'attendance_overtime_100'=>1,'overtime_entry_100'=>2,'agreed_overtime_hours'=>1.5,'agreed_overtime_value'=>4000,'agreed_overtime_module_hours'=>2,'agreed_overtime_module_amount'=>9000]),$p);
assert($hours['manualOt50Hours']===1.25);assert($hours['attendanceOt50Hours']===2.0);assert($hours['overtimeEntry50Hours']===3.5);
assert($hours['manualOt100Hours']===.5);assert($hours['attendanceOt100Hours']===1.0);assert($hours['overtimeEntry100Hours']===2.0);
assert($hours['manualAgreedOtHours']===1.5);assert($hours['agreedOvertimeModuleHours']===2.0);
echo "Advance and overtime payroll tests passed\n";
