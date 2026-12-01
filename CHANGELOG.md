# Changelog

## 0.11.1

- **Compatível com o Office 365**: botão *Adicionar ao Outlook (Microsoft 365)* e download `.ics` em cada atividade (o contato vai como convidado); assinatura do calendário pessoal no Outlook (instruções na Agenda); e-mail pelo Microsoft 365 (SMTP `smtp.office365.com` ou OAuth Azure, configurado no GLPI) com o e-mail do vendedor em *Responder para*; nova aba **Microsoft 365** em Automações e modelos (situação do e-mail, passo a passo e e-mail de teste); importação e exportação em **Excel (.xlsx)** além de CSV, com modelo em Excel.
- **Chave geral dos avisos** (Configurações → Alertas → *Avisos ligados*): desligada, o CRM não toca som, não abre pop-up, não envia e-mail de atribuição, não cria lembretes de atividade nem aciona o Escalations; o histórico continua sendo registrado. Os avisos continuam ligados em instalações novas.
- Teste `tests/office011.php`.
- **Assistente do CRM** ensina as funcionalidades da 0.11 (atividades e agenda, propostas e aceite online, contas e importação, automações, roleta, campanhas, metas, análise do funil, Microsoft 365, celular, IA) e avisa da chave geral de avisos; testes em `tests/assistente011.php`.

## 0.11.0

Lacunas em relação aos CRMs de mercado (referência: Ollow/Moskit) preenchidas:

- **Atividades e próxima ação**: atividades (tarefa, ligação, reunião, visita, e-mail, WhatsApp, proposta, follow-up) com data, responsável e lembrete; tela *Atividades* (atrasadas, hoje, semana, sem próxima ação), bloco na ficha e chip no cartão do funil. Alerta de atividade vencendo/atrasada (som e pop-up) e, se o plugin Escalations estiver ativo, escalonamento do prazo.
- **Agenda**: calendário mensal (atividades, sessões, fechamentos previstos e prazos) e assinatura iCalendar pessoal para Google Agenda, Outlook e iPhone.
- **Automações** ("quando isto, faça aquilo"): gatilhos de evento e de tempo, condições e até 4 ações (atribuir/roleta, criar atividade, mover etapa, enviar modelo, etiqueta, avisar, reabrir), com log. Vêm 5 automações prontas, desligadas: roleta e primeiro contato, follow-up de cliente que parou de responder, proposta sem retorno, recuperação de venda perdida e agradecimento pós-venda.
- **Roleta** de atendentes (revezamento ou menor carga) para entradas novas do WhatsApp.
- **Modelos de mensagem** (WhatsApp e e-mail) com variáveis; **e-mail e notas internas** na oportunidade e na caixa de conversas.
- **Campanhas** de WhatsApp (gateway) e e-mail para um público filtrado, com contagem, fila, resultado e **opt-out** por contato.
- **Metas e comissões** por vendedor e da equipe, atingimento do mês e comissão estimada (percentual padrão e por vendedor); CSV.
- **Motivos de perda cadastrados** (lista no lugar do texto livre, com complemento).
- **Análise do funil**: previsão por mês de fechamento (novo campo *Fechamento previsto*), conversão entre etapas, tempo médio por etapa, perdas por motivo e ganhos por canal e atendente.
- **Contas e contatos** como cadastro próprio (ligadas por CNPJ), com receita, oportunidades e contatos; **importação de planilha CSV** com detecção de duplicados, **exportação** completa e tela de **duplicados** com fusão.
- **Campos personalizados** e **etiquetas** coloridas (filtro no funil e no público das campanhas).
- **Vários funis** (Vendas, Renovação e Pós-venda prontos): cada funil com as próprias etapas; a oportunidade pode mudar de funil.
- **Proposta em PDF** a partir dos itens (versionada, guardada como documento) com **link público de aceite** (nome, data e IP) e alerta para o vendedor.
- **App de celular** (PWA instalável): atividades do dia, minhas oportunidades, ligar e WhatsApp, concluir e criar atividade.
- **IA pronta e desligada**: provedor, chave criptografada e recursos (campos inteligentes, resumo, detectar oportunidades, agente) configuráveis em Automações e modelos → Inteligência artificial; nada é enviado a nenhum serviço enquanto estiver desligada.
- Rotina agendada `CrmRotina` (a cada 5 minutos) para lembretes, automações por tempo e campanhas.
- Testes `tests/crm011.php` e `tests/ajax011.php`; dados de demonstração em `demo/seed_011.php`.

## 0.10.0

- **Assistente do CRM** (Central de Ajuda 0.31.0 ou superior): o CRM virou um *assunto próprio* do assistente. Em todas as telas do CRM há o botão **"Dúvida sobre CRM?"**, e o chat abre fechado nesse assunto: responde só sobre o CRM (entradas, esteira, funil, leads, conversas, relatórios, alertas, configuração e fechamento) e **não sabe de chamados**, artigos gerais ou formulários; pergunta de outro assunto recebe um aviso e o caminho para o lugar certo.
- Base de conhecimento escrita a partir do manual (cerca de 80 perguntas em 13 grupos) e **consultas ao vivo, com as permissões de quem pergunta**: clientes fechados (vendas ganhas, por período) com o **ciclo financeiro de cada um** (código CF, situação e fase atual), ciclos em andamento/interrompidos/concluídos, status por código (`OP-00012`, `CF-00026`) ou por cliente, funil em aberto e previsão, oportunidades perdidas e motivos, minhas oportunidades, sem atendente, conversas sem resposta, oportunidades quentes e leads.
- Na conversa geral do Portal o CRM só responde quando a pergunta é claramente dele e nunca "rouba" pergunta de chamado.
- A instalação liga o assunto CRM no assistente (o administrador pode desligar em Central de Ajuda → Configuração → "O assistente conversa com"). Sem a Central de Ajuda nada muda.
- Teste `tests/assistente.php`.

