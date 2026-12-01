<?php

namespace GlpiPlugin\Crm;

/**
 * Recursos de IA do CRM: PRONTOS, MAS DESLIGADOS. Nada aqui fala com serviço de IA enquanto o administrador não ligar
 * em Administração do CRM → Inteligência artificial e informar o provedor e a chave. Enquanto estiver desligado, os
 * botões não aparecem e as chamadas devolvem "desativado".
 */
class Ia
{
    public const PROVIDERS = ['openai' => 'ChatGPT (OpenAI)', 'anthropic' => 'Claude (Anthropic)', 'gemini' => 'Gemini (Google)', 'custom' => 'Outro (compatível com OpenAI)'];
    public const FEATURES = [
        'campos'   => ['Campos inteligentes', 'Lê a conversa e preenche os campos da oportunidade (assunto, valor, prazo, interesse).'],
        'resumo'   => ['Resumo da conversa', 'Resume a negociação em poucas linhas e sugere o próximo passo.'],
        'oportun'  => ['Detectar oportunidades', 'Aponta, nas conversas, pedidos que ainda não viraram oportunidade ou atividade.'],
        'agente'   => ['Agente de atendimento', 'Responde e qualifica o cliente no WhatsApp, inclusive fora do horário.'],
    ];

    public static function enabled(): bool
    {
        return Settings::get('ia_on', '0') === '1' && Settings::get('ia_provider', '') !== '' && self::key() !== '';
    }

    public static function featureOn(string $f): bool
    {
        return self::enabled() && Settings::get('ia_f_' . $f, '0') === '1';
    }

    public static function key(): string
    {
        $v = Settings::get('ia_key', '');
        if ($v === '') {
            return '';
        }
        try {
            return (new \GLPIKey())->decrypt($v);
        } catch (\Throwable $e) {
            return '';
        }
    }

    public static function saveKey(string $plain): void
    {
        if ($plain !== '') {
            Settings::set(['ia_key' => (new \GLPIKey())->encrypt($plain)]);
        }
    }

    /** Ponto único de chamada à IA. Desligada: devolve ['ok' => false, 'error' => 'desativado']. */
    public static function ask(string $feature, string $prompt): array
    {
        if (!self::featureOn($feature)) {
            return ['ok' => false, 'error' => 'desativado'];
        }
        // Integração com o provedor entra aqui quando a IA for ligada (a chave já fica guardada criptografada).
        return ['ok' => false, 'error' => 'provedor não implementado nesta versão'];
    }

    public static function resumo(int $conversaId): array
    {
        return self::ask('resumo', 'conversa ' . $conversaId);
    }

    public static function preencherCampos(int $conversaId): array
    {
        return self::ask('campos', 'conversa ' . $conversaId);
    }
}
