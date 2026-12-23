@extends('layouts.app')

@section('titulo', 'Confirme sua identidade - Meu Negócio')
@section('titulo-pagina', 'Confirme sua identidade')
@section('breadcrumb')
    <li class="breadcrumb-item active">Confirmar identidade</li>
@endsection

@section('content')
    @php
        $erro = $errors->first('valor');
        $comCodigo = $metodo === 'codigo';
    @endphp
    <div class="row justify-content-center">
        <div class="col-xxl-4 col-xl-6 col-lg-7">
            <div class="card">
                <div class="card-body p-4 text-center">
                    <h5 class="fw-bold mb-1">Confirme que é você</h5>
                    <p class="fs-12 text-muted mb-4">
                        @if($comCodigo)
                            Esta ação é sensível. Abra o aplicativo autenticador no seu celular e digite o código
                            de 6 dígitos do <strong>Meu Negócio</strong> para continuar.
                        @else
                            Esta ação é sensível. Digite sua senha para continuar.
                        @endif
                    </p>

                    <form action="{{ route('identidade.confirmar.enviar') }}" method="POST">
                        @csrf
                        @if($comCodigo)
                            <div class="mb-4">
                                <x-codigo-verificacao name="valor" :restantes="$restantes" :erro="$erroNaRecuperacao ? null : $erro" />
                            </div>
                            {{-- Sem JS este botao envia; com JS o componente o esconde e envia sozinho no 6o digito. --}}
                            <button type="submit" class="btn btn-primary w-100" data-codigo-enviar>Confirmar</button>
                        @else
                            {{-- O mesmo texto das tentativas do componente do codigo, sob o campo, numa regiao viva. --}}
                            <div class="mb-4 text-start">
                                <label for="valor" class="form-label fw-semibold">Senha</label>
                                <input type="password" id="valor" name="valor" autocomplete="current-password"
                                       class="form-control @if($erro) is-invalid @endif" required autofocus
                                       aria-describedby="{{ $erro ? 'valor-erro valor-status' : 'valor-status' }}" @if($erro) aria-invalid="true" @endif>
                                @if($erro) <div id="valor-erro" class="invalid-feedback">{{ $erro }}</div> @endif
                                <div id="valor-status" class="fs-12 text-muted mt-2" role="status" aria-live="polite">
                                    {{ \App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade::textoDasTentativasRestantes($restantes) }}
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary w-100">Confirmar</button>
                        @endif
                    </form>

                    @if($comCodigo)
                        <div class="mt-4">
                            <x-ajuda-codigo :admin="$admin" :chamando="$chamando" :acao="route('identidade.confirmar.enviar')" campo="valor"
                                            rotulo-botao="Confirmar com o código de recuperação"
                                            :erro="$erroNaRecuperacao ? $erro : null">
                                <input type="hidden" name="origem" value="recuperacao">
                            </x-ajuda-codigo>
                        </div>
                    @endif

                    <div class="mt-4">
                        <a href="{{ $voltar }}" class="btn btn-light w-100"><i class="feather-arrow-left me-2" aria-hidden="true"></i>Voltar</a>
                    </div>

                    {{-- Quem confirma com a senha (vale 5 min): o codigo do celular rende mais (ADR-0038). --}}
                    @if($incentivoAoCodigo !== null)
                        <div class="alert alert-info mt-4 mb-0 fs-12 text-start" role="note">
                            <p class="mb-2">Com o código do celular, você fica liberado por {{ $incentivoAoCodigo }}.</p>
                            <a href="{{ route('perfil.index', ['aba' => 'seguranca']) }}" class="btn btn-sm btn-outline-primary">
                                <i class="feather-smartphone me-1" aria-hidden="true"></i>Configurar no Meu Perfil
                            </a>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
