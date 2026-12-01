<?php

/**
 * Página pública de aceite da proposta (sem login): o token do endereço identifica a proposta.
 * O cliente vê os itens e o total e aceita ou recusa informando o nome.
 */

use GlpiPlugin\Crm\Conversa;
use GlpiPlugin\Crm\Item;
use GlpiPlugin\Crm\Menu;
use GlpiPlugin\Crm\Proposta;

global $DB;
$p = Proposta::byToken((string) ($_GET['t'] ?? $_POST['t'] ?? ''));
$msg = '';
$ok = false;
if ($p && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        Proposta::respond($p, (string) ($_POST['acao'] ?? ''), (string) ($_POST['nome'] ?? ''), (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $p = Proposta::byToken($p['token']);
        $ok = true;
        $msg = $p['status'] === 'aceita' ? 'Proposta aceita. Obrigado! Nossa equipe entrará em contato.' : 'Resposta registrada. Obrigado pelo retorno.';
    } catch (RuntimeException $e) {
        $msg = $e->getMessage();
    }
}
header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex');
$e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
echo "<!doctype html><html lang='pt-BR'><head><meta charset='utf-8'><meta name='viewport' content='width=device-width,initial-scale=1'><meta name='robots' content='noindex'><title>Proposta comercial</title>"
    . "<style>body{margin:0;font:16px/1.5 -apple-system,Segoe UI,Roboto,sans-serif;background:#f1f5f9;color:#0f172a}.w{max-width:720px;margin:2rem auto;padding:0 1rem}.c{background:#fff;border-radius:14px;padding:1.5rem;box-shadow:0 4px 20px rgba(15,23,42,.08);margin-bottom:1rem}"
    . "h1{font-size:1.4rem;margin:0 0 .2rem}.m{color:#64748b;font-size:.9rem}table{width:100%;border-collapse:collapse;margin:1rem 0}th,td{padding:.5rem;border-bottom:1px solid #e2e8f0;text-align:left;font-size:.92rem}th:nth-child(n+3),td:nth-child(n+3){text-align:right}"
    . ".t{font-size:1.3rem;font-weight:800;text-align:right}input{width:100%;padding:.7rem;border:1px solid #cbd5e1;border-radius:8px;font-size:1rem;box-sizing:border-box}button{padding:.8rem 1.4rem;border:0;border-radius:8px;font-size:1rem;font-weight:700;cursor:pointer}"
    . ".ok{background:#16a34a;color:#fff}.no{background:#fee2e2;color:#991b1b}.b{padding:.8rem 1rem;border-radius:8px;margin-bottom:1rem}.g{background:#dcfce7;color:#166534}.r{background:#fee2e2;color:#991b1b}.y{background:#fef9c3;color:#854d0e}</style></head><body><div class='w'>";
if (!$p) {
    echo "<div class='c'><h1>Proposta não encontrada</h1><p class='m'>O endereço está incompleto ou a proposta foi removida. Peça um novo link ao seu contato.</p></div></div></body></html>";
    return;
}
$c = new Conversa();
$c->getFromDB((int) $p['plugin_crm_conversas_id']);
$items = Item::forConversa($c->getID());
echo "<div class='c'><h1>Proposta " . $e(Conversa::code($c->getID()) . '-v' . $p['version']) . "</h1><div class='m'>Para " . $e(Conversa::title($c->fields)) . " · válida até " . $e(date('d/m/Y', strtotime((string) $p['valid_until']))) . "</div>";
if ($msg) {
    echo "<div class='b " . ($ok ? 'g' : 'r') . "' style='margin-top:1rem'>" . $e($msg) . "</div>";
}
if ($p['status'] === 'aceita') {
    echo "<div class='b g' style='margin-top:1rem'>Aceita por <b>" . $e($p['accepted_by']) . "</b> em " . $e(date('d/m/Y H:i', strtotime((string) $p['accepted_at']))) . ".</div>";
} elseif ($p['status'] === 'recusada') {
    echo "<div class='b r' style='margin-top:1rem'>Recusada por " . $e($p['accepted_by']) . ".</div>";
} elseif ($p['valid_until'] && $p['valid_until'] < date('Y-m-d')) {
    echo "<div class='b y' style='margin-top:1rem'>Esta proposta expirou. Peça uma nova ao seu contato.</div>";
}
echo "<table><thead><tr><th>Item</th><th>Descrição</th><th>Qtd.</th><th>Total (R$)</th></tr></thead><tbody>";
if ($items) {
    foreach ($items as $i) {
        echo "<tr><td>" . $e($i['sku'] ?: '—') . "</td><td>" . $e($i['description']) . "</td><td>" . $e(rtrim(rtrim(number_format((float) $i['quantity'], 2, ',', '.'), '0'), ',')) . "</td><td>" . number_format((float) $i['quantity'] * (float) $i['unit_price'], 2, ',', '.') . "</td></tr>";
    }
} else {
    echo "<tr><td>—</td><td>" . $e($c->fields['subject'] ?: 'Fornecimento conforme escopo') . "</td><td>1</td><td>" . number_format((float) $p['total'], 2, ',', '.') . "</td></tr>";
}
echo "</tbody></table><div class='t'>Total: R$ " . number_format((float) $p['total'], 2, ',', '.') . "</div></div>";
if (!in_array($p['status'], ['aceita', 'recusada'], true) && (!$p['valid_until'] || $p['valid_until'] >= date('Y-m-d'))) {
    echo "<div class='c'><form method='post'><input type='hidden' name='t' value='" . $e($p['token']) . "'><label class='m'>Seu nome completo (assina o aceite)</label><input name='nome' required maxlength='120' autocomplete='name' style='margin:.4rem 0 1rem'>"
        . "<div style='display:flex;gap:.6rem;flex-wrap:wrap'><button class='ok' name='acao' value='aceitar'>Aceitar proposta</button><button class='no' name='acao' value='recusar' formnovalidate onclick=\"return confirm('Recusar esta proposta?')\">Recusar</button></div>"
        . "<p class='m' style='margin-bottom:0'>Ao aceitar, seu nome, data, hora e endereço de IP ficam registrados.</p></form></div>";
}
echo "</div></body></html>";
