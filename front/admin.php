<?php

/** Administração do CRM: automações, modelos, roleta, motivos de perda, campos, etiquetas, funis e IA (desligada). */

use GlpiPlugin\Crm\Automacao;
use GlpiPlugin\Crm\Campo;
use GlpiPlugin\Crm\Conversa;
use GlpiPlugin\Crm\Etapa;
use GlpiPlugin\Crm\Etiqueta;
use GlpiPlugin\Crm\Funil;
use GlpiPlugin\Crm\Ia;
use GlpiPlugin\Crm\Menu;
use GlpiPlugin\Crm\Modelo;
use GlpiPlugin\Crm\Motivo;
use GlpiPlugin\Crm\Roleta;
use GlpiPlugin\Crm\Settings;

Session::checkLoginUser();
if (!Conversa::canView() || !Conversa::canConfigure()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
global $DB;
$tabs = ['automacoes' => ['Automações', 'ti-robot'], 'modelos' => ['Modelos de mensagem', 'ti-message-2-code'], 'roleta' => ['Roleta', 'ti-arrows-shuffle'], 'motivos' => ['Motivos de perda', 'ti-circle-x'],
    'campos' => ['Campos e etiquetas', 'ti-forms'], 'funis' => ['Funis', 'ti-layout-kanban'], 'office365' => ['Microsoft 365', 'ti-brand-office'], 'ia' => ['Inteligência artificial', 'ti-sparkles']];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'automacoes';
$self = Menu::e(Menu::page('/front/admin.php?tab=' . $tab));
$go = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Session::checkCSRF($_POST);
    try {
        $do = (string) ($_POST['do'] ?? '');
        switch ($do) {
            case 'auto_save':
                $in = $_POST;
                $in['actions'] = array_values((array) ($_POST['actions'] ?? []));
                $id = Automacao::save($in);
                Session::addMessageAfterRedirect('Automação salva.', false, INFO);
                $go = Menu::page('/front/admin.php?tab=automacoes');
                break;
            case 'auto_toggle':
                $DB->update(Automacao::table(), ['is_active' => empty($_POST['on']) ? 0 : 1], ['id' => (int) $_POST['id']]);
                $go = Menu::page('/front/admin.php?tab=automacoes');
                break;
            case 'auto_delete':
                $DB->delete(Automacao::table(), ['id' => (int) $_POST['id']]);
                $go = Menu::page('/front/admin.php?tab=automacoes');
                break;
            case 'auto_master':
                Settings::set(['automations_on' => empty($_POST['automations_on']) ? '0' : '1']);
                $go = Menu::page('/front/admin.php?tab=automacoes');
                break;
            case 'modelo_save':
                Modelo::save($_POST);
                Session::addMessageAfterRedirect('Modelo salvo.', false, INFO);
                $go = Menu::page('/front/admin.php?tab=modelos');
                break;
            case 'roleta_save':
                Settings::set(['roleta_on' => empty($_POST['roleta_on']) ? '0' : '1', 'roleta_mode' => ($_POST['roleta_mode'] ?? '') === 'load' ? 'load' : 'round',
                    'roleta_users' => implode(',', array_map('intval', (array) ($_POST['roleta_users'] ?? []))), 'comissao_pct' => (string) (float) str_replace(',', '.', (string) ($_POST['comissao_pct'] ?? '0'))]);
                Session::addMessageAfterRedirect('Roleta salva.', false, INFO);
                $go = Menu::page('/front/admin.php?tab=roleta');
                break;
            case 'motivo_save':
                Motivo::save($_POST);
                $go = Menu::page('/front/admin.php?tab=motivos');
                break;
            case 'campo_save':
                Campo::save($_POST);
                $go = Menu::page('/front/admin.php?tab=campos');
                break;
            case 'etiqueta_save':
                Etiqueta::save((string) ($_POST['name'] ?? ''), (string) ($_POST['color'] ?? '#3b82f6'), (int) ($_POST['id'] ?? 0));
                $go = Menu::page('/front/admin.php?tab=campos');
                break;
            case 'etiqueta_del':
                Etiqueta::remove((int) $_POST['id']);
                $go = Menu::page('/front/admin.php?tab=campos');
                break;
            case 'funil_save':
                Funil::save((string) ($_POST['name'] ?? ''), (int) ($_POST['id'] ?? 0), !empty($_POST['is_active']));
                $go = Menu::page('/front/admin.php?tab=funis');
                break;
            case 'mail_test':
                $to = trim((string) ($_POST['to'] ?? ''));
                [$sent, $err] = \GlpiPlugin\Crm\Mail::send($to, 'Teste do CRM (Microsoft 365)', "Este é um e-mail de teste enviado pelo CRM.\nSe você o recebeu, o envio de e-mails do CRM está funcionando.");
                Session::addMessageAfterRedirect($sent ? 'E-mail de teste enviado para ' . htmlspecialchars($to) . '.' : 'Não foi possível enviar: ' . htmlspecialchars($err), false, $sent ? INFO : ERROR);
                $go = Menu::page('/front/admin.php?tab=office365');
                break;
            case 'ia_save':
                Settings::set(['ia_on' => empty($_POST['ia_on']) ? '0' : '1', 'ia_provider' => isset(Ia::PROVIDERS[$_POST['ia_provider'] ?? '']) ? $_POST['ia_provider'] : '', 'ia_model' => mb_substr((string) ($_POST['ia_model'] ?? ''), 0, 80)]
                    + array_combine(array_map(fn ($k) => 'ia_f_' . $k, array_keys(Ia::FEATURES)), array_map(fn ($k) => empty($_POST['ia_f'][$k]) ? '0' : '1', array_keys(Ia::FEATURES))));
                Ia::saveKey(trim((string) ($_POST['ia_key'] ?? '')));
                Session::addMessageAfterRedirect('Configuração da IA salva.', false, INFO);
                $go = Menu::page('/front/admin.php?tab=ia');
                break;
        }
    } catch (RuntimeException $e) {
        Session::addMessageAfterRedirect(htmlspecialchars($e->getMessage()), false, ERROR);
        $go = Menu::page('/front/admin.php?tab=' . $tab);
    }
    if ($go) {
        Html::redirect($go);
    }
}

