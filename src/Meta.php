<?php

namespace GlpiPlugin\Crm;

/** Metas de venda por vendedor e da equipe, e comissão sobre as vendas ganhas no mês. */
class Meta
{
    public static function table(): string
    {
        return Schema::T['metas'];
    }

    public static function period(?string $p = null): string
    {
        return preg_match('/^\d{4}-\d{2}$/', (string) $p) ? $p : date('Y-m');
    }

    public static function commissionDefault(): float
    {
        return (float) str_replace(',', '.', Settings::get('comissao_pct', '0'));
    }

    public static function save(int $userId, string $period, float $value, int $count, ?float $pct): void
    {
        global $DB;
        $period = self::period($period);
        $row = $DB->request(['FROM' => self::table(), 'WHERE' => ['users_id' => $userId, 'period' => $period]])->current();
        $data = ['target_value' => $value, 'target_count' => $count, 'commission_pct' => $pct];
        if ($row) {
            $DB->update(self::table(), $data, ['id' => $row['id']]);
        } else {
            $DB->insert(self::table(), $data + ['users_id' => $userId, 'period' => $period]);
        }
    }

    public static function get(int $userId, string $period): ?array
    {
        global $DB;
        return $DB->request(['FROM' => self::table(), 'WHERE' => ['users_id' => $userId, 'period' => self::period($period)]])->current() ?: null;
    }

    /** Vendas ganhas no mês por atendente: [uid => ['value' => R$, 'count' => n]]. */
    public static function won(string $period): array
    {
        global $DB;
        $from = $period . '-01 00:00:00';
        $to = date('Y-m-d 23:59:59', strtotime($period . '-01 +1 month -1 day'));
        $out = [];
        foreach ($DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['status' => Conversa::WON, 'date_closed' => ['>=', $from], [ 'date_closed' => ['<=', $to]]]]) as $r) {
            $u = (int) $r['users_id_attendant'];
            $out[$u]['value'] = ($out[$u]['value'] ?? 0) + (float) $r['value'];
            $out[$u]['count'] = ($out[$u]['count'] ?? 0) + 1;
        }
        return $out;
    }

    /** Linhas do mês: uma por atendente com meta ou venda, mais a da equipe (users_id 0). */
    public static function table_rows(string $period): array
    {
        global $DB;
        $period = self::period($period);
        $won = self::won($period);
        $rows = [];
        foreach ($DB->request(['FROM' => self::table(), 'WHERE' => ['period' => $period]]) as $m) {
            $rows[(int) $m['users_id']] = $m;
        }
        $out = [];
        $team = ['value' => 0.0, 'count' => 0];
        foreach (array_unique(array_merge(array_keys($rows), array_keys($won))) as $uid) {
            if ($uid === 0 && !isset($won[0])) {
                continue;
            }
            $m = $rows[$uid] ?? ['target_value' => 0, 'target_count' => 0, 'commission_pct' => null];
            $v = (float) ($won[$uid]['value'] ?? 0);
            $n = (int) ($won[$uid]['count'] ?? 0);
            $pct = $m['commission_pct'] !== null ? (float) $m['commission_pct'] : self::commissionDefault();
            $out[$uid] = ['user' => $uid, 'name' => $uid ? Conversa::attendantName($uid) : 'Sem atendente', 'target' => (float) $m['target_value'], 'target_count' => (int) $m['target_count'],
                'value' => $v, 'count' => $n, 'pct' => $pct, 'commission' => round($v * $pct / 100, 2), 'att' => $m['target_value'] > 0 ? round(100 * $v / (float) $m['target_value']) : null];
            $team['value'] += $v;
            $team['count'] += $n;
        }
        uasort($out, fn ($a, $b) => $b['value'] <=> $a['value']);
        $t = $rows[0] ?? ['target_value' => 0, 'target_count' => 0];
        return ['rows' => $out, 'team' => $team + ['target' => (float) $t['target_value'], 'target_count' => (int) $t['target_count'],
            'att' => (float) $t['target_value'] > 0 ? round(100 * $team['value'] / (float) $t['target_value']) : null], 'period' => $period];
    }
}
