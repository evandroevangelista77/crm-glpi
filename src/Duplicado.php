<?php

namespace GlpiPlugin\Crm;

/** Oportunidades duplicadas (mesmo CNPJ, e-mail ou telefone) e a fusão de uma na outra. */
class Duplicado
{
    /** Grupos com 2+ oportunidades: [['key' => rótulo, 'items' => [linhas]]]. */
    public static function groups(): array
    {
        global $DB;
        $c = Conversa::getTable();
        $by = ['cnpj' => [], 'email' => [], 'phone' => []];
        foreach ($DB->request(['FROM' => $c, 'WHERE' => Conversa::scope($c), 'LIMIT' => 5000]) as $r) {
            $d = Conversa::cnpjDigits((string) $r['cnpj']);
            if (strlen($d) === 14) {
                $by['cnpj'][$d][] = $r;
            }
            $e = mb_strtolower(trim((string) $r['email']));
            if ($e !== '') {
                $by['email'][$e][] = $r;
            }
            $p = preg_replace('/\D+/', '', (string) $r['numero_wa']);
            if (strlen($p) >= 10) {
                $by['phone'][$p][] = $r;
            }
        }
        $labels = ['cnpj' => 'CNPJ', 'email' => 'E-mail', 'phone' => 'Telefone'];
        $out = [];
        $seen = [];
        foreach ($by as $kind => $groups) {
            foreach ($groups as $key => $items) {
                if (count($items) < 2) {
                    continue;
                }
                $ids = array_map(fn ($r) => (int) $r['id'], $items);
                sort($ids);
                $sig = implode(',', $ids);
                if (isset($seen[$sig])) {
                    continue;
                }
                $seen[$sig] = 1;
                $out[] = ['key' => $labels[$kind] . ': ' . ($kind === 'cnpj' ? Conversa::cnpjMask($key) : $key), 'items' => $items];
            }
        }
        return $out;
    }

    /** Junta $drop em $keep: mensagens, documentos, atas, itens, atividades, histórico, etiquetas e propostas passam para $keep. */
    public static function merge(int $keep, int $drop): void
    {
        global $DB;
        if ($keep === $drop) {
            return;
        }
        $k = new Conversa();
        $d = new Conversa();
        if (!$k->getFromDB($keep) || !$d->getFromDB($drop)) {
            throw new \RuntimeException('Oportunidade não encontrada.', 404);
        }
        foreach ([Mensagem::getTable(), Documento::getTable(), Ata::getTable(), Item::getTable(), Historico::getTable(), Atividade::table(), Proposta::table(), Alerta::getTable()] as $t) {
            $DB->update($t, ['plugin_crm_conversas_id' => $keep], ['plugin_crm_conversas_id' => $drop]);
        }
        foreach (Etiqueta::forConversa($drop) as $e) {
            Etiqueta::attach($keep, (int) $e['id']);
        }
        $DB->delete(Schema::T['conv_etiquetas'], ['plugin_crm_conversas_id' => $drop]);
        $DB->delete(Schema::T['campo_valores'], ['plugin_crm_conversas_id' => $drop]);
        $fill = [];
        foreach (['company', 'cnpj', 'email', 'numero_wa', 'subject', 'edital_number'] as $f) {
            if (trim((string) $k->fields[$f]) === '' && trim((string) $d->fields[$f]) !== '') {
                $fill[$f] = $d->fields[$f];
            }
        }
        $fill['notes'] = trim((string) $k->fields['notes'] . "\n[Mesclado de " . Conversa::code($drop) . "] " . (string) $d->fields['notes']);
        if (!(int) $k->fields['ciclo_id'] && (int) $d->fields['ciclo_id']) {
            $fill['ciclo_id'] = (int) $d->fields['ciclo_id'];
        }
        $k->update(['id' => $keep] + $fill);
        $DB->delete(Conversa::getTable(), ['id' => $drop]);
        Item::syncValue($keep);
        Conta::link($keep);
    }
}
