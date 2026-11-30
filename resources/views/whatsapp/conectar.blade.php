@extends('layouts.app')

@section('content')
<div class="container">
    <h1 class="h4 fw-bold mb-3" style="font-family:'Playfair Display',serif;">Conectar WhatsApp</h1>

    <div class="card">
        <div class="card-body text-center py-4">
            <p class="text-muted mb-3">
                No celular do escritório, abra o WhatsApp, vá em <strong>Aparelhos conectados</strong>,
                toque em <strong>Conectar um aparelho</strong> e leia o QR Code abaixo.
            </p>
            <div id="estado" class="fw-semibold mb-3">Verificando conexão...</div>
            <div id="qr" style="min-height:280px"></div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    const urlStatus = "{{ route('whatsapp.status', ['tenant' => request()->route('tenant')]) }}";

    async function atualizar() {
        const estado = document.getElementById('estado');
        const qr = document.getElementById('qr');
        try {
            const r = await fetch(urlStatus, { headers: { 'Accept': 'application/json' } });
            const d = await r.json();

            if (d.conectado) {
                estado.textContent = '✅ WhatsApp conectado!';
                qr.innerHTML = '';
                return;
            }
            if (d.erro) {
                estado.textContent = 'Não foi possível falar com o Evolution. Verifique se o Docker está rodando.';
            } else {
                estado.textContent = 'Aguardando a leitura do QR Code...';
                if (d.qr) {
                    qr.innerHTML = '<img src="' + d.qr + '" alt="QR Code do WhatsApp" style="max-width:280px">';
                }
            }
        } catch (e) {
            estado.textContent = 'Erro ao consultar a conexão.';
        }
        setTimeout(atualizar, 5000);
    }
    atualizar();
</script>
@endpush
