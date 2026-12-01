<?php

namespace GlpiPlugin\Crm;

/** Campos personalizados da oportunidade (texto, número, data, lista, sim/não). */
class Campo
{
    public const TYPES = ['texto' => 'Texto', 'numero' => 'Número', 'data' => 'Data', 'lista' => 'Lista de opções', 'sim_nao' => 'Sim / Não'];

    public static function all(bool $onlyActive = true): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => Schema::T['campos'], 'WHERE' => $onlyActive ? ['is_active' => 1] : [], 'ORDER' => ['rank', 'id']]), false);
    }

    public static function save(array $in): int
    {
        global $DB;
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 120);
        if ($name === '') {
            throw new \RuntimeException('Informe o nome do campo.', 422);
        }
        $data = ['name' => $name, 'type' => isset(self::TYPES[$in['type'] ?? '']) ? $in['type'] : 'texto', 'options' => (string) ($in['options'] ?? ''),
            'is_required' => empty($in['is_required']) ? 0 : 1, 'is_active' => empty($in['is_active']) ? 0 : 1, 'rank' => (int) ($in['rank'] ?? 0)];
        if (!empty($in['id'])) {
            $DB->update(Schema::T['campos'], $data, ['id' => (int) $in['id']]);
            return (int) $in['id'];
        }
        $DB->insert(Schema::T['campos'], $data);
        return (int) $DB->insertId();
    }

    public static function values(int $conversaId): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['FROM' => Schema::T['campo_valores'], 'WHERE' => ['plugin_crm_conversas_id' => $conversaId]]) as $r) {
            $out[(int) $r['plugin_crm_campos_id']] = (string) $r['value'];
        }
        return $out;
    }

    /** Grava os valores enviados em $in['campo'][id]. */
    public static function saveValues(int $conversaId, array $in): void
    {
        global $DB;
        foreach (self::all() as $c) {
            if (!array_key_exists($c['id'], $in)) {
                continue;
            }
            $v = trim((string) $in[$c['id']]);
            $DB->delete(Schema::T['campo_valores'], ['plugin_crm_conversas_id' => $conversaId, 'plugin_crm_campos_id' => $c['id']]);
            if ($v !== '') {
                $DB->insert(Schema::T['campo_valores'], ['plugin_crm_conversas_id' => $conversaId, 'plugin_crm_campos_id' => $c['id'], 'value' => mb_substr($v, 0, 2000)]);
            }
        }
    }

    public static function input(array $c, string $value): string
    {
        $e = [Menu::class, 'e'];
        $n = 'campo[' . (int) $c['id'] . ']';
        return match ($c['type']) {
            'numero'  => "<input class='form-control' type='number' step='any' name='$n' value='" . $e($value) . "'>",
            'data'    => "<input class='form-control' type='date' name='$n' value='" . $e($value) . "'>",
            'sim_nao' => "<select class='form-select' name='$n'><option value=''>—</option><option value='Sim'" . ($value === 'Sim' ? ' selected' : '') . ">Sim</option><option value='Não'" . ($value === 'Não' ? ' selected' : '') . ">Não</option></select>",
            'lista'   => "<select class='form-select' name='$n'><option value=''>—</option>" . implode('', array_map(fn ($o) => "<option" . ($value === trim($o) ? ' selected' : '') . ">" . $e(trim($o)) . "</option>", array_filter(explode("\n", (string) $c['options'])))) . "</select>",
            default   => "<input class='form-control' name='$n' value='" . $e($value) . "'>",
        };
    }
}
