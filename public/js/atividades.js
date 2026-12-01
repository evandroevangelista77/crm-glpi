/**
 * CRM — atividades: concluir, adiar, reabrir, excluir e criar (na tela de Atividades e na ficha da oportunidade).
 */
(() => {
    const boot = JSON.parse(document.getElementById('crm-boot')?.textContent || '{}');
    if (!boot.ajax) return;
    async function post(payload) {
        const res = await fetch(boot.ajax, {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify(payload)});
        const out = await res.json().catch(() => ({ok: false, error: `Resposta inválida (HTTP ${res.status}).`}));
        if (!res.ok || out.ok === false) throw new Error(out.error || `HTTP ${res.status}`);
        return out;
    }
    const fail = (e) => window.CRMAlerts?.popup({label: 'Não foi possível concluir', title: e.message, icon: 'ti-alert-triangle', color: '#ef4444'}, 6) || alert(e.message);
    window.CRMPost = window.CRMPost || post;
    window.CRMFail = window.CRMFail || fail;

    function modal(title, node, ok) {
        const back = document.createElement('div');
        back.className = 'crm-modal-back';
        const box = document.createElement('div');
        box.className = 'crm-modal';
        box.style.maxWidth = '640px';
        box.innerHTML = `<div class="crm-modal-h"><h3>${title}</h3><button type="button" class="btn-close" data-x></button></div><div class="crm-modal-b"></div><div class="crm-modal-f"><div class="text-danger small me-auto" data-err></div><button type="button" class="btn btn-secondary" data-x>Cancelar</button><button type="button" class="btn btn-primary" data-ok><i class="ti ti-check me-1"></i>Salvar</button></div>`;
        box.querySelector('.crm-modal-b').appendChild(node);
        back.appendChild(box);
        document.body.appendChild(back);
        const close = () => back.remove();
        box.querySelectorAll('[data-x]').forEach((b) => (b.onclick = close));
        box.querySelector('[data-ok]').onclick = async (e) => {
            e.currentTarget.disabled = true;
            try { await ok(box); close(); } catch (err) { box.querySelector('[data-err]').textContent = err.message; e.currentTarget.disabled = false; }
        };
        box.querySelector('input:not([type=hidden]),textarea')?.focus();
    }

    document.addEventListener('click', async (e) => {
        const btn = e.target.closest('[data-do]');
        if (btn) {
            const row = btn.closest('[data-act]');
            if (!row) return;
            const action = btn.dataset.do;
            if (action === 'act_delete' && !confirm('Excluir esta atividade?')) return;
            try { await post({action, act: +row.dataset.act, days: 1}); location.reload(); } catch (err) { fail(err); }
            return;
        }
        const add = e.target.closest('[data-act-new]');
        if (add) {
            const node = document.getElementById('crm-act-form').content.cloneNode(true);
            const wrap = document.createElement('div');
            wrap.appendChild(node);
            const conv = add.dataset.conv || boot.conversa || boot.id;
            if (conv) {
                const sel = wrap.querySelector('[data-f=id]');
                if (sel) { sel.value = conv; sel.closest('.col-12').style.display = 'none'; }
            }
            modal('Nova atividade', wrap, async () => {
                const f = Object.fromEntries([...wrap.querySelectorAll('[data-f]')].map((el) => [el.dataset.f, el.value]));
                if (conv) f.id = conv;
                await post({action: 'act_add', ...f});
                location.reload();
            });
        }
    });
})();
