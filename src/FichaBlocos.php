<?php

namespace GlpiPlugin\Crm;

/** Blocos da ficha da oportunidade da 0.11.0: atividades, propostas, etiquetas e campos, comunicação e funil. */
class FichaBlocos
{
    private static function e($v): string
    {
        return Menu::e($v);
    }

    /** Próxima ação em destaque + lista de atividades, com botão de nova atividade. */
    public static function atividades(int $id, bool $edit): string
    {
        $list = Atividade::forConversa($id, 30);
        $open = array_values(array_filter($list, fn ($a) => (int) $a['status'] === Atividade::OPEN));
        $h = "<div class='card mb-3' id='atividades'><div class='card-header'><h3 class='card-title'><i class='ti ti-checklist me-2'></i>Atividades</h3><div class='ms-auto'>"
            . ($edit ? "<button type='button' class='btn btn-sm btn-primary' data-act-new><i class='ti ti-plus me-1'></i>Nova</button>" : '') . "</div></div>";
        if ($open) {
            $n = $open[0];
            $late = Atividade::isLate($n);
            $h .= "<div class='card-body border-bottom py-2 " . ($late ? 'bg-red-lt' : '') . "'><div class='small text-secondary'>Próxima ação</div><div class='fw-bold'>" . self::e($n['title']) . "</div>"
                . "<div class='small " . ($late ? 'text-danger fw-bold' : 'text-secondary') . "'><i class='ti ti-clock'></i> " . self::e(date('d/m/Y H:i', strtotime((string) $n['due_at']))) . ($late ? ' · atrasada' : '') . "</div></div>";
        } else {
            $h .= "<div class='alert alert-warning m-3 mb-0 py-2'><i class='ti ti-alert-triangle me-1'></i><b>Sem próxima ação.</b> Toda oportunidade aberta deve ter uma atividade com data.</div>";
        }
        $h .= "<div class='list-group list-group-flush' id='crm-acts'>";
        foreach ($list as $a) {
            [$tl, $ti, $tc] = Atividade::TYPES[$a['type']] ?? Atividade::TYPES['tarefa'];
            $isOpen = (int) $a['status'] === Atividade::OPEN;
            $h .= "<div class='list-group-item d-flex gap-2 align-items-center crm-act" . ($isOpen ? '' : ' opacity-50') . "' data-act='" . (int) $a['id'] . "'><span class='crm-kpi-icon' style='--c:$tc'><i class='ti $ti'></i></span>"
                . "<div class='flex-grow-1' style='min-width:0'><div class='text-truncate" . ($isOpen ? ' fw-bold' : ' text-decoration-line-through') . "'>" . self::e($a['title']) . "</div>"
                . "<div class='small text-secondary'>" . self::e(date('d/m H:i', strtotime((string) $a['due_at']))) . ' · ' . self::e(Conversa::attendantName((int) $a['users_id'])) . ($a['source'] === 'auto' ? ' · automática' : '') . "</div></div>"
                . ($edit ? "<div class='btn-group'>" . ($isOpen
                    ? "<a class='btn btn-sm btn-outline-primary' target='_blank' rel='noopener' href='" . self::e(Atividade::outlookUrl($a)) . "' title='Adicionar ao Outlook (Microsoft 365)'><i class='ti ti-brand-office'></i></a><button class='btn btn-sm btn-success' data-do='act_done' title='Concluir'><i class='ti ti-check'></i></button><button class='btn btn-sm btn-outline-secondary' data-do='act_snooze' title='Adiar 1 dia'><i class='ti ti-clock-plus'></i></button>"
                    : "<button class='btn btn-sm btn-outline-secondary' data-do='act_reopen' title='Reabrir'><i class='ti ti-refresh'></i></button>")
                    . "<button class='btn btn-sm btn-outline-danger' data-do='act_delete' title='Excluir'><i class='ti ti-trash'></i></button></div>" : '') . "</div>";
        }
        if (!$list) {
            $h .= "<div class='list-group-item text-secondary text-center py-3'>Nenhuma atividade.</div>";
        }
        $h .= "</div></div>";
        // formulário de nova atividade (usado pelo atividades.js)
        $tOpts = implode('', array_map(fn ($k, $v) => "<option value='$k'>" . self::e($v[0]) . '</option>', array_keys(Atividade::TYPES), Atividade::TYPES));
        $me = (int) \Session::getLoginUserID();
        $uOpts = '';
        foreach (Conversa::attendantOptions() as $uid => $uname) {
            $uOpts .= "<option value='$uid'" . ($uid === $me ? ' selected' : '') . '>' . self::e($uname) . '</option>';
        }
        $h .= "<template id='crm-act-form'><div class='row g-2'><div class='col-12'><select class='form-select' data-f='id'><option value='$id'></option></select></div>"
            . "<div class='col-md-4'><label class='form-label'>Tipo</label><select class='form-select' data-f='type'>$tOpts</select></div>"
            . "<div class='col-md-8'><label class='form-label'>O que fazer *</label><input class='form-control' data-f='title' placeholder='Ex.: Ligar para validar a proposta'></div>"
            . "<div class='col-md-6'><label class='form-label'>Quando *</label><input class='form-control' type='datetime-local' data-f='due_at' value='" . date('Y-m-d\TH:i', time() + 3600) . "'></div>"
            . "<div class='col-md-6'><label class='form-label'>Responsável</label><select class='form-select' data-f='users_id'>$uOpts</select></div>"
            . "<div class='col-12'><label class='form-label'>Observações</label><textarea class='form-control' rows='2' data-f='notes'></textarea></div></div></template>";
        return $h;
    }

