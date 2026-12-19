@extends('layouts.app')

@section('titulo', 'Confirme sua identidade - Meu Negocio')
@section('titulo-pagina', 'Confirme sua identidade')
@section('breadcrumb')
    <li class="breadcrumb-item active">Confirmar identidade</li>
@endsection

@section('content')
    <div class="row justify-content-center">
        <div class="col-xxl-4 col-xl-6 col-lg-7">
            <div class="card">
                <div class="card-body p-4">
                    <h5 class="fw-bold mb-1">Confirme que é você</h5>
                    <p class="fs-12 text-muted mb-4">
                        @if($metodo === 'codigo')
                            Esta ação é sensível. Digite o código de 6 dígitos do seu aplicativo autenticador
                            (ou um código de recuperação) para continuar.
                        @else
                            Esta ação é sensível. Digite sua senha para continuar.
                        @endif
                    </p>

                    <form action="{{ route('identidade.confirmar.enviar') }}" method="POST">
                        @csrf
                        <div class="mb-4">
                            <label for="valor" class="form-label fw-semibold">
                                {{ $metodo === 'codigo' ? 'Código de verificação' : 'Senha' }}
                            </label>
                            @if($metodo === 'codigo')
                                <input type="text" id="valor" name="valor" inputmode="numeric" autocomplete="one-time-code"
                                       class="form-control @error('valor') is-invalid @enderror" maxlength="64" required autofocus>
                            @else
                                <input type="password" id="valor" name="valor" autocomplete="current-password"
                                       class="form-control @error('valor') is-invalid @enderror" maxlength="64" required autofocus>
                            @endif
                            @error('valor') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <button type="submit" class="btn btn-primary w-100">Confirmar</button>
                    </form>

                    @if($convidarParaDoisFatores)
                        <div class="alert alert-info mt-4 mb-0 fs-12" role="alert">
                            Proteja a conta de administrador com a verificação em duas etapas.
                            <a href="{{ route('perfil.index', ['aba' => 'seguranca']) }}" class="alert-link">Ligar o 2FA</a>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