## 0.9.0

- **Itens da proposta (SKU)** na oportunidade (tabela `glpi_plugin_crm_items`): com o plugin Catálogo de SKUs ativo o SKU é conferido (existe e está vendável), descrição e unidade vêm do catálogo, o código legado do de-para vira o SKU Oakmont e o selo de status aparece na linha; sem o catálogo o item é texto livre. Com itens, o valor da oportunidade é a soma deles.
- **Fechar a venda** é recusado se algum SKU da proposta deixou de poder vender.
- O Customer 360 copia os itens para o contrato ao criar o contrato da venda ganha e a oportunidade de renovação nasce com os itens do contrato.

## 0.8.0

- **CNPJ validado**: ao registrar ou editar uma oportunidade, o CNPJ informado precisa ter os 14 dígitos e os dígitos verificadores corretos (é gravado com máscara). Um CNPJ antigo e inválido continua aceito enquanto não for alterado.
- **Fechar a venda exige CNPJ válido** e, com o plugin Customer 360 ativo, também o **início e a duração do contrato**. Novos campos em "Dados do contrato" na oportunidade: tipo (novo, renovação, aditivo), início, duração em meses e aviso prévio em dias (colunas `contract_type`, `contract_start`, `contract_months`, `contract_notice`). O Customer 360 usa esses dados para criar o contrato já com a vigência.
- Teste `tests/fechamento.php`.

## 0.7.0

- Nova tela **Gestão de Leads** no menu CRM: leads captados em eventos (plugin Gestão de Eventos), por evento, com situação (novo, contatado, qualificado, convertido, descartado), temperatura, interesse e conversão em oportunidade (canal "Presencial / evento"). Tabela `glpi_plugin_crm_leads`; `Lead::receive()` recebe os leads sem duplicar.
- Clicar num lead abre a **gaveta lateral** com o resumo completo (contato com e-mail e WhatsApp, evento de origem, interesse, observações, se o e-mail é recorrente e a oportunidade ligada), com troca de situação, conversão e exclusão. Os cartões de totais do topo também abrem a gaveta, com a lista dos leads do grupo (todos, novos, quentes, convertidos) e botão para voltar à lista.
- Na Gestão de Eventos 1.3.0, a aba Marketing ganhou "Leads captados" e o botão **Enviar leads para o CRM**.
- Teste `tests/leads.php`.

## 0.6.1

- Nova coluna **Renegociação e ajustes** no funil (entre Negociação e Fechamento): para lá vai a oportunidade quando o Ciclo Financeiro é devolvido ao Aviso de Fechamento. O ciclo fica interrompido até ela seguir de novo para o Fechamento.

## 0.6.0

- **Venda concretizada abre o ciclo financeiro sozinha** (opção "Abrir o ciclo financeiro sozinho" em Configurações > Alertas, ligada por padrão), sem perguntar.
- **Documentos da venda vão para o ciclo:** todos os anexos da oportunidade viram Documentos do GLPI ligados ao ciclo (categoria conforme o tipo: edital, proposta, contrato, pedido de compra, ata), com evento na linha do tempo.
- Ciclo já nasce preenchido: comercial responsável, valor, cliente, nº do edital, contato, probabilidade 100%, dor/assunto, data da proposta e checklist de conformidade (comercial, técnico, aceite, contrato) conforme os documentos existentes.
- **Animação de fechamento** no CRM (confete, check e barra) e **aviso no centro da tela do Ciclo** informando que o cliente fechou e que o novo ciclo foi aberto.
- **Ficha da oportunidade:** botão "Avançar para …", seletor "Mover para…", "Marcar como ganha" e "Perdida"; o passo "Venda" da esteira também é clicável.
- **Aviso de fechamento:** mover para Fechamento pergunta "Tem certeza que pode seguir para a esteira do ciclo financeiro?" (Sim/Não), abre o ciclo e o Ciclo mostra um pop-up central com cliente, valor e data.
- **Voltar para Negociação interrompe o ciclo** (status Interrompido, fases paradas) e ele só é liberado quando a oportunidade seguir de novo para o Fechamento. Exige o plugin Ciclo 1.0.5 ou superior com o status Interrompido.
- Teste `tests/ciclo_auto.php` (precisa do plugin Ciclo no GLPI 12).

## 0.5.0

- Compatível com **GLPI 11 e 12** (antes só o 12): bases `Base` e `BaseLogged` escolhidas pela versão e webhook registrado como recurso sem sessão. Testado no GLPI 11.0.11 e no 12.0.0.
- Gerador dos dados de demonstração sem banco fixo; teste funcional (`tests/smoke.php`) e script de empacotamento.

## 0.4.0

- Dashboard com gráficos interativos, gaveta lateral e pop-up de oportunidades quentes (com radar ao fundo).
- Relatório executivo do funil e relatório da negociação em PDF; funil em CSV.
- Atas de reunião e histórico de etapas (tempo em cada fase).
- Aba de integração com o WhatsApp em linguagem simples.

## 0.3.0

- Canais de entrada, cliente privado ou público, documentos (edital obrigatório para público) e ficha da oportunidade.
- Esteira de venda até o fechamento e aviso de fechamento que oferece abrir o ciclo financeiro.

## 0.2.0

- Funil (Kanban), caixa de conversas, dashboard, configurações e alertas sonoros e pop-up.

## 0.1.0

- MVP: webhook do WhatsApp, conversas e etapas do funil.
