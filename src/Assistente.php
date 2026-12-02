<?php

namespace GlpiPlugin\Crm;

use Plugin;

/**
 * Assistente do CRM: perguntas e respostas SÓ sobre o CRM, para a Central de Ajuda (gancho ajuda_assist).
 *
 *  - Assunto próprio: nas telas do CRM o chat abre "fechado" no assunto CRM (Embed com context.subject = 'crm'). Ele responde
 *    só com a base daqui e NÃO sabe de chamados, artigos gerais ou formulários: pergunta de outro assunto recebe um aviso.
 *  - Na conversa geral do Portal, responde apenas quando a pergunta é claramente do CRM (claims) e nunca "rouba" pergunta de chamado.
 *  - Duas fontes: (1) o conhecimento escrito (self::topics(), tirado do manual do CRM) e (2) dados ao vivo, sempre com as permissões
 *    de quem pergunta: oportunidades, funil, leads e, por causa da integração com o Ciclo Financeiro, os CLIENTES FECHADOS
 *    (vendas ganhas) com o ciclo de cada um: código, situação e fase atual.
 *
 * Sem a Central de Ajuda o plugin segue normal: ninguém chama esta classe.
 */
class Assistente
{
    public const KEY = 'crm';

    /** Registro para $PLUGIN_HOOKS['ajuda_assist']['crm']. */
    public static function registration(): array
    {
        return [
            'key' => self::KEY, 'subject' => self::KEY, 'subject_name' => 'CRM',
            'name' => 'CRM: oportunidades, funil, leads e clientes fechados', 'icon' => 'ti-message-2', 'color' => '#10b981', 'first' => true,
            'desc' => 'Tira dúvidas só sobre o CRM (entradas, esteira, funil, leads, conversas, relatórios, alertas) e consulta, com as suas permissões, oportunidades, '
                . 'o funil e os clientes fechados com o ciclo financeiro de cada um. Nas telas do CRM o assistente é fechado neste assunto: não responde sobre chamados.',
            'answer' => fn (string $q, bool $strict = false): ?array => self::answer($q, $strict),
            'claims' => fn (string $q): bool => self::claims($q),
            'examples' => fn (): array => self::examples(),
            'snapshot' => fn (): ?array => self::snapshot(),
            'pulse' => fn (): string => self::pulse(),
        ];
    }

    /** O que está acontecendo agora no CRM: funil por etapa com os cards, vendas recentes, quem está mais perto de fechar e pontos de atenção. */
    public static function snapshot(): ?array
    {
        if (!Conversa::canView()) {
            return null;
        }
        [$t1, $a1] = self::funnel();
        [$t2, $a2] = self::closest();
        $latest = self::closedClients('');
        $lines = array_slice(explode("\n", $latest[0]), 0, 5);
        return [$t1 . "\n\n" . $t2 . "\n\n" . implode("\n", $lines), array_slice(array_merge($a2, $a1), 0, 6), []];
    }

    /** Uma linha com o momento: abertas, valor, vendas dos últimos 30 dias. */
    public static function pulse(): string
    {
        if (!Conversa::canView()) {
            return '';
        }
        $t = Conversa::getTable();
        $open = self::rows(["$t.status" => Conversa::OPEN]);
        $won = self::rows(["$t.status" => Conversa::WON, ["$t.date_closed" => ['>=', date('Y-m-d 00:00:00', strtotime('-30 days'))]]]);
        return count($open) . ' oportunidade(s) abertas · ' . self::money(array_sum(array_map(fn ($r) => (float) $r['value'], $open))) . ' em aberto · ' . count($won) . ' venda(s) fechada(s) em 30 dias';
    }

    // ------------------------------------------------------------------ texto

