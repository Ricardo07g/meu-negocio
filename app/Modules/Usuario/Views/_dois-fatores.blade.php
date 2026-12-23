{{--
    Aba Seguranca do Meu Perfil: verificacao em duas etapas (ADR-0022).
    Tres estados: ativa, em configuracao ($qrCode presente) e desligada.
--}}
@php
    $redeExige = (bool) $usuario->rede?->exigir_2fa;
    $codigosNovos = session('codigos_recuperacao');
@endphp

<h5 class="fw-bold mb-1">Verificação em duas etapas</h5>
<p class="fs-12 text-muted mb-4">
    Além da senha, o login pede um código de 6 dígitos gerado por um aplicativo autenticador no seu celular
    (Google Authenticator, Microsoft Authenticator, Authy...). Mesmo que alguém descubra sua senha, não entra sem o celular.
</p>

{{-- O unico aviso da exigencia (o middleware nao manda flash): vale para quem nao comecou e para
     quem saiu no meio da configuracao (QR na tela) e foi trazido de volta. --}}
@if($redeExige && ! $usuario->temDoisFatoresAtivo())
    <div class="alert alert-info d-flex gap-2 mb-4" role="alert">
        <i class="feather-shield mt-1" aria-hidden="true"></i>
        <span>
            Sua rede exige a verificação em duas etapas. Configure abaixo para voltar a usar o sistema:
            leva uns 2 minutos e você precisa do celular com um aplicativo autenticador.
        </span>
    </div>
@endif

@if($usuario->temDoisFatoresAtivo())
    <div class="alert alert-success d-flex align-items-center gap-2 mb-4" role="alert">
        <i class="feather-check-circle"></i>
        <span>Ativa desde {{ $usuario->two_factor_confirmed_at->format('d/m/Y') }}.</span>
    </div>

    @if(is_array($codigosNovos))
        <div class="alert alert-warning mb-4" role="alert">
            <p class="fw-bold mb-2">Guarde seus códigos de recuperação</p>
            <p class="fs-12 mb-3">
                Cada código entra <strong>uma única vez</strong> se você perder o celular. Eles não serão mostrados de novo:
                anote ou imprima e guarde num lugar seguro.
            </p>
            <div class="row g-2 font-monospace" data-codigos-recuperacao>
                @foreach($codigosNovos as $codigo)
                    <div class="col-6 col-md-3"><span class="badge bg-light text-dark fs-13 w-100 py-2">{{ $codigo }}</span></div>
                @endforeach
            </div>
        </div>
    @endif

    <p class="fs-13 mb-4">
        Códigos de recuperação disponíveis: <strong>{{ count($usuario->two_factor_recovery_codes ?? []) }}</strong>
    </p>

    <div class="row g-4">
        <div class="col-md-6">
            {{-- Cada form le o proprio error bag (SenhaDoisFatoresRequest): o erro aparece onde a senha foi digitada. --}}
            <form action="{{ route('perfil.dois-fatores.codigos') }}" method="POST" class="border rounded p-3 h-100" data-form-2fa="codigos">
                @csrf
                <p class="fw-semibold mb-1">Gerar novos códigos</p>
                <p class="fs-12 text-muted">Os códigos atuais deixam de valer. Digite o código do aplicativo para confirmar.</p>
                {{-- Codigo do app, nao a senha (ADR-0038): quem tem o 2FA prova que tem o celular. --}}
                <div class="mb-3">
                    <x-codigo-verificacao name="codigo_2fa" id="codigo-2fa-codigos" rotulo="Código do aplicativo para gerar novos códigos"
                                          :erro="$errors->codigos->first('codigo_2fa') ?: null"
                                          :restantes="$errors->codigos->has('codigo_2fa') ? session('restantes_2fa') : null" />
                </div>
                <button type="submit" class="btn btn-light w-100" data-codigo-enviar><i class="feather-refresh-cw me-2"></i>Gerar novos códigos</button>
            </form>
        </div>
        <div class="col-md-6">
            @if($redeExige)
                <div class="border rounded p-3 h-100">
                    <p class="fw-semibold mb-1">Desativar</p>
                    <p class="fs-12 text-muted mb-0">Sua rede exige a verificação em duas etapas, então ela não pode ser desativada.</p>
                </div>
            @else
                {{-- Sem "Tem certeza?": o 6o digito envia sozinho e trava as caixas em "verificando" — cancelar a
                     pergunta deixaria a tela presa. Digitar o codigo do celular ja e o gesto deliberado, e o que
                     se perde esta escrito logo abaixo (ADR-0038). --}}
                <form action="{{ route('perfil.dois-fatores.desativar') }}" method="POST" class="border rounded p-3 h-100" data-form-2fa="desativar">
                    @csrf @method('DELETE')
                    <p class="fw-semibold mb-1">Desativar</p>
                    <p class="fs-12 text-muted">O login volta a pedir só a senha.</p>
                    {{-- O que se perde ao desativar (ADR-0030): a barreira de exportacao e, para o Admin,
                         a tela Seguranca > Configuracoes, que so muda com o codigo do app. --}}
                    @if(app(\App\Modules\Seguranca\Services\PoliticaDeConfirmacao::class)->soCodigoEm($usuario->rede, \App\Modules\Seguranca\Enums\ParteDaConfirmacao::Exportacoes))
                        <p class="fs-12 text-warning">Sem ela, você não consegue exportar extratos nem relatórios.</p>
                    @endif
                    @can('configurarSeguranca', $usuario->rede)
                        <p class="fs-12 text-warning">Sem ela, você não consegue mudar as configurações de segurança da rede.</p>
                    @endcan
                    <p class="fs-12 text-muted">Digite o código do aplicativo para desativar. Sua conta volta a depender só da senha.</p>
                    <div class="mb-3">
                        <x-codigo-verificacao name="codigo_2fa" id="codigo-2fa-desativar" rotulo="Código do aplicativo para desativar"
                                              :erro="$errors->desativar->first('codigo_2fa') ?: null"
                                              :restantes="$errors->desativar->has('codigo_2fa') ? session('restantes_2fa') : null" />
                    </div>
                    <button type="submit" class="btn btn-outline-danger w-100" data-codigo-enviar><i class="feather-shield-off me-2"></i>Desativar</button>
                </form>
                {{-- Perdeu o celular: um codigo de recuperacao desliga (form proprio, mesmo DELETE). --}}
                <details class="mt-2" @if($errors->desativar->has('codigo_recuperacao')) open @endif>
                    <summary class="fs-12 text-muted">Perdeu o celular? Use um código de recuperação</summary>
                    <form action="{{ route('perfil.dois-fatores.desativar') }}" method="POST" class="mt-2" data-form-2fa="desativar-recuperacao"
                          data-confirm="Desativar a verificação em duas etapas? Sua conta volta a depender só da senha.">
                        @csrf @method('DELETE')
                        <input type="hidden" name="origem" value="recuperacao">
                        <label for="codigo-2fa-recuperacao" class="form-label fs-12 fw-semibold">Código de recuperação</label>
                        <input type="text" id="codigo-2fa-recuperacao" name="codigo_2fa" autocomplete="off" autocapitalize="off" spellcheck="false"
                               class="form-control mb-2 @error('codigo_recuperacao', 'desativar') is-invalid @enderror" required>
                        @error('codigo_recuperacao', 'desativar')
                            <div class="invalid-feedback mb-2">{{ $message }} {{ \App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade::textoDasTentativasRestantes(session('restantes_2fa')) }}</div>
                        @enderror
                        <button type="submit" class="btn btn-outline-danger w-100">Desativar com o código de recuperação</button>
                    </form>
                </details>
            @endif
        </div>
    </div>
