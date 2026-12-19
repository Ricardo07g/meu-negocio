// Tela da auditoria (`[data-auditoria]`): carregar mais por JSON (botao e rolagem), painel de
// detalhe da acao e busca de pessoas. Melhoria progressiva: sem este arquivo a tela funciona
// (links GET e <details>). CSP com nonce (ADR-0023): nada inline — so listeners daqui.
//
// HTML montado aqui: so clones de nos que o servidor ja renderizou (escapados pelo Blade), o
// `html` do bloco JSON da propria rota e texto via textContent. Nunca innerHTML com texto de
// atributo ou de quem digita.
//
// O Bootstrap JS do layout e o 5.0.2 (o CSS e o 5.3): as gavetas responsivas
// (`offcanvas-lg`/`offcanvas-xxl`) nao sabem que viraram coluna quando a janela alarga — ver
// `ligarGavetas`.

const LARGA = '(min-width: 992px)'; // a coluna Resumo deixa de ser gaveta
const COM_PAINEL = '(min-width: 1400px)'; // o painel de detalhe vira a terceira coluna

const raiz = document.querySelector('[data-auditoria]');
if (raiz) {
    raiz.classList.add('aud-js');
    ligarCarregarMais(raiz);
    ligarPainel(raiz);
    ligarBuscaDePessoas(raiz);
    ligarGavetas(raiz);
}

// ── Carregar mais ────────────────────────────────────────────────────────────

/**
 * "Carregar mais" busca o proximo bloco (o mesmo endereco do link, em JSON) e emenda os itens
 * no fim da lista. O rodape dispara sozinho quando chega perto (IntersectionObserver); o botao
 * continua para quem prefere clicar ou usa teclado. Falha nao apaga nada: oferece tentar de novo
 * — ou, com a sessao vencida (401/419), recarregar a pagina, porque tentar de novo nao adianta.
 */
