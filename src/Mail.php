<?php

namespace GlpiPlugin\Crm;

/** Envio de e-mail pelo GLPI (mesma configuração de e-mail das notificações). */
class Mail
{
    /** @return array{0: bool, 1: string} [enviado?, erro] */
    public static function send(string $to, string $subject, string $body, string $replyTo = ''): array
    {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return [false, 'E-mail de destino inválido.'];
        }
        try {
            $m = new \GLPIMailer();
            $m->AddAddress($to);
            if ($replyTo === '') {
                $replyTo = (string) \UserEmail::getDefaultForUser((int) \Session::getLoginUserID());
            }
            if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                $m->addReplyTo($replyTo);
            }
            $m->Subject = $subject;
            $m->isHTML(true);
            $m->Body = nl2br(htmlspecialchars($body, ENT_QUOTES), false);
            $m->AltBody = $body;
            $ok = (bool) $m->send();
            return [$ok, $ok ? '' : (string) ($m->ErrorInfo ?: 'O GLPI não conseguiu enviar (confira Configurar → Notificações → Notificações por e-mail).')];
        } catch (\Throwable $e) {
            return [false, $e->getMessage()];
        }
    }
}
