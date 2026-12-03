<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/inc/autoload.php';

use GlpiPlugin\G4freports\Ses\FinanceSettings;
use GlpiPlugin\G4freports\Ses\FinancialSummary;
use GlpiPlugin\G4freports\Ses\StaffRegister;
use GlpiPlugin\G4freports\Ses\Monthly\V1\FinanceSettings as HistoricalFinanceSettings;

$checks = 0;
function frontCheck(bool $ok, string $label): void {
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException($label);
}
$fronts = FinanceSettings::defaultBaseline()['contract_fronts'];
foreach ([FinanceSettings::class, HistoricalFinanceSettings::class] as $resolver) {
    $cases = [
        [['profile' => ' ANALISTA  DE REDES E DE COMUNICAÇÃO DE DADOS SÊNIOR '], 'conectividade'],
        [['name' => 'Novo analista novembro', 'profile' => 'Analista de redes e de comunicação de dados Sênior'], 'conectividade'],
        [['profile' => 'TÉCNICO DE REDES (TELECOMUNICAÇÕES) SÊNIOR'], 'conectividade'],
        [['profile' => 'ANALISTA DE SUPORTE COMPUTACIONAL PLENO', 'name' => 'Outro Analista'], 'aplicacoes'],
        [['profile' => 'ANALISTA DE SUPORTE COMPUTACIONAL SÊNIOR'], 'aplicacoes'],
        [['name' => 'JANAINA DE OLIVEIRA COELHO', 'profile' => 'Analista de suporte computacional Pleno'], 'monitoramento'],
        [['name' => 'RAEL ALMEIDA DA SILVA ROSARIO', 'profile' => 'Analista de suporte computacional Sênior'], 'monitoramento'],
        [['name' => 'Outra pessoa', 'profile' => 'Analista de suporte computacional Sênior', 'service_front' => 'monitoramento'], 'monitoramento'],
        [['name' => 'Outro Analista', 'profile' => 'Analista de suporte computacional Sênior', 'service_front' => 'deleted'], '__unmapped'],
        [['name' => 'Cargo novo', 'profile' => 'Cargo sem mapeamento'], '__unmapped'],
    ];
    foreach ($cases as [$row, $expected]) {
        // Historical V1 is checksum-protected and intentionally retains its original
        // ambiguous-profile resolution. Current SES uses the new operational defaults.
        $historicalExpected = $expected;
        if ($resolver === HistoricalFinanceSettings::class) {
            $profileKey = FinanceSettings::profileKey((string)($row['profile'] ?? ''));
            if ((in_array($profileKey, ['analista de suporte computacional pleno', 'analista de suporte computacional senior'], true)
                || $profileKey === 'tecnico de rede (telecomunicacoes) senior')
                && empty($row['service_front'])) $historicalExpected = '__unmapped';
        }
        frontCheck($resolver::resolveFront($row, $fronts) === $historicalExpected, $resolver . ': ' . ($row['name'] ?? $row['profile']));
    }
}

$source = [
    ['id' => 'new-network', 'name' => 'Novo analista novembro', 'profile' => 'Analista de redes e de comunicação de dados Sênior',
     'admission_date' => '2026-11-01', 'monthly_value' => '18364.59'],
    ['id' => 'net-tech', 'name' => 'Eules Alves Teixeira', 'profile' => 'Técnico de Redes (Telecomunicações) Sênior',
     'admission_date' => '2026-11-11', 'monthly_value' => '6757.55'],
    ['id' => 'unbilled-network', 'name' => 'Arthur da Silva Faustino Mendes', 'profile' => 'Técnico de Redes (Telecomunicações) Sênior',
     'admission_date' => '2026-01-01', 'monthly_value' => '6757.55', 'billing_days_overrides' => ['2026-11' => 0]],
    ['id' => 'applications', 'name' => 'Hiago Oliveira Drigo', 'profile' => 'Analista de suporte computacional Pleno',
     'admission_date' => '2026-01-01', 'monthly_value' => '9182.02'],
    ['id' => 'janaina', 'name' => 'Janaina de Oliveira Coelho', 'profile' => 'Analista de suporte computacional Pleno',
     'admission_date' => '2026-01-01', 'monthly_value' => '9182.02'],
    ['id' => 'rael', 'name' => 'Rael Almeida da Silva Rosario', 'profile' => 'Analista de suporte computacional Sênior',
     'admission_date' => '2026-01-01', 'monthly_value' => '14053.37'],
];
$staff = StaffRegister::summarize(StaffRegister::rows($source), '2026-11');
$financial = FinancialSummary::build(['period' => ['month' => '2026-11'], 'staff_register' => $staff]);
$monthly = array_column($financial['monthly_fronts'], null, 'id');
frontCheck($monthly['conectividade']['professionals'] === 2, 'Two billed network workers; zero-day worker excluded');
frontCheck($monthly['aplicacoes']['professionals'] === 1, 'New/default support analyst assigned to applications');
frontCheck($monthly['monitoramento']['professionals'] === 2, 'Janaina and Rael allocated to monitoring');
frontCheck(!isset($monthly['__unmapped']), 'Known professional profiles do not create an unmapped bucket');
frontCheck($monthly['conectividade']['billed_value'] === '22869.62', 'Network front includes partial and full billing only');
frontCheck($financial['gross_value'] === '55287.03', 'Gross billing sum does not change with front classification');
echo "SES automatic front mapping: {$checks} assertions passed.\n";
