<?php
declare(strict_types=1);

final class ModulePermissions {
    public const MODULES = [
        'parameters' => 'Parámetros Previred',
        'employees' => 'Base de trabajadores',
        'variables' => 'Variables y cálculos',
        'payslips' => 'Liquidaciones y reportes',
        'attendance' => 'Novedades de asistencia',
        'attendance-summary' => 'Libro de asistencia',
        'medical-leaves' => 'Licencias médicas',
        'overtime' => 'Horas extra',
        'advances' => 'Anticipos',
        'unworked-hours' => 'Horas no trabajadas',
        'vacations' => 'Vacaciones',
        'loans' => 'Préstamos empresa',
    ];

    public static function moduleForPage(string $page, array $query = []): ?string {
        if ($page === 'periods') return ($query['sheet'] ?? '') === 'payslips' ? 'payslips' : 'variables';

        $groups = [
            'parameters' => ['parameters','parameters-review','parameters-edit','parameter-advanced','period-new','period-save','parameter-save','parameter-advanced-save','parameter-example','period-close','period-reopen','period-status'],
            'employees' => ['employees','employee-new','employee-save','employee-delete','employee-restore','employee-template','employee-csv-import','employees-grid-save','excel-import','employee-shift-types','employee-shift-type-save'],
            'variables' => ['variables','variables-grid','variables-save','calculate','family-allowances'],
            'payslips' => ['payslips','payslips-all','payslips-all-pdf','payslip','payslip-pdf','book','book-excel','summary','lre','guide'],
            'attendance' => ['attendance','attendance-day-save','attendance-day-close','attendance-day-reopen','attendance-worker-month-save','attendance-close-day','attendance-reopen-day','attendance-qr-pilot','shift-planning','shift-planning-type-save','attendance-shift-save','attendance-shift-delete','employee-shift-types','employee-shift-type-save'],
            'attendance-summary' => ['attendance-summary'],
            'medical-leaves' => ['medical-leaves','medical-leave-save','medical-leave-download'],
            'overtime' => ['overtime','overtime-save','overtime-delete'],
            'advances' => ['advances','advance-save','advance-delete'],
            'unworked-hours' => ['unworked-hours','unworked-hours-save','unworked-hours-delete'],
            'vacations' => ['vacations','vacation-save'],
            'loans' => ['loans','loan-create','loan-cancel','loan-postpone'],
        ];
        foreach ($groups as $module => $pages) if (in_array($page, $pages, true)) return $module;
        return null;
    }

    public static function tableExists(PDO $pdo): bool {
        try { $pdo->query('SELECT 1 FROM role_module_permissions LIMIT 1'); return true; }
        catch (Throwable) { return false; }
    }

    public static function allowed(PDO $pdo, int $companyId, string $role, string $module): bool {
        if (!isset(self::MODULES[$module]) || !self::tableExists($pdo)) return true;
        $q = $pdo->prepare('SELECT enabled FROM role_module_permissions WHERE company_id=? AND role=? AND module_key=?');
        $q->execute([$companyId, $role, $module]);
        $value = $q->fetchColumn();
        return $value === false ? true : (int)$value === 1;
    }

    public static function save(PDO $pdo, int $companyId, string $role, array $enabledModules): void {
        if (!in_array($role, ['admin','operator'], true)) throw new InvalidArgumentException('Rol inválido.');
        $pdo->beginTransaction();
        try {
            $delete = $pdo->prepare('DELETE FROM role_module_permissions WHERE company_id=? AND role=?');
            $delete->execute([$companyId, $role]);
            $insert = $pdo->prepare('INSERT INTO role_module_permissions(company_id,role,module_key,enabled) VALUES(?,?,?,?)');
            foreach (self::MODULES as $key => $_label) $insert->execute([$companyId, $role, $key, in_array($key, $enabledModules, true) ? 1 : 0]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}
