<?php

namespace GlpiPlugin\Crm;

/** Modelos de mensagem (WhatsApp) e de e-mail, com variáveis como {nome} e {empresa}. */
class Modelo
{
    public const CHANNELS = ['whatsapp' => 'WhatsApp', 'email' => 'E-mail'];
    public const VARS = [
        '{nome}' => 'Nome do contato', '{primeiro_nome}' => 'Primeiro nome', '{empresa}' => 'Empresa ou órgão', '{codigo}' => 'Código da oportunidade (OP-00000)',
        '{valor}' => 'Valor da oportunidade', '{assunto}' => 'Assunto', '{atendente}' => 'Nome do atendente', '{etapa}' => 'Etapa atual', '{proposta_link}' => 'Link para aceitar a proposta',
    ];

    public static function table(): string
    {
        return Schema::T['modelos'];
    }

    public static function all(?string $channel = null, bool $onlyActive = true): array
    {
        global $DB;
        $where = [];
        if ($channel) {
            $where['channel'] = $channel;
        }
        if ($onlyActive) {
            $where['is_active'] = 1;
        }
        return iterator_to_array($DB->request(['FROM' => self::table(), 'WHERE' => $where, 'ORDER' => ['channel', 'name']]), false);
    }

    public static function find(int $id): ?array
    {
        global $DB;
        return $DB->request(['FROM' => self::table(), 'WHERE' => ['id' => $id]])->current() ?: null;
    }

    public static function vars(array $conv): array
    {
        $name = Conversa::displayName($conv);
        $etapa = Etapa::all()[(int) ($conv['plugin_crm_etapas_id'] ?? 0)]['name'] ?? '';
        $link = '';
        if (!empty($conv['id'])) {
            $p = Proposta::latest((int) $conv['id']);
            $link = $p ? Proposta::publicUrl($p) : '';
        }
        return [
            '{nome}' => $name, '{primeiro_nome}' => explode(' ', trim($name))[0] ?? '', '{empresa}' => (string) ($conv['company'] ?: $name), '{codigo}' => !empty($conv['id']) ? Conversa::code((int) $conv['id']) : '',
            '{valor}' => Conversa::money((float) ($conv['value'] ?? 0)), '{assunto}' => (string) ($conv['subject'] ?? ''), '{atendente}' => Conversa::attendantName((int) ($conv['users_id_attendant'] ?? 0)),
            '{etapa}' => $etapa, '{proposta_link}' => $link,
        ];
    }

    public static function render(string $text, array $conv): string
    {
        return strtr($text, self::vars($conv));
    }

    public static function save(array $in): int
    {
        global $DB;
        $data = ['name' => mb_substr(trim((string) $in['name']), 0, 255), 'channel' => isset(self::CHANNELS[$in['channel'] ?? '']) ? $in['channel'] : 'whatsapp',
            'subject' => mb_substr((string) ($in['subject'] ?? ''), 0, 255), 'body' => (string) ($in['body'] ?? ''), 'is_active' => empty($in['is_active']) ? 0 : 1, 'date_mod' => date('Y-m-d H:i:s')];
        if ($data['name'] === '') {
            throw new \RuntimeException('Informe o nome do modelo.', 422);
        }
        if (!empty($in['id'])) {
            $DB->update(self::table(), $data, ['id' => (int) $in['id']]);
            return (int) $in['id'];
        }
        $DB->insert(self::table(), $data + ['date_creation' => date('Y-m-d H:i:s')]);
        return (int) $DB->insertId();
    }

    public static function seed(): void
    {
        $items = [
            ['Primeiro contato', 'whatsapp', '', "Olá, {primeiro_nome}! Aqui é {atendente}, da Oakmont. Recebi seu pedido sobre {assunto}. Posso te ligar hoje para entender melhor?"],
            ['Follow-up: sem resposta', 'whatsapp', '', "Oi, {primeiro_nome}, tudo bem? Passando para saber se você conseguiu ver nossa conversa sobre {assunto}. Posso ajudar em algo?"],
            ['Envio de proposta', 'whatsapp', '', "{primeiro_nome}, segue a proposta {codigo} ({valor}) para {empresa}. Você pode revisar e aceitar por aqui: {proposta_link}"],
            ['Reativação de oportunidade', 'whatsapp', '', "Olá, {primeiro_nome}! Faz um tempo que conversamos sobre {assunto}. Mudou algo por aí? Temos novidades e posso refazer a proposta."],
            ['Agradecimento pela compra', 'whatsapp', '', "{primeiro_nome}, obrigado por fechar com a Oakmont! Em breve nossa equipe entra em contato para os próximos passos."],
            ['Envio de proposta (e-mail)', 'email', 'Proposta {codigo} · {empresa}', "Olá, {primeiro_nome}!\n\nConforme conversamos, segue a proposta {codigo} no valor de {valor}.\nVocê pode revisar e aceitar online: {proposta_link}\n\nFico à disposição.\n{atendente}"],
            ['Agradecimento pela compra (e-mail)', 'email', 'Bem-vindo, {empresa}!', "Olá, {primeiro_nome}!\n\nObrigado pela confiança. Nossa equipe vai entrar em contato para iniciar o projeto.\n\n{atendente}"],
        ];
        foreach ($items as [$name, $ch, $subj, $body]) {
            self::save(['name' => $name, 'channel' => $ch, 'subject' => $subj, 'body' => $body, 'is_active' => 1]);
        }
    }
}
