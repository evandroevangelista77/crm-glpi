<?php

namespace GlpiPlugin\Crm;

use RuntimeException;
use Session;

/**
 * Proposta comercial em PDF a partir dos itens da oportunidade: gera o arquivo (versionado, guardado como documento
 * "Orçamento"), dá um link público para o cliente aceitar ou recusar, e avisa a equipe da resposta.
 */
class Proposta
{
    public static function table(): string
    {
        return Schema::T['propostas'];
    }

    public static function forConversa(int $id): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::table(), 'WHERE' => ['plugin_crm_conversas_id' => $id], 'ORDER' => ['version DESC']]), false);
    }

    public static function latest(int $id): ?array
    {
        return self::forConversa($id)[0] ?? null;
    }

    public static function byToken(string $token): ?array
    {
        global $DB;
        if (!preg_match('/^[a-f0-9]{40}$/', $token)) {
            return null;
        }
        return $DB->request(['FROM' => self::table(), 'WHERE' => ['token' => $token]])->current() ?: null;
    }

    public static function publicUrl(array $p): string
    {
        global $CFG_GLPI;
        return rtrim((string) $CFG_GLPI['url_base'], '/') . Menu::page('/front/aceite.php') . '?t=' . $p['token'];
    }

    public static function statusLabel(string $s): array
    {
        return ['gerada' => ['Gerada', '#64748b'], 'enviada' => ['Enviada', '#3b82f6'], 'aceita' => ['Aceita', '#22c55e'], 'recusada' => ['Recusada', '#ef4444'], 'expirada' => ['Expirada', '#f59e0b']][$s] ?? [$s, '#64748b'];
    }

    /** Gera a proposta (nova versão). $in: validade (dias), observacao, pagamento. */
    public static function generate(Conversa $c, array $in = []): int
    {
        global $DB;
        $items = Item::forConversa($c->getID());
        $total = array_sum(array_map(fn ($i) => (float) $i['quantity'] * (float) $i['unit_price'], $items));
        if (!$items && (float) $c->fields['value'] <= 0) {
            throw new RuntimeException('Adicione itens à proposta (ou informe o valor da oportunidade) antes de gerar.', 422);
        }
        if (!$items) {
            $items = [['sku' => null, 'description' => (string) ($c->fields['subject'] ?: 'Fornecimento conforme escopo combinado'), 'quantity' => 1, 'unit' => 'un', 'unit_price' => (float) $c->fields['value']]];
            $total = (float) $c->fields['value'];
        }
        $version = count(self::forConversa($c->getID())) + 1;
        $days = max(1, (int) ($in['validade'] ?? 15));
        $valid = date('Y-m-d', strtotime("+$days days"));
        $code = Conversa::code($c->getID()) . '-v' . $version;
        $pdf = self::pdf($c, $items, $total, $valid, $code, trim((string) ($in['pagamento'] ?? '')), trim((string) ($in['observacao'] ?? '')));
        $bytes = $pdf->Output($code . '.pdf', 'S');
        $stored = bin2hex(random_bytes(16)) . '.pdf';
        file_put_contents(Documento::dir() . '/' . $stored, $bytes);
        $DB->insert(Documento::getTable(), ['plugin_crm_conversas_id' => $c->getID(), 'doc_type' => 'orcamento', 'name' => "Proposta-$code.pdf", 'stored' => $stored, 'size' => strlen($bytes),
            'users_id' => (int) Session::getLoginUserID(), 'date' => date('Y-m-d H:i:s')]);
        $docId = (int) $DB->insertId();
        $DB->insert(self::table(), ['plugin_crm_conversas_id' => $c->getID(), 'version' => $version, 'token' => bin2hex(random_bytes(20)), 'status' => 'gerada', 'valid_until' => $valid, 'total' => $total,
            'plugin_crm_documentos_id' => $docId, 'note' => trim((string) ($in['observacao'] ?? '')), 'users_id' => (int) Session::getLoginUserID(), 'date_creation' => date('Y-m-d H:i:s')]);
        return (int) $DB->insertId();
    }

    private static function pdf(Conversa $c, array $items, float $total, string $valid, string $code, string $pagamento, string $obs): RelatorioDoc
    {
        $f = $c->fields;
        $pdf = new RelatorioDoc();
        $pdf->SetAutoPageBreak(true, 16);
        $pdf->docKicker = 'PROPOSTA COMERCIAL';
        $pdf->docTitle = 'Proposta ' . $code;
        $pdf->docSub = Conversa::title($f);
        $pdf->docMeta = 'Válida até ' . date('d/m/Y', strtotime($valid)) . ' · ' . Conversa::money($total);
        $pdf->docFoot = 'Gerada em ' . date('d/m/Y H:i') . ' por ' . getUserName((int) Session::getLoginUserID()) . ' · CRM · GLPI';
        $pdf->cover = true;
        $pdf->AddPage();
        $y = $pdf->section(RelatorioDoc::TOP + 38, 'Cliente');
        $y = $pdf->paragraph($y, '<b>' . htmlspecialchars(Conversa::title($f)) . '</b><br>Contato: ' . htmlspecialchars(Conversa::displayName($f)) . ($f['email'] ? ' · ' . htmlspecialchars((string) $f['email']) : '')
            . ($f['cnpj'] ? '<br>CNPJ: ' . htmlspecialchars((string) $f['cnpj']) : '') . ($f['subject'] ? '<br>Assunto: ' . htmlspecialchars((string) $f['subject']) : ''));
        $y = $pdf->section($y + 2, 'Itens da proposta');
        $rows = [];
        foreach ($items as $i) {
            $rows[] = [(string) ($i['sku'] ?: '—'), (string) $i['description'], rtrim(rtrim(number_format((float) $i['quantity'], 2, ',', '.'), '0'), ',') . ' ' . ($i['unit'] ?: ''),
                number_format((float) $i['unit_price'], 2, ',', '.'), number_format((float) $i['quantity'] * (float) $i['unit_price'], 2, ',', '.')];
        }
        $rows[] = ['', '<b>Total</b>', '', '', '<b>' . number_format($total, 2, ',', '.') . '</b>'];
        $y = $pdf->table($y, ['SKU', 'Descrição', 'Qtd.', 'Unitário (R$)', 'Total (R$)'], $rows, [26, 86, 20, 25, 25], ['L', 'L', 'R', 'R', 'R']);
        $y = $pdf->section($y + 4, 'Condições');
        $y = $pdf->paragraph($y, 'Validade da proposta: <b>' . date('d/m/Y', strtotime($valid)) . '</b>.' . ($pagamento !== '' ? '<br>Pagamento: ' . htmlspecialchars($pagamento) . '.' : '')
            . ($obs !== '' ? '<br>' . nl2br(htmlspecialchars($obs)) : '') . '<br>Para aceitar, use o link enviado junto com esta proposta.');
        return $pdf;
    }

    public static function markSent(int $id): void
    {
        global $DB;
        $DB->update(self::table(), ['status' => 'enviada', 'sent_at' => date('Y-m-d H:i:s')], ['id' => $id, 'status' => 'gerada']);
    }

    /** Resposta do cliente pela página pública. */
    public static function respond(array $p, string $action, string $who, string $ip): void
    {
        global $DB;
        if (in_array($p['status'], ['aceita', 'recusada'], true)) {
            throw new RuntimeException('Esta proposta já foi respondida.', 409);
        }
        if ($p['valid_until'] && $p['valid_until'] < date('Y-m-d')) {
            throw new RuntimeException('Esta proposta expirou. Peça uma nova ao seu contato.', 410);
        }
        $who = mb_substr(trim($who), 0, 255);
        if ($who === '') {
            throw new RuntimeException('Informe seu nome.', 422);
        }
        $ok = $action === 'aceitar';
        $DB->update(self::table(), ['status' => $ok ? 'aceita' : 'recusada', 'accepted_at' => date('Y-m-d H:i:s'), 'accepted_by' => $who, 'accepted_ip' => mb_substr($ip, 0, 45)], ['id' => $p['id']]);
        $c = new Conversa();
        $c->getFromDB((int) $p['plugin_crm_conversas_id']);
        Alerta::record('proposta', $c->getID(), Conversa::title($c->fields), ($ok ? 'Proposta aceita por ' : 'Proposta recusada por ') . $who . ' · ' . Conversa::money((float) $p['total']), (int) $c->fields['plugin_crm_etapas_id'], (int) $c->fields['users_id_attendant']);
        Canal::note($c, ($ok ? 'Proposta v' : 'Proposta (recusada) v') . $p['version'] . ($ok ? ' ACEITA' : ' RECUSADA') . " por $who (IP $ip).");
        if ($ok && (int) $c->fields['users_id_attendant']) {
            Atividade::add($c->getID(), ['type' => 'proposta', 'title' => 'Proposta aceita: formalizar contrato e enviar ao Financeiro', 'due_at' => date('Y-m-d H:i:s', time() + 4 * 3600), 'users_id' => (int) $c->fields['users_id_attendant'], 'source' => 'auto']);
        }
    }
}
