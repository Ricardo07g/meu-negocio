/*
 * mn-entrada.js — comportamentos das telas de entrada (layouts/auth).
 *
 * Spec docs/superpowers/specs/2026-12-23-visual-novo-telas-publicas-design.md, secao 7. Arquivo fora do
 * Vite, servido por asset() + ?v=filemtime, como o mn-admin.js; so o layout das telas de entrada o
 * carrega (no fim do <body>, entao o DOM ja existe). Sem JS, tudo funciona: o botao "Mostrar" fica
 * escondido e as regras da senha sao so texto.
 */
(function () {
    'use strict';

    // ── "Mostrar" a senha ───────────────────────────────────────────────────
    // O botao nasce `hidden` e aponta o campo pelo id (data-mostrar-senha="password").
    const botoesMostrar = () => document.querySelectorAll('[data-mostrar-senha]');

    const exibir = (botao, campo, visivel) => {
        campo.type = visivel ? 'text' : 'password';
        botao.textContent = visivel ? 'Esconder' : 'Mostrar';
        botao.setAttribute('aria-pressed', visivel ? 'true' : 'false');
        botao.setAttribute('aria-label', visivel ? 'Esconder a senha' : 'Mostrar a senha');
    };

    botoesMostrar().forEach((botao) => { botao.hidden = false; });

    document.addEventListener('click', (evento) => {
        const botao = evento.target.closest('[data-mostrar-senha]');
        if (!botao) return;
        const campo = document.getElementById(botao.dataset.mostrarSenha);
        if (!campo) return;
        exibir(botao, campo, campo.type === 'password');
    });

    // Ao enviar, a senha volta a ser senha: o gerenciador de senhas do navegador so oferece salvar
    // o que estava num campo `password`.
    document.addEventListener('submit', (evento) => {
        evento.target.querySelectorAll('[data-mostrar-senha]').forEach((botao) => {
            const campo = document.getElementById(botao.dataset.mostrarSenha);
            if (campo) exibir(botao, campo, false);
        });
    });

    // ── Regras da senha ao vivo ─────────────────────────────────────────────
    // As mesmas do servidor (Password::defaults em AppServiceProvider: min(10)->letters()->numbers()):
    // o Laravel conta caracteres (mb_strlen) e aceita letra e numero Unicode (\pL, \pN).
    const regras = {
        tamanho: (valor) => [...valor].length >= 10,
        mistura: (valor) => /\p{L}/u.test(valor) && /\p{N}/u.test(valor),
    };

    document.querySelectorAll('[data-regras-senha]').forEach((lista) => {
        const campo = document.getElementById(lista.dataset.regrasSenha);
        if (!campo) return;
        const conferir = () => {
            lista.querySelectorAll('[data-regra]').forEach((item) => {
                const regra = regras[item.dataset.regra];
                if (!regra) return;
                const cumprida = regra(campo.value);
                if (item.classList.contains('ok') === cumprida && item.dataset.conferida) return;
                item.dataset.conferida = '1';
                item.classList.toggle('ok', cumprida);
                // O verde nao chega a quem usa leitor de tela: a lista e aria-live e ganha o texto.
                let aviso = item.querySelector('.visually-hidden');
                if (!aviso) {
                    aviso = document.createElement('span');
                    aviso.className = 'visually-hidden';
                    item.appendChild(aviso);
                }
                aviso.textContent = cumprida ? ' (cumprida)' : '';
            });
        };
        campo.addEventListener('input', conferir);
        conferir();
    });
})();
