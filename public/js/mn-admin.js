/**
 * JS proprio do sistema — espelha o papel do public/css/mn-admin.css: carregado
 * com asset() nos dois layouts, fora do Vite (o layout admin usa os assets
 * pre-compilados do Duralux, nao entries de build).
 *
 * ── Loading padronizado de submit ──────────────────────────────────────────
 *
 * Um unico listener delegado no documento: ao submeter qualquer formulario, o
 * botao que disparou o envio troca o rotulo por um spinner e trava. Resolve dois
 * problemas de uma vez — o usuario deixa de achar que "nao clicou" em operacoes
 * que demoram (upload de imagem sobe para o R2, duas viagens de rede) e o duplo
 * clique para de gerar registro duplicado.
 *
 * Usa `.spinner-border` do Bootstrap, ja carregado nos dois layouts — sem CSS novo.
 *
 * Para desligar num formulario especifico: `<form data-sem-loading>`.
 * Para trocar o texto: `<button data-texto-carregando="Enviando...">`.
 *
 * ── Submeter ao mudar ──────────────────────────────────────────────────────
 *
 * `<select data-submeter-ao-mudar>` envia o proprio formulario quando o valor
 * muda (filtro de ano, seletor de data). Substitui o `onchange="..."` inline,
 * que a CSP com nonce bloqueia (ADR-0023): handler em atributo nao tem como
 * carregar nonce.
 *
 * ── Chamadas AJAX (window.MN) ──────────────────────────────────────────────
 *
 * As chamadas `fetch` ao proprio servidor usam dois helpers (GuardaBot fase B):
 *
 * - `MN.cabecalhosAjax({...})` devolve os cabecalhos da chamada mais o dos
 *   sinais do navegador, quando o script do GuardaBot esta na pagina
 *   (`<x-guarda-bot::sinais />`, no layout logado). Sem ele, devolve os mesmos.
 * - `MN.pedirConfirmacaoSeNecessario(resposta)`: trata as respostas em que a
 *   tela nao tem mais o que fazer e devolve true para quem chamou parar ali
 *   (sem tentar de novo); qualquer outra resposta devolve false.
 *   - 423: o servidor pedindo "confirme que e voce" (`{message, confirmar_url}`).
 *     Leva a pessoa para a tela — so endereco da propria origem.
 *   - 401: a sessao acabou (conta suspensa ou desativada, ou login vencido).
 *     Recarrega a pagina: o servidor manda para o login.
 *   - 403 com o cabecalho `X-Troca-Senha`: a senha precisa ser trocada (ADR-0034;
 *     pedido do Admin ou prazo vencido). Leva a tela de troca (`trocar_url`, so
 *     da propria origem); sem endereco legivel, recarrega e a barreira leva.
 *   - 403 com o cabecalho `X-Computador-Autorizado`: este navegador nao esta
 *     autorizado para a pessoa (ADR-0037; revogado, prazo mudado ou vencido). Leva
 *     a tela de pedido (`computador_url`, so da propria origem); sem endereco
 *     legivel, recarrega e a barreira leva.
 *
 * ── Download automatico ────────────────────────────────────────────────────
 *
 * Modo "a cada download" da exportacao: depois de confirmar o codigo, a pessoa
 * volta para a tela de onde pediu o arquivo com `<meta name="download-automatico">`
 * (os dois layouts, so na resposta com o flash). O arquivo e pedido uma vez, so
 * da propria origem, e a tela continua aberta (a resposta e um anexo). Voltar
 * pelo historico nao baixa de novo: a passagem e de uso unico. Se nao comecar,
 * o flash tem o botao "Baixar o arquivo" (sem JS, so ele). Quando o download
 * comeca sozinho, o botao (`[data-download-automatico-botao]`) vira o aviso de
 * que comecou: clicar nele pediria outro codigo, porque a passagem ja foi usada.
 */

