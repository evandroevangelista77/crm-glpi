<?php

namespace GlpiPlugin\Crm;

/** Conta (empresa ou órgão) com vários contatos; as oportunidades ficam ligadas a ela (por CNPJ ou nome). */
class Conta
{
    public static function table(): string
    {
        return Schema::T['contas'];
    }

    public static function find(int $id): ?array
    {
        global $DB;
        return $DB->request(['FROM' => self::table(), 'WHERE' => ['id' => $id]])->current() ?: null;
    }

    public static function contatos(int $contaId): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => Schema::T['contatos'], 'WHERE' => ['plugin_crm_contas_id' => $contaId], 'ORDER' => ['is_main DESC', 'name']]), false);
    }

    public static function addContato(int $contaId, array $in): int
    {
        global $DB;
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 255);
        if ($name === '') {
            throw new \RuntimeException('Informe o nome do contato.', 422);
        }
        $email = mb_strtolower(trim((string) ($in['email'] ?? '')));
        $DB->insert(Schema::T['contatos'], ['plugin_crm_contas_id' => $contaId, 'name' => $name, 'email' => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
            'phone' => preg_replace('/[^\d+() -]/', '', (string) ($in['phone'] ?? '')), 'job_title' => mb_substr((string) ($in['job_title'] ?? ''), 0, 150),
            'is_main' => empty($in['is_main']) ? 0 : 1, 'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s')]);
        return (int) $DB->insertId();
    }

    public static function oportunidades(int $contaId): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['plugin_crm_contas_id' => $contaId] + Conversa::scope(Conversa::getTable()), 'ORDER' => ['date_creation DESC']]), false);
    }

    /** Acha (ou cria) a conta e o contato da oportunidade e liga os dois. */
    public static function link(int $conversaId): void
    {
        global $DB;
        $c = $DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['id' => $conversaId]])->current();
        if (!$c) {
            return;
        }
        $name = trim((string) ($c['company'] ?: $c['name']));
        if ($name === '') {
            return;
        }
        $cnpj = Conversa::cnpjDigits((string) $c['cnpj']);
        $conta = null;
        if (strlen($cnpj) === 14) {
            $conta = $DB->request(['FROM' => self::table(), 'WHERE' => ['cnpj' => Conversa::cnpjMask($cnpj)], 'LIMIT' => 1])->current();
        }
        $conta ??= $DB->request(['FROM' => self::table(), 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
        if (!$conta) {
            $DB->insert(self::table(), ['name' => mb_substr($name, 0, 255), 'cnpj' => strlen($cnpj) === 14 ? Conversa::cnpjMask($cnpj) : null, 'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s')]);
            $contaId = (int) $DB->insertId();
        } else {
            $contaId = (int) $conta['id'];
            if (strlen($cnpj) === 14 && empty($conta['cnpj'])) {
                $DB->update(self::table(), ['cnpj' => Conversa::cnpjMask($cnpj)], ['id' => $contaId]);
            }
        }
        $email = mb_strtolower(trim((string) $c['email']));
        $ct = null;
        if ($email !== '') {
            $ct = $DB->request(['FROM' => Schema::T['contatos'], 'WHERE' => ['plugin_crm_contas_id' => $contaId, 'email' => $email], 'LIMIT' => 1])->current();
        }
        if (!$ct && trim((string) $c['name']) !== '' && $c['name'] !== $name) {
            $ct = $DB->request(['FROM' => Schema::T['contatos'], 'WHERE' => ['plugin_crm_contas_id' => $contaId, 'name' => $c['name']], 'LIMIT' => 1])->current();
        }
        $ctId = $ct ? (int) $ct['id'] : 0;
        if (!$ct && (trim((string) $c['name']) !== '')) {
            $ctId = self::addContato($contaId, ['name' => $c['name'], 'email' => $email, 'phone' => $c['numero_wa'], 'is_main' => !countElementsInTable(Schema::T['contatos'], ['plugin_crm_contas_id' => $contaId])]);
        }
        $DB->update(Conversa::getTable(), ['plugin_crm_contas_id' => $contaId, 'plugin_crm_contatos_id' => $ctId], ['id' => $conversaId]);
    }

    public static function backfill(): void
    {
        global $DB;
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => Conversa::getTable(), 'WHERE' => ['plugin_crm_contas_id' => 0]]) as $r) {
            self::link((int) $r['id']);
        }
    }

    public static function receitas(int $contaId): array
    {
        global $DB;
        $won = 0.0;
        $open = 0.0;
        foreach ($DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['plugin_crm_contas_id' => $contaId]]) as $r) {
            if ((int) $r['status'] === Conversa::WON) {
                $won += (float) $r['value'];
            } elseif ((int) $r['status'] === Conversa::OPEN) {
                $open += (float) $r['value'];
            }
        }
        return ['won' => $won, 'open' => $open];
    }

    /** Une a conta $from na conta $into (contatos e oportunidades passam para $into). */
    public static function merge(int $into, int $from): void
    {
        global $DB;
        if ($into === $from) {
            return;
        }
        $DB->update(Conversa::getTable(), ['plugin_crm_contas_id' => $into], ['plugin_crm_contas_id' => $from]);
        $DB->update(Schema::T['contatos'], ['plugin_crm_contas_id' => $into, 'is_main' => 0], ['plugin_crm_contas_id' => $from]);
        $DB->delete(self::table(), ['id' => $from]);
    }
}