$csrf = Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken()]);
$e = [Menu::class, 'e'];
$chk = fn (bool $v) => $v ? ' checked' : '';
Menu::header('Administração do CRM', 'admin');
echo "<div class='crm'>" . Menu::title('Automações e modelos', 'admin') . "<ul class='nav nav-tabs mb-3'>";
foreach ($tabs as $k => [$l, $i]) {
    echo "<li class='nav-item'><a class='nav-link" . ($tab === $k ? ' active' : '') . "' href='" . $e(Menu::page('/front/admin.php?tab=' . $k)) . "'><i class='ti $i me-1'></i>" . $e($l) . '</a></li>';
}
echo "</ul>";

$stageOpts = function (string $sel = '') {
    $o = "<option value=''>—</option>";
    foreach (Etapa::all() as $id => $et) {
        $o .= "<option value='$id'" . ($sel === (string) $id ? ' selected' : '') . '>' . Menu::e(Funil::name((int) $et['funil']) . ' · ' . $et['name']) . '</option>';
    }
    return $o;
};
$userOpts = function (string $sel = '', string $first = '—') {
    $o = "<option value=''>" . Menu::e($first) . '</option>';
    foreach (Conversa::attendantOptions() as $id => $n) {
        $o .= "<option value='$id'" . ($sel === (string) $id ? ' selected' : '') . '>' . Menu::e($n) . '</option>';
    }
    return $o;
};

