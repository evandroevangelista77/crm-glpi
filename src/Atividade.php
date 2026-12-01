<?php

namespace GlpiPlugin\Crm;

use RuntimeException;
use Session;

/**
 * Atividades e "próxima ação" da oportunidade: ligação, reunião, visita, tarefa... com data, responsável e
 * lembrete. Cada oportunidade aberta deve ter uma próxima ação com data; as que não têm aparecem como "sem próxima ação".
 */
class Atividade
{
    public const TYPES = [
        'tarefa'   => ['Tarefa', 'ti-checkbox', '#64748b'], 'ligacao' => ['Ligação', 'ti-phone', '#0ea5e9'], 'reuniao' => ['Reunião', 'ti-users', '#a855f7'],
        'visita'   => ['Visita', 'ti-map-pin', '#14b8a6'], 'email' => ['E-mail', 'ti-mail', '#ea4335'], 'whatsapp' => ['WhatsApp', 'ti-brand-whatsapp', '#25d366'],
        'proposta' => ['Proposta', 'ti-file-invoice', '#f59e0b'], 'followup' => ['Follow-up', 'ti-repeat', '#6366f1'],
    ];
    public const OPEN = 1;
    public const DONE = 2;
    public const CANCELED = 3;

    public static function table(): string
    {
        return Schema::T['atividades'];
    }