function ligarCarregarMais(raiz) {
    const lista = raiz.querySelector('[data-lista-auditoria]');
    const rodape = raiz.querySelector('[data-rodape-lista]');
    if (!lista || !rodape || !rodape.querySelector('[data-carregar-mais]')) return;

    const rolagem = raiz.querySelector('.aud-rolagem');
    const larga = window.matchMedia(LARGA);
    const fim = rodape.querySelector('[data-fim-lista]');
    const carregandoEl = criarCarregando();
    const falhaEl = criarFalha(() => carregar(true));
    const expiradaEl = criarSessaoExpirada();
    rodape.append(carregandoEl, falhaEl, expiradaEl);

    let carregando = false;
    let falhou = false;
    let observador = null;

    const botao = () => rodape.querySelector('[data-carregar-mais]');

    rodape.addEventListener('click', (evento) => {
        if (!evento.target.closest('[data-carregar-mais]')) return;
        // Ctrl/Cmd/Shift/Alt + clique (ou outro botao) e do navegador: abrir o bloco em outra aba.
        if (evento.button !== 0 || evento.ctrlKey || evento.metaKey || evento.shiftKey || evento.altKey) return;
        evento.preventDefault();
        carregar(true);
    });

    async function carregar(peloUsuario) {
        const link = botao();
        if (!link || carregando) return;

        carregando = true;
        let encaminhado = false;
        mostrar('carregando');

        try {
            // Cabecalhos e respostas 401/423 do GuardaBot pelo helper global (mn-admin.js), quando
            // ele esta na pagina: 401 recarrega (o servidor manda ao login) e 423 leva a pessoa a
            // confirmar a identidade — a tela para ali, sem "Tentar de novo".
            const cabecalhos = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
            const resposta = await fetch(link.href, {
                headers: window.MN?.cabecalhosAjax ? window.MN.cabecalhosAjax(cabecalhos) : cabecalhos,
                credentials: 'same-origin',
            });
            if (window.MN?.pedirConfirmacaoSeNecessario?.(resposta)) {
                encaminhado = true;
                return;
            }
            if (resposta.status === 401 || resposta.status === 419) throw new SessaoExpirada();
            if (!resposta.ok) throw new Error(`HTTP ${resposta.status}`);

            const bloco = await resposta.json();
            if (typeof bloco?.html !== 'string') throw new Error('bloco sem html');

            // `proxima` nulo e o fim; preenchido mas recusado (outra origem, malformado) e falha
            // — nunca "fim", que esconderia o resto do periodo. Confere ANTES de emendar, para o
            // "Tentar de novo" nao repetir o bloco.
            const proxima = bloco.proxima == null ? null : mesmaOrigem(bloco.proxima);
            if (bloco.proxima != null && !proxima) throw new Error('proxima recusada');

            const novos = emendar(lista, bloco.html);
            falhou = false;

            if (proxima) {
                link.href = proxima;
                mostrar('pronto');
            } else {
                link.remove();
                mostrar('fim');
            }

            // Quem clicou continua de onde parou: o foco vai para a primeira acao nova.
            if (peloUsuario) novos[0]?.querySelector('summary')?.focus({ preventScroll: true });
        } catch (erro) {
            falhou = true;
            const expirou = erro instanceof SessaoExpirada;
            mostrar(expirou ? 'expirada' : 'falha');
            if (peloUsuario) (expirou ? expiradaEl.querySelector('a') : falhaEl.querySelector('button'))?.focus({ preventScroll: true });
        } finally {
            carregando = false;
        }

        // Recarregando ou indo confirmar a identidade: nada mais a observar nesta pagina.
        if (encaminhado) return;

        // Reobservar dispara de novo se o rodape ainda estiver perto (bloco curto).
        if (!falhou) observar();
    }

    function mostrar(estado) {
        const link = botao();
        if (link) link.hidden = estado !== 'pronto';
        carregandoEl.hidden = estado !== 'carregando';
        falhaEl.hidden = estado !== 'falha';
        expiradaEl.hidden = estado !== 'expirada';
        if (fim) fim.hidden = estado !== 'fim';
        if (estado === 'fim' || estado === 'expirada') observador?.disconnect();
    }

    // Na tela larga a lista rola dentro do proprio cartao: o observador olha para ele. No
    // celular a pagina inteira rola, e o observador olha para a janela.
    function observar() {
        observador?.disconnect();
        if (!('IntersectionObserver' in window) || !botao()) return;

        const raizDaRolagem = larga.matches && rolagem && getComputedStyle(rolagem).overflowY !== 'visible' ? rolagem : null;
        observador = new IntersectionObserver((entradas) => {
            if (!falhou && entradas.some((entrada) => entrada.isIntersecting)) carregar(false);
        }, { root: raizDaRolagem, rootMargin: '300px 0px' });
        observador.observe(rodape);
    }

    larga.addEventListener('change', observar);
    observar();
}

/** A sessao venceu (401 sem login, 419 token expirado): so recarregar resolve. */
class SessaoExpirada extends Error {}

/** Emenda o bloco no fim da lista e devolve as acoes novas. */
function emendar(lista, html) {
    const molde = document.createElement('template');
    molde.innerHTML = html; // html do bloco JSON da propria rota (o Blade ja escapou)
    const bloco = molde.content;

    // Cada bloco abre com o cabecalho do seu primeiro grupo (hora ou dia); se a lista ja
    // termina nesse grupo, o cabecalho repetido sai.
    const primeiroGrupo = bloco.querySelector('.aud-grupo');
    const grupos = lista.querySelectorAll('.aud-grupo');
    const ultimoGrupo = grupos[grupos.length - 1];
    if (primeiroGrupo && ultimoGrupo && primeiroGrupo.dataset.grupo === ultimoGrupo.dataset.grupo) primeiroGrupo.remove();

    const novos = [...bloco.querySelectorAll('.aud-item')];
    lista.append(bloco);

    return novos;
}

