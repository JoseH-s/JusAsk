<?php

namespace App\Services;

use App\Models\ChaveGemini;
use App\Models\Empresa;
use App\Models\Processo;
use App\Models\ProcessoConteudo;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Orquestra o atendimento via WhatsApp:
 * 1. Extrai o numero do processo da mensagem do cliente.
 * 2. Consulta o processo no banco local ou no DataJud (API publica do CNJ).
 * 3. Guarda o contexto por contato para perguntas seguintes.
 * 4. Gera a resposta com o Gemini.
 */
class AtendimentoProcessoService
{
    private const SESSION_TTL_HOURS = 7;
    private const MAX_HISTORY_TURNS = 10;

    public function __construct(private GeminiService $gemini)
    {
    }

    public function responder(string $mensagem, ?string $tenant = null, ?string $sessionId = null): string
    {
        $numero = $this->extrairNumeroProcesso($mensagem);
        $cacheKey = $this->cacheKey($tenant, $sessionId);
        $state = $cacheKey ? Cache::get($cacheKey, []) : [];

        if ($numero === null && empty($state['contexto'])) {
            // Registra início de sessão para que o usuário possa responder apenas com o número
            if ($cacheKey) {
                Cache::put($cacheKey, ['iniciado' => true, 'history' => []], now()->addHours(self::SESSION_TTL_HOURS));
            }

            return 'Ola! Para consultar o andamento, envie o *numero do processo* '
                . '(formato CNJ, ex.: 0011632-42.2024.5.15.0033). '
                . 'Depois disso, pode perguntar sobre esse processo sem repetir o numero.';
        }

        if ($numero !== null) {
            $json = $this->consultarProcesso($numero, $tenant);

            if ($json === null) {
                return "Nao consegui localizar o processo *{$this->formatarNumeroCnj($numero)}* no momento. "
                    . 'Confira o numero e tente novamente em alguns instantes.';
            }

            // Constrói estado com o contexto formatado
            $state = [
                'numero' => $this->formatarNumeroCnj($numero),
                'contexto' => $this->formatarProcesso($json),
                'history' => [],
            ];

            // Se o usuário enviou o número do processo (sozinho ou com mensagem introdutória/resumo)
            $mensagemLimpa = trim(preg_replace('/\D+/', '', $mensagem));
            $numeroLimpo = trim(preg_replace('/\D+/', '', $numero));
            $ehMensagemDeIdentificacao = ($mensagemLimpa === $numeroLimpo)
                || (! str_contains($mensagem, '?') && mb_strlen(trim($mensagem)) <= (strlen($numero) + 40));

            if ($ehMensagemDeIdentificacao) {
                logger()->info('AtendimentoProcessoService: returning concise summary', ['numero' => $numero]);
                $resumo = $this->gerarResumo($json);
                if ($cacheKey) {
                    $state['history'] = [];
                    Cache::put($cacheKey, $state, now()->addHours(self::SESSION_TTL_HOURS));
                }
                return $resumo;
            }
        }

        $systemPrompt = $this->montarSystemPrompt($state['numero'], $state['contexto']);
        $history = $state['history'] ?? [];

        try {
            $resposta = $this->gemini->responder(
                $this->resolverChaveGemini($tenant),
                $systemPrompt,
                $mensagem,
                $history,
            );

            if ($cacheKey) {
                $history[] = ['role' => 'user', 'text' => $mensagem];
                $history[] = ['role' => 'model', 'text' => $resposta];
                $state['history'] = array_slice($history, -self::MAX_HISTORY_TURNS);

                Cache::put($cacheKey, $state, now()->addHours(self::SESSION_TTL_HOURS));
            }

            return $resposta;
        } catch (\Throwable $e) {
            logger()->error('AtendimentoProcessoService: falha ao gerar resposta', [
                'numero' => $state['numero'] ?? $numero,
                'tenant' => $tenant,
                'erro' => $e->getMessage(),
            ]);

            return 'Localizei o processo, mas tive um problema ao gerar a resposta agora. '
                . 'Tente novamente em instantes.';
        }
    }

