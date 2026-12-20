// Tela Seguranca > Configuracoes (`[data-configuracoes-seguranca]`, spec 8.1 e 8.3): o (i) abre e
// fecha os detalhes na propria linha, e a chave (switch) abre a janela que pede o codigo do app
// autenticador antes de mudar o item. A chave nao muda na tela: o servidor grava e a pagina
// recarrega com a nota nova (e o aviso de sucesso que ele deixou na sessao).
//
// Janela: o SweetAlert do tema (9.7.1). Ele e anterior ao `isConfirmed`, mas o `preConfirm`
// assincrono + `showValidationMessage` mostram o erro DENTRO da janela sem fecha-la — o que a
// spec pede para preferi-lo ao modal do Bootstrap. O campo do codigo e nosso (no `html`), nao o
// `input` do SweetAlert: assim o rotulo, a ajuda e os atributos ficam no lugar certo.
//
// CSP com nonce (ADR-0023): nada inline — so listeners daqui. Texto dos data-attributes (nome,
// efeitos) e mensagens do servidor entram como texto: textContent/titleText, ou escapados antes do
// `showValidationMessage`, que grava com innerHTML.
//
// Ganchos para o clique de verdade: a chave `button.chave-seguranca[data-chave]`, o campo
// `#seg-janela-codigo` e os botoes `[data-seg-janela="confirmar"]`/`[data-seg-janela="cancelar"]`;
// o erro aparece em `.swal2-validation-message`.

const MENSAGENS = {
    formato: 'Digite os 6 números do aplicativo.',
    muitasTentativas: 'Muitas tentativas. Espere um minuto e tente de novo.',
    confirmarIdentidade: 'Confirme que é você para continuar.',
    semConexao: 'Sem conexão com o servidor. Confira a internet e tente de novo.',
    falha: 'Não foi possível mudar a configuração. Recarregue a página e tente de novo.',
};

const AJUDA = 'Abra o aplicativo autenticador no celular e digite o código de 6 dígitos. '
    + 'A senha não vale para mudar configurações de segurança.';

const raiz = document.querySelector('[data-configuracoes-seguranca]');
if (raiz) {
    ligarDetalhes(raiz);
    ligarChaves(raiz);
}

// ── (i) Detalhes ─────────────────────────────────────────────────────────────

function ligarDetalhes(raiz) {
    raiz.addEventListener('click', (evento) => {
        const botao = evento.target.closest('[data-detalhe-seguranca]');
        if (!botao || !raiz.contains(botao)) return;

        const painel = document.getElementById(botao.getAttribute('aria-controls') || '');
        if (!painel) return;

        const abrir = botao.getAttribute('aria-expanded') !== 'true';
        botao.setAttribute('aria-expanded', abrir ? 'true' : 'false');
        painel.hidden = !abrir;
    });
}

// ── Chave -> janela do codigo ────────────────────────────────────────────────

function ligarChaves(raiz) {
    const urlBase = raiz.dataset.urlBase || '';

    raiz.addEventListener('click', (evento) => {
        const chave = evento.target.closest('button.chave-seguranca[data-chave]');
        if (!chave || !raiz.contains(chave) || chave.disabled) return;

        evento.preventDefault();

        if (typeof window.Swal === 'undefined') {
            console.error('[seguranca] SweetAlert2 (Swal) nao carregado');
            return;
        }

        abrirJanela(chave, urlBase);
    });
}

function abrirJanela(chave, urlBase) {
    const Swal = window.Swal;
    const ativar = chave.getAttribute('aria-checked') !== 'true';
    const { conteudo, campo } = montarConteudo(chave, ativar);

    ligarCampo(campo);

    const customClass = { popup: 'seg-janela' };
    if (!ativar) customClass.icon = 'seg-janela-icone-desligar';

    Swal.fire({
        icon: 'warning',
        titleText: `${ativar ? 'Ativar' : 'Desativar'} ${minusculaInicial(chave.dataset.nome || '')}?`,
        html: conteudo,
        showCancelButton: true,
        reverseButtons: true,
        confirmButtonText: ativar ? 'Ativar' : 'Desativar',
        cancelButtonText: 'Cancelar',
        confirmButtonColor: ativar ? '#3454d1' : '#d33',
        cancelButtonColor: '#6c757d',
        customClass,
        // Com a requisicao correndo, a janela nao fecha por Esc nem por clique fora (os botoes
        // ja estao travados): o resultado chegaria a uma janela que nao existe mais.
        allowEscapeKey: () => !Swal.isLoading(),
        allowOutsideClick: () => !Swal.isLoading(),
        onBeforeOpen: () => {
            Swal.getConfirmButton().setAttribute('data-seg-janela', 'confirmar');
            Swal.getCancelButton().setAttribute('data-seg-janela', 'cancelar');
            // A regiao viva precisa existir ANTES do texto: marcada so na hora do erro, alguns
            // leitores de tela nao anunciam a primeira mensagem.
            prepararAviso(Swal);
        },
        onOpen: () => campo.focus(),
        // So fecha sem mudar nada (Cancelar, Esc, clique fora): no sucesso a pagina recarrega com
        // a janela aberta. O foco volta para a chave — no Safari o clique nao foca o botao, e o
        // SweetAlert devolveria o foco ao <body>.
        onAfterClose: () => {
            if (chave.isConnected) chave.focus();
        },
        preConfirm: () => enviar(Swal, campo, chave, urlBase, ativar),
    });
}