/** So segue enderecos da propria origem (o `proxima` vem da mesma rota). */
function mesmaOrigem(endereco) {
    if (typeof endereco !== 'string' || endereco === '') return null;

    try {
        const url = new URL(endereco, window.location.href);

        return url.origin === window.location.origin ? url.href : null;
    } catch {
        return null;
    }
}

function criarCarregando() {
    const el = document.createElement('p');
    el.className = 'aud-carregando';
    el.setAttribute('role', 'status');
    el.hidden = true;

    const girando = document.createElement('span');
    girando.className = 'aud-girando';
    girando.setAttribute('aria-hidden', 'true');
    el.append(girando, 'Carregando as próximas ações…');

    return el;
}

function criarFalha(tentarDeNovo) {
    const el = document.createElement('div');
    el.className = 'aud-falha';
    el.setAttribute('role', 'alert');
    el.hidden = true;

    const texto = document.createElement('span');
    texto.textContent = 'Não deu para carregar as próximas ações. O que já apareceu continua aqui.';

    const botao = document.createElement('button');
    botao.type = 'button';
    botao.className = 'btn btn-sm btn-light';
    botao.textContent = 'Tentar de novo';
    botao.addEventListener('click', tentarDeNovo);

    el.append(texto, botao);

    return el;
}

function criarSessaoExpirada() {
    const el = document.createElement('div');
    el.className = 'aud-falha';
    el.setAttribute('role', 'alert');
    el.dataset.sessaoExpirada = '';
    el.hidden = true;

    const texto = document.createElement('span');
    texto.textContent = 'Sua sessão expirou — recarregue a página.';

    const link = document.createElement('a');
    link.href = window.location.href;
    link.className = 'btn btn-sm btn-light';
    link.textContent = 'Recarregar a página';

    el.append(texto, link);

    return el;
}

// ── Painel de detalhe ────────────────────────────────────────────────────────

/**
 * Clicar (ou Enter) numa acao mostra o detalhe dela no painel em vez de abrir o <details> na
 * propria linha. Na tela larga o painel e a terceira coluna e a primeira acao ja comeca
 * escolhida; abaixo disso ele e uma gaveta pela direita.
 *
 * Na coluna o foco fica na lista, entao quem usa leitor de tela nao "ve" o painel mudar: a
 * regiao `aria-live` anuncia "Detalhe: <frase>" e o <summary> escolhido leva `aria-current`.
 * Na gaveta nao precisa — o foco entra nela, rotulada pelo titulo.
 */