    public static function fold(string $s): string
    {
        return strtr(mb_strtolower(trim($s)), ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c']);
    }

    private const STOP = ['a', 'o', 'as', 'os', 'um', 'uma', 'uns', 'umas', 'de', 'do', 'da', 'dos', 'das', 'para', 'pra', 'pro', 'por', 'no', 'na', 'nos', 'nas', 'meu', 'minha', 'meus', 'minhas',
        'e', 'ou', 'esse', 'essa', 'este', 'esta', 'esses', 'essas', 'ao', 'aos', 'pelo', 'pela', 'em', 'eu', 'me', 'se', 'que', 'com', 'sem', 'ja', 'so', 'mais', 'muito', 'tem', 'ter', 'sao', 'ser', 'foi', 'vai', 'esta', 'estao'];

    /** Radicais (5 letras) das palavras úteis: "registrar", "registro" e "registrei" se encontram. */
    private static function stems(string $s): array
    {
        $out = [];
        foreach (preg_split('/[^a-z0-9]+/', self::fold($s)) ?: [] as $w) {
            if ($w === '' || in_array($w, self::STOP, true)) {
                continue;
            }
            $out[] = strlen($w) > 5 ? substr($w, 0, 5) : (strlen($w) === 5 && str_ends_with($w, 's') ? substr($w, 0, 4) : $w);
        }
        return array_values(array_unique($out));
    }

    private const TICKET_RE = '/\b(chamad\w*|tickets?|incidentes?)\b/';
    private const CRM_WORDS_RE = '/\b(crm|oportunidade\w*|funil|leads?|ciclos? financeiro\w*|venda\w* (ganha|fechada)\w*|edital|esteira)\b/';
    /** Termos que só existem no CRM (ou no ciclo que ele alimenta): pergunta com eles é do assunto. */
    private const ANCHOR_RE = '/\b(crm|oportunidade\w*|funil( de vendas)?|esteira|leads?|gestao de leads|aviso de fechamento|pipeline|previsao ponderada|renegociacao|edital|editais|atas? de reuniao|ciclos? financeiro\w*|ciclos?|'
        . 'clientes? fechad\w*|clientes? (que )?fecha\w*|clientes? ganh\w*|vendas? (ganha|fechada|concretizada)\w*|vendas? perdida\w*|fechamos|fechou|quem fechou|webhook|proximas? acoes?|sem proxima acao|campanhas? de (whatsapp|e-?mail)|roleta de atendentes|opt-?out|aceite (online|da proposta)|metas e comissoes|analise do funil|automacoes? do crm|agenda do crm|ticket medio|taxa de conversao|cf[- ]?0*\d+|op[- ]?0*\d+)\b/';

    /** A pergunta é do assunto CRM? (usada na conversa geral do Portal e para avisar nas telas de outros assuntos) */
    public static function claims(string $q): bool
    {
        $f = self::fold($q);
        // chamado é de outro assunto, sempre (mesmo citando cliente ou oportunidade)
        if (preg_match(self::TICKET_RE, $f)) {
            return false;
        }
        // termos do assunto ou uma pergunta que a base escrita responde com segurança (usado para avisar nas telas de outros assuntos)
        return self::anchored($q) || self::topicAnswer($q, $f, false, false) !== null;
    }

    /** Só os termos que são do assunto (gate da conversa geral do Portal: nunca responde pergunta de outro lugar). */
    public static function anchored(string $q): bool
    {
        $f = self::fold($q);
        return !preg_match(self::TICKET_RE, $f) && (bool) preg_match(self::ANCHOR_RE, $f);
    }

    // ------------------------------------------------------------------ resposta

    /** @return array{0:string,1:array,2?:array}|null texto, ações e atalhos; null = não é com o CRM */
    public static function answer(string $q, bool $strict = false, bool $lenient = true): ?array
    {
        if (!Conversa::canView()) {
            return $strict ? ['Seu perfil não tem o direito CRM, por isso não consigo consultar nem explicar o CRM para você. Peça ao administrador para liberar em Administração → Perfis → aba CRM.', []] : null;
        }
        $f = self::fold($q);
        $hasTicket = (bool) preg_match(self::TICKET_RE, $f);
        if ($strict) {
            // pergunta de chamado dentro do CRM nunca é respondida aqui: o núcleo avisa que é outro assunto
            if ($hasTicket) {
                return null;
            }
        } elseif (!self::anchored($q)) {
            return null;
        }
        // "como aprendo a usar o CRM?": a trilha de aprendizado (artigos da base)
        if (class_exists(\GlpiPlugin\Ajuda\Training::class) && \GlpiPlugin\Ajuda\Training::isLearn($q) && ($strict || preg_match('/\bcrm\b/', $f))) {
            return \GlpiPlugin\Ajuda\Training::learn('crm');
        }
        if (preg_match('/^(oi|ola|bom dia|boa tarde|boa noite|ajuda|help|menu|o que voce (sabe|faz|responde)|o que posso perguntar|no que voce (ajuda|pode ajudar)|com o que voce ajuda)\W*$/', $f)) {
            return self::help();
        }
        try {
            if (($d = self::dynamic($q, $f))) {
                return $d;
            }
        } catch (\Throwable $e) {
            \Toolbox::logInFile('crm', 'Assistente (dados) falhou: ' . $e->getMessage() . "\n");
        }
        return self::topicAnswer($q, $f, $strict, $lenient);
    }

    /** Resumo do que o assistente sabe, com um atalho por grupo. */
    private static function help(): array
    {
        $text = "Eu respondo só sobre o CRM. Posso explicar como usar cada tela e consultar, com as suas permissões, as oportunidades, o funil, os leads e os clientes fechados com o ciclo financeiro de cada um.\n\n"
            . "Alguns exemplos:\n• \"Quais clientes fecharam este mês?\"\n• \"Como está o ciclo da <cliente>?\"\n• \"Quanto tenho em aberto no funil?\"\n• \"Como registro uma entrada de cliente público?\"\n• \"Por que não consigo marcar a venda como ganha?\"";
        return [$text, [], self::chips(array_keys(self::topics()), 6)];
    }

    // ------------------------------------------------------------------ conhecimento (do manual do CRM)

    public const GROUPS = [
        'visao' => ['O CRM em geral', 'ti-info-circle'], 'leads' => ['Leads de eventos', 'ti-user-star'], 'entradas' => ['Entradas e clientes', 'ti-inbox'],
        'esteira' => ['Esteira de venda', 'ti-route'], 'ficha' => ['Ficha da oportunidade', 'ti-file-description'], 'funil' => ['Funil de vendas', 'ti-layout-kanban'],
        'conversas' => ['Conversas e WhatsApp', 'ti-brand-whatsapp'], 'dash' => ['Dashboard', 'ti-chart-bar'], 'rel' => ['Relatórios', 'ti-file-type-pdf'],
        'alertas' => ['Alertas', 'ti-bell-ringing'], 'config' => ['Configuração e instalação', 'ti-settings'], 'ciclo' => ['Fechamento e ciclo financeiro', 'ti-recycle'],
        'ativ' => ['Atividades e agenda', 'ti-checklist'], 'prop' => ['Propostas e aceite online', 'ti-file-invoice'], 'contas' => ['Contas e importação', 'ti-building'],
        'auto' => ['Automações e campanhas', 'ti-robot'], 'gestao' => ['Metas e análise', 'ti-chart-line'], 'o365' => ['Microsoft 365 e celular', 'ti-brand-office'],
        'erros' => ['Quando algo não funciona', 'ti-alert-triangle'],
    ];

    /**
     * Assuntos do CRM. Formato: chave => [grupo, pergunta (título), palavras-chave, texto, botões [rótulo, ícone, caminho]].
     * O título também vale como palavra-chave. Cada palavra-chave é uma frase: todas as palavras dela precisam estar na pergunta (em qualquer ordem).
     */
    public static function topics(): array
    {
        $T = [];
        $add = function (string $key, string $group, string $title, array $kw, string $text, array $btn = []) use (&$T): void {
            $T[$key] = [$group, $title, $kw, $text, $btn];
        };
        $funil = ['Abrir o funil', 'ti-layout-kanban', '/front/funil.php'];
        $entradas = ['Abrir as entradas', 'ti-inbox', '/front/entradas.php'];
        $nova = ['Nova entrada', 'ti-plus', '/front/entrada.php'];
        $leads = ['Gestão de Leads', 'ti-user-star', '/front/leads.php'];
        $dash = ['Abrir o dashboard', 'ti-chart-bar', '/front/dashboard.php'];
        $conv = ['Abrir as conversas', 'ti-message-2', '/front/conversas.php'];
        $config = ['Abrir as configurações', 'ti-settings', '/front/config.php'];

        // ---- visão geral
        $add('oque_e', 'visao', 'O que é o CRM e para que serve?', ['o que e crm', 'para que serve crm', 'o que faz crm', 'o que o crm entrega', 'sobre crm', 'funcionalidades crm', 'resumo crm', 'apresentar crm'],
            "O CRM conduz o trabalho comercial do primeiro contato até o envio do cliente para o Ciclo Financeiro: capta o lead (inclusive os dos eventos), registra a entrada por qualquer canal, anda com a oportunidade pela esteira de venda, guarda documentos e atas, conversa com o cliente pelo WhatsApp e entrega a venda pronta ao Financeiro.\nTambém tem funil (Kanban), dashboard, relatórios em PDF e CSV e alertas com som e pop-up.\nEle não substitui o ERP nem o sistema de assinatura: controla quem pediu, quem atende, em que etapa está, quanto tempo levou e o que foi anexado.", [$funil, $dash]);
        $add('fluxo', 'visao', 'Qual é o fluxo completo do cliente no CRM?', ['fluxo completo', 'do lead ao ciclo', 'caminho do cliente', 'passo a passo do crm', 'como funciona o crm', 'visao geral do processo', 'processo comercial'],
            "O caminho, na ordem:\n1. O Marketing capta o lead no evento (Gestão de Eventos) e envia ao CRM.\n2. O Comercial trabalha o lead em Gestão de Leads (novo → contatado → qualificado) e converte em oportunidade. Contatos de WhatsApp, e-mail, telefone ou portal entram direto por Entradas.\n3. A oportunidade anda pela esteira: Entrada → Qualificação → (Análise do edital, só público) → Elaboração do orçamento → Orçamento enviado → Negociação → Fechamento → Venda.\n4. Em Fechamento o CRM pergunta se pode seguir para o ciclo financeiro e abre o ciclo com todos os documentos.\n5. Ao marcar como ganha, o CRM confere o CNPJ (e o contrato, se houver Customer 360), toca o alerta e leva ao mesmo ciclo.\n6. Se algo estiver errado, o Ciclo devolve a oportunidade para Renegociação e ajustes e o ciclo fica interrompido até ela seguir de novo.", [$funil]);
        $add('onde_fica', 'visao', 'Onde ficam as telas do CRM?', ['onde fica crm', 'menu do crm', 'onde acho crm', 'telas do crm', 'itens do menu crm', 'como acessar crm', 'onde encontro funil'],
            "No menu lateral do GLPI há a seção CRM com: Funil de vendas, Entradas, Gestão de Leads, Conversas, Dashboard CRM e Configurações. Quem não tem o direito CRM não vê o menu: peça ao administrador para liberar em Administração → Perfis → aba CRM.", [$funil, $entradas]);
        $add('permissoes', 'visao', 'Quais são as permissões do CRM e quem pode o quê?', ['permissao crm', 'permissoes crm', 'direitos do crm', 'quem pode crm', 'perfil do crm', 'aba crm no perfil', 'acesso ao crm', 'nao vejo menu crm', 'nao tenho acesso ao crm', 'liberar crm', 'quem pode ver dashboard', 'quem pode ver funil', 'quem pode editar oportunidade', 'perfil atendente', 'perfil gerente comercial'],
            "O CRM usa um direito próprio, na aba CRM de cada perfil (Administração → Perfis):\n• Ler: ver menu, funil, entradas, oportunidades, leads, conversas e dashboard (só o que a pessoa pode enxergar).\n• Criar: registrar entradas, converter leads e abrir o ciclo financeiro.\n• Atualizar: editar dados, mover pela esteira, anexar documentos e atas, atribuir atendente, ganhar ou perder. Com Atualizar nas configurações do GLPI, também vê as abas administrativas de Configurações.\n• Excluir permanentemente: exclusão definitiva.\n• Ver conversas de todos: enxergar as oportunidades de todos os atendentes.\nPerfis sugeridos: atendente (Ler, Criar, Atualizar), gerente comercial (+ Ver conversas de todos), administrador (tudo) e consulta (só Ler).");
        $add('visibilidade', 'visao', 'Por que não vejo as oportunidades dos meus colegas?', ['nao vejo oportunidades dos colegas', 'ver conversas de todos', 've conversas de todos', 'quem ve conversas todos', 'oportunidades de outros atendentes', 'so vejo as minhas', 'visibilidade das oportunidades', 'ver oportunidades de todos', 'oportunidade sumiu'],
            "Sem a permissão \"Ver conversas de todos\" você enxerga só as oportunidades atribuídas a você e as que estão sem atendente. Funil, entradas, conversas, dashboard, relatórios e alertas seguem a mesma regra. O gerente comercial, com essa permissão, vê o conjunto. Para liberar, o administrador marca a permissão no seu perfil (Administração → Perfis → aba CRM).");

        // ---- leads
        $add('lead_o_que', 'leads', 'O que é a Gestão de Leads?', ['gestao de leads', 'o que e lead', 'leads de eventos', 'onde ficam os leads', 'tela de leads', 'lead do evento'],
            "Gestão de Leads reúne os contatos captados nos eventos (plugin Gestão de Eventos). O Comercial contata, qualifica e converte em oportunidade. Há quatro cartões de totais (todos, novos sem contato, quentes e convertidos), atalhos por evento, filtros por situação, temperatura e busca e uma gaveta lateral com o resumo de cada lead.", [$leads]);
        $add('lead_situacoes', 'leads', 'Quais são as situações do lead?', ['situacoes do lead', 'status do lead', 'lead novo contatado qualificado', 'lead convertido', 'lead descartado', 'lead qualificado'],
            "• Novo: chegou do evento e ninguém falou com o contato.\n• Contatado: o comercial fez o primeiro contato.\n• Qualificado: há interesse real e perfil de compra, pronto para virar oportunidade.\n• Convertido: virou oportunidade do funil (o lead guarda o vínculo com a ficha).\n• Descartado: sem interesse, fora do perfil ou duplicado.\nTroque a situação na própria lista ou na gaveta do lead.", [$leads]);
        $add('lead_enviar', 'leads', 'Como envio os leads de um evento para o CRM?', ['enviar leads para o crm', 'enviar leads do evento', 'mandar leads para crm', 'leads captados no evento', 'cadastrar lead no evento', 'botao enviar leads'],
            "No plugin Gestão de Eventos: abra o evento, aba Marketing, bloco Leads captados. Cadastre cada lead (nome, empresa, cargo, e-mail, telefone, interesse e temperatura) e clique em Enviar leads para o CRM, no cartão Leads do evento, e confirme. Só os leads com situação Novo são enviados; cada um passa a Enviado ao CRM e o CRM dispara o alerta de novo lead. O mesmo e-mail (ou nome + empresa) no mesmo evento só entra uma vez.");
        $add('lead_converter', 'leads', 'Como converto um lead em oportunidade?', ['converter lead', 'lead virar oportunidade', 'transformar lead em oportunidade', 'converter em oportunidade', 'lead para oportunidade'],
            "Na lista ou na gaveta do lead, clique em Converter em oportunidade (precisa do direito Criar). O CRM cria a oportunidade como cliente privado, canal Presencial / evento, com contato, empresa, e-mail e telefone do lead, assunto \"Lead do evento … · interesse\" e as observações do evento. Ela entra na primeira etapa e o lead vira Convertido. Se o cliente for órgão público, edite a ficha depois: mude o tipo para Público, informe o nº do edital e anexe o edital.", [$leads]);
        $add('lead_temperatura', 'leads', 'O que significam lead quente, morno e frio?', ['lead quente', 'lead morno', 'lead frio', 'temperatura do lead', 'leads quentes'],
            "Temperatura é a prioridade de contato: Quente = pronto para comprar; Morno = tem interesse, sem urgência; Frio = curioso. Os quentes e os novos são a prioridade da Gestão de Leads, e o cartão Leads quentes abre a lista deles.", [$leads]);
        $add('lead_duplicado', 'leads', 'Por que o CRM disse que o lead já estava lá?', ['lead duplicado', 'lead ja estava', 'lead recorrente', 'lead repetido', 'enviei de novo leads'],
            "É a regra de duplicidade: o mesmo e-mail (ou, sem e-mail, o mesmo nome e empresa) no mesmo evento só entra uma vez. A mensagem final informa quantos já estavam no CRM. O mesmo contato pode aparecer em eventos diferentes; na gaveta do lead aparece o aviso de lead recorrente.");

        // ---- entradas
        $add('entrada_nova', 'entradas', 'Como registro uma nova entrada?', ['registrar entrada', 'nova entrada', 'criar entrada', 'cadastrar entrada', 'cadastrar oportunidade', 'criar oportunidade', 'registrar pedido de orcamento', 'novo contato comercial', 'registrar cliente', 'cadastrar cliente'],
            "CRM → Entradas → Nova entrada (precisa do direito Criar):\n1. Escolha o canal de entrada e o tipo de cliente (privado ou público).\n2. Preencha o nome do contato e ao menos e-mail ou telefone; informe empresa, CNPJ, assunto, valor estimado e prazo de resposta.\n3. Anexe os documentos que já tiver (pedido de orçamento, edital...).\n4. Clique em Registrar entrada.\nA oportunidade entra na primeira etapa da esteira, o alerta de novo lead toca e você vai direto para a ficha.", [$nova, $entradas]);
        $add('entrada_canais', 'entradas', 'Quais são os canais de entrada?', ['canais de entrada', 'canal de entrada', 'whatsapp email telefone', 'portal de licitacao canal', 'origem da oportunidade', 'de onde vem o cliente'],
            "WhatsApp, E-mail, Telefone, Site / formulário, Portal de compras / licitação, Indicação, Marketing / anúncio, Presencial / evento e Outros. Cada canal tem ícone e cor próprios, que aparecem na lista, no funil e nos gráficos do dashboard.", [$entradas]);
        $add('entrada_publico', 'entradas', 'O que muda no cliente público e por que o edital é obrigatório?', ['cliente publico', 'edital obrigatorio', 'orgao publico', 'anexar edital', 'numero do edital', 'data da sessao pregao', 'licitacao pregao entrada', 'analise do edital'],
            "Cliente público (órgão) exige o edital: sem um documento do tipo Edital a entrada não é registrada. Ele também ganha o número do edital (segue para o ciclo como nº do RO), a data da sessão/pregão e a etapa Análise do edital na esteira. Na lista de entradas, um selo vermelho Edital avisa quando um cliente público está sem edital.");
        $add('entrada_campos', 'entradas', 'Quais campos são obrigatórios na entrada?', ['campos obrigatorios entrada', 'o que preencher na entrada', 'campos da entrada', 'obrigatorio registrar entrada', 'nome do contato obrigatorio'],
            "Obrigatórios: o nome do contato e ao menos o e-mail ou o telefone (com DDI e DDD, só números). Se informados, o e-mail e o CNPJ precisam ser válidos. Cliente público também exige o edital anexado. O restante é opcional ao registrar: empresa, CNPJ, assunto, valor estimado (pondera a previsão e vira o valor do ciclo), prazo de resposta e observações.");
        $add('entrada_cnpj', 'entradas', 'Por que o CRM recusa o CNPJ?', ['cnpj invalido', 'cnpj recusado', 'validar cnpj', 'digitos verificadores', 'cnpj antigo', 'formato do cnpj', 'cnpj obrigatorio', 'preencher cnpj'],
            "O CNPJ precisa ter 14 dígitos e dígitos verificadores corretos; ele é gravado com máscara. É opcional ao registrar, mas obrigatório para ganhar a venda, porque é a chave que liga o contrato à conta do cliente. Um CNPJ antigo e inválido continua aceito enquanto não for alterado. Corrija na ficha, em Dados da oportunidade.");
        $add('entrada_docs', 'entradas', 'Quais documentos posso anexar e de que tamanho?', ['tipos de documento', 'formatos aceitos', 'tamanho do arquivo', 'limite de arquivo', 'documentos da oportunidade', 'anexar documento oportunidade', 'quais arquivos aceita', 'quais documentos anexar', 'documentos que posso anexar'],
            "Tipos: Pedido de orçamento, Edital, Orçamento (nossa proposta), Proposta técnica, Pedido de compra / PO, Contrato, Ata de reunião e Outros. Formatos: PDF, Word, Excel, PowerPoint, OpenDocument, txt, csv, xml, zip, png, jpg, jpeg, eml e msg, até 20 MB por arquivo. Os arquivos ficam na pasta de arquivos do GLPI, fora do endereço público, com nome aleatório.");
        $add('entrada_lista', 'entradas', 'Como uso a lista de entradas e os filtros?', ['lista de entradas', 'filtrar entradas', 'buscar oportunidade', 'filtro por canal', 'situacao abertas fechadas', 'entradas fechadas', 'procurar cliente', 'pesquisar entrada'],
            "CRM → Entradas. Botões Todos / Privados / Públicos (com a quantidade), filtro por Canal, Situação (Abertas, que é o padrão, Fechadas, que inclui ganhas e perdidas, ou Todas) e busca por contato, empresa, e-mail, telefone ou assunto. Clique na linha para abrir a ficha. A lista mostra até 300 registros, os mais novos primeiro.", [$entradas]);
        $add('entrada_contratacao', 'entradas', 'O que é "como será contratado"?', ['como sera contratado', 'negociacao direta', 'licitacao', 'pregao', 'ata de registro de preco', 'tipo de negociacao'],
            "É a forma de contratar a venda: Negociação direta (padrão para privados), Licitação, Pregão (padrão para públicos) ou Ata de registro de preço. A informação segue para o ciclo financeiro como tipo de negociação.");

        // ---- esteira
        $add('esteira_etapas', 'esteira', 'Quais são as etapas da esteira de venda?', ['etapas da esteira', 'etapas do funil', 'esteira de venda', 'quais etapas', 'probabilidade por etapa', 'ordem das etapas', 'colunas do funil'],
            "As etapas padrão (editáveis em Configurações → Etapas do funil):\n1. Entrada (10%)\n2. Qualificação (20%)\n3. Análise do edital (25%, só clientes públicos)\n4. Elaboração do orçamento (40%)\n5. Orçamento enviado (55%)\n6. Negociação (70%)\n7. Renegociação e ajustes (60%): para onde o Ciclo devolve a oportunidade\n8. Fechamento (90%): dispara o aviso de fechamento\nDepois vem a Venda (ganha) ou a Perdida.", [$funil]);
        $add('esteira_mover', 'esteira', 'Como mudo a oportunidade de etapa?', ['mudar de etapa', 'avancar etapa', 'mover oportunidade', 'mover para etapa', 'passar para proxima etapa', 'botao avancar', 'ir para o fechamento', 'pular etapa', 'arrastar cartao', 'passo oportunidade proxima etapa', 'passar oportunidade etapa seguinte', 'como avanco oportunidade', 'nao consigo passar etapa', 'nao consigo mover etapa', 'nao consigo mudar etapa', 'nao consigo mover oportunidade'],
            "Há quatro formas: (1) botão azul Avançar para …, que vai para a próxima etapa da ordem; (2) seletor Mover para…, que escolhe qualquer etapa (avançar, voltar ou pular); (3) clique no passo da esteira (os círculos numerados); (4) arrastar o cartão entre as colunas do funil.\nAtenção: a partir de Negociação o botão Avançar leva a Renegociação e ajustes; para ir direto ao Fechamento use Mover para…, clique no passo Fechamento ou arraste o cartão. Cada mudança é gravada no histórico e dispara o alerta do tipo da etapa.", [$funil]);
        $add('esteira_tipo', 'esteira', 'Para que servem o tipo e a probabilidade da etapa?', ['tipo da etapa', 'probabilidade da etapa', 'previsao ponderada etapa', 'tipo pre venda negociacao fechamento', 'alerta da etapa'],
            "O tipo (Pré-venda, Negociação, Pós-venda ou Fechamento) define o alerta disparado quando a oportunidade entra na etapa; o tipo Fechamento dispara o aviso de fechamento e a pergunta sobre o ciclo. A probabilidade (0 a 100%) pondera o valor: valor × probabilidade de cada oportunidade aberta forma a previsão ponderada do dashboard e dos relatórios.");
        $add('esteira_regras', 'esteira', 'Que regras o CRM aplica na esteira?', ['regras da esteira', 'regras do crm', 'o que precisa para fechar', 'exigencias para ganhar', 'regras de fechamento', 'validacoes'],
            "• Registrar entrada: nome do contato e e-mail ou telefone; e-mail e CNPJ válidos, se informados.\n• Cliente público: edital anexado.\n• Ir para uma etapa: ela precisa valer para o tipo do cliente (Análise do edital só existe para públicos).\n• Ir para o Fechamento: confirmar \"Tem certeza que pode seguir para a esteira do ciclo financeiro?\".\n• Ganhar a venda: CNPJ válido (e, com o Customer 360 ativo, início e duração do contrato).\n• Perder: informar o motivo.\n• Voltar antes do Fechamento com ciclo aberto: o ciclo é interrompido.");
        $add('esteira_voltar', 'esteira', 'O que acontece se eu voltar a oportunidade para uma etapa anterior?', ['voltar etapa', 'voltar oportunidade', 'retroceder etapa', 'etapa anterior', 'voltar para negociacao', 'voltei a oportunidade'],
            "Você pode voltar para qualquer etapa com Mover para…. Se já existe ciclo financeiro em andamento e a etapa for anterior ao Fechamento, o ciclo é interrompido automaticamente (as fases param e o SLO deixa de contar). Ele só é liberado quando a oportunidade seguir de novo para o Fechamento ou for ganha.");
        $add('esteira_configurar', 'esteira', 'Como edito as etapas do funil?', ['editar etapas', 'configurar etapas', 'criar etapa', 'nova etapa', 'renomear etapa', 'desativar etapa', 'alterar probabilidade'],
            "CRM → Configurações → Etapas do funil (precisa de Atualizar no CRM e nas configurações do GLPI): ordem, nome, tipo, para quem vale, probabilidade e se está ativa; há uma linha em branco para criar etapa. Não renomeie nem desative Renegociação e ajustes sem necessidade: é para ela que o Ciclo devolve a oportunidade (sem ela, a devolução vai para uma etapa de negociação).", [$config]);

        // ---- ficha
        $add('ficha_o_que', 'ficha', 'O que tem na ficha da oportunidade?', ['ficha da oportunidade', 'abrir ficha', 'tela da oportunidade', 'dados da oportunidade', 'o que tem na ficha'],
            "A ficha reúne o cliente, o pedido, a esteira, o cartão Aviso de fechamento, os dados do contrato, os documentos, as atas e a linha do tempo (últimos 12 eventos). No topo ficam os botões Relatório da negociação e Conversa, os selos (tipo de cliente, situação, canal, atendente, valor) e as ações de etapa.");
        $add('ficha_editar', 'ficha', 'Como edito os dados da oportunidade?', ['editar oportunidade', 'alterar dados da oportunidade', 'mudar valor', 'alterar cliente', 'corrigir dados', 'salvar dados da oportunidade', 'trocar tipo de cliente', 'mudo valor', 'alterar valor', 'trocar valor', 'corrigir valor'],
            "Na ficha, em Dados da oportunidade, altere canal, tipo de cliente, forma de contratação, contato, empresa, CNPJ, e-mail, telefone, assunto, valor, prazo, edital e observações, e salve (precisa de Atualizar). Mudar o tipo para Público habilita o edital e a Análise do edital; se a etapa atual deixar de valer, a oportunidade volta à primeira etapa que vale.");
        $add('ficha_docs', 'ficha', 'Como anexo, vejo ou removo documentos da oportunidade?', ['anexar documento', 'adicionar documento', 'remover documento', 'excluir documento', 'visualizar documento', 'baixar documento', 'documentos da ficha'],
            "Na ficha, bloco Documentos: escolha o tipo, selecione o arquivo e clique em Anexar. O nome faz o download, o olho pré-visualiza PDF e imagens e a lixeira remove (com confirmação). Tudo o que estiver aqui vai para o Ciclo Financeiro no fechamento.");
        $add('ficha_atas', 'ficha', 'Como registro uma ata de reunião?', ['ata de reuniao', 'registrar ata', 'criar ata', 'ata vazia', 'reuniao com cliente', 'participantes da reuniao'],
            "Na ficha, em Registrar ata de reunião, informe título, data e hora, duração, tipo (presencial, videoconferência, telefone ou outro), participantes, resumo, decisões e, se tiver, o arquivo da ata. É preciso informar um resumo ou anexar um arquivo: ata vazia é recusada. A duração soma no relatório da negociação e o arquivo entra também na lista de documentos.");
        $add('ficha_valor', 'ficha', 'Como o valor da oportunidade é usado?', ['valor da oportunidade', 'valor estimado', 'atualizar valor', 'itens da oportunidade', 'valor do ciclo'],
            "Mantenha o Valor (R$) atualizado: ele pondera a previsão (valor × probabilidade da etapa) e vira o valor do ciclo financeiro. Quando a oportunidade tem itens, o valor passa a ser a soma deles.");
        $add('ficha_itens', 'ficha', 'Como incluo itens (SKU) na proposta da oportunidade?', ['itens da proposta', 'incluir itens', 'adicionar item', 'sku da proposta', 'catalogo de skus', 'item da oportunidade', 'quantidade e preco do item', 'sku nao vendavel'],
            "Na ficha, bloco de itens da proposta: com o plugin Catálogo de SKUs ativo o SKU é conferido (precisa existir e estar vendável) e a descrição e a unidade vêm do catálogo; sem o catálogo o item é texto livre. Com itens, o valor da oportunidade é a soma deles. Fechar a venda é recusado se algum SKU da proposta deixou de poder vender, e o Customer 360 copia os itens para o contrato da venda ganha.");
        $add('ficha_contrato', 'ficha', 'O que são os dados do contrato?', ['dados do contrato', 'inicio do contrato', 'duracao do contrato', 'aviso previo', 'tipo do contrato', 'novo renovacao aditivo', 'customer 360 contrato'],
            "Tipo do contrato (Novo, Renovação ou Aditivo), Início, Duração em meses (0 a 240) e Aviso prévio em dias (0 a 720, usado nos avisos de renovação). Com o plugin Customer 360 ativo, o início e a duração são obrigatórios para ganhar a venda, porque é com eles que o contrato é criado na conta do cliente.");
        $add('ficha_ganhar', 'ficha', 'Como marco a venda como ganha?', ['marcar como ganha', 'ganhar venda', 'concretizar venda', 'fechar venda', 'venda ganha', 'marcar venda', 'ganho', 'concretizar'],
            "Na ficha, clique em Marcar como ganha (ou no passo Venda da esteira, ou arraste o cartão para a faixa verde Ganho do funil) e confirme. O CRM confere o CNPJ válido (e, com o Customer 360, o início e a duração do contrato); se faltar algo ele diz o que preencher. Dando certo: a venda vira Ganha, toca o alerta Venda fechada, aparece a animação com confete e você vai para o mesmo ciclo financeiro (se já existia, é reaproveitado e, se estava interrompido, é liberado; se não existia, é criado na hora).", [$funil]);
        $add('ficha_perder', 'ficha', 'Como marco a oportunidade como perdida?', ['marcar como perdida', 'perder oportunidade', 'oportunidade perdida', 'motivo da perda', 'cliente desistiu', 'dar como perdido'],
            "Na ficha use Perdida (ou arraste o cartão para a faixa vermelha Perdido do funil) e informe o motivo. A oportunidade sai do funil aberto, toca o alerta Oportunidade perdida e o motivo entra no ranking de perdas do dashboard. Desde a 0.11 o motivo é escolhido de uma lista cadastrada pelo administrador (com complemento em texto, se quiser).");
        $add('ficha_reabrir', 'ficha', 'Como reabro uma oportunidade ganha ou perdida?', ['reabrir oportunidade', 'reabrir conversa', 'reabrir venda', 'desfazer perda', 'voltar oportunidade perdida'],
            "Em oportunidades ganhas ou perdidas os botões de etapa somem e a ficha fica para consulta e para anexar documentos e atas. Para reabrir, vá em Conversas, abra a conversa e use Reabrir conversa.", [$conv]);
        $add('ficha_atendente', 'ficha', 'Como atribuo um atendente à oportunidade?', ['atribuir atendente', 'trocar atendente', 'definir atendente', 'responsavel da oportunidade', 'sem atendente', 'distribuir oportunidades', 'passar para outro vendedor'],
            "Em Conversas, no painel Detalhes à direita, escolha o Atendente. Ele recebe o alerta \"Conversa atribuída a você\" (e o e-mail, se as notificações do GLPI estiverem ligadas). Oportunidades sem atendente aparecem com selo vermelho no funil e no cartão Sem atendente do dashboard, para distribuir.", [$conv]);

        // ---- funil
        $add('funil_o_que', 'funil', 'Como funciona o funil de vendas?', ['funil de vendas', 'como funciona o funil', 'kanban', 'colunas do funil', 'tela do funil', 'quadro de oportunidades'],
            "CRM → Funil de vendas mostra as oportunidades abertas em colunas, uma por etapa, com a quantidade, o valor somado e a probabilidade de cada coluna. Clique em um cartão para ver o resumo na gaveta lateral (com Abrir ficha e Conversa) e arraste para outra coluna para mudar a etapa. A tela se atualiza sozinha.", [$funil]);
        $add('funil_arrastar', 'funil', 'Como arrasto cartões no funil, ganho ou perco uma venda?', ['arrastar cartao', 'arrastar no funil', 'faixa ganho', 'faixa perdido', 'ganhar no funil', 'perder no funil', 'soltar cartao'],
            "Arraste o cartão para outra coluna para mudar de etapa (volta sozinho se o servidor recusar). Se a coluna for o Fechamento, aparece a pergunta de envio ao ciclo. Para ganhar, arraste para a faixa verde \"Solte aqui para marcar como Ganho\" (confere CNPJ e contrato e leva ao ciclo); para perder, a faixa vermelha Perdido (pede o motivo).", [$funil]);
        $add('funil_filtros', 'funil', 'Como filtro o funil?', ['filtrar funil', 'filtro do funil', 'filtrar por atendente', 'filtrar por tipo de cliente', 'buscar no funil', 'barra do funil', 'resumo do funil'],
            "Na barra do funil: Buscar (contato, empresa ou número), Todos os clientes (privados ou públicos), Todos os atendentes (um atendente ou Sem atendente) e o Resumo (oportunidades, valor em aberto, previsão ponderada e vendas e perdas dos últimos 30 dias, já considerando os filtros). O botão Relatório executivo abre o PDF de 7, 30 ou 90 dias e a exportação CSV.", [$funil]);
        $add('funil_cartao', 'funil', 'O que mostra o cartão do funil?', ['cartao do funil', 'relogio do cartao', 'selo edital no cartao', 'sem atividade', 'cartao amarelo vermelho', 'o que significa o cartao'],
            "Avatar, cliente e contato, o tempo sem atividade (o relógio fica amarelo e depois vermelho quando o cliente espera resposta), valor (ou Sem valor), assunto ou última mensagem, atendente (ou o selo vermelho Sem atendente), tipo de cliente, canal, quantidade de documentos, o selo Edital quando um cliente público está sem edital e o prazo.");

        // ---- conversas
        $add('conv_o_que', 'conversas', 'Como funciona a caixa de conversas do WhatsApp?', ['caixa de conversas', 'conversas whatsapp', 'tela de conversas', 'abas das conversas', 'minhas conversas', 'conversas sem atendente', 'conversas abertas', 'whatsapp do crm'],
            "CRM → Conversas é a caixa de entrada do WhatsApp da empresa. Cada conversa é a própria oportunidade; quando um número novo escreve, o CRM cria a oportunidade sozinho, sem atendente. À esquerda ficam as abas Abertas, Minhas, Sem atendente e Fechadas e a busca; no centro, o chat; à direita, os detalhes (etapa, atendente, valor e resultado).", [$conv]);
        $add('conv_responder', 'conversas', 'Como respondo uma conversa?', ['responder conversa', 'responder cliente whatsapp', 'enviar mensagem', 'enviar resposta', 'estado da entrega', 'mensagem pendente falhou', 'enter para enviar'],
            "Escreva na caixa e use Enter para enviar (Shift+Enter quebra a linha). Cada mensagem mostra o estado da entrega: pendente, enviado ou falhou. O envio depende do endereço de envio do gateway configurado em Configurações → Integração WhatsApp. Em conversas encerradas ou para quem só pode visualizar, a caixa fica desligada.", [$conv]);
        $add('conv_sla', 'conversas', 'O que é o SLA da conversa sem resposta?', ['sla da conversa', 'conversa sem resposta', 'cliente sem resposta', 'prazo de resposta ao cliente', 'alerta de sla', 'aguardando resposta', 'conversa parada', 'prazo de resposta whatsapp', 'prazo para responder cliente', 'tempo de resposta ao cliente', 'prazo resposta cliente whatsapp'],
            "Se o cliente fala e a conversa fica sem resposta além do prazo definido em Configurações → Alertas (60 minutos por padrão; 0 desliga), o CRM dispara o alerta \"Conversa sem resposta (SLA)\" e o cartão do funil ganha o selo de espera em vermelho. O cartão Aguardando resposta do dashboard lista essas conversas.");
        $add('conv_integracao', 'conversas', 'Como ligo o WhatsApp ao CRM?', ['integracao whatsapp', 'ligar whatsapp', 'configurar whatsapp', 'webhook whatsapp', 'gateway whatsapp', 'chave de seguranca', 'assinatura hmac', 'conversa nao chega', 'mensagem do whatsapp nao chega', 'evolution api chatwoot'],
            "Em CRM → Configurações → Integração WhatsApp, a tela explica o passo a passo em linguagem simples e traz uma mensagem pronta para a TI com o endereço de recebimento (webhook), a chave de segurança (assinatura HMAC-SHA256 no cabeçalho X-Signature) e o formato JSON (numero, mensagem e wa_message_id obrigatórios). Ela mostra se o CRM já recebeu alguma mensagem (Conectado) ou se ainda aguarda a primeira. Para responder pelo CRM é preciso informar também o endereço de envio do gateway.", [$config]);

        // ---- dashboard
        $add('dash_o_que', 'dash', 'O que mostra o dashboard do CRM?', ['dashboard do crm', 'painel do crm', 'indicadores do crm', 'dashboard crm', 'periodo do dashboard', 'graficos do crm', '7 30 90 dias'],
            "Pipeline, previsão, vendas e conversão no período (7, 30 ou 90 dias; padrão 30), comparados ao período anterior, mais funil por etapa, entrada de clientes e vendas por dia, ranking de atendentes, resultado e perdas, canais de entrada, tipo de cliente e atividade recente. Quase tudo é clicável e abre a gaveta lateral com a lista por trás do número.", [$dash]);
        $add('dash_kpis', 'dash', 'Como são calculados os indicadores do dashboard?', ['pipeline em aberto', 'previsao ponderada', 'taxa de conversao', 'ticket medio', 'novos leads dashboard', 'indicadores calculo', 'como e calculada a conversao', 'o que e pipeline'],
            "• Pipeline em aberto: soma do valor das oportunidades abertas.\n• Previsão ponderada: valor × probabilidade da etapa, somado.\n• Vendas no período: valor e quantidade das vendas fechadas, com variação sobre o período anterior.\n• Novos leads: entradas registradas no período.\n• Taxa de conversão: vendas ÷ (vendas + perdas) no período.\n• Ticket médio: valor médio das vendas fechadas.\n• Sem atendente: oportunidades abertas sem dono.\n• Aguardando resposta: conversas em que o cliente falou por último.", [$dash]);
        $add('dash_quentes', 'dash', 'O que são as oportunidades quentes?', ['oportunidades quentes', 'janela quentes', 'alvos quentes', 'oportunidade quente', 'maior valor esperado'],
            "Ao entrar no dashboard, uma janela destaca as cinco oportunidades abertas de maior valor esperado (valor × probabilidade da etapa), desde que tenham ao menos 25% de chance e valor maior que zero. Marque \"Não mostrar de novo hoje\" para ela não reaparecer até amanhã; o botão amarelo Oportunidades quentes a reabre.", [$dash]);
        $add('dash_ranking', 'dash', 'Onde vejo o ranking de atendentes e os motivos de perda?', ['ranking de atendentes', 'motivos de perda', 'ranking vendedores', 'quem vendeu mais', 'principais motivos de perda', 'resultado e perdas'],
            "No dashboard: o Ranking de atendentes mostra, por atendente, as oportunidades abertas, vendas, perdas e valor vendido; o quadro Resultado e perdas traz a rosca de vendas, perdas e em aberto e os principais motivos de perda (informados ao marcar a oportunidade como perdida).", [$dash]);

        // ---- relatórios
        $add('rel_executivo', 'rel', 'Como gero o relatório executivo do funil?', ['relatorio executivo', 'relatorio do funil', 'pdf do funil', 'relatorio 7 30 90 dias', 'relatorio para diretoria', 'gerar relatorio crm'],
            "No Funil ou no Dashboard, botão Relatório executivo → últimos 7, 30 ou 90 dias. Sai um PDF com os números do pipeline, previsão, vendas, conversão, funil, ranking e motivos de perda, com gráficos desenhados no próprio arquivo. Respeita a sua visibilidade.", [$funil, $dash]);
        $add('rel_negociacao', 'rel', 'Como gero o relatório da negociação de um cliente?', ['relatorio da negociacao', 'relatorio de uma oportunidade', 'pdf da negociacao', 'tempo em cada etapa', 'tempo com o cliente', 'historico da negociacao', 'relatorio do cliente', 'relatorio de negociacao do cliente', 'pdf do cliente'],
            "Na ficha da oportunidade, botão Relatório da negociação. O PDF conta toda a história da venda: quanto tempo o comercial ficou com o cliente, o tempo em cada etapa, mensagens por canal, reuniões (atas), documentos e linha do tempo. O título muda conforme o resultado: Em negociação, Venda fechada ou Oportunidade perdida.");
        $add('rel_csv', 'rel', 'Como exporto o funil para planilha?', ['exportar funil', 'funil em csv', 'planilha do funil', 'exportar oportunidades', 'csv', 'baixar funil', 'exportar para excel'],
            "Funil → Relatório executivo → Exportar o funil (CSV). Sai uma planilha (separador ponto e vírgula, UTF-8) com as oportunidades abertas: código, empresa, contato, e-mail, telefone, tipo de cliente, canal, etapa, probabilidade, valor, valor esperado, atendente, assunto, documentos e datas. Em Contas e contatos → Importar e exportar há também a exportação em Excel (.xlsx) de todas as oportunidades e dos leads.", [$funil]);

        // ---- alertas
        $add('alerta_o_que', 'alertas', 'Quais alertas o CRM envia?', ['alertas do crm', 'alerta sonoro', 'popup do crm', 'tipos de alerta', 'eventos de alerta', 'quando toca alerta', 'quem recebe alerta', 'notificacao do crm'],
            "Som e pop-up em qualquer tela do GLPI para: Novo lead, Lead avançou na pré-venda, Entrou em negociação, Aviso de fechamento, Cliente em pós-venda, Venda fechada, Oportunidade perdida, Nova mensagem do cliente, Conversa atribuída a você e Conversa sem resposta (SLA). Quem fez a ação não recebe o próprio alerta, e atendentes só são avisados do que podem ver. Clicar no pop-up abre a oportunidade. Atenção: existe uma chave geral de avisos em Configurações → Alertas; com ela desligada, nenhum desses avisos aparece.");
        $add('alerta_nao_toca', 'alertas', 'Por que os alertas não tocam?', ['alerta nao toca', 'sem som', 'popup nao aparece', 'nao ouco alerta', 'som do crm', 'navegador bloqueia som', 'testar toque'],
            "O navegador só libera o áudio depois de um clique na página: clique em qualquer lugar e teste em CRM → Configurações → Minhas preferências. Confira também o volume, se o som e o pop-up estão ligados para você e se o evento está ativo em Configurações → Alertas (administrador).", [$config]);
        $add('alerta_config', 'alertas', 'Como configuro som, pop-up e SLA dos alertas?', ['configurar alertas', 'ligar desligar alerta', 'escolher toque', 'duracao do popup', 'onde configuro alertas crm', 'onde configuro alertas', 'minhas preferencias', 'volume dos alertas', 'regras de alerta'],
            "Cada pessoa ajusta o próprio som, pop-up e volume em Configurações → Minhas preferências. O administrador, em Configurações → Alertas, liga ou desliga cada evento, escolhe o toque (Ping curto, Suave, Duplo, Caixa registradora, Grave ou Alarme), o pop-up, o SLA da conversa sem resposta (padrão 60 min) e a duração do pop-up (3 a 60 s, padrão 8). A chave geral Avisos ligados, no alto da aba Alertas, liga ou desliga todos de uma vez.", [$config]);

        // ---- configuração e instalação
        $add('config_telas', 'config', 'O que há em Configurações do CRM?', ['configuracoes do crm', 'abas de configuracao', 'configurar crm', 'onde configuro o crm', 'tela de configuracoes'],
            "Todos veem Minhas preferências (som, pop-up e volume). Quem administra o CRM vê também Alertas (regras por evento, SLA, abertura do ciclo), Etapas do funil e Integração WhatsApp. A administração (Automações e modelos, Metas, Campanhas) fica no menu do CRM.", [$config]);
        $add('config_instalar', 'config', 'Como instalo ou atualizo o plugin CRM?', ['instalar crm', 'atualizar crm', 'plugin install crm', 'ativar crm', 'pasta crm', 'versao do crm', 'plugin para atualizar'],
            "Copie a pasta para plugins/crm (o nome precisa ser crm), ajuste o dono para o usuário do servidor web e, em Configurar → Plugins, clique em Instalar e Ativar (ou php bin/console plugin:install crm e plugin:activate crm). Depois de atualizar a versão, rode o plugin:install de novo: sem isso o GLPI marca \"Para atualizar\" e não carrega o plugin. A instalação é segura para repetir.");
        $add('config_requisitos', 'config', 'Quais plugins o CRM precisa?', ['requisitos do crm', 'plugins relacionados', 'gestao de eventos crm', 'customer 360 crm', 'precisa do ciclo', 'versao do glpi crm'],
            "CRM roda no GLPI 11 e 12. Opcionais: Gestão de Eventos 1.3.0 ou superior (leads dos eventos), Ciclo Financeiro 1.0.5 ou superior (abertura automática, animações, devolução e interrupção) e Customer 360 (cria o contrato na conta do cliente a partir da venda ganha). Sem eles o CRM funciona normalmente; só não oferece essa parte.");
        $add('config_demo', 'config', 'O que são os dados [Demo]?', ['dados de demonstracao', 'demo no crm', 'remover demo', 'dados fficticios', 'oportunidades demo'],
            "São oportunidades, documentos e atas fictícios, marcados com [Demo] no banco (as telas escondem o prefixo), usados em apresentações. Para remover, apague as oportunidades cujo nome começa com [Demo].");
        $add('config_desinstalar', 'config', 'O que acontece se eu desinstalar o CRM?', ['desinstalar crm', 'remover plugin crm', 'apagar crm', 'perder dados crm'],
            "A desinstalação apaga as tabelas do CRM (oportunidades, conversas, leads, documentos e atas) e o direito. Faça backup antes. Os arquivos em files/_plugins/crm permanecem no disco.");

        // ---- fechamento e ciclo financeiro
        $add('ciclo_o_que', 'ciclo', 'Como o CRM se liga ao Ciclo Financeiro?', ['ciclo financeiro', 'integracao com ciclo', 'crm e ciclo', 'o que e ciclo financeiro', 'cliente fechado vai para o ciclo', 'depois da venda', 'o que acontece quando cliente fecha', 'cliente fechou', 'avisar financeiro', 'enviar venda ao financeiro', 'entregar venda ao financeiro', 'crm avisa financeiro'],
            "O Ciclo Financeiro acompanha cada venda do aviso de fechamento até o recebimento dos valores, fase a fase, com área responsável, prazo (SLO) e chamado por fase. O CRM entrega a venda pronta: no Fechamento (ou ao ganhar) ele abre o ciclo (código CF-00000) com os documentos e os dados da oportunidade (código OP-00000) preenchidos. Se algo estiver errado o Ciclo devolve a oportunidade para Renegociação e ajustes. Pergunte \"quais clientes fecharam?\" ou \"como está o ciclo da <cliente>?\" que eu consulto.");
        $add('ciclo_fechados', 'ciclo', 'Onde vejo os clientes fechados e o ciclo de cada um?', ['onde vejo clientes fechados', 'clientes fechados', 'lista de clientes fechados', 'vendas ganhas', 'onde ficam as vendas ganhas', 'clientes que fecharam', 'quem fechou', 'carteira de clientes fechados', 'clientes novos', 'onde vejo o ciclo do cliente', 'acompanhar cliente depois da venda'],
            "Cliente fechado é a oportunidade com a venda Ganha, e o ciclo financeiro dela mostra o andamento depois do fechamento. Você encontra assim: (1) CRM → Entradas → Situação Fechadas (ganhas e perdidas) ou Todas; (2) no Dashboard, o cartão Vendas no período (clique para a lista); (3) na ficha da oportunidade, o cartão Aviso de fechamento traz o código CF e o botão Abrir ciclo financeiro; (4) no Ciclo Financeiro, a lista e o painel de ciclos.\nE é só perguntar aqui, por exemplo: \"quais clientes fecharam este mês?\", \"como está o ciclo da <cliente>?\" ou \"quais ciclos estão interrompidos?\" — eu respondo na hora, com o que você pode ver.", [$entradas, $dash]);
        $add('ciclo_aviso', 'ciclo', 'O que é o aviso de fechamento?', ['aviso de fechamento', 'tem certeza que pode seguir', 'pergunta de fechamento', 'seguir para esteira do ciclo', 'janela de aviso de fechamento', 'iniciar ciclo financeiro', 'enviar para o fechamento'],
            "Ao mandar a oportunidade para Fechamento (seletor, passo da esteira, arrasto no funil ou botão Avançar), o CRM pergunta \"Tem certeza que pode seguir para a esteira do ciclo financeiro?\". Não (ou Esc) cancela e nada muda; Sim, enviar move para Fechamento e dispara o aviso. Com a abertura automática ligada, o ciclo nasce na hora, com todos os documentos, e você é levado a ele. Com ela desligada, abre a janela Aviso de fechamento (nome da venda, tipo de venda e valor) para escolher Iniciar ciclo financeiro ou Agora não.");
        $add('ciclo_abre', 'ciclo', 'Quando o ciclo financeiro é aberto?', ['quando abre o ciclo', 'abrir ciclo', 'ciclo abre sozinho', 'abertura automatica do ciclo', 'criar ciclo', 'ganhar sem ciclo', 'ciclo ao ganhar'],
            "• Mover para Fechamento com abertura automática ligada: depois da confirmação o ciclo é aberto na hora.\n• Mover para Fechamento com ela desligada: abre a janela de aviso para você iniciar o ciclo.\n• Ganhar sem ciclo: o ciclo é criado no ato (o pop-up do Ciclo diz \"Cliente fechado!\").\n• Ganhar com ciclo: o mesmo ciclo é reaproveitado e, se estava interrompido, é liberado.\nO interruptor fica em Configurações → Alertas. Sem o plugin Ciclo ativo, ou sem direito de criar ciclos, o CRM segue sem abrir.", [$config]);
        $add('ciclo_dados', 'ciclo', 'O que o ciclo recebe do CRM?', ['o que vai para o ciclo', 'dados do ciclo', 'campos do ciclo', 'ciclo preenchido', 'o que o ciclo recebe', 'dados enviados ao ciclo'],
            "O ciclo nasce preenchido: venda/projeto (cliente · assunto), cliente e código da oportunidade, tipo de venda, valor, data do aviso, comercial responsável (o atendente) e observação. Dentro dele vão os blocos do CRM: origem, tipo de negócio (privado/público), tipo de negociação, nº do RO (= nº do edital), data do pregão, qualificação (projeto, dor, contato), proposta (data do primeiro Orçamento) e a validação de conformidade (marcada conforme os documentos: Orçamento, Proposta técnica, Pedido de compra e Contrato). Nada precisa ser digitado de novo.");
        $add('ciclo_docs', 'ciclo', 'Os documentos da oportunidade vão para o ciclo?', ['documentos no ciclo', 'documentos viajam', 'documento nao apareceu no ciclo', 'anexos no ciclo', 'documento nao foi para o ciclo', 'extensao nao aceita'],
            "Sim. Todos os documentos da oportunidade são copiados para o ciclo como Documentos do GLPI, na fase Aviso de fechamento, com um evento na linha do tempo para cada um. A categoria vem do tipo (Edital → EDITAL; Orçamento e Proposta técnica → Proposta comercial; Contrato; Pedido de compra; Ata de reunião; os demais → AVISO DE FECHAMENTO). Documentos cuja extensão o GLPI não aceita (Configurar → Dropdowns → Tipos de documento) não são copiados e ficam só no CRM.");
        $add('ciclo_fases', 'ciclo', 'Quais são as fases do ciclo financeiro?', ['fases do ciclo', 'etapas do ciclo financeiro', 'fases do ciclo financeiro', 'slo das fases', 'areas do ciclo', 'validacao da documentacao', 'transfermeeting'],
            "As fases padrão: Aviso de Fechamento do CRM (Comercial), Validação da documentação (OTC), Centro de custo (Gestão de custos), Divulgação do aviso (OTC), Transfermeeting e espelho do pedido (GP), Requisição de compra (OTC), Pedido ao fornecedor (Compras), Recebimento do material, Entrada fiscal e estoque, Separação e transporte e Faturamento do hardware (só vendas com hardware), Entrega ao cliente (Compras), Implantação (GP, só com serviço), Termo de aceite (GP), Faturamento de serviço e licença e Recebimento dos valores (Faturamento). As fases e prazos podem ser ajustados na configuração do Ciclo Financeiro.");
        $add('ciclo_devolver', 'ciclo', 'O que é a devolução do ciclo para Renegociação e ajustes?', ['devolver ao comercial', 'devolucao do ciclo', 'renegociacao e ajustes', 'ciclo devolvido', 'documentacao incorreta ciclo', 'oportunidade voltou do ciclo', 'devolver para aviso de fechamento'],
            "Se a documentação estiver incorreta ou for preciso renegociar, a área do Ciclo escreve o motivo e devolve para a fase Aviso de Fechamento do CRM. O CRM move a oportunidade sozinho para a coluna Renegociação e ajustes (ou Negociação, se ela estiver desativada) e toca o alerta de negociação, e o ciclo passa a Interrompido. Depois dos ajustes o Comercial segue de novo para o Fechamento e confirma: o ciclo é liberado na fase em que parou e o pop-up diz \"Ciclo liberado\".");
        $add('ciclo_interrompido', 'ciclo', 'O que significa ciclo Interrompido?', ['ciclo interrompido', 'ciclo parado', 'liberar ciclo', 'ciclo pausado', 'como libero o ciclo', 'ciclo bloqueado', 'ciclo nao anda'],
            "Interrompido quer dizer que a oportunidade voltou para a negociação no CRM: as fases ficam paradas, o SLO deixa de contar e as ações do ciclo ficam bloqueadas (só comentar). Para liberar, siga a oportunidade de novo para o Fechamento (confirmando a pergunta) ou marque a venda como ganha. Não dá para reabrir um ciclo interrompido à mão.");
        $add('ciclo_popup', 'ciclo', 'O que são os pop-ups e as animações do fechamento?', ['animacao de venda fechada', 'popup do ciclo', 'venda fechada confete', 'cliente fechado popup', 'ciclo liberado popup', 'venda concretizada popup'],
            "No CRM aparece uma animação curta (Aviso de fechamento, Venda fechada! com confete ou Ciclo liberado) e, no Ciclo, um pop-up no centro com cliente, valor e data e o botão Seguir (Esc também fecha): Aviso de fechamento, Cliente fechado! (ciclo novo), Venda concretizada! (ciclo existente) ou Ciclo liberado.");
        $add('ciclo_codigos', 'ciclo', 'O que são os códigos OP e CF?', ['codigo op', 'codigo cf', 'op-00001', 'cf-00001', 'numero da oportunidade', 'numero do ciclo', 'diferenca entre op e cf'],
            "OP-00000 é o código da oportunidade no CRM; CF-00000 é o código do ciclo financeiro. A ficha mostra o código do ciclo no cartão Aviso de fechamento, e o ciclo guarda o código da oportunidade de origem. Pergunte por um código (ex.: \"status da OP-00012\" ou \"ciclo CF-00026\") que eu mostro os dados.");
        $add('ciclo_customer', 'ciclo', 'O que o Customer 360 muda no fechamento?', ['customer 360 venda ganha', 'contrato na conta do cliente', 'criar contrato customer 360', 'cnpj liga contrato conta'],
            "Com o plugin Customer 360 ativo, a venda ganha vira também um contrato na conta do cliente, usando o CNPJ e os dados do contrato da oportunidade (tipo, início, duração e aviso prévio). Por isso, nesse cenário, o CRM só deixa ganhar a venda com o início e a duração preenchidos e diz exatamente o que falta.");

        // ---- erros comuns
        $add('erro_ganhar', 'erros', 'Por que o CRM não deixa marcar a venda como ganha?', ['nao consigo ganhar venda', 'nao deixa marcar ganha', 'erro ao ganhar', 'venda nao fecha', 'para fechar a venda informe', 'nao consigo concretizar venda', 'ganhar venda erro cnpj'],
            "Falta o CNPJ válido do cliente (e, com o Customer 360 ativo, o início e a duração do contrato). A mensagem diz o que preencher: abra a ficha, complete em Dados da oportunidade (e Dados do contrato) e tente de novo.", [$entradas]);
        $add('erro_fechamento_nada', 'erros', 'Cliquei em Fechamento e nada mudou, por quê?', ['cliquei em fechamento e nada mudou', 'fechamento nao muda', 'oportunidade nao vai para fechamento', 'nao vai para o fechamento', 'cancelei o fechamento', 'respondi nao ao fechamento', 'cliquei fechamento nada', 'fechamento nada acontece', 'fechamento nada aconteceu', 'cliquei em fechamento'],
            "Você provavelmente respondeu Não (ou fechou com Esc) à pergunta \"Tem certeza que pode seguir para a esteira do ciclo financeiro?\". Repita a ação e confirme com Sim, enviar.");
        $add('erro_ciclo_nao_abriu', 'erros', 'Por que o ciclo financeiro não abriu sozinho?', ['ciclo nao abriu', 'ciclo nao foi criado', 'ciclo nao aparece', 'nao abriu o ciclo', 'erro ao abrir ciclo', 'sem ciclo na oportunidade'],
            "Confira: (1) se a opção \"Abrir o ciclo financeiro sozinho\" está ligada em Configurações → Alertas; (2) se o plugin Ciclo Financeiro está ativo; (3) se você tem o direito de Criar ciclos. Se algo falhar, o CRM mostra a janela de aviso de fechamento para abrir à mão (botão Iniciar ciclo financeiro no cartão Aviso de fechamento da ficha).", [$config]);
        $add('erro_etapa', 'erros', 'Por que aparece "etapa exclusiva de clientes públicos"?', ['etapa exclusiva de clientes publicos', 'etapa invalida', 'nao consigo mover para etapa', 'etapa nao vale para cliente', 'analise do edital privado', 'erro ao mover etapa'],
            "Algumas etapas valem só para um tipo de cliente (a Análise do edital é só de públicos). Mude o tipo de cliente da oportunidade na ficha ou escolha outra etapa. Etapas desativadas em Configurações também não aparecem.");
        $add('erro_botao_leads', 'erros', 'Por que o botão Enviar leads para o CRM está cinza?', ['botao enviar leads cinza', 'enviar leads desabilitado', 'nao consigo enviar leads', 'botao leads bloqueado'],
            "Ou não há lead com situação Novo no evento, ou você não pode editar o evento, ou o plugin CRM está inativo.");
        $add('erro_nao_vejo', 'erros', 'Não encontro uma oportunidade que deveria existir', ['nao encontro oportunidade', 'oportunidade sumiu', 'cliente nao aparece', 'nao acho a entrada', 'entrada nao aparece', 'nao aparece no funil', 'nao vejo o cliente'],
            "Veja: (1) a lista de Entradas mostra só as Abertas por padrão: mude a Situação para Todas ou Fechadas; (2) o funil mostra só oportunidades abertas e respeita os filtros de cliente e atendente; (3) sem a permissão \"Ver conversas de todos\" você vê só as suas e as sem atendente; (4) a lista traz até 300 registros: use a busca. Se souber o código, pergunte \"status da OP-0000N\".", [$entradas]);

        // ---- 0.11: atividades e agenda
        $ativ = ['Abrir as atividades', 'ti-checklist', '/front/atividades.php'];
        $agenda = ['Abrir a agenda', 'ti-calendar', '/front/agenda.php'];
        $add('ativ_o_que', 'ativ', 'O que são atividades e a próxima ação?', ['o que e atividade', 'proxima acao', 'sem proxima acao', 'tarefa da oportunidade', 'follow up', 'o que fazer com oportunidade', 'atividades do crm', 'atividades atrasadas'],
            "Atividade é tudo o que precisa ser feito com uma oportunidade: ligar, reunião, visita, e-mail, WhatsApp, proposta ou follow-up. Cada oportunidade aberta deve ter uma próxima ação com data. O cartão do funil mostra a próxima ação (vermelha se atrasada) ou o selo \"Sem próxima ação\". Em CRM → Atividades você vê os cartões Atrasadas, Hoje, 7 dias e Sem próxima ação.", [$ativ]);
        $add('ativ_criar', 'ativ', 'Como crio uma atividade?', ['criar atividade', 'nova atividade', 'agendar ligacao', 'agendar reuniao', 'marcar visita', 'adicionar tarefa', 'nova tarefa'],
            "Na ficha da oportunidade, bloco Atividades, clique em Nova (ou em CRM → Atividades → Nova atividade). Informe a oportunidade, o tipo, o que fazer e quando (só a data vale 09:00), o responsável e as observações. Na lista você conclui (✓), adia 1 dia, reabre ou exclui.", [$ativ]);
        $add('ativ_concluir', 'ativ', 'Como concluo ou adio uma atividade?', ['concluir atividade', 'adiar atividade', 'reabrir atividade', 'atividade atrasada', 'dar baixa atividade', 'excluir atividade'],
            "Em CRM → Atividades (ou na ficha), use ✓ para concluir, o botão de adiar para empurrar 1 dia, Reabrir nas concluídas e a lixeira para excluir. Atrasadas ficam em vermelho.", [$ativ]);
        $add('agenda_ver', 'ativ', 'Onde vejo a agenda?', ['onde vejo agenda', 'agenda do crm', 'calendario do crm', 'agenda mensal', 'sessoes no calendario', 'fechamentos previstos agenda'],
            "CRM → Agenda: calendário do mês com atividades (cor do tipo), sessões de pregão (roxo), fechamentos previstos (verde) e prazos de resposta (laranja). Use as setas para trocar o mês e a lista para ver a agenda de outro atendente ou de todos.", [$agenda]);
        $add('agenda_outlook', 'ativ', 'Como levo a agenda para o Outlook ou o Google Agenda?', ['agenda no outlook', 'agenda no google', 'adicionar ao outlook', 'assinar agenda', 'baixar ics', 'icalendar', 'sincronizar agenda', 'calendario outlook'],
            "Duas formas. (1) Assinatura: em CRM → Agenda copie o endereço pessoal e cole no Outlook (Calendário → Adicionar calendário → Assinar da Web) ou no Google Agenda (Outras agendas → A partir do URL). Atualiza sozinho. (2) Uma atividade só: o botão Adicionar ao Outlook abre o evento já preenchido no Outlook na web; Baixar .ics serve para o Outlook clássico, Apple e Google. O endereço da assinatura é pessoal: não o compartilhe.", [$agenda]);
        $add('fech_previsto', 'ativ', 'O que é o Fechamento previsto?', ['fechamento previsto', 'data prevista de fechamento', 'previsao de fechamento', 'quando vai fechar', 'expected close'],
            "É a data em que se espera fechar a oportunidade, em Dados da oportunidade na ficha. Ela alimenta a previsão por mês da Análise do funil e aparece na Agenda. Sem ela a oportunidade entra no aviso \"sem data prevista\" da análise.");

        // ---- 0.11: ficha, comunicação, etiquetas, campos
        $add('com_email', 'ativ', 'Como envio um e-mail ou uma nota pela ficha?', ['enviar email ficha', 'comunicar cliente', 'nota interna', 'registrar email recebido', 'enviar email ao cliente', 'responder cliente por email', 'bloco comunicar'],
            "Na ficha, bloco Comunicar: escolha Enviar e-mail, Nota interna (fica só na empresa) ou Registrar e-mail recebido (guarda a resposta do cliente na conversa). Um modelo preenche assunto e texto com as variáveis resolvidas. O e-mail sai pela configuração de e-mail do GLPI e o endereço do vendedor vai em Responder para. Se o envio falhar, a mensagem fica registrada na conversa e o CRM avisa.");
        $add('modelo_vars', 'auto', 'Quais variáveis posso usar nos modelos?', ['variaveis do modelo', 'modelo de mensagem', 'primeiro_nome', 'proposta_link', 'criar modelo', 'texto padrao', 'variaveis'],
            "Em CRM → Automações e modelos → Modelos, escolha WhatsApp ou E-mail e use {nome}, {primeiro_nome}, {empresa}, {codigo}, {valor}, {assunto}, {atendente}, {etapa} e {proposta_link}. Os modelos aparecem nas conversas, em Comunicar, nas automações e nas campanhas.", [['Automações e modelos', 'ti-robot', '/front/admin.php']]);
        $add('etiquetas', 'contas', 'Como uso etiquetas e campos personalizados?', ['etiquetas', 'tags', 'campo personalizado', 'campos personalizados', 'criar campo', 'criar etiqueta', 'etiqueta colorida'],
            "Na ficha, a lista + Etiqueta coloca uma existente ou cria uma nova na hora; elas aparecem no cartão do funil e servem de filtro e de público de campanha. Os campos personalizados (texto, número, data, lista ou sim/não) são criados pelo administrador em CRM → Automações e modelos → Campos e aparecem na ficha, onde você preenche e clica em Salvar campos.");
        $add('motivo_perda', 'contas', 'Como cadastro os motivos de perda?', ['motivos de perda', 'cadastrar motivo de perda', 'motivo da perda lista', 'ranking de perdas', 'por que perdemos'],
            "O administrador cadastra, ordena e desativa os motivos em CRM → Automações e modelos → Motivos de perda (já vêm 8). Ao marcar a oportunidade como perdida o vendedor escolhe um motivo da lista e pode complementar em texto. A Análise do funil e o dashboard somam as perdas por motivo.", [['Automações e modelos', 'ti-robot', '/front/admin.php']]);
        $add('funis_varios', 'contas', 'Posso ter mais de um funil?', ['mais de um funil', 'varios funis', 'funil de renovacao', 'funil de pos venda', 'trocar de funil', 'criar funil', 'mudar funil da oportunidade'],
            "Sim. Vêm três: Vendas, Renovação e Pós-venda, cada um com as próprias etapas. O administrador cria e renomeia em Automações e modelos → Funis e edita as etapas em Configurações → Etapas do funil (coluna Funil). No funil e na Análise há um seletor; na ficha, o seletor de funil leva a oportunidade à primeira etapa do outro funil, depois de confirmar. Uma etapa só aceita oportunidades do mesmo funil.");

        // ---- 0.11: propostas
        $add('prop_gerar', 'prop', 'Como gero a proposta em PDF?', ['gerar proposta pdf', 'proposta em pdf', 'criar proposta', 'orcamento em pdf', 'versao da proposta', 'validade da proposta', 'condicao de pagamento'],
            "Na ficha confira os itens e o valor e, no bloco Propostas, clique em Gerar proposta (PDF): informe a validade em dias e a condição de pagamento. O PDF nasce como Versão N (capa, cliente, itens, total e condições) e entra nos documentos como Orçamento. Gerar de novo cria a versão seguinte; o link da anterior vale até a validade.");
        $add('prop_aceite', 'prop', 'Como o cliente aceita a proposta online?', ['aceite online', 'aceite da proposta', 'link de aceite', 'cliente aceita proposta', 'recusar proposta', 'proposta aceita', 'marcar proposta enviada'],
            "No bloco Propostas, copie o link de aceite e envie por WhatsApp ou e-mail (os modelos de envio já trazem {proposta_link}); marque a versão como enviada. O cliente abre a página pública sem login, informa o nome completo e clica em Aceitar ou Recusar; o CRM registra nome, data, hora e IP. Aceita: alerta ao vendedor, nota interna e uma atividade para formalizar o contrato. Recusada: a oportunidade segue aberta. O aceite online não substitui o contrato assinado.");

        // ---- 0.11: contas, importação
        $add('contas_o_que', 'contas', 'O que são contas e contatos?', ['contas e contatos', 'o que e conta', 'ficha da conta', 'contatos da empresa', 'empresa do cliente', 'conta do cliente crm'],
            "A conta é a empresa ou o órgão; reúne seus contatos e todas as oportunidades. O CRM cria e liga a conta sozinho a cada entrada, pelo CNPJ (ou pelo nome, sem CNPJ). Em CRM → Contas e contatos você vê receita ganha, valor em aberto, contatos (com atalho do WhatsApp) e os dados da conta.", [['Contas e contatos', 'ti-building', '/front/contas.php']]);
        $add('importar', 'contas', 'Como importo uma planilha do Excel?', ['importar planilha', 'importar excel', 'importar csv', 'importar oportunidades', 'subir planilha de clientes', 'modelo excel', 'importar contatos'],
            "CRM → Contas e contatos → Importar. Baixe o Modelo Excel (ou CSV), preencha com as colunas nome, empresa, cnpj, email, telefone, tipo_cliente, canal, assunto, valor e observacoes e envie. Escolha o que fazer com duplicados (ignorar ou completar os campos vazios) e o funil das novas. O resultado mostra criadas, duplicadas e os erros por linha. Exportar gera Excel ou CSV de todas as oportunidades e dos leads.", [['Importar', 'ti-upload', '/front/contas.php']]);
        $add('duplicados', 'contas', 'Como junto oportunidades duplicadas?', ['duplicados', 'mesclar oportunidades', 'oportunidade duplicada', 'juntar duplicadas', 'mesmo cnpj duas vezes', 'unir registros'],
            "Em Contas e contatos → Duplicados, cada grupo mostra as repetidas (mesmo CNPJ, e-mail ou telefone). Use Manter esta e mesclar OP-xxxxx: mensagens, documentos, atas, itens, atividades, histórico, etiquetas e propostas passam para a que você manteve. A mesclagem não pode ser desfeita.", [['Duplicados', 'ti-copy', '/front/contas.php']]);

        // ---- 0.11: automações, roleta, campanhas
        $add('auto_o_que', 'auto', 'O que são as automações do CRM?', ['automacoes', 'automacao do crm', 'quando acontecer faca', 'follow up automatico', 'recuperar venda perdida', 'gatilho', 'regra automatica'],
            "Fazem \"quando isto acontecer, faça aquilo\" sem o vendedor lembrar. Gatilhos de evento (nova entrada, entrou numa etapa, venda ganha, perdida, mensagem recebida) e de tempo (cliente parou de responder, parada há X dias, perdida há X dias). Ações: definir atendente, criar atividade, mover de etapa, enviar modelo, colocar etiqueta, avisar o atendente e reabrir. Vêm 5 prontas, todas desligadas; ligue em CRM → Automações e modelos. Cada uma roda uma vez por oportunidade, salvo se marcar o contrário, e respeita o opt-out.", [['Automações e modelos', 'ti-robot', '/front/admin.php']]);
        $add('roleta', 'auto', 'Como funciona a roleta de atendentes?', ['roleta', 'distribuir oportunidades automaticamente', 'revezamento de atendentes', 'distribuicao automatica', 'atendente automatico', 'quem recebe a oportunidade nova'],
            "Em Automações e modelos → Roleta o administrador liga a distribuição, escolhe o critério (revezamento ou menos oportunidades abertas) e os atendentes que participam. Entradas novas sem atendente vão para alguém da roleta.", [['Roleta', 'ti-robot', '/front/admin.php']]);
        $add('campanha', 'auto', 'Como faço uma campanha de WhatsApp ou e-mail?', ['campanha', 'disparo em massa', 'enviar para varios clientes', 'reativar oportunidades perdidas', 'campanha de whatsapp', 'campanha de email', 'iniciar envio'],
            "CRM → Campanhas → Nova: nome, modelo (o canal vem dele) e o público (situação, tipo de cliente, etapa, etiqueta, atendente, canais, e leads de eventos). Salvar e ver o público mostra quantos destinatários; Iniciar o envio cria a fila, envia um primeiro lote e o resto sai sozinho a cada 5 minutos. Contatos com opt-out e destinos sem telefone ou e-mail ficam de fora. Respeite as regras do WhatsApp para mensagens em massa.", [['Campanhas', 'ti-speakerphone', '/front/campanhas.php']]);
        $add('optout', 'auto', 'O que é o opt-out?', ['opt out', 'optout', 'nao enviar mensagens', 'descadastrar contato', 'cliente nao quer receber', 'parar de enviar'],
            "Na ficha, em Comunicar, marcar \"Não enviar campanhas nem mensagens automáticas a este contato\" tira o contato das campanhas, automações e modelos; o envio manual de e-mail também é recusado.");

        // ---- 0.11: metas e análise
        $add('analise_funil', 'gestao', 'O que mostra a Análise do funil?', ['analise do funil', 'previsao por mes', 'conversao entre etapas', 'tempo em cada etapa', 'onde o funil trava', 'gargalo do funil', 'taxa de ganho'],
            "CRM → Análise do funil mostra a previsão por mês de fechamento (valor e valor ponderado pela probabilidade da etapa), a conversão entre etapas, o tempo médio em cada etapa, as perdas por motivo e os ganhos por canal e por atendente. Escolha o funil e o período (30, 90, 180 ou 365 dias). Para a previsão servir, preencha o Fechamento previsto.", [['Análise do funil', 'ti-chart-line', '/front/analise.php']]);
        $add('metas', 'gestao', 'Como definir metas e ver comissões?', ['metas', 'meta do mes', 'comissao', 'metas e comissoes', 'atingimento da meta', 'meta da equipe', 'quanto falta para a meta'],
            "CRM → Metas e comissões: o administrador informa a meta em R$ e em vendas da equipe e de cada vendedor e salva as metas do mês exibido. A tela mostra vendido no mês, atingimento (barra vermelha abaixo de 70%, amarela até 99% e verde a partir de 100%) e a comissão estimada (vendido × percentual; em branco usa o padrão da Roleta). É uma estimativa gerencial: o cálculo oficial é do RH/Financeiro.", [['Metas e comissões', 'ti-target', '/front/metas.php']]);

        // ---- 0.11: Microsoft 365, celular, IA
        $add('o365', 'o365', 'O CRM funciona com o Office 365?', ['office 365', 'microsoft 365', 'outlook', 'exchange online', 'email do crm microsoft', 'configurar smtp office', 'smtp office365', 'excel'],
            "Sim, em três pontos. Calendário: assinatura da agenda e botão Adicionar ao Outlook. E-mail: o CRM usa a configuração do GLPI; em Configurar → Notificações → E-mail use smtp.office365.com, porta 587, STARTTLS, com usuário e senha ou, de preferência, OAuth do Azure, e como remetente a mesma caixa autenticada. Excel: importação e exportação em .xlsx. A aba Microsoft 365 em Automações e modelos mostra a situação e envia um e-mail de teste. Teams, SharePoint e leitura automática da caixa de entrada não estão incluídos.", [['Automações e modelos', 'ti-robot', '/front/admin.php']]);
        $add('celular', 'o365', 'Existe aplicativo para o celular?', ['app de celular', 'crm no celular', 'aplicativo mobile', 'instalar no celular', 'pwa', 'usar no telefone', 'vendedor em campo'],
            "Sim: a página CRM no celular (plugins/crm/front/mobile.php) é um aplicativo instalável (PWA). Mostra as suas atividades do dia com Concluir, +1 dia, WhatsApp e Ligar, e as suas oportunidades com Abrir, + Atividade e WhatsApp. Instale pelo menu do Chrome (Instalar aplicativo) ou, no iPhone, em Compartilhar → Adicionar à Tela de Início. É preciso estar logado no GLPI.");
        $add('ia_crm', 'o365', 'O CRM tem inteligência artificial?', ['inteligencia artificial', 'ia no crm', 'chatgpt no crm', 'resumo da conversa ia', 'campos inteligentes', 'agente de atendimento'],
            "Está pronta, mas desligada: nada é enviado a nenhum serviço de IA enquanto o administrador não ligar, escolher o provedor e informar a chave (guardada criptografada), em Automações e modelos → Inteligência artificial. Os recursos são campos inteligentes, resumo da conversa, detectar oportunidades e agente de atendimento, cada um com chave própria.");
        $add('alerta_chave', 'alertas', 'Por que o CRM não está mostrando nenhum aviso?', ['crm sem avisos', 'avisos desligados', 'chave geral de avisos', 'desligar avisos', 'ligar avisos', 'nao recebo nenhum aviso', 'lembrete de atividade'],
            "Existe uma chave geral em Configurações → Alertas (Avisos ligados). Desligada, o CRM não mostra pop-up nem toca som, não cria lembretes de atividade, não escala atrasos para o Escalations, não avisa por automação e não envia o e-mail de Conversa atribuída. O pop-up do Aviso de fechamento do Ciclo Financeiro não depende dela. Peça ao administrador para ligar.", [$config]);

        return $T;
    }

    /** Atalhos (rótulo, ícone, pergunta) de assuntos do CRM. */
    private static function chips(array $keys, int $max = 6): array
    {
        $T = self::topics();
        $out = [];
        foreach ($keys as $k) {
            if (isset($T[$k]) && count($out) < $max) {
                $out[] = ['label' => $T[$k][1], 'icon' => self::GROUPS[$T[$k][0]][1] ?? 'ti-help-circle', 'ask' => $T[$k][1]];
            }
        }
        return $out;
    }

    /** Saudação do assunto: duas listas de atalhos (o que consultar e como usar). */
    public static function examples(): array
    {
        $consult = [
            ['label' => 'Andamento das negociações', 'icon' => 'ti-layout-kanban', 'ask' => 'Como está o andamento das negociações?'],
            ['label' => 'Mais perto de fechar', 'icon' => 'ti-target-arrow', 'ask' => 'Qual cliente está mais próximo de fechar?'],
            ['label' => 'Últimas vendas fechadas', 'icon' => 'ti-circle-check', 'ask' => 'Quais as últimas vendas fechadas?'],
            ['label' => 'Novas oportunidades', 'icon' => 'ti-sparkles', 'ask' => 'Quais são as novas oportunidades?'],
            ['label' => 'Maiores oportunidades', 'icon' => 'ti-trophy', 'ask' => 'Quais as maiores oportunidades abertas?'],
            ['label' => 'Ciclos em andamento', 'icon' => 'ti-recycle', 'ask' => 'Quais ciclos financeiros estão em andamento?'],
            ['label' => 'Minhas oportunidades', 'icon' => 'ti-user', 'ask' => 'Quais são as minhas oportunidades?'],
            ['label' => 'Conversas sem resposta', 'icon' => 'ti-message-circle-exclamation', 'ask' => 'Quais conversas estão sem resposta?'],
        ];
        return [
            ['title' => 'Consultar agora', 'icon' => 'ti-search', 'chips' => $consult],
            ['title' => 'Como usar o CRM', 'icon' => 'ti-help-circle', 'chips' => self::chips(['entrada_nova', 'esteira_mover', 'ficha_ganhar', 'ciclo_aviso', 'ciclo_interrompido', 'erro_ganhar'], 6)],
        ];
    }

    // ------------------------------------------------------------------ casamento das perguntas com os assuntos

    private const HOWTO_RE = '/\b(como|onde|o que|oque|por que|porque|posso|consigo|preciso|devo|para que|significa|quando|qual a regra|quais as regras)\b/';

    private static function topicAnswer(string $q, string $f, bool $strict, bool $lenient = true): ?array
    {
        $qs = self::stems($q);
        if (!$qs) {
            return null;
        }
        $howto = (bool) preg_match(self::HOWTO_RE, $f);
        $best = '';
        $bestScore = 0;
        foreach (self::topics() as $key => [, $title, $words]) {
            $score = 0;
            foreach (array_merge($words, [$title]) as $i => $w) {
                $ws = self::stems($w);
                if (!$ws || array_diff($ws, $qs)) {
                    continue;
                }
                $score = max($score, count($ws) * 2 + ($i === count($words) ? 2 : 0));
            }
            if ($score > $bestScore) {
                [$best, $bestScore] = [$key, $score];
            }
        }
        // telas do CRM, sem acerto exato: tenta pelo vocabulário (radicais parecidos); responde o melhor e oferece os parecidos
        if ($best === '' && $strict && $lenient && self::onTopic($f) && ($len = self::lenient($qs))) {
            [$key, $others] = $len;
            [$text, $actions, $chips] = self::render($key);
            $alt = self::chips($others, 2);
            return ['Acho que você quer saber isto:' . "\n\n" . $text, $actions, array_merge($alt, array_slice($chips, 0, 2))];
        }
        // conversa geral: precisa de uma frase de ao menos 2 palavras (ou 1 palavra, mas em pergunta de "como/onde"); nas telas do CRM qualquer acerto vale
        if ($best === '' || (!$strict && $bestScore < 4 && !($bestScore >= 2 && $howto))) {
            return null;
        }
        return self::render($best);
    }

    /** A pergunta fala de algo do CRM? Sem isso, o assistente não "adivinha" por palavras soltas (ex.: previsão do tempo). */
    private static function onTopic(string $f): bool
    {
        return self::anchored($f) || (bool) preg_match('/\b(client\w*|venda\w*|vend\w*|propost\w*|orcament\w*|atividade\w*|agenda|conta\w*|contato\w*|campanha\w*|meta\w*|comiss\w*|etapa\w*|ficha|conversa\w*|whatsapp|alerta\w*|relatorio\w*|dashboard|automac\w*|modelo\w*|importa\w*|exporta\w*|duplicad\w*|etiqueta\w*|campo\w*|motivo\w*|roleta|atendente\w*|negoci\w*|fechamento|ganh\w*|perd\w*|valor|canal|canais|edital|sku|contrato\w*|outlook|office|celular|opt-?out|aceite)\b/', $f);
    }

    /** Radicais "parecidos" (mesmo começo): mudar/mudo, fechar/fechamento. */
    private static function same(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $n = min(strlen($a), strlen($b));
        $c = 0;
        while ($c < $n && $a[$c] === $b[$c]) {
            $c++;
        }
        return $c >= 4 || ($c >= 3 && $n <= 5);
    }

    /** Melhor assunto por vocabulário: cobre a maior parte das palavras da pergunta. @return array{0:string,1:array}|null chave e os parecidos */
    private static function lenient(array $qs): ?array
    {
        $qs = array_values(array_filter($qs, fn ($w) => strlen($w) >= 3));
        if (count($qs) < 2) {
            return null;
        }
        $scored = [];
        foreach (self::topics() as $key => [, $title, $words]) {
            $bag = [];
            foreach (array_merge($words, [$title]) as $w) {
                $bag = array_merge($bag, self::stems($w));
            }
            $bag = array_unique($bag);
            $hits = 0;
            foreach ($qs as $q) {
                foreach ($bag as $b) {
                    if (self::same($q, $b)) {
                        $hits++;
                        break;
                    }
                }
            }
            if ($hits >= 2 && $hits / count($qs) >= 0.6) {
                $scored[$key] = $hits / count($qs) + $hits / 100 - count($bag) / 10000;
            }
        }
        if (!$scored) {
            return null;
        }
        arsort($scored);
        $keys = array_keys($scored);
        return [$keys[0], array_slice($keys, 1, 2)];
    }

    private static function render(string $key): array
    {
        $T = self::topics();
        [$group, $title, , $text, $buttons] = $T[$key];
        $actions = [];
        foreach ($buttons as [$label, $icon, $path]) {
            $actions[] = ['kind' => 'app', 'label' => $label, 'icon' => $icon, 'url' => Menu::url($path)];
        }
        // outras dúvidas do mesmo grupo
        $sibs = array_values(array_filter(array_keys($T), fn ($k) => $k !== $key && $T[$k][0] === $group));
        shuffle($sibs);
        return [$title . "\n\n" . $text, $actions, self::chips(array_slice($sibs, 0, 3), 3)];
    }

    // ------------------------------------------------------------------ consultas ao vivo (com as permissões de quem pergunta)

    private const DATA_RE = '/\b(quais|quantos?|quantas?|quanto|quem|lista\w*|mostr\w*|status|situacao|como (esta|estao|anda|andam|vai|foi)|me (diga|fale|informe))\b/';

    private static function money(float $v): string
    {
        return Conversa::money($v);
    }

    private static function day(?string $d): string
    {
        return $d ? date('d/m/Y', strtotime($d)) : '—';
    }

    private static function cicloOn(): bool
    {
        return Plugin::isPluginActive('ciclo') && class_exists(\GlpiPlugin\Ciclo\Ciclo::class);
    }

    /** Situação "Interrompido" do ciclo (só existe a partir do Ciclo Financeiro 1.0.5). */
    private static function paused(): int
    {
        return defined('GlpiPlugin\\Ciclo\\Ciclo::PAUSED') ? (int) constant('GlpiPlugin\\Ciclo\\Ciclo::PAUSED') : -1;
    }

    private static function cicloCanView(): bool
    {
        return self::cicloOn() && \GlpiPlugin\Ciclo\Ciclo::canView();
    }

    /** @return array<int,array> id => linha do ciclo (só os que a pessoa pode ver) */
    private static function cicloMap(array $ids): array
    {
        global $DB;
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids || !self::cicloOn() || !$DB->tableExists(\GlpiPlugin\Ciclo\Ciclo::getTable())) {
            return [];
        }
        $t = \GlpiPlugin\Ciclo\Ciclo::getTable();
        $out = [];
        $where = ['id' => $ids, 'is_deleted' => 0];
        if (self::cicloCanView()) {
            $where += getEntitiesRestrictCriteria($t);
        }
        foreach ($DB->request(['FROM' => $t, 'WHERE' => $where]) as $r) {
            $out[(int) $r['id']] = $r;
        }
        return $out;
    }

