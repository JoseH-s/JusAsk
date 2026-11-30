<?php

namespace App\Console\Commands;

use App\Services\DatajudService;
use App\Services\ProcessoApiService;
use Illuminate\Console\Command;

class DatajudTestar extends Command
{
    protected $signature = 'datajud:testar {numero : Número do processo, com ou sem pontuação}';

    protected $description = 'Testa a consulta ao DataJud (API pública do CNJ) para um número de processo';

    public function handle(): int
    {
        $limpo = ProcessoApiService::limparNumero($this->argument('numero'));
        $alias = DatajudService::aliasTribunal($limpo);

        $this->line("Número (só dígitos): {$limpo}");
        $this->line('Tribunal (alias):    ' . ($alias ?? 'NÃO SUPORTADO'));

        if ($alias === null) {
            $this->error('Número inválido ou tribunal ainda não mapeado (suportados: estadual, trabalho, federal e STJ).');

            return self::FAILURE;
        }

        if (trim((string) env('DATAJUD_API_KEY', '')) === '') {
            $this->error('DATAJUD_API_KEY está vazia no .env (rode php artisan config:clear depois de preencher).');

            return self::FAILURE;
        }

        try {
            $resultado = DatajudService::consultar($limpo);
        } catch (\Throwable $e) {
            $this->error('Erro: ' . $e->getMessage());

            return self::FAILURE;
        }

        if ($resultado === null) {
            $this->error('Sem retorno do DataJud. Veja o motivo (status HTTP, não encontrado, sigilo) em storage/logs/laravel.log.');

            return self::FAILURE;
        }

        $tram = $resultado['content'][0]['tramitacoes'][0];

        $this->info('OK, o DataJud respondeu.');
        $this->line('Tribunal:       ' . ($tram['tribunal']['nome'] ?? '-'));
        $this->line('Classe:         ' . ($tram['classe'][0]['descricao'] ?? '-'));
        $this->line('Assuntos:       ' . (implode('; ', array_column($tram['assunto'], 'descricao')) ?: '-'));
        $this->line('Órgão julgador: ' . ($tram['orgaoJulgador']['nome'] ?? '-'));
        $this->line('Ajuizamento:    ' . ($tram['dataHoraAjuizamento'] ?? '-'));
        $this->line('Movimentos:     ' . count($tram['movimentos']));

        if (! empty($tram['ultimoMovimento'])) {
            $this->line("Último:         [{$tram['ultimoMovimento']['dataHora']}] {$tram['ultimoMovimento']['descricao']}");
        }

        return self::SUCCESS;
    }
}