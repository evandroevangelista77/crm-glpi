<?php

namespace GlpiPlugin\Crm;

use Plugin;
use Session;

/**
 * Seção "CRM" do menu lateral e endereços dos recursos do plugin.
 */
class Menu
{
    public const SECTOR = 'crm';

    public static function url(string $path): string
    {
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . '/plugins/crm' . $path;
    }

    /** Endereço relativo, como o menu do GLPI espera. */
    public static function page(string $path): string
    {
        return '/plugins/crm' . $path;
    }

    public static function fileVersion(string $path): string
    {
        $file = dirname(__DIR__) . '/public/' . $path;
        return PLUGIN_CRM_VERSION . '-' . (is_file($file) ? filemtime($file) : 0);
    }

    public static function css(): string
    {
        return "<link rel='stylesheet' href='" . htmlspecialchars(self::url('/css/crm.css') . '?m=' . self::fileVersion('css/crm.css'), ENT_QUOTES) . "'>";
    }

    public static function script(string $file): string
    {
        return \Html::script(self::url('/js/' . $file), ['version' => self::fileVersion('js/' . $file)], false);
    }

    /** Itens da seção CRM conforme os direitos. */
    public static function content(): array
    {
        $items = [];
        if (Session::haveRightsOr(Conversa::$rightname, [READ, Conversa::READALL])) {
            $items['funil'] = ['title' => 'Funil de vendas', 'page' => self::page('/front/funil.php'), 'icon' => 'ti ti-layout-kanban'];
            $items['atividades'] = ['title' => 'Atividades', 'page' => self::page('/front/atividades.php'), 'icon' => 'ti ti-checklist'];
            $items['agenda'] = ['title' => 'Agenda', 'page' => self::page('/front/agenda.php'), 'icon' => 'ti ti-calendar-event'];
            $items['entradas'] = ['title' => 'Entradas', 'page' => self::page('/front/entradas.php'), 'icon' => 'ti ti-inbox',
                'links' => Conversa::canCreate() ? ['add' => self::page('/front/entrada.php'), 'search' => self::page('/front/entradas.php')] : []];
            $items['leads'] = ['title' => 'Gestão de Leads', 'page' => self::page('/front/leads.php'), 'icon' => 'ti ti-user-star'];
            $items['conversas'] = ['title' => 'Conversas', 'page' => self::page('/front/conversas.php'), 'icon' => 'ti ti-message-2'];
            $items['contas'] = ['title' => 'Contas e contatos', 'page' => self::page('/front/contas.php'), 'icon' => 'ti ti-building'];
            $items['campanhas'] = ['title' => 'Campanhas', 'page' => self::page('/front/campanhas.php'), 'icon' => 'ti ti-speakerphone'];
            $items['dashboard'] = ['title' => 'Dashboard CRM', 'page' => self::page('/front/dashboard.php'), 'icon' => 'ti ti-chart-bar'];
            $items['analise'] = ['title' => 'Análise do funil', 'page' => self::page('/front/analise.php'), 'icon' => 'ti ti-chart-funnel'];
            $items['metas'] = ['title' => 'Metas e comissões', 'page' => self::page('/front/metas.php'), 'icon' => 'ti ti-target-arrow'];
            $items['config'] = ['title' => 'Configurações', 'page' => self::page('/front/config.php'), 'icon' => 'ti ti-settings'];
            if (Conversa::canConfigure()) {
                $items['admin'] = ['title' => 'Automações e modelos', 'page' => self::page('/front/admin.php'), 'icon' => 'ti ti-robot'];
            }
        }
        return $items;
    }

    public static function header(string $title, string $item): void
    {
        \Html::header($title, '', self::SECTOR, $item);
        echo self::css();
        echo self::assistant($item);
    }

