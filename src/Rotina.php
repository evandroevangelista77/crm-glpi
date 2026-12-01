<?php

namespace GlpiPlugin\Crm;

use CronTask;

/** Rotina agendada do CRM (a cada 5 minutos): lembretes de atividades, automações de tempo e campanhas em andamento. */
class Rotina extends \CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return 'CRM';
    }

    public static function cronInfo($name)
    {
        return ['description' => 'CRM: lembretes de atividades, automações por tempo e campanhas'];
    }

    public static function cronCrmRotina(CronTask $task)
    {
        $n = self::run();
        $task->addVolume($n);
        return $n > 0 ? 1 : 0;
    }

    public static function run(): int
    {
        global $DB;
        $n = 0;
        $t = Atividade::table();
        $now = date('Y-m-d H:i:s');
        // lembrete (só com os avisos ligados)
        if (Settings::alertsOn()) {
        // lembrete 15 minutos antes e aviso de atrasada
        foreach ($DB->request(['FROM' => $t, 'WHERE' => ['status' => Atividade::OPEN, 'due_at' => ['<=', date('Y-m-d H:i:s', time() + 900)], 'notified' => [0, 1]], 'LIMIT' => 100]) as $a) {
            $late = strtotime((string) $a['due_at']) < time();
            if (($late && (int) $a['notified'] === 2) || (!$late && (int) $a['notified'] >= 1)) {
                continue;
            }
            $conv = $DB->request(['FROM' => Conversa::getTable(), 'WHERE' => ['id' => $a['plugin_crm_conversas_id']]])->current();
            if (!$conv) {
                continue;
            }
            $label = (Atividade::TYPES[$a['type']][0] ?? 'Atividade') . ': ' . $a['title'];
            Alerta::record('atividade', (int) $conv['id'], Conversa::title($conv), ($late ? 'ATRASADA · ' : 'Às ' . substr((string) $a['due_at'], 11, 5) . ' · ') . $label, (int) $conv['plugin_crm_etapas_id'], (int) $a['users_id']);
            $DB->update($t, ['notified' => $late ? 2 : 1], ['id' => $a['id']]);
            $n++;
        }
        }
        $n += Automacao::tick();
        $n += Campanha::tick();
        return $n;
    }
}