    /**
     * Detecta número de processo no padrão CNJ dentro do texto.
     * Aceita com ou sem máscara (NNNNNNN-DD.AAAA.J.TR.OOOO ou 20 dígitos contínuos).
     */
    public function extrairNumeroProcesso(string $texto): ?string
    {
        // 1. Procura padrão CNJ completo com pontuação (NNNNNNN-DD.AAAA.J.TR.OOOO)
        if (preg_match('/\b\d{7}-?\d{2}\.?\d{4}\.?\d\.?\d{2}\.?\d{4}\b/', $texto, $matches)) {
            return preg_replace('/\D+/', '', $matches[0]);
        }

        // 2. Procura sequência contínua de 20 dígitos
        if (preg_match('/\b\d{20}\b/', $texto, $matches)) {
            return $matches[0];
        }

        // 3. Fallback: mensagem contém exatamente 20 dígitos no total
        $somenteDigitos = preg_replace('/\D+/', '', $texto);
        if (strlen($somenteDigitos) === 20) {
            return $somenteDigitos;
        }

        return null;
    }

    /**
     * Formata um número de 20 dígitos no padrão CNJ: NNNNNNN-DD.AAAA.J.TR.OOOO
     */
    public function formatarNumeroCnj(string $numero): string
    {
        $digitos = preg_replace('/\D+/', '', $numero);
        if (strlen($digitos) === 20) {
            return sprintf(
                '%s-%s.%s.%s.%s.%s',
                substr($digitos, 0, 7),
                substr($digitos, 7, 2),
                substr($digitos, 9, 4),
                substr($digitos, 13, 1),
                substr($digitos, 14, 2),
                substr($digitos, 16, 4)
            );
        }
        return $numero;
    }