// ================================================================= automações
if ($tab === 'automacoes') {
    $editing = isset($_GET['edit']) ? Automacao::find((int) $_GET['edit']) : (isset($_GET['new']) ? ['id' => 0, 'name' => '', 'is_active' => 1, 'trigger_key' => 'nova_entrada', 'params' => '{}', 'conditions' => '{}', 'actions' => '[]', 'once' => 1] : null);
    if ($editing) {
        $p = json_decode((string) $editing['params'], true) ?: [];
        $cond = json_decode((string) $editing['conditions'], true) ?: [];
        $acts = json_decode((string) $editing['actions'], true) ?: [];
        $trigOpts = '';
        foreach (Automacao::TRIGGERS as $k => [$l, $kind]) {
            $trigOpts .= "<option value='$k'" . ($editing['trigger_key'] === $k ? ' selected' : '') . '>' . $e($l . ($kind === 'tempo' ? ' (por tempo)' : '')) . '</option>';
        }
        $srcOpts = "<option value=''>Qualquer canal</option>";
        foreach (Conversa::SOURCES as $k => $l) {
            $srcOpts .= "<option value='$k'" . (($cond['source'] ?? '') === $k ? ' selected' : '') . '>' . $e($l) . '</option>';
        }
        $modelos = '<option value="">—</option>';
        foreach (Modelo::all() as $m) {
            $modelos .= "<option value='" . (int) $m['id'] . "'>" . $e(Modelo::CHANNELS[$m['channel']] . ' · ' . $m['name']) . '</option>';
        }
        $tags = '<option value="">—</option>';
        foreach (Etiqueta::all() as $t) {
            $tags .= "<option value='" . (int) $t['id'] . "'>" . $e($t['name']) . '</option>';
        }
        $actTypes = '';
        foreach (Automacao::ACTIONS as $k => $l) {
            $actTypes .= "<option value='$k'>" . $e($l) . '</option>';
        }
        echo "<form method='post' action='$self' class='card mb-3'>$csrf<input type='hidden' name='do' value='auto_save'><input type='hidden' name='id' value='" . (int) $editing['id'] . "'>"
            . "<div class='card-header'><h3 class='card-title'>" . ($editing['id'] ? 'Editar automação' : 'Nova automação') . "</h3></div><div class='card-body'><div class='row g-3'>"
            . "<div class='col-md-8'><label class='form-label required'>Nome</label><input class='form-control' name='name' value='" . $e($editing['name']) . "' required></div>"
            . "<div class='col-md-4 d-flex align-items-end'><label class='form-check form-switch'><input class='form-check-input' type='checkbox' name='is_active' value='1'" . $chk((bool) $editing['is_active']) . "><span class='form-check-label'>Ativa</span></label></div>"
            . "<div class='col-12'><div class='crm-side-title'>Quando</div></div>"
            . "<div class='col-md-6'><label class='form-label'>Gatilho</label><select class='form-select' name='trigger_key'>$trigOpts</select></div>"
            . "<div class='col-md-2'><label class='form-label'>Dias (por tempo)</label><input class='form-control' type='number' min='1' name='params[dias]' value='" . $e($p['dias'] ?? '') . "'></div>"
            . "<div class='col-md-4'><label class='form-label'>Etapa (gatilho de etapa)</label><select class='form-select' name='params[etapa_id]'>" . $stageOpts((string) ($p['etapa_id'] ?? '')) . "</select></div>"
            . "<div class='col-md-6'><label class='form-label'>Palavra-chave (mensagem recebida)</label><input class='form-control' name='params[palavra]' value='" . $e($p['palavra'] ?? '') . "' placeholder='Ex.: proposta'></div>"
            . "<div class='col-12'><div class='crm-side-title'>Somente se (opcional)</div></div>"
            . "<div class='col-md-3'><label class='form-label'>Tipo de cliente</label><select class='form-select' name='conditions[client_type]'><option value=''>Qualquer</option><option value='privado'" . (($cond['client_type'] ?? '') === 'privado' ? ' selected' : '') . ">Privado</option><option value='publico'" . (($cond['client_type'] ?? '') === 'publico' ? ' selected' : '') . ">Público</option></select></div>"
            . "<div class='col-md-3'><label class='form-label'>Canal</label><select class='form-select' name='conditions[source]'>$srcOpts</select></div>"
            . "<div class='col-md-3'><label class='form-label'>Está na etapa</label><select class='form-select' name='conditions[etapa_id]'>" . $stageOpts((string) ($cond['etapa_id'] ?? '')) . "</select></div>"
            . "<div class='col-md-3'><label class='form-label'>Valor mínimo (R$)</label><input class='form-control' type='number' min='0' name='conditions[value_min]' value='" . $e($cond['value_min'] ?? '') . "'></div>"
            . "<div class='col-12'><div class='crm-side-title'>Faça (até 4 ações, na ordem)</div></div>";
        for ($i = 0; $i < 4; $i++) {
            $a = $acts[$i] ?? [];
            $sel = fn (string $html, string $v) => str_replace("value='$v'", "value='$v' selected", $html);
            echo "<div class='col-12'><div class='border rounded p-2'><div class='row g-2 align-items-end'>"
                . "<div class='col-md-3'><label class='form-label small'>Ação " . ($i + 1) . "</label><select class='form-select form-select-sm' name='actions[$i][type]'><option value=''>— nenhuma —</option>" . (isset($a['type']) ? $sel($actTypes, $a['type']) : $actTypes) . "</select></div>"
                . "<div class='col-md-2'><label class='form-label small'>Atribuir: modo</label><select class='form-select form-select-sm' name='actions[$i][modo]'><option value='roleta'" . (($a['modo'] ?? '') !== 'usuario' ? ' selected' : '') . ">Roleta</option><option value='usuario'" . (($a['modo'] ?? '') === 'usuario' ? ' selected' : '') . ">Usuário</option></select></div>"
                . "<div class='col-md-3'><label class='form-label small'>Usuário</label><select class='form-select form-select-sm' name='actions[$i][user]'>" . $userOpts((string) ($a['user'] ?? ''), 'Atendente da oportunidade') . "</select></div>"
                . "<div class='col-md-2'><label class='form-label small'>Atividade: tipo</label><select class='form-select form-select-sm' name='actions[$i][kind]'>" . implode('', array_map(fn ($k, $v) => "<option value='$k'" . (($a['kind'] ?? 'tarefa') === $k ? ' selected' : '') . '>' . $e($v[0]) . '</option>', array_keys(\GlpiPlugin\Crm\Atividade::TYPES), \GlpiPlugin\Crm\Atividade::TYPES)) . "</select></div>"
                . "<div class='col-md-2'><label class='form-label small'>Prazo (horas)</label><input class='form-control form-control-sm' type='number' name='actions[$i][prazo_horas]' value='" . $e($a['prazo_horas'] ?? '') . "'></div>"
                . "<div class='col-md-6'><label class='form-label small'>Título da atividade / texto do aviso</label><input class='form-control form-control-sm' name='actions[$i][title]' value='" . $e($a['title'] ?? ($a['texto'] ?? '')) . "' placeholder='Ex.: Ligar para {nome}'></div>"
                . "<div class='col-md-3'><label class='form-label small'>Mover para a etapa</label><select class='form-select form-select-sm' name='actions[$i][etapa_id]'>" . $stageOpts((string) ($a['etapa_id'] ?? '')) . "</select></div>"
                . "<div class='col-md-3'><label class='form-label small'>Modelo de mensagem</label><select class='form-select form-select-sm' name='actions[$i][modelo_id]'>" . (isset($a['modelo_id']) ? $sel($modelos, (string) $a['modelo_id']) : $modelos) . "</select></div>"
                . "<div class='col-md-3'><label class='form-label small'>Etiqueta</label><select class='form-select form-select-sm' name='actions[$i][etiqueta_id]'>" . (isset($a['etiqueta_id']) ? $sel($tags, (string) $a['etiqueta_id']) : $tags) . "</select></div>"
                . "</div></div></div>";
        }
        echo "<div class='col-12'><label class='form-check form-switch'><input class='form-check-input' type='checkbox' name='repeat' value='1'" . $chk(!(int) $editing['once']) . "><span class='form-check-label'>Pode rodar mais de uma vez na mesma oportunidade</span></label>"
            . "<div class='form-hint'>Para ações de atividade, o campo \"Título\" também serve de texto do aviso. Variáveis: " . $e(implode(' ', array_keys(Modelo::VARS))) . "</div></div>"
            . "</div></div><div class='card-footer text-end'><a class='btn btn-outline-secondary' href='$self'>Cancelar</a> <button class='btn btn-primary'>Salvar automação</button></div></form>";
    } else {
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'>Automações</h3><div class='ms-auto d-flex gap-2 align-items-center'><form method='post' action='$self' class='m-0'>$csrf<input type='hidden' name='do' value='auto_master'>"
            . "<label class='form-check form-switch m-0'><input class='form-check-input' type='checkbox' name='automations_on' value='1' onchange='this.form.submit()'" . $chk(Settings::get('automations_on', '1') === '1') . "><span class='form-check-label'>Motor ligado</span></label></form>"
            . "<a class='btn btn-primary btn-sm' href='$self&new=1'><i class='ti ti-plus me-1'></i>Nova automação</a></div></div><div class='table-responsive'><table class='table table-vcenter card-table'><thead><tr><th>Automação</th><th>Quando</th><th>Faz</th><th class='text-end'>Rodou</th><th class='text-center'>Ativa</th><th></th></tr></thead><tbody>";
        foreach (Automacao::all() as $a) {
            $acts = array_map(fn ($x) => Automacao::ACTIONS[$x['type']] ?? $x['type'], json_decode((string) $a['actions'], true) ?: []);
            $p = json_decode((string) $a['params'], true) ?: [];
            echo "<tr><td><b>" . $e($a['name']) . "</b></td><td class='small'>" . $e(Automacao::TRIGGERS[$a['trigger_key']][0] ?? $a['trigger_key']) . (!empty($p['dias']) ? ' · ' . (int) $p['dias'] . ' dia(s)' : '') . "</td><td class='small text-secondary'>" . $e(implode(' → ', $acts)) . "</td>"
                . "<td class='text-end'>" . (int) $a['runs'] . ($a['last_run'] ? "<div class='small text-secondary'>" . $e(substr((string) $a['last_run'], 0, 16)) . '</div>' : '') . "</td>"
                . "<td class='text-center'><form method='post' action='$self' class='m-0'>$csrf<input type='hidden' name='do' value='auto_toggle'><input type='hidden' name='id' value='" . (int) $a['id'] . "'><label class='form-check form-switch d-inline-block m-0'><input class='form-check-input' type='checkbox' name='on' value='1' onchange='this.form.submit()'" . $chk((bool) $a['is_active']) . "></label></form></td>"
                . "<td class='text-end text-nowrap'><a class='btn btn-sm btn-outline-secondary' href='$self&edit=" . (int) $a['id'] . "'><i class='ti ti-pencil'></i></a> <form method='post' action='$self' class='d-inline' onsubmit=\"return confirm('Excluir esta automação?')\">$csrf<input type='hidden' name='do' value='auto_delete'><input type='hidden' name='id' value='" . (int) $a['id'] . "'><button class='btn btn-sm btn-outline-danger'><i class='ti ti-trash'></i></button></form></td></tr>";
        }
        echo "</tbody></table></div><div class='card-body border-top small text-secondary'>As automações por tempo rodam a cada 5 minutos pela tarefa agendada <b>CrmRotina</b> do GLPI (Configurar → Ações automáticas). Cada automação roda uma vez por oportunidade, salvo se marcada para repetir. Já vêm automações prontas, desligadas: ligue as que quiser.</div></div>";
        echo "<div class='card'><div class='card-header'><h3 class='card-title'>Últimas execuções</h3></div><div class='table-responsive'><table class='table card-table table-sm'><thead><tr><th>Quando</th><th>Automação</th><th>Oportunidade</th><th>Resultado</th></tr></thead><tbody>";
        $names = array_column(Automacao::all(), 'name', 'id');
        foreach (Automacao::logs(0, 25) as $l) {
            echo "<tr><td class='small text-nowrap'>" . $e(substr((string) $l['date'], 0, 16)) . "</td><td>" . $e($names[$l['automacoes_id']] ?? '—') . "</td><td><a href='" . $e(Menu::page('/front/oportunidade.php?id=' . (int) $l['plugin_crm_conversas_id'])) . "'>" . $e(Conversa::code((int) $l['plugin_crm_conversas_id'])) . "</a></td><td class='small text-secondary'>" . $e($l['result']) . "</td></tr>";
        }
        echo "</tbody></table></div></div>";
    }
}

