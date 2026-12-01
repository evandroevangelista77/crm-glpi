<?php

/** Baixa a atividade como evento .ics (Outlook, Microsoft 365, Apple, Google). Exige login e permissão na oportunidade. */

use GlpiPlugin\Crm\Atividade;
use GlpiPlugin\Crm\Conversa;

Session::checkLoginUser();
$a = Atividade::find((int) ($_GET['id'] ?? 0));
if (!$a || !Conversa::canView()) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}
Conversa::load((int) $a['plugin_crm_conversas_id']);
header('Content-Type: text/calendar; charset=UTF-8');
header('Content-Disposition: attachment; filename="atividade-' . (int) $a['id'] . '.ics"');
echo Atividade::icsOne($a);
