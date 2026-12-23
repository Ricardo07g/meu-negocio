{{--
    "Precisa de ajuda?" do codigo de 6 digitos (Opcao A da spec). O botao abre/fecha o painel com as
    duas respostas; a segunda traz o formulario do codigo de recuperacao. O JS
    (resources/js/codigo-verificacao.js) so alterna `hidden` e `aria-expanded`.

    @props: admin (Admin so tem o suporte do sistema), chamando (a partir do 2o erro, o botao chama
    a atencao), erro (?string: erro do codigo de recuperacao; abre o painel ja com a mensagem), acao (POST do codigo de recuperacao), campo (nome do campo), rotuloBotao,
    confirmacao (?string: pergunta do "Tem certeza?" antes de enviar, para acao que desliga algo).
--}}
@props([
    'admin' => false,
    'chamando' => false,
    'acao' => '',
    'campo' => 'codigo_recuperacao',
    'rotuloBotao' => 'Entrar com o código de recuperação',
    'erro' => null,
    'confirmacao' => null,
])

@php $idCampoRec = 'ajuda-'.$campo; @endphp

<div class="ajuda-codigo" data-ajuda-codigo>
    <button type="button" class="btn {{ $chamando ? 'btn-warning' : 'btn-light' }} w-100" data-ajuda-botao
            aria-expanded="{{ $erro ? 'true' : 'false' }}" aria-controls="ajuda-codigo-painel">
        {{ $chamando ? 'Está com dificuldade? Veja as opções' : 'Precisa de ajuda?' }}
    </button>
    <div id="ajuda-codigo-painel" class="ajuda-codigo-painel text-start mt-3" data-ajuda-painel @if(! $erro) hidden @endif>
        <details class="mb-2">
            <summary class="fw-semibold">O código não funciona</summary>
            <div class="fs-13 mt-2">
                Confira se o horário do celular está automático. Espere aparecer um código novo no
                aplicativo (ele muda a cada 30 segundos) e digite esse.
            </div>
        </details>
        <details @if($erro) open @endif>
            <summary class="fw-semibold">Perdi ou troquei de celular</summary>
            <div class="fs-13 mt-2">
                Use um dos <strong>códigos de recuperação</strong> que você guardou ao ativar a verificação.
                <form method="POST" action="{{ $acao }}" class="mt-2" data-sem-loading @if($confirmacao) data-confirm="{{ $confirmacao }}" @endif>
                    @csrf
                    {{ $slot }}
                    <label for="{{ $idCampoRec }}" class="visually-hidden">Código de recuperação</label>
                    <input type="text" id="{{ $idCampoRec }}" name="{{ $campo }}" class="form-control text-center mb-2 @if($erro) is-invalid @endif"
                           placeholder="XXXXX-XXXXX" autocomplete="off" autocapitalize="characters" spellcheck="false" required
                           @if($erro) data-ajuda-erro aria-invalid="true" aria-describedby="{{ $idCampoRec }}-erro" @endif>
                    @if($erro)
                        <div id="{{ $idCampoRec }}-erro" class="text-danger fs-12 mb-2" role="alert">{{ $erro }}</div>
                    @endif
                    <button type="submit" class="btn btn-primary w-100">{{ $rotuloBotao }}</button>
                </form>
                <p class="mt-3 mb-0">
                    @if($admin)
                        Não tem os códigos? Fale com o suporte do Meu Negócio.
                    @else
                        Não tem os códigos? Peça ao administrador da sua empresa para redefinir sua verificação.
                    @endif
                </p>
            </div>
        </details>
    </div>
</div>
