<?php

namespace GlpiPlugin\Crm;

/** Distribuição automática (roleta) de oportunidades novas entre os atendentes escolhidos. */
class Roleta
{
    public static function enabled(): bool
    {
        return Settings::get('roleta_on', '0') === '1';
    }

    /** Atendentes da roleta (ids). */
    public static function pool(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', Settings::get('roleta_users', '')))));
    }

    public static function mode(): string
    {
        return Settings::get('roleta_mode', 'round') === 'load' ? 'load' : 'round';
    }

    /** Próximo atendente, ou 0 se a roleta não tem ninguém. */
    public static function pick(): int
    {
        global $DB;
        $pool = self::pool();
        if (!$pool) {
            return 0;
        }
        if (self::mode() === 'load') {
            $best = 0;
            $bestN = PHP_INT_MAX;
            foreach ($pool as $uid) {
                $n = countElementsInTable(Conversa::getTable(), ['status' => Conversa::OPEN, 'users_id_attendant' => $uid]);
                if ($n < $bestN) {
                    $best = $uid;
                    $bestN = $n;
                }
            }
            return $best;
        }
        $last = (int) Settings::get('roleta_last', '0');
        $idx = array_search($last, $pool, true);
        $next = $pool[$idx === false ? 0 : ($idx + 1) % count($pool)];
        Settings::set(['roleta_last' => (string) $next]);
        return $next;
    }

    /** Atribui a oportunidade nova (sem atendente) pela roleta, se ela estiver ligada. */
    public static function assignNew(int $conversaId): void
    {
        global $DB;
        if (!self::enabled()) {
            return;
        }
        $row = $DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['id' => $conversaId]])->current();
        if (!$row || (int) $row['users_id_attendant']) {
            return;
        }
        $uid = self::pick();
        if ($uid) {
            $c = new Conversa();
            $c->getFromDB($conversaId);
            $c->assign($uid);
        }
    }
}