    public static function parseDue(string $v): ?string
    {
        $v = str_replace('T', ' ', trim($v));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return "$v 09:00:00";
        }
        return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $v) ? substr($v . ':00', 0, 19) : null;
    }

    /** Cria uma atividade. $in: type, title, notes, due_at, users_id, source. */
    public static function add(int $conversaId, array $in): int
    {
        global $DB;
        $title = mb_substr(trim((string) ($in['title'] ?? '')), 0, 255);
        if ($title === '') {
            throw new RuntimeException('Informe o que precisa ser feito.', 422);
        }
        $due = self::parseDue((string) ($in['due_at'] ?? ''));
        if (!$due) {
            throw new RuntimeException('Informe a data e a hora da atividade.', 422);
        }
        $now = date('Y-m-d H:i:s');
        $resp = (int) ($in['users_id'] ?? 0) ?: (int) Session::getLoginUserID();
        $DB->insert(self::table(), [
            'plugin_crm_conversas_id' => $conversaId, 'type' => isset(self::TYPES[$in['type'] ?? '']) ? $in['type'] : 'tarefa', 'title' => $title,
            'notes' => mb_substr((string) ($in['notes'] ?? ''), 0, 2000), 'due_at' => $due, 'users_id' => $resp, 'users_id_created' => (int) Session::getLoginUserID(),
            'status' => self::OPEN, 'source' => $in['source'] ?? 'manual', 'date_creation' => $now, 'date_mod' => $now,
        ]);
        $id = (int) $DB->insertId();
        self::escalate($id, 'track');
        return $id;
    }

    public static function find(int $id): ?array
    {
        global $DB;
        return $DB->request(['FROM' => self::table(), 'WHERE' => ['id' => $id]])->current() ?: null;
    }

    public static function finish(int $id): void
    {
        global $DB;
        $DB->update(self::table(), ['status' => self::DONE, 'done_at' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
        self::escalate($id, 'resolve');
    }

    public static function reopen(int $id): void
    {
        global $DB;
        $DB->update(self::table(), ['status' => self::OPEN, 'done_at' => null, 'notified' => 0, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
        self::escalate($id, 'track');
    }

    public static function snooze(int $id, int $days): void
    {
        global $DB;
        $a = self::find($id);
        if ($a) {
            $base = max(time(), strtotime((string) $a['due_at']));
            $DB->update(self::table(), ['due_at' => date('Y-m-d H:i:s', $base + $days * 86400), 'notified' => 0, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
            self::escalate($id, 'track');
        }
    }

    public static function remove(int $id): void
    {
        global $DB;
        self::escalate($id, 'resolve');
        $DB->delete(self::table(), ['id' => $id]);
    }

    /** Atividades de uma oportunidade: abertas primeiro (por data), depois as feitas. */
    public static function forConversa(int $conversaId, int $limit = 60): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::table(), 'WHERE' => ['plugin_crm_conversas_id' => $conversaId], 'ORDER' => ['status ASC', 'due_at ASC'], 'LIMIT' => $limit]), false);
    }

    /** Próxima ação aberta de cada oportunidade: [conversa_id => linha]. */
    public static function nextMap(array $ids = []): array
    {
        global $DB;
        $where = ['status' => self::OPEN];
        if ($ids) {
            $where['plugin_crm_conversas_id'] = array_map('intval', $ids);
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::table(), 'WHERE' => $where, 'ORDER' => ['due_at ASC']]) as $r) {
            $out[(int) $r['plugin_crm_conversas_id']] ??= $r;
        }
        return $out;
    }

    public static function isLate(array $a): bool
    {
        return (int) $a['status'] === self::OPEN && strtotime((string) $a['due_at']) < time();
    }

    /** Atividades visíveis ao usuário (as dele e as das oportunidades que ele pode ver), com a oportunidade junto. */
    public static function listing(array $f = []): array
    {
        global $DB;
        $t = self::table();
        $c = Conversa::getTable();
        $where = [];
        if (!empty($f['status'])) {
            $where["a.status"] = (int) $f['status'];
        }
        if (!empty($f['user'])) {
            $where['a.users_id'] = (int) $f['user'];
        }
        if (!empty($f['from'])) {
            $where[] = ['a.due_at' => ['>=', $f['from']]];
        }
        if (!empty($f['to'])) {
            $where[] = ['a.due_at' => ['<=', $f['to']]];
        }
        if (!Session::haveRight(Conversa::$rightname, Conversa::READALL)) {
            $me = (int) Session::getLoginUserID();
            $where[] = ['OR' => ['a.users_id' => $me, 'c.users_id_attendant' => [$me, 0]]];
        }
        return iterator_to_array($DB->request([
            'SELECT' => ['a.*', 'c.name AS c_name', 'c.company AS c_company', 'c.users_id_attendant AS c_att', 'c.numero_wa AS c_wa', 'c.email AS c_email'],
            'FROM' => $t . ' AS a', 'INNER JOIN' => [$c . ' AS c' => ['ON' => ['c' => 'id', 'a' => 'plugin_crm_conversas_id']]],
            'WHERE' => $where, 'ORDER' => ['a.due_at ASC'], 'LIMIT' => (int) ($f['limit'] ?? 500),
        ]), false);
    }

    /** Oportunidades abertas sem nenhuma atividade aberta ("sem próxima ação"). */
    public static function withoutNext(): array
    {
        global $DB;
        $c = Conversa::getTable();
        $t = self::table();
        $rows = $DB->request(['FROM' => $c, 'WHERE' => ['status' => Conversa::OPEN] + Conversa::scope($c) + [new \Glpi\DBAL\QueryExpression("NOT EXISTS (SELECT 1 FROM `$t` x WHERE x.`plugin_crm_conversas_id` = `$c`.`id` AND x.`status` = 1)")], 'LIMIT' => 300]);
        return iterator_to_array($rows, false);
    }

    /** Escalations (opcional): acompanha o prazo da atividade e resolve quando ela termina. */
    private static function escalate(int $id, string $mode): void
    {
        try {
            if (!Settings::alertsOn() || !class_exists(\GlpiPlugin\Escalations\Api::class) || !\GlpiPlugin\Escalations\Api::available()) {
                return;
            }
            $a = self::find($id);
            if (!$a) {
                return;
            }
            $key = 'atv-' . $id;
            if ($mode === 'resolve' || (int) $a['status'] !== self::OPEN) {
                \GlpiPlugin\Escalations\Api::resolve('crm', 'atividade_crm', $key);
                return;
            }
            $conv = Conversa::load((int) $a['plugin_crm_conversas_id']);
            \GlpiPlugin\Escalations\Api::track([
                'plugin' => 'crm', 'type' => 'atividade_crm', 'key' => $key, 'title' => $a['title'] . ' · ' . Conversa::title($conv->fields), 'severity' => 3,
                'summary' => 'Atividade do CRM com prazo', 'facts' => ['Tipo' => self::TYPES[$a['type']][0] ?? $a['type']], 'url' => '/plugins/crm/front/oportunidade.php?id=' . (int) $a['plugin_crm_conversas_id'],
                'start_at' => $a['date_creation'], 'due_at' => $a['due_at'],
            ]);
        } catch (\Throwable $e) {
            // sem o Escalations (ou com erro nele) o CRM segue
        }
    }

    // ------------------------------------------------------------------ Outlook / Microsoft 365 e Google

    private static function eventTimes(array $a): array
    {
        $s = strtotime((string) $a['due_at']);
        return [$s, $s + 1800];
    }

    private static function eventTitle(array $a): string
    {
        return (self::TYPES[$a['type']][0] ?? 'Atividade') . ': ' . $a['title'];
    }

    /** Abre o evento pronto no Outlook (Microsoft 365, conta de trabalho ou escola). */
    public static function outlookUrl(array $a, string $where = 'outlook.office.com'): string
    {
        [$s, $e] = self::eventTimes($a);
        return 'https://' . $where . '/calendar/0/deeplink/compose?' . http_build_query([
            'path' => '/calendar/action/compose', 'rru' => 'addevent', 'subject' => self::eventTitle($a),
            'startdt' => gmdate('Y-m-d\TH:i:s\Z', $s), 'enddt' => gmdate('Y-m-d\TH:i:s\Z', $e), 'body' => (string) ($a['notes'] ?? ''),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function googleUrl(array $a): string
    {
        [$s, $e] = self::eventTimes($a);
        return 'https://calendar.google.com/calendar/render?' . http_build_query([
            'action' => 'TEMPLATE', 'text' => self::eventTitle($a), 'dates' => gmdate('Ymd\THis\Z', $s) . '/' . gmdate('Ymd\THis\Z', $e), 'details' => (string) ($a['notes'] ?? ''),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Um evento .ics da atividade (Outlook, Apple Calendar, Google), com o contato como convidado quando há e-mail. */
    public static function icsOne(array $a): string
    {
        global $DB;
        [$s, $e] = self::eventTimes($a);
        $conv = $DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['id' => $a['plugin_crm_conversas_id']]])->current() ?: [];
        $l = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Oakmont//CRM GLPI//PT', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'BEGIN:VEVENT', 'UID:atv' . $a['id'] . '@crm-glpi', 'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'DTSTART:' . gmdate('Ymd\THis\Z', $s), 'DTEND:' . gmdate('Ymd\THis\Z', $e), 'SUMMARY:' . self::esc(self::eventTitle($a) . ($conv ? ' · ' . Conversa::title($conv) : '')),
            'DESCRIPTION:' . self::esc((string) $a['notes']), 'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:Atividade do CRM', 'TRIGGER:-PT15M', 'END:VALARM'];
        if (!empty($conv['email'])) {
            $l[] = 'ATTENDEE;CN=' . self::esc(Conversa::displayName($conv)) . ':mailto:' . $conv['email'];
        }
        $l[] = 'END:VEVENT';
        $l[] = 'END:VCALENDAR';
        return implode("\r\n", $l) . "\r\n";
    }

    // ------------------------------------------------------------------ agenda (ICS)

    public static function icsToken(int $userId): string
    {
        global $DB;
        $p = Preferencia::forUser($userId);
        $row = $DB->request(['FROM' => Preferencia::getTable(), 'WHERE' => ['users_id' => $userId]])->current();
        if ($row && !empty($row['ics_token'])) {
            return $row['ics_token'];
        }
        $tok = bin2hex(random_bytes(16));
        if ($row) {
            $DB->update(Preferencia::getTable(), ['ics_token' => $tok], ['users_id' => $userId]);
        } else {
            $DB->insert(Preferencia::getTable(), ['users_id' => $userId, 'sound' => $p['sound'], 'popup' => $p['popup'], 'volume' => $p['volume'], 'ics_token' => $tok]);
        }
        return $tok;
    }

    public static function userByToken(string $token): int
    {
        global $DB;
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return 0;
        }
        $row = $DB->request(['FROM' => Preferencia::getTable(), 'WHERE' => ['ics_token' => $token]])->current();
        return $row ? (int) $row['users_id'] : 0;
    }

    public static function esc(string $s): string
    {
        return str_replace(["\\", ";", ",", "\r\n", "\n", "\r"], ["\\\\", "\;", "\\,", "\\n", "\\n", "\\n"], $s);
    }

    /** Calendário do usuário em iCalendar: atividades abertas e prazos/sessões das oportunidades dele. */
    public static function ics(int $userId): string
    {
        global $DB;
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Oakmont//CRM GLPI//PT', 'CALSCALE:GREGORIAN', 'X-WR-CALNAME:CRM · Minha agenda', 'X-WR-TIMEZONE:America/Sao_Paulo'];
        $stamp = gmdate('Ymd\THis\Z');
        $uid = fn (string $k) => $k . '@crm-glpi';
        foreach ($DB->request(['SELECT' => ['a.*', 'c.name AS c_name', 'c.company AS c_company'], 'FROM' => self::table() . ' AS a',
            'INNER JOIN' => [Conversa::getTable() . ' AS c' => ['ON' => ['c' => 'id', 'a' => 'plugin_crm_conversas_id']]],
            'WHERE' => ['a.users_id' => $userId, 'a.status' => self::OPEN], 'LIMIT' => 500]) as $a) {
            $s = strtotime((string) $a['due_at']);
            $lines = array_merge($lines, ['BEGIN:VEVENT', 'UID:' . $uid('atv' . $a['id']), 'DTSTAMP:' . $stamp, 'DTSTART:' . gmdate('Ymd\THis\Z', $s), 'DTEND:' . gmdate('Ymd\THis\Z', $s + 1800),
                'SUMMARY:' . self::esc((self::TYPES[$a['type']][0] ?? 'Atividade') . ': ' . $a['title'] . ' · ' . ($a['c_company'] ?: $a['c_name'])),
                'DESCRIPTION:' . self::esc((string) $a['notes']), 'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:Atividade do CRM', 'TRIGGER:-PT15M', 'END:VALARM', 'END:VEVENT']);
        }
        foreach ($DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['status' => Conversa::OPEN, 'users_id_attendant' => $userId], 'LIMIT' => 500]) as $c) {
            foreach (['session_date' => 'Sessão', 'deadline' => 'Prazo de resposta', 'expected_close' => 'Fechamento previsto'] as $f => $label) {
                if (!empty($c[$f])) {
                    $d = str_replace('-', '', (string) $c[$f]);
                    $lines = array_merge($lines, ['BEGIN:VEVENT', 'UID:' . $uid('op' . $c['id'] . $f), 'DTSTAMP:' . $stamp, 'DTSTART;VALUE=DATE:' . $d,
                        'SUMMARY:' . self::esc("$label · " . Conversa::title($c)), 'DESCRIPTION:' . self::esc(Conversa::code((int) $c['id']) . ' ' . (string) $c['subject']), 'END:VEVENT']);
                }
            }
        }
        $lines[] = 'END:VCALENDAR';
        return implode("\r\n", $lines) . "\r\n";
    }
}