function ligarPainel(raiz) {
    const painel = raiz.querySelector('#aud-painel');
    const conteudo = painel?.querySelector('[data-painel-conteudo]');
    const lista = raiz.querySelector('[data-lista-auditoria]');
    if (!painel || !conteudo || !lista) return;

    const comColuna = window.matchMedia(COM_PAINEL);
    let escolhida = null;

    const anuncio = document.createElement('p');
    anuncio.className = 'visually-hidden';
    anuncio.setAttribute('aria-live', 'polite');
    anuncio.dataset.painelAnuncio = '';
    raiz.append(anuncio);
    // O 5.0.2 termina de fechar (`visibility: hidden` em linha) depois da animacao, mesmo que a
    // gaveta tenha sido reaberta no meio dela: abrir enquanto fecha a deixaria invisivel. Quem
    // escolhe outra acao nesse intervalo espera o `hidden`.
    let fechando = false;
    painel.addEventListener('hide.bs.offcanvas', () => { fechando = true; });

    // Delegado na lista: vale tambem para as acoes que chegam pelo "Carregar mais". Enter num
    // <summary> vira um click, entao o teclado passa por aqui tambem.
    lista.addEventListener('click', (evento) => {
        const resumo = evento.target.closest('summary');
        const item = resumo?.closest('.aud-item');
        if (!item || resumo.parentElement?.parentElement !== item) return;

        evento.preventDefault();
        escolher(item);
        if (comColuna.matches) anuncio.textContent = `Detalhe: ${fraseDa(item)}`;
        else abrirGaveta(item);
    });

    // A gaveta fechou (botao, Esc ou veu): o foco volta para a acao escolhida.
    painel.addEventListener('hidden.bs.offcanvas', () => {
        fechando = false;
        if (!comColuna.matches) escolhida?.querySelector('summary')?.focus({ preventScroll: true });
    });

    comColuna.addEventListener('change', () => {
        if (comColuna.matches && !escolhida) escolherPrimeira();
    });
    if (comColuna.matches) escolherPrimeira();

    function escolherPrimeira() {
        const primeira = lista.querySelector('.aud-item');
        if (primeira) escolher(primeira);
    }

    function escolher(item) {
        if (escolhida) {
            escolhida.classList.remove('aud-item-escolhida');
            escolhida.removeAttribute('aria-current');
            escolhida.querySelector('summary')?.removeAttribute('aria-current');
        }
        escolhida = item;
        item.classList.add('aud-item-escolhida');
        item.setAttribute('aria-current', 'true');
        item.querySelector('summary')?.setAttribute('aria-current', 'true');

        conteudo.replaceChildren(montarDetalhe(item));
        conteudo.scrollTop = 0; // coluna: o cartao rola por dentro
        const corpo = painel.querySelector('.offcanvas-body');
        if (corpo) corpo.scrollTop = 0; // gaveta: o corpo dela rola
    }

    function abrirGaveta(item) {
        const Offcanvas = window.bootstrap?.Offcanvas;
        if (!Offcanvas) {
            // Sem o Bootstrap, o detalhe abre na propria linha, como sem JS.
            item.querySelector('details').open = true;
            return;
        }

        const abrir = () => Offcanvas.getOrCreateInstance(painel).show();
        if (fechando) painel.addEventListener('hidden.bs.offcanvas', abrir, { once: true });
        else abrir();
    }
}

/** Cabecalho (quem, quando, a frase e os selos) + o detalhe ja renderizado da linha. */
function montarDetalhe(item) {
    const resumo = item.querySelector('summary');
    const fragmento = document.createDocumentFragment();

    const cabecalho = document.createElement('div');
    cabecalho.className = 'aud-painel-cab';

    const quem = document.createElement('div');
    quem.className = 'aud-painel-quem';
    const avatar = resumo.querySelector('.aud-avatar');
    if (avatar) quem.append(avatar.cloneNode(true));

    const meta = resumo.querySelector('.aud-meta-linha')?.cloneNode(true);
    if (meta) {
        meta.querySelector('.d-md-none')?.remove(); // a hora que so aparece na linha do celular
        const nome = meta.querySelector('.aud-quem');
        const quando = horaDa(resumo);
        if (nome && quando) nome.after(` · ${quando}`);
        quem.append(meta);
    }
    cabecalho.append(quem);

    // h6: abaixo do h5 da gaveta ("Detalhe da acao") e do da linha do tempo.
    const frase = document.createElement('h6');
    frase.className = 'aud-painel-frase';
    frase.textContent = fraseDa(item);
    cabecalho.append(frase);

    const selos = resumo.querySelector('.aud-alertas');
    if (selos) {
        const copia = selos.cloneNode(true);
        copia.className = 'aud-painel-selos';
        cabecalho.append(copia);
    }

    fragmento.append(cabecalho);

    const detalhe = item.querySelector('.aud-detalhe');
    if (detalhe) fragmento.append(detalhe.cloneNode(true));

    return fragmento;
}

function fraseDa(item) {
    return item.querySelector('summary .aud-frase')?.textContent.trim() ?? '';
}

