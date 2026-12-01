<?php

namespace GlpiPlugin\Crm;

/** Motivos de perda cadastrados (lista fechada, para o relatório de perdas somar certo). */
class Motivo
{
    public static function all(bool $onlyActive = true): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => Schema::T['motivos'], 'WHERE' => $onlyActive ? ['is_active' => 1] : [], 'ORDER' => ['rank', 'name']]), false);
    }

    public static function names(): array
    {
        return array_column(self::all(), 'name');
    }

    public static function save(array $in): void
    {
        global $DB;
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 120);
        if ($name === '') {
            return;
        }
        $data = ['name' => $name, 'is_active' => empty($in['is_active']) ? 0 : 1, 'rank' => (int) ($in['rank'] ?? 0)];
        if (!empty($in['id'])) {
            $DB->update(Schema::T['motivos'], $data, ['id' => (int) $in['id']]);
        } else {
            $DB->insert(Schema::T['motivos'], $data);
        }
    }
}
