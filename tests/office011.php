<?php
/**
 * Testa a compatibilidade com Office 365 (Outlook, Excel, e-mail) e a chave geral dos avisos.
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tests/office011.php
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
use GlpiPlugin\Crm\{Alerta, Atividade, Conversa, Importacao, Settings};
$ok = function ($label, $v) { echo ($v ? 'OK   ' : 'FALHA') . " $label\n"; return $v; };

$id = Conversa::createEntry(['client_type' => 'privado', 'source' => 'email', 'name' => 'Office Teste', 'company' => 'Office SA', 'email' => 'office011@exemplo.com.br'], [], [], false);
$act = Atividade::add($id, ['type' => 'reuniao', 'title' => 'Reunião no Teams', 'notes' => 'Pauta: proposta', 'due_at' => date('Y-m-d\TH:i', time() + 3600)]);
$a = Atividade::find($act);
$u = Atividade::outlookUrl($a);
$ok('link do Outlook (Microsoft 365) com título, início e fim', str_starts_with($u, 'https://outlook.office.com/calendar/0/deeplink/compose?') && str_contains($u, 'subject=Reuni') && str_contains($u, 'startdt=') && str_contains($u, 'enddt='));
$ok('link do Outlook pessoal (outlook.live.com)', str_contains(Atividade::outlookUrl($a, 'outlook.live.com'), 'outlook.live.com'));
$ok('link do Google Agenda', str_contains(Atividade::googleUrl($a), 'calendar.google.com'));
$ics = Atividade::icsOne($a);
$ok('.ics da atividade com o contato como convidado', str_contains($ics, 'BEGIN:VEVENT') && str_contains($ics, 'ATTENDEE;CN=Office Teste:mailto:office011@exemplo.com.br') && str_contains($ics, "\r\n"));

// Excel: modelo -> arquivo -> leitura -> importação
ob_start(); Importacao::modeloXlsx(); $bin = ob_get_clean();
$tmp = tempnam(sys_get_temp_dir(), 'xl') . '.xlsx';
file_put_contents($tmp, $bin);
$ok('modelo em Excel (.xlsx) gerado', strlen($bin) > 1000 && str_starts_with($bin, 'PK'));
$rows = Importacao::parseAny($tmp, 'modelo.xlsx');
$ok('planilha do Excel lida com o cabeçalho certo', ($rows[0]['empresa'] ?? '') === 'Clínica Exemplo' && ($rows[0]['email'] ?? '') === 'maria@exemplo.com.br');
$rows[0]['email'] = 'xlsx011@exemplo.com.br'; $rows[0]['cnpj'] = ''; $rows[0]['telefone'] = '';
$res = Importacao::run($rows, 'ignorar');
$ok('importação do Excel cria a oportunidade', $res['novos'] === 1 && !$res['erros']);
$newId = (int) ($DB->request(['SELECT' => ['id'], 'FROM' => Conversa::getTable(), 'WHERE' => ['email' => 'xlsx011@exemplo.com.br']])->current()['id'] ?? 0);
ob_start(); Importacao::export('oportunidades', 'xlsx'); $x = ob_get_clean();
$ok('exportação das oportunidades em Excel', str_starts_with($x, 'PK') && strlen($x) > 2000);
file_put_contents($tmp, $x);
$back = Importacao::parseExcel($tmp);
$ok('o Excel exportado volta a ser lido (código OP e empresa)', !empty(array_filter($back, fn ($r) => ($r['empresa'] ?? '') === 'Office SA')));
@unlink($tmp);

// chave geral dos avisos
$prev = Settings::get('alerts_on', '1');
Alerta::record('venda', $id, 'Aviso de teste', 'corpo', 0);
$DB->update(Alerta::getTable(), ['users_id' => 0], ['plugin_crm_conversas_id' => $id]);
Settings::set(['alerts_on' => '1']);
$on = Alerta::feed(max(1, (int) $DB->request(['SELECT' => [new \Glpi\DBAL\QueryExpression('MAX(`id`) AS m')], 'FROM' => Alerta::getTable()])->current()['m'] - 1));
Settings::set(['alerts_on' => '0']);
$off = Alerta::feed(max(1, (int) $DB->request(['SELECT' => [new \Glpi\DBAL\QueryExpression('MAX(`id`) AS m')], 'FROM' => Alerta::getTable()])->current()['m'] - 1));
$ok('com os avisos ligados o alerta chega', count($on['events']) >= 1);
$ok('com os avisos desligados nada chega (nem pop-up nem som)', $off['events'] === [] && !Settings::alertsOn());
Atividade::add($id, ['title' => 'Vencida do teste', 'due_at' => date('Y-m-d\TH:i', time() - 7200)]);
$before = countElementsInTable(Alerta::getTable(), ['type' => 'atividade', 'plugin_crm_conversas_id' => $id]);
GlpiPlugin\Crm\Rotina::run();
$ok('rotina não cria lembretes com os avisos desligados', countElementsInTable(Alerta::getTable(), ['type' => 'atividade', 'plugin_crm_conversas_id' => $id]) === $before);
Settings::set(['alerts_on' => $prev]);

foreach ([$id, $newId] as $c) {
    foreach ([Atividade::table(), GlpiPlugin\Crm\Historico::getTable(), Alerta::getTable(), GlpiPlugin\Crm\Mensagem::getTable()] as $t) {
        $DB->delete($t, ['plugin_crm_conversas_id' => $c]);
    }
    $DB->delete(Conversa::getTable(), ['id' => $c]);
}
$DB->delete(GlpiPlugin\Crm\Schema::T['contas'], ['name' => ['IN', ['Office SA', 'Clínica Exemplo']]]);
echo "limpeza feita\n";
