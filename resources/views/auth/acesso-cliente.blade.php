@extends('layouts.app')

@section('content')
<div class="auth-wrapper">
    <div class="auth-card card shadow-sm">
        <div class="auth-header card-header">
            <div class="auth-brand-icon">⚖️</div>
            <h1 class="auth-title">Área do Cliente</h1>
            <p class="auth-subtitle">Informe o escritório do seu advogado para acessar o chat</p>
        </div>

        <div class="auth-body card-body">
            <form method="POST" action="{{ route('cliente.acesso.post') }}">
                @csrf
                <div class="mb-4">
                    <label for="escritorio" class="form-label">CNPJ ou nome do escritório</label>
                    <input id="escritorio" type="text" name="escritorio"
                           class="form-control @error('escritorio') is-invalid @enderror"
                           value="{{ old('escritorio') }}" placeholder="Ex.: 53.539.719/0001-61"
                           required autofocus>
                    @error('escritorio')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <button type="submit" class="btn btn-primary w-100" style="padding:.65rem;">
                    Continuar para o chat
                </button>
            </form>
        </div>

        <div class="auth-footer">
            <a href="{{ route('login') }}" class="text-decoration-none fw-semibold" style="color:#1a56db;">
                ← Voltar ao login do advogado
            </a>
        </div>
    </div>
</div>
@endsection
