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

/**
 * Liga as caixas a um componente (Blade ou `criarCodigo`). Estado explicito na raiz, em
 * `data-estado`: vazio (digitando), `verificando` (6o digito enviado, campo travado) ou `erro`
 * (quem usa a janela das Configuracoes acrescenta `encerrada`). A regiao viva diz o que acontece:
 * mudar o valor apaga o erro e as tentativas antigas; `verificando()` escreve "Verificando…".
 */
export function montarCodigo(raiz, opcoes = {}) {
    const campo = raiz.querySelector('input');
    raiz.classList.add('codigo-ativo');
    // O maxlength cortaria "123 456" vindo por `input` (chip de codigo do teclado do celular) em
    // "123 45": com o JS ativo quem corta em 6 e o `limpo()`. Sem JS, o atributo continua.
    campo.removeAttribute('maxlength');
    const caixas = Array.from(raiz.querySelectorAll('.codigo-caixa'));
    const aviso = raiz.querySelector('[data-codigo-aviso]');
    const restantes = raiz.querySelector('[data-codigo-restantes]');
    let ultimoCompleto = null;
    let valorAnterior = limpo(campo.value);

    function limpo(texto) {
        return String(texto ?? '').replace(SO_DIGITOS, '').slice(0, TAMANHO);
    }

    function marcar(estado) {
        if (estado) {
            raiz.dataset.estado = estado;
        } else {
            delete raiz.dataset.estado;
        }
    }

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

    function escreverRestantes(n) {
        if (restantes) restantes.textContent = n === undefined || n === null ? '' : textoRestantes(n);
    }

    /** Um valor novo: o erro e as tentativas de antes deixam de valer na tela. */
    function esquecerErro() {
        escrever('');
        escreverRestantes();
        campo.setAttribute('aria-invalid', 'false');
        raiz.classList.remove('erro');
        if (raiz.dataset.estado === 'erro') marcar('');
    }

    function aposMudar() {
        const valor = limpo(campo.value);
        if (campo.value !== valor) campo.value = valor;
        if (valor !== valorAnterior) {
            valorAnterior = valor;
            esquecerErro();
        }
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
        // Verificando (campo travado): colar nao muda nada nem envia de novo.
        if (campo.readOnly || campo.disabled) {
            evento.preventDefault();
            return;
        }
        const texto = evento.clipboardData?.getData('text');
        if (texto === undefined) return;
        // Limpa antes de o navegador inserir: espacos e hifens do codigo colado ficam de fora.
        evento.preventDefault();
        campo.value = limpo(texto);
        aposMudar();
    });
    campo.addEventListener('focus', () => { ponteiroNoFim(); desenhar(); });
    campo.addEventListener('blur', desenhar);
    campo.addEventListener('click', () => { ponteiroNoFim(); desenhar(); });
    campo.addEventListener('keyup', desenhar);

    // Erro vindo do servidor (Blade com `aria-invalid="true"`): o estado ja nasce `erro`.
    if (campo.getAttribute('aria-invalid') === 'true') marcar('erro');
    desenhar();

    return {
        /** Campo vazio e destravado, sem mensagem (o `erro` escreve a dele depois). */
        limpar() {
            campo.readOnly = false;
            campo.value = '';
            valorAnterior = '';
            ultimoCompleto = null;
            esquecerErro();
            raiz.classList.remove('verificando');
            marcar('');
            desenhar();
        },
        /** Trava o campo e diz "Verificando…" na regiao viva (o envio e de quem chama). */
        verificando() {
            campo.readOnly = true;
            raiz.classList.add('verificando');
            marcar('verificando');
            escreverRestantes();
            escrever('Verificando…', true);
            desenhar();
        },
        erro(mensagem, tentativasRestantes) {
            this.limpar();
            escreverRestantes(tentativasRestantes);
            escrever(mensagem);
            campo.setAttribute('aria-invalid', 'true');
            raiz.classList.remove('erro');
            void raiz.offsetWidth; // reinicia a animacao quando o erro se repete
            raiz.classList.add('erro');
            marcar('erro');
            campo.focus();
        },
        /** As tentativas que restam, sem erro novo (ex.: ao abrir a janela depois de erros antigos). */
        restantes(n) { escreverRestantes(n); },
        /** Uma dica que nao e erro (ex.: "Digite sua senha para concluir"). */
        informar(mensagem) { escrever(mensagem, true); },
        focar() { campo.focus(); },
    };
}

function ligarEnvioAutomatico(raiz) {
    const form = raiz.closest('form');
    if (!form) return null;

    const idExigido = raiz.dataset.exigeCampo;
    const painel = montarCodigo(raiz, {
        aoCompletar() {
            const exigido = idExigido ? document.getElementById(idExigido) : null;
            if (exigido && exigido.value === '') {
                exigido.focus();
                painel.informar('Digite sua senha para concluir');
                return; // nada e enviado: a pessoa conclui pelo botao do formulario (que fica visivel) ou com Enter no campo exigido
            }
            painel.verificando(); // readonly ainda vai no POST (disabled nao iria)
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

    // Quem recebe o foco: o codigo que voltou com erro do servidor; sem erro, o unico da pagina.
    // Com dois codigos que enviam sozinhos (Meu Perfil: gerar codigos e desativar), nao adivinha:
    // o proximo codigo digitado iria para o formulario errado e o enviaria no 6o digito.
    const raizes = Array.from(document.querySelectorAll('[data-codigo-verificacao]'));
    const candidatos = raizes.filter((raiz) => !raiz.dataset.exigeCampo && !raiz.closest('[data-ajuda-codigo]'));
    const alvo = candidatos.find((raiz) => raiz.querySelector('.codigo-campo[aria-invalid="true"]'))
        ?? (candidatos.length === 1 ? candidatos[0] : null);

    raizes.forEach((raiz) => {
        if (raiz.dataset.codigoMontado) return;
        raiz.dataset.codigoMontado = '1';
        const painel = ligarEnvioAutomatico(raiz);
        if (painel && raiz === alvo && !focou) {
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