/** Corpo da janela: o efeito da mudanca, o campo do codigo e a ajuda. So texto, nada de HTML. */
function montarConteudo(chave, ativar) {
    const conteudo = elemento('div', 'seg-janela-corpo');
    const efeito = elemento('div', 'seg-janela-efeito');

    if (ativar) {
        efeito.append(elemento('p', 'seg-rotulo', 'O que muda para a equipe'));
        const lista = elemento('ul', 'mb-0 ps-3');
        const mudancas = lerJson(chave.dataset.oQueMuda);
        (Array.isArray(mudancas) ? mudancas : []).forEach((mudanca) => {
            lista.append(elemento('li', '', String(mudanca)));
        });
        efeito.append(lista);
    } else {
        const semIsso = lerJson(chave.dataset.semIsso);
        const paragrafo = elemento('p', 'mb-0');
        paragrafo.append(
            elemento('strong', '', `A nota da sua rede cai ${chave.dataset.peso || ''} pontos.`),
            ' ',
            typeof semIsso === 'string' ? semIsso : '',
        );
        efeito.append(paragrafo);
    }

    const rotulo = elemento('label', 'seg-janela-rotulo', 'Código do aplicativo autenticador');
    rotulo.htmlFor = 'seg-janela-codigo';

    const campo = document.createElement('input');
    campo.className = 'form-control seg-janela-codigo';
    campo.id = 'seg-janela-codigo';
    campo.type = 'text';
    campo.setAttribute('maxlength', '6');
    campo.setAttribute('inputmode', 'numeric');
    campo.setAttribute('autocomplete', 'one-time-code');
    campo.setAttribute('placeholder', '000000');
    campo.setAttribute('aria-describedby', 'seg-janela-ajuda');
    campo.setAttribute('data-codigo-seguranca', '');

    const ajuda = elemento('p', 'seg-janela-ajuda', AJUDA);
    ajuda.id = 'seg-janela-ajuda';

    conteudo.append(efeito, rotulo, campo, ajuda);

    return { conteudo, campo };
}

/** So digitos, no maximo 6; Enter confirma (o campo e nosso, o SweetAlert nao o conhece). */
function ligarCampo(campo) {
    const limpar = () => {
        const limpo = campo.value.replace(/\D/g, '').slice(0, 6);
        if (limpo !== campo.value) campo.value = limpo;
    };

    campo.addEventListener('input', () => {
        limpar();
        if (campo.getAttribute('aria-invalid') === 'true') {
            campo.removeAttribute('aria-invalid');
            campo.setAttribute('aria-describedby', 'seg-janela-ajuda');
            window.Swal.resetValidationMessage();
        }
    });

    // O `maxlength` corta o texto colado ANTES de o `input` limpar: "123 456" viraria "12345".
    // Colagem com algo alem de digitos entra ja limpa.
    campo.addEventListener('paste', (evento) => {
        const colado = evento.clipboardData ? evento.clipboardData.getData('text') : '';
        const digitos = colado.replace(/\D/g, '');
        if (digitos === colado) return;

        evento.preventDefault();
        campo.setRangeText(digitos, campo.selectionStart ?? campo.value.length, campo.selectionEnd ?? campo.value.length, 'end');
        campo.dispatchEvent(new Event('input', { bubbles: true }));
    });

    campo.addEventListener('keydown', (evento) => {
        if (evento.key !== 'Enter' || evento.isComposing) return;
        evento.preventDefault();
        // Com a requisicao correndo, o botao esta desabilitado e o clique nao dispara.
        window.Swal.clickConfirm();
    });
}

// ── Envio ────────────────────────────────────────────────────────────────────

