<?php

use GlpiPlugin\Crm\Analise;
use GlpiPlugin\Crm\Conversa;
use GlpiPlugin\Crm\Funil;
use GlpiPlugin\Crm\Menu;

Session::checkLoginUser();
if (!Conversa::canView()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
$funil = (int) ($_GET['funil'] ?? 0) ?: Funil::default();
$dias = in_array((int) ($_GET['dias'] ?? 180), [30, 90, 180, 365], true) ? (int) $_GET['dias'] : 180;
$fc = Analise::forecast($funil);
$conv = Analise::conversion($funil, $dias);
$time = Analise::timeInStage($funil);
$lost = Analise::lostByReason($dias);
$byChannel = Analise::winRate('canal', $dias);
$byUser = Analise::winRate('atendente', $dias);
$months = ['', 'jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];

Menu::header('Análise do funil', 'analise');
$funisOpts = '';
foreach (Funil::all() as $f) {
    $funisOpts .= "<option value='" . (int) $f['id'] . "'" . ((int) $f['id'] === $funil ? ' selected' : '') . '>' . Menu::e($f['name']) . '</option>';
}
echo "<div class='crm'>" . Menu::title('Análise do funil', 'analise', "<form method='get' class='d-flex gap-2'><select class='form-select form-select-sm' name='funil' onchange='this.form.submit()'>$funisOpts</select>"
    . "<select class='form-select form-select-sm' name='dias' onchange='this.form.submit()'>" . implode('', array_map(fn ($d) => "<option value='$d'" . ($d === $dias ? ' selected' : '') . ">Últimos $d dias</option>", [30, 90, 180, 365])) . "</select></form>") . "</div>";

$brl = fn (float $v) => Menu::e(Conversa::money($v));
echo "<div class='crm'><div class='row g-3'>";

// previsão por mês
$maxF = max(1, ...array_merge([1], array_column($fc['months'], 'value')));
echo "<div class='col-xl-7'><div class='card h-100'><div class='card-header'><h3 class='card-title'>Previsão por mês de fechamento</h3><div class='ms-auto small text-secondary'>valor e valor ponderado pela etapa</div></div><div class='card-body'>";
foreach ($fc['months'] as $m) {
    $lbl = $months[(int) substr($m['month'], 5, 2)] . '/' . substr($m['month'], 2, 2);
    echo "<div class='mb-3'><div class='d-flex justify-content-between small'><b>$lbl</b><span>{$m['n']} oportunidade(s) · {$brl($m['value'])} · <b class='text-success'>" . $brl($m['weighted']) . "</b> ponderado</span></div>"
        . "<div class='crm-meter'><span style='--c:#93c5fd;width:" . round(100 * $m['value'] / $maxF) . "%'></span></div><div class='crm-meter mt-1'><span style='--c:#22c55e;width:" . round(100 * $m['weighted'] / $maxF) . "%'></span></div></div>";
}
if (!$fc['months']) {
    echo "<div class='text-secondary text-center py-3'>Nenhuma oportunidade com data de fechamento prevista. Preencha \"Fechamento previsto\" na ficha.</div>";
}
if ($fc['nodate']['n']) {
    echo "<div class='alert alert-warning py-2 mb-0'><i class='ti ti-calendar-question me-1'></i><b>{$fc['nodate']['n']}</b> oportunidade(s) sem data prevista somam " . $brl($fc['nodate']['value']) . " (" . $brl($fc['nodate']['weighted']) . " ponderado).</div>";
}
echo "</div></div></div>";

// conversão entre etapas
echo "<div class='col-xl-5'><div class='card h-100'><div class='card-header'><h3 class='card-title'>Conversão entre etapas</h3><div class='ms-auto small text-secondary'>quantas chegaram em cada etapa</div></div><div class='card-body'>";
foreach ($conv['stages'] as $s) {
    echo "<div class='mb-2'><div class='d-flex justify-content-between small'><span>" . Menu::e($s['name']) . "</span><b>{$s['n']}</b><span class='text-secondary'>{$s['of_first']}% do início · {$s['of_prev']}% da anterior</span></div><div class='crm-meter'><span style='--c:" . Menu::e($s['color']) . ";width:{$s['of_first']}%'></span></div></div>";
}
echo "<div class='small mt-3'><i class='ti ti-trophy text-success'></i> <b>{$conv['won']}</b> venda(s) ganha(s) no período.</div></div></div></div>";

// tempo por etapa
$maxT = max(1, ...array_merge([1], array_map(fn ($t) => (float) $t['days'], $time)));
echo "<div class='col-xl-6'><div class='card h-100'><div class='card-header'><h3 class='card-title'>Tempo médio em cada etapa</h3></div><div class='card-body'>";
foreach ($time as $t) {
    echo "<div class='mb-2'><div class='d-flex justify-content-between small'><span>" . Menu::e($t['name']) . "</span><b>" . ($t['days'] !== null ? str_replace('.', ',', (string) $t['days']) . ' dia(s)' : '—') . "</b></div><div class='crm-meter'><span style='--c:" . Menu::e($t['color']) . ";width:" . ($t['days'] !== null ? round(100 * $t['days'] / $maxT) : 0) . "%'></span></div></div>";
}
echo "<div class='small text-secondary mt-2'>Calculado pelo histórico de etapas. Etapas com muito tempo são os gargalos do funil.</div></div></div></div>";

// perdas por motivo
$maxL = max(1, ...array_merge([1], array_column($lost, 'n')));
echo "<div class='col-xl-6'><div class='card h-100'><div class='card-header'><h3 class='card-title'>Perdas por motivo</h3></div><div class='card-body'>";
foreach ($lost as $k => $l) {
    echo "<div class='mb-2'><div class='d-flex justify-content-between small'><span>" . Menu::e($k) . "</span><b>{$l['n']} · " . $brl($l['value']) . "</b></div><div class='crm-meter'><span style='--c:#ef4444;width:" . round(100 * $l['n'] / $maxL) . "%'></span></div></div>";
}
if (!$lost) {
    echo "<div class='text-secondary text-center py-3'>Nenhuma perda no período.</div>";
}
echo "</div></div></div>";

// ganhos por canal e atendente
foreach ([['Ganhos e perdas por canal', $byChannel], ['Ganhos e perdas por atendente', $byUser]] as [$title, $data]) {
    echo "<div class='col-xl-6'><div class='card h-100'><div class='card-header'><h3 class='card-title'>$title</h3></div><div class='table-responsive'><table class='table card-table table-vcenter'><thead><tr><th></th><th class='text-end'>Ganhas</th><th class='text-end'>Perdidas</th><th class='text-end'>Taxa</th><th class='text-end'>Vendido</th></tr></thead><tbody>";
    foreach ($data as $k => $r) {
        echo "<tr><td>" . Menu::e($k) . "</td><td class='text-end'>{$r['won']}</td><td class='text-end'>{$r['lost']}</td><td class='text-end'><b>{$r['rate']}%</b></td><td class='text-end'>" . $brl($r['value']) . "</td></tr>";
    }
    if (!$data) {
        echo "<tr><td colspan='5' class='text-center text-secondary py-3'>Sem fechamentos no período.</td></tr>";
    }
    echo "</tbody></table></div></div></div>";
}
echo "</div></div>";
Html::footer();
