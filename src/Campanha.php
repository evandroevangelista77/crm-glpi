<?php

namespace GlpiPlugin\Crm;

use RuntimeException;
use Session;

/** Campanhas de disparo (WhatsApp pelo gateway ou e-mail pelo GLPI) para um público filtrado, com modelo, contagem e resultado. */
class Campanha
{
    public const STATUS = [1 => ['Rascunho', '#64748b'], 2 => ['Enviando', '#f59e0b'], 3 => ['Concluída', '#22c55e']];

    public static function table(): string
    {
        return Schema::T['campanhas'];
    }

    public static function all(): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::table(), 'ORDER' => ['id DESC'], 'LIMIT' => 100]), false);
    }

    public static function find(int $id): ?array
    {
        global $DB;
        return $DB->request(['FROM' => self::table(), 'WHERE' => ['id' => $id]])->current() ?: null;
    }

    public static function save(array $in): int
    {
        global $DB;
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 255);
        $modelo = Modelo::find((int) ($in['modelo'] ?? 0));
        if ($name === '' || !$modelo) {
            throw new RuntimeException('Informe o nome da campanha e escolha um modelo de mensagem.', 422);
        }
        $aud = array_filter([
            'source' => array_values(array_filter((array) ($in['source'] ?? []))), 'client_type' => $in['client_type'] ?? '', 'status' => $in['status'] ?? 'open',
            'etapa_id' => (int) ($in['etapa_id'] ?? 0) ?: '', 'etiqueta_id' => (int) ($in['etiqueta_id'] ?? 0) ?: '', 'user_id' => (int) ($in['user_id'] ?? 0) ?: '',
            'leads' => empty($in['leads']) ? '' : 1,
        ], fn ($v) => $v !== '' && $v !== []);
        $data = ['name' => $name, 'channel' => $modelo['channel'], 'plugin_crm_modelos_id' => $modelo['id'], 'audience' => json_encode($aud), 'date_mod' => date('Y-m-d H:i:s')];
        if (!empty($in['id'])) {
            $DB->update(self::table(), $data, ['id' => (int) $in['id'], 'status' => 1]);
            return (int) $in['id'];
        }
        $DB->insert(self::table(), $data + ['status' => 1, 'users_id' => (int) Session::getLoginUserID(), 'date_creation' => date('Y-m-d H:i:s')]);
        return (int) $DB->insertId();
    }

    /** Destinatários do público: [['kind' => conversa|lead, 'id', 'name', 'dest']] sem opt-out e sem repetir destino. */
    public static function audience(array $aud, string $channel): array
    {
        global $DB;
        $where = [];
        $st = $aud['status'] ?? 'open';
        if ($st === 'open') {
            $where['status'] = Conversa::OPEN;
        } elseif ($st === 'lost') {
            $where['status'] = Conversa::LOST;
        } elseif ($st === 'won') {
            $where['status'] = Conversa::WON;
        }
        if (!empty($aud['source'])) {
            $where['source'] = (array) $aud['source'];
        }
        if (!empty($aud['client_type'])) {
            $where['client_type'] = $aud['client_type'];
        }
        if (!empty($aud['etapa_id'])) {
            $where['plugin_crm_etapas_id'] = (int) $aud['etapa_id'];
        }
        if (!empty($aud['user_id'])) {
            $where['users_id_attendant'] = (int) $aud['user_id'];
        }
        $t = Conversa::getTable();
        $where['optout'] = 0;
        $out = [];
        $seen = [];
        $add = function (string $kind, int $id, string $name, string $dest) use (&$out, &$seen): void {
            $key = mb_strtolower($dest);
            if ($dest !== '' && !isset($seen[$key])) {
                $seen[$key] = 1;
                $out[] = ['kind' => $kind, 'id' => $id, 'name' => $name, 'dest' => $dest];
            }
        };
        foreach ($DB->request(['FROM' => $t, 'WHERE' => $where + Conversa::scope($t), 'LIMIT' => 5000]) as $r) {
            if (!empty($aud['etiqueta_id']) && !countElementsInTable(Schema::T['conv_etiquetas'], ['plugin_crm_conversas_id' => $r['id'], 'plugin_crm_etiquetas_id' => (int) $aud['etiqueta_id']])) {
                continue;
            }
            $add('conversa', (int) $r['id'], Conversa::displayName($r), $channel === 'email' ? (string) $r['email'] : preg_replace('/\D+/', '', (string) $r['numero_wa']));
        }
        if (!empty($aud['leads'])) {
            foreach ($DB->request(['FROM' => Lead::getTable(), 'WHERE' => ['optout' => 0, ['NOT' => ['status' => ['convertido', 'descartado']]]], 'LIMIT' => 5000]) as $l) {
                $add('lead', (int) $l['id'], (string) $l['name'], $channel === 'email' ? (string) $l['email'] : preg_replace('/\D+/', '', (string) $l['phone']));
            }
        }
        return $out;
    }

    public static function preview(int $id): int
    {
        $c = self::find($id);
        return $c ? count(self::audience(json_decode((string) $c['audience'], true) ?: [], $c['channel'])) : 0;
    }

    /** Cria a fila de envio (uma linha por destinatário) e inicia o envio. */
    public static function start(int $id): int
    {
        global $DB;
        $c = self::find($id);
        if (!$c || (int) $c['status'] !== 1) {
            throw new RuntimeException('A campanha já foi iniciada.', 409);
        }
        $aud = self::audience(json_decode((string) $c['audience'], true) ?: [], $c['channel']);
        if (!$aud) {
            throw new RuntimeException('Nenhum destinatário no público escolhido (sem contato ou todos pediram para não receber).', 422);
        }
        foreach ($aud as $r) {
            $DB->insert(Schema::T['envios'], ['plugin_crm_campanhas_id' => $id, 'plugin_crm_conversas_id' => $r['kind'] === 'conversa' ? $r['id'] : 0, 'plugin_crm_leads_id' => $r['kind'] === 'lead' ? $r['id'] : 0,
                'dest' => $r['dest'], 'status' => 'pendente']);
        }
        $DB->update(self::table(), ['status' => 2, 'total' => count($aud), 'date_sent' => date('Y-m-d H:i:s')], ['id' => $id]);
        return self::process($id, 50);
    }

    /** Envia até $limit pendentes. Devolve quantos foram processados. */
    public static function process(int $id, int $limit = 50): int
    {
        global $DB;
        $c = self::find($id);
        $modelo = $c ? Modelo::find((int) $c['plugin_crm_modelos_id']) : null;
        if (!$c || !$modelo || (int) $c['status'] !== 2) {
            return 0;
        }
        $n = 0;
        foreach ($DB->request(['FROM' => Schema::T['envios'], 'WHERE' => ['plugin_crm_campanhas_id' => $id, 'status' => 'pendente'], 'LIMIT' => $limit]) as $e) {
            $ok = false;
            $err = '';
            try {
                if ((int) $e['plugin_crm_conversas_id']) {
                    $conv = new Conversa();
                    $conv->getFromDB((int) $e['plugin_crm_conversas_id']);
                    $r = Canal::sendModel($conv, $modelo);
                    $ok = !str_contains($r, 'falhou') && !str_contains($r, 'registrado (');
                    $err = $ok ? '' : $r;
                } else {
                    $lead = $DB->request(['FROM' => Lead::getTable(), 'WHERE' => ['id' => $e['plugin_crm_leads_id']]])->current() ?: [];
                    $vars = ['{nome}' => $lead['name'] ?? '', '{primeiro_nome}' => explode(' ', trim((string) ($lead['name'] ?? '')))[0], '{empresa}' => $lead['company'] ?? '', '{assunto}' => '', '{codigo}' => '', '{valor}' => '', '{atendente}' => '', '{etapa}' => '', '{proposta_link}' => ''];
                    $body = strtr((string) $modelo['body'], $vars);
                    if ($modelo['channel'] === 'email') {
                        [$ok, $err] = Mail::send((string) $e['dest'], strtr((string) $modelo['subject'], $vars), $body);
                    } else {
                        $ok = Conversa::gatewaySend((string) $e['dest'], $body);
                        $err = $ok ? '' : 'gateway não confirmou o envio';
                    }
                }
            } catch (\Throwable $ex) {
                $err = $ex->getMessage();
            }
            $DB->update(Schema::T['envios'], ['status' => $ok ? 'enviado' : 'falhou', 'error' => mb_substr($err, 0, 250), 'date' => date('Y-m-d H:i:s')], ['id' => $e['id']]);
            $DB->update(self::table(), [$ok ? 'sent' : 'failed' => (int) $c[$ok ? 'sent' : 'failed'] + 1], ['id' => $id]);
            $c = self::find($id);
            $n++;
        }
        if (!countElementsInTable(Schema::T['envios'], ['plugin_crm_campanhas_id' => $id, 'status' => 'pendente'])) {
            $DB->update(self::table(), ['status' => 3], ['id' => $id]);
        }
        return $n;
    }

    /** Rotina agendada: continua as campanhas em andamento. */
    public static function tick(): int
    {
        global $DB;
        $n = 0;
        foreach ($DB->request(['FROM' => self::table(), 'WHERE' => ['status' => 2]]) as $c) {
            $n += self::process((int) $c['id'], 100);
        }
        return $n;
    }

    public static function envios(int $id, int $limit = 200): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => Schema::T['envios'], 'WHERE' => ['plugin_crm_campanhas_id' => $id], 'ORDER' => ['id'], 'LIMIT' => $limit]), false);
    }
}
