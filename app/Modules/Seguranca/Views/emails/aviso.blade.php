{{-- Aviso de seguranca: generico, com o que aconteceu, quando e um link. Sem imagem de rastreio. --}}
<x-mail::message>
# Aviso de segurança

{{ $texto }}

@if (! empty($detalhes['usuario']))
**Usuário:** {{ $detalhes['usuario'] }}

@endif
@if (! empty($detalhes['retido_ate']))
**Retidos até:** {{ $detalhes['retido_ate'] }}

@endif
**Quando:** {{ $detalhes['quando'] }}

<x-mail::button :url="$detalhes['link']">
Abrir o sistema
</x-mail::button>

<x-mail::subcopy>
Se você não reconhece esta atividade, entre no sistema e revise os acessos da sua rede.
</x-mail::subcopy>
</x-mail::message>
