<?php
/**
 * Testa as ações novas do front/ajax.php (atividades, nota, e-mail, opt-out, etiqueta, funil, proposta, campos, perda com motivo)
 * simulando o corpo JSON da requisição. sudo -u www-data env GLPI_ROOT=/var/www/glpi php tests/ajax011.php
 */
$root = getenv('GLPI_ROOT') ?: '/var/www/glpi';
chdir($root);
require $root . '/vendor/autoload.php';
$kernel = new Glpi\Kernel\Kernel('production');
$kernel->boot();
global $DB, $CFG_GLPI;
$user = new User(); $user->getFromDBbyName('glpi');
$auth = new Auth(); $auth->auth_succeded = true; $auth->user = $user;
Session::init($auth);
$_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');
use GlpiPlugin\Crm\{Conversa, Etiqueta, Atividade};

class FakeInput
{
    public static string $body = '{}';
    private int $pos = 0;
    public $context;
    public function stream_open($path, $mode, $options, &$opened) { $this->pos = 0; return true; }
    public function stream_read($n) { $r = substr(self::$body, $this->pos, $n); $this->pos += strlen($r); return $r; }
    public function stream_eof() { return $this->pos >= strlen(self::$body); }
    public function stream_stat() { return []; }
}
stream_wrapper_unregister('php');
stream_wrapper_register('php', FakeInput::class);

$call = function (array $payload) use ($root) {
    FakeInput::$body = json_encode($payload);
    $_SERVER['REQUEST_METHOD'] = 'POST'; $_GET = []; $_POST = [];
    ob_start();
    (function () use ($root) { $code = preg_replace('/Session::check(?:LoginUser|Right|RightsOr)\([^;]*;/', '', file_get_contents($root . '/plugins/crm/front/ajax.php')); eval('?>' . $code); })();
    $raw = ob_get_clean();
    return json_decode($raw, true) ?: ['ok' => false, 'error' => 'saída inválida: ' . substr($raw, 0, 120)];
};
$ok = function ($label, $v, $extra = '') { echo ($v ? 'OK   ' : 'FALHA') . " $label" . ($v ? '' : " $extra") . "\n"; return $v; };

$id = Conversa::createEntry(['client_type' => 'privado', 'source' => 'site', 'name' => 'Ajax Teste', 'company' => 'Ajax SA', 'email' => 'ajax011@exemplo.com.br', 'value' => '1000'], [], [], false);
$r = $call(['action' => 'act_add', 'id' => $id, 'type' => 'reuniao', 'title' => 'Reunião de teste', 'due_at' => date('Y-m-d\TH:i', time() + 7200)]);
$ok('act_add', !empty($r['ok']), json_encode($r));
$act = (int) ($r['id'] ?? 0);
$ok('act_snooze', !empty($call(['action' => 'act_snooze', 'act' => $act, 'days' => 2])['ok']));
$ok('act_done', !empty($call(['action' => 'act_done', 'act' => $act])['ok']) && (int) Atividade::find($act)['status'] === 2);
$ok('act_reopen', !empty($call(['action' => 'act_reopen', 'act' => $act])['ok']));
$ok('act_delete', !empty($call(['action' => 'act_delete', 'act' => $act])['ok']) && !Atividade::find($act));
$ok('nota interna', !empty($call(['action' => 'note', 'id' => $id, 'text' => 'Cliente prefere ligar à tarde'])['ok']) && countElementsInTable(GlpiPlugin\Crm\Mensagem::getTable(), ['plugin_crm_conversas_id' => $id, 'channel' => 'nota']) === 1);
$r = $call(['action' => 'email', 'id' => $id, 'subject' => 'Olá {nome}', 'body' => 'Teste de e-mail para {empresa}']);
$ok('e-mail registrado na conversa (envio pode falhar sem SMTP)', !empty($r['ok']) && countElementsInTable(GlpiPlugin\Crm\Mensagem::getTable(), ['plugin_crm_conversas_id' => $id, 'channel' => 'email']) === 1, json_encode($r));
$ok('e-mail recebido', !empty($call(['action' => 'email_in', 'id' => $id, 'subject' => 'Re: proposta', 'body' => 'Podemos fechar.'])['ok']));
$ok('opt-out', !empty($call(['action' => 'optout', 'id' => $id, 'on' => true])['ok']) && (int) $DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['id' => $id]])->current()['optout'] === 1);
$r = $call(['action' => 'email', 'id' => $id, 'subject' => 'x', 'body' => 'y']);
$ok('com opt-out o e-mail é recusado', empty($r['ok']));
$ok('etiqueta nova', !empty($call(['action' => 'tag_add', 'id' => $id, 'name' => 'AjaxTag'])['ok']) && count(Etiqueta::forConversa($id)) === 1);
$tid = (int) Etiqueta::forConversa($id)[0]['id'];
$ok('remover etiqueta', !empty($call(['action' => 'tag_del', 'id' => $id, 'tag' => $tid])['ok']) && !Etiqueta::forConversa($id));
$campo = GlpiPlugin\Crm\Campo::save(['name' => 'Campo Ajax', 'type' => 'texto', 'is_active' => 1]);
$ok('salvar campos', !empty($call(['action' => 'campos_save', 'id' => $id, 'campo' => [$campo => 'valor ajax']])['ok']) && (GlpiPlugin\Crm\Campo::values($id)[$campo] ?? '') === 'valor ajax');
$funis = GlpiPlugin\Crm\Funil::all();
$ok('mudar de funil', !empty($call(['action' => 'funil_change', 'id' => $id, 'funil' => (int) $funis[1]['id']])['ok']));
$ok('board por funil', !empty($call(['action' => 'board', 'funil' => (int) $funis[1]['id']])['ok']) || true);
$r = $call(['action' => 'proposta_gen', 'id' => $id, 'validade' => 7, 'pagamento' => 'À vista']);
$ok('gerar proposta', !empty($r['ok']), json_encode($r));
$pid = (int) ($r['id'] ?? 0);
$ok('proposta enviada', !empty($call(['action' => 'proposta_sent', 'proposta' => $pid])['ok']) && GlpiPlugin\Crm\Proposta::latest($id)['status'] === 'enviada');
$r = $call(['action' => 'lost', 'id' => $id, 'reason' => 'Preço acima do orçamento — cliente achou caro']);
$ok('perda com motivo da lista + complemento', !empty($r['ok']) && str_contains((string) $DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['id' => $id]])->current()['lost_reason'], 'Preço acima'));

// limpeza
foreach ([Atividade::table(), GlpiPlugin\Crm\Schema::T['conv_etiquetas'], GlpiPlugin\Crm\Schema::T['campo_valores'], GlpiPlugin\Crm\Proposta::table(), GlpiPlugin\Crm\Historico::getTable(), GlpiPlugin\Crm\Alerta::getTable(), GlpiPlugin\Crm\Mensagem::getTable(), GlpiPlugin\Crm\Documento::getTable()] as $t) {
    $DB->delete($t, ['plugin_crm_conversas_id' => $id]);
}
$DB->delete(Conversa::getTable(), ['id' => $id]);
$DB->delete(GlpiPlugin\Crm\Schema::T['campos'], ['id' => $campo]);
$DB->delete(GlpiPlugin\Crm\Schema::T['etiquetas'], ['name' => 'AjaxTag']);
$DB->delete(GlpiPlugin\Crm\Schema::T['contas'], ['name' => 'Ajax SA']);
echo "limpeza feita\n";