    /** "CF-00026 · Em andamento · fase: Validação da documentação · 12 dias". */
    private static function cicloLine(array $c): string
    {
        $C = \GlpiPlugin\Ciclo\Ciclo::class;
        $status = $C::STATUSES[(int) $c['status']][0] ?? '—';
        $out = $C::code((int) $c['id']) . ' · ' . $status;
        if (self::cicloCanView()) {
            if ((int) $c['status'] === $C::OPEN || (int) $c['status'] === self::paused()) {
                $phase = (string) ($c['current_phase'] ?? '');
                if ($phase !== '') {
                    $out .= ' · fase: ' . \GlpiPlugin\Ciclo\Fase::name($phase);
                }
                $out .= ' · ' . max(0, (int) round($C::cycleSeconds($c) / 86400)) . ' dia(s) no ciclo';
            } elseif ((int) $c['status'] === $C::DONE && !empty($c['date_end'])) {
                $out .= ' em ' . self::day($c['date_end']);
            }
            if ((int) ($c['returns'] ?? 0) > 0) {
                $out .= ' · ' . (int) $c['returns'] . ' devolução(ões)';
            }
        }
        return $out;
    }

    private static function oppLink(array $r, string $label = ''): array
    {
        return ['kind' => 'app', 'label' => $label !== '' ? $label : Conversa::code((int) $r['id']) . ' · ' . mb_substr(Conversa::title($r), 0, 28), 'icon' => 'ti-file-description',
            'url' => Menu::url('/front/oportunidade.php?id=' . (int) $r['id'])];
    }

