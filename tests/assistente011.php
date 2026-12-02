<?php
/**
 * Testa o assistente do CRM com as perguntas da 0.11 (atividades, propostas, contas, automações, Microsoft 365...).
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tests/assistente011.php
 */
$root = getenv('GLPI_ROOT') ?: '/var/www/glpi';
chdir($root);
require $root . '/vendor/autoload.php';
$kernel = new Glpi\Kernel\Kernel('production');
$kernel->boot();
$user = new User();
$user->getFromDBbyName('glpi');
$auth = new Auth();
$auth->auth_succeded = true;
$auth->user = $user;
Session::init($auth);
$_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');

use GlpiPlugin\Crm\Assistente;

$fails = 0;
// pergunta => trecho esperado na resposta
$cases = [
    'Como crio uma atividade?' => 'Nova atividade',
    'O que é a próxima ação?' => 'próxima ação',
    'Como levo a agenda para o Outlook?' => 'Assinar da Web',
    'Como gero a proposta em PDF?' => 'Versão N',
    'Como o cliente aceita a proposta online?' => 'nome completo',
    'Como importo uma planilha do Excel?' => 'Modelo Excel',
    'Como junto oportunidades duplicadas?' => 'mesclagem',
    'O que são as automações do CRM?' => 'Vêm 5 prontas',
    'Como funciona a roleta de atendentes?' => 'revezamento',
    'Como faço uma campanha de WhatsApp?' => 'opt-out',
    'O que é o opt-out?' => 'campanhas',
    'O que mostra a análise do funil?' => 'previsão por mês',
    'Como definir metas e comissões?' => 'atingimento',
    'O CRM funciona com o Office 365?' => 'smtp.office365.com',
    'Existe aplicativo de celular do CRM?' => 'PWA',
    'O CRM tem inteligência artificial?' => 'desligada',
    'Posso ter mais de um funil no CRM?' => 'Pós-venda',
    'Por que o CRM não mostra nenhum aviso?' => 'chave geral',
    'Quais alertas o CRM envia?' => 'chave geral',
    'Como cadastro os motivos de perda?' => 'Motivos de perda',
    'Quais as últimas vendas?' => 'vendas fechadas',
    'Quais são as novas oportunidades?' => 'Novas oportunidades',
    'Quais as maiores oportunidades abertas?' => 'Maiores oportunidades',
    'qual o maior cliente do funil ?' => 'Maiores oportunidades',
    'Quais clientes novos tivemos?' => 'vendas fechadas',
    'Quais oportunidades estão há mais tempo sem contato?' => 'sem movimentação',
];
foreach ($cases as $q => $needle) {
    $r = Assistente::answer($q, true);
    $t = $r[0] ?? '';
    $ok = $t !== '' && mb_stripos($t, $needle) !== false;
    echo ($ok ? 'OK   ' : 'FALHA') . " $q" . ($ok ? '' : "  -> " . mb_substr($t, 0, 90)) . "\n";
    $fails += $ok ? 0 : 1;
}
// na conversa geral do Portal (não estrita) as perguntas ancoradas do CRM também respondem; chamado nunca
$ok = Assistente::answer('Como faço uma campanha de e-mail no CRM?', false) !== null;
echo ($ok ? 'OK   ' : 'FALHA') . " portal reconhece campanha do CRM\n"; $fails += $ok ? 0 : 1;
$ok = Assistente::answer('Abri um chamado sobre atividade do CRM', true) === null;
echo ($ok ? 'OK   ' : 'FALHA') . " chamado continua fora do assunto\n"; $fails += $ok ? 0 : 1;
echo $fails ? "\n$fails falha(s)\n" : "\nTudo certo\n";
exit($fails ? 1 : 0);
