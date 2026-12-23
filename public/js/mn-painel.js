/*
 * Moldura do painel (layouts/app) — etapa 2 do visual novo.
 * Fora do Vite, como o mn-admin.js (asset() + ?v=filemtime). Sem JS tudo continua alcancavel: o
 * "Ajustes" vem aberto no HTML e a gaveta do celular abre pelo #menu-principal (:target).
 * Nada de atributo on*= (CSP): tudo por delegacao de evento.
 */
(function () {
    'use strict';

    // ── O que so serve sem JS ─────────────────────────────────────────────────
    // O "Trocar" da unidade: com JS, escolher ja envia (data-submeter-ao-mudar, mn-admin.js).
    document.querySelectorAll('[data-so-sem-js]').forEach(function (elemento) {
        elemento.hidden = true;
    });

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

    // ── Gaveta do menu no celular ─────────────────────────────────────────────
    // Abre pelo "Menu" da barra; fecha pelo "Fechar", pelo Esc e por um toque no fundo escurecido.
    // O foco vai ao "Fechar" ao abrir e volta ao "Menu" ao fechar; a tela de tras nao rola.
    var gaveta = document.getElementById('menu-principal');
    var abrirGaveta = document.querySelector('[data-menu-abrir]');
    var fecharGaveta = gaveta ? gaveta.querySelector('[data-menu-fechar]') : null;

    function gavetaAberta() {
        return document.body.classList.contains('mn-menu-aberto');
    }

    function definirGaveta(aberta, devolverFoco) {
        document.body.classList.toggle('mn-menu-aberto', aberta);
        if (abrirGaveta) {
            abrirGaveta.setAttribute('aria-expanded', aberta ? 'true' : 'false');
        }
        if (aberta && fecharGaveta) {
            fecharGaveta.focus();
        } else if (!aberta && devolverFoco && abrirGaveta) {
            abrirGaveta.focus();
        }
    }

    // Veio sem JS com a gaveta aberta (#menu-principal) e o JS assumiu: tira o :target da URL.
    if (gaveta && window.location.hash === '#menu-principal' && window.history.replaceState) {
        window.history.replaceState(null, '', window.location.pathname + window.location.search);
    }

    document.addEventListener('click', function (evento) {
        if (evento.target.closest('[data-menu-abrir]')) {
            evento.preventDefault();
            definirGaveta(true, false);
        } else if (evento.target.closest('[data-menu-fechar], [data-menu-escurecer]')) {
            evento.preventDefault();
            definirGaveta(false, true);
        }
    });

    document.addEventListener('keydown', function (evento) {
        if (evento.key === 'Escape' && gavetaAberta()) {
            definirGaveta(false, true);
        }
    });

    // Voltar pelo cache do navegador traz a pagina como estava: a gaveta volta fechada.
    window.addEventListener('pageshow', function (evento) {
        if (evento.persisted && gavetaAberta()) {
            definirGaveta(false, false);
        }
    });

    // Virou o aparelho ou alargou a janela ate o computador: a gaveta nao fica presa aberta.
    if (window.matchMedia) {
        var computador = window.matchMedia('(min-width: 992px)');
        var aoMudar = function (consulta) {
            if (consulta.matches && gavetaAberta()) {
                definirGaveta(false, false);
            }
        };
        if (computador.addEventListener) {
            computador.addEventListener('change', aoMudar);
        }
    }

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