    private static function cicloLink(array $c): ?array
    {
        if (!self::cicloCanView()) {
            return null;
        }
        return ['kind' => 'app', 'label' => 'Ciclo ' . \GlpiPlugin\Ciclo\Ciclo::code((int) $c['id']), 'icon' => 'ti-recycle', 'url' => \GlpiPlugin\Ciclo\Ciclo::getFormURLWithID((int) $c['id'])];
    }

    /** Oportunidades visíveis para a pessoa. */
    private static function rows(array $where, string $order = 'id DESC', int $limit = 3000): array
    {
        global $DB;
        $t = Conversa::getTable();
        return iterator_to_array($DB->request(['FROM' => $t, 'WHERE' => Conversa::scope($t) + $where, 'ORDER' => [$order], 'LIMIT' => $limit]), false);
    }

    /** Período citado na pergunta: [início, fim, rótulo]. */
    private static function period(string $f): array
    {
        $months = ['janeiro' => 1, 'fevereiro' => 2, 'marco' => 3, 'abril' => 4, 'maio' => 5, 'junho' => 6, 'julho' => 7, 'agosto' => 8, 'setembro' => 9, 'outubro' => 10, 'novembro' => 11, 'dezembro' => 12];
        $names = [1 => 'janeiro', 2 => 'fevereiro', 3 => 'março', 4 => 'abril', 5 => 'maio', 6 => 'junho', 7 => 'julho', 8 => 'agosto', 9 => 'setembro', 10 => 'outubro', 11 => 'novembro', 12 => 'dezembro'];
        if (preg_match('/\bhoje\b/', $f)) {
            return [date('Y-m-d 00:00:00'), null, 'hoje'];
        }
        if (preg_match('/\b(esta|essa|nesta|nessa) semana\b|\bna semana\b/', $f)) {
            return [date('Y-m-d 00:00:00', strtotime('monday this week')), null, 'nesta semana'];
        }
        if (preg_match('/\bmes passado\b|\bultimo mes\b/', $f)) {
            return [date('Y-m-01 00:00:00', strtotime('first day of last month')), date('Y-m-01 00:00:00'), 'no mês passado'];
        }
        if (preg_match('/\b(este|esse|neste|nesse) mes\b|\bmes atual\b|\bno mes\b/', $f)) {
            return [date('Y-m-01 00:00:00'), null, 'neste mês'];
        }
        if (preg_match('/\b(este|esse|neste|nesse) ano\b|\bno ano\b/', $f)) {
            return [date('Y-01-01 00:00:00'), null, 'neste ano'];
        }
        if (preg_match('/\bultimos? (\d{1,3}) dias\b/', $f, $m)) {
            return [date('Y-m-d 00:00:00', strtotime('-' . (int) $m[1] . ' days')), null, 'nos últimos ' . (int) $m[1] . ' dias'];
        }
        if (preg_match('/\b(' . implode('|', array_keys($months)) . ')\b(?: de (20\d\d))?/', $f, $m)) {
            $mo = $months[$m[1]];
            $y = (int) ($m[2] ?? 0) ?: ($mo > (int) date('n') ? (int) date('Y') - 1 : (int) date('Y'));
            return [sprintf('%04d-%02d-01 00:00:00', $y, $mo), date('Y-m-01 00:00:00', strtotime(sprintf('%04d-%02d-01 +1 month', $y, $mo))), 'em ' . $names[$mo] . ' de ' . $y];
        }
        if (preg_match('/\b(20\d\d)\b/', $f, $m)) {
            return [$m[1] . '-01-01 00:00:00', ((int) $m[1] + 1) . '-01-01 00:00:00', 'em ' . $m[1]];
        }
        return [null, null, ''];
    }

