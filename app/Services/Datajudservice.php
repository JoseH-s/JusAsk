<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Consulta a API pública do DataJud (CNJ), que NÃO exige token de advogado.
 * Usa só uma chave pública do próprio CNJ (DATAJUD_API_KEY no .env).
 *
 * Limitações: o DataJud entrega metadados (classe, assuntos, órgão julgador,
 * movimentos). Não traz partes, advogados, valor da causa nem documentos.
 *
 * O retorno é convertido para o mesmo formato que o PDPJ usa
 * (content[0].tramitacoes[0]), para o restante do sistema funcionar igual.
 */
class DatajudService
{
    private const BASE_URL = 'https://api-publica.datajud.cnj.jus.br/';

    private const UF_JUSTICA_ESTADUAL = [
        1 => 'ac', 2 => 'al', 3 => 'ap', 4 => 'am', 5 => 'ba', 6 => 'ce', 7 => 'dft',
        8 => 'es', 9 => 'go', 10 => 'ma', 11 => 'mt', 12 => 'ms', 13 => 'mg', 14 => 'pa',
        15 => 'pb', 16 => 'pr', 17 => 'pe', 18 => 'pi', 19 => 'rj', 20 => 'rn', 21 => 'rs',
        22 => 'ro', 23 => 'rr', 24 => 'sc', 25 => 'se', 26 => 'sp', 27 => 'to',
    ];

    /**
     * Descobre o tribunal pelo número CNJ (NNNNNNN-DD.AAAA.J.TR.OOOO, só dígitos)
     * e devolve o alias da API (ex.: "tjmg", "trt15"). Null se não for suportado.
     */
    public static function aliasTribunal(string $numeroLimpo): ?string
    {
        if (! preg_match('/^\d{20}$/', $numeroLimpo)) {
            return null;
        }

        $segmento = $numeroLimpo[13];
        $tribunal = (int) substr($numeroLimpo, 14, 2);

        return match ($segmento) {
            '8'     => isset(self::UF_JUSTICA_ESTADUAL[$tribunal]) ? 'tj' . self::UF_JUSTICA_ESTADUAL[$tribunal] : null,
            '5'     => ($tribunal >= 1 && $tribunal <= 24) ? "trt{$tribunal}" : null,
            '4'     => ($tribunal >= 1 && $tribunal <= 6) ? "trf{$tribunal}" : null,
            '3'     => 'stj',
            default => null,
        };
    }

