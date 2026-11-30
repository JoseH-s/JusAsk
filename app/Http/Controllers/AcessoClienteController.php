<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use Illuminate\Http\Request;

class AcessoClienteController extends Controller
{
    public function index()
    {
        return view('auth.acesso-cliente');
    }

    public function redirecionar(Request $request)
    {
        $dados = $request->validate([
            'escritorio' => ['required', 'string', 'max:100'],
        ]);

        $busca  = trim($dados['escritorio']);
        $digits = preg_replace('/\D/', '', $busca);

        $empresa = Empresa::query()
            ->where(function ($q) use ($busca, $digits) {
                $q->where('tenant', $busca)
                  ->orWhere('oab', $busca)
                  ->orWhere('nome', $busca);

                if ($digits !== '') {
                    $q->orWhere('tenant', $digits)
                      ->orWhere('cnpj', $digits);
                }
            })
            ->first();

        if (! $empresa) {
            return back()
                ->withInput()
                ->withErrors(['escritorio' => 'Escritório não encontrado. Confira o CNPJ ou o nome informado.']);
        }

        return redirect()->route('chat.publico', ['tenant' => $empresa->tenant]);
    }
}