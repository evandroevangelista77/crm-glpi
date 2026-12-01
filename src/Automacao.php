<?php

namespace GlpiPlugin\Crm;

/**
 * Automações "quando isto, faça aquilo". Gatilhos de evento (nova entrada, mudou de etapa, ganha, perdida, mensagem
 * recebida) disparam na hora; os de tempo (parada há X dias, sem resposta, perdida há X dias) são avaliados pela
 * rotina agendada. Cada automação roda uma vez por oportunidade (a menos que se escolha repetir).
 */
class Automacao
{
    public const TRIGGERS = [
        'nova_entrada'  => ['Nova entrada registrada', 'evento'],
        'etapa'         => ['Oportunidade entrou em uma etapa', 'evento'],
        'ganha'         => ['Venda ganha', 'evento'],
        'perdida'       => ['Oportunidade perdida', 'evento'],
        'mensagem'      => ['Mensagem recebida (com palavra-chave)', 'evento'],
        'sem_resposta'  => ['Cliente parou de responder há X dias', 'tempo'],
        'parada'        => ['Oportunidade parada há X dias', 'tempo'],
        'perdida_dias'  => ['Perdida há X dias (recuperar venda)', 'tempo'],
    ];
    public const ACTIONS = [
        'atribuir'  => 'Definir o atendente (usuário ou roleta)',
        'atividade' => 'Criar atividade',
        'mover'     => 'Mover para uma etapa',
        'mensagem'  => 'Enviar modelo de mensagem (WhatsApp ou e-mail)',
        'etiqueta'  => 'Colocar etiqueta',
        'notificar' => 'Avisar o atendente (pop-up)',
        'reabrir'   => 'Reabrir a oportunidade (perdida)',
    ];

    private static int $depth = 0;

    public static function table(): string
    {
        return Schema::T['automacoes'];
    }

