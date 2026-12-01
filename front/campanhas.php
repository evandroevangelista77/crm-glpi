<?php

use GlpiPlugin\Crm\Campanha;
use GlpiPlugin\Crm\Conversa;
use GlpiPlugin\Crm\Etapa;
use GlpiPlugin\Crm\Etiqueta;
use GlpiPlugin\Crm\Funil;
use GlpiPlugin\Crm\Menu;
use GlpiPlugin\Crm\Modelo;

Session::checkLoginUser();
if (!Conversa::canView()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
$can = Conversa::canUpdate();
$id = (int) ($_GET['id'] ?? 0);
$self = Menu::e(Menu::page('/front/campanhas.php'));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Session::checkCSRF($_POST);
    $go = null;
    try {
        if (!$can) {
            throw new \Glpi\Exception\Http\AccessDeniedHttpException();
        }
        switch ($_POST['do'] ?? '') {
            case 'save':
                $nid = Campanha::save($_POST);
                $go = Menu::page('/front/campanhas.php?id=' . $nid);
                break;
            case 'start':
                $n = Campanha::start((int) $_POST['id']);
                Session::addMessageAfterRedirect("Campanha iniciada: $n mensagem(ns) enviada(s) agora; o restante sai pela rotina agendada.", false, INFO);
                $go = Menu::page('/front/campanhas.php?id=' . (int) $_POST['id']);
                break;
            case 'more':
                Campanha::process((int) $_POST['id'], 100);
                $go = Menu::page('/front/campanhas.php?id=' . (int) $_POST['id']);
                break;
            case 'delete':
                $c = Campanha::find((int) $_POST['id']);
                if ($c && (int) $c['status'] === 1) {
                    global $DB;
                    $DB->delete(Campanha::table(), ['id' => (int) $_POST['id']]);
                }
                $go = Menu::page('/front/campanhas.php');
                break;
        }
    } catch (RuntimeException $e) {
        Session::addMessageAfterRedirect(htmlspecialchars($e->getMessage()), false, ERROR);
        $go = Menu::page('/front/campanhas.php' . ($id ? '?id=' . $id : '?id=0&novo=1'));
    }
    if ($go) {
        Html::redirect($go);
    }
}
$csrf = Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken()]);
Menu::header('Campanhas', 'campanhas');
$new = isset($_GET['novo']);
echo "<div class='crm'>" . Menu::title('Campanhas', 'campanhas', ($can ? "<a class='btn btn-primary' href='?novo=1'><i class='ti ti-plus me-1'></i>Nova campanha</a>" : '')) . "</div><div class='crm'>";

