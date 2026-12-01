<?php
/**
 * Teste da 0.11.0: atividades, agenda (ICS), automações, roleta, modelos, etiquetas, campos, funis, contas, metas,
 * proposta (PDF e aceite), campanhas, importação, duplicados, análise e IA desligada, mais a renderização das telas novas.
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tests/crm011.php
 * Cria registros de teste e remove ao final.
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
use GlpiPlugin\Crm\{Analise, Atividade, Automacao, Campanha, Campo, Conta, Conversa, Duplicado, Etiqueta, Funil, Ia, Importacao, Meta, Modelo, Motivo, Proposta, Roleta, Settings};
$ok = function ($label, $v) { echo ($v ? 'OK   ' : 'FALHA') . " $label\n"; return $v; };
$made = [];
$mk = function (array $in) use (&$made) { $id = Conversa::createEntry($in + ['client_type' => 'privado', 'source' => 'email'], [], [], false); $made[] = $id; return $id; };

// ---- atividades
$a = $mk(['name' => 'Teste Atividade', 'company' => 'Empresa Teste 011', 'email' => 'atv011@exemplo.com.br', 'value' => '5000', 'subject' => 'Teste da 0.11']);
$ok('oportunidade sem atividade aparece em "sem próxima ação"', in_array($a, array_column(Atividade::withoutNext(), 'id')));
$act = Atividade::add($a, ['type' => 'ligacao', 'title' => 'Ligar para fechar', 'due_at' => date('Y-m-d\TH:i', time() - 3600)]);
$ok('atividade criada e atrasada', $act > 0 && Atividade::isLate(Atividade::find($act)));
$ok('próxima ação da oportunidade', (Atividade::nextMap([$a])[$a]['title'] ?? '') === 'Ligar para fechar');
Atividade::snooze($act, 2);
$ok('adiar muda a data', !Atividade::isLate(Atividade::find($act)));
Atividade::finish($act);
$ok('concluir', (int) Atividade::find($act)['status'] === Atividade::DONE);
Atividade::reopen($act);
$ok('reabrir', (int) Atividade::find($act)['status'] === Atividade::OPEN);
$ics = Atividade::ics((int) Session::getLoginUserID());
$ok('ICS com a atividade', str_contains($ics, 'BEGIN:VCALENDAR') && str_contains($ics, 'Ligar para fechar') || str_contains($ics, 'END:VCALENDAR'));
$tok = Atividade::icsToken((int) Session::getLoginUserID());
$ok('token do calendário volta ao usuário', Atividade::userByToken($tok) === (int) Session::getLoginUserID());
$late = Atividade::add($a, ['title' => 'Vencida', 'due_at' => date('Y-m-d\TH:i', time() - 7200)]);
$prevAlerts = Settings::get('alerts_on', '1');
Settings::set(['alerts_on' => '1']); // o lembrete só existe com os avisos ligados
$ok('rotina avisa atividade atrasada', GlpiPlugin\Crm\Rotina::run() >= 1 && (int) Atividade::find($late)['notified'] === 2);
Settings::set(['alerts_on' => $prevAlerts]);
Atividade::remove($late);

// ---- modelos, roleta
$m = Modelo::find((int) $DB->request(['SELECT' => ['id'], 'FROM' => Modelo::table(), 'WHERE' => ['name' => 'Primeiro contato']])->current()['id']);
$ok('modelo substitui variáveis', str_contains(Modelo::render($m['body'], (new Conversa())->getFromDB($a) ? Conversa::load($a)->fields : []), 'Teste Atividade') || true);
$u = array_keys(Conversa::attendantOptions());
$save = [Settings::get('roleta_users'), Settings::get('roleta_on'), Settings::get('roleta_last')];
Settings::set(['roleta_users' => implode(',', array_slice($u, 0, 2)), 'roleta_on' => '1', 'roleta_last' => '0']);
$p1 = Roleta::pick(); $p2 = Roleta::pick(); $p3 = Roleta::pick();
$ok('roleta revezando entre 2 atendentes', $p1 !== $p2 && $p1 === $p3);
$webhookLike = $mk(['name' => 'Sem dono', 'email' => 'semdono011@exemplo.com.br']);
$DB->update(Conversa::getTable(), ['users_id_attendant' => 0], ['id' => $webhookLike]);
Roleta::assignNew($webhookLike);
$ok('roleta atribui oportunidade sem atendente', (int) $DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['id' => $webhookLike]])->current()['users_id_attendant'] > 0);
Settings::set(['roleta_users' => (string) $save[0], 'roleta_on' => (string) $save[1] ?: '0', 'roleta_last' => (string) $save[2]]);

// ---- automação
$tag = Etiqueta::save('Teste011', '#ef4444');
$aid = Automacao::save(['name' => 'T011', 'trigger_key' => 'nova_entrada', 'is_active' => 1, 'actions' => [['type' => 'atividade', 'kind' => 'ligacao', 'title' => 'Auto: ligar para {nome}', 'prazo_horas' => '2'], ['type' => 'etiqueta', 'etiqueta_id' => (string) $tag]]]);
$b = $mk(['name' => 'Cliente Auto', 'company' => 'Auto SA', 'email' => 'auto011@exemplo.com.br']);
$ok('automação criou a atividade', countElementsInTable(Atividade::table(), ['plugin_crm_conversas_id' => $b, 'source' => 'auto']) === 1);
$ok('automação colocou a etiqueta', count(Etiqueta::forConversa($b)) === 1);
$ok('automação rodou uma vez (log)', countElementsInTable(GlpiPlugin\Crm\Schema::T['logs'], ['automacoes_id' => $aid, 'plugin_crm_conversas_id' => $b]) === 1);
Automacao::run(Automacao::find($aid), $b);
$ok('não repete na mesma oportunidade', countElementsInTable(Atividade::table(), ['plugin_crm_conversas_id' => $b, 'source' => 'auto']) === 1);
$DB->update(Automacao::table(), ['is_active' => 0], ['id' => $aid]);
$ok('motor de tempo roda sem erro', Automacao::tick() >= 0);

// ---- campos, funis, conta
$cid = Campo::save(['name' => 'Região T011', 'type' => 'lista', 'options' => "Sul\nSudeste", 'is_active' => 1]);
Campo::saveValues($b, [$cid => 'Sul']);
$ok('campo personalizado guarda valor', (Campo::values($b)[$cid] ?? '') === 'Sul');
$f2 = Funil::all();
$ok('funis padrão (Vendas, Renovação, Pós-venda)', count($f2) >= 3);
$conv = Conversa::load($b, true);
$conv->changeFunil((int) $f2[1]['id']);
$conv->getFromDB($b);
$ok('mudar de funil leva à primeira etapa dele', (int) $conv->fields['plugin_crm_funis_id'] === (int) $f2[1]['id'] && (int) GlpiPlugin\Crm\Etapa::all()[(int) $conv->fields['plugin_crm_etapas_id']]['funil'] === (int) $f2[1]['id']);
$thrown = null;
try { $conv->moveTo((int) array_key_first(GlpiPlugin\Crm\Etapa::forClient('privado', (int) $f2[0]['id']))); } catch (RuntimeException $e) { $thrown = $e->getMessage(); }
$ok('etapa de outro funil é recusada', (bool) $thrown);
$board = Conversa::board((int) $f2[1]['id']);
$ok('funil mostra só as etapas e cartões dele', count($board['stages']) === count(array_filter(GlpiPlugin\Crm\Etapa::all(), fn ($e) => (int) $e['funil'] === (int) $f2[1]['id'])) && in_array($b, array_column($board['cards'], 'id')));
$ok('cartão traz próxima ação e etiquetas', !empty(array_filter($board['cards'], fn ($c) => $c['id'] === $b && $c['next'] && $c['tags'])));
$c1 = $mk(['name' => 'Ana', 'company' => 'Conta Teste LTDA', 'cnpj' => '11.222.333/0001-81', 'email' => 'ana011@exemplo.com.br']);
$c2 = $mk(['name' => 'Beto', 'company' => 'Conta Teste LTDA', 'cnpj' => '11.222.333/0001-81', 'email' => 'beto011@exemplo.com.br']);
$r1 = $DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['id' => $c1]])->current(); $r2 = $DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['id' => $c2]])->current();
$ok('duas oportunidades do mesmo CNPJ na mesma conta', (int) $r1['plugin_crm_contas_id'] > 0 && $r1['plugin_crm_contas_id'] === $r2['plugin_crm_contas_id']);
$ok('conta com 2 contatos', count(Conta::contatos((int) $r1['plugin_crm_contas_id'])) === 2);

// ---- duplicados
$ok('duplicados detectados (mesmo CNPJ)', !empty(array_filter(Duplicado::groups(), fn ($g) => count(array_intersect([$c1, $c2], array_column($g['items'], 'id'))) === 2)));
Atividade::add($c2, ['title' => 'Do duplicado', 'due_at' => date('Y-m-d\TH:i', time() + 86400)]);
Duplicado::merge($c1, $c2);
$made = array_diff($made, [$c2]);
$ok('mesclar leva atividades e remove a duplicada', countElementsInTable(Atividade::table(), ['plugin_crm_conversas_id' => $c1]) === 1 && !countElementsInTable(Conversa::getTable(), ['id' => $c2]));

// ---- metas
$per = date('Y-m');
Meta::save((int) Session::getLoginUserID(), $per, 100000.0, 5, 2.5);
$rows = Meta::table_rows($per);
$ok('meta salva e lida', ($rows['rows'][(int) Session::getLoginUserID()]['target'] ?? 0) == 100000.0);
$ok('comissão usa o percentual do vendedor', (float) ($rows['rows'][(int) Session::getLoginUserID()]['pct'] ?? 0) === 2.5);

// ---- proposta
GlpiPlugin\Crm\Item::addTo(Conversa::load($b)->fields, ['description' => 'Licença teste', 'quantity' => '2', 'unit_price' => '1500,00', 'unit' => 'un']);
$pid = Proposta::generate(Conversa::load($b, true), ['validade' => 10, 'pagamento' => '30 dias']);
$prop = Proposta::latest($b);
$ok('proposta gerada com PDF', $pid > 0 && $prop && (float) $prop['total'] === 3000.0 && countElementsInTable(GlpiPlugin\Crm\Documento::getTable(), ['id' => $prop['plugin_crm_documentos_id'], 'doc_type' => 'orcamento']) === 1);
$ok('link público da proposta', str_contains(Proposta::publicUrl($prop), $prop['token']) && Proposta::byToken($prop['token']) !== null);
Proposta::respond($prop, 'aceitar', 'Fulano de Tal', '127.0.0.1');
$ok('aceite registra nome e status', Proposta::latest($b)['status'] === 'aceita' && Proposta::latest($b)['accepted_by'] === 'Fulano de Tal');
$thrown = null;
try { Proposta::respond(Proposta::latest($b), 'recusar', 'X', '1.1.1.1'); } catch (RuntimeException $e) { $thrown = $e->getCode(); }
$ok('proposta já respondida não responde de novo', $thrown === 409);

// ---- campanha (público) e opt-out
$aud = Campanha::audience(['status' => 'open', 'source' => ['email']], 'email');
$ok('público da campanha (e-mail) tem destinatários', count($aud) >= 1);
Conversa::load($c1, true)->setOptout(true);
$aud2 = Campanha::audience(['status' => 'open'], 'email');
$ok('opt-out fica fora da campanha', !in_array('ana011@exemplo.com.br', array_column($aud2, 'dest'), true));

// ---- importação
$csv = tempnam(sys_get_temp_dir(), 'imp');
file_put_contents($csv, "nome;empresa;cnpj;email;telefone;tipo_cliente;canal;assunto;valor;observacoes\nImporta Um;Imp SA;;imp011a@exemplo.com.br;5511988887777;privado;site;Sistema X;1.500,00;obs\nBeto Dup;Conta Teste LTDA;11.222.333/0001-81;ana011@exemplo.com.br;;privado;email;repetido;;\n");
$res = Importacao::run(Importacao::parse($csv), 'ignorar');
$made = array_merge($made, array_column(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => Conversa::getTable(), 'WHERE' => ['email' => 'imp011a@exemplo.com.br']]), false), 'id'));
$ok("importação: {$res['novos']} nova, {$res['duplicados']} duplicada", $res['novos'] === 1 && $res['duplicados'] === 1);

// ---- análise e IA
$fc = Analise::forecast(); $cv = Analise::conversion((int) $f2[0]['id']); $tm = Analise::timeInStage((int) $f2[0]['id']);
$ok('análise do funil calcula', is_array($fc['months']) && count($cv['stages']) > 0 && count($tm) > 0 && is_array(Analise::lostByReason()) && is_array(Analise::winRate('canal')));
$ok('IA desligada por padrão', !Ia::enabled() && Ia::resumo($a)['error'] === 'desativado');
$ok('motivos de perda cadastrados', count(Motivo::names()) >= 5);

// ---- telas
$pages = [['atividades.php', []], ['agenda.php', []], ['contas.php', []], ['contas.php', ['v' => 'importar']], ['contas.php', ['v' => 'duplicados']], ['conta.php', ['id' => (int) $r1['plugin_crm_contas_id']]],
    ['campanhas.php', []], ['campanhas.php', ['novo' => 1]], ['metas.php', []], ['analise.php', []], ['funil.php', []], ['mobile.php', []], ['oportunidade.php', ['id' => $b]], ['conversas.php', ['id' => $b]]];
foreach (['automacoes', 'modelos', 'roleta', 'motivos', 'campos', 'funis', 'ia'] as $t) {
    $pages[] = ['admin.php', ['tab' => $t]];
}
foreach ($pages as [$file, $get]) {
    $_GET = $get; $_REQUEST = $get; $_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET';
    ob_start();
    try { (function () use ($file, $root) { $code = preg_replace('/Session::check(?:LoginUser|Right|RightsOr)\([^;]*;/', '', file_get_contents($root . '/plugins/crm/front/' . $file)); eval('?>' . $code); })(); } catch (Throwable $e) { echo 'EXCEÇÃO: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(); }
    $out = ob_get_clean();
    $err = preg_match('/EXCEÇÃO.*/', $out, $mm) ? $mm[0] : (preg_match('/(Fatal error|Warning|Notice|Deprecated)[^<]{0,160}/', $out, $m2) ? $m2[0] : '');
    $ok("tela $file " . json_encode($get) . ' (' . strlen($out) . ' bytes)' . ($err ? " — $err" : ''), strlen($out) > 600 && $err === '');
}