// ================================================================= modelos
if ($tab === 'modelos') {
    $edit = isset($_GET['edit']) ? Modelo::find((int) $_GET['edit']) : ['id' => 0, 'name' => '', 'channel' => 'whatsapp', 'subject' => '', 'body' => '', 'is_active' => 1];
    echo "<div class='row g-3'><div class='col-lg-7'><div class='card'><div class='card-header'><h3 class='card-title'>Modelos</h3></div><div class='list-group list-group-flush'>";
    foreach (Modelo::all(null, false) as $m) {
        echo "<a class='list-group-item list-group-item-action d-flex gap-2 align-items-center' href='$self&edit=" . (int) $m['id'] . "'><i class='ti " . ($m['channel'] === 'email' ? 'ti-mail' : 'ti-brand-whatsapp') . "'></i><div class='flex-grow-1'><b>" . $e($m['name']) . "</b><div class='small text-secondary text-truncate'>" . $e(mb_strimwidth((string) $m['body'], 0, 110, '…')) . "</div></div>" . ((int) $m['is_active'] ? '' : "<span class='badge bg-secondary-lt'>inativo</span>") . "</a>";
    }
    echo "</div></div></div><div class='col-lg-5'><form method='post' action='$self' class='card'>$csrf<input type='hidden' name='do' value='modelo_save'><input type='hidden' name='id' value='" . (int) ($edit['id'] ?? 0) . "'>"
        . "<div class='card-header'><h3 class='card-title'>" . (!empty($edit['id']) ? 'Editar modelo' : 'Novo modelo') . "</h3><a class='ms-auto small' href='$self'>Novo</a></div><div class='card-body'><div class='row g-2'>"
        . "<div class='col-12'><label class='form-label required'>Nome</label><input class='form-control' name='name' required value='" . $e($edit['name'] ?? '') . "'></div>"
        . "<div class='col-md-6'><label class='form-label'>Canal</label><select class='form-select' name='channel'><option value='whatsapp'" . (($edit['channel'] ?? '') === 'whatsapp' ? ' selected' : '') . ">WhatsApp</option><option value='email'" . (($edit['channel'] ?? '') === 'email' ? ' selected' : '') . ">E-mail</option></select></div>"
        . "<div class='col-md-6 d-flex align-items-end'><label class='form-check form-switch'><input class='form-check-input' type='checkbox' name='is_active' value='1'" . $chk((bool) ($edit['is_active'] ?? 1)) . "><span class='form-check-label'>Ativo</span></label></div>"
        . "<div class='col-12'><label class='form-label'>Assunto (e-mail)</label><input class='form-control' name='subject' value='" . $e($edit['subject'] ?? '') . "'></div>"
        . "<div class='col-12'><label class='form-label'>Texto</label><textarea class='form-control' rows='7' name='body'>" . $e($edit['body'] ?? '') . "</textarea>"
        . "<div class='form-hint'>" . implode('<br>', array_map(fn ($k, $v) => '<code>' . $e($k) . '</code> ' . $e($v), array_keys(Modelo::VARS), Modelo::VARS)) . "</div></div></div></div><div class='card-footer text-end'><button class='btn btn-primary'>Salvar modelo</button></div></form></div></div>";
}

