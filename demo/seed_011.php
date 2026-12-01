<?php
/**
 * Dados de demonstração da 0.11.0 (atividades, etiquetas, campos, previsão por mês, metas, campanha em rascunho).
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php demo/seed_011.php [--reset]
 * Tudo que é demonstração leva "[Demo]" nas observações/nomes; --reset remove.
 */
$root = getenv('GLPI_ROOT') ?: '/var/www/glpi';
chdir($root);
require $root . '/vendor/autoload.php';
$kernel = new Glpi\Kernel\Kernel('production');
$kernel->boot();
global $DB;
$user = new User(); $user->getFromDBbyName('glpi');
$auth = new Auth(); $auth->auth_succeded = true; $auth->user = $user;
Session::init($auth);
$_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');
use GlpiPlugin\Crm\{Atividade, Campo, Conversa, Etiqueta, Meta, Schema};

$DB->delete(Atividade::table(), ['notes' => ['LIKE', '[Demo]%']]);
$DB->delete(Schema::T['campanhas'], ['name' => ['LIKE', '[Demo]%']]);
if (in_array('--reset', $argv, true)) {
    echo "demonstração removida\n";
    return;
}
$users = array_keys(Conversa::attendantOptions());
$open = iterator_to_array($DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['status' => Conversa::OPEN], 'ORDER' => ['id'], 'LIMIT' => 60]), false);
$tags = [['Quente', '#ef4444'], ['Licitação', '#a855f7'], ['Parceiro', '#14b8a6'], ['Renovação', '#f59e0b']];
$tagIds = [];
foreach ($tags as [$n, $c]) {
    $tagIds[$n] = Etiqueta::save($n, $c);
}
$campo = Campo::save(['name' => 'Segmento', 'type' => 'lista', 'options' => "Saúde\nEducação\nVarejo\nIndústria\nGoverno\nFinanceiro", 'is_active' => 1, 'rank' => 10]);
Campo::save(['name' => 'Decisor identificado', 'type' => 'sim_nao', 'is_active' => 1, 'rank' => 20]);
$types = array_keys(Atividade::TYPES);
$titles = ['Ligar para confirmar o interesse', 'Enviar a proposta revisada', 'Reunião de alinhamento técnico', 'Follow-up da proposta', 'Visita ao cliente', 'Validar o edital com o jurídico', 'Pedir o aceite por e-mail', 'Apresentar o piloto'];
$segs = ['Saúde', 'Educação', 'Varejo', 'Indústria', 'Governo', 'Financeiro'];
foreach ($open as $i => $c) {
    $uid = (int) $c['users_id_attendant'] ?: $users[$i % max(1, count($users))];
    // 1 em cada 6 fica sem próxima ação (para o alerta); os demais ganham uma atividade em datas variadas
    if ($i % 6 !== 5) {
        $offset = [-2 * 86400, -3600, 2 * 3600, 5 * 3600, 86400, 2 * 86400, 4 * 86400, 6 * 86400][$i % 8];
        Atividade::add((int) $c['id'], ['type' => $types[$i % count($types)], 'title' => $titles[$i % count($titles)], 'notes' => '[Demo] atividade de demonstração', 'due_at' => date('Y-m-d H:i:s', time() + $offset), 'users_id' => $uid]);
    }
    $DB->update(Conversa::getTable(), ['expected_close' => date('Y-m-d', strtotime('+' . (7 + ($i % 5) * 28 + ($i % 4) * 6) . ' days'))], ['id' => $c['id']]);
    if ($i % 3 === 0) { Etiqueta::attach((int) $c['id'], $tagIds['Quente']); }
    if ($c['client_type'] === 'publico') { Etiqueta::attach((int) $c['id'], $tagIds['Licitação']); }
    if ($i % 7 === 0) { Etiqueta::attach((int) $c['id'], $tagIds['Parceiro']); }
    Campo::saveValues((int) $c['id'], [$campo => $segs[$i % count($segs)]]);
}
// metas do mês e um percentual de comissão
$per = date('Y-m');
Meta::save(0, $per, 900000.0, 12, null);
foreach (array_slice($users, 0, 4) as $k => $uid) {
    Meta::save((int) $uid, $per, [300000.0, 250000.0, 200000.0, 150000.0][$k], [4, 3, 3, 2][$k], $k === 0 ? 3.0 : null);
}
\GlpiPlugin\Crm\Settings::set(['comissao_pct' => '2']);
// campanha de reativação em rascunho
$modelo = (int) $DB->request(['SELECT' => ['id'], 'FROM' => GlpiPlugin\Crm\Modelo::table(), 'WHERE' => ['name' => 'Reativação de oportunidade']])->current()['id'];
if ($modelo) {
    GlpiPlugin\Crm\Campanha::save(['name' => '[Demo] Reativar oportunidades perdidas', 'modelo' => $modelo, 'status' => 'lost', 'client_type' => '']);
}
echo count($open) . " oportunidades preparadas; metas de $per criadas\n";
