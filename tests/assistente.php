<?php
/**
 * Testa o assistente do CRM (Central de Ajuda): perguntas e respostas só do CRM, separação de assuntos e consultas ao vivo
 * (clientes fechados + ciclo financeiro). Pela linha de comando:
 *
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tests/assistente.php
 *
 * Cria três oportunidades "Zorbatech ..." (uma ganha com ciclo, uma aberta, uma perdida) e remove tudo no fim.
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

use GlpiPlugin\Crm\{Assistente, Conversa, Etapa, Historico, Alerta, Settings};

$fails = 0;
$ok = function ($label, $v) use (&$fails) { echo ($v ? 'OK   ' : 'FALHA') . " $label\n"; $fails += $v ? 0 : 1; };
$ask = fn (string $q, bool $strict = true) => Assistente::answer($q, $strict);
$text = fn (?array $r) => $r[0] ?? '';

$cleanup = function () use ($DB) {
    $ids = array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => Conversa::getTable(), 'WHERE' => ['company' => ['LIKE', 'Zorbatech%']]]), false), 'id');
    foreach ($ids as $id) {
        $c = $DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['id' => $id]])->current();
        if ((int) ($c['ciclo_id'] ?? 0)) {
            $cid = (int) $c['ciclo_id'];
            foreach ($DB->request(['FROM' => 'glpi_documents_items', 'WHERE' => ['itemtype' => 'GlpiPlugin\\Ciclo\\Ciclo', 'items_id' => $cid]]) as $di) {
                (new Document())->delete(['id' => $di['documents_id']], true);
            }
            $DB->delete('glpi_plugin_ciclo_documentos', ['plugin_ciclo_ciclos_id' => $cid]);
            (new GlpiPlugin\Ciclo\Ciclo())->delete(['id' => $cid], true);
        }
    }
    if ($ids) {
        $DB->delete(Historico::getTable(), ['plugin_crm_conversas_id' => $ids]);
        $DB->delete(Alerta::getTable(), ['plugin_crm_conversas_id' => $ids]);
        $DB->delete(Conversa::getTable(), ['id' => $ids]);
    }
};
$cleanup();
$maxTicket = (int) $DB->request(['SELECT' => ['MAX' => 'id AS m'], 'FROM' => 'glpi_tickets'])->current()['m'];

// ---------------------------------------------------------------- registro e separação de assuntos
$reg = Assistente::registration();
$ok('registro: assunto próprio "crm", aberto antes dos outros e com exemplos', $reg['key'] === 'crm' && $reg['subject'] === 'crm' && !empty($reg['first']) && is_callable($reg['answer']) && is_callable($reg['claims']) && count($reg['examples']()) === 2);
$ok('base: pelo menos 95 perguntas em 19 grupos', count(Assistente::topics()) >= 95 && count(Assistente::GROUPS) === 19);
$groupsUsed = array_unique(array_column(Assistente::topics(), 0));
$ok('base: todos os grupos têm perguntas e nenhum grupo desconhecido', !array_diff(array_keys(Assistente::GROUPS), $groupsUsed) && !array_diff($groupsUsed, array_keys(Assistente::GROUPS)));
$bad = [];
foreach (Assistente::topics() as $k => [$g, $title, $kw, $txt]) {
    if ($title === '' || !$kw || mb_strlen($txt) < 40) {
        $bad[] = $k;
    }
}
$ok('base: toda pergunta tem título, palavras-chave e resposta (' . implode(',', $bad) . ')', !$bad);

// o título de cada pergunta responde a si mesmo (os atalhos "outras dúvidas" levam à resposta certa)
$wrong = [];
foreach (Assistente::topics() as $k => [$g, $title]) {
    $r = $ask($title);
    if (!$r || !str_starts_with($r[0], $title)) {
        $wrong[] = $k . ' → ' . substr((string) ($r[0] ?? 'null'), 0, 40);
    }
}
$ok('base: o título de cada pergunta leva à própria resposta (' . implode(' | ', array_slice($wrong, 0, 4)) . ')', !$wrong);

// perguntas escritas do jeito do usuário → o assunto esperado
$cases = [
    'o que é o crm' => 'O que é o CRM',
    'Como registro uma entrada de cliente?' => 'Como registro uma nova entrada',
    'como faço pra cadastrar uma oportunidade nova' => 'Como registro uma nova entrada',
    'cliente público precisa de edital?' => 'cliente público e por que o edital',
    'por que o CNPJ foi recusado' => 'recusa o CNPJ',
    'quais documentos posso anexar' => 'Quais documentos posso anexar',
    'quais as etapas do funil' => 'etapas da esteira',
    'como passo a oportunidade para a próxima etapa' => 'mudo a oportunidade de etapa',
    'não consigo marcar como ganha a venda' => 'não deixa marcar a venda como ganha',
    'oportunidade perdida, como marco o motivo' => 'marco a oportunidade como perdida',
    'como arrasto no funil' => 'arrasto cartões no funil',
    'como respondo o cliente no whatsapp' => 'respondo uma conversa',
    'o que é SLA da conversa sem resposta' => 'SLA da conversa',
    'como ligo o whatsapp ao crm' => 'ligo o WhatsApp',
    'como é calculada a taxa de conversão' => 'indicadores do dashboard',
    'o que é oportunidade quente' => 'oportunidades quentes',
    'como gero o relatório executivo em pdf' => 'relatório executivo',
    'exportar o funil para csv' => 'exporto o funil',
    'os alertas não tocam' => 'alertas não tocam',
    'como configuro o toque dos alertas' => 'configuro som, pop-up e SLA',
    'como instalar o plugin crm' => 'instalo ou atualizo',
    'o que acontece quando o cliente fecha' => 'Ciclo Financeiro',
    'o que é o aviso de fechamento' => 'aviso de fechamento',
    'quando o ciclo financeiro é aberto' => 'ciclo financeiro é aberto',
    'o que o ciclo recebe do crm' => 'ciclo recebe do CRM',
    'os documentos vão para o ciclo' => 'documentos da oportunidade vão para o ciclo',
    'quais são as fases do ciclo financeiro' => 'fases do ciclo',
    'o que é ciclo interrompido' => 'ciclo Interrompido',
    'ciclo devolvido para renegociação e ajustes' => 'devolução do ciclo',
    'o ciclo não abriu sozinho' => 'ciclo financeiro não abriu',
    'como converto o lead do evento em oportunidade' => 'converto um lead',
    'o botão enviar leads está cinza' => 'Enviar leads para o CRM está cinza',
    'não vejo as oportunidades dos meus colegas' => 'oportunidades dos meus colegas',
    'quais são as permissões do crm' => 'permissões do CRM',
    'o que é o código OP e CF' => 'códigos OP e CF',
    'cliquei em fechamento e nada aconteceu' => 'nada mudou',
    'como registro uma ata de reunião' => 'ata de reunião',
];
$cases += [
    'como faço para fechar uma venda' => 'marco a venda como ganha',
    'onde vejo os clientes que fecharam' => 'clientes fechados',
    'onde posso ver os clientes fechados' => 'clientes fechados',
    'como mudo o valor da oportunidade' => 'edito os dados da oportunidade',
    'como o crm avisa o financeiro' => 'Ciclo Financeiro',
    'como faço o relatório de um cliente' => 'relatório da negociação',
    'quem pode ver o dashboard' => 'permissões do CRM',
    'cliquei no fechamento e nada aconteceu' => 'nada mudou',
    'não consigo passar a oportunidade de etapa' => 'mudo a oportunidade de etapa',
    'como cadastro um cliente novo' => 'registro uma nova entrada',
    'como volto uma oportunidade para negociação' => 'voltar a oportunidade',
    'onde configuro os alertas do crm' => 'configuro som, pop-up e SLA',
    'preciso anexar o edital de um órgão público' => 'cliente público e por que o edital',
    'quais canais de entrada existem' => 'canais de entrada',
    'como reabro uma venda perdida' => 'reabro uma oportunidade',
    'como atribuo uma oportunidade a um vendedor' => 'atribuo um atendente',
    'quem vê as conversas de todos' => 'oportunidades dos meus colegas',
    'o que significa renegociação e ajustes' => 'devolução do ciclo',
    'qual o prazo de resposta ao cliente no whatsapp' => 'SLA da conversa',
    'como lançar itens na proposta' => 'itens (SKU)',
    'o ciclo está parado, como libero' => 'ciclo Interrompido',
    'documento da venda não foi para o ciclo' => 'documentos da oportunidade vão para o ciclo',
];
$miss = [];
foreach ($cases as $q => $expect) {
    $r = $ask($q);
    if (!$r || stripos(implode(' ', array_slice(array_values(array_filter(explode("\n", $r[0]))), 0, 2)), $expect) === false) {
        $miss[] = "\"$q\" → " . substr((string) explode("\n", (string) ($r[0] ?? 'null'))[0], 0, 55);
    }
}
$ok(count($cases) . ' perguntas escritas do jeito do usuário caem no assunto certo' . ($miss ? ' (erradas: ' . implode(' | ', array_slice($miss, 0, 5)) . ')' : ''), !$miss);

// chamado NÃO é com o CRM: o assistente do CRM não responde e o núcleo da Central avisa que é outro assunto
$tickets = ['status do chamado 1097', 'meus chamados abertos', 'chamados com SLA vencido do cliente X', 'quero abrir um chamado de impressora', 'o ticket 52052 foi resolvido?', 'como anexar arquivo no chamado'];
$leak = array_filter($tickets, fn ($q) => $ask($q) !== null);
$ok('assunto fechado: perguntas de chamado não são respondidas pelo CRM (' . implode(' | ', $leak) . ')', !$leak);
$ok('conversa geral: o CRM não reivindica pergunta de chamado nem de outros assuntos',
    !Assistente::claims('status do chamado 1097') && !Assistente::claims('quero abrir um chamado') && !Assistente::claims('como trocar de área no GLPI') && !Assistente::claims('onde peço férias') && !Assistente::claims('qual a previsão do tempo'));
$ok('conversa geral: o CRM reivindica o que é dele', Assistente::claims('quais clientes fecharam este mês?') && Assistente::claims('como registro uma oportunidade') && Assistente::claims('status do ciclo CF-00012') && Assistente::claims('o que é o funil de vendas'));
$ok('conversa geral: pergunta de outro assunto não é respondida', $ask('como trocar a senha do windows', false) === null && $ask('qual a previsão do tempo amanhã', false) === null && $ask('status do chamado 1097', false) === null);
$ok('conversa geral: pergunta do CRM é respondida', ($ask('como funciona o funil de vendas', false)[0] ?? '') !== '' && str_contains($text($ask('o que é aviso de fechamento do crm', false)), 'Tem certeza'));
$ok('assunto fechado: pergunta fora do assunto não é respondida (2 + 2, receita de bolo)', $ask('quanto é 2 mais 2') === null && $ask('receita de bolo de chocolate') === null);
$ok('saudação e ajuda trazem o resumo do assunto e atalhos', str_contains($text($ask('oi')), 'só sobre o CRM') && count($ask('ajuda')[2]) >= 3);
$r = $ask('Como registro uma nova entrada?');
$ok('resposta traz botões de tela e atalhos de "outras dúvidas" do mesmo grupo', !empty($r[1][0]['url']) && str_contains($r[1][0]['url'], '/plugins/crm/front/') && count($r[2]) === 3);

// ---------------------------------------------------------------- dados ao vivo
$cicloOk = Conversa::cicloAvailable();
$autoCycle = Settings::get('auto_cycle', '1');
Settings::set(['auto_cycle' => '1']);
$base = ['client_type' => 'privado', 'source' => 'email', 'name' => 'Contato Teste', 'email' => 'teste@example.com', 'cnpj' => '11.444.777/0001-61', 'contract_type' => 'novo', 'contract_start' => date('Y-m-d'), 'contract_months' => '12', 'contract_notice' => '30'];
$a = Conversa::createEntry($base + ['company' => 'Zorbatech Cliente Um', 'subject' => 'Servidores e implantação', 'value' => '50000'], [], []);
$b = Conversa::createEntry($base + ['company' => 'Zorbatech Cliente Dois', 'subject' => 'Licenças', 'value' => '90000000'], [], []);
$c3 = Conversa::createEntry($base + ['company' => 'Zorbatech Cliente Tres', 'subject' => 'Rede Wi-Fi', 'value' => '8000'], [], []);
$etapas = Etapa::all();
$idFech = (int) array_key_first(array_filter($etapas, fn ($e) => $e['kind'] === 'fechamento'));
$idNeg = (int) array_key_first(array_filter($etapas, fn ($e) => $e['name'] === 'Negociação'));
$opA = Conversa::load($a, true);
$opA->moveTo($idFech);   // Fechamento: abre o ciclo (auto_cycle ligado)
$opA->close(Conversa::WON);
Conversa::load($b, true)->moveTo($idNeg);
$opC = Conversa::load($c3, true);
$opC->close(Conversa::LOST, 'Preço acima do orçamento');
$A = Conversa::load($a)->fields;
$cod = fn (int $id) => Conversa::code($id);

$r = $ask('Quais clientes fecharam?');
$ok('clientes fechados: lista a venda ganha com valor, data e ciclo financeiro', str_contains($text($r), 'Zorbatech Cliente Um') && str_contains($text($r), $cod($a)) && str_contains($text($r), 'R$ 50.000,00')
    && !str_contains($text($r), 'Zorbatech Cliente Dois') && !str_contains($text($r), 'Zorbatech Cliente Tres'));
if ($cicloOk) {
    $cf = GlpiPlugin\Ciclo\Ciclo::code((int) $A['ciclo_id']);
    $ok("clientes fechados: mostra o ciclo ($cf) com situação e fase atual", str_contains($text($r), $cf) && str_contains($text($r), 'Em andamento') && str_contains($text($r), 'fase:'));
    $ok('clientes fechados: o resumo conta os ciclos por situação', str_contains($text($r), 'Ciclos financeiros:') && str_contains($text($r), 'em andamento'));
}
$ok('clientes fechados: oferece abrir a ficha e a lista de fechadas', (bool) array_filter($r[1], fn ($x) => str_contains($x['url'], 'oportunidade.php?id=' . $a)) && (bool) array_filter($r[1], fn ($x) => str_contains($x['url'], 'situacao=fechadas')));
foreach (['quem fechou este mês?', 'quais vendas foram ganhas neste ano', 'clientes fechados nos últimos 30 dias', 'lista de clientes fechados', 'quanto vendemos este mês'] as $q) {
    $ok("clientes fechados: \"$q\"", str_contains($text($ask($q)), 'Zorbatech Cliente Um'));
}
$ok('clientes fechados: período sem vendas responde que não achou', str_contains($text($ask('quais clientes fecharam em março de 2019')), 'Não encontrei clientes fechados em março de 2019'));
$r = $ask('como está o cliente Zorbatech Cliente Um?');
$ok('por cliente: mostra a venda fechada e o ciclo', str_contains($text($r), 'VENDA FECHADA') && str_contains($text($r), $cod($a)) && ($cicloOk ? str_contains($text($r), 'ciclo CF-') : true) && str_contains($text($r), 'já fechou venda'));
$r = $ask('status da negociação da Zorbatech Cliente Dois');
$ok('por cliente: oportunidade aberta mostra a etapa', str_contains($text($r), 'aberta na etapa') && !str_contains($text($r), 'VENDA FECHADA'));
$r = $ask('Quais oportunidades foram perdidas?');
$ok('perdidas: lista com motivo', str_contains($text($r), 'Zorbatech Cliente Tres') && str_contains($text($r), 'Preço acima do orçamento'));
$r = $ask('status da ' . $cod($a));
$ok('por código OP: situação, valor, atendente e ciclo', str_contains($text($r), 'Venda') && str_contains($text($r), 'R$ 50.000,00') && str_contains($text($r), 'Ciclo financeiro:') && !empty($r[1][0]['url']));
$ok('por código OP: inexistente não vaza nada', str_contains($text($ask('status da OP-99999')), 'Não encontrei a oportunidade OP-99999'));
if ($cicloOk) {
    $r = $ask('qual o status do ciclo ' . $cf);
    $ok('por código CF: cliente, valor, situação e a oportunidade de origem', str_contains($text($r), 'Zorbatech Cliente Um') && str_contains($text($r), 'Em andamento') && str_contains($text($r), 'Veio da oportunidade ' . $cod($a)));
    $r = $ask('Quais ciclos financeiros estão em andamento?');
    $ok('ciclos em andamento: lista o ciclo do cliente fechado', str_contains($text($r), 'Ciclos financeiros') && str_contains($text($r), 'Zorbatech Cliente Um') && str_contains($text($r), $cf));
    $r = $ask('ciclo da Zorbatech Cliente Um');
    $ok('ciclo por cliente: filtra pelo cliente', str_contains($text($r), 'de Zorbatech Cliente Um') && str_contains($text($r), $cf));
    // interrompe: voltar a oportunidade para antes do fechamento
    $DB->update(Conversa::getTable(), ['status' => Conversa::OPEN], ['id' => $a]);
    Conversa::load($a, true)->moveTo($idNeg);
    $r = $ask('quais ciclos estão interrompidos?');
    $ok('ciclos interrompidos: aparece o ciclo parado', str_contains($text($r), 'Zorbatech Cliente Um') && str_contains($text($r), 'Interrompido'));
}
$r = $ask('quanto tenho em aberto no funil?');
$ok('funil em aberto: clientes, valor, previsão ponderada e vendas dos últimos 30 dias', str_contains($text($r), 'Funil agora:') && str_contains($text($r), 'cliente(s)') && str_contains($text($r), 'previsão ponderada') && str_contains($text($r), 'Últimos 30 dias'));
foreach (['como está o andamento das negociações?', 'quantos clientes estão no funil?', 'me dê o detalhe dos cards do funil', 'como estão as oportunidades?', 'panorama do funil'] as $q) {
    $r = $ask($q);
    $ok("andamento: \"$q\" traz as etapas com cards, valores e pontos de atenção", str_contains($text($r), 'Funil agora:') && str_contains($text($r), 'card(s)') && str_contains($text($r), 'esperado R$') && str_contains($text($r), 'Atenção:') | str_contains($text($r), 'Nenhum ponto de atenção'));
}
$r = $ask('como está o andamento das negociações?');
$ok('andamento: o card novo aparece sozinho (lê o banco na hora) com valor e atendente', str_contains($text($r), 'Zorbatech Cliente Dois') && str_contains($text($r), 'R$ 90.000.000,00') && str_contains($text($r), 'Negociação ('));
$r = $ask('qual cliente está mais próximo de fechar?');
$ok('mais perto de fechar: ranking por etapa e valor esperado, com o próximo passo', str_contains($text($r), 'Mais perto de fechar agora') && str_contains($text($r), '1. ') && str_contains($text($r), '→ ') && str_contains($text($r), 'esperado R$') && !empty($r[1][0]['url']));
foreach (['quem está mais perto de fechar?', 'qual negociação tem maior chance de fechar', 'quais clientes estão prestes a fechar'] as $q) {
    $ok("mais perto de fechar: \"$q\"", str_contains($text($ask($q)), 'Mais perto de fechar agora'));
}
$DB->update(Conversa::getTable(), ['status' => Conversa::WON, 'date_closed' => date('Y-m-d H:i:s')], ['id' => $a]);   // (o bloco do ciclo interrompido a reabriu)
$r = $ask('quais as últimas vendas fechadas?');
$ok('últimas vendas: mais recentes primeiro, com valor, data e ciclo', str_contains($text($r), 'Últimas vendas fechadas (mais recentes primeiro)') && str_contains($text($r), 'Zorbatech Cliente Um') && str_contains($text($r), 'R$ 50.000,00'));
$r = $ask('quais cards estão em Negociação?');
$ok('por etapa: lista os cards da etapa com valor e atendente', str_contains($text($r), 'Etapa Negociação') && str_contains($text($r), 'Zorbatech Cliente Dois') && str_contains($text($r), 'card(s)'));
$ok('previsão do tempo não vira funil (fora do assunto)', $ask('qual a previsão do tempo amanhã') === null);
$r = $ask('quais são as minhas oportunidades?');
$ok('minhas oportunidades: responde sem erro', $text($r) !== '' && (str_contains($text($r), 'Suas oportunidades') || str_contains($text($r), 'não tem oportunidades')));
$ok('sem atendente / conversas sem resposta / quentes / leads respondem sem erro',
    $text($ask('quais oportunidades estão sem atendente?')) !== '' && $text($ask('quais conversas estão sem resposta?')) !== '' && $text($ask('quais oportunidades estão quentes?')) !== '' && str_contains($text($ask('quantos leads novos temos?')), 'Leads de eventos'));

// permissões: quem não tem o direito CRM não recebe nada na conversa geral e é avisado nas telas do CRM
$keep = $_SESSION['glpiactiveprofile'][Conversa::$rightname] ?? null;
$_SESSION['glpiactiveprofile'][Conversa::$rightname] = 0;
$ok('sem o direito CRM: conversa geral não responde e as telas avisam', $ask('quais clientes fecharam?', false) === null && str_contains($text($ask('quais clientes fecharam?')), 'não tem o direito CRM'));
$_SESSION['glpiactiveprofile'][Conversa::$rightname] = $keep;

// ---------------------------------------------------------------- limpeza
$cleanup();
$DB->delete('glpi_tickets', ['id' => ['>', $maxTicket]]);
Settings::set(['auto_cycle' => $autoCycle]);
echo $fails ? "\n$fails FALHA(S)\n" : "\nTudo certo.\n";
exit($fails ? 1 : 0);