    /**
     * Botão "Dúvida sobre CRM?" com o assistente da Central de Ajuda fechado no assunto CRM. Sem a Central (ou com o assunto
     * desligado em Configuração → "O assistente conversa com"), não mostra nada.
     */
    public static function assistant(string $screen = ''): string
    {
        if (!Plugin::isPluginActive('ajuda') || !class_exists(\GlpiPlugin\Ajuda\Embed::class)) {
            return '';
        }
        try {
            return \GlpiPlugin\Ajuda\Embed::assistant(['context' => ['subject' => Assistente::KEY, 'screen' => $screen]]);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** Subtítulos das telas do CRM (o mesmo texto em todo lugar). */
    public const SUBTITLES = [
        'entradas'   => 'Todas as entradas comerciais por canal (WhatsApp, e-mail, telefone, portal de licitação, indicação...), com tipo de cliente, documentos e etapa da esteira.',
        'entrada'    => 'Registre um pedido de orçamento, uma licitação ou qualquer contato comercial: canal, tipo de cliente, contato, empresa e documentos. Cliente público exige o edital.',
        'oportunidade' => 'Ficha completa: esteira de venda até o fechamento, dados do cliente e do pedido, documentos e linha do tempo. No fechamento, o CRM oferece abrir o ciclo financeiro.',
        'funil'      => 'Oportunidades abertas por etapa. Arraste o cartão para outra coluna para mudar a etapa; clique para ver o resumo na gaveta lateral. A tela se atualiza sozinha.',
        'atividades' => 'Tudo o que precisa ser feito: atrasadas, de hoje e das próximas. Cada oportunidade aberta deve ter uma próxima ação com data.',
        'agenda'     => 'Calendário das atividades, sessões e prazos. Assine no Google Agenda ou no Outlook pelo endereço do seu calendário.',
        'contas'     => 'Empresas e órgãos com seus contatos, oportunidades e receita. Importe planilhas e resolva duplicados.',
        'campanhas'  => 'Disparos de WhatsApp e e-mail para um público filtrado, com modelo, contagem e resultado.',
        'analise'    => 'Previsão por mês, conversão entre etapas, tempo em cada etapa, perdas por motivo e ganhos por canal e atendente.',
        'metas'      => 'Metas por vendedor e da equipe, atingimento do mês e comissão sobre as vendas ganhas.',
        'admin'      => 'Automações, modelos de mensagem, roleta, motivos de perda, campos, etiquetas, funis e inteligência artificial (desligada).',
        'leads'      => 'Leads captados nos eventos (Gestão de Eventos): acompanhe por evento, registre o contato, qualifique e converta em oportunidade do funil.',
        'conversas'  => 'Caixa de entrada do WhatsApp: converse com o cliente, atribua um atendente, ajuste o valor e mova a oportunidade pelo funil.',
        'dashboard'  => 'Pipeline, previsão, vendas e conversão no período, com comparação ao período anterior, funil, ranking de atendentes e motivos de perda.',
        'config'     => 'Etapas do funil, alertas sonoros e pop-up por tipo de evento, integração com o WhatsApp e as suas preferências pessoais.',
    ];

    /**
     * Cabeçalho padrão das telas: seção, título, subtítulo e ações à direita.
     * @param string $actions HTML dos botões/filtros do canto direito
     */
    public static function title(string $title, string $key, string $actions = '', string $crumb = 'CRM'): string
    {
        return "<div class='crm-title'><div><div class='crm-crumb'>" . self::e($crumb) . "</div><h2>" . self::e($title) . "</h2>"
            . (isset(self::SUBTITLES[$key]) ? "<div class='text-secondary small crm-subtitle'>" . self::e(self::SUBTITLES[$key]) . "</div>" : '')
            . "</div>" . ($actions ? "<div class='d-flex flex-wrap gap-2 align-items-center'>$actions</div>" : '') . "</div>";
    }

    public static function button(string $label, string $url, string $icon = 'ti-plus', string $cls = 'btn-primary'): string
    {
        return "<a class='btn $cls' href='" . self::e($url) . "'><i class='ti $icon me-1'></i>" . self::e($label) . "</a>";
    }

    public static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES);
    }

    public static function badge(string $label, string $color, string $icon = ''): string
    {
        return "<span class='badge crm-badge' style='--c:$color'>" . ($icon ? "<i class='ti $icon me-1'></i>" : '') . self::e($label) . "</span>";
    }
}