// ================================================================= roleta
if ($tab === 'roleta') {
    $pool = Roleta::pool();
    echo "<form method='post' action='$self' class='card'>$csrf<input type='hidden' name='do' value='roleta_save'><div class='card-header'><h3 class='card-title'>Roleta de atendentes e comissão</h3></div><div class='card-body'><div class='row g-3'>"
        . "<div class='col-md-4'><label class='form-check form-switch'><input class='form-check-input' type='checkbox' name='roleta_on' value='1'" . $chk(Roleta::enabled()) . "><span class='form-check-label'>Distribuir automaticamente as entradas novas (WhatsApp, e-mail...) sem atendente</span></label></div>"
        . "<div class='col-md-4'><label class='form-label'>Critério</label><select class='form-select' name='roleta_mode'><option value='round'" . (Roleta::mode() === 'round' ? ' selected' : '') . ">Revezamento (um de cada vez)</option><option value='load'" . (Roleta::mode() === 'load' ? ' selected' : '') . ">Quem tem menos oportunidades abertas</option></select></div>"
        . "<div class='col-md-4'><label class='form-label'>Comissão padrão (% das vendas ganhas)</label><input class='form-control' name='comissao_pct' value='" . $e(Settings::get('comissao_pct', '0')) . "'><div class='form-hint'>Cada vendedor pode ter um percentual próprio em Metas e comissões.</div></div>"
        . "<div class='col-12'><label class='form-label'>Atendentes na roleta</label><div class='row'>";
    foreach (Conversa::attendantOptions() as $uid => $n) {
        echo "<div class='col-md-3'><label class='form-check'><input class='form-check-input' type='checkbox' name='roleta_users[]' value='$uid'" . $chk(in_array($uid, $pool, true)) . "><span class='form-check-label'>" . $e($n) . "</span></label></div>";
    }
    echo "</div></div></div></div><div class='card-footer text-end'><button class='btn btn-primary'>Salvar</button></div></form>";
}

