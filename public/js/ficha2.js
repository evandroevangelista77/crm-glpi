/**
 * CRM — ficha da oportunidade (0.11.0): etiquetas, campos personalizados, e-mail e notas, modelos, opt-out,
 * funil e propostas. Usa window.CRMPost (atividades.js).
 */
(() => {
    const boot = JSON.parse(document.getElementById('crm-boot')?.textContent || '{}');
    const post = window.CRMPost;
    const fail = window.CRMFail || ((e) => alert(e.message));
    if (!boot.id || !post) return;
    const reload = () => location.reload();
    const $ = (s) => document.querySelector(s);

    // etiquetas
    $('#crm-tag-add')?.addEventListener('change', async (e) => {
        const v = e.target.value;
        if (!v) return;
        try {
            if (v === '__new') {
                const name = prompt('Nome da nova etiqueta:');
                if (!name) { e.target.value = ''; return; }
                await post({action: 'tag_add', id: boot.id, name});
            } else {
                await post({action: 'tag_add', id: boot.id, tag: +v});
            }
            reload();
        } catch (err) { fail(err); }
    });
    document.querySelectorAll('[data-tag-del]').forEach((a) => a.addEventListener('click', async (e) => {
        e.preventDefault();
        try { await post({action: 'tag_del', id: boot.id, tag: +a.dataset.tagDel}); reload(); } catch (err) { fail(err); }
    }));

    // campos personalizados
    $('#crm-campos')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const campo = {};
        e.target.querySelectorAll('[name^="campo["]').forEach((el) => { campo[el.name.match(/\[(\d+)\]/)[1]] = el.value; });
        try { await post({action: 'campos_save', id: boot.id, campo}); window.CRMAlerts?.popup({label: 'Campos', title: 'Salvos', icon: 'ti-check', color: '#22c55e'}, 3); } catch (err) { fail(err); }
    });

    // comunicar
    const type = $('#crm-com-type');
    const model = $('#crm-com-model');
    const syncType = () => { const subj = $('#crm-com-subj'); if (subj) subj.style.display = type.value === 'nota' ? 'none' : ''; };
    type?.addEventListener('change', syncType);
    syncType();
    model?.addEventListener('change', () => {
        const o = model.selectedOptions[0];
        if (!o || !o.value) return;
        if (o.dataset.ch === 'whatsapp') {
            if (confirm('Este modelo é de WhatsApp. Enviar agora pelo WhatsApp deste cliente?')) {
                post({action: 'send_model', id: boot.id, modelo: +o.value}).then((out) => { alert(out.result); reload(); }).catch(fail);
            }
            model.value = '';
            return;
        }
        $('#crm-com-subject').value = o.dataset.subject || '';
        $('#crm-com-body').value = o.dataset.body || '';
    });
    $('#crm-com-send')?.addEventListener('click', async (e) => {
        const btn = e.currentTarget;
        btn.disabled = true;
        try {
            const body = $('#crm-com-body').value;
            const subject = $('#crm-com-subject').value;
            if (type.value === 'nota') await post({action: 'note', id: boot.id, text: body});
            else if (type.value === 'email_in') await post({action: 'email_in', id: boot.id, subject, body});
            else {
                const out = await post({action: 'email', id: boot.id, subject, body});
                if (out.delivery === 'falhou') alert('O e-mail foi registrado, mas o GLPI não conseguiu enviar: ' + (out.error || 'verifique as notificações por e-mail.'));
            }
            reload();
        } catch (err) { fail(err); btn.disabled = false; }
    });
    $('#crm-optout')?.addEventListener('change', (e) => post({action: 'optout', id: boot.id, on: e.target.checked}).catch(fail));

    // funil
    $('#crm-funil-sel')?.addEventListener('change', async (e) => {
        if (!confirm('Levar a oportunidade para a primeira etapa deste funil?')) { reload(); return; }
        try { await post({action: 'funil_change', id: boot.id, funil: +e.target.value}); reload(); } catch (err) { fail(err); reload(); }
    });

    // propostas
    $('#crm-prop-new')?.addEventListener('click', async () => {
        const dias = prompt('Validade da proposta em dias:', '15');
        if (!dias) return;
        const pag = prompt('Condição de pagamento (opcional):', '30 dias após a entrega') || '';
        try { await post({action: 'proposta_gen', id: boot.id, validade: +dias, pagamento: pag}); reload(); } catch (err) { fail(err); }
    });
    document.querySelectorAll('[data-prop-sent]').forEach((b) => b.addEventListener('click', async () => {
        try { await post({action: 'proposta_sent', proposta: +b.closest('[data-prop]').dataset.prop}); reload(); } catch (err) { fail(err); }
    }));
    document.querySelectorAll('[data-copy]').forEach((b) => b.addEventListener('click', async () => {
        try { await navigator.clipboard.writeText(b.dataset.copy); window.CRMAlerts?.popup({label: 'Link copiado', title: 'Cole no WhatsApp ou no e-mail', icon: 'ti-link', color: '#3b82f6'}, 4); } catch (e) { prompt('Copie o link:', b.dataset.copy); }
    }));
})();
