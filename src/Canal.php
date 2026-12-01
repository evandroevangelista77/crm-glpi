<?php

namespace GlpiPlugin\Crm;

use RuntimeException;
use Session;

/** Envio por canal dentro da oportunidade: WhatsApp (gateway), e-mail (GLPI) e nota interna (não sai da empresa). */
class Canal
{
    public const CHANNELS = ['whatsapp' => ['WhatsApp', 'ti-brand-whatsapp'], 'email' => ['E-mail', 'ti-mail'], 'nota' => ['Nota interna', 'ti-lock']];

    private static function store(int $id, string $channel, string $dir, string $body, string $delivery, ?string $subject = null): int
    {
        $now = date('Y-m-d H:i:s');
        return (int) (new Mensagem())->add(['plugin_crm_conversas_id' => $id, 'direction' => $dir, 'users_id' => (int) Session::getLoginUserID(), 'body' => $body,
            'delivery' => $delivery, 'date' => $now, 'channel' => $channel, 'subject' => $subject]);
    }

    /** E-mail para o contato da oportunidade; registra na conversa. */
    public static function sendEmail(Conversa $c, string $subject, string $body): array
    {
        $to = (string) ($c->fields['email'] ?? '');
        if ($to === '') {
            throw new RuntimeException('Esta oportunidade não tem e-mail do contato.', 422);
        }
        if ((int) ($c->fields['optout'] ?? 0)) {
            throw new RuntimeException('O contato pediu para não receber mensagens.', 422);
        }
        $subject = Modelo::render(trim($subject), $c->fields);
        $body = Modelo::render(trim($body), $c->fields);
        if ($subject === '' || $body === '') {
            throw new RuntimeException('Informe o assunto e o texto do e-mail.', 422);
        }
        [$ok, $err] = Mail::send($to, $subject, $body);
        $id = self::store($c->getID(), 'email', 'out', $body, $ok ? 'enviado' : 'falhou', $subject);
        $c->update(['id' => $c->getID(), 'last_message_at' => date('Y-m-d H:i:s')]);
        return ['id' => $id, 'delivery' => $ok ? 'enviado' : 'falhou', 'error' => $err];
    }

    public static function note(Conversa $c, string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            throw new RuntimeException('Escreva a nota.', 422);
        }
        return ['id' => self::store($c->getID(), 'nota', 'out', $text, 'ok'), 'delivery' => 'ok'];
    }

    /** E-mail recebido (pelo webhook ou registrado à mão): entra como mensagem do cliente. */
    public static function receiveEmail(Conversa $c, string $subject, string $body): int
    {
        $id = self::store($c->getID(), 'email', 'in', $body, 'ok', $subject);
        $c->update(['id' => $c->getID(), 'last_message_at' => date('Y-m-d H:i:s')]);
        Alerta::record('mensagem', $c->getID(), Conversa::title($c->fields), 'E-mail: ' . mb_strimwidth($subject, 0, 100, '…'), (int) $c->fields['plugin_crm_etapas_id']);
        return $id;
    }

    /** Envia um modelo (WhatsApp ou e-mail) a uma oportunidade. Devolve um texto de resultado. */
    public static function sendModel(Conversa $c, array $modelo): string
    {
        if ($modelo['channel'] === 'email') {
            $r = self::sendEmail($c, (string) $modelo['subject'], (string) $modelo['body']);
            return $r['delivery'] === 'enviado' ? 'e-mail enviado' : 'e-mail registrado (' . $r['error'] . ')';
        }
        $r = $c->send(Modelo::render((string) $modelo['body'], $c->fields));
        return 'WhatsApp ' . $r['delivery'];
    }
}