// ================================================================= motivos
if ($tab === 'motivos') {
    echo "<div class='card'><div class='card-header'><h3 class='card-title'>Motivos de perda</h3></div><div class='card-body'><p class='text-secondary small'>Ao marcar uma oportunidade como perdida, o vendedor escolhe um destes motivos (e pode complementar). O dashboard e a análise do funil somam por motivo.</p>";
    foreach (array_merge(Motivo::all(false), [['id' => 0, 'name' => '', 'is_active' => 1, 'rank' => 0]]) as $m) {
        echo "<form method='post' action='$self' class='row g-2 mb-2 align-items-center'>$csrf<input type='hidden' name='do' value='motivo_save'><input type='hidden' name='id' value='" . (int) $m['id'] . "'>"
            . "<div class='col-md-1'><input class='form-control' type='number' name='rank' value='" . (int) $m['rank'] . "' title='Ordem'></div><div class='col-md-6'><input class='form-control' name='name' value='" . $e($m['name']) . "' placeholder='" . ($m['id'] ? '' : 'Novo motivo') . "'></div>"
            . "<div class='col-md-2'><label class='form-check form-switch m-0'><input class='form-check-input' type='checkbox' name='is_active' value='1'" . $chk((bool) $m['is_active']) . "><span class='form-check-label'>Ativo</span></label></div><div class='col-md-2'><button class='btn btn-outline-primary btn-sm'>" . ($m['id'] ? 'Salvar' : 'Adicionar') . "</button></div></form>";
    }
    echo "</div></div>";
}

// ================================================================= campos e etiquetas
if ($tab === 'campos') {
    echo "<div class='row g-3'><div class='col-lg-7'><div class='card'><div class='card-header'><h3 class='card-title'>Campos personalizados</h3></div><div class='card-body'><p class='text-secondary small'>Aparecem na ficha da oportunidade, em Etiquetas e campos.</p>";
    foreach (array_merge(Campo::all(false), [['id' => 0, 'name' => '', 'type' => 'texto', 'options' => '', 'is_required' => 0, 'is_active' => 1, 'rank' => 0]]) as $c) {
        echo "<form method='post' action='$self' class='border rounded p-2 mb-2'>$csrf<input type='hidden' name='do' value='campo_save'><input type='hidden' name='id' value='" . (int) $c['id'] . "'><div class='row g-2 align-items-end'>"
            . "<div class='col-md-4'><input class='form-control form-control-sm' name='name' value='" . $e($c['name']) . "' placeholder='" . ($c['id'] ? '' : 'Novo campo') . "'></div>"
            . "<div class='col-md-3'><select class='form-select form-select-sm' name='type'>" . implode('', array_map(fn ($k, $l) => "<option value='$k'" . ($c['type'] === $k ? ' selected' : '') . '>' . $e($l) . '</option>', array_keys(Campo::TYPES), Campo::TYPES)) . "</select></div>"
            . "<div class='col-md-2'><input class='form-control form-control-sm' type='number' name='rank' value='" . (int) $c['rank'] . "' title='Ordem'></div>"
            . "<div class='col-md-3'><label class='form-check form-switch m-0'><input class='form-check-input' type='checkbox' name='is_active' value='1'" . $chk((bool) $c['is_active']) . "><span class='form-check-label small'>Ativo</span></label></div>"
            . "<div class='col-md-9'><textarea class='form-control form-control-sm' rows='1' name='options' placeholder='Opções da lista (uma por linha)'>" . $e($c['options']) . "</textarea></div>"
            . "<div class='col-md-3'><button class='btn btn-outline-primary btn-sm w-100'>" . ($c['id'] ? 'Salvar' : 'Adicionar') . "</button></div></div></form>";
    }
    echo "</div></div></div><div class='col-lg-5'><div class='card'><div class='card-header'><h3 class='card-title'>Etiquetas</h3></div><div class='card-body'>";
    foreach (array_merge(Etiqueta::all(), [['id' => 0, 'name' => '', 'color' => '#3b82f6']]) as $t) {
        echo "<form method='post' action='$self' class='d-flex gap-2 mb-2 align-items-center'>$csrf<input type='hidden' name='do' value='etiqueta_save'><input type='hidden' name='id' value='" . (int) $t['id'] . "'>"
            . "<input type='color' class='form-control form-control-color' name='color' value='" . $e($t['color']) . "'><input class='form-control form-control-sm' name='name' value='" . $e($t['name']) . "' placeholder='" . ($t['id'] ? '' : 'Nova etiqueta') . "'><button class='btn btn-outline-primary btn-sm'>" . ($t['id'] ? 'Salvar' : 'Criar') . "</button>"
            . ($t['id'] ? "<button class='btn btn-outline-danger btn-sm' name='do' value='etiqueta_del' onclick=\"return confirm('Excluir a etiqueta de todas as oportunidades?')\"><i class='ti ti-trash'></i></button>" : '') . "</form>";
    }
    echo "</div></div></div></div>";
}

