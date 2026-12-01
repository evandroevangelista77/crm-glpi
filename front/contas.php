<?php

use GlpiPlugin\Crm\Conta;
use GlpiPlugin\Crm\Conversa;
use GlpiPlugin\Crm\Duplicado;
use GlpiPlugin\Crm\Funil;
use GlpiPlugin\Crm\Importacao;
use GlpiPlugin\Crm\Menu;

Session::checkLoginUser();
if (!Conversa::canView()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
global $DB;
$view = in_array($_GET['v'] ?? '', ['contas', 'importar', 'duplicados'], true) ? $_GET['v'] : 'contas';
$self = Menu::e(Menu::page('/front/contas.php?v=' . $view));
$canCreate = Conversa::canCreate();

if (isset($_GET['modelo']) && $_GET['modelo'] === 'xlsx') {
    Importacao::modeloXlsx();
    return;
}
if (isset($_GET['modelo'])) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="modelo-importacao-crm.csv"');
    echo Importacao::modelo();
    return;
}
if (isset($_GET['exportar'])) {
    Importacao::export(str_starts_with((string) $_GET['exportar'], 'leads') ? 'leads' : 'oportunidades', str_ends_with((string) $_GET['exportar'], '_xlsx') ? 'xlsx' : 'csv');
    return;
}
$result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Session::checkCSRF($_POST);
    try {
        if (!$canCreate) {
            throw new \Glpi\Exception\Http\AccessDeniedHttpException();
        }
        if (($_POST['do'] ?? '') === 'importar') {
            $f = $_FILES['planilha'] ?? null;
            if (!$f || (int) $f['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Escolha o arquivo CSV.', 422);
            }
            $result = Importacao::run(Importacao::parseAny($f['tmp_name'], (string) $f['name']), ($_POST['modo'] ?? 'ignorar') === 'atualizar' ? 'atualizar' : 'ignorar', (int) ($_POST['funil'] ?? 0));
        } elseif (($_POST['do'] ?? '') === 'mesclar') {
            Duplicado::merge((int) $_POST['manter'], (int) $_POST['descartar']);
            Session::addMessageAfterRedirect('Oportunidades mescladas.', false, INFO);
            Html::redirect(Menu::page('/front/contas.php?v=duplicados'));
        }
    } catch (RuntimeException $e) {
        Session::addMessageAfterRedirect(htmlspecialchars($e->getMessage()), false, ERROR);
    }
}
$csrf = Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken()]);
Menu::header('Contas e contatos', 'contas');
echo "<div class='crm'>" . Menu::title('Contas e contatos', 'contas', "<div class='btn-group'>" . implode('', array_map(fn ($k, $l) => "<a class='btn " . ($view === $k ? 'btn-primary' : 'btn-outline-secondary') . "' href='?v=$k'>$l</a>", ['contas', 'importar', 'duplicados'], ['Contas', 'Importar e exportar', 'Duplicados'])) . "</div>") . "</div><div class='crm'>";

if ($view === 'contas') {
    $q = trim((string) ($_GET['q'] ?? ''));
    $where = $q !== '' ? ['OR' => ['name' => ['LIKE', "%$q%"], 'cnpj' => ['LIKE', "%$q%"]]] : [];
    $rows = iterator_to_array($DB->request(['FROM' => Conta::table(), 'WHERE' => $where, 'ORDER' => ['name'], 'LIMIT' => 300]), false);
    echo "<div class='card mb-3'><div class='card-body'><form method='get' class='d-flex gap-2'><input type='hidden' name='v' value='contas'><input class='form-control' type='search' name='q' value='" . Menu::e($q) . "' placeholder='Nome ou CNPJ'><button class='btn btn-primary'><i class='ti ti-search me-1'></i>Buscar</button></form></div></div>"
        . "<div class='card'><div class='card-header'><h3 class='card-title'>" . count($rows) . " conta(s)</h3></div><div class='table-responsive'><table class='table table-vcenter card-table table-hover'><thead><tr><th>Conta</th><th>CNPJ</th><th class='text-end'>Contatos</th><th class='text-end'>Oportunidades</th><th class='text-end'>Em aberto</th><th class='text-end'>Ganho</th></tr></thead><tbody>";
    foreach ($rows as $a) {
        $rec = Conta::receitas((int) $a['id']);
        $nOpp = countElementsInTable(Conversa::getTable(), ['plugin_crm_contas_id' => $a['id']]);
        echo "<tr style='cursor:pointer' onclick=\"location.href='" . Menu::e(Menu::page('/front/conta.php?id=' . (int) $a['id'])) . "'\"><td><div class='d-flex align-items-center gap-2'>" . Conversa::avatar($a['name']) . "<b>" . Menu::e($a['name']) . "</b></div></td><td class='text-secondary'>" . Menu::e($a['cnpj'] ?: '—') . "</td>"
            . "<td class='text-end'>" . (int) countElementsInTable(\GlpiPlugin\Crm\Schema::T['contatos'], ['plugin_crm_contas_id' => $a['id']]) . "</td><td class='text-end'>$nOpp</td><td class='text-end'>" . Menu::e(Conversa::money($rec['open'])) . "</td><td class='text-end text-success'>" . Menu::e(Conversa::money($rec['won'])) . "</td></tr>";
    }
    if (!$rows) {
        echo "<tr><td colspan='6' class='text-center text-secondary py-4'>Nenhuma conta.</td></tr>";
    }
    echo "</tbody></table></div></div>";
}

