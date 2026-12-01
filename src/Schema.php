<?php

namespace GlpiPlugin\Crm;

/**
 * Tabelas e colunas da 0.11.0 (atividades, automações, modelos, campanhas, metas, motivos de perda, etiquetas, campos,
 * contas e contatos, funis e propostas). Idempotente: roda a cada instalação/atualização.
 */
class Schema
{
    public const T = [
        'atividades' => 'glpi_plugin_crm_atividades', 'automacoes' => 'glpi_plugin_crm_automacoes', 'logs' => 'glpi_plugin_crm_automacao_logs',
        'modelos' => 'glpi_plugin_crm_modelos', 'campanhas' => 'glpi_plugin_crm_campanhas', 'envios' => 'glpi_plugin_crm_campanha_envios',
        'metas' => 'glpi_plugin_crm_metas', 'motivos' => 'glpi_plugin_crm_motivos', 'etiquetas' => 'glpi_plugin_crm_etiquetas',
        'conv_etiquetas' => 'glpi_plugin_crm_conversa_etiquetas', 'campos' => 'glpi_plugin_crm_campos', 'campo_valores' => 'glpi_plugin_crm_campo_valores',
        'contas' => 'glpi_plugin_crm_contas', 'contatos' => 'glpi_plugin_crm_contatos', 'funis' => 'glpi_plugin_crm_funis', 'propostas' => 'glpi_plugin_crm_propostas',
    ];