    /**
     * Consulta o processo: tenta primeiro o banco de dados local do tenant e,
     * em seguida, a API pública do DataJud.
     */
    private function consultarProcesso(string $numero, ?string $tenant): ?array
    {
        $numeroLimpo = preg_replace('/\D+/', '', $numero);

        // 1. Tenta buscar no banco de dados local do tenant (se já cadastrado com snapshot)
        $doBanco = $this->consultarProcessoBanco($numero, $numeroLimpo, $tenant);
        if ($doBanco !== null) {
            return $doBanco;
        }

        // 2. Consulta a API pública do DataJud
        try {
            $doDatajud = Datajudservice::consultar($numeroLimpo);
            if ($doDatajud !== null) {
                $this->salvarSnapshotSeExistirProcesso($numero, $numeroLimpo, $tenant, $doDatajud);

                return $doDatajud;
            }
        } catch (\Throwable $e) {
            logger()->error('AtendimentoProcessoService: excecao ao consultar Datajud API', [
                'numero' => $numero,
                'tenant' => $tenant,
                'erro' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * Busca snapshot do processo no banco de dados local respeitando isolamento multi-tenant.
     */
    private function consultarProcessoBanco(string $numero, string $numeroLimpo, ?string $tenant): ?array
    {
        $empresaId = null;

        if ($tenant !== null && trim($tenant) !== '') {
            $empresaId = Empresa::where('tenant', $tenant)->value('id');
        } elseif (Empresa::count() === 1) {
            $empresaId = Empresa::value('id');
        }

        if (! $empresaId) {
            return null;
        }

        try {
            $processo = Processo::where('empresa_id', $empresaId)
                ->where(function ($q) use ($numero, $numeroLimpo) {
                    $q->where('numero', $numero)
                      ->orWhere('numero', $numeroLimpo)
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(numero, '.', ''), '-', ''), '/', ''), ' ', '') = ?", [$numeroLimpo]);
                })
                ->first();

            if ($processo) {
                $ultimo = ProcessoConteudo::where('empresa_id', $empresaId)
                    ->where('processo_id', $processo->id)
                    ->latest()
                    ->first();

                if ($ultimo && ! empty($ultimo->conteudo_json)) {
                    logger()->info('AtendimentoProcessoService: processo localizado no banco local', [
                        'processo_id' => $processo->id,
                        'empresa_id'  => $empresaId,
                    ]);

                    return $ultimo->conteudo_json;
                }
            }
        } catch (\Throwable $e) {
            logger()->warning('AtendimentoProcessoService: erro ao consultar banco local', [
                'erro' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * Se o processo já estiver cadastrado no banco local, persiste o snapshot do DataJud.
     */
    private function salvarSnapshotSeExistirProcesso(string $numero, string $numeroLimpo, ?string $tenant, array $json): void
    {
        $empresaId = null;
        if ($tenant !== null && trim($tenant) !== '') {
            $empresaId = Empresa::where('tenant', $tenant)->value('id');
        } elseif (Empresa::count() === 1) {
            $empresaId = Empresa::value('id');
        }

        if (! $empresaId) {
            return;
        }

        try {
            $processo = Processo::where('empresa_id', $empresaId)
                ->where(function ($q) use ($numero, $numeroLimpo) {
                    $q->where('numero', $numero)
                      ->orWhere('numero', $numeroLimpo)
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(numero, '.', ''), '-', ''), '/', ''), ' ', '') = ?", [$numeroLimpo]);
                })
                ->first();

            if ($processo) {
                ProcessoApiService::persistirSnapshot($processo, $json);
                logger()->info('AtendimentoProcessoService: snapshot do Datajud persistido no banco local', [
                    'processo_id' => $processo->id,
                ]);
            }
        } catch (\Throwable $e) {
            logger()->warning('AtendimentoProcessoService: falha ao persistir snapshot no banco local', [
                'erro' => $e->getMessage(),
            ]);
        }
    }

    private function formatarProcesso(array $json): string
    {
        $content = $json['content'][0] ?? [];
        $tram = $content['tramitacoes'][0] ?? [];

        $text = 'NUMERO: ' . ($content['numeroProcesso'] ?? '?') . "\n";

        if (! empty($tram['tribunal']['nome'])) {
            $sigla = ! empty($tram['tribunal']['sigla']) ? " ({$tram['tribunal']['sigla']})" : '';
            $text .= "Tribunal: {$tram['tribunal']['nome']}{$sigla}\n";
        }
        if (! empty($tram['classe'][0]['descricao'])) {
            $text .= "Classe: {$tram['classe'][0]['descricao']}\n";
        }
        if (! empty($tram['assunto'])) {
            $text .= "Assuntos:\n";
            foreach ($tram['assunto'] as $assunto) {
                $text .= '  - ' . ($assunto['descricao'] ?? '?') . "\n";
            }
        }
        if (! empty($tram['valorAcao'])) {
            $text .= 'Valor da acao: R$ ' . number_format((float) $tram['valorAcao'], 2, ',', '.') . "\n";
        }
        if (! empty($tram['dataHoraAjuizamento'])) {
            $text .= 'Ajuizamento: ' . Carbon::parse($tram['dataHoraAjuizamento'])->format('d/m/Y') . "\n";
        }
        if (! empty($tram['orgaoJulgador']['nome'])) {
            $text .= "Orgao julgador: {$tram['orgaoJulgador']['nome']}\n";
        }

        if (! empty($tram['partes'])) {
            $text .= "\nPARTES:\n";
            foreach ($tram['partes'] as $parte) {
                $polo = $parte['polo'] ?? '?';
                $nome = $parte['nome'] ?? '?';
                $tipo = $parte['tipoParte'] ?? '?';
                $text .= "  [{$polo} / {$tipo}] {$nome}\n";
            }
        }

        if (! empty($tram['movimentos'])) {
            $text .= "\nMOVIMENTOS (mais recentes primeiro):\n";
            $movimentos = array_slice($tram['movimentos'], -30);

            foreach (array_reverse($movimentos) as $movimento) {
                $data = ! empty($movimento['dataHora'])
                    ? Carbon::parse($movimento['dataHora'])->format('d/m/Y')
                    : '?';
                $descricao = $movimento['descricao'] ?? ($movimento['tipo']['nome'] ?? 'sem descricao');
                $text .= "  [{$data}] {$descricao}\n";
            }
        }

        return $text;
    }

    /**
     * Gera um resumo conciso do processo para resposta imediata quando o usuário apenas fornece o número.
     */
    private function gerarResumo(array $json): string
    {
        $content = $json['content'][0] ?? [];
        $tram = $content['tramitacoes'][0] ?? [];
        $resumo = '';

        // Número do processo
        $numProc = $content['numeroProcesso'] ?? '?';
        $resumo .= "Processo: " . $this->formatarNumeroCnj((string) $numProc) . "\n";

        // Tribunal responsável
        if (! empty($tram['tribunal']['nome'])) {
            $sigla = ! empty($tram['tribunal']['sigla']) ? " ({$tram['tribunal']['sigla']})" : '';
            $resumo .= "Tribunal: {$tram['tribunal']['nome']}{$sigla} (órgão judicial que conduz o processo)\n";
        }
        // Classe ou natureza da ação
        if (! empty($tram['classe'][0]['descricao'])) {
            $resumo .= "Classe: {$tram['classe'][0]['descricao']} (tipo de demanda)\n";
        }
        // Valor da causa, quando disponível
        if (! empty($tram['valorAcao'])) {
            $resumo .= "Valor da ação: R$ " . number_format((float) $tram['valorAcao'], 2, ',', '.') . " (valor econômico da causa)\n";
        }
        // Data de ajuizamento (início do processo)
        if (! empty($tram['dataHoraAjuizamento'])) {
            $resumo .= "Ajuizamento: " . Carbon::parse($tram['dataHoraAjuizamento'])->format('d/m/Y') . " (data de abertura do processo)\n";
        }
        // Partes envolvidas
        if (! empty($tram['partes'])) {
            $resumo .= "Partes:\n";
            foreach ($tram['partes'] as $parte) {
                $polo = $parte['polo'] ?? '?';
                $nome = $parte['nome'] ?? '?';
                $resumo .= "  - {$polo}: {$nome}\n";
            }
        }
        // Último movimento (evento mais recente)
        if (! empty($tram['movimentos'])) {
            $movimentos = $tram['movimentos'];
            $ultimo = end($movimentos);
            $data = ! empty($ultimo['dataHora']) ? Carbon::parse($ultimo['dataHora'])->format('d/m/Y') : '?';
            $descricao = $ultimo['descricao'] ?? ($ultimo['tipo']['nome'] ?? 'sem descricao');
            $resumo .= "Último movimento ({$data}): {$descricao} (evento mais recente registrado)\n";
        }

        $resumo .= "\nVocê pode fazer perguntas sobre esse processo ou solicitar mais detalhes.";

        return $resumo;
    }

    // Mantém o método original de montar o prompt para interações posteriores
    private function montarSystemPrompt(string $numero, string $contexto): string
    {
        return <<<PROMPT
Voce e um assistente juridico virtual que atende clientes pelo WhatsApp.
Voce tem acesso exclusivamente as informacoes do processo abaixo.

DADOS DO PROCESSO {$numero}:
{$contexto}

REGRAS:
1. Responda apenas com base nos dados do processo acima. Nunca invente informacoes.
2. Se a informacao pedida nao estiver nos dados, diga claramente que nao consta.
3. Seja conciso e use linguagem simples; o cliente e leigo.
4. Ao citar termos juridicos como liminar, tutela, transito em julgado ou agravo, explique em poucas palavras.
5. Formate para WhatsApp: textos curtos, use *negrito* com asteriscos quando ajudar.
6. Nao responda perguntas fora do tema deste processo.
7. Nao afirme que o processo esta "em andamento" ou "encerrado". Descreva a situacao apenas pelo ultimo movimento registrado e diga que o escritorio pode confirmar o estado atual.
8. Para o nome de um movimento curto ou tecnico (por exemplo, "Definitivo"), informe o nome e a data sem inventar o significado e oriente o cliente a falar com o escritorio.
9. Informe apenas a data dos movimentos, sem o horario.
10. Voce nao tem acesso a CPF, RG, endereco, telefone ou outros documentos pessoais. Se o cliente perguntar por esses dados, diga que nao constam no sistema.
PROMPT;
    }

    private function resolverChaveGemini(?string $tenant): string
    {
        $chave = null;

        if ($tenant !== null && trim($tenant) !== '') {
            $empresaId = Empresa::where('tenant', $tenant)->value('id');

            if ($empresaId !== null) {
                // Fetch the Gemini key for the specific tenant using the default tenant scope.
                $chave = ChaveGemini::where('empresa_id', $empresaId)
                    ->value('chave');
            }
        }

        // Fallback: se não veio tenant, mas existe apenas uma empresa cadastrada com chave
        if (! $chave && Empresa::count() === 1) {
            $empresaId = Empresa::value('id');
            $chave = ChaveGemini::where('empresa_id', $empresaId)->value('chave');
        }

        $chave = $chave ?: env('GEMINI_API_KEY');

        if (! $chave) {
            throw new \RuntimeException('Nenhuma chave Gemini configurada.');
        }

        return $chave;
    }

    private function cacheKey(?string $tenant, ?string $sessionId): ?string
    {
        if ($sessionId === null || trim($sessionId) === '') {
            return null;
        }

        return 'whatsapp_atendimento:' . sha1(($tenant ?? 'global') . '|' . $sessionId);
    }
}
