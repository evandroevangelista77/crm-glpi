<?php

use GlpiPlugin\Crm\Atividade;
use GlpiPlugin\Crm\Conversa;
use GlpiPlugin\Crm\Menu;

Session::checkLoginUser();
if (!Conversa::canView()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
global $DB, $CFG_GLPI;
$me = (int) Session::getLoginUserID();
$month = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['m'] ?? '')) ? $_GET['m'] : date('Y-m');
$user = isset($_GET['user']) ? (int) $_GET['user'] : $me;
$first = strtotime($month . '-01');
$days = (int) date('t', $first);
$startDow = (int) date('N', $first); // 1 = segunda
$from = date('Y-m-d 00:00:00', $first);
$to = date('Y-m-t 23:59:59', $first);

// eventos do mês por dia
$ev = [];
foreach (Atividade::listing(['from' => $from, 'to' => $to, 'user' => $user ?: null, 'limit' => 1000]) as $a) {
    $d = (int) substr((string) $a['due_at'], 8, 2);
    $ev[$d][] = ['t' => substr((string) $a['due_at'], 11, 5), 'label' => $a['title'], 'sub' => $a['c_company'] ?: $a['c_name'], 'color' => Atividade::TYPES[$a['type']][2] ?? '#64748b', 'icon' => Atividade::TYPES[$a['type']][1] ?? 'ti-calendar',
        'url' => Menu::page('/front/oportunidade.php?id=' . (int) $a['plugin_crm_conversas_id']), 'done' => (int) $a['status'] === 2, 'late' => Atividade::isLate($a)];
}
$c = Conversa::getTable();
foreach ($DB->request(['FROM' => $c, 'WHERE' => ['status' => Conversa::OPEN] + Conversa::scope($c) + ($user ? ['users_id_attendant' => $user] : []), 'LIMIT' => 500]) as $r) {
    foreach (['session_date' => ['Sessão', '#a855f7', 'ti-gavel'], 'expected_close' => ['Fechamento previsto', '#22c55e', 'ti-flag'], 'deadline' => ['Prazo de resposta', '#f97316', 'ti-calendar-due']] as $f => [$label, $color, $icon]) {
        if (!empty($r[$f]) && substr((string) $r[$f], 0, 7) === $month) {
            $ev[(int) substr((string) $r[$f], 8, 2)][] = ['t' => '', 'label' => $label, 'sub' => Conversa::title($r), 'color' => $color, 'icon' => $icon, 'url' => Menu::page('/front/oportunidade.php?id=' . (int) $r['id']), 'done' => false, 'late' => false];
        }
    }
}

$months = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
$prev = date('Y-m', strtotime('-1 month', $first));
$next = date('Y-m', strtotime('+1 month', $first));
$token = Atividade::icsToken($me);
$icsUrl = rtrim((string) $CFG_GLPI['url_base'], '/') . Menu::page('/front/agenda.ics.php') . '?t=' . $token;

Menu::header('Agenda', 'agenda');
echo "<div class='crm'>" . Menu::title('Agenda', 'agenda', Menu::button('Atividades', Menu::page('/front/atividades.php'), 'ti-checklist', 'btn-outline-secondary')) . "</div>";
echo "<div class='crm'><div class='row g-3'><div class='col-xl-9'><div class='card'><div class='card-header d-flex align-items-center gap-2'>"
    . "<a class='btn btn-sm btn-outline-secondary' href='?m=$prev&user=$user'><i class='ti ti-chevron-left'></i></a><h3 class='card-title mb-0'>" . ucfirst($months[(int) date('n', $first)]) . ' de ' . date('Y', $first) . "</h3>"
    . "<a class='btn btn-sm btn-outline-secondary' href='?m=$next&user=$user'><i class='ti ti-chevron-right'></i></a><a class='btn btn-sm btn-outline-primary ms-2' href='?m=" . date('Y-m') . "&user=$user'>Hoje</a>"
    . "<form method='get' class='ms-auto'><input type='hidden' name='m' value='$month'><select class='form-select form-select-sm' name='user' onchange='this.form.submit()'><option value='0'" . ($user === 0 ? ' selected' : '') . ">Todos</option>";
foreach (Conversa::attendantOptions() as $uid => $uname) {
    echo "<option value='$uid'" . ($user === $uid ? ' selected' : '') . '>' . Menu::e($uname) . '</option>';
}
echo "</select></form></div><div class='crm-cal'>";
foreach (['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'] as $d) {
    echo "<div class='crm-cal-h'>$d</div>";
}
for ($i = 1; $i < $startDow; $i++) {
    echo "<div class='crm-cal-d off'></div>";
}
for ($d = 1; $d <= $days; $d++) {
    $isToday = $month === date('Y-m') && $d === (int) date('j');
    echo "<div class='crm-cal-d" . ($isToday ? ' today' : '') . "'><div class='crm-cal-n'>$d</div>";
    $list = $ev[$d] ?? [];
    usort($list, fn ($a, $b) => strcmp($a['t'], $b['t']));
    foreach (array_slice($list, 0, 4) as $e) {
        echo "<a class='crm-cal-e" . ($e['done'] ? ' done' : '') . ($e['late'] ? ' late' : '') . "' style='--c:{$e['color']}' href='" . Menu::e($e['url']) . "' title='" . Menu::e(($e['t'] ? $e['t'] . ' · ' : '') . $e['label'] . ' · ' . $e['sub']) . "'><i class='ti {$e['icon']}'></i> "
            . ($e['t'] ? Menu::e($e['t']) . ' ' : '') . Menu::e($e['label']) . "</a>";
    }
    if (count($list) > 4) {
        echo "<div class='small text-secondary'>+" . (count($list) - 4) . " mais</div>";
    }
    echo "</div>";
}
echo "</div></div></div>";
echo "<div class='col-xl-3'><div class='card'><div class='card-header'><h3 class='card-title'><i class='ti ti-brand-google me-2'></i>Google Agenda e Outlook</h3></div><div class='card-body'>"
    . "<p class='small text-secondary'>Assine este endereço no seu calendário e as suas atividades, sessões, prazos e fechamentos aparecem lá, sempre atualizados.</p>"
    . "<input class='form-control form-control-sm mb-2' readonly value='" . Menu::e($icsUrl) . "' onclick='this.select()'>"
    . "<ol class='small ps-3 mb-2'><li><b>Google Agenda:</b> Outras agendas → <i>+</i> → <i>A partir do URL</i> e cole o endereço.</li><li><b>Outlook / Microsoft 365:</b> Calendário → Adicionar calendário → <i>Assinar da Web</i>, cole o endereço e dê um nome. O Outlook atualiza sozinho (a cada algumas horas).</li><li><b>iPhone/Mac:</b> Arquivo → Nova assinatura de calendário.</li></ol>"
    . "<div class='small text-secondary'>O endereço é pessoal. Não compartilhe.</div></div></div>"
    . "<div class='card mt-3'><div class='card-body small'><div class='fw-bold mb-2'>Legenda</div>";
foreach (Atividade::TYPES as $k => [$l, $i, $col]) {
    echo "<div><i class='ti $i' style='color:$col'></i> " . Menu::e($l) . "</div>";
}
echo "<div><i class='ti ti-gavel' style='color:#a855f7'></i> Sessão (pregão)</div><div><i class='ti ti-flag' style='color:#22c55e'></i> Fechamento previsto</div><div><i class='ti ti-calendar-due' style='color:#f97316'></i> Prazo de resposta</div></div></div></div></div></div>";
Html::footer();
