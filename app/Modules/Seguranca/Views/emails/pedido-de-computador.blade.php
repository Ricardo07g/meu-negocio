{{-- Pedido de computador aos Admins (ADR-0035). Nomes digitados por pessoas: o `{{ }}` escapa HTML e
     Markdown (Markdown::withSecuredEncoding) e o squish tira as quebras de linha. O botao so leva ao
     sistema: a aprovacao e feita la dentro. --}}
<x-mail::message>
# Pedido de acesso por um computador novo

**{{ \Illuminate\Support\Str::squish($nomeDaPessoa) }}** tentou entrar no sistema por um computador que ainda não foi aprovado e está esperando a autorização de um Admin.

**Quando:** {{ $quando }}

**Computador:** {{ $nomeDoComputador !== null ? \Illuminate\Support\Str::squish($nomeDoComputador).' · ' : '' }}{{ $navegador }}

<x-mail::button :url="$link">
Ver o pedido no sistema
</x-mail::button>

<x-mail::subcopy>
A aprovação é feita dentro do sistema: este e-mail não aprova nada sozinho. Se você não reconhece este pedido, recuse.
</x-mail::subcopy>
</x-mail::message>
