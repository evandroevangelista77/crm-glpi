<?php

use GlpiPlugin\Crm\Conversa;
use GlpiPlugin\Crm\Menu;
use GlpiPlugin\Crm\Meta;

Session::checkLoginUser();
if (!Conversa::canView()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
$admin = Conversa::canConfigure();
$period = Meta::period($_GET['m'] ?? null);
$self = Menu::e(Menu::page('/front/metas.php?m=' . $period));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $admin) {
    Session::checkCSRF($_POST);
    foreach ((array) ($_POST['meta'] ?? []) as $uid => $m) {
        $pct = trim((string) ($m['pct'] ?? ''));
        Meta::save((int) $uid, $period, Conversa::parseMoney((string) ($m['value'] ?? '0')), (int) ($m['count'] ?? 0), $pct === '' ? null : (float) str_replace(',', '.', $pct));
    }
    Session::addMessageAfterRedirect('Metas salvas.', false, INFO);
    Html::redirect(Menu::page('/front/metas.php?m=' . $period));
}
if (isset($_GET['csv'])) {
    $d = Meta::table_rows($period);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="CRM-metas-' . $period . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Vendedor', 'Meta (R$)', 'Vendido (R$)', 'Atingimento (%)', 'Vendas', 'Comissão (%)', 'Comissão (R$)'], ';');
    foreach ($d['rows'] as $r) {
        fputcsv($o, [$r['name'], number_format($r['target'], 2, ',', ''), number_format($r['value'], 2, ',', ''), $r['att'] ?? '', $r['count'], number_format($r['pct'], 2, ',', ''), number_format($r['commission'], 2, ',', '')], ';');
    }
    return;
}
$d = Meta::table_rows($period);
$prev = date('Y-m', strtotime($period . '-01 -1 month'));
$next = date('Y-m', strtotime($period . '-01 +1 month'));
$months = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
$label = $months[(int) substr($period, 5, 2)] . ' de ' . substr($period, 0, 4);
$team = $d['team'];
$totalComm = array_sum(array_column($d['rows'], 'commission'));
// previsão do mês: oportunidades abertas com fechamento previsto no mês, ponderadas
$fc = \GlpiPlugin\Crm\Analise::forecast();
$monthFc = 0.0;
foreach ($fc['months'] as $m) {
    if ($m['month'] === $period) {
        $monthFc = $m['weighted'];
    }
}
Menu::header('Metas e comissões', 'metas');
echo "<div class='crm'>" . Menu::title('Metas e comissões', 'metas', "<a class='btn btn-sm btn-outline-secondary' href='?m=$prev'><i class='ti ti-chevron-left'></i></a><span class='px-2 fw-bold'>" . Menu::e(ucfirst($label)) . "</span><a class='btn btn-sm btn-outline-secondary' href='?m=$next'><i class='ti ti-chevron-right'></i></a>"
    . Menu::button('CSV', Menu::page('/front/metas.php?m=' . $period . '&csv=1'), 'ti-table-export', 'btn-outline-secondary')) . "</div>";
$kpi = fn (string $l, string $v, string $s, string $c) => "<div class='col-6 col-lg-3'><div class='crm-kpi' style='--c:$c'><div class='crm-kpi-label'>" . Menu::e($l) . "</div><div class='crm-kpi-value'>" . Menu::e($v) . "</div><div class='crm-kpi-sub'>" . Menu::e($s) . "</div></div></div>";
echo "<div class='crm'><div class='row g-3 mb-3'>"
    . $kpi('Meta da equipe', $team['target'] ? Conversa::money($team['target']) : '—', $team['target_count'] ? $team['target_count'] . ' vendas' : 'sem meta definida', '#3b82f6')
    . $kpi('Vendido no mês', Conversa::money($team['value']), $team['count'] . ' venda(s)', '#22c55e')
    . $kpi('Atingimento', $team['att'] !== null ? $team['att'] . '%' : '—', $team['target'] ? 'faltam ' . Conversa::money(max(0, $team['target'] - $team['value'])) : '', '#f59e0b')
    . $kpi('Comissão estimada', Conversa::money($totalComm), 'previsão ponderada do mês: ' . Conversa::money($monthFc), '#a855f7') . "</div>";
