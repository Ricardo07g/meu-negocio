/*
 * Moldura do painel (layouts/app) — etapa 2 do visual novo.
 * Fora do Vite, como o mn-admin.js (asset() + ?v=filemtime). Sem JS tudo continua alcancavel: o
 * "Ajustes" vem aberto no HTML e a gaveta do celular abre pelo #menu-principal (:target).
 * Nada de atributo on*= (CSP): tudo por delegacao de evento.
 */
(function () {
    'use strict';

    // ── "Ajustes" do menu ─────────────────────────────────────────────────────
    function alternarAjustes(botao, abrir) {
        var conteudo = document.getElementById(botao.getAttribute('aria-controls'));
        if (!conteudo) {
            return;
        }
        botao.setAttribute('aria-expanded', abrir ? 'true' : 'false');
        conteudo.hidden = !abrir;
    }

    // Fora de uma tela de dentro dele, o grupo nasce fechado.
    document.querySelectorAll('[data-ajustes-conteudo][data-ajustes-fechar-ao-carregar]').forEach(function (conteudo) {
        var botao = document.querySelector('[data-ajustes-alternar][aria-controls="' + conteudo.id + '"]');
        if (botao) {
            alternarAjustes(botao, false);
        }
    });

    document.addEventListener('click', function (evento) {
        var botao = evento.target.closest('[data-ajustes-alternar]');
        if (botao) {
            alternarAjustes(botao, botao.getAttribute('aria-expanded') !== 'true');
        }
    });

    // ── Item atual visivel no menu que rola por dentro ────────────────────────
    var menu = document.querySelector('[data-menu]');
    var atual = menu ? menu.querySelector('[aria-current="page"]') : null;
    if (menu && atual) {
        var caixa = menu.getBoundingClientRect();
        var item = atual.getBoundingClientRect();
        if (item.bottom > caixa.bottom || item.top < caixa.top) {
            menu.scrollTop += item.top - caixa.top - (caixa.height - item.height) / 2;
        }
    }
})();
