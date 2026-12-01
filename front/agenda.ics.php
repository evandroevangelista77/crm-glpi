<?php

/**
 * Calendário pessoal em iCalendar (assinatura do Google Agenda, Outlook, iPhone). Sem sessão: o token do usuário
 * é a autenticação (endereço pessoal, gerado em CRM → Agenda).
 */

use GlpiPlugin\Crm\Atividade;

$uid = Atividade::userByToken((string) ($_GET['t'] ?? ''));
if (!$uid) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Calendário não encontrado.';
    return;
}
header('Content-Type: text/calendar; charset=UTF-8');
header('Content-Disposition: inline; filename="crm-agenda.ics"');
header('Cache-Control: no-store');
echo Atividade::ics($uid);
