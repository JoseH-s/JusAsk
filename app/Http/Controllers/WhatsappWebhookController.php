<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Services\AtendimentoProcessoService;
use App\Services\EvolutionWhatsappService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Recebe os webhooks da Evolution API (eventos do WhatsApp).
 *
 * Configure na Evolution para enviar o evento MESSAGES_UPSERT para:
 *   POST /{tenant}/webhooks/whatsapp
 *
 * Segurança simples por token na query string (?token=...), comparado
 * com EVOLUTION_WEBHOOK_TOKEN do .env. Sem token configurado, o webhook recusa tudo.
 */
class WhatsappWebhookController extends Controller
{
    public function handle(
        Request $request,
        AtendimentoProcessoService $atendimento,
        EvolutionWhatsappService $whatsapp,
    ): JsonResponse {
        @set_time_limit(120);

        // Autenticação do webhook: token obrigatório e comparado em tempo constante.
        $tokenEsperado = (string) env('EVOLUTION_WEBHOOK_TOKEN', '');
        if ($tokenEsperado === '' || ! hash_equals($tokenEsperado, (string) $request->query('token'))) {
            return response()->json(['message' => 'unauthorized'], 401);
        }

        $evento = strtolower(str_replace(['_', ' '], '.', (string) $request->input('event')));

        // Só nos interessam mensagens recebidas
        if (! in_array($evento, ['messages.upsert', 'message.upsert'], true)) {
            return response()->json(['status' => 'ignored', 'event' => $request->input('event')]);
        }

        $tenant = $request->route('tenant') ?: $request->query('tenant');
        if (! $tenant && Empresa::count() === 1) {
            $tenant = Empresa::value('tenant');
        }

        $data = $request->input('data', []);

        // Ignora mensagens enviadas por nós mesmos
        if (($data['key']['fromMe'] ?? false) === true) {
            return response()->json(['status' => 'ignored', 'reason' => 'fromMe']);
        }

        $remoteJid = $data['key']['remoteJid'] ?? null;

        // Se remoteJid for @lid, prefere o JID de número real se disponível no payload
        if ($remoteJid && str_ends_with($remoteJid, '@lid')) {
            if (! empty($data['key']['remoteJidAlt']) && str_contains($data['key']['remoteJidAlt'], '@s.whatsapp.net')) {
                $remoteJid = $data['key']['remoteJidAlt'];
            } elseif (! empty($data['key']['participantAlt']) && str_contains($data['key']['participantAlt'], '@s.whatsapp.net')) {
                $remoteJid = $data['key']['participantAlt'];
            }
        }

        $texto     = $this->extrairTexto($data);

        // Ignora grupos e mensagens sem texto (áudio, imagem, etc.)
        if (! $remoteJid || str_contains($remoteJid, '@g.us') || $texto === null || trim($texto) === '') {
            return response()->json(['status' => 'ignored', 'reason' => 'sem texto utilizável']);
        }

        logger()->info('WhatsappWebhook: mensagem privada recebida', [
            'remoteJid' => substr($remoteJid, 0, 6) . '****',
            'texto' => $texto,
        ]);

        $temGatilho = (bool) preg_match('/#\s*jus\b/i', $texto);
        $textoLimpo = trim(preg_replace('/#\s*jus\b/i', '', $texto));
        $enviouApenasGatilho = false;
        if ($textoLimpo === '') {
            $textoLimpo = 'Olá';
            $enviouApenasGatilho = true;
        }

        // Chave de sessão para verificar se o contato já está em atendimento
        $cacheKey = 'whatsapp_atendimento:' . sha1(($tenant ?? 'global') . '|' . $remoteJid);
        $sessaoAtiva = Cache::has($cacheKey);

        // Se enviou o comando #jus sozinho, reinicia a sessão para permitir consultar outro processo
        if ($temGatilho && $enviouApenasGatilho) {
            Cache::forget($cacheKey);
            $sessaoAtiva = false;
        }

        // Trava de segurança #jus:
        // O contato digita #jus uma única vez para iniciar o atendimento.
        // Uma vez aberta a sessão, pode enviar o número do processo e fazer perguntas sem repetir o #jus.
        // Mensagens de contatos sem sessão ativa e sem o gatilho #jus são 100% ignoradas.
        if (env('WHATSAPP_DISABLE_GUARD') !== true && ! $temGatilho && ! $sessaoAtiva) {
            return response()->json(['status' => 'ignored', 'reason' => 'sem gatilho #jus']);
        }

        try {
            $whatsapp->enviarPresenca($remoteJid, 'composing');

            $resposta = $atendimento->responder(
                mensagem: $textoLimpo,
                tenant: is_string($tenant) ? $tenant : null,
                sessionId: $remoteJid,
            );

            $whatsapp->enviarTexto($remoteJid, $resposta);
        } catch (\Throwable $e) {
            report($e);

            try {
                if ($remoteJid) {
                    $whatsapp->enviarTexto(
                        $remoteJid,
                        'Tive uma instabilidade ou o tribunal demorou a responder para este processo no momento. Por favor, tente novamente em instantes.'
                    );
                }
            } catch (\Throwable) {
                // best effort
            }

            return response()->json(['status' => 'error'], 200); // 200 evita reentrega em loop
        }

        return response()->json(['status' => 'ok']);
    }

    /**
     * Extrai o texto da mensagem nos formatos comuns da Evolution/WhatsApp.
     */
    private function extrairTexto(array $data): ?string
    {
        $message = $data['message'] ?? [];

        // Desembrulha mensagens efêmeras / viewOnce / wrappers comuns do WhatsApp
        while (
            isset($message['ephemeralMessage']['message']) ||
            isset($message['viewOnceMessage']['message']) ||
            isset($message['viewOnceMessageV2']['message']) ||
            isset($message['documentWithCaptionMessage']['message'])
        ) {
            $message = $message['ephemeralMessage']['message']
                ?? $message['viewOnceMessage']['message']
                ?? $message['viewOnceMessageV2']['message']
                ?? $message['documentWithCaptionMessage']['message']
                ?? [];
        }

        return $message['conversation']
            ?? $message['extendedTextMessage']['text']
            ?? $message['imageMessage']['caption']
            ?? $message['videoMessage']['caption']
            ?? $message['documentMessage']['caption']
            ?? null;
    }
}