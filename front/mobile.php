<?php

/**
 * CRM no celular (aplicativo instalável): atividades de hoje, minhas oportunidades com ligar/WhatsApp,
 * concluir/adiar atividade e criar atividade rápida. Página própria, leve, sem o menu do GLPI.
 */

use GlpiPlugin\Crm\Atividade;
use GlpiPlugin\Crm\Conversa;
use GlpiPlugin\Crm\Etapa;
use GlpiPlugin\Crm\Menu;

Session::checkLoginUser();
if (!Conversa::canView()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
global $DB;
$me = (int) Session::getLoginUserID();
$e = [Menu::class, 'e'];
$open = Atividade::listing(['status' => Atividade::OPEN, 'user' => $me, 'limit' => 80]);
$c = Conversa::getTable();
$opps = iterator_to_array($DB->request(['FROM' => $c, 'WHERE' => ['status' => Conversa::OPEN, 'users_id_attendant' => $me], 'ORDER' => ['last_message_at DESC'], 'LIMIT' => 60]), false);
$next = Atividade::nextMap(array_column($opps, 'id'));
$base = Menu::url('');
header('Content-Type: text/html; charset=UTF-8');
echo "<!doctype html><html lang='pt-BR'><head><meta charset='utf-8'><meta name='viewport' content='width=device-width,initial-scale=1,viewport-fit=cover'><meta name='theme-color' content='#0f172a'>"
    . "<link rel='manifest' href='" . $e($base . '/manifest.json') . "'><link rel='icon' href='" . $e($base . '/img/crm.svg') . "'><title>CRM</title>"
    . "<style>*{box-sizing:border-box}body{margin:0;font:16px/1.4 -apple-system,Segoe UI,Roboto,sans-serif;background:#0b1220;color:#e2e8f0;padding-bottom:5rem}header{position:sticky;top:0;background:#0f172a;padding:.8rem 1rem;display:flex;align-items:center;gap:.6rem;border-bottom:1px solid #1e293b;z-index:5}"
    . "h1{font-size:1.1rem;margin:0;flex:1}.tabs{display:flex;background:#0f172a;border-bottom:1px solid #1e293b}.tabs a{flex:1;text-align:center;padding:.7rem;color:#94a3b8;text-decoration:none;font-weight:600;border-bottom:3px solid transparent}.tabs a.on{color:#fff;border-color:#22c55e}"
    . ".c{margin:.7rem;padding:.8rem;background:#111c33;border:1px solid #1e293b;border-radius:12px}.m{color:#94a3b8;font-size:.85rem}.late{color:#f87171;font-weight:700}.row{display:flex;gap:.5rem;align-items:center}.g{flex:1;min-width:0}"
    . "button,.b{border:0;border-radius:10px;padding:.7rem .9rem;font-size:1rem;font-weight:700;color:#fff;background:#2563eb;text-decoration:none;display:inline-block}.ok{background:#16a34a}.wa{background:#15803d}.ph{background:#0ea5e9}.gr{background:#334155}"
    . "input,select,textarea{width:100%;padding:.7rem;border-radius:10px;border:1px solid #334155;background:#0b1220;color:#fff;font-size:1rem;margin:.25rem 0 .6rem}.fab{position:fixed;right:1rem;bottom:1rem;border-radius:99px;padding:1rem 1.2rem;box-shadow:0 6px 20px rgba(0,0,0,.5)}.pill{font-size:.72rem;padding:.1rem .5rem;border-radius:99px;background:#1e3a8a}"
    . "dialog{border:0;border-radius:14px;background:#111c33;color:#e2e8f0;width:calc(100% - 2rem);max-width:520px}</style></head><body>"
    . "<header><img src='" . $e($base . '/img/crm.svg') . "' width='28' height='28' alt=''><h1>CRM · " . $e(getUserName($me)) . "</h1><a class='b gr' href='" . $e(Menu::page('/front/funil.php')) . "'>Versão completa</a></header>"
    . "<div class='tabs'><a href='#hoje' class='on' data-tab='hoje'>Atividades <span class='pill'>" . count($open) . "</span></a><a href='#opps' data-tab='opps'>Oportunidades <span class='pill'>" . count($opps) . "</span></a></div>";
echo "<section id='hoje'>";
foreach ($open as $a) {
    $late = Atividade::isLate($a);
    $wa = preg_replace('/\D+/', '', (string) $a['c_wa']);
    echo "<div class='c' data-act='" . (int) $a['id'] . "'><div class='row'><div class='g'><b>" . $e($a['title']) . "</b><div class='m'>" . $e($a['c_company'] ?: $a['c_name']) . " · " . $e(Atividade::TYPES[$a['type']][0] ?? '') . "</div><div class='" . ($late ? 'late' : 'm') . "'>" . $e(date('d/m H:i', strtotime((string) $a['due_at']))) . ($late ? ' · atrasada' : '') . "</div></div></div>"
        . "<div class='row' style='margin-top:.6rem'><button class='ok' data-do='act_done'>✓ Concluir</button><button class='gr' data-do='act_snooze'>+1 dia</button>"
        . ($wa ? "<a class='b wa' href='https://wa.me/$wa'>WhatsApp</a><a class='b ph' href='tel:+$wa'>Ligar</a>" : '') . "</div></div>";
}
if (!$open) {
    echo "<div class='c m' style='text-align:center'>Nenhuma atividade aberta. 🎉</div>";
}
echo "</section><section id='opps' hidden>";
foreach ($opps as $o) {
    $n = $next[(int) $o['id']] ?? null;
    $wa = preg_replace('/\D+/', '', (string) $o['numero_wa']);
    echo "<div class='c'><div class='row'><div class='g'><b>" . $e(Conversa::title($o)) . "</b><div class='m'>" . $e(Conversa::code((int) $o['id'])) . " · " . $e(Etapa::all()[(int) $o['plugin_crm_etapas_id']]['name'] ?? '') . " · " . $e(Conversa::money((float) $o['value'])) . "</div>"
        . "<div class='" . ($n ? (Atividade::isLate($n) ? 'late' : 'm') : 'late') . "'>" . ($n ? 'Próxima: ' . $e($n['title']) . ' · ' . $e(date('d/m H:i', strtotime((string) $n['due_at']))) : 'Sem próxima ação') . "</div></div></div>"
        . "<div class='row' style='margin-top:.6rem'><a class='b' href='" . $e(Menu::page('/front/oportunidade.php?id=' . (int) $o['id'])) . "'>Abrir</a><button class='gr' data-new='" . (int) $o['id'] . "'>+ Atividade</button>"
        . ($wa ? "<a class='b wa' href='https://wa.me/$wa'>WhatsApp</a>" : '') . "</div></div>";
}
echo "</section><dialog id='dlg'><form method='dialog' id='f'><b>Nova atividade</b><input type='hidden' id='f-id'><label class='m'>O que fazer</label><input id='f-title' required placeholder='Ex.: Ligar para fechar'>"
    . "<label class='m'>Quando</label><input id='f-due' type='datetime-local' value='" . date('Y-m-d\TH:i', time() + 3600) . "'><label class='m'>Tipo</label><select id='f-type'>"
    . implode('', array_map(fn ($k, $v) => "<option value='$k'>" . $e($v[0]) . '</option>', array_keys(Atividade::TYPES), Atividade::TYPES)) . "</select><div class='row'><button class='ok' value='ok'>Salvar</button><button class='gr' value='cancel'>Cancelar</button></div></form></dialog>";
echo "<script>(()=>{const ajax=" . json_encode(Menu::url('/front/ajax.php')) . ";const post=async(p)=>{const r=await fetch(ajax,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify(p)});const o=await r.json();if(!r.ok||o.ok===false)throw new Error(o.error||'Erro');return o};"
    . "document.querySelectorAll('[data-tab]').forEach(a=>a.addEventListener('click',ev=>{ev.preventDefault();document.querySelectorAll('[data-tab]').forEach(x=>x.classList.toggle('on',x===a));document.getElementById('hoje').hidden=a.dataset.tab!=='hoje';document.getElementById('opps').hidden=a.dataset.tab!=='opps'}));"
    . "document.addEventListener('click',async ev=>{const b=ev.target.closest('[data-do]');if(b){try{await post({action:b.dataset.do,act:+b.closest('[data-act]').dataset.act,days:1});location.reload()}catch(e){alert(e.message)}}"
    . "const n=ev.target.closest('[data-new]');if(n){document.getElementById('f-id').value=n.dataset.new;document.getElementById('dlg').showModal()}});"
    . "document.getElementById('f').addEventListener('submit',async ev=>{if(ev.submitter&&ev.submitter.value==='ok'){try{await post({action:'act_add',id:+document.getElementById('f-id').value,title:document.getElementById('f-title').value,due_at:document.getElementById('f-due').value,type:document.getElementById('f-type').value});location.reload()}catch(e){alert(e.message)}}});"
    . "if('serviceWorker' in navigator)navigator.serviceWorker.register(" . json_encode(Menu::url('/sw.js')) . ",{scope:" . json_encode(Menu::url('/')) . "}).catch(()=>{});})();</script></body></html>";
