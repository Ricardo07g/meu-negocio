{{-- Aviso de seguranca: generico, com o que aconteceu, quando e um link. Sem imagem de rastreio.
     O nome e digitado pelo proprio usuario: o `{{ }}` ja escapa HTML e Markdown
     (Markdown::withSecuredEncoding, AppServiceProvider) e o squish tira as quebras de linha,
     que abririam um bloco novo (titulo, lista) no meio do aviso. --}}
<x-mail::message>
# Aviso de segurança

{{ $texto }}

@if (! empty($detalhes['usuario']))
**Usuário:** {{ \Illuminate\Support\Str::squish($detalhes['usuario']) }}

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
