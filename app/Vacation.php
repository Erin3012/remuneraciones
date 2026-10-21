<?php
declare(strict_types=1);

/** Company-scoped vacation date ranges. Stored dates are not a payroll-day deduction. */
final class Vacation {
    public static function segments(string $startDate,string $endDate): array {
        $start=self::date($startDate);$end=self::date($endDate);
        if($end<$start)throw new RuntimeException('La fecha de término no puede ser anterior al inicio.');
        if($start->diff($end)->days>365)throw new RuntimeException('El período no puede superar 366 días.');
        $segments=[];
        for($cursor=$start;$cursor<=$end;){$month=$cursor->format('Y-m');$monthEnd=new DateTimeImmutable($cursor->format('Y-m-t'));$segmentEnd=$monthEnd<$end?$monthEnd:$end;$segments[$month]=['period'=>$month,'start_date'=>$cursor->format('Y-m-d'),'end_date'=>$segmentEnd->format('Y-m-d'),'calendar_dates'=>(int)$cursor->diff($segmentEnd)->days+1];$cursor=$segmentEnd->modify('+1 day');}
        return $segments;
    }

    private static function date(string $value): DateTimeImmutable {
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);$errors=DateTimeImmutable::getLastErrors();
        if(!$date||($errors&&($errors['warning_count']||$errors['error_count']))||$date->format('Y-m-d')!==$value)throw new RuntimeException('Ingresa fechas válidas en formato año-mes-día.');
        return $date;
    }

    public static function activeDates(PDO $pdo,int $companyId,string $period): array {
        $start=$period.'-01';$end=date('Y-m-t',strtotime($start));$q=$pdo->prepare('SELECT id,employee_id,start_date,end_date,reference FROM vacation_periods WHERE company_id=? AND start_date<=? AND end_date>=? ORDER BY start_date,id');$q->execute([$companyId,$end,$start]);$rows=$q->fetchAll();$employees=[];$dates=[];
        foreach($rows as $row){$id=(int)$row['employee_id'];$employees[$id]??=['dates'=>[],'period_ids'=>[]];$employees[$id]['period_ids'][]=(int)$row['id'];$from=max($start,(string)$row['start_date']);$to=min($end,(string)$row['end_date']);for($date=$from;$date<=$to;$date=date('Y-m-d',strtotime($date.' +1 day'))){$employees[$id]['dates'][]=$date;$dates[$date][$id]=$row;}}
        foreach($employees as &$entry)$entry['dates']=array_values(array_unique($entry['dates']));unset($entry);
        return ['employees'=>$employees,'dates'=>$dates,'periods'=>$rows];
    }
}