    /** Propostas em PDF desta oportunidade, com link de aceite e botão de gerar nova versão. */
    public static function propostas(Conversa $c, bool $edit): string
    {
        $id = $c->getID();
        $list = Proposta::forConversa($id);
        $h = "<div class='card mb-3' id='propostas'><div class='card-header'><h3 class='card-title'><i class='ti ti-file-invoice me-2'></i>Propostas</h3><div class='ms-auto'>"
            . ($edit ? "<button type='button' class='btn btn-sm btn-primary' id='crm-prop-new'><i class='ti ti-file-plus me-1'></i>Gerar proposta (PDF)</button>" : '') . "</div></div><div class='list-group list-group-flush'>";
        foreach ($list as $p) {
            [$sl, $sc] = Proposta::statusLabel($p['status']);
            $doc = (int) $p['plugin_crm_documentos_id'] ? Documento::forConversa($id) : [];
            $docId = 0;
            foreach ($doc as $d) {
                if ((int) $d['id'] === (int) $p['plugin_crm_documentos_id']) {
                    $docId = (int) $d['id'];
                }
            }
            $h .= "<div class='list-group-item' data-prop='" . (int) $p['id'] . "'><div class='d-flex align-items-center gap-2'><div class='flex-grow-1'><b>Versão " . (int) $p['version'] . "</b> · " . self::e(Conversa::money((float) $p['total']))
                . "<div class='small text-secondary'>Válida até " . self::e(date('d/m/Y', strtotime((string) $p['valid_until']))) . ($p['accepted_by'] ? ' · ' . self::e($p['accepted_by']) . ' (' . self::e(substr((string) $p['accepted_at'], 0, 16)) . ')' : '') . "</div></div>"
                . Menu::badge($sl, $sc) . "</div><div class='d-flex flex-wrap gap-1 mt-2'>"
                . ($docId ? "<a class='btn btn-sm btn-outline-secondary' href='" . self::e(Menu::url('/front/documento.php?id=' . $docId)) . "'><i class='ti ti-download me-1'></i>PDF</a>" : '')
                . "<button class='btn btn-sm btn-outline-secondary' data-copy='" . self::e(Proposta::publicUrl($p)) . "'><i class='ti ti-link me-1'></i>Copiar link de aceite</button>"
                . ($edit && $p['status'] === 'gerada' ? "<button class='btn btn-sm btn-outline-primary' data-prop-sent><i class='ti ti-check me-1'></i>Marcar como enviada</button>" : '') . "</div></div>";
        }
        if (!$list) {
            $h .= "<div class='list-group-item text-secondary text-center py-3'>Nenhuma proposta gerada. Adicione os itens e gere o PDF.</div>";
        }
        $h .= "</div></div>";
        return $h;
    }