    /** Cliente citado na pergunta (nome de empresa/contato das oportunidades visíveis ou de ciclos). */
    private static function clientIn(string $f): string
    {
        global $DB;
        $t = Conversa::getTable();
        $names = [];
        foreach ($DB->request(['SELECT' => ['company', 'name'], 'FROM' => $t, 'WHERE' => Conversa::scope($t), 'LIMIT' => 3000]) as $r) {
            foreach ([$r['company'] ?? '', $r['name'] ?? ''] as $n) {
                $n = trim((string) preg_replace('/^\[Demo\]\s*/u', '', (string) $n));
                if (mb_strlen($n) >= 4) {
                    $names[$n] = true;
                }
            }
        }
        if (self::cicloCanView() && $DB->tableExists(\GlpiPlugin\Ciclo\Ciclo::getTable())) {
            $ct = \GlpiPlugin\Ciclo\Ciclo::getTable();
            foreach ($DB->request(['SELECT' => ['customer'], 'FROM' => $ct, 'WHERE' => ['is_deleted' => 0] + getEntitiesRestrictCriteria($ct), 'LIMIT' => 2000]) as $r) {
                $n = trim((string) preg_replace('/^\[Demo\]\s*/u', '', (string) $r['customer']));
                if (mb_strlen($n) >= 4) {
                    $names[$n] = true;
                }
            }
        }
        $best = '';
        foreach (array_keys($names) as $n) {
            $nf = self::fold($n);
            if (mb_strlen($nf) > mb_strlen(self::fold($best)) && str_contains($f, $nf)) {
                $best = $n;
            }
        }
        return $best;
    }

