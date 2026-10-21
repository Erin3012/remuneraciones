<?php
declare(strict_types=1);

/** Medical leave date arithmetic and company-scoped persistence helpers. */
final class MedicalLeave {
    private const MIME_TYPES=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'];
    public static function segments(string $startDate, int $days): array {
        $start=DateTimeImmutable::createFromFormat('!Y-m-d',$startDate);
        $errors=DateTimeImmutable::getLastErrors();
        if (!$start || ($errors && ($errors['warning_count']||$errors['error_count'])) || $start->format('Y-m-d')!==$startDate) throw new RuntimeException('La fecha de inicio no es válida.');
        if ($days<1 || $days>365) throw new RuntimeException('Los días indicados deben estar entre 1 y 365.');
        $end=$start->modify('+'.($days-1).' days');$segments=[];
        for($cursor=$start;$cursor<=$end;){
            $month=$cursor->format('Y-m');$monthEnd=new DateTimeImmutable($cursor->format('Y-m-t'));
            $segmentEnd=$monthEnd<$end?$monthEnd:$end;
            $segments[$month]=['period'=>$month,'start_date'=>$cursor->format('Y-m-d'),'end_date'=>$segmentEnd->format('Y-m-d'),'days'=>(int)$cursor->diff($segmentEnd)->days+1];
            $cursor=$segmentEnd->modify('+1 day');
        }
        return $segments;
    }

    public static function activeDays(PDO $pdo,int $companyId,string $period): array {
        $start=$period.'-01';$end=date('Y-m-t',strtotime($start));
        $q=$pdo->prepare('SELECT id,employee_id,start_date,end_date,folio FROM medical_leaves WHERE company_id=? AND start_date<=? AND end_date>=? ORDER BY start_date,id');
        $q->execute([$companyId,$end,$start]);$rows=$q->fetchAll();$byEmployee=[];$dates=[];
        foreach($rows as $row){
            $id=(int)$row['employee_id'];$byEmployee[$id]??=['days'=>0,'leave_ids'=>[],'dates'=>[]];$byEmployee[$id]['leave_ids'][]=(int)$row['id'];
            $from=max($start,(string)$row['start_date']);$to=min($end,(string)$row['end_date']);
            for($date=$from;$date<=$to;$date=date('Y-m-d',strtotime($date.' +1 day'))){$byEmployee[$id]['days']++;$byEmployee[$id]['dates'][]=$date;$dates[$date][$id]=$row;}
        }
        foreach($byEmployee as &$entry)$entry['dates']=array_values(array_unique($entry['dates']));unset($entry);
        return ['employees'=>$byEmployee,'dates'=>$dates,'leaves'=>$rows];
    }

    public static function privateFilePath(string $storage,string $key,string $mime): ?string {
        $extension=self::MIME_TYPES[$mime]??null;
        return preg_match('/^[a-f0-9]{64}$/D',$key)&&$extension?$storage.'/'.$key.'.'.$extension:null;
    }

    public static function payrollDays(int $certifiedDays,?array $reconciliation): int {
        if ($certifiedDays<0) throw new RuntimeException('Los días certificados no pueden ser negativos.');
        return $certifiedDays+($reconciliation&&($reconciliation['mode']??'')==='supplement'?(int)($reconciliation['legacy_days']??0):0);
    }

    public static function reconciliation(PDO $pdo,int $companyId,int $employeeId,string $period): ?array {
        $q=$pdo->prepare('SELECT legacy_days,mode FROM medical_leave_reconciliations WHERE company_id=? AND employee_id=? AND period=?');
        $q->execute([$companyId,$employeeId,$period]);$row=$q->fetch();return $row?:null;
    }
}