/**
 * `preConfirm` da janela. Devolver `false` (depois de `showValidationMessage`) mantem a janela
 * aberta e destrava os botoes; uma Promise que nunca resolve mantem a janela travada enquanto a
 * pagina recarrega ou sai para a confirmacao de identidade.
 */
async function enviar(Swal, campo, chave, urlBase, ativar) {
    const codigo = campo.value.replace(/\D/g, '');
    if (codigo.length !== 6) return recusar(Swal, campo, MENSAGENS.formato);

    // O SweetAlert ja desabilitou Ativar/Cancelar ao clicar; o loading troca o botao pelo
    // spinner e trava o Esc (allowEscapeKey).
    Swal.showLoading();
    campo.readOnly = true;

    let resposta;
    try {
        const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const cabecalhos = {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': token,
        };
        resposta = await fetch(`${urlBase}/${encodeURIComponent(chave.dataset.chave || '')}`, {
            method: 'PATCH',
            headers: window.MN?.cabecalhosAjax ? window.MN.cabecalhosAjax(cabecalhos) : cabecalhos,
            credentials: 'same-origin',
            body: JSON.stringify({ ativa: ativar, codigo }),
        });
    } catch (erro) {
        return recusar(Swal, campo, MENSAGENS.semConexao);
    }

    // Sucesso: a nota, o nivel e a chave vem do servidor, com o aviso deixado na sessao.
    if (resposta.ok) return recarregar();

    // 401 (sessao encerrada) recarrega; 423 leva a confirmar a identidade — helper global.
    if (window.MN?.pedirConfirmacaoSeNecessario?.(resposta)) {
        return resposta.status === 401 ? esperar() : recusar(Swal, campo, MENSAGENS.confirmarIdentidade);
    }

    // 419: o token CSRF venceu (pagina aberta ha muito tempo). Sem o helper, o 401 tambem.
    if (resposta.status === 419 || resposta.status === 401) return recarregar();

    if (resposta.status === 429) return recusar(Swal, campo, MENSAGENS.muitasTentativas);

    if (resposta.status === 422) return recusar(Swal, campo, (await primeiroErro(resposta)) || MENSAGENS.falha);

    return recusar(Swal, campo, MENSAGENS.falha);
}

/** Mostra o erro dentro da janela e deixa o campo pronto para o proximo codigo. */
function recusar(Swal, campo, mensagem) {
    campo.readOnly = false;
    const aviso = prepararAviso(Swal);
    Swal.showValidationMessage(escapar(mensagem));
    campo.setAttribute('aria-invalid', 'true');
    campo.setAttribute('aria-describedby', aviso ? 'seg-janela-ajuda seg-janela-erro' : 'seg-janela-ajuda');
    campo.focus();
    campo.select();

    return false;
}

/**
 * O SweetAlert 9.7.1 so usa `swal2-validation-message` como classe: damos o id (para o campo
 * apontar com `aria-describedby`) e o papel de alerta, para o leitor de tela anunciar o erro.
 */
function prepararAviso(Swal) {
    const aviso = Swal.getValidationMessage ? Swal.getValidationMessage() : document.querySelector('.swal2-validation-message');
    if (!aviso) return null;

    aviso.id = 'seg-janela-erro';
    aviso.setAttribute('role', 'alert');
    aviso.setAttribute('aria-live', 'assertive');

    return aviso;
}

/** A primeira mensagem do 422 do Laravel: `errors.codigo`, `errors.configuracao` ou outra. */
async function primeiroErro(resposta) {
    try {
        const dados = await resposta.json();
        const erros = dados && typeof dados === 'object' ? dados.errors : null;
        if (!erros || typeof erros !== 'object') return null;

        const lista = erros.codigo || erros.configuracao || Object.values(erros)[0];

        return Array.isArray(lista) && typeof lista[0] === 'string' ? lista[0] : null;
    } catch (erro) {
        return null;
    }
}

function recarregar() {
    window.location.reload();

    return esperar();
}

/** A janela fica travada (loading) ate a pagina sair. */
function esperar() {
    return new Promise(() => {});
}

// ── Apoio ────────────────────────────────────────────────────────────────────

function elemento(tag, classe, texto) {
    const el = document.createElement(tag);
    if (classe) el.className = classe;
    if (texto !== undefined) el.textContent = texto;

    return el;
}

function lerJson(valor) {
    try {
        return JSON.parse(valor || 'null');
    } catch (erro) {
        return null;
    }
}

function minusculaInicial(texto) {
    return texto.charAt(0).toLocaleLowerCase('pt-BR') + texto.slice(1);
}

function escapar(texto) {
    const div = document.createElement('div');
    div.textContent = texto;

    return div.innerHTML;
}