    private static function dynamic(string $q, string $f): ?array
    {
        $codeCf = preg_match('/\bcf[- ]?0*(\d{1,6})\b/', $f, $mCf) ? (int) $mCf[1] : 0;
        $codeOp = preg_match('/\bop[- ]?0*(\d{1,6})\b/', $f, $mOp) ? (int) $mOp[1] : 0;
        if ($codeCf) {
            return self::byCiclo($codeCf);
        }
        if ($codeOp) {
            return self::byOpp($codeOp);
        }
        $data = (bool) preg_match(self::DATA_RE, $f);
        $howto = !$data && preg_match(self::HOWTO_RE, $f);
        $client = self::clientIn($f);
        // pergunta de "como/onde" sem cliente citado é do conhecimento escrito
        if ($howto && $client === '') {
            return null;
        }

        // quem está mais perto de fechar
        if (preg_match('/\b(proxim\w*|perto|pertinho|prestes)\b.{0,14}\b(de |a )?fechar\b|\bquase fechand\w*|\bquem vai fechar\b|\bmaior chance\b|\bchances? de fechar\b|\bmais quentes?\b.{0,15}\b(cliente|negociac|oportunidade)|\bprioridade\b.{0,15}\b(vend|negociac|fechar)/', $f)) {
            return self::closest();
        }
        // andamento detalhado das negociações / cards do funil
        $stage = self::stageIn($f);
        if ($client === '' && preg_match('/\b(andamento|panorama|resumo|detalh\w*|raio x)\b.{0,35}\b(negociac\w*|funil|oportunidades|vendas|pipeline|cards?)\b|\b(negociac\w*|funil|cards?)\b.{0,35}\b(andamento|detalh\w*)\b|\bcomo (esta|estao|anda|andam)\b.{0,25}\b(negociac\w*|funil|oportunidades|cards?|vendas)\b|\bquantos (clientes|cards|oportunidades|negocios|leads)\b.{0,30}\b(funil|abert\w*|negociac\w*|etapa)\b|\b(cards?|negociac\w*|oportunidades) (do|no|em) (funil|aberto)\b|\bquantos clientes\b.{0,20}\bfunil\b/', $f) && !$stage) {
            return self::funnel();
        }
        if ($client === '' && $stage && ($data || preg_match('/\b(cards?|clientes?|oportunidades?|negociac\w*)\b/', $f)) && !$howto) {
            return self::byStage($stage);
        }
        // novas oportunidades (entradas recentes)
        if ($client === '' && preg_match('/\b(novas?|recentes?|ultimas?|chegaram|entraram|entrou|surgiram|registradas?)\b.{0,30}\b(oportunidades?|entradas?|negocios?|demandas?)\b|\b(oportunidades?|entradas?|negocios?)\b.{0,30}\b(novas?|recentes?|chegaram|entraram|entrou|surgiram|registradas?)\b/', $f) && !$howto) {
            return self::newOpps($f);
        }
        // últimas vendas / clientes novos = vendas ganhas mais recentes
        if ($client === '' && preg_match('/\bultimas? vendas?\b|\bvendas? recentes?\b|\bultimos? clientes?\b|\bclientes? novos?\b|\bnovos? clientes?\b|\bvendas? (do|no|nesse|neste|desse|deste) (mes|ano|periodo)\b/', $f)) {
            return self::closedClients($f);
        }
        // maiores oportunidades / maiores clientes
        if ($client === '' && preg_match('/\b(maior(?:es)?|menor(?:es)?|mais valios[ao]s?|maior valor|top)\b.{0,30}\b(oportunidades?|clientes?|negocios?|vendas?|contratos?)\b|\b(oportunidades?|clientes?|negocios?)\b.{0,20}\b(de )?maior valor\b/', $f)) {
            return self::biggest($f);
        }
        // clientes parados / há mais tempo sem contato
        if (preg_match('/\b(sem contato|sem retorno|sem interacao|esquecid\w*|abandonad\w*|ha mais tempo parad\w*|mais antig\w*|mais velh\w*)\b/', $f) && preg_match('/\b(clientes?|oportunidades?|negocios?)\b/', $f)) {
            return self::stale();
        }
        if (preg_match('/\b(clientes?|empresas?|vendas?|negocios?|oportunidades?|contratos?)\b.{0,25}\b(fechad\w*|fecharam|ganh\w*|concretizad\w*)|\bquem fechou\b|\bfechamos\b|\bfecharam\b|\bfechou\b|\bvendemos\b|\bquanto vendemos\b|\b(total|valor) (de |das |das? )?vend(as|ido|idos)\b|\bvendid[oa]s?\b|\bvendas? (do|no|nos|na|nas|dos)\b/', $f) && !preg_match('/\bciclos?\b/', $f)) {
            if ($client !== '') {
                return self::byClient($client);
            }
            return self::closedClients($f);
        }
        if (preg_match('/\bciclos?\b/', $f)) {
            // "quais são as fases do ciclo?" é conhecimento escrito; lista de ciclos é consulta (situação, cliente ou pedido de lista)
            $concept = (bool) preg_match('/\b(fases?|etapas?|significa\w*|conceito|funciona|slo|areas?)\b/', $f);
            $listing = (bool) preg_match('/\b(em andamento|abert\w*|interromp\w*|pausad\w*|parad\w*|concluid\w*|finalizad\w*|cancelad\w*|todos|lista\w*|quantos|quantas|atrasad\w*)\b/', $f);
            if ($client !== '' || $listing || ($data && !$concept)) {
                return self::ciclos($f, $client);
            }
            return null;
        }
        if ($client !== '' && ($data || preg_match('/\b(negociac\w*|proposta|oportunidade\w*|cliente|fech\w*|valor|ciclo\w*|esta|andamento)\b/', $f))) {
            return self::byClient($client);
        }
        if (preg_match('/\b(perdid\w*|perdemos|perdeu|motivos? (da|de) perda)\b/', $f)) {
            return self::lost($f);
        }
        if (preg_match('/\b(minhas?|meus)\b.{0,20}\b(oportunidades?|negociac\w*|vendas?|clientes?|entradas?)\b/', $f)) {
            return self::mine();
        }
        if (preg_match('/\bsem (atendente|dono|responsavel)\b/', $f)) {
            return self::noAttendant();
        }
        if (preg_match('/\b(sem resposta|aguardando resposta|paradas?|esperando resposta)\b/', $f) && preg_match('/\b(conversas?|clientes?|oportunidades?|whatsapp)\b/', $f)) {
            return self::waiting();
        }
        if (preg_match('/\bleads?\b/', $f) && preg_match('/\b(quantos?|quantas?|total|lista\w*|mostr\w*)\b|\bleads? (novos?|quentes?|convertid\w*)\b|\b(novos|quentes|convertidos)\b/', $f)) {
            return self::leads($f);
        }
        if (preg_match('/\b(oportunidades? quentes?|quentes?)\b/', $f) && $data) {
            return self::hot();
        }
        if (preg_match('/\bpipeline\b|\bprevisao (ponderada|de vendas|de receita|do funil|comercial)\b/', $f) || (preg_match('/\b(em aberto|abert[oa]s?|funil)\b/', $f) && preg_match('/\b(quanto|quantas?|quantos?|valor|total)\b/', $f))) {
            return self::funnel();
        }
        // pergunta de dados sobre o funil/clientes que nada acima pegou: panorama do funil (melhor que uma resposta de manual fora de lugar)
        if (preg_match('/\b(quanto|quantos|quantas)\b|\bquais (clientes|oportunidades|negociacoes) (estao|tem|ha|existem)\b|\b(mais|menos) (clientes|cards|oportunidades)\b|\bqual (o )?(valor|total)\b/', $f) && preg_match('/\b(funil|clientes?|oportunidades?|negociac\w*|pipeline)\b/', $f) && !preg_match('/\b(como|onde|por que|porque|posso|significa|configur\w*|cadastr\w*|cri[ao]\w*)\b/', $f)) {
            return self::funnel();
        }
        return null;
    }

    private static function noAccess(): array
    {
        return ['Seu perfil não pode consultar essas informações no CRM.', []];
    }

    /** Clientes fechados (vendas ganhas) com o ciclo financeiro de cada um. */
    private static function closedClients(string $f): array
    {
        $t = Conversa::getTable();
        [$from, $to, $label] = self::period($f);
        $where = ["$t.status" => Conversa::WON];
        if ($from) {
            $where[] = ["$t.date_closed" => ['>=', $from]];
        }
        if ($to) {
            $where[] = ["$t.date_closed" => ['<', $to]];
        }
        $rows = self::rows($where, 'date_closed DESC');
        if (!$rows) {
            return ['Não encontrei clientes fechados' . ($label !== '' ? ' ' . $label : '') . ' entre as oportunidades que você pode ver.', [['kind' => 'app', 'label' => 'Ver entradas fechadas', 'icon' => 'ti-inbox', 'url' => Menu::url('/front/entradas.php?situacao=fechadas')]]];
        }
        $cm = self::cicloMap(array_column($rows, 'ciclo_id'));
        $total = array_sum(array_map(fn ($r) => (float) $r['value'], $rows));
        $by = ['aberto' => 0, 'pausado' => 0, 'feito' => 0, 'cancelado' => 0, 'sem' => 0];
        foreach ($rows as $r) {
            $c = $cm[(int) $r['ciclo_id']] ?? null;
            if (!$c) {
                $by['sem']++;
                continue;
            }
            $s = (int) $c['status'];
            $key = match (true) {
                $s === 1 => 'aberto', $s === 2 => 'feito', $s === 3 => 'cancelado', default => 'pausado',
            };
            $by[$key]++;
        }
        $text = ($label === '' ? 'Últimas vendas fechadas (mais recentes primeiro)' : 'Clientes fechados ' . $label) . ': ' . count($rows) . ' venda(s) no total, ' . self::money($total) . ".\n";
        if (self::cicloOn()) {
            $parts = [];
            foreach (['aberto' => 'em andamento', 'pausado' => 'interrompido(s)', 'feito' => 'concluído(s)', 'cancelado' => 'cancelado(s)', 'sem' => 'sem ciclo'] as $k => $l) {
                if ($by[$k]) {
                    $parts[] = $by[$k] . ' ' . $l;
                }
            }
            $text .= 'Ciclos financeiros: ' . implode(', ', $parts) . ".\n";
        }
        $text .= "\n";
        $actions = [];
        foreach (array_slice($rows, 0, 8) as $i => $r) {
            $c = $cm[(int) $r['ciclo_id']] ?? null;
            $text .= '• ' . Conversa::title($r) . ' (' . Conversa::code((int) $r['id']) . ') · ' . self::money((float) $r['value']) . ' · fechada em ' . self::day($r['date_closed'])
                . ' · ' . ($c ? self::cicloLine($c) : (self::cicloOn() ? 'sem ciclo financeiro aberto' : 'ciclo financeiro não instalado')) . "\n";
            if ($i < 4) {
                $actions[] = self::oppLink($r);
            }
        }
        if (count($rows) > 8) {
            $text .= '… e mais ' . (count($rows) - 8) . ". Use a lista de entradas fechadas para ver todas.\n";
        }
        $actions[] = ['kind' => 'app', 'label' => 'Ver entradas fechadas', 'icon' => 'ti-inbox', 'url' => Menu::url('/front/entradas.php?situacao=fechadas')];
        if (self::cicloCanView()) {
            $actions[] = ['kind' => 'app', 'label' => 'Abrir o Ciclo Financeiro', 'icon' => 'ti-recycle', 'url' => \GlpiPlugin\Ciclo\Ciclo::getSearchURL()];
        }
        return [rtrim($text), $actions];
    }

