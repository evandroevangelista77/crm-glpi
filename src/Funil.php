<?php

namespace GlpiPlugin\Crm;

/** Funis de venda: cada funil tem as próprias etapas (Vendas, Renovação, Pós-venda...). */
class Funil
{
    public static function table(): string
    {
        return Schema::T['funis'];
    }

    public static function all(bool $onlyActive = true): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::table(), 'WHERE' => $onlyActive ? ['is_active' => 1] : [], 'ORDER' => ['rank', 'id']]), false);
    }

    public static function default(): int
    {
        $all = self::all();
        return $all ? (int) $all[0]['id'] : 0;
    }

    public static function name(int $id): string
    {
        foreach (self::all(false) as $f) {
            if ((int) $f['id'] === $id) {
                return $f['name'];
            }
        }
        return '—';
    }

    /** Primeira etapa que vale para o tipo de cliente dentro do funil. */
    public static function firstStage(int $funilId, string $clientType = 'privado'): int
    {
        $stages = Etapa::forClient($clientType, $funilId ?: self::default());
        return (int) (array_key_first($stages) ?: Etapa::first());
    }

    public static function save(string $name, int $id = 0, bool $active = true): int
    {
        global $DB;
        $name = mb_substr(trim($name), 0, 120);
        if ($name === '') {
            throw new \RuntimeException('Informe o nome do funil.', 422);
        }
        if ($id) {
            $DB->update(self::table(), ['name' => $name, 'is_active' => $active ? 1 : 0], ['id' => $id]);
            return $id;
        }
        $DB->insert(self::table(), ['name' => $name, 'is_active' => 1, 'rank' => (int) countElementsInTable(self::table()) * 10 + 10]);
        return (int) $DB->insertId();
    }

    /** Funis prontos além do de vendas (a primeira vez). */
    public static function seedExtra(): void
    {
        global $DB;
        if (countElementsInTable(self::table()) > 1) {
            return;
        }
        $defs = [
            'Renovação' => [['Mapear contrato', 'prevenda', 20], ['Proposta de renovação', 'negociacao', 55], ['Negociação', 'negociacao', 75], ['Fechamento', 'fechamento', 90]],
            'Pós-venda' => [['Implantação', 'posvenda', 100], ['Acompanhamento', 'posvenda', 100], ['Expansão (upsell)', 'negociacao', 40]],
        ];
        $rank = 100;
        foreach ($defs as $name => $stages) {
            $fid = self::save($name);
            foreach ($stages as [$sn, $kind, $prob]) {
                $DB->insert(Etapa::getTable(), ['name' => $sn, 'rank' => $rank += 10, 'is_active' => 1, 'kind' => $kind, 'probability' => $prob, 'scope' => 'all', 'plugin_crm_funis_id' => $fid]);
            }
        }
        Etapa::forget();
    }
}
