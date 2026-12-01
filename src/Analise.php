<?php

namespace GlpiPlugin\Crm;

/** Análise do funil: previsão por mês, conversão entre etapas, tempo por etapa, perdas por motivo e ganhos por canal e atendente. */
class Analise
{
    /** Previsão por mês de fechamento (data prevista; sem ela, o prazo/sessão ou 45 dias depois de criada). */
    public static function forecast(int $funilId = 0): array
    {
        global $DB;
        $c = Conversa::getTable();
        $etapas = Etapa::all();
        $where = ['status' => Conversa::OPEN] + Conversa::scope($c);
        if ($funilId) {
            $where['plugin_crm_funis_id'] = $funilId;
        }
        $out = [];
        $noDate = ['n' => 0, 'value' => 0.0, 'weighted' => 0.0];
        foreach ($DB->request(['FROM' => $c, 'WHERE' => $where]) as $r) {
            $prob = (int) ($etapas[(int) $r['plugin_crm_etapas_id']]['probability'] ?? 0);
            $d = $r['expected_close'] ?: ($r['session_date'] ?: null);
            $v = (float) $r['value'];
            if (!$d) {
                $noDate['n']++;
                $noDate['value'] += $v;
                $noDate['weighted'] += $v * $prob / 100;
                continue;
            }
            $m = substr((string) $d, 0, 7);
            $out[$m] ??= ['month' => $m, 'n' => 0, 'value' => 0.0, 'weighted' => 0.0];
            $out[$m]['n']++;
            $out[$m]['value'] += $v;
            $out[$m]['weighted'] += $v * $prob / 100;
        }
        ksort($out);
        return ['months' => array_values($out), 'nodate' => $noDate];
    }

    /** Conversão entre etapas: quantas oportunidades chegaram em cada etapa do funil nos últimos $dias. */
    public static function conversion(int $funilId, int $dias = 180): array
    {
        global $DB;
        $stages = array_filter(Etapa::all(), fn ($e) => (int) $e['funil'] === $funilId);
        $since = date('Y-m-d H:i:s', time() - $dias * 86400);
        $reach = [];
        foreach ($DB->request(['SELECT' => ['plugin_crm_etapas_id', 'plugin_crm_conversas_id'], 'FROM' => Historico::getTable(), 'WHERE' => ['date' => ['>=', $since]]]) as $h) {
            $reach[(int) $h['plugin_crm_etapas_id']][(int) $h['plugin_crm_conversas_id']] = 1;
        }
        $out = [];
        $first = null;
        $prev = null;
        foreach ($stages as $id => $s) {
            $n = count($reach[$id] ?? []);
            $first ??= max(1, $n);
            $out[] = ['id' => $id, 'name' => $s['name'], 'color' => $s['color'], 'n' => $n, 'of_first' => round(100 * $n / $first), 'of_prev' => $prev ? round(100 * $n / max(1, $prev)) : 100];
            $prev = $n;
        }
        $won = countElementsInTable(Conversa::getTable(), ['status' => Conversa::WON, 'plugin_crm_funis_id' => $funilId, 'date_closed' => ['>=', $since]]);
        return ['stages' => $out, 'won' => $won, 'first' => $first ?? 0];
    }

    /** Tempo médio (dias) que as oportunidades ficam em cada etapa. */
    public static function timeInStage(int $funilId): array
    {
        global $DB;
        $stages = array_filter(Etapa::all(), fn ($e) => (int) $e['funil'] === $funilId);
        $rows = [];
        foreach ($DB->request(['FROM' => Historico::getTable(), 'ORDER' => ['plugin_crm_conversas_id', 'date', 'id']]) as $h) {
            $rows[(int) $h['plugin_crm_conversas_id']][] = $h;
        }
        $sum = [];
        $cnt = [];
        foreach ($rows as $list) {
            foreach ($list as $i => $h) {
                if (!isset($list[$i + 1])) {
                    continue;
                }
                $sec = strtotime((string) $list[$i + 1]['date']) - strtotime((string) $h['date']);
                if ($sec >= 0) {
                    $e = (int) $h['plugin_crm_etapas_id'];
                    $sum[$e] = ($sum[$e] ?? 0) + $sec;
                    $cnt[$e] = ($cnt[$e] ?? 0) + 1;
                }
            }
        }
        $out = [];
        foreach ($stages as $id => $s) {
            $out[] = ['id' => $id, 'name' => $s['name'], 'color' => $s['color'], 'days' => isset($cnt[$id]) ? round($sum[$id] / $cnt[$id] / 86400, 1) : null, 'n' => $cnt[$id] ?? 0];
        }
        return $out;
    }

    public static function lostByReason(int $dias = 180): array
    {
        global $DB;
        $out = [];
        $c = Conversa::getTable();
        foreach ($DB->request(['FROM' => $c, 'WHERE' => ['status' => Conversa::LOST, 'date_closed' => ['>=', date('Y-m-d H:i:s', time() - $dias * 86400)]] + Conversa::scope($c)]) as $r) {
            $k = trim((string) $r['lost_reason']) ?: '(sem motivo)';
            $out[$k]['n'] = ($out[$k]['n'] ?? 0) + 1;
            $out[$k]['value'] = ($out[$k]['value'] ?? 0) + (float) $r['value'];
        }
        uasort($out, fn ($a, $b) => $b['n'] <=> $a['n']);
        return $out;
    }

    /** Ganhas × perdidas por canal e por atendente nos últimos $dias. */
    public static function winRate(string $by, int $dias = 180): array
    {
        global $DB;
        $c = Conversa::getTable();
        $out = [];
        foreach ($DB->request(['FROM' => $c, 'WHERE' => ['status' => [Conversa::WON, Conversa::LOST], 'date_closed' => ['>=', date('Y-m-d H:i:s', time() - $dias * 86400)]] + Conversa::scope($c)]) as $r) {
            $k = $by === 'canal' ? (Conversa::SOURCES[$r['source']] ?? 'Outros') : Conversa::attendantName((int) $r['users_id_attendant']);
            $out[$k]['won'] = ($out[$k]['won'] ?? 0) + ((int) $r['status'] === Conversa::WON ? 1 : 0);
            $out[$k]['lost'] = ($out[$k]['lost'] ?? 0) + ((int) $r['status'] === Conversa::LOST ? 1 : 0);
            $out[$k]['value'] = ($out[$k]['value'] ?? 0) + ((int) $r['status'] === Conversa::WON ? (float) $r['value'] : 0);
        }
        foreach ($out as &$o) {
            $o['rate'] = round(100 * $o['won'] / max(1, $o['won'] + $o['lost']));
        }
        unset($o);
        uasort($out, fn ($a, $b) => $b['value'] <=> $a['value']);
        return $out;
    }
}
