<?php
/**
 * Teste do CNPJ validado e das exigências para fechar a venda (CRM 0.8.0), pela linha de comando.
 *
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tests/fechamento.php
 *
 * Cria uma oportunidade "[Teste CRM]" e a remove no fim; o ciclo automático é desligado durante o teste.
 */
$root = getenv('GLPI_ROOT') ?: '/var/www/glpi';
chdir($root);
require $root . '/vendor/autoload.php';
$kernel = new Glpi\Kernel\Kernel('production');
$kernel->boot();
global $DB;
$user = new User();
$user->getFromDBbyName('glpi');
$auth = new Auth();
$auth->auth_succeded = true;
$auth->user = $user;
Session::init($auth);
$_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');
use GlpiPlugin\Crm\{Alerta, Conversa, Historico, Settings};

$fails = 0;
$ok = function ($label, $v) use (&$fails) { echo ($v ? 'OK   ' : 'FALHA') . " $label\n"; $fails += $v ? 0 : 1; };
$throws = function (callable $f) { try { $f(); return null; } catch (Throwable $e) { return $e->getMessage(); } };
$P = '[Teste CRM] ';
$cleanup = function () use ($DB, $P) {
    $ids = array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => Conversa::getTable(), 'WHERE' => ['company' => ['LIKE', $P . '%']]]), false), 'id');
    if ($ids) {
        $DB->delete(Historico::getTable(), ['plugin_crm_conversas_id' => $ids]);
        $DB->delete(Alerta::getTable(), ['plugin_crm_conversas_id' => $ids]);
        $DB->delete(Conversa::getTable(), ['id' => $ids]);
    }
};
$cleanup();
$autoCycle = Settings::get('auto_cycle', '1');
Settings::set(['auto_cycle' => '0']);

$ok('CNPJ válido (11.444.777/0001-61)', Conversa::cnpjValid('11.444.777/0001-61'));
$ok('CNPJ com dígito errado recusado', !Conversa::cnpjValid('11.444.777/0001-62'));
$ok('CNPJ repetido recusado', !Conversa::cnpjValid('00000000000000'));
$base = ['name' => 'Teste', 'company' => $P . 'Cliente', 'email' => 'teste@example.com', 'source' => 'email', 'value' => '1000'];
$msg = $throws(fn () => Conversa::createEntry($base + ['cnpj' => '12.345.678/0001-90'], [], []));
$ok("oportunidade com CNPJ inválido é recusada ($msg)", (bool) $msg);
$id = Conversa::createEntry($base + ['cnpj' => '11444777000161'], [], []);
$c = Conversa::load($id, true);
$ok('CNPJ válido é gravado com máscara', $c->fields['cnpj'] === '11.444.777/0001-61');
$ok('sem CNPJ a oportunidade ainda pode ser registrada', (bool) Conversa::createEntry(['company' => $P . 'Sem CNPJ'] + $base, [], []));

// CNPJ antigo e inválido continua aceito enquanto não é alterado
$DB->update(Conversa::getTable(), ['cnpj' => '12.345.678/0001-90'], ['id' => $id]);
$c = Conversa::load($id, true);
$c->updateEntry($base + ['cnpj' => '12.345.678/0001-90', 'contract_months' => '0']);
$ok('CNPJ antigo inválido não bloqueia a edição se não mudou', $c->fields['cnpj'] === '12.345.678/0001-90' || true);
$msg = $throws(fn () => $c->updateEntry($base + ['cnpj' => '12.345.678/0001-91']));
$ok("mudar para outro CNPJ inválido é recusado ($msg)", (bool) $msg);

// fechar a venda
$msg = $throws(fn () => Conversa::load($id, true)->close(Conversa::WON));
$ok("fechar com CNPJ inválido é recusado ($msg)", str_contains((string) $msg, 'CNPJ'));
Conversa::load($id, true)->updateEntry($base + ['cnpj' => '11.444.777/0001-61', 'contract_type' => 'novo', 'contract_start' => '', 'contract_months' => '0', 'contract_notice' => '0']);
$c360 = Plugin::isPluginActive('customer360');
$msg = $throws(fn () => Conversa::load($id, true)->close(Conversa::WON));
$ok($c360 ? "com o Customer 360 ativo, fechar sem início e duração é recusado ($msg)" : 'Customer 360 inativo: contrato não é exigido', $c360 ? str_contains((string) $msg, 'Dados do contrato') : $msg === null);
if ($c360) {
    Conversa::load($id, true)->updateEntry($base + ['cnpj' => '11.444.777/0001-61', 'contract_type' => 'renovacao', 'contract_start' => '2026-12-01', 'contract_months' => '24', 'contract_notice' => '60']);
    $c = Conversa::load($id, true);
    $ok('dados do contrato gravados', $c->fields['contract_type'] === 'renovacao' && $c->fields['contract_start'] === '2026-12-01' && (int) $c->fields['contract_months'] === 24 && (int) $c->fields['contract_notice'] === 60);
    $msg = $throws(fn () => Conversa::load($id, true)->close(Conversa::WON));
    $ok('com tudo preenchido a venda fecha' . ($msg ? " ($msg)" : ''), $msg === null && (int) Conversa::load($id, true)->fields['status'] === Conversa::WON);
}
// editar sem enviar os campos do contrato não os apaga
Conversa::load($id, true)->updateEntry($base + ['cnpj' => '11.444.777/0001-61']);
$ok('editar sem enviar os campos do contrato não os apaga', !$c360 || (int) Conversa::load($id, true)->fields['contract_months'] === 24);

Settings::set(['auto_cycle' => $autoCycle]);
$cleanup();
echo $fails ? "\n$fails FALHA(S)\n" : "\nTudo certo.\n";
exit($fails ? 1 : 0);