    /** Ciclos financeiros (de clientes fechados): por situação ou de um cliente. */
    private static function ciclos(string $f, string $client): array
    {
        global $DB;
        if (!self::cicloOn()) {
            return ['O plugin Ciclo Financeiro não está ativo neste GLPI; o CRM só abre o ciclo quando ele está ativo.', []];
        }
        if (!self::cicloCanView()) {
            return ['Seu perfil não tem acesso ao Ciclo Financeiro, por isso não consigo listar os ciclos. Pergunte pela oportunidade (ex.: "status da OP-00012") para ver o código e a situação do ciclo dela.', []];
        }
        $ct = \GlpiPlugin\Ciclo\Ciclo::getTable();
        $C = \GlpiPlugin\Ciclo\Ciclo::class;
        $where = ['is_deleted' => 0] + getEntitiesRestrictCriteria($ct);
        $label = '';
        if ($client !== '') {
            $where['customer'] = ['LIKE', '%' . $client . '%'];
            $label = ' de ' . $client;
        }
        $st = null;
        if (preg_match('/\binterromp\w*|\bpausad\w*|\bparad\w*/', $f)) {
            $st = $C::PAUSED;
        } elseif (preg_match('/\bem andamento\b|\babert\w*|\bativ\w*/', $f)) {
            $st = $C::OPEN;
        } elseif (preg_match('/\bconcluid\w*|\bfinalizad\w*|\bencerrad\w*/', $f)) {
            $st = $C::DONE;
        } elseif (preg_match('/\bcancelad\w*/', $f)) {
            $st = $C::CANCELED;
        }
        if ($st !== null) {
            $where['status'] = $st;
        }
        $all = iterator_to_array($DB->request(['FROM' => $ct, 'WHERE' => $where, 'ORDER' => ['date_closing DESC', 'id DESC'], 'LIMIT' => 500]), false);
        $stLabel = $st !== null ? mb_strtolower($C::STATUSES[$st][0]) : '';
        if (!$all) {
            return ['Não encontrei ciclos financeiros' . $label . ($stLabel !== '' ? ' ' . $stLabel . 's' : '') . ' que você possa ver.', [['kind' => 'app', 'label' => 'Abrir o Ciclo Financeiro', 'icon' => 'ti-recycle', 'url' => $C::getSearchURL()]]];
        }
        $count = [];
        foreach ($all as $c) {
            $count[(int) $c['status']] = ($count[(int) $c['status']] ?? 0) + 1;
        }
        $parts = [];
        foreach ($C::STATUSES as $k => $s) {
            if (!empty($count[$k])) {
                $parts[] = $count[$k] . ' ' . mb_strtolower($s[0]);
            }
        }
        $text = 'Ciclos financeiros' . $label . ($stLabel !== '' ? ' (' . $stLabel . ')' : '') . ': ' . count($all) . ' (' . implode(', ', $parts) . '), ' . self::money(array_sum(array_map(fn ($c) => (float) $c['amount'], $all))) . ".\n\n";
        $actions = [];
        foreach (array_slice($all, 0, 8) as $i => $c) {
            $text .= '• ' . trim((string) preg_replace('/^\[Demo\]\s*/u', '', (string) $c['customer'])) . ' · ' . self::money((float) $c['amount']) . ' · ' . self::cicloLine($c)
                . (trim((string) $c['opportunity']) !== '' ? ' · oportunidade ' . $c['opportunity'] : '') . "\n";
            if ($i < 4 && ($l = self::cicloLink($c))) {
                $actions[] = $l;
            }
        }
        if (count($all) > 8) {
            $text .= '… e mais ' . (count($all) - 8) . ".\n";
        }
        $actions[] = ['kind' => 'app', 'label' => 'Abrir o Ciclo Financeiro', 'icon' => 'ti-recycle', 'url' => $C::getSearchURL()];
        return [rtrim($text), $actions];
    }

    /** Tudo de um cliente: oportunidades (abertas e fechadas) e ciclos financeiros. */
    private static function byClient(string $client): array
    {
        global $DB;
        $t = Conversa::getTable();
        $like = '%' . $client . '%';
        $rows = self::rows([['OR' => ["$t.company" => ['LIKE', $like], "$t.name" => ['LIKE', $like]]]], 'id DESC', 200);
        $cm = self::cicloMap(array_column($rows, 'ciclo_id'));
        $etapas = Etapa::all();
        $text = 'Cliente ' . $client . ":\n";
        $actions = [];
        $won = 0;
        foreach (array_slice($rows, 0, 6) as $i => $r) {
            $st = (int) $r['status'];
            $where = match ($st) {
                Conversa::WON => 'VENDA FECHADA em ' . self::day($r['date_closed']),
                Conversa::LOST => 'perdida em ' . self::day($r['date_closed']) . ((string) $r['lost_reason'] !== '' ? ' (' . $r['lost_reason'] . ')' : ''),
                default => 'aberta na etapa ' . ($etapas[(int) $r['plugin_crm_etapas_id']]['name'] ?? '—'),
            };
            $c = $cm[(int) $r['ciclo_id']] ?? null;
            $text .= '• ' . Conversa::code((int) $r['id']) . ' · ' . self::money((float) $r['value']) . ' · ' . $where . ($c ? ' · ciclo ' . self::cicloLine($c) : '') . "\n";
            if ($i < 3) {
                $actions[] = self::oppLink($r);
            }
        }
        foreach ($rows as $r) {
            $won += (int) $r['status'] === Conversa::WON ? 1 : 0;
        }
        if (!$rows) {
            $text .= "Nenhuma oportunidade deste cliente entre as que você pode ver.\n";
        } elseif (count($rows) > 6) {
            $text .= '… e mais ' . (count($rows) - 6) . " oportunidade(s).\n";
        }
        // ciclos do cliente que o CRM não ligou a uma oportunidade (ex.: abertos direto no Ciclo)
        if (self::cicloCanView() && $DB->tableExists(\GlpiPlugin\Ciclo\Ciclo::getTable())) {
            $ct = \GlpiPlugin\Ciclo\Ciclo::getTable();
            $known = array_map('intval', array_column($rows, 'ciclo_id'));
            $extra = array_filter(iterator_to_array($DB->request(['FROM' => $ct, 'WHERE' => ['is_deleted' => 0, 'customer' => ['LIKE', $like]] + getEntitiesRestrictCriteria($ct), 'ORDER' => ['id DESC'], 'LIMIT' => 10]), false),
                fn ($c) => !in_array((int) $c['id'], $known, true));
            foreach (array_slice($extra, 0, 4) as $c) {
                $text .= '• Ciclo financeiro sem oportunidade no CRM: ' . self::money((float) $c['amount']) . ' · ' . self::cicloLine($c) . "\n";
                if (($l = self::cicloLink($c)) && count($actions) < 6) {
                    $actions[] = $l;
                }
            }
        }
        if ($won) {
            $text .= "\nEste cliente já fechou venda com a gente.";
        }
        return [rtrim($text), $actions];
    }

    private static function byOpp(int $id): array
    {
        try {
            $c = Conversa::load($id);
        } catch (\Throwable $e) {
            return ['Não encontrei a oportunidade ' . Conversa::code($id) . ' (ou você não tem acesso a ela).', []];
        }
        $r = $c->fields;
        $etapas = Etapa::all();
        $st = (int) $r['status'];
        $cm = self::cicloMap([(int) $r['ciclo_id']]);
        $ciclo = $cm[(int) $r['ciclo_id']] ?? null;
        $lines = [
            Conversa::code($id) . ' · ' . Conversa::title($r) . ' (' . (Conversa::CLIENT_TYPES[$r['client_type']][0] ?? '') . ', ' . Conversa::sourceLabel((string) $r['source']) . ')',
            'Situação: ' . (Conversa::STATUSES[$st][0] ?? '—') . ($st === Conversa::OPEN ? ' · etapa ' . ($etapas[(int) $r['plugin_crm_etapas_id']]['name'] ?? '—') : ($r['date_closed'] ? ' em ' . self::day($r['date_closed']) : '')),
            'Valor: ' . self::money((float) $r['value']) . ' · atendente: ' . Conversa::attendantName((int) $r['users_id_attendant']),
        ];
        if ((string) $r['subject'] !== '') {
            $lines[] = 'Assunto: ' . $r['subject'];
        }
        if ($st === Conversa::LOST && (string) $r['lost_reason'] !== '') {
            $lines[] = 'Motivo da perda: ' . $r['lost_reason'];
        }
        if ($r['client_type'] === 'publico' && countElementsInTable(Documento::getTable(), ['plugin_crm_conversas_id' => $id, 'doc_type' => 'edital']) === 0) {
            $lines[] = 'Atenção: cliente público sem o edital anexado.';
        }
        $lines[] = $ciclo ? 'Ciclo financeiro: ' . self::cicloLine($ciclo) : ((int) $r['ciclo_id'] ? 'Ciclo financeiro: ' . \GlpiPlugin\Ciclo\Ciclo::code((int) $r['ciclo_id']) . ' (sem acesso para ver os detalhes)' : 'Ciclo financeiro: ainda não aberto.');
        $actions = [self::oppLink($r, 'Abrir a ficha')];
        if ($ciclo && ($l = self::cicloLink($ciclo))) {
            $actions[] = $l;
        }
        return [implode("\n", $lines), $actions];
    }

    private static function byCiclo(int $id): array
    {
        if (!self::cicloOn()) {
            return ['O plugin Ciclo Financeiro não está ativo neste GLPI.', []];
        }
        $cm = self::cicloMap([$id]);
        $C = \GlpiPlugin\Ciclo\Ciclo::class;
        if (empty($cm[$id])) {
            return ['Não encontrei o ciclo ' . $C::code($id) . ' (ou você não tem acesso a ele).', []];
        }
        $c = $cm[$id];
        $lines = [$C::code($id) . ' · ' . trim((string) preg_replace('/^\[Demo\]\s*/u', '', (string) $c['name'])), 'Cliente: ' . trim((string) preg_replace('/^\[Demo\]\s*/u', '', (string) $c['customer'])) . ' · valor ' . self::money((float) $c['amount']),
            'Situação: ' . self::cicloLine($c), 'Aviso de fechamento em ' . self::day($c['date_closing'])];
        $actions = [];
        global $DB;
        $opp = $DB->request(['FROM' => Conversa::getTable(), 'WHERE' => Conversa::scope(Conversa::getTable()) + ['ciclo_id' => $id], 'LIMIT' => 1])->current();
        if ($opp) {
            $lines[] = 'Veio da oportunidade ' . Conversa::code((int) $opp['id']) . ' no CRM.';
            $actions[] = self::oppLink($opp, 'Abrir a oportunidade');
        }
        if ((int) $c['status'] === self::paused()) {
            $lines[] = 'Está interrompido: a oportunidade voltou para a negociação no CRM e o ciclo só segue quando ela for de novo para o Fechamento.';
        }
        if (($l = self::cicloLink($c))) {
            array_unshift($actions, $l);
        }
        return [implode("\n", $lines), $actions];
    }

    /** Etapa citada na pergunta (por nome). @return array{id:int,name:string}|null */
    private static function stageIn(string $f): ?array
    {
        $best = null;
        foreach (Etapa::all() as $id => $e) {
            $n = self::fold($e['name']);
            // "entrada" sozinha é palavra comum ("nova entrada"): só vale com "etapa/coluna" por perto
            if ($n === 'entrada' && !preg_match('/\\b(etapa|coluna)\\b.{0,15}\\bentrada\\b|\\bentrada\\b.{0,15}\\b(etapa|coluna)\\b/', $f)) {
                continue;
            }
            if (str_contains($f, $n) && (!$best || mb_strlen($n) > mb_strlen(self::fold($best['name'])))) {
                $best = ['id' => (int) $id, 'name' => $e['name']];
            }
        }
        return $best;
    }

    /** "Cliente (R$ x, atendente, há 3 d)" de um card. */
    private static function card(array $r): string
    {
        $when = Conversa::ago($r['last_message_at'] ?: $r['date_creation']);
        return Conversa::title($r) . ' ' . Conversa::code((int) $r['id']) . ' (' . ((float) $r['value'] > 0 ? self::money((float) $r['value']) : 'sem valor') . ' · ' . ((int) $r['users_id_attendant'] ? Conversa::attendantName((int) $r['users_id_attendant']) : 'sem atendente') . ' · ' . $when . ' sem atividade)';
    }

    /** Andamento detalhado do funil: quantos clientes, valores, cada etapa com seus cards e os pontos de atenção. */
    private static function funnel(): array
    {
        $t = Conversa::getTable();
        $open = self::rows(["$t.status" => Conversa::OPEN]);
        $etapas = Etapa::all();
        $since = date('Y-m-d 00:00:00', strtotime('-30 days'));
        $won = self::rows(["$t.status" => Conversa::WON, ["$t.date_closed" => ['>=', $since]]]);
        $lost = self::rows(["$t.status" => Conversa::LOST, ["$t.date_closed" => ['>=', $since]]]);
        $sum = $weighted = 0.0;
        $by = [];
        $clients = [];
        foreach ($open as $r) {
            $v = (float) $r['value'];
            $e = $etapas[(int) $r['plugin_crm_etapas_id']] ?? null;
            $p = $e['probability'] ?? 0;
            $sum += $v;
            $weighted += $v * $p / 100;
            $by[(int) $r['plugin_crm_etapas_id']][] = $r;
            $clients[mb_strtolower(Conversa::title($r))] = true;
        }
        if (!$open) {
            return ['O funil está vazio: não há oportunidades abertas entre as que você pode ver.', [['kind' => 'app', 'label' => 'Nova entrada', 'icon' => 'ti-plus', 'url' => Menu::url('/front/entrada.php')]]];
        }
        $text = 'Funil agora: ' . count($open) . ' oportunidade(s) abertas de ' . count($clients) . ' cliente(s), ' . self::money($sum) . ' em aberto · previsão ponderada ' . self::money($weighted) . ".\n"
            . 'Últimos 30 dias: ' . count($won) . ' venda(s) fechada(s) (' . self::money(array_sum(array_map(fn ($r) => (float) $r['value'], $won))) . ') e ' . count($lost) . " perdida(s).\n";
        foreach ($etapas as $id => $e) {
            if (empty($by[$id])) {
                continue;
            }
            $list = $by[$id];
            usort($list, fn ($a, $b) => (float) $b['value'] <=> (float) $a['value']);
            $v = array_sum(array_map(fn ($r) => (float) $r['value'], $list));
            $text .= "\n" . $e['name'] . ' (' . $e['probability'] . '%) — ' . count($list) . ' card(s) · ' . self::money($v) . ' · esperado ' . self::money($v * $e['probability'] / 100) . "\n";
            foreach (array_slice($list, 0, 4) as $r) {
                $text .= '  • ' . self::card($r) . "\n";
            }
            if (count($list) > 4) {
                $text .= '  … e mais ' . (count($list) - 4) . "\n";
            }
        }
        // pontos de atenção
        $noAtt = count(array_filter($open, fn ($r) => !(int) $r['users_id_attendant']));
        $today = date('Y-m-d');
        $late = array_filter($open, fn ($r) => !empty($r['deadline']) && $r['deadline'] < $today);
        $soon = array_filter($open, fn ($r) => !empty($r['deadline']) && $r['deadline'] >= $today && $r['deadline'] <= date('Y-m-d', strtotime('+7 days')));
        $stale = array_filter($open, fn ($r) => strtotime((string) ($r['last_message_at'] ?: $r['date_creation'])) < strtotime('-7 days'));
        $att = [];
        if ($noAtt) {
            $att[] = $noAtt . ' sem atendente';
        }
        if ($late) {
            $att[] = count($late) . ' com prazo de resposta vencido';
        }
        if ($soon) {
            $att[] = count($soon) . ' com prazo nos próximos 7 dias';
        }
        if ($stale) {
            $att[] = count($stale) . ' sem atividade há mais de 7 dias';
        }
        $text .= $att ? "\nAtenção: " . implode(' · ', $att) . '.' : "\nNenhum ponto de atenção: todos têm atendente, prazo em dia e atividade recente.";
        $actions = [['kind' => 'app', 'label' => 'Abrir o funil', 'icon' => 'ti-layout-kanban', 'url' => Menu::url('/front/funil.php')], ['kind' => 'app', 'label' => 'Abrir o dashboard', 'icon' => 'ti-chart-bar', 'url' => Menu::url('/front/dashboard.php')]];
        return [rtrim($text), $actions];
    }

    /** Os cards de uma etapa, com valor, atendente e tempo parado. */
    private static function byStage(array $st): array
    {
        $t = Conversa::getTable();
        $rows = self::rows(["$t.status" => Conversa::OPEN, "$t.plugin_crm_etapas_id" => $st['id']], 'value DESC');
        $e = Etapa::all()[$st['id']] ?? ['probability' => 0, 'name' => $st['name']];
        if (!$rows) {
            return ['Não há cards na etapa ' . $st['name'] . ' agora.', [['kind' => 'app', 'label' => 'Abrir o funil', 'icon' => 'ti-layout-kanban', 'url' => Menu::url('/front/funil.php')]]];
        }
        $v = array_sum(array_map(fn ($r) => (float) $r['value'], $rows));
        $text = 'Etapa ' . $st['name'] . ' (' . $e['probability'] . '%): ' . count($rows) . ' card(s), ' . self::money($v) . ' · esperado ' . self::money($v * $e['probability'] / 100) . ".\n\n";
        $actions = [];
        foreach (array_slice($rows, 0, 10) as $i => $r) {
            $text .= '• ' . self::card($r) . "\n";
            if ($i < 4) {
                $actions[] = self::oppLink($r);
            }
        }
        if (count($rows) > 10) {
            $text .= '… e mais ' . (count($rows) - 10) . ".\n";
        }
        return [rtrim($text), $actions];
    }