    public static function all(bool $onlyActive = false): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::table(), 'WHERE' => $onlyActive ? ['is_active' => 1] : [], 'ORDER' => ['rank', 'id']]), false);
    }

    public static function find(int $id): ?array
    {
        global $DB;
        return $DB->request(['FROM' => self::table(), 'WHERE' => ['id' => $id]])->current() ?: null;
    }

    public static function save(array $in): int
    {
        global $DB;
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 255);
        if ($name === '' || !isset(self::TRIGGERS[$in['trigger_key'] ?? ''])) {
            throw new \RuntimeException('Informe o nome e o gatilho da automação.', 422);
        }
        $actions = [];
        foreach ((array) ($in['actions'] ?? []) as $a) {
            if (isset(self::ACTIONS[$a['type'] ?? ''])) {
                $actions[] = array_filter($a, fn ($v) => $v !== '');
            }
        }
        if (!$actions) {
            throw new \RuntimeException('Escolha ao menos uma ação.', 422);
        }
        $data = ['name' => $name, 'is_active' => empty($in['is_active']) ? 0 : 1, 'trigger_key' => $in['trigger_key'], 'once' => empty($in['repeat']) ? 1 : 0,
            'params' => json_encode(array_filter((array) ($in['params'] ?? []), fn ($v) => $v !== ''), JSON_UNESCAPED_UNICODE),
            'conditions' => json_encode(array_filter((array) ($in['conditions'] ?? []), fn ($v) => $v !== ''), JSON_UNESCAPED_UNICODE),
            'actions' => json_encode($actions, JSON_UNESCAPED_UNICODE), 'date_mod' => date('Y-m-d H:i:s')];
        if (!empty($in['id'])) {
            $DB->update(self::table(), $data, ['id' => (int) $in['id']]);
            return (int) $in['id'];
        }
        $DB->insert(self::table(), $data + ['date_creation' => date('Y-m-d H:i:s'), 'rank' => (int) countElementsInTable(self::table()) * 10 + 10]);
        return (int) $DB->insertId();
    }

    /** Dispara os gatilhos de evento. $ctx: etapa_id, texto (mensagem). */
    public static function fire(string $trigger, int $conversaId, array $ctx = []): void
    {
        if (Settings::get('automations_on', '1') !== '1' || self::$depth >= 3) {
            return;
        }
        try {
            foreach (self::all(true) as $a) {
                if ($a['trigger_key'] === $trigger) {
                    self::run($a, $conversaId, $ctx);
                }
            }
        } catch (\Throwable $e) {
            \Toolbox::logInFile('crm', 'Automação (' . $trigger . '): ' . $e->getMessage() . "\n");
        }
    }

    private static function conv(int $id): ?array
    {
        global $DB;
        return $DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['id' => $id]])->current() ?: null;
    }

    private static function matches(array $a, array $conv, array $ctx): bool
    {
        $p = json_decode((string) $a['params'], true) ?: [];
        $c = json_decode((string) $a['conditions'], true) ?: [];
        if ($a['trigger_key'] === 'etapa' && !empty($p['etapa_id']) && (int) $p['etapa_id'] !== (int) ($ctx['etapa_id'] ?? $conv['plugin_crm_etapas_id'])) {
            return false;
        }
        if ($a['trigger_key'] === 'mensagem' && !empty($p['palavra']) && stripos((string) ($ctx['texto'] ?? ''), (string) $p['palavra']) === false) {
            return false;
        }
        if (!empty($c['client_type']) && $c['client_type'] !== $conv['client_type']) {
            return false;
        }
        if (!empty($c['source']) && $c['source'] !== $conv['source']) {
            return false;
        }
        if (!empty($c['etapa_id']) && (int) $c['etapa_id'] !== (int) $conv['plugin_crm_etapas_id']) {
            return false;
        }
        if (!empty($c['funil_id']) && (int) $c['funil_id'] !== (int) $conv['plugin_crm_funis_id']) {
            return false;
        }
        if (!empty($c['value_min']) && (float) $conv['value'] < (float) $c['value_min']) {
            return false;
        }
        return true;
    }

    /** Roda uma automação numa oportunidade (confere condições e se já rodou). */
    public static function run(array $a, int $conversaId, array $ctx = []): bool
    {
        global $DB;
        $conv = self::conv($conversaId);
        if (!$conv || !self::matches($a, $conv, $ctx)) {
            return false;
        }
        $logs = Schema::T['logs'];
        if ((int) $a['once'] && countElementsInTable($logs, ['automacoes_id' => $a['id'], 'plugin_crm_conversas_id' => $conversaId])) {
            return false;
        }
        self::$depth++;
        $result = [];
        try {
            foreach ((array) json_decode((string) $a['actions'], true) as $act) {
                try {
                    $result[] = self::act($act, $conversaId) ?: ($act['type'] . ': ok');
                } catch (\Throwable $e) {
                    $result[] = $act['type'] . ': ' . $e->getMessage();
                }
                $conv = self::conv($conversaId) ?? $conv;
            }
        } finally {
            self::$depth--;
        }
        $DB->insert($logs, ['automacoes_id' => $a['id'], 'plugin_crm_conversas_id' => $conversaId, 'trigger_key' => $a['trigger_key'], 'result' => implode(' | ', $result), 'date' => date('Y-m-d H:i:s')]);
        $DB->update(self::table(), ['runs' => (int) $a['runs'] + 1, 'last_run' => date('Y-m-d H:i:s')], ['id' => $a['id']]);
        return true;
    }

    private static function act(array $act, int $id): string
    {
        $obj = new Conversa();
        $obj->getFromDB($id);
        $f = $obj->fields;
        switch ($act['type']) {
            case 'atribuir':
                $uid = ($act['modo'] ?? 'roleta') === 'usuario' ? (int) ($act['user'] ?? 0) : Roleta::pick();
                if (!$uid) {
                    return 'atribuir: sem atendente disponível';
                }
                $obj->assign($uid);
                return 'atribuído a ' . Conversa::attendantName($uid);
            case 'atividade':
                $user = ($act['user'] ?? '') !== '' && (int) $act['user'] ? (int) $act['user'] : (int) $f['users_id_attendant'];
                $due = date('Y-m-d H:i:s', time() + (int) round(((float) ($act['prazo_horas'] ?? 24)) * 3600));
                Atividade::add($id, ['type' => $act['kind'] ?? 'tarefa', 'title' => Modelo::render((string) ($act['title'] ?? 'Atividade automática'), $f), 'due_at' => $due, 'users_id' => $user, 'source' => 'auto']);
                return 'atividade criada';
            case 'mover':
                $obj->moveTo((int) ($act['etapa_id'] ?? 0));
                return 'movida de etapa';
            case 'mensagem':
                $m = Modelo::find((int) ($act['modelo_id'] ?? 0));
                if (!$m) {
                    return 'mensagem: modelo não encontrado';
                }
                if ((int) $f['optout']) {
                    return 'mensagem: contato pediu para não receber';
                }
                return Canal::sendModel($obj, $m);
            case 'etiqueta':
                Etiqueta::attach($id, (int) ($act['etiqueta_id'] ?? 0));
                return 'etiqueta colocada';
            case 'notificar':
                if (!Settings::alertsOn()) {
                    return 'aviso não enviado (avisos desligados)';
                }
                $uid = (int) ($act['user'] ?? 0) ?: (int) $f['users_id_attendant'];
                Alerta::record('atividade', $id, Conversa::title($f), Modelo::render((string) ($act['texto'] ?? $act['title'] ?? 'Automação do CRM'), $f), (int) $f['plugin_crm_etapas_id'], $uid);
                return 'aviso enviado';
            case 'reabrir':
                if ((int) $f['status'] === Conversa::LOST) {
                    $obj->close(Conversa::OPEN);
                    $obj->update(['id' => $id, 'plugin_crm_etapas_id' => Funil::firstStage((int) $f['plugin_crm_funis_id'], $f['client_type'])]);
                }
                return 'reaberta';
        }
        return '';
    }

    /** Gatilhos de tempo: chamado pela rotina agendada. */
    public static function tick(): int
    {
        global $DB;
        if (Settings::get('automations_on', '1') !== '1') {
            return 0;
        }
        $n = 0;
        $c = Conversa::getTable();
        foreach (self::all(true) as $a) {
            $p = json_decode((string) $a['params'], true) ?: [];
            $dias = max(1, (int) ($p['dias'] ?? 3));
            $cut = date('Y-m-d H:i:s', time() - $dias * 86400);
            $ids = [];
            switch ($a['trigger_key']) {
                case 'parada':
                    $ids = array_column(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => $c, 'WHERE' => ['status' => Conversa::OPEN, 'date_mod' => ['<', $cut], 'last_message_at' => ['<', $cut]], 'LIMIT' => 100]), false), 'id');
                    break;
                case 'sem_resposta':
                    foreach ($DB->request(['FROM' => $c, 'WHERE' => ['status' => Conversa::OPEN, 'last_message_at' => ['<', $cut]], 'LIMIT' => 100]) as $r) {
                        $last = Conversa::lastMessageRow((int) $r['id']);
                        if ($last && $last['direction'] === 'out') {
                            $ids[] = $r['id'];
                        }
                    }
                    break;
                case 'perdida_dias':
                    $ids = array_column(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => $c, 'WHERE' => ['status' => Conversa::LOST, 'date_closed' => ['<', $cut]], 'LIMIT' => 100]), false), 'id');
                    break;
                default:
                    continue 2;
            }
            foreach ($ids as $id) {
                if (self::run($a, (int) $id)) {
                    $n++;
                }
            }
        }
        return $n;
    }

    public static function logs(int $automacaoId = 0, int $limit = 50): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => Schema::T['logs'], 'WHERE' => $automacaoId ? ['automacoes_id' => $automacaoId] : [], 'ORDER' => ['id DESC'], 'LIMIT' => $limit]), false);
    }

    /** Automações prontas (todas desligadas: o administrador liga as que quiser). */
    public static function seed(): void
    {
        global $DB;
        $m = fn (string $name) => (int) ($DB->request(['SELECT' => ['id'], 'FROM' => Modelo::table(), 'WHERE' => ['name' => $name]])->current()['id'] ?? 0);
        $est = (int) ($DB->request(['SELECT' => ['id'], 'FROM' => Etapa::getTable(), 'WHERE' => ['name' => 'Orçamento enviado']])->current()['id'] ?? 0);
        $items = [
            ['Nova entrada: roleta e primeiro contato', 'nova_entrada', [], [], [['type' => 'atribuir', 'modo' => 'roleta'], ['type' => 'atividade', 'kind' => 'ligacao', 'title' => 'Primeiro contato com {nome} ({empresa})', 'prazo_horas' => '4']]],
            ['Follow-up: cliente parou de responder (3 dias)', 'sem_resposta', ['dias' => '3'], [], [['type' => 'mensagem', 'modelo_id' => (string) $m('Follow-up: sem resposta')], ['type' => 'atividade', 'kind' => 'followup', 'title' => 'Retomar contato com {nome}', 'prazo_horas' => '24']]],
            ['Orçamento enviado sem retorno (5 dias)', 'parada', ['dias' => '5'], $est ? ['etapa_id' => (string) $est] : [], [['type' => 'atividade', 'kind' => 'ligacao', 'title' => 'Ligar para {nome}: proposta {codigo} sem retorno', 'prazo_horas' => '8'], ['type' => 'notificar', 'texto' => 'Proposta {codigo} parada há 5 dias']]],
            ['Recuperar venda perdida (30 dias)', 'perdida_dias', ['dias' => '30'], [], [['type' => 'mensagem', 'modelo_id' => (string) $m('Reativação de oportunidade')], ['type' => 'reabrir'], ['type' => 'atividade', 'kind' => 'followup', 'title' => 'Reativar {empresa}: nova conversa', 'prazo_horas' => '24']]],
            ['Venda ganha: agradecer e pós-venda', 'ganha', [], [], [['type' => 'mensagem', 'modelo_id' => (string) $m('Agradecimento pela compra')], ['type' => 'atividade', 'kind' => 'ligacao', 'title' => 'Pós-venda: como está o projeto de {empresa}?', 'prazo_horas' => '720']]],
        ];
        $i = 0;
        foreach ($items as [$name, $trg, $params, $cond, $acts]) {
            $DB->insert(self::table(), ['name' => $name, 'is_active' => 0, 'trigger_key' => $trg, 'params' => json_encode($params), 'conditions' => json_encode($cond), 'actions' => json_encode($acts, JSON_UNESCAPED_UNICODE),
                'once' => 1, 'rank' => (++$i) * 10, 'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s')]);
        }
    }
}