if ($team['att'] !== null) {
    echo "<div class='card mb-3'><div class='card-body'><div class='d-flex justify-content-between small mb-1'><span>Meta da equipe</span><b>" . $team['att'] . "%</b></div><div class='crm-meter'><span style='--c:" . ($team['att'] >= 100 ? '#22c55e' : ($team['att'] >= 70 ? '#f59e0b' : '#ef4444')) . ";width:" . min(100, $team['att']) . "%'></span></div></div></div>";
}
echo "<form method='post' action='$self'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken()]) . "<div class='card'><div class='card-header'><h3 class='card-title'>Vendedores</h3></div><div class='table-responsive'><table class='table table-vcenter card-table'>"
    . "<thead><tr><th>Vendedor</th><th class='text-end'>Meta (R$)</th><th class='text-end'>Meta (vendas)</th><th class='text-end'>Vendido</th><th style='min-width:180px'>Atingimento</th><th class='text-end'>Comissão %</th><th class='text-end'>Comissão (R$)</th></tr></thead><tbody>";
$users = Conversa::attendantOptions();
$shown = $d['rows'];
foreach ($users as $uid => $n) {
    $shown[$uid] ??= ['user' => $uid, 'name' => $n, 'target' => 0.0, 'target_count' => 0, 'value' => 0.0, 'count' => 0, 'pct' => Meta::commissionDefault(), 'commission' => 0.0, 'att' => null];
}
$rowsOut = array_merge([0 => ['user' => 0, 'name' => 'EQUIPE (meta geral)', 'target' => $team['target'], 'target_count' => $team['target_count'], 'value' => $team['value'], 'count' => $team['count'], 'pct' => null, 'commission' => 0, 'att' => $team['att']]], array_filter($shown, fn ($r) => $r['user'] > 0 && ($r['target'] > 0 || $r['value'] > 0 || $admin)));
foreach ($rowsOut as $r) {
    $att = $r['att'];
    echo "<tr" . ($r['user'] === 0 ? " class='bg-azure-lt'" : '') . "><td><b>" . Menu::e($r['name']) . "</b></td>"
        . "<td class='text-end'>" . ($admin ? "<input class='form-control form-control-sm text-end' name='meta[{$r['user']}][value]' value='" . ($r['target'] ? number_format($r['target'], 2, ',', '.') : '') . "' style='max-width:140px;margin-left:auto'>" : ($r['target'] ? Menu::e(Conversa::money($r['target'])) : '—')) . "</td>"
        . "<td class='text-end'>" . ($admin ? "<input class='form-control form-control-sm text-end' type='number' min='0' name='meta[{$r['user']}][count]' value='" . ($r['target_count'] ?: '') . "' style='max-width:90px;margin-left:auto'>" : ($r['target_count'] ?: '—')) . "</td>"
        . "<td class='text-end'>" . Menu::e(Conversa::money($r['value'])) . "<div class='small text-secondary'>" . (int) $r['count'] . " venda(s)</div></td>"
        . "<td>" . ($att !== null ? "<div class='crm-meter'><span style='--c:" . ($att >= 100 ? '#22c55e' : ($att >= 70 ? '#f59e0b' : '#ef4444')) . ";width:" . min(100, $att) . "%'></span></div><div class='small'>$att%</div>" : "<span class='text-secondary small'>sem meta</span>") . "</td>"
        . "<td class='text-end'>" . ($r['user'] === 0 ? '' : ($admin ? "<input class='form-control form-control-sm text-end' name='meta[{$r['user']}][pct]' value='" . Menu::e(rtrim(rtrim(number_format((float) $r['pct'], 2, ',', ''), '0'), ',')) . "' style='max-width:80px;margin-left:auto'>" : Menu::e(number_format((float) $r['pct'], 2, ',', '.') . '%'))) . "</td>"
        . "<td class='text-end'>" . ($r['user'] === 0 ? '' : '<b>' . Menu::e(Conversa::money($r['commission'])) . '</b>') . "</td></tr>";
}
echo "</tbody></table></div>" . ($admin ? "<div class='card-footer text-end'><button class='btn btn-primary'><i class='ti ti-device-floppy me-1'></i>Salvar metas de " . Menu::e($label) . "</button></div>" : '') . "</div></form>"
    . "<div class='small text-secondary mt-2'>A comissão é calculada sobre as vendas <b>ganhas no mês</b> (data do fechamento). O percentual padrão fica em Automações e modelos → Roleta; cada vendedor pode ter o seu.</div></div>";
Html::footer();