    /** Quem está mais perto de fechar: maior probabilidade da etapa, depois valor esperado e atividade recente. */
    private static function closest(): array
    {
        global $DB;
        $t = Conversa::getTable();
        $etapas = Etapa::all();
        $list = [];
        foreach (self::rows(["$t.status" => Conversa::OPEN]) as $r) {
            $e = $etapas[(int) $r['plugin_crm_etapas_id']] ?? null;
            if (!$e) {
                continue;
            }
            $idle = max(0, (int) round((time() - strtotime((string) ($r['last_message_at'] ?: $r['date_creation']))) / 86400));
            $list[] = ['r' => $r, 'e' => $e, 'exp' => (float) $r['value'] * $e['probability'] / 100, 'idle' => $idle];
        }
        if (!$list) {
            return ['Não há oportunidades abertas para ranquear.', []];
        }
        usort($list, fn ($a, $b) => [$b['e']['probability'], $b['exp'], -$b['idle']] <=> [$a['e']['probability'], $a['exp'], -$a['idle']]);
        $hint = fn (array $e): string => match ($e['kind']) {
            'fechamento' => 'já está no Fechamento: confirme o envio ao ciclo financeiro e marque a venda como ganha',
            'negociacao' => ($e['name'] === Etapa::RENEGOTIATION) ? 'voltou do ciclo: ajuste o que o Financeiro pediu e siga de novo para o Fechamento' : 'em negociação: feche preço, prazo e condições e siga para o Fechamento',
            'posvenda' => 'em pós-venda',
            default => 'ainda na pré-venda: qualifique e envie o orçamento',
        };
        $text = "Mais perto de fechar agora (pela chance da etapa, depois pelo valor esperado):\n\n";
        $actions = [];
        foreach (array_slice($list, 0, 5) as $i => $x) {
            $r = $x['r'];
            $flags = [];
            if (!(int) $r['users_id_attendant']) {
                $flags[] = 'SEM ATENDENTE';
            }
            if ($x['idle'] >= 7) {
                $flags[] = 'parado há ' . $x['idle'] . ' dias';
            }
            if ($r['client_type'] === 'publico' && countElementsInTable(Documento::getTable(), ['plugin_crm_conversas_id' => (int) $r['id'], 'doc_type' => 'edital']) === 0) {
                $flags[] = 'sem edital';
            }
            $text .= ($i + 1) . '. ' . Conversa::title($r) . ' ' . Conversa::code((int) $r['id']) . ' · ' . $x['e']['name'] . ' (' . $x['e']['probability'] . '%) · ' . ((float) $r['value'] > 0 ? self::money((float) $r['value']) . ' (esperado ' . self::money($x['exp']) . ')' : 'sem valor')
                . ' · ' . ((int) $r['users_id_attendant'] ? Conversa::attendantName((int) $r['users_id_attendant']) : 'sem atendente') . "\n   → " . $hint($x['e']) . ($flags ? ' · atenção: ' . implode(', ', $flags) : '') . "\n";
            $actions[] = self::oppLink($r);
        }
        $actions[] = ['kind' => 'app', 'label' => 'Abrir o funil', 'icon' => 'ti-layout-kanban', 'url' => Menu::url('/front/funil.php')];
        return [rtrim($text), $actions];
    }

    private static function pipeline(): array
    {
        $t = Conversa::getTable();
        $open = self::rows(["$t.status" => Conversa::OPEN]);
        $etapas = Etapa::all();
        $sum = $weighted = 0.0;
        $by = [];
        foreach ($open as $r) {
            $v = (float) $r['value'];
            $e = $etapas[(int) $r['plugin_crm_etapas_id']] ?? ['name' => '—', 'probability' => 0];
            $sum += $v;
            $weighted += $v * $e['probability'] / 100;
            $by[$e['name']] = ($by[$e['name']] ?? ['n' => 0, 'v' => 0.0]);
            $by[$e['name']]['n']++;
            $by[$e['name']]['v'] += $v;
        }
        $since = date('Y-m-d 00:00:00', strtotime('-30 days'));
        $won = self::rows(["$t.status" => Conversa::WON, ["$t.date_closed" => ['>=', $since]]]);
        $lostN = count(self::rows(["$t.status" => Conversa::LOST, ["$t.date_closed" => ['>=', $since]]]));
        $text = 'Funil em aberto: ' . count($open) . ' oportunidade(s), ' . self::money($sum) . ' · previsão ponderada ' . self::money($weighted) . ".\n";
        foreach ($etapas as $e) {
            if (isset($by[$e['name']])) {
                $text .= '• ' . $e['name'] . ': ' . $by[$e['name']]['n'] . ' · ' . self::money($by[$e['name']]['v']) . "\n";
            }
        }
        $text .= "\nÚltimos 30 dias: " . count($won) . ' venda(s) fechada(s) (' . self::money(array_sum(array_map(fn ($r) => (float) $r['value'], $won))) . ') e ' . $lostN . ' perdida(s).';
        return [$text, [['kind' => 'app', 'label' => 'Abrir o funil', 'icon' => 'ti-layout-kanban', 'url' => Menu::url('/front/funil.php')], ['kind' => 'app', 'label' => 'Abrir o dashboard', 'icon' => 'ti-chart-bar', 'url' => Menu::url('/front/dashboard.php')]]];
    }

    private static function lost(string $f): array
    {
        $t = Conversa::getTable();
        [$from, $to, $label] = self::period($f);
        $where = ["$t.status" => Conversa::LOST];
        if ($from) {
            $where[] = ["$t.date_closed" => ['>=', $from]];
        }
        if ($to) {
            $where[] = ["$t.date_closed" => ['<', $to]];
        }
        $rows = self::rows($where, 'date_closed DESC');
        if (!$rows) {
            return ['Não encontrei oportunidades perdidas' . ($label !== '' ? ' ' . $label : '') . ' entre as que você pode ver.', []];
        }
        $reasons = [];
        foreach ($rows as $r) {
            $k = trim((string) $r['lost_reason']) !== '' ? trim((string) $r['lost_reason']) : 'sem motivo informado';
            $reasons[$k] = ($reasons[$k] ?? 0) + 1;
        }
        arsort($reasons);
        $text = 'Oportunidades perdidas' . ($label !== '' ? ' ' . $label : '') . ': ' . count($rows) . ' (' . self::money(array_sum(array_map(fn ($r) => (float) $r['value'], $rows))) . ").\nPrincipais motivos: "
            . implode('; ', array_map(fn ($k, $n) => "$k ($n)", array_keys(array_slice($reasons, 0, 4, true)), array_slice($reasons, 0, 4, true))) . ".\n\n";
        $actions = [];
        foreach (array_slice($rows, 0, 6) as $i => $r) {
            $text .= '• ' . Conversa::title($r) . ' (' . Conversa::code((int) $r['id']) . ') · ' . self::money((float) $r['value']) . ' · ' . self::day($r['date_closed']) . ((string) $r['lost_reason'] !== '' ? ' · ' . $r['lost_reason'] : '') . "\n";
            if ($i < 3) {
                $actions[] = self::oppLink($r);
            }
        }
        return [rtrim($text), $actions];
    }

    private static function mine(): array
    {
        $t = Conversa::getTable();
        $rows = self::rows(["$t.status" => Conversa::OPEN, "$t.users_id_attendant" => (int) \Session::getLoginUserID()], 'last_message_at DESC');
        if (!$rows) {
            return ['Você não tem oportunidades abertas atribuídas a você.', [['kind' => 'app', 'label' => 'Abrir o funil', 'icon' => 'ti-layout-kanban', 'url' => Menu::url('/front/funil.php')]]];
        }
        $etapas = Etapa::all();
        $text = 'Suas oportunidades abertas: ' . count($rows) . ' (' . self::money(array_sum(array_map(fn ($r) => (float) $r['value'], $rows))) . ").\n\n";
        $actions = [];
        foreach (array_slice($rows, 0, 8) as $i => $r) {
            $text .= '• ' . Conversa::title($r) . ' (' . Conversa::code((int) $r['id']) . ') · ' . ($etapas[(int) $r['plugin_crm_etapas_id']]['name'] ?? '—') . ' · ' . self::money((float) $r['value']) . ' · sem atividade há ' . Conversa::ago($r['last_message_at'] ?: $r['date_creation']) . "\n";
            if ($i < 4) {
                $actions[] = self::oppLink($r);
            }
        }
        return [rtrim($text), $actions];
    }

    private static function noAttendant(): array
    {
        $t = Conversa::getTable();
        $rows = self::rows(["$t.status" => Conversa::OPEN, "$t.users_id_attendant" => 0], 'date_creation DESC');
        if (!$rows) {
            return ['Não há oportunidades abertas sem atendente.', []];
        }
        $text = 'Oportunidades abertas sem atendente: ' . count($rows) . ".\n\n";
        $actions = [];
        foreach (array_slice($rows, 0, 8) as $i => $r) {
            $text .= '• ' . Conversa::title($r) . ' (' . Conversa::code((int) $r['id']) . ') · ' . self::money((float) $r['value']) . ' · entrou há ' . Conversa::ago($r['date_creation']) . "\n";
            if ($i < 4) {
                $actions[] = self::oppLink($r);
            }
        }
        $actions[] = ['kind' => 'app', 'label' => 'Atribuir nas conversas', 'icon' => 'ti-message-2', 'url' => Menu::url('/front/conversas.php')];
        return [rtrim($text), $actions];
    }

    private static function waiting(): array
    {
        $t = Conversa::getTable();
        $rows = self::rows(["$t.status" => Conversa::OPEN], 'last_message_at ASC', 80);
        $wait = [];
        foreach ($rows as $r) {
            $last = Conversa::lastMessageRow((int) $r['id']);
            if ($last && $last['direction'] === 'in') {
                $wait[] = $r;
            }
        }
        if (!$wait) {
            return ['Nenhuma conversa aguardando resposta entre as que você pode ver.', []];
        }
        $text = 'Conversas aguardando a sua resposta: ' . count($wait) . " (o SLA é de " . Settings::slaMinutes() . " min).\n\n";
        $actions = [];
        foreach (array_slice($wait, 0, 8) as $i => $r) {
            $text .= '• ' . Conversa::title($r) . ' (' . Conversa::code((int) $r['id']) . ') · cliente falou há ' . Conversa::ago($r['last_message_at']) . "\n";
            if ($i < 4) {
                $actions[] = ['kind' => 'app', 'label' => mb_substr(Conversa::title($r), 0, 26), 'icon' => 'ti-message-2', 'url' => Menu::url('/front/conversa.php?id=' . (int) $r['id'])];
            }
        }
        return [rtrim($text), $actions];
    }

    /** Oportunidades que entraram recentemente (padrão: últimos 7 dias; aceita hoje, semana, mês...). */
    private static function newOpps(string $f): array
    {
        $t = Conversa::getTable();
        [$from, $to, $label] = self::period($f);
        if (!$from) {
            [$from, $to, $label] = [date('Y-m-d 00:00:00', strtotime('-7 days')), null, 'nos últimos 7 dias'];
        }
        $where = [["$t.date_creation" => ['>=', $from]]];
        if ($to) {
            $where[] = ["$t.date_creation" => ['<', $to]];
        }
        $rows = self::rows($where, 'date_creation DESC', 200);
        $link = ['kind' => 'app', 'label' => 'Abrir as entradas', 'icon' => 'ti-inbox', 'url' => Menu::url('/front/entradas.php')];
        if (!$rows) {
            return ['Não há oportunidades novas ' . $label . ' entre as que você pode ver.', [$link]];
        }
        $etapas = Etapa::all();
        $open = array_filter($rows, fn ($r) => (int) $r['status'] === Conversa::OPEN);
        $text = 'Novas oportunidades ' . $label . ': ' . count($rows) . ' no total, ' . count($open) . ' ainda abertas, ' . self::money(array_sum(array_map(fn ($r) => (float) $r['value'], $rows))) . ".\n\n";
        $actions = [];
        foreach (array_slice($rows, 0, 8) as $i => $r) {
            $text .= '• ' . Conversa::title($r) . ' (' . Conversa::code((int) $r['id']) . ') · ' . self::day($r['date_creation']) . ' · ' . ($etapas[(int) $r['plugin_crm_etapas_id']]['name'] ?? '—') . ' · ' . self::money((float) $r['value']) . "\n";
            if ($i < 4) {
                $actions[] = self::oppLink($r);
            }
        }
        return [rtrim($text), $actions];
    }

    /** Maiores oportunidades abertas e maiores vendas ganhas por valor. */
    private static function biggest(string $f): array
    {
        $t = Conversa::getTable();
        $won = (bool) preg_match('/\b(ganh\w*|fechad\w*|vendas?|contratos?)\b/', $f);
        $small = (bool) preg_match('/\bmenor(es)?\b/', $f);
        $rows = self::rows(["$t.status" => $won ? Conversa::WON : Conversa::OPEN, ["$t.value" => ['>', 0]]], $small ? 'value ASC' : 'value DESC', 8);
        $rows = array_values(array_filter($rows, fn ($r) => (float) $r['value'] > 0));
        if (!$rows) {
            return ['Não encontrei ' . ($won ? 'vendas ganhas' : 'oportunidades abertas') . ' com valor entre as que você pode ver.', []];
        }
        $etapas = Etapa::all();
        $text = ($small ? ($won ? 'Menores vendas ganhas' : 'Menores oportunidades abertas') : ($won ? 'Maiores vendas ganhas' : 'Maiores oportunidades abertas')) . " (por valor):\n\n";
        $actions = [];
        foreach ($rows as $i => $r) {
            $text .= '• ' . Conversa::title($r) . ' (' . Conversa::code((int) $r['id']) . ') · ' . self::money((float) $r['value']) . ($won ? ' · fechada em ' . self::day($r['date_closed']) : ' · ' . ($etapas[(int) $r['plugin_crm_etapas_id']]['name'] ?? '—')) . "\n";
            if ($i < 4) {
                $actions[] = self::oppLink($r);
            }
        }
        return [rtrim($text), $actions];
    }

    /** Oportunidades abertas há mais tempo sem movimentação. */
    private static function stale(): array
    {
        $t = Conversa::getTable();
        $rows = self::rows(["$t.status" => Conversa::OPEN], 'date_mod ASC', 8);
        if (!$rows) {
            return ['Não há oportunidades abertas entre as que você pode ver.', []];
        }
        $etapas = Etapa::all();
        $text = "Oportunidades abertas há mais tempo sem movimentação:\n\n";
        $actions = [];
        foreach ($rows as $i => $r) {
            $days = max(0, (int) floor((time() - strtotime((string) $r['date_mod'])) / 86400));
            $text .= '• ' . Conversa::title($r) . ' (' . Conversa::code((int) $r['id']) . ') · ' . $days . ' dia(s) parada · ' . ($etapas[(int) $r['plugin_crm_etapas_id']]['name'] ?? '—') . ' · ' . self::money((float) $r['value']) . "\n";
            if ($i < 4) {
                $actions[] = self::oppLink($r);
            }
        }
        return [rtrim($text), $actions];
    }

    private static function hot(): array
    {
        $t = Conversa::getTable();
        $etapas = Etapa::all();
        $list = [];
        foreach (self::rows(["$t.status" => Conversa::OPEN]) as $r) {
            $p = $etapas[(int) $r['plugin_crm_etapas_id']]['probability'] ?? 0;
            if ($p >= 25 && (float) $r['value'] > 0) {
                $list[] = [$r, (float) $r['value'] * $p / 100, $p];
            }
        }
        usort($list, fn ($a, $b) => $b[1] <=> $a[1]);
        if (!$list) {
            return ['Não há oportunidades quentes agora (abertas, com ao menos 25% de chance e valor maior que zero).', []];
        }
        $text = "As oportunidades de maior valor esperado (valor × probabilidade da etapa):\n\n";
        $actions = [];
        foreach (array_slice($list, 0, 5) as $i => [$r, $exp, $p]) {
            $text .= '• ' . Conversa::title($r) . ' (' . Conversa::code((int) $r['id']) . ') · ' . ($etapas[(int) $r['plugin_crm_etapas_id']]['name'] ?? '—') . ' · ' . self::money((float) $r['value']) . ' × ' . $p . '% = ' . self::money($exp) . "\n";
            if ($i < 4) {
                $actions[] = self::oppLink($r);
            }
        }
        return [rtrim($text), $actions];
    }

    private static function leads(string $f): array
    {
        global $DB;
        if (!$DB->tableExists(Lead::getTable())) {
            return ['A Gestão de Leads ainda não está instalada neste CRM.', []];
        }
        $t = Lead::getTable();
        $all = iterator_to_array($DB->request(['FROM' => $t, 'ORDER' => ['date_creation DESC'], 'LIMIT' => 3000]), false);
        $by = [];
        foreach ($all as $l) {
            $by[$l['status']] = ($by[$l['status']] ?? 0) + 1;
        }
        $hot = array_values(array_filter($all, fn ($l) => $l['temperature'] === 'quente' && !in_array($l['status'], ['convertido', 'descartado'], true)));
        $text = 'Leads de eventos: ' . count($all) . ' no total. ' . implode(', ', array_map(fn ($k) => ($by[$k] ?? 0) . ' ' . mb_strtolower(Lead::STATUSES[$k][0]), array_keys(Lead::STATUSES))) . ".\n";
        $text .= 'Leads quentes ainda em aberto: ' . count($hot) . ".\n";
        $show = preg_match('/\bquentes?\b/', $f) ? $hot : array_values(array_filter($all, fn ($l) => $l['status'] === 'novo'));
        foreach (array_slice($show, 0, 6) as $l) {
            $text .= '• ' . $l['name'] . ($l['company'] ? ' · ' . $l['company'] : '') . ' · ' . ($l['event_name'] ?: 'evento') . ' · ' . mb_strtolower(Lead::TEMPS[$l['temperature']][0] ?? '') . ' · ' . mb_strtolower(Lead::STATUSES[$l['status']][0] ?? '') . "\n";
        }
        return [rtrim($text), [['kind' => 'app', 'label' => 'Gestão de Leads', 'icon' => 'ti-user-star', 'url' => Menu::url('/front/leads.php')]]];
    }
}
