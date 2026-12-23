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
})();
