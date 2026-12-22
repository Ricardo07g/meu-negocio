/**
 * Gerenciador de imagens do Produto (galeria).
 *
 * Funciona em dois modos:
 *  - criacao: uploads vao para o staging (tmp/{token}); os caminhos ficam em
 *    inputs ocultos `arquivos_rascunho[]` (na ordem) e o servidor move ao salvar.
 *  - edicao: uploads vao direto para o produto; excluir/reordenar chamam a API.
 *
 * A primeira imagem e sempre a capa.
 */

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

// Helpers de AJAX do public/js/mn-admin.js (window.MN, carregado antes no layout): cabecalho
// dos sinais do GuardaBot e os desvios do servidor (confirmar a identidade, trocar a senha,
// sessao encerrada). Sem eles, segue.
const cabecalhosAjax = (cabecalhos) => (window.MN?.cabecalhosAjax ? window.MN.cabecalhosAjax(cabecalhos) : cabecalhos);
const pediuConfirmacao = (res) => Boolean(window.MN?.pedirConfirmacaoSeNecessario?.(res));

// O helper ja leva a pessoa (423: confirmar a identidade; 403 com X-Troca-Senha: trocar a senha;
// 403 com X-Computador-Autorizado: pedir a autorizacao do computador) ou recarrega a pagina (401).
// A mensagem so diz para onde — a de identidade e so do 423.
const textoDoDesvio = (res) => {
    if (res.status === 423) return 'Confirme sua identidade para continuar.';
    if (res.status === 403 && res.headers.get('X-Computador-Autorizado') === '1') return 'Este computador precisa de autorização. Abrindo a tela de pedido…';
    if (res.status === 403) return 'Sua senha precisa ser trocada. Abrindo a tela de troca…';
    return 'Sua sessão terminou. Recarregando a página…';
};

async function requisitar(method, url, { form, json } = {}) {
    const headers = {
        'X-CSRF-TOKEN': csrf(),
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
    };
    let body = form;
    if (json) {
        headers['Content-Type'] = 'application/json';
        body = JSON.stringify(json);
    }

    const res = await fetch(url, { method, headers: cabecalhosAjax(headers), body });
    // Desvio do helper: a operacao nao aconteceu e a tela diz para onde a pessoa vai. Marcado,
    // para quem envia uma fila parar ali (a pagina ja esta saindo).
    if (pediuConfirmacao(res)) {
        const desvio = new Error(textoDoDesvio(res));
        desvio.desvio = true;
        throw desvio;
    }
    if (!res.ok) {
        let msg = 'Não foi possível concluir a operação.';
        try {
            const dados = await res.json();
            msg = dados.erro || dados.message || msg;
        } catch (e) { /* resposta sem corpo JSON */ }
        throw new Error(msg);
    }
    return res.status === 204 ? {} : res.json();
}

