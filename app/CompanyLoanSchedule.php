<?php
declare(strict_types=1);

/** Pure date logic for moving only unpaid installments one month forward. */
final class CompanyLoanSchedule {
    /** @return list<array{id:int,installment_number:int,old_due_period:string,new_due_period:string}> */
    public static function postponePending(array $installments,string $fromPeriod): array {
        PayrollPeriods::validatePeriod($fromPeriod);
        $moves=[];
        foreach($installments as $installment){
            if(($installment['status']??'')!=='pending'||(string)($installment['due_period']??'')<$fromPeriod)continue;
            $old=(string)$installment['due_period'];PayrollPeriods::validatePeriod($old);
            $date=DateTimeImmutable::createFromFormat('!Y-m-d',$old.'-01');
            if(!$date)throw new RuntimeException('Una cuota tiene un período inválido.');
            $next=$date->modify('+1 month')->format('Y-m');PayrollPeriods::validatePeriod($next);
            $moves[]=['id'=>(int)$installment['id'],'installment_number'=>(int)$installment['installment_number'],'old_due_period'=>$old,'new_due_period'=>$next];
        }
        if(!$moves)throw new RuntimeException('No hay cuotas pendientes desde el período seleccionado para postergar.');
        return $moves;
    }
}