    public static function install(): void
    {
        global $DB;
        $charset = \DBConnection::getDefaultCharset();
        $collation = \DBConnection::getDefaultCollation();
        $sign = \DBConnection::getDefaultPrimaryKeySignOption();
        $opts = "ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation ROW_FORMAT=DYNAMIC";
        $int = "int $sign NOT NULL DEFAULT 0";
        $id = "`id` int $sign NOT NULL AUTO_INCREMENT";
        $ts = '`date_creation` timestamp NULL DEFAULT NULL, `date_mod` timestamp NULL DEFAULT NULL';
        $T = self::T;

        $tables = [
            $T['atividades'] => "$id, `plugin_crm_conversas_id` $int, `type` varchar(16) NOT NULL DEFAULT 'tarefa', `title` varchar(255) NOT NULL, `notes` text,
                `due_at` datetime DEFAULT NULL, `done_at` datetime DEFAULT NULL, `users_id` $int, `users_id_created` $int, `status` tinyint NOT NULL DEFAULT 1,
                `source` varchar(12) NOT NULL DEFAULT 'manual', `notified` tinyint NOT NULL DEFAULT 0, $ts,
                PRIMARY KEY (`id`), KEY `conversa` (`plugin_crm_conversas_id`), KEY `due` (`due_at`), KEY `users_id` (`users_id`), KEY `status` (`status`)",
            $T['automacoes'] => "$id, `name` varchar(255) NOT NULL, `is_active` tinyint NOT NULL DEFAULT 1, `trigger_key` varchar(24) NOT NULL, `params` text, `conditions` text,
                `actions` text, `once` tinyint NOT NULL DEFAULT 1, `runs` int NOT NULL DEFAULT 0, `last_run` timestamp NULL DEFAULT NULL, `rank` int NOT NULL DEFAULT 0, $ts,
                PRIMARY KEY (`id`), KEY `trigger_key` (`trigger_key`)",
            $T['logs'] => "$id, `automacoes_id` $int, `plugin_crm_conversas_id` $int, `trigger_key` varchar(24) DEFAULT NULL, `result` text, `date` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`), KEY `auto_conversa` (`automacoes_id`, `plugin_crm_conversas_id`)",
            $T['modelos'] => "$id, `name` varchar(255) NOT NULL, `channel` varchar(10) NOT NULL DEFAULT 'whatsapp', `subject` varchar(255) DEFAULT NULL, `body` text,
                `is_active` tinyint NOT NULL DEFAULT 1, $ts, PRIMARY KEY (`id`)",
            $T['campanhas'] => "$id, `name` varchar(255) NOT NULL, `channel` varchar(10) NOT NULL DEFAULT 'whatsapp', `plugin_crm_modelos_id` $int, `audience` text, `status` tinyint NOT NULL DEFAULT 1,
                `total` int NOT NULL DEFAULT 0, `sent` int NOT NULL DEFAULT 0, `failed` int NOT NULL DEFAULT 0, `users_id` $int, `date_sent` timestamp NULL DEFAULT NULL, $ts, PRIMARY KEY (`id`)",
            $T['envios'] => "$id, `plugin_crm_campanhas_id` $int, `plugin_crm_conversas_id` $int, `plugin_crm_leads_id` $int, `dest` varchar(255) DEFAULT NULL,
                `status` varchar(10) NOT NULL DEFAULT 'pendente', `error` varchar(255) DEFAULT NULL, `date` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`), KEY `campanha` (`plugin_crm_campanhas_id`, `status`)",
            $T['metas'] => "$id, `users_id` $int, `period` char(7) NOT NULL, `target_value` decimal(14,2) NOT NULL DEFAULT 0, `target_count` int NOT NULL DEFAULT 0,
                `commission_pct` decimal(5,2) DEFAULT NULL, PRIMARY KEY (`id`), UNIQUE KEY `user_period` (`users_id`, `period`)",
            $T['motivos'] => "$id, `name` varchar(120) NOT NULL, `is_active` tinyint NOT NULL DEFAULT 1, `rank` int NOT NULL DEFAULT 0, PRIMARY KEY (`id`)",
            $T['etiquetas'] => "$id, `name` varchar(60) NOT NULL, `color` varchar(9) NOT NULL DEFAULT '#3b82f6', PRIMARY KEY (`id`), UNIQUE KEY `name` (`name`)",
            $T['conv_etiquetas'] => "$id, `plugin_crm_conversas_id` $int, `plugin_crm_etiquetas_id` $int, PRIMARY KEY (`id`), UNIQUE KEY `par` (`plugin_crm_conversas_id`, `plugin_crm_etiquetas_id`)",
            $T['campos'] => "$id, `name` varchar(120) NOT NULL, `type` varchar(10) NOT NULL DEFAULT 'texto', `options` text, `is_required` tinyint NOT NULL DEFAULT 0,
                `is_active` tinyint NOT NULL DEFAULT 1, `rank` int NOT NULL DEFAULT 0, PRIMARY KEY (`id`)",
            $T['campo_valores'] => "$id, `plugin_crm_conversas_id` $int, `plugin_crm_campos_id` $int, `value` text, PRIMARY KEY (`id`), UNIQUE KEY `par` (`plugin_crm_conversas_id`, `plugin_crm_campos_id`)",
            $T['contas'] => "$id, `name` varchar(255) NOT NULL, `cnpj` varchar(20) DEFAULT NULL, `segment` varchar(120) DEFAULT NULL, `website` varchar(255) DEFAULT NULL, `notes` text, $ts,
                PRIMARY KEY (`id`), KEY `cnpj` (`cnpj`), KEY `name` (`name`)",
            $T['contatos'] => "$id, `plugin_crm_contas_id` $int, `name` varchar(255) NOT NULL, `email` varchar(255) DEFAULT NULL, `phone` varchar(50) DEFAULT NULL, `job_title` varchar(150) DEFAULT NULL,
                `is_main` tinyint NOT NULL DEFAULT 0, $ts, PRIMARY KEY (`id`), KEY `conta` (`plugin_crm_contas_id`), KEY `email` (`email`)",
            $T['funis'] => "$id, `name` varchar(120) NOT NULL, `is_active` tinyint NOT NULL DEFAULT 1, `rank` int NOT NULL DEFAULT 0, PRIMARY KEY (`id`)",
            $T['propostas'] => "$id, `plugin_crm_conversas_id` $int, `version` int NOT NULL DEFAULT 1, `token` varchar(40) NOT NULL, `status` varchar(10) NOT NULL DEFAULT 'gerada',
                `valid_until` date DEFAULT NULL, `total` decimal(14,2) NOT NULL DEFAULT 0, `plugin_crm_documentos_id` $int, `note` text, `sent_at` timestamp NULL DEFAULT NULL,
                `accepted_at` timestamp NULL DEFAULT NULL, `accepted_by` varchar(255) DEFAULT NULL, `accepted_ip` varchar(45) DEFAULT NULL, `users_id` $int, `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `token` (`token`), KEY `conversa` (`plugin_crm_conversas_id`)",
        ];
        foreach ($tables as $table => $def) {
            if (!$DB->tableExists($table)) {
                $DB->doQuery("CREATE TABLE `$table` ($def) $opts");
            }
        }

        $add = function (string $table, string $field, string $def) use ($DB): void {
            if (!$DB->fieldExists($table, $field)) {
                $DB->doQuery("ALTER TABLE `$table` ADD `$field` $def");
            }
        };
        $c = Conversa::getTable();
        $add($c, 'expected_close', 'date DEFAULT NULL');
        $add($c, 'optout', 'tinyint NOT NULL DEFAULT 0');
        $add($c, 'plugin_crm_contas_id', "int $sign NOT NULL DEFAULT 0");
        $add($c, 'plugin_crm_contatos_id', "int $sign NOT NULL DEFAULT 0");
        $add($c, 'plugin_crm_funis_id', "int $sign NOT NULL DEFAULT 0");
        $add(Etapa::getTable(), 'plugin_crm_funis_id', "int $sign NOT NULL DEFAULT 0");
        $add(Mensagem::getTable(), 'channel', "varchar(10) NOT NULL DEFAULT 'whatsapp'");
        $add(Mensagem::getTable(), 'subject', 'varchar(255) DEFAULT NULL');
        $add(Preferencia::getTable(), 'ics_token', 'varchar(40) DEFAULT NULL');
        $add(Lead::getTable(), 'optout', 'tinyint NOT NULL DEFAULT 0');
        $add(Alerta::getTable(), 'target_users_id', "int $sign NOT NULL DEFAULT 0");

        // funil padrão: as etapas e oportunidades que já existiam entram em "Vendas"
        if (!countElementsInTable($T['funis'])) {
            $DB->insert($T['funis'], ['name' => 'Vendas', 'is_active' => 1, 'rank' => 10]);
        }
        $first = (int) $DB->request(['SELECT' => ['id'], 'FROM' => $T['funis'], 'ORDER' => ['rank', 'id'], 'LIMIT' => 1])->current()['id'];
        $DB->update(Etapa::getTable(), ['plugin_crm_funis_id' => $first], ['plugin_crm_funis_id' => 0]);
        $DB->update($c, ['plugin_crm_funis_id' => $first], ['plugin_crm_funis_id' => 0]);

        // motivos de perda padrão (a primeira vez) e os que já foram digitados nas oportunidades perdidas
        if (!countElementsInTable($T['motivos'])) {
            $i = 0;
            foreach (['Preço acima do orçamento', 'Escolheu concorrente', 'Sem retorno do cliente', 'Sem orçamento (budget)', 'Projeto adiado', 'Fora do perfil', 'Edital cancelado ou deserto', 'Outro'] as $name) {
                $DB->insert($T['motivos'], ['name' => $name, 'is_active' => 1, 'rank' => (++$i) * 10]);
            }
            foreach ($DB->request(['SELECT' => ['lost_reason'], 'DISTINCT' => true, 'FROM' => $c, 'WHERE' => ['status' => Conversa::LOST, ['NOT' => ['lost_reason' => null]]]]) as $r) {
                $name = trim((string) $r['lost_reason']);
                if ($name !== '' && !countElementsInTable($T['motivos'], ['name' => $name])) {
                    $DB->insert($T['motivos'], ['name' => mb_substr($name, 0, 120), 'is_active' => 1, 'rank' => (++$i) * 10]);
                }
            }
        }

        // conta e contato a partir das oportunidades que já existem (por CNPJ válido)
        if (!countElementsInTable($T['contas'])) {
            Conta::backfill();
        }
        // modelos e automações prontos (desligados), só na primeira vez
        if (!countElementsInTable($T['modelos'])) {
            Modelo::seed();
        }
        if (!countElementsInTable($T['automacoes'])) {
            Automacao::seed();
        }
    }

    public static function uninstall(): void
    {
        global $DB;
        foreach (self::T as $table) {
            $DB->dropTable($table, true);
        }
    }
}