if ($view === 'importar') {
    if ($result) {
        echo "<div class='alert alert-" . ($result['erros'] ? 'warning' : 'success') . "'><b>Importação concluída:</b> {$result['novos']} nova(s), {$result['duplicados']} duplicada(s)" . ($result['atualizados'] ? ", {$result['atualizados']} atualizada(s)" : '') . ", " . count($result['erros']) . " erro(s)."
            . ($result['erros'] ? '<ul class="mb-0 mt-2">' . implode('', array_map(fn ($x) => '<li>' . Menu::e($x) . '</li>', array_slice($result['erros'], 0, 20))) . '</ul>' : '') . "</div>";
    }
    $funOpts = implode('', array_map(fn ($f) => "<option value='" . (int) $f['id'] . "'>" . Menu::e($f['name']) . '</option>', Funil::all()));
    echo "<div class='row g-3'><div class='col-lg-7'><form method='post' enctype='multipart/form-data' action='$self' class='card'>$csrf<input type='hidden' name='do' value='importar'><div class='card-header'><h3 class='card-title'><i class='ti ti-file-import me-2'></i>Importar planilha (Excel ou CSV)</h3></div><div class='card-body'><div class='row g-3'>"
        . "<div class='col-12'><label class='form-label'>Planilha do Excel (.xlsx) ou CSV</label><input class='form-control' type='file' name='planilha' accept='.xlsx,.xls,.csv,.txt' required></div>"
        . "<div class='col-md-6'><label class='form-label'>Se já existir (mesmo CNPJ, e-mail ou telefone)</label><select class='form-select' name='modo'><option value='ignorar'>Ignorar a linha</option><option value='atualizar'>Completar os campos vazios do existente</option></select></div>"
        . "<div class='col-md-6'><label class='form-label'>Funil das novas</label><select class='form-select' name='funil'>$funOpts</select></div>"
        . "<div class='col-12 small text-secondary'>Colunas: <code>" . Menu::e(implode(' · ', Importacao::COLUNAS)) . "</code>. Tipo de cliente: privado ou publico; canal: " . Menu::e(implode(', ', array_keys(Conversa::SOURCES))) . ". Clientes públicos importados ficam com \"Edital pendente\" até anexar o edital.</div></div></div>"
        . "<div class='card-footer d-flex gap-2'><a class='btn btn-outline-secondary' href='?modelo=xlsx'><i class='ti ti-brand-office me-1'></i>Modelo Excel</a><a class='btn btn-outline-secondary' href='?modelo=1'><i class='ti ti-download me-1'></i>Modelo CSV</a><button class='btn btn-primary ms-auto'" . ($canCreate ? '' : ' disabled') . "><i class='ti ti-upload me-1'></i>Importar</button></div></form></div>"
        . "<div class='col-lg-5'><div class='card'><div class='card-header'><h3 class='card-title'><i class='ti ti-file-export me-2'></i>Exportar</h3></div><div class='card-body d-grid gap-2'><a class='btn btn-outline-primary' href='?exportar=oportunidades_xlsx'><i class='ti ti-brand-office me-1'></i>Todas as oportunidades (Excel)</a><a class='btn btn-outline-primary' href='?exportar=leads_xlsx'><i class='ti ti-brand-office me-1'></i>Todos os leads de eventos (Excel)</a><a class='btn btn-outline-secondary' href='?exportar=oportunidades'>Oportunidades (CSV)</a><a class='btn btn-outline-secondary' href='?exportar=leads'>Leads (CSV)</a>"
        . "<div class='small text-secondary'>Inclui ganhas e perdidas, com funil, etapa, motivo da perda e datas.</div></div></div></div></div>";
}

if ($view === 'duplicados') {
    $groups = Duplicado::groups();
    echo "<div class='card'><div class='card-header'><h3 class='card-title'>" . count($groups) . " grupo(s) de possíveis duplicados</h3></div><div class='card-body'>";
    foreach ($groups as $g) {
        echo "<div class='border rounded p-2 mb-3'><div class='fw-bold mb-2'><i class='ti ti-copy me-1'></i>" . Menu::e($g['key']) . "</div>";
        foreach ($g['items'] as $r) {
            echo "<div class='d-flex align-items-center gap-2 py-1 border-top'><a class='fw-bold' href='" . Menu::e(Menu::page('/front/oportunidade.php?id=' . (int) $r['id'])) . "'>" . Menu::e(Conversa::code((int) $r['id']) . ' · ' . Conversa::title($r)) . "</a><span class='small text-secondary'>" . Menu::e(Conversa::STATUSES[(int) $r['status']][0] ?? '') . ' · ' . Menu::e(Conversa::money((float) $r['value'])) . "</span>";
            foreach ($g['items'] as $o) {
                if ((int) $o['id'] !== (int) $r['id'] && $canCreate) {
                    echo "<form method='post' action='$self' class='ms-auto' onsubmit=\"return confirm('Mesclar " . Menu::e(Conversa::code((int) $o['id'])) . " em " . Menu::e(Conversa::code((int) $r['id'])) . "? Esta ação não pode ser desfeita.')\">$csrf<input type='hidden' name='do' value='mesclar'><input type='hidden' name='manter' value='" . (int) $r['id'] . "'><input type='hidden' name='descartar' value='" . (int) $o['id'] . "'><button class='btn btn-sm btn-outline-primary'>Manter esta e mesclar " . Menu::e(Conversa::code((int) $o['id'])) . "</button></form>";
                    break;
                }
            }
            echo "</div>";
        }
        echo "</div>";
    }
    if (!$groups) {
        echo "<div class='text-center text-secondary py-4'><i class='ti ti-circle-check fs-1 text-success'></i><div>Nenhuma oportunidade duplicada.</div></div>";
    }
    echo "</div></div>";
}
echo "</div>";
Html::footer();
