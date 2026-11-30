<?php

use App\Http\Controllers\AcessoClienteController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\EmpresaController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\VerificarProcessosController;
use App\Http\Controllers\WhatsappConexaoController;
use App\Http\Controllers\WhatsappWebhookController;
use App\Livewire\Admin\ListaEmpresas;
use App\Livewire\Chat\ChatPublico;
use App\Livewire\ChavesGemini\GerenciarChavesGemini;
use App\Livewire\Clientes\GerenciarClientes;
use App\Livewire\Notificacoes\GerenciarNotificacoes;
use App\Livewire\Processos\DetalheProcesso;
use App\Livewire\Processos\GerenciarProcessos;
use App\Livewire\Site\GerenciarSite;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

// Acesso do cliente ao chat: informa o escritório e é levado ao chat.
// Limite de tentativas para dificultar a busca por escritórios (CNPJ/OAB/nome).
Route::get('/cliente', [AcessoClienteController::class, 'index'])->name('cliente.acesso');
Route::post('/cliente', [AcessoClienteController::class, 'redirecionar'])
    ->middleware('throttle:15,1')
    ->name('cliente.acesso.post');

/*
|--------------------------------------------------------------------------
| Raiz e autenticação
|--------------------------------------------------------------------------
*/
Route::view('/', 'welcome');
Auth::routes(['verify' => false]);

/*
|--------------------------------------------------------------------------
| Integrações sem tenant na rota (autenticação própria por token, não por sessão)
|--------------------------------------------------------------------------
*/

// Webhook da Evolution API (WhatsApp). Autenticado por token na query (?token=).
// Preferencial com tenant no path; o fallback sem tenant aceita ?tenant=.
Route::post('/{tenant}/webhooks/whatsapp', [WhatsappWebhookController::class, 'handle'])
    ->middleware('throttle:120,1')
    ->name('webhooks.whatsapp.tenant');
Route::post('/webhooks/whatsapp', [WhatsappWebhookController::class, 'handle'])
    ->middleware('throttle:120,1')
    ->name('webhooks.whatsapp');

// Verificação de todos os processos ativos (estilo cron). Token na query (?token=).
Route::get('/processos/verificar', VerificarProcessosController::class)
    ->middleware('throttle:6,1')
    ->name('processos.verificar');

/*
|--------------------------------------------------------------------------
| Rotas públicas
|--------------------------------------------------------------------------
*/

// Chat público do cliente (com tenant, sem login).
Route::get('/{tenant}/chat', ChatPublico::class)->name('chat.publico');

// Micro-blog público (sem tenant).
Route::get('/blog/{site:slug}', [BlogController::class, 'show'])->name('blog.show');
Route::get('/blog/{site:slug}/{post:slug}', [BlogController::class, 'post'])->name('blog.post');

// (Removido) Cadastro de token CNJ via link público: as rotas getTokenCnj e
// postTokenCnj permitiam inserir um token em nome de qualquer escritório, sem login.
// A consulta de processos agora usa o DataJud (API pública), que não precisa de token.

/*
|--------------------------------------------------------------------------
| Rotas autenticadas (painel)
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->group(function () {
    Route::get('/home', [HomeController::class, 'index'])->name('home');
    Route::post('/empresa/trocar', [EmpresaController::class, 'trocar'])->name('empresa.trocar');

    Route::get('/admin/empresas', ListaEmpresas::class)
        ->middleware('can:super-admin')
        ->name('admin.empresas');

    // Painel da empresa (com tenant).
    Route::prefix('{tenant}')->group(function () {
        Route::get('/clientes', GerenciarClientes::class)->name('clientes');
        Route::get('/processos', GerenciarProcessos::class)->name('processos');
        Route::get('/processos/{processo}', DetalheProcesso::class)->name('processos.detalhe');
        Route::get('/site', GerenciarSite::class)->name('site');
        Route::get('/chaves-gemini', GerenciarChavesGemini::class)->name('chaves-gemini');
        Route::get('/notificacoes', GerenciarNotificacoes::class)->name('notificacoes');
        Route::get('/whatsapp', [WhatsappConexaoController::class, 'index'])->name('whatsapp');
        Route::get('/whatsapp/status', [WhatsappConexaoController::class, 'status'])->name('whatsapp.status');
    });
});