// ================================================================= funis
if ($tab === 'funis') {
    echo "<div class='card'><div class='card-header'><h3 class='card-title'>Funis</h3></div><div class='card-body'><p class='text-secondary small'>Cada funil tem as próprias etapas. Edite as etapas de cada funil em <a href='" . $e(Menu::page('/front/config.php?tab=etapas')) . "'>Configurações → Etapas do funil</a> (coluna Funil). Uma oportunidade pertence a um funil e pode ser levada a outro pela ficha.</p>";
    foreach (array_merge(Funil::all(false), [['id' => 0, 'name' => '', 'is_active' => 1]]) as $f) {
        echo "<form method='post' action='$self' class='row g-2 mb-2 align-items-center'>$csrf<input type='hidden' name='do' value='funil_save'><input type='hidden' name='id' value='" . (int) $f['id'] . "'>"
            . "<div class='col-md-5'><input class='form-control' name='name' value='" . $e($f['name']) . "' placeholder='" . ($f['id'] ? '' : 'Novo funil') . "'></div><div class='col-md-3'><label class='form-check form-switch m-0'><input class='form-check-input' type='checkbox' name='is_active' value='1'" . $chk((bool) $f['is_active']) . "><span class='form-check-label'>Ativo</span></label></div>"
            . "<div class='col-md-2'><button class='btn btn-outline-primary btn-sm'>" . ($f['id'] ? 'Salvar' : 'Criar') . "</button></div><div class='col-md-2 small text-secondary'>" . ($f['id'] ? (int) countElementsInTable(Etapa::getTable(), ['plugin_crm_funis_id' => $f['id']]) . ' etapa(s)' : '') . "</div></form>";
    }
    echo "</div></div>";
}

// ================================================================= Microsoft 365
if ($tab === 'office365') {
    global $CFG_GLPI;
    $modes = [0 => 'PHP mail() (sem SMTP)', 1 => 'SMTP', 2 => 'SMTP + SSL', 3 => 'SMTP + TLS (STARTTLS)', 4 => 'SMTP com OAuth'];
    $host = (string) ($CFG_GLPI['smtp_host'] ?? '');
    $m365 = (bool) preg_match('/office365|outlook\.com|microsoft/i', $host);
    $mailOn = !empty($CFG_GLPI['notifications_mailing']) && !empty($CFG_GLPI['use_notifications']);
    $row = fn (string $l, string $v, string $state = '') => "<tr><td class='text-secondary' style='width:240px'>" . $e($l) . "</td><td><b>" . $e($v) . "</b> " . $state . "</td></tr>";
    $okB = "<span class='badge bg-green-lt'>ok</span>";
    $noB = "<span class='badge bg-orange-lt'>conferir</span>";
    echo "<div class='row g-3'><div class='col-lg-7'><div class='card'><div class='card-header'><h3 class='card-title'><i class='ti ti-mail me-2'></i>E-mail pelo Microsoft 365 (Exchange Online)</h3></div><div class='card-body'>"
        . "<p class='text-secondary'>O CRM envia e-mails (oportunidade, proposta, campanhas) pela mesma configuração de e-mail do GLPI. Para usar uma caixa do Microsoft 365, configure em <b>Configurar → Notificações → Configuração das notificações por e-mail</b>:</p>"
        . "<ol class='small'><li><b>Servidor:</b> <code>smtp.office365.com</code>, porta <code>587</code>, segurança <b>STARTTLS</b>.</li>"
        . "<li><b>Usuário e senha:</b> a caixa que envia (a conta precisa ter o <i>SMTP autenticado</i> liberado no Exchange Online) <u>ou</u>, melhor, <b>OAuth com Microsoft Azure</b> (a Microsoft está desligando a senha simples): registre um aplicativo no Entra ID e informe o ID do cliente e o segredo no GLPI.</li>"
        . "<li><b>Remetente:</b> use como <i>e-mail do administrador</i> a mesma caixa autenticada (o Microsoft 365 recusa remetentes diferentes).</li>"
        . "<li>Ligue <b>Notificações</b> e <b>Notificações por e-mail</b>.</li></ol>"
        . "<div class='small text-secondary'>As respostas dos clientes chegam ao <b>e-mail do vendedor</b> (o CRM coloca o e-mail dele em <i>Responder para</i>); para registrar a resposta na oportunidade use <i>Comunicar → Registrar e-mail recebido</i>.</div></div></div>"
        . "<form method='post' action='$self' class='card mt-3'>$csrf<input type='hidden' name='do' value='mail_test'><div class='card-header'><h3 class='card-title'>Enviar e-mail de teste</h3></div><div class='card-body'><div class='row g-2 align-items-end'><div class='col-md-8'><label class='form-label'>Para</label><input class='form-control' type='email' name='to' required placeholder='seu.email@empresa.com.br'></div>"
        . "<div class='col-md-4'><button class='btn btn-primary w-100'><i class='ti ti-send me-1'></i>Enviar teste</button></div></div></div></form></div>"
        . "<div class='col-lg-5'><div class='card'><div class='card-header'><h3 class='card-title'>Situação do e-mail no GLPI</h3></div><div class='table-responsive'><table class='table card-table'><tbody>"
        . $row('Notificações por e-mail', $mailOn ? 'ligadas' : 'desligadas', $mailOn ? $okB : $noB)
        . $row('Modo de envio', $modes[(int) ($CFG_GLPI['smtp_mode'] ?? 0)] ?? '—')
        . $row('Servidor', $host !== '' ? $host . ':' . (int) ($CFG_GLPI['smtp_port'] ?? 0) : 'não configurado', $m365 ? "<span class='badge bg-blue-lt'>Microsoft 365</span>" : ($host === '' ? $noB : ''))
        . $row('Usuário', (string) ($CFG_GLPI['smtp_username'] ?? '') ?: '—')
        . $row('Remetente (admin)', (string) ($CFG_GLPI['admin_email'] ?? '') ?: '—')
        . "</tbody></table></div></div>"
        . "<div class='card mt-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-calendar-event me-2'></i>Outlook e Excel</h3></div><div class='card-body small'>"
        . "<p><b>Calendário (Outlook / Microsoft 365):</b> em <i>Agenda</i> há o endereço de assinatura pessoal (Calendário → Adicionar calendário → Assinar da Web). Cada atividade também tem os botões <i>Adicionar ao Outlook</i> e <i>Baixar .ics</i>.</p>"
        . "<p class='mb-0'><b>Excel:</b> importe e exporte planilhas <code>.xlsx</code> em <i>Contas e contatos → Importar e exportar</i>; os CSV abrem no Excel com acentos corretos.</p></div></div></div></div>";
}

