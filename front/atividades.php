<?php

use GlpiPlugin\Crm\Atividade;
use GlpiPlugin\Crm\Conversa;
use GlpiPlugin\Crm\Menu;

Session::checkLoginUser();
if (!Conversa::canView()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
global $DB;
$me = (int) Session::getLoginUserID();
$view = in_array($_GET['v'] ?? '', ['atrasadas', 'hoje', 'semana', 'todas', 'feitas', 'sem'], true) ? $_GET['v'] : 'hoje';
$user = isset($_GET['user']) ? (int) $_GET['user'] : $me;
$type = isset(Atividade::TYPES[$_GET['tipo'] ?? '']) ? $_GET['tipo'] : '';
$today = date('Y-m-d');
$endToday = "$today 23:59:59";
$endWeek = date('Y-m-d 23:59:59', strtotime('+7 days'));

$open = Atividade::listing(['status' => Atividade::OPEN, 'user' => $user ?: null]);
$late = array_filter($open, fn ($a) => $a['due_at'] < date('Y-m-d H:i:s'));
$todayList = array_filter($open, fn ($a) => $a['due_at'] >= date('Y-m-d H:i:s') && $a['due_at'] <= $endToday);
$week = array_filter($open, fn ($a) => $a['due_at'] > $endToday && $a['due_at'] <= $endWeek);
$done = Atividade::listing(['status' => Atividade::DONE, 'user' => $user ?: null, 'limit' => 100]);
$without = Atividade::withoutNext();
$sets = ['atrasadas' => $late, 'hoje' => $todayList, 'semana' => $week, 'todas' => $open, 'feitas' => array_reverse($done)];
$rows = $view === 'sem' ? [] : array_values(array_filter($sets[$view], fn ($a) => !$type || $a['type'] === $type));

Menu::header('Atividades', 'atividades');
$opps = iterator_to_array($DB->request(['SELECT' => ['id', 'name', 'company'], 'FROM' => Conversa::getTable(), 'WHERE' => ['status' => Conversa::OPEN] + Conversa::scope(Conversa::getTable()), 'ORDER' => ['company', 'name'], 'LIMIT' => 500]), false);
$userOpts = "<option value='0'" . ($user === 0 ? ' selected' : '') . ">Todos</option>";
foreach (Conversa::attendantOptions() as $uid => $uname) {
    $userOpts .= "<option value='$uid'" . ($user === $uid ? ' selected' : '') . '>' . Menu::e($uname) . '</option>';
}
$typeOpts = "<option value=''>Todos os tipos</option>";
foreach (Atividade::TYPES as $k => [$label]) {
    $typeOpts .= "<option value='$k'" . ($type === $k ? ' selected' : '') . '>' . Menu::e($label) . '</option>';
}
echo "<div class='crm'>" . Menu::title('Atividades', 'atividades',
    "<button type='button' class='btn btn-primary' data-act-new><i class='ti ti-plus me-1'></i>Nova atividade</button>" . Menu::button('Agenda', Menu::page('/front/agenda.php'), 'ti-calendar-event', 'btn-outline-secondary')) . "</div>";

$kpi = fn (string $key, string $label, int $n, string $sub, string $color) => "<div class='col-6 col-lg-3'><a class='crm-kpi oak-kpi-click d-block text-decoration-none' style='--c:$color' href='?v=$key&user=$user'>"
    . "<div class='crm-kpi-label'>" . Menu::e($label) . "</div><div class='crm-kpi-value'>$n</div><div class='crm-kpi-sub'>" . Menu::e($sub) . "</div></a></div>";
echo "<div class='crm'><div class='row g-3 mb-3'>"
    . $kpi('atrasadas', 'Atrasadas', count($late), 'passaram do prazo', '#ef4444') . $kpi('hoje', 'Para hoje', count($todayList), 'ainda hoje', '#f59e0b')
    . $kpi('semana', 'Próximos 7 dias', count($week), 'planejadas', '#3b82f6') . $kpi('sem', 'Sem próxima ação', count($without), 'oportunidades abertas', '#a855f7') . "</div>";

echo "<div class='card mb-3'><div class='card-body'><form method='get' class='d-flex flex-wrap gap-2 align-items-end'><input type='hidden' name='v' value='" . Menu::e($view) . "'>"
    . "<div><label class='form-label mb-1'>Responsável</label><select class='form-select' name='user' onchange='this.form.submit()'>$userOpts</select></div>"
    . "<div><label class='form-label mb-1'>Tipo</label><select class='form-select' name='tipo' onchange='this.form.submit()'>$typeOpts</select></div>"
    . "<div class='btn-group ms-auto'>";
foreach (['atrasadas' => 'Atrasadas', 'hoje' => 'Hoje', 'semana' => 'Semana', 'todas' => 'Todas abertas', 'feitas' => 'Concluídas', 'sem' => 'Sem próxima ação'] as $k => $l) {
    echo "<a class='btn " . ($view === $k ? 'btn-primary' : 'btn-outline-secondary') . "' href='?v=$k&user=$user&tipo=" . Menu::e($type) . "'>" . Menu::e($l) . "</a>";
}
echo "</div></form></div></div>";

if ($view === 'sem') {
    echo "<div class='card'><div class='card-header'><h3 class='card-title'>" . count($without) . " oportunidade(s) sem próxima ação</h3></div><div class='list-group list-group-flush'>";
    foreach ($without as $o) {
        echo "<div class='list-group-item d-flex align-items-center gap-3'>" . Conversa::avatar(Conversa::title($o)) . "<div class='flex-grow-1'><a class='fw-bold' href='" . Menu::e(Menu::page('/front/oportunidade.php?id=' . (int) $o['id'])) . "'>" . Menu::e(Conversa::title($o)) . "</a>"
            . "<div class='small text-secondary'>" . Menu::e(Conversa::code((int) $o['id']) . ' · ' . ($o['subject'] ?: '—')) . ' · ' . Conversa::etapaBadge((int) $o['plugin_crm_etapas_id']) . "</div></div>"
            . "<button class='btn btn-sm btn-outline-primary' data-act-new data-conv='" . (int) $o['id'] . "'><i class='ti ti-plus me-1'></i>Criar atividade</button></div>";
    }
    if (!$without) {
        echo "<div class='list-group-item text-center text-secondary py-4'><i class='ti ti-circle-check fs-1 text-success'></i><div>Todas as oportunidades abertas têm uma próxima ação.</div></div>";
    }
    echo "</div></div>";
} else {
    echo "<div class='card'><div class='card-header'><h3 class='card-title'>" . count($rows) . " atividade(s)</h3></div><div class='list-group list-group-flush' id='crm-acts'>";
    foreach ($rows as $a) {
        [$tl, $ti, $tc] = Atividade::TYPES[$a['type']] ?? Atividade::TYPES['tarefa'];
        $isLate = Atividade::isLate($a);
        $client = $a['c_company'] ?: $a['c_name'];
        $wa = preg_replace('/\D+/', '', (string) $a['c_wa']);
        echo "<div class='list-group-item d-flex align-items-center gap-3 crm-act" . ((int) $a['status'] === 2 ? ' opacity-50' : '') . "' data-act='" . (int) $a['id'] . "'>"
            . "<span class='crm-kpi-icon' style='--c:$tc'><i class='ti $ti'></i></span>"
            . "<div class='flex-grow-1' style='min-width:0'><div class='fw-bold text-truncate'>" . Menu::e($a['title']) . "</div>"
            . "<div class='small text-secondary text-truncate'><a href='" . Menu::e(Menu::page('/front/oportunidade.php?id=' . (int) $a['plugin_crm_conversas_id'])) . "'>" . Menu::e($client) . "</a> · " . Menu::e($tl) . " · " . Menu::e(Conversa::attendantName((int) $a['users_id'])) . "</div></div>"
            . "<div class='text-end small " . ($isLate ? 'text-danger fw-bold' : 'text-secondary') . "' style='min-width:110px'><i class='ti ti-clock'></i> " . Menu::e(date('d/m H:i', strtotime((string) $a['due_at']))) . ($isLate ? '<br>atrasada' : '') . "</div>"
            . "<div class='btn-group'>"
            . ($wa ? "<a class='btn btn-sm btn-outline-success' target='_blank' rel='noopener' href='https://wa.me/$wa' title='WhatsApp'><i class='ti ti-brand-whatsapp'></i></a>" : '')
            . "<a class='btn btn-sm btn-outline-primary' target='_blank' rel='noopener' href='" . Menu::e(Atividade::outlookUrl($a)) . "' title='Adicionar ao Outlook (Microsoft 365)'><i class='ti ti-brand-office'></i></a>"
            . "<a class='btn btn-sm btn-outline-secondary' href='" . Menu::e(Menu::page('/front/atividade.ics.php?id=' . (int) $a['id'])) . "' title='Baixar .ics (Outlook, Apple, Google)'><i class='ti ti-calendar-down'></i></a>"
            . ((int) $a['status'] === 1
                ? "<button class='btn btn-sm btn-success' data-do='act_done' title='Concluir'><i class='ti ti-check'></i></button><button class='btn btn-sm btn-outline-secondary' data-do='act_snooze' title='Adiar 1 dia'><i class='ti ti-clock-plus'></i></button>"
                : "<button class='btn btn-sm btn-outline-secondary' data-do='act_reopen' title='Reabrir'><i class='ti ti-refresh'></i></button>")
            . "<button class='btn btn-sm btn-outline-danger' data-do='act_delete' title='Excluir'><i class='ti ti-trash'></i></button></div></div>";
    }
    if (!$rows) {
        echo "<div class='list-group-item text-center text-secondary py-4'><i class='ti ti-checklist fs-1'></i><div>Nada por aqui.</div></div>";
    }
    echo "</div></div>";
}

// janela de nova atividade
$oppOpts = '';
foreach ($opps as $o) {
    $oppOpts .= "<option value='" . (int) $o['id'] . "'>" . Menu::e(($o['company'] ?: $o['name']) . ' · ' . Conversa::code((int) $o['id'])) . '</option>';
}
$tOpts = '';
foreach (Atividade::TYPES as $k => [$l]) {
    $tOpts .= "<option value='$k'>" . Menu::e($l) . '</option>';
}
$uOpts = '';
foreach (Conversa::attendantOptions() as $uid => $uname) {
    $uOpts .= "<option value='$uid'" . ($uid === $me ? ' selected' : '') . '>' . Menu::e($uname) . '</option>';
}
echo "<template id='crm-act-form'><div class='row g-2'><div class='col-12'><label class='form-label'>Oportunidade</label><select class='form-select' data-f='id'>$oppOpts</select></div>"
    . "<div class='col-md-4'><label class='form-label'>Tipo</label><select class='form-select' data-f='type'>$tOpts</select></div>"
    . "<div class='col-md-8'><label class='form-label'>O que fazer *</label><input class='form-control' data-f='title' placeholder='Ex.: Ligar para validar a proposta'></div>"
    . "<div class='col-md-6'><label class='form-label'>Quando *</label><input class='form-control' type='datetime-local' data-f='due_at' value='" . date('Y-m-d\TH:i', time() + 3600) . "'></div>"
    . "<div class='col-md-6'><label class='form-label'>Responsável</label><select class='form-select' data-f='users_id'>$uOpts</select></div>"
    . "<div class='col-12'><label class='form-label'>Observações</label><textarea class='form-control' rows='2' data-f='notes'></textarea></div></div></template>";
echo "</div>";
echo "<script type='application/json' id='crm-boot'>" . json_encode(['ajax' => Menu::url('/front/ajax.php')], JSON_HEX_TAG | JSON_HEX_AMP) . "</script>" . Menu::script('atividades.js');
Html::footer();
