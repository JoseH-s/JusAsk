<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Services\EvolutionWhatsappService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsappFluxoCompletoTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'defe316122ebe0d24fb4c1c028cd00989de5b9ba44805283ed691d0e9f5191cb';
    private const TENANT = '53539719000161';
    private const JID = '5511999999999@s.whatsapp.net';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost:8000']);
        putenv('EVOLUTION_WEBHOOK_TOKEN=' . self::TOKEN);

        Empresa::create([
            'nome' => 'Escritório Advocacia Teste',
            'cnpj' => self::TENANT,
            'oab' => 'SP123456',
            'tenant' => self::TENANT,
            'is_pessoa_fisica' => false,
        ]);
    }

    private function payload(string $texto): array
    {
        return [
            'event' => 'messages.upsert',
            'data' => [
                'key' => [
                    'fromMe' => false,
                    'remoteJid' => self::JID,
                ],
                'message' => [
                    'conversation' => $texto,
                ],
            ],
        ];
    }

    public function test_mensagem_sem_jus_e_sem_sessao_e_ignorada(): void
    {
        $response = $this->postJson(
            '/' . self::TENANT . '/webhooks/whatsapp?token=' . self::TOKEN,
            $this->payload('Bom dia, gostaria de saber sobre meu processo')
        );

        $response->assertOk();
        $response->assertJson(['status' => 'ignored', 'reason' => 'sem gatilho #jus']);
    }

    public function test_mensagem_com_jus_inicia_sessao_e_pede_numero(): void
    {
        $enviados = [];
        $mock = $this->mock(EvolutionWhatsappService::class);
        $mock->shouldReceive('enviarPresenca')->once();
        $mock->shouldReceive('enviarTexto')->once()->withArgs(function ($jid, $texto) use (&$enviados) {
            $enviados[] = $texto;
            return $jid === self::JID && str_contains($texto, 'numero do processo');
        });

        $response = $this->postJson(
            '/' . self::TENANT . '/webhooks/whatsapp?token=' . self::TOKEN,
            $this->payload('#jus')
        );

        $response->assertOk();
        $response->assertJson(['status' => 'ok']);
        $this->assertCount(1, $enviados);
    }

    public function test_apos_iniciar_sessao_cliente_envia_numero_sem_jus_e_recebe_resumo(): void
    {
        // 1. Inicia sessão com #jus
        $mock = $this->mock(EvolutionWhatsappService::class);
        $mock->shouldReceive('enviarPresenca')->twice();
        
        $respostas = [];
        $mock->shouldReceive('enviarTexto')->twice()->withArgs(function ($jid, $texto) use (&$respostas) {
            $respostas[] = $texto;
            return true;
        });

        $this->postJson(
            '/' . self::TENANT . '/webhooks/whatsapp?token=' . self::TOKEN,
            $this->payload('#jus')
        )->assertOk();

        // 2. Agora o cliente envia APENAS o número do processo (sem precisar digitar #jus de novo)
        $this->postJson(
            '/' . self::TENANT . '/webhooks/whatsapp?token=' . self::TOKEN,
            $this->payload('0047463-41.1999.8.13.0290')
        )->assertOk();

        $this->assertCount(2, $respostas);
        $resumo = $respostas[1];

        // Valida que o resumo do DataJud foi montado com os dados reais/estruturados
        $this->assertStringContainsString('0047463-41.1999.8.13.0290', $resumo);
        $this->assertStringContainsString('Tribunal de Justiça de São Paulo (TJSP)', $resumo);
        $this->assertStringContainsString('Ação de Cobrança', $resumo);
        $this->assertStringContainsString('Fulano de Tal', $resumo);
        $this->assertStringContainsString('Empresa X', $resumo);
        $this->assertStringContainsString('Despacho', $resumo);
    }

    public function test_envio_direto_de_jus_com_numero_do_processo_retorna_resumo_direto(): void
    {
        $respostas = [];
        $mock = $this->mock(EvolutionWhatsappService::class);
        $mock->shouldReceive('enviarPresenca')->once();
        $mock->shouldReceive('enviarTexto')->once()->withArgs(function ($jid, $texto) use (&$respostas) {
            $respostas[] = $texto;
            return true;
        });

        $this->postJson(
            '/' . self::TENANT . '/webhooks/whatsapp?token=' . self::TOKEN,
            $this->payload('#jus 0047463-41.1999.8.13.0290')
        )->assertOk();

        $this->assertCount(1, $respostas);
        $resumo = $respostas[0];

        $this->assertStringContainsString('0047463-41.1999.8.13.0290', $resumo);
        $this->assertStringContainsString('Ação de Cobrança', $resumo);
        $this->assertStringContainsString('Fulano de Tal', $resumo);
    }
}

