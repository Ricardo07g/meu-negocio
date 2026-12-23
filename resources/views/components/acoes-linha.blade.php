@props([
    'ver' => null,
    'editar' => null,
    'excluir' => null,
    'confirmacao' => 'Excluir este registro?',
    'confirmarIdentidade' => null,
    'permissaoEditar' => null,
    'permissaoExcluir' => null,
])

{{--
    Dropdown de acoes da linha de listagem (Ver / Editar / Excluir).

    O mesmo hstack > dropdown > ul estava copiado em 10 telas, junto com o form
    POST+DELETE e o data-confirm. Centralizar tambem garante um alvo de toque
    unico para o gatilho.

    Props (toda URL omitida some do menu):
      - ver / editar / excluir (string|null): URLs. `excluir` vira form DELETE.
      - confirmacao (string):                 texto do SweetAlert de exclusao.
      - confirmarIdentidade (string|null):    parte da "confirme que e voce" (ADR-0038) no form de excluir.
      - permissaoEditar / permissaoExcluir:   slugs de gate. Omita para nao checar.

    O $slot entra antes do divisor, para acoes especificas da tela.

    Sem nenhuma acao para a pessoa (so le, nao edita nem exclui), o componente nao desenha nada:
    um menu que abre vazio parece defeito. A tela que so tem acoes por permissao tambem esconde a
    coluna "Acoes" (ver `$podeAgir` nas listagens).
--}}
@php
    $usuario = auth()->user();
    $mostraEditar = $editar && (! $permissaoEditar || $usuario?->can($permissaoEditar));
    $mostraExcluir = $excluir && (! $permissaoExcluir || $usuario?->can($permissaoExcluir));
    $temExtra = trim((string) $slot) !== '';
    $temAntesDoExcluir = $ver || $mostraEditar || $temExtra;
@endphp

@if($temAntesDoExcluir || $mostraExcluir)
<div class="hstack gap-2 justify-content-end">
    <div class="dropdown">
        <a href="#" role="button" class="avatar-text avatar-md" data-bs-toggle="dropdown" data-bs-offset="0,21" aria-label="Ações" aria-expanded="false">
            <i class="feather-more-horizontal" aria-hidden="true"></i>
        </a>
        <ul class="dropdown-menu dropdown-menu-end">
            @if($ver)
            <li>
                <a class="dropdown-item" href="{{ $ver }}">
                    <i class="feather-eye me-3"></i>
                    <span>Ver</span>
                </a>
            </li>
            @endif

            @if($mostraEditar)
            <li>
                <a class="dropdown-item" href="{{ $editar }}">
                    <i class="feather-edit-3 me-3"></i>
                    <span>Editar</span>
                </a>
            </li>
            @endif

            {{ $slot }}

            @if($mostraExcluir)
            @if($temAntesDoExcluir)
            <li class="dropdown-divider"></li>
            @endif
            <li>
                <form action="{{ $excluir }}" method="POST" data-confirm="{{ $confirmacao }}" @if($confirmarIdentidade) data-confirmar-identidade="{{ $confirmarIdentidade }}" @endif>
                    @csrf @method('DELETE')
                    <button type="submit" class="dropdown-item text-danger">
                        <i class="feather-trash-2 me-3"></i>
                        <span>Excluir</span>
                    </button>
                </form>
            </li>
            @endif
        </ul>
    </div>
</div>
@endif
