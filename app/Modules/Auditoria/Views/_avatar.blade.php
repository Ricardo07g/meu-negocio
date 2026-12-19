{{-- Quem fez: iniciais com uma cor fixa por pessoa (a mesma em todo o relatorio). Sem pessoa
     (pessoaId nulo) nao ha iniciais: o sistema, o suporte e quem tentou entrar sem se
     identificar ganham um icone — nunca se passam por alguem da equipe.
     Parametros: $pessoaId (?int), $nome (string), $tipoAtor (TipoAtor; sem ele, pessoa quando ha id
     e sistema quando nao ha), $tamanho ('sm'|null). O icone sai do TipoAtor, nunca do texto exibido. --}}
@php
    $tipoAtor ??= $pessoaId !== null ? \App\Modules\Auditoria\Enums\TipoAtor::Pessoa : \App\Modules\Auditoria\Enums\TipoAtor::Sistema;
    $classeTamanho = ($tamanho ?? null) === 'sm' ? 'aud-avatar-sm' : '';

    if ($pessoaId !== null) {
        $partes = preg_split('/\s+/u', trim($nome), -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];
        $iniciais = mb_strtoupper(mb_substr($partes[0], 0, 1).(count($partes) > 1 ? mb_substr(end($partes), 0, 1) : ''));
        $paleta = ['primary', 'success', 'info', 'teal', 'indigo', 'warning'];
        $corAvatar = $paleta[$pessoaId % count($paleta)];
    } else {
        [$iconeAvatar, $corAvatar] = $tipoAtor->aparencia();
    }
@endphp
<span data-tipo-ator="{{ $tipoAtor->value }}" class="aud-avatar {{ $classeTamanho }} bg-soft-{{ $corAvatar }} text-{{ $corAvatar }}" aria-hidden="true">
    @if($pessoaId !== null)
        {{ $iniciais }}
    @else
        <i class="{{ $iconeAvatar }}"></i>
    @endif
</span>