if ($new || ($id && isset($_GET['editar']) && ($c = Campanha::find($id)) && (int) $c['status'] === 1)) {
    $c = $id ? Campanha::find($id) : ['id' => 0, 'name' => '', 'plugin_crm_modelos_id' => 0, 'audience' => '{}', 'channel' => 'whatsapp'];
    $aud = json_decode((string) $c['audience'], true) ?: [];
    $modelos = '';
    foreach (Modelo::all() as $m) {
        $modelos .= "<option value='" . (int) $m['id'] . "'" . ((int) $c['plugin_crm_modelos_id'] === (int) $m['id'] ? ' selected' : '') . '>' . Menu::e(Modelo::CHANNELS[$m['channel']] . ' · ' . $m['name']) . '</option>';
    }
    $stageOpts = '<option value="">Qualquer etapa</option>';
    foreach (Etapa::all() as $eid => $et) {
        $stageOpts .= "<option value='$eid'" . ((int) ($aud['etapa_id'] ?? 0) === $eid ? ' selected' : '') . '>' . Menu::e(Funil::name((int) $et['funil']) . ' · ' . $et['name']) . '</option>';
    }
    $tagOpts = '<option value="">Qualquer etiqueta</option>';
    foreach (Etiqueta::all() as $t) {
        $tagOpts .= "<option value='" . (int) $t['id'] . "'" . ((int) ($aud['etiqueta_id'] ?? 0) === (int) $t['id'] ? ' selected' : '') . '>' . Menu::e($t['name']) . '</option>';
    }
    $userOpts = '<option value="">Qualquer atendente</option>';
    foreach (Conversa::attendantOptions() as $uid => $n) {
        $userOpts .= "<option value='$uid'" . ((int) ($aud['user_id'] ?? 0) === $uid ? ' selected' : '') . '>' . Menu::e($n) . '</option>';
    }
    echo "<form method='post' action='$self' class='card'>$csrf<input type='hidden' name='do' value='save'><input type='hidden' name='id' value='" . (int) $c['id'] . "'><div class='card-header'><h3 class='card-title'>" . ($c['id'] ? 'Editar campanha' : 'Nova campanha') . "</h3></div><div class='card-body'><div class='row g-3'>"
        . "<div class='col-md-6'><label class='form-label required'>Nome</label><input class='form-control' name='name' required value='" . Menu::e($c['name']) . "'></div>"
        . "<div class='col-md-6'><label class='form-label required'>Modelo de mensagem</label><select class='form-select' name='modelo' required><option value=''>—</option>$modelos</select><div class='form-hint'>O canal (WhatsApp ou e-mail) vem do modelo. Crie modelos em Automações e modelos.</div></div>"
        . "<div class='col-12'><div class='crm-side-title'>Público</div></div>"
        . "<div class='col-md-3'><label class='form-label'>Situação</label><select class='form-select' name='status'>" . implode('', array_map(fn ($k, $l) => "<option value='$k'" . (($aud['status'] ?? 'open') === $k ? ' selected' : '') . ">$l</option>", ['open', 'lost', 'won', 'all'], ['Abertas', 'Perdidas (recuperação)', 'Ganhas (clientes)', 'Todas'])) . "</select></div>"
        . "<div class='col-md-3'><label class='form-label'>Tipo de cliente</label><select class='form-select' name='client_type'><option value=''>Todos</option><option value='privado'" . (($aud['client_type'] ?? '') === 'privado' ? ' selected' : '') . ">Privados</option><option value='publico'" . (($aud['client_type'] ?? '') === 'publico' ? ' selected' : '') . ">Públicos</option></select></div>"
        . "<div class='col-md-3'><label class='form-label'>Etapa</label><select class='form-select' name='etapa_id'>$stageOpts</select></div><div class='col-md-3'><label class='form-label'>Etiqueta</label><select class='form-select' name='etiqueta_id'>$tagOpts</select></div>"
        . "<div class='col-md-3'><label class='form-label'>Atendente</label><select class='form-select' name='user_id'>$userOpts</select></div>"
        . "<div class='col-md-6'><label class='form-label'>Canais de entrada (vazio = todos)</label><select class='form-select' name='source[]' multiple size='4'>" . implode('', array_map(fn ($k, $l) => "<option value='$k'" . (in_array($k, (array) ($aud['source'] ?? []), true) ? ' selected' : '') . '>' . Menu::e($l) . '</option>', array_keys(Conversa::SOURCES), Conversa::SOURCES)) . "</select></div>"
        . "<div class='col-md-3 d-flex align-items-end'><label class='form-check form-switch'><input class='form-check-input' type='checkbox' name='leads' value='1'" . (!empty($aud['leads']) ? ' checked' : '') . "><span class='form-check-label'>Incluir leads de eventos</span></label></div>"
        . "</div></div><div class='card-footer text-end'><a class='btn btn-outline-secondary' href='$self'>Cancelar</a> <button class='btn btn-primary'>Salvar e ver o público</button></div></form>";
} elseif ($id && ($c = Campanha::find($id))) {
    [$sl, $sc] = Campanha::STATUS[(int) $c['status']];
    echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'>" . Menu::e($c['name']) . "</h3><div class='ms-auto'>" . Menu::badge($sl, $sc) . "</div></div><div class='card-body'><div class='row g-3'>"
        . "<div class='col-6 col-lg-3'><div class='crm-kpi' style='--c:#3b82f6'><div class='crm-kpi-label'>Destinatários</div><div class='crm-kpi-value'>" . ((int) $c['status'] === 1 ? Campanha::preview($id) : (int) $c['total']) . "</div></div></div>"
        . "<div class='col-6 col-lg-3'><div class='crm-kpi' style='--c:#22c55e'><div class='crm-kpi-label'>Enviadas</div><div class='crm-kpi-value'>" . (int) $c['sent'] . "</div></div></div>"
        . "<div class='col-6 col-lg-3'><div class='crm-kpi' style='--c:#ef4444'><div class='crm-kpi-label'>Falhas</div><div class='crm-kpi-value'>" . (int) $c['failed'] . "</div></div></div>"
        . "<div class='col-6 col-lg-3'><div class='crm-kpi' style='--c:#a855f7'><div class='crm-kpi-label'>Canal</div><div class='crm-kpi-value fs-4'>" . Menu::e(Modelo::CHANNELS[$c['channel']] ?? $c['channel']) . "</div></div></div></div></div>";
    if ($can) {
        echo "<div class='card-footer d-flex gap-2'>";
        if ((int) $c['status'] === 1) {
            echo "<a class='btn btn-outline-secondary' href='?id=$id&editar=1'>Editar</a>"
                . "<form method='post' action='$self' class='ms-auto' onsubmit=\"return confirm('Enviar a campanha para " . Campanha::preview($id) . " destinatário(s)?')\">$csrf<input type='hidden' name='do' value='start'><input type='hidden' name='id' value='$id'><button class='btn btn-success'><i class='ti ti-send me-1'></i>Iniciar o envio</button></form>"
                . "<form method='post' action='$self' onsubmit=\"return confirm('Excluir a campanha?')\">$csrf<input type='hidden' name='do' value='delete'><input type='hidden' name='id' value='$id'><button class='btn btn-outline-danger'><i class='ti ti-trash'></i></button></form>";
        } elseif ((int) $c['status'] === 2) {
            echo "<form method='post' action='$self'>$csrf<input type='hidden' name='do' value='more'><input type='hidden' name='id' value='$id'><button class='btn btn-primary'><i class='ti ti-player-play me-1'></i>Enviar o próximo lote agora</button></form><span class='small text-secondary align-self-center'>O restante sai sozinho a cada 5 minutos.</span>";
        }
        echo "</div>";
    }
    echo "</div>";
    if ((int) $c['status'] > 1) {
        echo "<div class='card'><div class='card-header'><h3 class='card-title'>Envios</h3></div><div class='table-responsive'><table class='table card-table table-sm'><thead><tr><th>Destino</th><th>Situação</th><th>Detalhe</th><th>Quando</th></tr></thead><tbody>";
        foreach (Campanha::envios($id) as $e) {
            echo "<tr><td>" . Menu::e($e['dest']) . "</td><td>" . Menu::badge((string) $e['status'], ['enviado' => '#22c55e', 'falhou' => '#ef4444', 'pendente' => '#64748b'][$e['status']] ?? '#64748b') . "</td><td class='small text-secondary'>" . Menu::e($e['error']) . "</td><td class='small'>" . Menu::e(substr((string) $e['date'], 0, 16)) . "</td></tr>";
        }
        echo "</tbody></table></div></div>";
    }
} else {
    echo "<div class='card'><div class='card-header'><h3 class='card-title'>Campanhas</h3></div><div class='table-responsive'><table class='table card-table table-vcenter table-hover'><thead><tr><th>Campanha</th><th>Canal</th><th>Situação</th><th class='text-end'>Destinatários</th><th class='text-end'>Enviadas</th><th class='text-end'>Falhas</th><th>Criada</th></tr></thead><tbody>";
    foreach (Campanha::all() as $c) {
        [$sl, $sc] = Campanha::STATUS[(int) $c['status']];
        echo "<tr style='cursor:pointer' onclick=\"location.href='?id=" . (int) $c['id'] . "'\"><td><b>" . Menu::e($c['name']) . "</b></td><td>" . Menu::e(Modelo::CHANNELS[$c['channel']] ?? '') . "</td><td>" . Menu::badge($sl, $sc) . "</td><td class='text-end'>" . (int) $c['total'] . "</td><td class='text-end'>" . (int) $c['sent'] . "</td><td class='text-end'>" . (int) $c['failed'] . "</td><td class='small text-secondary'>" . Menu::e(substr((string) $c['date_creation'], 0, 10)) . "</td></tr>";
    }
    echo "</tbody></table></div><div class='card-body border-top small text-secondary'>WhatsApp sai pelo gateway configurado em Configurações → Integração; e-mail sai pelo GLPI. Contatos marcados como opt-out nunca recebem. Respeite as regras do WhatsApp para mensagens em massa (modelos aprovados e consentimento).</div></div>";
}
echo "</div>";
Html::footer();
