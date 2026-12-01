<?php
declare(strict_types=1);

final class PreviredParametersReview {
    public function __construct(private PDO $pdo) {}

    public function render(): never {
        global $user, $periodService;
        $period = (string)($_GET['period'] ?? '');
        try {
            PayrollPeriods::validatePeriod($period);
            $q = $this->pdo->prepare('SELECT values_json FROM global_parameter_versions WHERE period=?');
            $q->execute([$period]);
            $json = $q->fetchColumn();
            if ($json === false) throw new RuntimeException('No hay parámetros Previred guardados para este período.');
            $p = json_decode((string)$json, true, 512, JSON_THROW_ON_ERROR);
            $periodService->assertReady();
            $closed = $periodService->isClosed($period);
        } catch (Throwable $e) {
            periodError($e, 404);
        }

        $money = static fn($value): string => '$'.number_format((float)$value, 0, ',', '.');
        $number = static fn($value, int $decimals=2): string => number_format((float)$value, $decimals, ',', '.');
        $percent = static fn($value): string => number_format((float)$value * 100, 2, ',', '.').'%';
        $table = static function(string $title, array $rows, array $headers=['Concepto','Valor']): string {
            $html = '<section class="previred-panel"><h2>'.h($title).'</h2><table><thead><tr>';
            foreach ($headers as $header) $html .= '<th>'.h($header).'</th>';
            $html .= '</tr></thead><tbody>';
            foreach ($rows as $row) {
                $html .= '<tr>';
                foreach ($row as $cell) $html .= '<td>'.$cell.'</td>';
                $html .= '</tr>';
            }
            return $html.'</tbody></table></section>';
        };
        $periodDate = DateTimeImmutable::createFromFormat('!Y-m-d', $period.'-01');
        $nextDate = $periodDate?->modify('+1 month');
        $monthNames = [1=>'enero',2=>'febrero',3=>'marzo',4=>'abril',5=>'mayo',6=>'junio',7=>'julio',8=>'agosto',9=>'septiembre',10=>'octubre',11=>'noviembre',12=>'diciembre'];
        $monthLabel = static function(?DateTimeImmutable $date) use ($monthNames,$period): string { return $date ? ucfirst($monthNames[(int)$date->format('n')]).' '.$date->format('Y') : $period; };
        $capRows = [];
        if (isset($p['afp_cap_uf'])) $capRows[] = ['Tope imponible AFP', h($number($p['afp_cap_uf'])).' UF'.(isset($p['uf'])?' <small>· '.$money((float)$p['afp_cap_uf']*(float)$p['uf']).'</small>':'')];
        if (isset($p['unemployment_cap_uf'])) $capRows[] = ['Tope seguro de cesantía', h($number($p['unemployment_cap_uf'])).' UF'.(isset($p['uf'])?' <small>· '.$money((float)$p['unemployment_cap_uf']*(float)$p['uf']).'</small>':'')];
        if (isset($p['health_cap'])) $capRows[] = ['Tope mensual de salud', $money($p['health_cap'])];
        $minimumRows = [];
        foreach ([
            'minimum_wage'=>'Trabajadores dependientes e independientes',
            'minimum_wage_under18_over65'=>'Menores de 18 y mayores de 65 años',
            'minimum_wage_non_remunerational'=>'Fines no remuneracionales',
        ] as $key=>$label) if (isset($p[$key])) $minimumRows[] = [$label,$money($p[$key])];

        $afpRows = [];
        foreach (($p['afp_rates'] ?? []) as $name=>$rate) $afpRows[] = [h($name),$percent($rate)];
        $afpRows = $afpRows ?: [['Sin tasas AFP registradas','—']];
        $scRows = [];
        if (isset($p['sc_employer_indefinite'])) $scRows[] = ['Contrato indefinido · empleador',$percent($p['sc_employer_indefinite'])];
        if (isset($p['sc_employer_fixed'])) $scRows[] = ['Plazo fijo / obra o faena · empleador',$percent($p['sc_employer_fixed'])];
        if (isset($p['sc_worker'])) $scRows[] = ['Contrato indefinido · trabajador',$percent($p['sc_worker'])];
        $socialRows = [];
        foreach ([
            'sis'=>'Seguro de invalidez y sobrevivencia (SIS)',
            'mutual'=>'Tasa básica Mutual',
            'sanna'=>'Seguro SANNA',
            'reform_afp'=>'Aporte empleador · reforma AFP',
            'reform_ssp'=>'Aporte empleador · reforma previsional',
        ] as $key=>$label) if (isset($p[$key])) $socialRows[] = [$label,$percent($p[$key])];
        $healthRows = [];
        if (isset($p['health_ccaf'])) $healthRows[] = ['Distribución 7% salud · CCAF',$percent($p['health_ccaf'])];
        if (isset($p['health_fonasa_ccaf'])) $healthRows[] = ['Distribución 7% salud · Fonasa',$percent($p['health_fonasa_ccaf'])];
        $familyRows = [];
        foreach (($p['family_brackets'] ?? []) as $index=>$bracket) {
            if (!is_array($bracket) || count($bracket)<2) continue;
            $familyRows[] = ['Tramo '.chr(65+$index),$money($bracket[1]),'Renta hasta '.$money($bracket[0])];
        }
        if (count($familyRows)===3) $familyRows[] = ['Tramo D','—','Sobre el límite del tramo C'];
        $taxRows = [];
        foreach (($p['tax_brackets'] ?? []) as $bracket) {
            if (!is_array($bracket) || count($bracket)<4) continue;
            $maximum=(float)$bracket[1];
            $taxRows[] = [$money($bracket[0]),$maximum>=999999999?'Sin tope':$money($maximum),$percent($bracket[2]),$money($bracket[3])];
        }
        $otherRows=[];
        foreach (['apv_monthly_cap'=>'APV · tope mensual','apv_annual_cap'=>'APV · tope anual','deposit_agreed_annual_cap'=>'Depósito convenido · tope anual'] as $key=>$label) if (isset($p[$key])) $otherRows[]=[$label,$money($p[$key])];
        if (isset($p['uta'])) $otherRows[]=['UTA del período',$money($p['uta'])];

        $referenceRows=[];
        if (isset($p['uf'])) $referenceRows[]=['UF',$money($p['uf'])];
        if (isset($p['utm'])) $referenceRows[]=['UTM',$money($p['utm'])];
        if (isset($p['uta'])) $referenceRows[]=['UTA',$money($p['uta'])];
        $actions = '<div class="previred-review-actions"><a class="button secondary" href="?page=parameters">Volver a períodos</a>';
        if (periodAdministrator() && !$closed) $actions .= '<a class="button primary" href="?page=parameters-edit&amp;period='.rawurlencode($period).'">Editar valores básicos</a><a class="button secondary" href="?page=parameter-advanced&amp;period='.rawurlencode($period).'">Editar AFP e impuesto único</a>';
        $actions .= '</div>';
        $status = $closed ? '<span class="previred-status is-closed">Período cerrado · consulta histórica</span>' : '<span class="previred-status">Parámetros vigentes</span>';
        $grid = '<div class="previred-reference">'.$table('Valores de referencia · '.$monthLabel($periodDate),$referenceRows).$table('Rentas mínimas imponibles',$minimumRows).'</div>';
        $grid .= '<div class="previred-grid">'.$table('Topes imponibles',$capRows).$table('Tasas de cotización AFP',$afpRows,['AFP','Aporte del trabajador']).$table('Seguro de cesantía',$scRows).$table('Seguros y aportes del empleador',$socialRows).$table('Distribución del 7% de salud',$healthRows).$table('Asignación familiar',$familyRows,['Tramo','Monto por carga','Límite de renta']).'</div>';
        if ($taxRows) $grid .= $table('Impuesto único de segunda categoría',$taxRows,['Renta desde','Renta hasta','Tasa','Factor de rebaja']);
        if ($otherRows) $grid .= $table('Ahorro previsional y otros topes',$otherRows);
        $body = '<link rel="stylesheet" href="previred-review.css?v=20261102-1"><section class="previred-review"><header class="previred-review-header"><div><p class="eyebrow">INDICADORES PREVISIONALES PREVIRED</p><h1>Parámetros '.$monthLabel($periodDate).'</h1><p>Para cotizaciones a pagar en '.$monthLabel($nextDate).' · Remuneraciones '.$period.'</p></div>'.$status.'</header>'.$actions.'<div class="previred-highlight"><strong>Período de remuneraciones '.$period.'</strong><span>Valores globales aplicados a las empresas del sistema.</span></div>'.$grid.$actions.'</section>';
        layout('Indicadores previsionales',$body);
        exit;
    }
}