    /** Etiquetas e campos personalizados. */
    public static function etiquetasCampos(int $id, bool $edit): string
    {
        $tags = Etiqueta::forConversa($id);
        $h = "<div class='card mb-3' id='etiquetas'><div class='card-header'><h3 class='card-title'><i class='ti ti-tags me-2'></i>Etiquetas e campos</h3></div><div class='card-body'><div class='d-flex flex-wrap gap-2 align-items-center mb-3'>";
        foreach ($tags as $t) {
            $h .= "<span class='badge crm-badge' style='--c:" . self::e($t['color']) . "'>" . self::e($t['name']) . ($edit ? " <a href='#' class='text-reset ms-1' data-tag-del='" . (int) $t['id'] . "'>×</a>" : '') . "</span>";
        }
        if ($edit) {
            $all = Etiqueta::all();
            $opts = '<option value="">+ Etiqueta</option>';
            foreach ($all as $t) {
                $opts .= "<option value='" . (int) $t['id'] . "'>" . self::e($t['name']) . '</option>';
            }
            $h .= "<select class='form-select form-select-sm' id='crm-tag-add' style='max-width:180px'>$opts<option value='__new'>Criar nova…</option></select>";
        }
        $h .= "</div>";
        $campos = Campo::all();
        if ($campos) {
            $vals = Campo::values($id);
            $h .= "<form id='crm-campos' class='row g-2'>";
            foreach ($campos as $c) {
                $h .= "<div class='col-md-6'><label class='form-label" . ($c['is_required'] ? ' required' : '') . "'>" . self::e($c['name']) . '</label>' . Campo::input($c, $vals[(int) $c['id']] ?? '') . "</div>";
            }
            $h .= ($edit ? "<div class='col-12 text-end'><button type='submit' class='btn btn-sm btn-primary'><i class='ti ti-device-floppy me-1'></i>Salvar campos</button></div>" : '') . "</form>";
        } else {
            $h .= "<div class='small text-secondary'>Nenhum campo personalizado. O administrador cria em Automações e modelos → Campos.</div>";
        }
        return $h . "</div></div>";
    }

    /** E-mail, nota interna, modelos e opt-out. */
    public static function comunicar(Conversa $c, bool $edit): string
    {
        if (!$edit) {
            return '';
        }
        $f = $c->fields;
        $modelos = Modelo::all();
        $opts = "<option value=''>Escolher um modelo…</option>";
        foreach ($modelos as $m) {
            $opts .= "<option value='" . (int) $m['id'] . "' data-ch='" . self::e($m['channel']) . "' data-subject='" . self::e(Modelo::render((string) $m['subject'], $f)) . "' data-body='" . self::e(Modelo::render((string) $m['body'], $f)) . "'>"
                . self::e(Modelo::CHANNELS[$m['channel']] . ' · ' . $m['name']) . '</option>';
        }
        return "<div class='card mb-3' id='comunicar'><div class='card-header'><h3 class='card-title'><i class='ti ti-mail-forward me-2'></i>Comunicar</h3></div><div class='card-body'>"
            . "<div class='row g-2'><div class='col-md-4'><label class='form-label'>Tipo</label><select class='form-select' id='crm-com-type'><option value='email'>Enviar e-mail</option><option value='nota'>Nota interna (não sai)</option><option value='email_in'>Registrar e-mail recebido</option></select></div>"
            . "<div class='col-md-8'><label class='form-label'>Modelo</label><select class='form-select' id='crm-com-model'>$opts</select></div>"
            . "<div class='col-12' id='crm-com-subj'><label class='form-label'>Assunto</label><input class='form-control' id='crm-com-subject'></div>"
            . "<div class='col-12'><label class='form-label'>Texto</label><textarea class='form-control' rows='5' id='crm-com-body'></textarea>"
            . "<div class='form-hint'>Variáveis: " . self::e(implode(' ', array_keys(Modelo::VARS))) . "</div></div>"
            . "<div class='col-12 d-flex align-items-center gap-2'><button class='btn btn-primary' id='crm-com-send'><i class='ti ti-send me-1'></i>Enviar</button>"
            . "<span class='small text-secondary ms-auto'>Para: " . self::e((string) ($f['email'] ?: 'sem e-mail cadastrado')) . "</span></div></div>"
            . "<hr><label class='form-check form-switch mb-0'><input class='form-check-input' type='checkbox' id='crm-optout'" . ((int) ($f['optout'] ?? 0) ? ' checked' : '') . "><span class='form-check-label'>Não enviar campanhas nem mensagens automáticas a este contato (opt-out)</span></label>"
            . "</div></div>";
    }

    public static function funilSwitch(Conversa $c, bool $edit): string
    {
        $funis = Funil::all();
        if (!$edit || count($funis) < 2 || (int) $c->fields['status'] !== Conversa::OPEN) {
            return '';
        }
        $cur = (int) $c->fields['plugin_crm_funis_id'];
        $opts = '';
        foreach ($funis as $f) {
            $opts .= "<option value='" . (int) $f['id'] . "'" . ((int) $f['id'] === $cur ? ' selected' : '') . '>' . self::e($f['name']) . '</option>';
        }
        return "<span class='d-inline-flex align-items-center gap-1'><i class='ti ti-layout-kanban text-secondary'></i><select class='form-select form-select-sm' id='crm-funil-sel' style='max-width:160px' title='Funil desta oportunidade'>$opts</select></span>";
    }
}
