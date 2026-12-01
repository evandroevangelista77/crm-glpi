<?php

namespace GlpiPlugin\Crm;

use RuntimeException;

/**
 * Item da proposta (SKU) de uma oportunidade. Com o plugin Catálogo de SKUs ativo, o SKU vem do cadastro-mestre: o código é conferido
 * (existe? está vendável?) e descrição e unidade são preenchidas. Sem o catálogo, o item é um texto livre com preço.
 * O valor da oportunidade passa a ser a soma dos itens, e os itens seguem para o contrato no Customer 360 quando a venda é ganha.
 */
class Item extends Base
{
    public static function getTypeName($nb = 0)
    {
        return $nb > 1 ? 'Itens da proposta' : 'Item da proposta';
    }

    public static function getIcon()
    {
        return 'ti ti-barcode';
    }

    public static function catalog(): bool
    {
        return \Plugin::isPluginActive('skus') && class_exists('GlpiPlugin\\Skus\\Api') && \GlpiPlugin\Skus\Api::available();
    }

    public static function forConversa(int $id): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::getTable(), 'WHERE' => ['plugin_crm_conversas_id' => $id], 'ORDER' => 'id']), false);
    }

    public static function total(int $id): float
    {
        $t = 0.0;
        foreach (self::forConversa($id) as $i) {
            $t += (float) $i['quantity'] * (float) $i['unit_price'];
        }
        return round($t, 2);
    }

    /** Selo com o status do SKU (HTML) para a linha do item. */
    public static function badge(string $code): string
    {
        if (!self::catalog() || trim($code) === '') {
            return '';
        }
        $s = \GlpiPlugin\Skus\Api::resolve($code);
        if (!$s) {
            return " <span class='badge bg-orange-lt'>fora do catálogo</span>";
        }
        $st = \GlpiPlugin\Skus\Sku::STATUSES[$s['status']] ?? ['—', '#64748b'];
        return " <span class='badge' style='background:" . htmlspecialchars($st[1], ENT_QUOTES) . ";color:#fff'>" . htmlspecialchars($st[0], ENT_QUOTES) . '</span>';
    }

    /** Adiciona um item. Devolve o id. $opp = campos da oportunidade (a renovação aceita SKU em descontinuação). */
    public static function addTo(array $opp, array $in): int
    {
        global $DB;
        $conv = (int) $opp['id'];
        $code = strtoupper(trim((string) ($in['sku'] ?? '')));
        $desc = mb_substr(trim((string) ($in['description'] ?? '')), 0, 255);
        $unit = mb_substr(trim((string) ($in['unit'] ?? '')), 0, 40);
        $qty = max(0.0, (float) str_replace(',', '.', (string) ($in['quantity'] ?? '1')));
        $price = Conversa::parseMoney((string) ($in['unit_price'] ?? '0'));
        if ($qty <= 0) {
            throw new RuntimeException('Informe a quantidade do item.', 422);
        }
        if (self::catalog() && $code !== '') {
            $api = \GlpiPlugin\Skus\Api::class;
            $chk = $api::check($code, ($opp['contract_type'] ?? 'novo') === 'renovacao');
            if (!$chk['ok']) {
                throw new RuntimeException($chk['message'], 422);
            }
            $sku = $chk['sku'];
            $code = $sku['code']; // código legado do de-para vira o SKU Oakmont
            $desc = $desc !== '' ? $desc : (string) $sku['description'];
            $unit = $unit !== '' ? $unit : (string) $sku['unit'];
        } elseif ($code !== '' && !self::catalog() && mb_strlen($code) > 17) {
            $code = mb_substr($code, 0, 17);
        }
        if ($desc === '') {
            throw new RuntimeException('Informe o SKU do catálogo ou a descrição do item.', 422);
        }
        $DB->insert(self::getTable(), ['plugin_crm_conversas_id' => $conv, 'sku' => $code !== '' ? $code : null, 'description' => $desc, 'quantity' => $qty, 'unit' => $unit,
            'unit_price' => $price, 'date_creation' => date('Y-m-d H:i:s')]);
        $id = (int) $DB->insertId();
        self::syncValue($conv);
        return $id;
    }

    public static function remove(int $conv, int $item): void
    {
        global $DB;
        $DB->delete(self::getTable(), ['id' => $item, 'plugin_crm_conversas_id' => $conv]);
        self::syncValue($conv);
    }

    /** Com itens, o valor da oportunidade é a soma deles. */
    public static function syncValue(int $conv): void
    {
        global $DB;
        if (countElementsInTable(self::getTable(), ['plugin_crm_conversas_id' => $conv])) {
            $DB->update(Conversa::getTable(), ['value' => self::total($conv), 'date_mod' => date('Y-m-d H:i:s')], ['id' => $conv]);
        }
    }

    /** Itens cujo SKU deixou de poder ser vendido (status mudou depois de colocado na proposta). */
    public static function problems(int $conv, array $opp): array
    {
        if (!self::catalog()) {
            return [];
        }
        $out = [];
        foreach (self::forConversa($conv) as $i) {
            if ((string) $i['sku'] === '') {
                continue;
            }
            $chk = \GlpiPlugin\Skus\Api::check((string) $i['sku'], ($opp['contract_type'] ?? 'novo') === 'renovacao');
            if (!$chk['ok']) {
                $out[] = $chk['message'];
            }
        }
        return $out;
    }

    /** Copia os itens de um contrato do Customer 360 (renovação): o preço unitário é o valor do item dividido pela quantidade. */
    public static function copyFromContract(int $conv, array $items): int
    {
        global $DB;
        $n = 0;
        foreach ($items as $i) {
            $qty = max(1.0, (float) $i['quantity']);
            $DB->insert(self::getTable(), ['plugin_crm_conversas_id' => $conv, 'sku' => ($i['sku'] ?? '') !== '' ? mb_substr((string) $i['sku'], 0, 17) : null,
                'description' => mb_substr((string) ($i['solution'] ?: $i['sku'] ?: 'Item'), 0, 255), 'quantity' => $qty, 'unit' => mb_substr((string) ($i['unit'] ?? ''), 0, 40),
                'unit_price' => round((float) $i['value'] / $qty, 2), 'date_creation' => date('Y-m-d H:i:s')]);
            $n++;
        }
        return $n;
    }
}
