{{-- Painel azul das tres telas de recuperacao de senha (spec 2026-12-23, 5.3 e 5.4). --}}
@props(['atual' => 0])
<h2>Recuperar o acesso é rápido.</h2>
<x-entrada.passos :atual="$atual" :passos="['Digite o e-mail da sua conta', 'Abra o link que enviamos', 'Crie a senha nova']" />
<x-entrada.recado titulo="Senha nova">10 caracteres ou mais, com letras e números.</x-entrada.recado>