@elseif($qrCode)
    <ol class="fs-13 ps-3 mb-4">
        <li class="mb-2">Instale um aplicativo autenticador no celular, se ainda não tiver.</li>
        <li class="mb-2">No aplicativo, adicione uma conta e escaneie o QR code abaixo.</li>
        <li>Digite o código de 6 dígitos que aparecer para concluir.</li>
    </ol>

    <div class="row align-items-center g-4 mb-4">
        <div class="col-md-auto text-center">
            {{-- SVG gerado no servidor pelo bacon-qr-code a partir do segredo do proprio usuario. --}}
            <div class="d-inline-block border rounded p-2 bg-white" data-qr-dois-fatores>{!! $qrCode !!}</div>
        </div>
        <div class="col-md">
            <p class="fs-12 text-muted mb-1">Não consegue escanear? Digite esta chave no aplicativo:</p>
            <code class="fs-13 d-block text-break">{{ trim(chunk_split((string) $usuario->two_factor_secret, 4, ' ')) }}</code>
        </div>
    </div>

    {{-- A senha liga o 2FA e derruba as sessoes abertas em outros aparelhos (logoutOtherDevices). --}}
    <form action="{{ route('perfil.dois-fatores.confirmar') }}" method="POST" data-form-2fa="confirmar">
        @csrf
        {{-- Passo 1: a senha. Passo 2: o codigo em 6 espacos — o sexto digito envia; com a senha vazia
             o componente nao envia (nao conta erro), leva o foco a senha e avisa. Enter na senha envia. --}}
        <div class="mb-4">
            <label for="campo-senha-2fa" class="form-label fw-semibold">1. Sua senha</label>
            <input type="password" id="campo-senha-2fa" name="senha_2fa" class="form-control @error('senha_2fa', 'confirmar') is-invalid @enderror"
                   autocomplete="current-password" required autofocus>
            @error('senha_2fa', 'confirmar') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="mb-3">
            <p class="form-label fw-semibold">2. Código do aplicativo</p>
            <x-codigo-verificacao name="codigo" :erro="$errors->confirmar->first('codigo')" exige-campo="campo-senha-2fa" rotulo="Código de 6 dígitos do aplicativo" />
        </div>
        <button type="submit" class="btn btn-primary" data-codigo-enviar><i class="feather-check me-2"></i>Confirmar e ativar</button>
        <p class="fs-12 text-muted mt-3 mb-0">Ao ativar, você sai da conta nos outros aparelhos e navegadores — eles vão pedir login com o código.</p>
    </form>
@else
    <form action="{{ route('perfil.dois-fatores.iniciar') }}" method="POST" data-form-2fa="iniciar">
        @csrf
        <button type="submit" class="btn btn-primary"><i class="feather-shield me-2"></i>Configurar verificação em duas etapas</button>
    </form>
@endif