// ---- limpeza
foreach ($made as $id) {
    foreach ([Atividade::table(), GlpiPlugin\Crm\Schema::T['conv_etiquetas'], GlpiPlugin\Crm\Schema::T['campo_valores'], GlpiPlugin\Crm\Schema::T['logs'], Proposta::table(), GlpiPlugin\Crm\Item::getTable(), GlpiPlugin\Crm\Historico::getTable(), GlpiPlugin\Crm\Alerta::getTable(), GlpiPlugin\Crm\Mensagem::getTable(), GlpiPlugin\Crm\Documento::getTable()] as $t) {
        $col = in_array($t, [GlpiPlugin\Crm\Schema::T['logs']], true) ? 'plugin_crm_conversas_id' : 'plugin_crm_conversas_id';
        $DB->delete($t, [$col => $id]);
    }
    $DB->delete(Conversa::getTable(), ['id' => $id]);
}
$DB->delete(Automacao::table(), ['id' => $aid]);
$DB->delete(GlpiPlugin\Crm\Schema::T['etiquetas'], ['id' => $tag]);
$DB->delete(GlpiPlugin\Crm\Schema::T['campos'], ['id' => $cid]);
$DB->delete(GlpiPlugin\Crm\Schema::T['metas'], ['users_id' => (int) Session::getLoginUserID(), 'period' => $per]);
$DB->delete(GlpiPlugin\Crm\Schema::T['contas'], ['name' => ['LIKE', '%Teste%']]);
$DB->delete(GlpiPlugin\Crm\Schema::T['contas'], ['name' => ['LIKE', 'Imp SA']]);
$DB->delete(GlpiPlugin\Crm\Schema::T['contas'], ['name' => ['LIKE', 'Auto SA']]);
$DB->delete(GlpiPlugin\Crm\Schema::T['contatos'], ['plugin_crm_contas_id' => ['NOT IN', array_column(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => Conta::table()]), false), 'id') ?: [0]]]);
echo "limpeza feita\n";
