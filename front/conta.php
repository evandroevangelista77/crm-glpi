<?php

use GlpiPlugin\Crm\Conta;
use GlpiPlugin\Crm\Conversa;
use GlpiPlugin\Crm\Menu;

Session::checkLoginUser();
if (!Conversa::canView()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
global $DB;
$id = (int) ($_REQUEST['id'] ?? 0);
$conta = Conta::find($id);
if (!$conta) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}
$can = Conversa::canUpdate();
$self = Menu::e(Menu::page('/front/conta.php?id=' . $id));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can) {
    Session::checkCSRF($_POST);
    try {
        if (($_POST['do'] ?? '') === 'contato') {
            Conta::addContato($id, $_POST);
        } elseif (($_POST['do'] ?? '') === 'conta') {
            $DB->update(Conta::table(), ['name' => mb_substr(trim((string) $_POST['name']) ?: $conta['name'], 0, 255), 'segment' => mb_substr((string) ($_POST['segment'] ?? ''), 0, 120), 'website' => mb_substr((string) ($_POST['website'] ?? ''), 0, 255), 'notes' => (string) ($_POST['notes'] ?? ''), 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
        } elseif (($_POST['do'] ?? '') === 'contato_del') {
            $DB->delete(\GlpiPlugin\Crm\Schema::T['contatos'], ['id' => (int) $_POST['contato'], 'plugin_crm_contas_id' => $id]);
        }
        Session::addMessageAfterRedirect('Salvo.', false, INFO);
    } catch (RuntimeException $e) {
        Session::addMessageAfterRedirect(htmlspecialchars($e->getMessage()), false, ERROR);
    }
    Html::redirect(Menu::page('/front/conta.php?id=' . $id));
}
$csrf = Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken()]);
$rec = Conta::receitas($id);
$opps = Conta::oportunidades($id);
Menu::header($conta['name'], 'contas');
echo "<div class='crm'>" . Menu::title($conta['name'], 'contas', Menu::button('Contas', Menu::page('/front/contas.php'), 'ti-arrow-left', 'btn-outline-secondary'), 'Conta' . ($conta['cnpj'] ? ' · ' . $conta['cnpj'] : '')) . "</div><div class='crm'>";
$kpi = fn (string $l, string $v, string $c) => "<div class='col-6 col-lg-3'><div class='crm-kpi' style='--c:$c'><div class='crm-kpi-label'>" . Menu::e($l) . "</div><div class='crm-kpi-value'>" . Menu::e($v) . "</div></div></div>";
echo "<div class='row g-3 mb-3'>" . $kpi('Receita ganha', Conversa::money($rec['won']), '#22c55e') . $kpi('Em aberto', Conversa::money($rec['open']), '#3b82f6') . $kpi('Oportunidades', (string) count($opps), '#a855f7') . $kpi('Contatos', (string) count(Conta::contatos($id)), '#f59e0b') . "</div>";
echo "<div class='row g-3'><div class='col-lg-7'><div class='card mb-3'><div class='card-header'><h3 class='card-title'>Oportunidades</h3></div><div class='table-responsive'><table class='table card-table table-vcenter table-hover'><thead><tr><th>Código</th><th>Assunto</th><th>Etapa</th><th class='text-end'>Valor</th></tr></thead><tbody>";
foreach ($opps as $o) {
    echo "<tr style='cursor:pointer' onclick=\"location.href='" . Menu::e(Menu::page('/front/oportunidade.php?id=' . (int) $o['id'])) . "'\"><td>" . Menu::e(Conversa::code((int) $o['id'])) . "</td><td>" . Menu::e($o['subject'] ?: '—') . "</td><td>" . ((int) $o['status'] === Conversa::OPEN ? Conversa::etapaBadge((int) $o['plugin_crm_etapas_id']) : Conversa::statusBadge((int) $o['status'])) . "</td><td class='text-end'>" . Menu::e(Conversa::money((float) $o['value'])) . "</td></tr>";
}
if (!$opps) {
    echo "<tr><td colspan='4' class='text-center text-secondary py-3'>Nenhuma oportunidade.</td></tr>";
}
echo "</tbody></table></div></div>";
echo "<div class='card'><div class='card-header'><h3 class='card-title'>Contatos</h3></div><div class='list-group list-group-flush'>";
foreach (Conta::contatos($id) as $ct) {
    $wa = preg_replace('/\D+/', '', (string) $ct['phone']);
    echo "<div class='list-group-item d-flex align-items-center gap-2'>" . Conversa::avatar($ct['name']) . "<div class='flex-grow-1'><b>" . Menu::e($ct['name']) . "</b>" . ((int) $ct['is_main'] ? " <span class='badge bg-blue-lt'>principal</span>" : '') . "<div class='small text-secondary'>" . Menu::e(trim(($ct['job_title'] ?: '') . ' ' . ($ct['email'] ? '· ' . $ct['email'] : '') . ' ' . ($ct['phone'] ? '· ' . $ct['phone'] : ''))) . "</div></div>"
        . ($wa ? "<a class='btn btn-sm btn-outline-success' target='_blank' rel='noopener' href='https://wa.me/$wa'><i class='ti ti-brand-whatsapp'></i></a>" : '')
        . ($can ? "<form method='post' action='$self' class='m-0' onsubmit=\"return confirm('Remover o contato?')\">$csrf<input type='hidden' name='do' value='contato_del'><input type='hidden' name='contato' value='" . (int) $ct['id'] . "'><button class='btn btn-sm btn-outline-danger'><i class='ti ti-trash'></i></button></form>" : '') . "</div>";
}
echo "</div>" . ($can ? "<form method='post' action='$self' class='card-body border-top'>$csrf<input type='hidden' name='do' value='contato'><div class='row g-2'><div class='col-md-4'><input class='form-control' name='name' placeholder='Nome *' required></div><div class='col-md-4'><input class='form-control' name='email' placeholder='E-mail'></div><div class='col-md-4'><input class='form-control' name='phone' placeholder='Telefone'></div><div class='col-md-5'><input class='form-control' name='job_title' placeholder='Cargo'></div><div class='col-md-4'><label class='form-check mt-2'><input class='form-check-input' type='checkbox' name='is_main' value='1'><span class='form-check-label'>Contato principal</span></label></div><div class='col-md-3'><button class='btn btn-primary w-100'>Adicionar</button></div></div></form>" : '') . "</div></div>";
echo "<div class='col-lg-5'><form method='post' action='$self' class='card'>$csrf<input type='hidden' name='do' value='conta'><div class='card-header'><h3 class='card-title'>Dados da conta</h3></div><div class='card-body'><div class='row g-2'>"
    . "<div class='col-12'><label class='form-label'>Nome</label><input class='form-control' name='name' value='" . Menu::e($conta['name']) . "'" . ($can ? '' : ' disabled') . "></div><div class='col-md-6'><label class='form-label'>Segmento</label><input class='form-control' name='segment' value='" . Menu::e($conta['segment']) . "'" . ($can ? '' : ' disabled') . "></div>"
    . "<div class='col-md-6'><label class='form-label'>Site</label><input class='form-control' name='website' value='" . Menu::e($conta['website']) . "'" . ($can ? '' : ' disabled') . "></div><div class='col-12'><label class='form-label'>Observações</label><textarea class='form-control' rows='4' name='notes'" . ($can ? '' : ' disabled') . ">" . Menu::e($conta['notes']) . "</textarea></div></div></div>"
    . ($can ? "<div class='card-footer text-end'><button class='btn btn-primary'>Salvar</button></div>" : '') . "</form></div></div></div>";
Html::footer();
