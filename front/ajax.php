<?php

/**
 * API do CRM para o funil, a caixa de conversas e a ficha da oportunidade (JSON).
 */

use GlpiPlugin\Crm\Conversa;
use GlpiPlugin\Crm\Atividade;
use GlpiPlugin\Crm\Canal;
use GlpiPlugin\Crm\Etiqueta;
use GlpiPlugin\Crm\Lead;
use GlpiPlugin\Crm\Modelo;
use GlpiPlugin\Crm\Proposta;
use GlpiPlugin\Crm\Menu;

Session::checkLoginUser();
global $DB;

$reply = function (array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
};

try {
    if (!Conversa::canView()) {
        throw new RuntimeException('Sem permissão.', 403);
    }
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $in = $post ? (json_decode(file_get_contents('php://input') ?: '{}', true) ?: []) : $_GET;
    $id = (int) ($in['id'] ?? 0);

    switch ($in['action'] ?? '') {
        case 'act_add':
            $conv = Conversa::load($id, true);
            $aid = Atividade::add($conv->getID(), $in);
            $reply(['ok' => true, 'id' => $aid]);
            return;
        case 'act_done':
        case 'act_reopen':
        case 'act_snooze':
        case 'act_delete':
            $act = Atividade::find((int) ($in['act'] ?? 0));
            if (!$act) {
                throw new RuntimeException('Atividade não encontrada.', 404);
            }
            Conversa::load((int) $act['plugin_crm_conversas_id'], true);
            match ($in['action']) {
                'act_done'   => Atividade::finish((int) $act['id']),
                'act_reopen' => Atividade::reopen((int) $act['id']),
                'act_snooze' => Atividade::snooze((int) $act['id'], max(1, (int) ($in['days'] ?? 1))),
                default      => Atividade::remove((int) $act['id']),
            };
            $reply(['ok' => true]);
            return;
        case 'note':
            $reply(['ok' => true] + Canal::note(Conversa::load($id, true), (string) ($in['text'] ?? '')));
            return;
        case 'email':
            $conv = Conversa::load($id, true);
            $subject = (string) ($in['subject'] ?? '');
            $body = (string) ($in['body'] ?? '');
            $r = Canal::sendEmail($conv, $subject, $body);
            $reply(['ok' => true] + $r);
            return;
        case 'email_in':
            $conv = Conversa::load($id, true);
            Canal::receiveEmail($conv, trim((string) ($in['subject'] ?? '')), trim((string) ($in['body'] ?? '')));
            $reply(['ok' => true]);
            return;
        case 'send_model':
            $conv = Conversa::load($id, true);
            $m = Modelo::find((int) ($in['modelo'] ?? 0));
            if (!$m) {
                throw new RuntimeException('Modelo não encontrado.', 404);
            }
            $reply(['ok' => true, 'result' => Canal::sendModel($conv, $m)]);
            return;
        case 'optout':
            Conversa::load($id, true)->setOptout(!empty($in['on']));
            $reply(['ok' => true]);
            return;
        case 'tag_add':
            Conversa::load($id, true);
            $tid = (int) ($in['tag'] ?? 0) ?: Etiqueta::save((string) ($in['name'] ?? ''), (string) ($in['color'] ?? '#3b82f6'));
            Etiqueta::attach($id, $tid);
            $reply(['ok' => true]);
            return;
        case 'campos_save':
            Conversa::load($id, true);
            \GlpiPlugin\Crm\Campo::saveValues($id, (array) ($in['campo'] ?? []));
            $reply(['ok' => true]);
            return;
        case 'tag_del':
            Conversa::load($id, true);
            Etiqueta::detach($id, (int) ($in['tag'] ?? 0));
            $reply(['ok' => true]);
            return;
        case 'funil_change':
            Conversa::load($id, true)->changeFunil((int) ($in['funil'] ?? 0));
            $reply(['ok' => true]);
            return;
        case 'proposta_gen':
            $pid = Proposta::generate(Conversa::load($id, true), $in);
            $reply(['ok' => true, 'id' => $pid]);
            return;
        case 'proposta_sent':
            $pp = $DB->request(['FROM' => Proposta::table(), 'WHERE' => ['id' => (int) ($in['proposta'] ?? 0)]])->current();
            if ($pp) {
                Conversa::load((int) $pp['plugin_crm_conversas_id'], true);
                Proposta::markSent((int) $pp['id']);
            }
            $reply(['ok' => true]);
            return;
        case 'lead_status':
            Lead::setStatus($id, (string) ($in['status'] ?? ''));
            $reply(['ok' => true]);
            return;
        case 'lead_convert':
            if (!Conversa::canCreate()) {
                throw new RuntimeException('Sem permissão para criar oportunidades.', 403);
            }
            $opp = Lead::convert($id);
            $reply(['ok' => true, 'url' => Menu::page('/front/oportunidade.php?id=' . $opp)]);
            return;
        case 'lead_delete':
            global $DB;
            $DB->delete(Lead::getTable(), ['id' => $id]);
            $reply(['ok' => true]);
            return;
        case 'board':
            $reply(Conversa::board((int) ($in['funil'] ?? 0)));
            return;
        case 'messages':
            Conversa::load($id);
            $reply(['ok' => true, 'messages' => Conversa::messages($id, (int) ($in['after'] ?? 0))]);
            return;
    }
    if (!$post) {
        throw new RuntimeException('Use POST.', 405);
    }
    $cycle = null;
    $paused = null;
    $closing = null; // aviso de fechamento: o navegador pergunta se deve iniciar o ciclo financeiro
    switch ($in['action'] ?? '') {
        case 'move':
            $conv = Conversa::load($id, true);
            $closing = $conv->moveTo((int) ($in['etapa'] ?? 0));
            $cycle = $conv->autoCycle;
            $paused = $conv->cyclePaused;
            break;
        case 'assign':
            Conversa::load($id, true)->assign((int) ($in['user'] ?? 0));
            break;
        case 'value':
            Conversa::load($id, true)->setValue(Conversa::parseMoney((string) ($in['value'] ?? 0)));
            break;
        case 'won':
            $conv = Conversa::load($id, true);
            $closing = $conv->close(Conversa::WON);
            $cycle = $conv->autoCycle;
            break;
        case 'lost':
            $reason = trim((string) ($in['reason'] ?? ''));
            if ($reason === '') {
                throw new RuntimeException('Informe o motivo da perda.', 422);
            }
            Conversa::load($id, true)->close(Conversa::LOST, $reason);
            break;
        case 'reopen':
            Conversa::load($id, true)->close(Conversa::OPEN);
            break;
        case 'send':
            $result = Conversa::load($id, true)->send((string) ($in['text'] ?? ''));
            $reply(['ok' => true] + $result);
            return;
        case 'cycle':
            $cycle = Conversa::load($id, true)->startCycle(
                (string) ($in['sale_type'] ?? 'hw_servico'),
                Conversa::parseMoney((string) ($in['amount'] ?? 0)),
                trim((string) ($in['name'] ?? ''))
            );
            $reply(['ok' => true, 'cycle' => $cycle]);
            return;
        default:
            throw new RuntimeException('Ação desconhecida.', 400);
    }
    $reply(['ok' => true, 'closing' => $closing, 'cycle' => $cycle, 'paused' => $paused]);
} catch (Throwable $e) {
    $code = $e->getCode() >= 400 && $e->getCode() < 600 ? (int) $e->getCode() : 500;
    $reply(['ok' => false, 'error' => $e->getMessage()], $code);
}
