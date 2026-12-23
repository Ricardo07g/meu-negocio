{{--
    Regras da senha ao vivo (cadastro e redefinicao): as mesmas do servidor (RegraDeSenha / ADR-0030:
    10 caracteres ou mais, com letra e numero). O mn-entrada.js acende `li.ok` enquanto a pessoa
    digita no campo `#{campo}`; sem JS, e so o texto das regras. O campo aponta para a lista por
    aria-describedby (prop `descricao` do <x-entrada.campo>).
--}}
@props(['id' => 'regras-da-senha', 'campo' => 'password'])
<ul id="{{ $id }}" class="mn-regras" data-regras-senha="{{ $campo }}" aria-live="polite">
    <li data-regra="tamanho">10 caracteres ou mais</li>
    <li data-regra="mistura">Letras e números</li>
</ul>
