{{-- Link do proprio Admin (ADR-0035): abre uma pagina com o botao de autorizar (o GET nao muda nada,
     porque antivirus e pre-visualizacao abrem links sozinhos). Uso unico, 30 minutos. --}}
<x-mail::message>
# Autorizar um computador novo na sua conta?

Alguém entrou com a sua senha em um computador novo e pediu para autorizá-lo.

**Quando:** {{ $quando }}

**Computador:** {{ $nomeDoComputador !== null ? \Illuminate\Support\Str::squish($nomeDoComputador).' · ' : '' }}{{ $navegador }}

<x-mail::button :url="$url">
Sim, fui eu: autorizar este computador
</x-mail::button>

O link vale por 30 minutos e funciona uma vez só. Pode abri-lo no celular: o computador onde você pediu entra sozinho.

<x-mail::subcopy>
**Não foi você?** Não clique. Alguém tem a sua senha: troque-a agora em Meu Perfil.
</x-mail::subcopy>
</x-mail::message>