/** "18/12 10:42" num periodo, "10:42" num dia. */
function horaDa(resumo) {
    const el = resumo.querySelector('.aud-hora');
    if (!el) return '';

    const data = el.querySelector('.aud-hora-data')?.textContent.trim();
    const hora = [...el.childNodes]
        .filter((no) => no.nodeType === Node.TEXT_NODE)
        .map((no) => no.textContent)
        .join('')
        .trim();

    return data ? `${data} ${hora}` : hora;
}

// ── Busca de pessoas ─────────────────────────────────────────────────────────

/** Filtra a lista de pessoas da coluna pelo nome, sem acento nem caixa. */
function ligarBuscaDePessoas(raiz) {
    const campo = raiz.querySelector('[data-busca-pessoa]');
    if (!campo) return;

    const pessoas = [...raiz.querySelectorAll('[data-pessoa-nome]')]
        .map((el) => ({ el, nome: normalizar(el.dataset.pessoaNome) }));
    const todas = raiz.querySelector('[data-pessoa-todas]');
    const vazia = raiz.querySelector('[data-busca-vazia]');

    campo.addEventListener('input', () => {
        const termo = normalizar(campo.value.trim());
        let alguma = false;

        for (const pessoa of pessoas) {
            const casa = termo === '' || pessoa.nome.includes(termo);
            pessoa.el.hidden = !casa;
            alguma ||= casa;
        }

        if (todas) todas.hidden = termo !== '';
        if (vazia) vazia.hidden = alguma;
    });
}

function normalizar(texto) {
    return String(texto ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
}

// ── Gavetas que viram coluna ─────────────────────────────────────────────────

/**
 * O Resumo e gaveta abaixo de 992px e o painel abaixo de 1400px. O Bootstrap 5.0.2 nao reage
 * ao redimensionar: alargar a janela com a gaveta aberta deixaria o veu na tela toda, a pagina
 * travada (overflow hidden), o foco preso e `aria-modal`; e todo fechamento deixa
 * `aria-hidden="true"` e `visibility: hidden` em linha — num elemento que depois vira uma
 * coluna visivel. Ao virar coluna: fecha a gaveta aberta e limpa o que sobrou.
 */
function ligarGavetas(raiz) {
    const gavetas = [
        { el: raiz.querySelector('#aud-resumo'), coluna: window.matchMedia(LARGA) },
        { el: raiz.querySelector('#aud-painel'), coluna: window.matchMedia(COM_PAINEL) },
    ].filter((gaveta) => gaveta.el);

    for (const gaveta of gavetas) {
        gaveta.coluna.addEventListener('change', () => {
            if (!gaveta.coluna.matches) return;

            const instancia = window.bootstrap?.Offcanvas?.getInstance(gaveta.el);
            if (instancia && gaveta.el.classList.contains('show')) {
                instancia.hide(); // tira o foco preso e agenda o veu e a rolagem; limpa no `hidden`
                window.setTimeout(() => limpar(gaveta), 700); // se o `hidden` nao vier
            } else {
                limpar(gaveta);
            }
        });

        gaveta.el.addEventListener('hidden.bs.offcanvas', () => limpar(gaveta));
    }

    function limpar(gaveta) {
        if (!gaveta.coluna.matches) return;

        const el = gaveta.el;
        el.classList.remove('show');
        el.removeAttribute('aria-hidden');
        el.removeAttribute('aria-modal');
        el.removeAttribute('role');
        el.style.removeProperty('visibility');

        // Veu e trava de rolagem so saem se nenhuma outra gaveta ou modal segue aberta.
        if (document.querySelector('.modal.show, .offcanvas.show, .offcanvas-lg.show, .offcanvas-xxl.show')) return;
        raiz.querySelectorAll('.modal-backdrop').forEach((veu) => veu.remove());
        if (document.body.style.overflow === 'hidden') {
            document.body.style.removeProperty('overflow');
            document.body.style.removeProperty('padding-right');
        }
    }
}
