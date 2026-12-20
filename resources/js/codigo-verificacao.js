// Codigo de 6 digitos em 6 espacos (spec 2026-12-20). Um <input> real por baixo, caixas so de
// desenho. Sem SweetAlert: a janela das Configuracoes importa `montarCodigo` e cuida do proprio envio.
//
// CSP com nonce (ADR-0023): nada inline, so listeners daqui.

import '../css/codigo-verificacao.css';

const TAMANHO = 6;
const SO_DIGITOS = /\D/g;

/** O texto fixo das tentativas restantes (o mesmo do componente Blade). Vazio sem tentativas. */
export function textoRestantes(restantes) {
    const n = Number(restantes);
    if (!Number.isFinite(n) || n <= 0) return '';
    const depois = 'Depois disso, sua sessão é encerrada e a conta fica bloqueada por 10 minutos.';

    return n === 1 ? `Resta 1 tentativa. ${depois}` : `Restam ${n} tentativas. ${depois}`;
}

/**
 * A mesma estrutura do componente Blade (`components/codigo-verificacao.blade.php`), montada em
 * JS para telas que nascem por script (janela das Configuracoes). Devolve a raiz; quem chama a
 * insere no DOM e entao chama `montarCodigo(raiz, ...)`.
 */
export function criarCodigo({ name = 'codigo', rotulo = 'Código de 6 dígitos', id } = {}) {
    const idCampo = id || `codigo-${name}`;
    const idStatus = `${idCampo}-status`;
    const el = (tag, classe, atributos = {}) => {
        const e = document.createElement(tag);
        if (classe) e.className = classe;
        Object.entries(atributos).forEach(([k, v]) => e.setAttribute(k, v));

        return e;
    };

    const raiz = el('div', 'codigo-verificacao', { 'data-codigo-verificacao': '' });

    const label = el('label', 'visually-hidden', { for: idCampo });
    label.textContent = rotulo;

    const caixas = el('div', 'codigo-caixas');
    caixas.append(el('input', 'codigo-campo', {
        type: 'text', id: idCampo, name, inputmode: 'numeric', autocomplete: 'one-time-code',
        maxlength: '6', pattern: '\\d{6}', 'aria-describedby': idStatus, 'aria-invalid': 'false',
        autocapitalize: 'off', spellcheck: 'false', required: '',
    }));
    for (let i = 0; i < TAMANHO; i++) caixas.append(el('span', 'codigo-caixa', { 'aria-hidden': 'true' }));

    const status = el('div', 'codigo-status', { id: idStatus, role: 'status', 'aria-live': 'polite' });
    status.append(
        el('span', 'codigo-aviso text-danger', { 'data-codigo-aviso': '' }),
        el('span', 'codigo-restantes', { 'data-codigo-restantes': '' }),
    );

    raiz.append(label, caixas, status);

    return raiz;
}

