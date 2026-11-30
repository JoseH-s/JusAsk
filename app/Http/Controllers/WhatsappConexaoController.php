<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\View\View;

class WhatsappConexaoController extends Controller
{
    public function index(): View
    {
        return view('whatsapp.conectar');
    }

    public function status(): JsonResponse
    {
        $base     = rtrim((string) env('EVOLUTION_API_URL', 'http://localhost:8080'), '/');
        $chave    = (string) env('EVOLUTION_API_KEY', '');
        $instance = (string) env('EVOLUTION_INSTANCE', '');

        try {
            $estado = Http::timeout(8)
                ->withHeaders(['apikey' => $chave])
                ->get("{$base}/instance/connectionState/{$instance}")
                ->json('instance.state');

            if ($estado === 'open') {
                return response()->json(['conectado' => true]);
            }

            $qr = Http::timeout(8)
                ->withHeaders(['apikey' => $chave])
                ->get("{$base}/instance/connect/{$instance}")
                ->json('base64');

            return response()->json(['conectado' => false, 'qr' => $qr]);
        } catch (\Throwable $e) {
            logger()->error('WhatsappConexaoController: erro ao consultar status do WhatsApp', [
                'error' => $e->getMessage(),
            ]);

            return response()->json(['erro' => true], 500);
        }
    }
}
