<?php
declare(strict_types=1);

/** Recurring fixed schedule plus dated shift overrides/variable shifts. */
final class AttendanceSchedule {
    public const DEFAULT_BREAK_MINUTES = 60;

    public static function fixedShift(string $date): ?array {
        $weekday = (int)(new DateTimeImmutable($date))->format('N');
        if ($weekday < 1 || $weekday > 5) return null;
        $end = $weekday <= 2 ? '18:00:00' : '17:00:00';
        return [
            'shift_kind' => 'fixed',
            'start_at' => $date.' 08:00:00',
            'end_at' => $date.' '.$end,
            'break_minutes' => self::DEFAULT_BREAK_MINUTES,
            'compensatory_rest_date' => null,
        ];
    }

    public static function paidHours(string $startAt, string $endAt, int $breakMinutes): float {
        $start = new DateTimeImmutable($startAt, new DateTimeZone('America/Santiago'));
        $end = new DateTimeImmutable($endAt, new DateTimeZone('America/Santiago'));
        $minutes = (int)(($end->getTimestamp() - $start->getTimestamp()) / 60) - $breakMinutes;
        if ($minutes < 0) throw new InvalidArgumentException('La colación no puede superar la duración del turno.');
        return round($minutes / 60, 2);
    }

    /**
     * Build the expected roster for a date from employee type, date-specific
     * assignments and linked compensatory-rest dates.
     *
     * @return array<int,array<string,mixed>> keyed by employee id
     */
    public static function roster(array $employees, array $assignments, string $date, bool $historicalInference = false): array {
        $byDate = $rests = [];
        foreach ($assignments as $assignment) {
            $employeeId = (int)$assignment['employee_id'];
            if ((string)$assignment['work_date'] === $date) $byDate[$employeeId] = $assignment;
            if (($assignment['compensatory_rest_date'] ?? null) === $date) $rests[$employeeId] = $assignment;
        }
        $roster = [];
        foreach ($employees as $employee) {
            if ($historicalInference ? !self::employeeEmployedOn($employee, $date) : !self::employeeCurrent($employee, $date)) continue;
            $id = (int)$employee['id'];
            if (isset($rests[$id])) {
                $roster[$id] = ['employee'=>$employee,'status'=>'compensatory_rest','shift'=>null,'assignment'=>$rests[$id]];
                continue;
            }
            $shift = $byDate[$id] ?? null;
            $effectiveFrom=$historicalInference?(string)($employee['hire_date']??'0001-01-01'):((string)($employee['shift_effective_from']??'')?:(new DateTimeImmutable('now',new DateTimeZone('America/Santiago')))->format('Y-m-d'));
            if ($shift === null && ($employee['shift_type'] ?? 'fixed') === 'fixed'
                && $date >= $effectiveFrom) $shift = self::fixedShift($date);
            if ($shift === null) continue;
            $break = (int)($shift['break_minutes'] ?? self::DEFAULT_BREAK_MINUTES);
            $hours = self::paidHours((string)$shift['start_at'], (string)$shift['end_at'], $break);
            $roster[$id] = ['employee'=>$employee,'status'=>'present','shift'=>$shift,'assignment'=>$byDate[$id] ?? null,'scheduled_hours'=>$hours];
        }
        return $roster;
    }

    public static function employeeCurrent(array $employee, string $date): bool {
        return ($employee['status'] ?? 'Activo') === 'Activo'
            && (empty($employee['hire_date']) || $employee['hire_date'] <= $date)
            && (empty($employee['termination_date']) || $employee['termination_date'] >= $date);
    }

    /** Employment bounds for historical attendance; current active status must not erase past days. */
    public static function employeeEmployedOn(array $employee, string $date): bool {
        return (empty($employee['hire_date']) || $employee['hire_date'] <= $date)
            && (empty($employee['termination_date']) || $employee['termination_date'] >= $date);
    }

    public static function isSameWeek(string $firstDate, string $secondDate): bool {
        $first = new DateTimeImmutable($firstDate);
        $second = new DateTimeImmutable($secondDate);
        $days = (int)$first->diff($second)->format('%r%a');
        return $days >= 0 && $days < 7;
    }
}