function initGaleria(raiz) {
    const cfgEl = raiz.querySelector('[data-galeria-config]');
    if (!cfgEl) return;

    const cfg = JSON.parse(cfgEl.textContent);
    const grid = raiz.querySelector('[data-galeria-grid]');
    const boxErro = raiz.querySelector('[data-galeria-erro]');
    const boxHidden = raiz.querySelector('[data-galeria-hidden]');
    const ehCriacao = cfg.modo === 'criacao';

    // Estado: cada item { chave, id?, caminho?, url, thumb_url }
    let seq = 0;
    const itens = (cfg.itens || []).map((i) => ({ chave: `s${seq++}`, ...i }));

    // Quantas imagens ainda estao subindo. Cada uma vira um tile com spinner ate
    // a resposta chegar: o upload passa por reencode em WebP e DUAS viagens ao
    // R2 (original + miniatura), entao sem indicador o usuario acha que travou.
    let enviando = 0;

    function erro(msg) {
        boxErro.textContent = msg || '';
        boxErro.classList.toggle('d-none', !msg);
    }

    function sincronizarHidden() {
        if (!ehCriacao) return;
        boxHidden.innerHTML = '';
        itens.forEach((it) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'arquivos_rascunho[]';
            input.value = it.caminho;
            boxHidden.appendChild(input);
        });
    }

    function render() {
        grid.innerHTML = '';
        itens.forEach((it, idx) => grid.appendChild(tile(it, idx)));

        for (let i = 0; i < enviando; i++) {
            grid.appendChild(tileEnviando());
        }

        // Enquanto sobe, nao oferece "Adicionar": a contagem contra cfg.max ainda
        // nao fechou e o usuario poderia estourar o limite escolhendo mais.
        if (enviando === 0 && itens.length < cfg.max) {
            grid.appendChild(tileAdd());
        }
        sincronizarHidden();
    }

    function tileEnviando() {
        const el = document.createElement('div');
        el.className = 'galeria-item galeria-item-enviando';

        const spinner = document.createElement('span');
        spinner.className = 'spinner-border spinner-border-sm';
        spinner.setAttribute('role', 'status');

        const rotulo = document.createElement('span');
        rotulo.className = 'galeria-enviando-texto';
        rotulo.textContent = 'Enviando...';

        el.append(spinner, rotulo);
        return el;
    }

    function tile(it, idx) {
        const el = document.createElement('div');
        el.className = 'galeria-item';
        el.draggable = true;
        el.dataset.chave = it.chave;

        // src via propriedade (nao interpola em HTML) — evita qualquer XSS.
        const img = document.createElement('img');
        img.alt = '';
        img.src = it.thumb_url || it.url;
        el.appendChild(img);

        const acoes = document.createElement('div');
        acoes.className = 'galeria-acoes';
        acoes.innerHTML =
            '<button type="button" data-acao="capa" title="Definir como capa"><i class="feather-star"></i></button>' +
            '<button type="button" data-acao="remover" title="Remover"><i class="feather-trash-2"></i></button>';
        el.appendChild(acoes);

        if (idx === 0) {
            const capa = document.createElement('span');
            capa.className = 'galeria-capa';
            capa.textContent = 'Capa';
            el.appendChild(capa);
        }

        acoes.querySelector('[data-acao="remover"]').addEventListener('click', () => remover(it));
        acoes.querySelector('[data-acao="capa"]').addEventListener('click', () => definirCapa(it));
        ligarArrasto(el);
        return el;
    }

    function tileAdd() {
        const label = document.createElement('label');
        label.className = 'galeria-add';
        label.innerHTML = '<i class="feather-plus"></i><span>Adicionar</span>';
        const input = document.createElement('input');
        input.type = 'file';
        // Espelha o que o backend aceita na colecao 'galeria'; 'image/*' deixava
        // o usuario escolher um HEIC so para levar 422 depois do upload.
        input.accept = 'image/jpeg,image/png,image/webp';
        input.multiple = true;
        input.hidden = true;
        input.addEventListener('change', () => {
            enviarArquivos([...input.files]);
            input.value = '';
        });
        label.appendChild(input);
        return label;
    }

    async function enviarArquivos(arquivos) {
        erro('');

        // Mostra um tile por arquivo da fila ANTES de comecar: o feedback tem de
        // aparecer no clique, nao quando a primeira resposta voltar.
        enviando = Math.min(arquivos.length, Math.max(cfg.max - itens.length, 0));
        render();

        for (const arquivo of arquivos) {
            if (itens.length >= cfg.max) {
                erro(`Máximo de ${cfg.max} imagens.`);
                break;
            }
            try {
                await enviarUm(arquivo);
            } catch (e) {
                erro(e.message);
                // Desvio (sessao, troca de senha, identidade): nao envia o resto da fila.
                if (e.desvio) break;
            }
            // Um tile de spinner some a cada resposta — sucesso ou erro.
            enviando = Math.max(enviando - 1, 0);
            render();
        }

        enviando = 0;
        render();
    }

    async function enviarUm(arquivo) {
        const form = new FormData();
        form.append('arquivo', arquivo);

        if (ehCriacao) {
            form.append('token', cfg.token);
            const d = await requisitar('POST', cfg.urls.rascunhoStore, { form });
            itens.push({ chave: `s${seq++}`, caminho: d.caminho, url: d.url, thumb_url: d.thumb_url });
        } else {
            const d = await requisitar('POST', cfg.urls.store, { form });
            itens.push({ chave: `s${seq++}`, id: d.arquivo.id, url: d.arquivo.url, thumb_url: d.arquivo.thumb_url });
        }
    }

    async function remover(it) {
        erro('');
        try {
            if (ehCriacao) {
                await requisitar('DELETE', cfg.urls.rascunhoDestroy, { json: { token: cfg.token, caminho: it.caminho } });
            } else {
                await requisitar('DELETE', `${cfg.urls.itemBase}/${it.id}`);
            }
            const i = itens.findIndex((x) => x.chave === it.chave);
            if (i > -1) itens.splice(i, 1);
            render();
        } catch (e) {
            erro(e.message);
        }
    }

    async function definirCapa(it) {
        const i = itens.findIndex((x) => x.chave === it.chave);
        if (i <= 0) return; // ja e a capa
        itens.splice(i, 1);
        itens.unshift(it);
        render();
        await persistirOrdem();
    }

    async function persistirOrdem() {
        if (ehCriacao) return; // ordem via inputs ocultos
        try {
            await requisitar('PATCH', cfg.urls.reordenar, { json: { ids: itens.map((x) => x.id) } });
        } catch (e) {
            erro(e.message);
        }
    }

    // ---- Reordenar por arrasto (HTML5 DnD) ----
    let arrastando = null;

    function ligarArrasto(el) {
        el.addEventListener('dragstart', () => {
            arrastando = el.dataset.chave;
            el.classList.add('arrastando');
        });
        el.addEventListener('dragend', () => el.classList.remove('arrastando'));
        el.addEventListener('dragover', (ev) => ev.preventDefault());
        el.addEventListener('drop', (ev) => {
            ev.preventDefault();
            const alvo = el.dataset.chave;
            if (!arrastando || arrastando === alvo) return;
            const de = itens.findIndex((x) => x.chave === arrastando);
            const para = itens.findIndex((x) => x.chave === alvo);
            if (de < 0 || para < 0) return;
            const [item] = itens.splice(de, 1);
            itens.splice(para, 0, item);
            render();
            persistirOrdem();
        });
    }

    render();
}

document.querySelectorAll('#galeria-produto').forEach(initGaleria);
