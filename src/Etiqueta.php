<?php

namespace GlpiPlugin\Crm;

/** Etiquetas coloridas nas oportunidades (filtro e cartão do funil). */
class Etiqueta
{
    public static function all(): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => Schema::T['etiquetas'], 'ORDER' => ['name']]), false);
    }

    public static function save(string $name, string $color = '#3b82f6', int $id = 0): int
    {
        global $DB;
        $name = mb_substr(trim($name), 0, 60);
        if ($name === '') {
            throw new \RuntimeException('Informe o nome da etiqueta.', 422);
        }
        $color = preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : '#3b82f6';
        if ($id) {
            $DB->update(Schema::T['etiquetas'], ['name' => $name, 'color' => $color], ['id' => $id]);
            return $id;
        }
        $row = $DB->request(['FROM' => Schema::T['etiquetas'], 'WHERE' => ['name' => $name]])->current();
        if ($row) {
            return (int) $row['id'];
        }
        $DB->insert(Schema::T['etiquetas'], ['name' => $name, 'color' => $color]);
        return (int) $DB->insertId();
    }

    public static function remove(int $id): void
    {
        global $DB;
        $DB->delete(Schema::T['conv_etiquetas'], ['plugin_crm_etiquetas_id' => $id]);
        $DB->delete(Schema::T['etiquetas'], ['id' => $id]);
    }

    public static function attach(int $conversaId, int $etiquetaId): void
    {
        global $DB;
        if ($etiquetaId && !countElementsInTable(Schema::T['conv_etiquetas'], ['plugin_crm_conversas_id' => $conversaId, 'plugin_crm_etiquetas_id' => $etiquetaId])) {
            $DB->insert(Schema::T['conv_etiquetas'], ['plugin_crm_conversas_id' => $conversaId, 'plugin_crm_etiquetas_id' => $etiquetaId]);
        }
    }

    public static function detach(int $conversaId, int $etiquetaId): void
    {
        global $DB;
        $DB->delete(Schema::T['conv_etiquetas'], ['plugin_crm_conversas_id' => $conversaId, 'plugin_crm_etiquetas_id' => $etiquetaId]);
    }

    /** Etiquetas de uma oportunidade: [[id, name, color]]. */
    public static function forConversa(int $conversaId): array
    {
        global $DB;
        return iterator_to_array($DB->request(['SELECT' => ['e.id', 'e.name', 'e.color'], 'FROM' => Schema::T['conv_etiquetas'] . ' AS x',
            'INNER JOIN' => [Schema::T['etiquetas'] . ' AS e' => ['ON' => ['e' => 'id', 'x' => 'plugin_crm_etiquetas_id']]], 'WHERE' => ['x.plugin_crm_conversas_id' => $conversaId], 'ORDER' => ['e.name']]), false);
    }

    /** Mapa conversa → etiquetas, para o funil. */
    public static function map(): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['SELECT' => ['x.plugin_crm_conversas_id AS cid', 'e.id', 'e.name', 'e.color'], 'FROM' => Schema::T['conv_etiquetas'] . ' AS x',
            'INNER JOIN' => [Schema::T['etiquetas'] . ' AS e' => ['ON' => ['e' => 'id', 'x' => 'plugin_crm_etiquetas_id']]]]) as $r) {
            $out[(int) $r['cid']][] = ['id' => (int) $r['id'], 'name' => $r['name'], 'color' => $r['color']];
        }
        return $out;
    }
}