(function () {
    'use strict';

    const SELETOR_SUBMIT = 'button[type="submit"], input[type="submit"], button:not([type])';

    // Guarda os nos originais do botao (nao o HTML como texto): restaurar por
    // innerHTML reinjetaria markup e perderia os listeners dos filhos, alem de
    // transformar um data-attribute qualquer em vetor de XSS.
    const conteudoOriginal = new WeakMap();

    function textoDeCarregando(botao) {
        return botao.dataset.textoCarregando || 'Salvando...';
    }

    function acender(botao) {
        if (!botao || botao.dataset.carregando === 'true') {
            return;
        }

        botao.dataset.carregando = 'true';

        if (botao.tagName === 'INPUT') {
            conteudoOriginal.set(botao, botao.value);
            botao.value = textoDeCarregando(botao);
        } else {
            conteudoOriginal.set(botao, [...botao.childNodes]);

            const spinner = document.createElement('span');
            spinner.className = 'spinner-border spinner-border-sm me-2';
            spinner.setAttribute('role', 'status');
            spinner.setAttribute('aria-hidden', 'true');

            botao.replaceChildren(spinner, document.createTextNode(textoDeCarregando(botao)));
        }

        botao.setAttribute('aria-busy', 'true');

        // Desabilitar so no proximo tick: o par name/value de um botao de submit e
        // serializado DEPOIS deste evento, e um botao ja desabilitado nao entra no
        // payload — perderia silenciosamente a acao escolhida em forms com mais de
        // um botao.
        setTimeout(() => {
            botao.disabled = true;
        }, 0);
    }

    function apagar(botao) {
        if (!botao || botao.dataset.carregando !== 'true') {
            return;
        }

        const original = conteudoOriginal.get(botao);

        if (botao.tagName === 'INPUT') {
            if (typeof original === 'string') {
                botao.value = original;
            }
        } else if (Array.isArray(original)) {
            botao.replaceChildren(...original);
        }

        conteudoOriginal.delete(botao);
        botao.disabled = false;
        botao.removeAttribute('aria-busy');
        delete botao.dataset.carregando;
    }

    document.addEventListener('submit', (evento) => {
        const form = evento.target;

        if (!(form instanceof HTMLFormElement) || form.hasAttribute('data-sem-loading')) {
            return;
        }

        // Depois de TODOS os listeners (os do proprio form e os do document, como a
        // "Confirme que e voce" sobre o formulario — ADR-0038): um submit barrado (o
        // `data-confirm` do SweetAlert, que cancela para perguntar antes) nao pode
        // acender o spinner — a confirmacao dispara outro submit.
        setTimeout(() => {
            if (!evento.defaultPrevented) {
                acender(evento.submitter || form.querySelector(SELETOR_SUBMIT));
            }
        }, 0);
    });

    // `submit()`, nao `requestSubmit()`: e o que o `onchange` inline fazia — sem
    // validacao HTML5 nem loading de botao (esses campos navegam, nao gravam).
    document.addEventListener('change', (evento) => {
        const campo = evento.target;

        if (!(campo instanceof Element) || !campo.hasAttribute('data-submeter-ao-mudar') || !campo.form) {
            return;
        }

        campo.form.submit();
    });

    // Link que so dispara uma acao do tema (abrir submenu, recolher/expandir o menu, abrir o
    // menu no celular): o link e `href="#"` com `role="button"` (a CSP com nonce bloqueia
    // `javascript:void(0)` — ADR-0023) e o tema reage ao clique sem cancela-lo; sem isto o `#`
    // vai para a URL e a pagina pula para o topo.
    document.addEventListener('click', (evento) => {
        const alvo = evento.target instanceof Element ? evento.target : null;

        if (alvo && alvo.closest('.nxl-hasmenu > a.nxl-link[href="#"], a[href="#"][role="button"]')) {
            evento.preventDefault();
        }

        // O tema abre/fecha o submenu so pela classe `nxl-trigger` do <li> (o handler dele roda
        // antes deste, no proprio item): o `aria-expanded` acompanha, para o leitor de tela.
        if (alvo && alvo.closest('.nxl-hasmenu > a.nxl-link')) {
            document.querySelectorAll('.nxl-hasmenu > a.nxl-link[aria-expanded]').forEach((link) => {
                const item = link.parentElement;
                link.setAttribute('aria-expanded', item && item.classList.contains('nxl-trigger') ? 'true' : 'false');
            });
        }
    });

    // `role="button"` promete o Espaco, que um link nao atende sozinho (a pagina rolava).
    document.addEventListener('keydown', (evento) => {
        const alvo = evento.target instanceof Element ? evento.target : null;

        if (evento.key === ' ' && alvo && alvo.matches('a[href="#"][role="button"]')) {
            evento.preventDefault();
            alvo.click();
        }
    });

    // Voltar pelo historico devolve a pagina do cache do navegador com o botao ainda
    // travado; sem isto, o formulario fica inutilizavel ate um F5.
    window.addEventListener('pageshow', (evento) => {
        if (!evento.persisted) {
            return;
        }

        document.querySelectorAll('[data-carregando="true"]').forEach(apagar);
    });

    // ── Chamadas AJAX ─────────────────────────────────────────────────────────

    // `window.GuardaBot` e lido a cada chamada, nunca guardado: o script dos sinais
    // tem `defer` e so existe depois do parse da pagina.
    function cabecalhosAjax(cabecalhos) {
        const resultado = Object.assign({}, cabecalhos || {});

        try {
            const guardaBot = window.GuardaBot;

            if (guardaBot && typeof guardaBot.carga === 'function' && typeof guardaBot.cabecalho === 'string' && guardaBot.cabecalho !== '') {
                const carga = guardaBot.carga();

                if (typeof carga === 'string' && carga !== '') {
                    resultado[guardaBot.cabecalho] = carga;
                }
            }
        } catch (erro) {
            // Sem a carga a chamada segue; o servidor ve a falta.
        }

        return resultado;
    }

    // URL invalida conta como de fora.
    function daMesmaOrigem(destino) {
        try {
            return new URL(destino, window.location.href).origin === window.location.origin;
        } catch (erro) {
            return false;
        }
    }

    // `clone()`: o corpo continua legivel para quem chamou. O destino vem da resposta e
    // so e seguido se for da propria origem.
    function pedirConfirmacaoSeNecessario(resposta) {
        if (!resposta) {
            return false;
        }

        // Sessao encerrada pelo servidor: insistir na chamada so repete o 401.
        if (resposta.status === 401) {
            window.location.reload();

            return true;
        }

        // Computador nao autorizado (ADR-0037) e troca de senha obrigatoria: o cabecalho separa
        // cada 403 de uma permissao negada; o corpo traz para onde levar a pessoa.
        const barreira = resposta.status === 403 && resposta.headers
            ? (resposta.headers.get('X-Computador-Autorizado') === '1' ? 'computador_url'
                : (resposta.headers.get('X-Troca-Senha') === '1' ? 'trocar_url' : null))
            : null;

        if (barreira !== null) {
            resposta.clone().json().then((dados) => {
                const destino = dados && dados[barreira];

                if (typeof destino === 'string' && destino !== '' && daMesmaOrigem(destino)) {
                    window.location.assign(destino);
                } else {
                    window.location.reload();
                }
            }).catch(() => {
                window.location.reload();
            });

            return true;
        }

        if (resposta.status !== 423) {
            return false;
        }

        resposta.clone().json().then((dados) => {
            const destino = dados && dados.confirmar_url;

            if (typeof destino === 'string' && destino !== '' && daMesmaOrigem(destino)) {
                window.location.assign(destino);
            }
        }).catch(() => {
            // Corpo ilegivel: sem destino confiavel, a pessoa fica onde esta.
        });

        return true;
    }

    // ── Sino: o que espera a pessoa (ADR-0037 e ADR-0040) ─────────────────────

    // So existe para quem decide alguma coisa (partials/sino). A cada 15 s, com a aba visivel,
    // consulta as pendencias. Os descontos (so links) sao trocados na hora pelo trecho que o servidor
    // devolve; os computadores tem formularios, entao a lista so muda recarregando: aparece "Ha
    // pedidos novos — atualizar".
    //
    // Consulta de fundo: (1) so com alguem mexendo na pagina nos ultimos 15 min — senao a propria
    // consulta manteria a sessao viva para sempre num computador sem ninguem, furando a expiracao
    // por inatividade; (2) nunca tira a pessoa da pagina: a barreira (401 sessao encerrada, 403 sem
    // acesso, 423 confirmacao exigida) so para o sino. Erro de passagem (502 de um deploy, 429) nao o
    // para: o pedido de desconto vence em 15 minutos e o sino e o unico aviso.
    (function sinoDePendencias() {
        const sino = document.querySelector('[data-sino]');

        if (!sino || typeof window.fetch !== 'function') {
            return;
        }

        const url = sino.dataset.url || '';
        const contador = sino.querySelector('[data-sino-contador]');
        const resumo = sino.querySelector('[data-sino-resumo]');
        const botao = sino.querySelector('[data-bs-toggle="dropdown"]');
        const descontos = sino.querySelector('[data-sino-descontos-itens]');
        const computadores = sino.querySelector('[data-sino-computadores]');
        const novos = sino.querySelector('[data-sino-novos]');
        const computadoresNaPagina = parseInt((computadores && computadores.dataset.total) || '0', 10);
        const OCIOSO_MS = 15 * 60 * 1000;
        let ultimaInteracao = Date.now();
        let temporizador = null;

        ['pointerdown', 'pointermove', 'keydown', 'wheel', 'touchstart'].forEach((tipo) => {
            document.addEventListener(tipo, () => { ultimaInteracao = Date.now(); }, { capture: true, passive: true });
        });

        function mostrar(dados) {
            const total = dados.total;

            if (contador) {
                contador.textContent = String(total);
                contador.hidden = total === 0;
            }
            if (resumo) {
                resumo.textContent = total + ' esperando';
            }
            if (botao) {
                botao.setAttribute('aria-label', 'Pedidos esperando você: ' + total);
            }
            // Com o foco num dos links, trocar o trecho jogaria a pessoa para o comeco da pagina:
            // fica para a proxima volta. O HTML vem do Blade, ja escapado.
            if (descontos && typeof dados.descontos_html === 'string' && !descontos.contains(document.activeElement)) {
                descontos.innerHTML = dados.descontos_html;
            }
            if (novos && typeof dados.computadores === 'number') {
                novos.hidden = dados.computadores <= computadoresNaPagina;
            }
        }

        function consultar() {
            if (document.visibilityState !== 'visible' || url === '' || Date.now() - ultimaInteracao > OCIOSO_MS) {
                return;
            }

            fetch(url, { headers: cabecalhosAjax({ Accept: 'application/json' }), credentials: 'same-origin' })
                .then((resposta) => {
                    if ([401, 403, 423].includes(resposta.status)) {
                        window.clearInterval(temporizador);
                    }
                    if (!resposta.ok) {
                        return null;
                    }

                    return resposta.json();
                })
                .then((dados) => {
                    if (dados && typeof dados.total === 'number') {
                        mostrar(dados);
                    }
                })
                .catch(() => {
                    // Sem conexao por um instante: tenta na proxima volta.
                });
        }

        temporizador = window.setInterval(consultar, 15000);
    })();

    // ── Download automatico ───────────────────────────────────────────────────

    // O script vem no fim do <body>: o <head> ja existe. A meta sai do documento ao
    // ser lida, entao nada mais na pagina a dispara de novo.
    (function baixarAutomaticamente() {
        const meta = document.querySelector('meta[name="download-automatico"]');

        if (!meta) {
            return;
        }

        const destino = meta.getAttribute('content') || '';
        meta.remove();

        let navegacao = null;

        try {
            navegacao = performance.getEntriesByType('navigation')[0] || null;
        } catch (erro) {
            // Navegador sem a API: segue como navegacao nova.
        }

        // Pagina reaberta pelo Voltar/Avancar (copia do navegador): o download ja foi.
        if (navegacao && navegacao.type === 'back_forward') {
            return;
        }

        if (destino !== '' && daMesmaOrigem(destino)) {
            window.location.assign(destino);

            document.querySelectorAll('[data-download-automatico-botao]').forEach(function (bloco) {
                const aviso = document.createElement('p');
                aviso.className = 'mb-0';
                aviso.setAttribute('data-download-comecou', '');
                aviso.textContent = 'O download começou. Confira a pasta de downloads.';
                bloco.replaceChildren(aviso);
            });
        }
    })();

    window.MN = Object.assign(window.MN || {}, {
        cabecalhosAjax: cabecalhosAjax,
        pedirConfirmacaoSeNecessario: pedirConfirmacaoSeNecessario,
    });
})();