export function montarCodigo(raiz, opcoes = {}) {
    const campo = raiz.querySelector('input');
    raiz.classList.add('codigo-ativo');
    const caixas = Array.from(raiz.querySelectorAll('.codigo-caixa'));
    const aviso = raiz.querySelector('[data-codigo-aviso]');
    const restantes = raiz.querySelector('[data-codigo-restantes]');
    let ultimoCompleto = null;

    const limpo = (texto) => String(texto ?? '').replace(SO_DIGITOS, '').slice(0, TAMANHO);

    function desenhar() {
        const valor = campo.value;
        const ativa = document.activeElement === campo && !campo.readOnly
            ? Math.min(valor.length, TAMANHO - 1)
            : -1;
        caixas.forEach((caixa, i) => {
            caixa.textContent = valor[i] ?? '';
            caixa.classList.toggle('cheia', i < valor.length);
            caixa.classList.toggle('ativa', i === ativa);
        });
    }

    function escrever(mensagem, info = false) {
        if (!aviso) return;
        aviso.textContent = mensagem;
        aviso.classList.toggle('info', info);
        aviso.classList.toggle('text-danger', !info);
    }

    function aposMudar() {
        const valor = limpo(campo.value);
        if (campo.value !== valor) campo.value = valor;
        raiz.classList.remove('erro');
        if (valor.length < TAMANHO) {
            ultimoCompleto = null;
        } else if (valor !== ultimoCompleto) {
            ultimoCompleto = valor;
            opcoes.aoCompletar?.(valor);
        }
        desenhar();
    }

    function ponteiroNoFim() {
        const fim = campo.value.length;
        try { campo.setSelectionRange(fim, fim); } catch (e) { /* tipo sem selecao */ }
    }

    campo.addEventListener('input', aposMudar);
    campo.addEventListener('paste', (evento) => {
        const texto = evento.clipboardData?.getData('text');
        if (texto === undefined) return;
        // O maxlength cortaria "123 456" em "123 45" antes do `input`: a gente limpa antes.
        evento.preventDefault();
        campo.value = limpo(texto);
        aposMudar();
    });
    campo.addEventListener('focus', () => { ponteiroNoFim(); desenhar(); });
    campo.addEventListener('blur', desenhar);
    campo.addEventListener('click', () => { ponteiroNoFim(); desenhar(); });
    campo.addEventListener('keyup', desenhar);

    desenhar();

    return {
        limpar() {
            campo.readOnly = false;
            campo.value = '';
            ultimoCompleto = null;
            raiz.classList.remove('verificando');
            desenhar();
        },
        erro(mensagem, tentativasRestantes) {
            this.limpar();
            if (restantes) restantes.textContent = tentativasRestantes === undefined ? '' : textoRestantes(tentativasRestantes);
            escrever(mensagem);
            raiz.classList.remove('erro');
            void raiz.offsetWidth; // reinicia a animacao quando o erro se repete
            raiz.classList.add('erro');
            campo.focus();
        },
        focar() { campo.focus(); },
    };
}

function ligarEnvioAutomatico(raiz) {
    const form = raiz.closest('form');
    if (!form) return null;

    const campo = raiz.querySelector('input');
    const idExigido = raiz.dataset.exigeCampo;
    const painel = montarCodigo(raiz, {
        aoCompletar() {
            const exigido = idExigido ? document.getElementById(idExigido) : null;
            if (exigido && exigido.value === '') {
                exigido.focus();
                const aviso = raiz.querySelector('[data-codigo-aviso]');
                if (aviso) {
                    aviso.textContent = 'Digite sua senha para concluir';
                    aviso.classList.add('info');
                    aviso.classList.remove('text-danger');
                }
                return; // nada e enviado: a pessoa conclui pelo botao do formulario (que fica visivel) ou com Enter no campo exigido
            }
            campo.readOnly = true; // readonly ainda vai no POST (disabled nao iria)
            raiz.classList.add('verificando');
            form.requestSubmit();
        },
    });

    // Com campo exigido (ex.: senha primeiro) o botao continua: se o codigo vier antes da senha,
    // e ele (ou o Enter no campo preenchido) que conclui.
    if (!idExigido) {
        form.querySelectorAll('[data-codigo-enviar]').forEach((botao) => { botao.hidden = true; });
    }
    // Voltar pelo historico (bfcache) traz a tela travada: destrava.
    window.addEventListener('pageshow', (e) => { if (e.persisted) painel.limpar(); });
    return painel;
}

function iniciar() {
    // Erro do codigo de recuperacao: o painel ja volta aberto e o foco vai para o campo dele.
    const campoComErro = document.querySelector('[data-ajuda-erro]');
    let focou = campoComErro !== null;
    campoComErro?.focus();
    document.querySelectorAll('[data-codigo-verificacao]').forEach((raiz) => {
        if (raiz.dataset.codigoMontado) return;
        raiz.dataset.codigoMontado = '1';
        const painel = ligarEnvioAutomatico(raiz);
        if (painel && !raiz.dataset.exigeCampo && !raiz.closest('[data-ajuda-codigo]') && !focou) {
            focou = true;
            painel.focar();
        }
    });

    document.querySelectorAll('[data-ajuda-codigo]').forEach((bloco) => {
        const botao = bloco.querySelector('[data-ajuda-botao]');
        const painel = bloco.querySelector('[data-ajuda-painel]');
        if (!botao || !painel) return;
        botao.addEventListener('click', () => {
            const abrir = painel.hidden;
            painel.hidden = !abrir;
            botao.setAttribute('aria-expanded', String(abrir));
        });
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', iniciar);
} else {
    iniciar();
}