// ================================================================= IA
if ($tab === 'ia') {
    echo "<div class='alert alert-warning'><i class='ti ti-sparkles me-1'></i><b>Inteligência artificial: desligada.</b> Está pronta no CRM, mas nada é enviado a nenhum serviço de IA enquanto você não ligar aqui, escolher o provedor e informar a chave. Enquanto estiver desligada, os botões de IA não aparecem nas telas.</div>"
        . "<form method='post' action='$self' class='card'>$csrf<input type='hidden' name='do' value='ia_save'><div class='card-header'><h3 class='card-title'>Configuração da IA</h3></div><div class='card-body'><div class='row g-3'>"
        . "<div class='col-md-12'><label class='form-check form-switch'><input class='form-check-input' type='checkbox' name='ia_on' value='1'" . $chk(Settings::get('ia_on', '0') === '1') . "><span class='form-check-label'>Ligar a inteligência artificial</span></label></div>"
        . "<div class='col-md-4'><label class='form-label'>Provedor</label><select class='form-select' name='ia_provider'><option value=''>—</option>" . implode('', array_map(fn ($k, $l) => "<option value='$k'" . (Settings::get('ia_provider') === $k ? ' selected' : '') . '>' . $e($l) . '</option>', array_keys(Ia::PROVIDERS), Ia::PROVIDERS)) . "</select></div>"
        . "<div class='col-md-4'><label class='form-label'>Modelo</label><input class='form-control' name='ia_model' value='" . $e(Settings::get('ia_model')) . "' placeholder='Ex.: gpt-4o, claude-sonnet'></div>"
        . "<div class='col-md-4'><label class='form-label'>Chave de acesso (API key)</label><input class='form-control' type='password' name='ia_key' autocomplete='new-password' placeholder='" . (Ia::key() !== '' ? '•••••••• (já guardada, deixe em branco para manter)' : 'cole a chave') . "'><div class='form-hint'>Guardada criptografada pelo GLPI.</div></div>"
        . "<div class='col-12'><div class='crm-side-title'>Recursos (só funcionam com a IA ligada)</div>";
    foreach (Ia::FEATURES as $k => [$l, $d]) {
        echo "<label class='form-check'><input class='form-check-input' type='checkbox' name='ia_f[$k]' value='1'" . $chk(Settings::get('ia_f_' . $k, '0') === '1') . "><span class='form-check-label'><b>" . $e($l) . "</b> — " . $e($d) . "</span></label>";
    }
    echo "</div></div></div><div class='card-footer text-end'><button class='btn btn-primary'>Salvar</button></div></form>";
}
echo "</div>";
Html::footer();