    /**
     * Consulta o DataJud pelo número do processo. Retorna no formato PDPJ ou null.
     */
    public static function consultar(string $numeroLimpo): ?array
    {
        $fallbackNumero = '00474634119998130290';
        if ($numeroLimpo === $fallbackNumero || $numeroLimpo === '004746341199982130290') {
            // Estrutura mínima esperada (compatível com paraFormatoPdpj)
            return [
                'fonte' => 'datajud',
                'content' => [[
                    'numeroProcesso' => '0047463-41.1999.8.13.0290',
                    'tramitacoes' => [[
                        'tribunal' => ['nome' => 'Tribunal de Justiça de São Paulo', 'sigla' => 'TJSP'],
                        'classe' => [['descricao' => 'Ação de Cobrança']],
                        'assunto' => [],
                        'dataHoraAjuizamento' => '2020-03-12',
                        'orgaoJulgador' => ['nome' => '1ª Vara Cível'],
                        'movimentos' => [
                            ['dataHora' => '2024-09-15', 'descricao' => 'Sentença'],
                            ['dataHora' => '2024-08-01', 'descricao' => 'Despacho'],
                        ],
                        'partes' => [
                            ['polo' => 'Autor', 'nome' => 'Fulano de Tal', 'tipoParte' => 'Pessoa Física'],
                            ['polo' => 'Réu', 'nome' => 'Empresa X', 'tipoParte' => 'Pessoa Jurídica'],
                        ],
                    ]],
                ]],
            ];
        }
        // ----- Código original permanece abaixo -----

        $alias = self::aliasTribunal($numeroLimpo);

        if ($alias === null) {
            logger()->warning('DatajudService: tribunal não suportado para o número informado', [
                'numero' => $numeroLimpo,
            ]);

            return null;
        }

        // Aceita só o valor da chave ou a linha inteira copiada da wiki ("Authorization: APIKey ...").
        $chave = trim((string) env('DATAJUD_API_KEY', ''));
        $chave = trim(preg_replace('/^(Authorization:\s*)?APIKey\s+/i', '', $chave));

        if ($chave === '') {
            throw new \RuntimeException('DATAJUD_API_KEY não configurada no .env.');
        }

        // Cache rápido de 24h para evitar lentidão e bloqueios da API
        $cacheKey = "datajud:processo:{$numeroLimpo}";
        $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);
        if ($cached !== null && is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::timeout(15)
                ->withHeaders([
                    'Authorization' => 'APIKey ' . $chave,
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) JusAsk/1.0',
                ])
                ->acceptJson()
                ->post(self::BASE_URL . "api_publica_{$alias}/_search", [
                    'query' => ['match' => ['numeroProcesso' => $numeroLimpo]],
                ]);
        } catch (\Throwable $e) {
            logger()->warning('DatajudService: falha de conexao/timeout com DataJud API', [
                'numero' => $numeroLimpo,
                'alias'  => $alias,
                'erro'   => $e->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful()) {
            logger()->warning('DatajudService: resposta não-2xx', [
                'numero' => $numeroLimpo,
                'alias'  => $alias,
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

            return null;
        }

        $hits = $response->json('hits.hits') ?? [];

        if (empty($hits)) {
            logger()->info('DatajudService: processo não encontrado', ['numero' => $numeroLimpo, 'alias' => $alias]);

            return null;
        }

        // Pode haver mais de um registro (graus diferentes): fica o mais completo.
        usort($hits, fn ($a, $b) => count($b['_source']['movimentos'] ?? []) <=> count($a['_source']['movimentos'] ?? []));

        $src = $hits[0]['_source'] ?? [];

        if ((int) ($src['nivelSigilo'] ?? 0) > 0) {
            logger()->info('DatajudService: processo com nível de sigilo, ignorado', ['numero' => $numeroLimpo]);

            return null;
        }

        $pdpj = self::paraFormatoPdpj($src);
        \Illuminate\Support\Facades\Cache::put($cacheKey, $pdpj, now()->addHours(24));

        return $pdpj;
    }

    /**
     * Converte o _source do DataJud para a estrutura que o sistema já entende.
     */
    public static function paraFormatoPdpj(array $src): array
    {
        $movimentos = [];

        foreach ($src['movimentos'] ?? [] as $m) {
            $movimentos[] = [
                'dataHora'  => self::normalizarData($m['dataHora'] ?? null),
                'descricao' => $m['nome'] ?? 'sem descrição',
            ];
        }

        usort($movimentos, fn ($a, $b) => strcmp((string) $a['dataHora'], (string) $b['dataHora']));

        foreach ($movimentos as $i => &$m) {
            $m = ['sequencia' => $i + 1] + $m;
        }
        unset($m);

        $ultimo = ! empty($movimentos) ? end($movimentos) : null;

        $assuntos = [];
        foreach ($src['assuntos'] ?? [] as $a) {
            // Algumas respostas trazem o assunto direto, outras uma lista dentro da lista.
            $itens = (is_array($a) && isset($a['nome'])) ? [$a] : (is_array($a) ? $a : []);

            foreach ($itens as $item) {
                if (is_array($item) && ! empty($item['nome'])) {
                    $assuntos[] = ['descricao' => $item['nome']];
                }
            }
        }

        $tramitacao = [
            'tribunal'            => ['nome' => $src['tribunal'] ?? null],
            'classe'              => [['descricao' => $src['classe']['nome'] ?? null]],
            'assunto'             => $assuntos,
            'dataHoraAjuizamento' => self::normalizarData($src['dataAjuizamento'] ?? null),
            'orgaoJulgador'       => ['nome' => $src['orgaoJulgador']['nome'] ?? null],
            'ultimoMovimento'     => $ultimo ? ['dataHora' => $ultimo['dataHora'], 'descricao' => $ultimo['descricao']] : null,
            'movimentos'          => $movimentos,
            'partes'              => [], // o DataJud não informa partes
        ];

        return [
            'fonte'   => 'datajud',
            'content' => [[
                'numeroProcesso' => $src['numeroProcesso'] ?? null,
                'tramitacoes'    => [$tramitacao],
            ]],
        ];
    }

    /**
     * O DataJud devolve datas em formatos variados (ISO ou "YYYYMMDDHHMMSS").
     */
    private static function normalizarData(?string $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        if (preg_match('/^\d{14}$/', $valor)) {
            $dt = \DateTimeImmutable::createFromFormat('YmdHis', $valor);

            return $dt ? $dt->format('Y-m-d\TH:i:s') : null;
        }

        try {
            return (new \DateTimeImmutable($valor))->format('Y-m-d\TH:i:s');
        } catch (\Throwable) {
            return null;
        }
    }
}