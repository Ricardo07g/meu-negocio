// "Confirme que e voce" sem sair da pagina (ADR-0038). Um formulario `form[data-confirmar-identidade="<partes>"]`
// pergunta ao servidor, antes de enviar, se a acao precisa de confirmacao agora
// (`GET identidade.situacao`). Se precisa, abre uma janela sobre a pagina — as 6 caixas do codigo
// (centralizadas) ou o campo da senha — confirma por JSON e reenvia o formulario intacto: nada do que
// foi digitado se perde. Cancelar nao envia. Sem JS (ou se a pergunta falhar), o formulario segue e o
// servidor decide, como sempre: ele continua sendo a barreira (`confirmar.identidade`).
//
// Ordem com o "Tem certeza?" (`form[data-confirm]`, layouts/app): o listener do proprio form roda
// antes deste (que fica no document), entao a pergunta vem primeiro e o codigo depois. Ao reenviar,
// `data-confirmed` evita a segunda pergunta.
//
// `data-confirmar-se-admin` (cadastro de usuario): escolher no `select[name="papel"]` um
// `option[data-perfil-admin]` soma a parte "Contas de Admin".
//
// Tambem exposto como `window.MN.confirmarIdentidade(partes) -> Promise<boolean>`, para acoes que nao
// sao um formulario (o interruptor de ativo na lista de usuarios).
//
// SweetAlert 9.7.1: `result.value`, `preConfirm` assincrono devolvendo `false` mantem a janela
// aberta com o erro dentro dela. CSP com nonce: nada inline; textos entram por textContent.
//
// Ganchos para o clique de verdade: a janela `.ci-janela`, o codigo `#ci-codigo`, a senha
// `#ci-senha`, o codigo de recuperacao `#ci-recuperacao` e os botoes
// `[data-ci-janela="confirmar"]`/`[data-ci-janela="cancelar"]`.

import { criarCodigo, montarCodigo, textoRestantes } from './codigo-verificacao.js';
import '../css/confirmar-identidade.css';

const MENSAGENS = {
    vazioCodigo: 'Digite os 6 números do aplicativo.',
    vazioSenha: 'Digite a sua senha.',
    vazioRecuperacao: 'Digite um código de recuperação.',
    muitasTentativas: 'Muitas tentativas. Espere um minuto e tente de novo.',
    semConexao: 'Sem conexão com o servidor. Confira a internet e tente de novo.',
    falha: 'Não foi possível confirmar agora. Tente de novo.',
};

function meta(nome) {
    return document.querySelector(`meta[name="${nome}"]`)?.getAttribute('content') || '';
}

function elemento(tag, classe, texto) {
    const el = document.createElement(tag);
    if (classe) el.className = classe;
    if (texto !== undefined) el.textContent = texto;

    return el;
}

function cabecalhos(extras = {}) {
    const base = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-TOKEN': meta('csrf-token'),
        ...extras,
    };

    return window.MN?.cabecalhosAjax ? window.MN.cabecalhosAjax(base) : base;
}

// ── Pergunta: precisa confirmar? ──────────────────────────────────────────

async function situacao(partes) {
    const url = new URL(meta('mn-identidade-situacao'), window.location.origin);
    url.searchParams.set('partes', partes.join(','));

    const resposta = await fetch(url, { headers: cabecalhos(), credentials: 'same-origin' });

    // Sessao encerrada: recarregar leva ao login. Outra falha: o servidor decide no envio.
    if (resposta.status === 401) {
        window.location.reload();

        return { cancelar: true };
    }
    if (!resposta.ok) return null;

    return resposta.json();
}

/**
 * @param {string[]} partes
 * @returns {Promise<boolean>} true = pode seguir (confirmado agora, ja valia ou o servidor decide)
 */
export async function confirmarIdentidade(partes) {
    if (typeof window.Swal === 'undefined') return true;

    let dados;
    try {
        dados = await situacao(partes);
    } catch (erro) {
        return true;
    }

    if (dados?.cancelar) return false;
    if (!dados || !dados.precisa) return true;

    if (dados.forma === 'configurar_2fa') {
        const resultado = await window.Swal.fire({
            icon: 'info',
            titleText: 'Sua rede pede o código do celular para esta ação',
            text: 'Configure a verificação em duas etapas no Meu Perfil. Leva uns 2 minutos: você precisa do celular com um aplicativo autenticador.',
            showCancelButton: true,
            reverseButtons: true,
            confirmButtonText: 'Configurar no Meu Perfil',
            cancelButtonText: 'Agora não',
            confirmButtonColor: '#3454d1',
            cancelButtonColor: '#6c757d',
        });
        // Outra aba, como o link da janela da senha: o formulario desta continua como esta.
        if (resultado.value && dados.perfil_url) {
            const aba = window.open(dados.perfil_url, '_blank');
            if (aba) aba.opener = null;
        }

        return false;
    }

    return abrirJanela(dados);
}

// ── Janela ────────────────────────────────────────────────────────────────

// Os campos sao montados a mao (sem a opcao `input` do SweetAlert 9.7.1), entao o Enter nao confirma
// sozinho: aqui ele faz o que faria num formulario de verdade.
function confirmarNoEnter(campo) {
    campo.addEventListener('keydown', (evento) => {
        if (evento.key !== 'Enter' || evento.isComposing) return;
        evento.preventDefault();
        window.Swal.clickConfirm();
    });
}

function abrirJanela(dados) {
    const Swal = window.Swal;
    const porCodigo = dados.forma === 'codigo';
    const estado = { encerrada: false, recuperacao: false };
    const conteudo = elemento('div', 'ci-janela-corpo');

    conteudo.append(elemento('p', 'ci-janela-texto', porCodigo
        ? 'Digite o código de 6 dígitos do aplicativo autenticador.'
        : 'Digite a sua senha para continuar.'));

    let painel = null;
    let raizCodigo = null;
    let campoSenha = null;
    let campoRecuperacao = null;
    let blocoRecuperacao = null;
    const aviso = elemento('p', 'ci-janela-erro');
    aviso.setAttribute('role', 'alert');

    if (porCodigo) {
        raizCodigo = criarCodigo({ name: 'valor', rotulo: 'Código do aplicativo autenticador', id: 'ci-codigo' });
        conteudo.append(raizCodigo);

        // Sem o celular: o codigo de recuperacao (texto) no lugar das caixas.
        blocoRecuperacao = elemento('div', 'ci-janela-recuperacao');
        blocoRecuperacao.hidden = true;
        const rotulo = elemento('label', 'ci-janela-rotulo', 'Código de recuperação');
        rotulo.setAttribute('for', 'ci-recuperacao');
        campoRecuperacao = document.createElement('input');
        Object.assign(campoRecuperacao, { type: 'text', id: 'ci-recuperacao', className: 'form-control', autocomplete: 'off' });
        campoRecuperacao.setAttribute('autocapitalize', 'off');
        campoRecuperacao.setAttribute('spellcheck', 'false');
        confirmarNoEnter(campoRecuperacao);
        blocoRecuperacao.append(rotulo, campoRecuperacao);

        const alternar = elemento('button', 'btn btn-sm btn-light ci-janela-alternar', 'Usar um código de recuperação');
        alternar.type = 'button';
        alternar.addEventListener('click', () => {
            estado.recuperacao = !estado.recuperacao;
            raizCodigo.hidden = estado.recuperacao;
            blocoRecuperacao.hidden = !estado.recuperacao;
            alternar.textContent = estado.recuperacao ? 'Usar o código do aplicativo' : 'Usar um código de recuperação';
            aviso.textContent = '';
            (estado.recuperacao ? campoRecuperacao : raizCodigo.querySelector('input'))?.focus();
        });
        conteudo.append(blocoRecuperacao, aviso, alternar);
    } else {
        const rotulo = elemento('label', 'ci-janela-rotulo', 'Senha');
        rotulo.setAttribute('for', 'ci-senha');
        campoSenha = document.createElement('input');
        Object.assign(campoSenha, { type: 'password', id: 'ci-senha', className: 'form-control', autocomplete: 'current-password' });
        confirmarNoEnter(campoSenha);
        conteudo.append(rotulo, campoSenha, aviso);

        // A senha vale 5 minutos; o codigo do celular rende mais (ADR-0038).
        const incentivo = elemento('div', 'ci-janela-incentivo');
        incentivo.append(elemento('p', 'mb-2', `Com o código do celular, você fica liberado por ${dados.minutos_do_codigo}.`));
        if (dados.perfil_url) {
            const link = elemento('a', 'btn btn-sm btn-outline-primary', 'Configurar no Meu Perfil');
            link.href = dados.perfil_url;
            // Outra aba: o formulario desta continua como esta.
            link.target = '_blank';
            link.rel = 'noopener';
            incentivo.append(link);
        }
        conteudo.append(incentivo);
    }

    const restantesIniciais = Number(dados.restantes);
    const limite = 5;

    return Swal.fire({
        icon: 'warning',
        titleText: 'Confirme que é você',
        html: conteudo,
        showCancelButton: true,
        reverseButtons: true,
        confirmButtonText: 'Confirmar',
        cancelButtonText: 'Cancelar',
        confirmButtonColor: '#3454d1',
        cancelButtonColor: '#6c757d',
        customClass: { popup: 'ci-janela' },
        allowEscapeKey: () => !Swal.isLoading(),
        allowOutsideClick: () => !Swal.isLoading(),
        onBeforeOpen: () => {
            Swal.getConfirmButton().setAttribute('data-ci-janela', 'confirmar');
            Swal.getCancelButton().setAttribute('data-ci-janela', 'cancelar');
            if (raizCodigo) {
                painel = montarCodigo(raizCodigo, { aoCompletar: () => { if (!estado.encerrada) Swal.clickConfirm(); } });
                if (restantesIniciais > 0 && restantesIniciais < limite) painel.restantes(restantesIniciais);
            } else if (restantesIniciais > 0 && restantesIniciais < limite) {
                aviso.textContent = textoRestantes(restantesIniciais);
            }
        },
        onOpen: () => (painel ? painel.focar() : campoSenha?.focus()),
        onAfterClose: () => {
            if (estado.encerrada) window.location.assign(meta('mn-login') || '/login');
        },
        preConfirm: () => enviar(Swal, { estado, painel, campoSenha, campoRecuperacao, aviso, raizCodigo }),
    }).then((resultado) => resultado.value === true);
}

function erro({ painel, aviso, estado }, mensagem, restantes) {
    if (painel && !estado.recuperacao) {
        painel.erro(mensagem, restantes);
    } else {
        const extra = textoRestantes(restantes);
        aviso.textContent = extra ? `${mensagem} ${extra}` : mensagem;
    }

    return false;
}

async function enviar(Swal, janela) {
    const { estado, painel, campoSenha, campoRecuperacao, raizCodigo } = janela;
    if (estado.encerrada) return false;

    let valor;
    if (campoSenha) {
        valor = campoSenha.value;
        if (valor === '') return erro(janela, MENSAGENS.vazioSenha);
    } else if (estado.recuperacao) {
        valor = campoRecuperacao.value.trim();
        if (valor === '') return erro(janela, MENSAGENS.vazioRecuperacao);
    } else {
        valor = (raizCodigo.querySelector('input')?.value || '').replace(/\D/g, '');
        if (valor.length !== 6) return erro(janela, MENSAGENS.vazioCodigo);
    }

    Swal.showLoading();
    if (painel && !estado.recuperacao) painel.verificando();

    let resposta;
    try {
        resposta = await fetch(meta('mn-identidade-confirmar'), {
            method: 'POST',
            headers: cabecalhos({ 'Content-Type': 'application/json' }),
            credentials: 'same-origin',
            body: JSON.stringify({ valor, ...(estado.recuperacao ? { origem: 'recuperacao' } : {}) }),
        });
    } catch (e) {
        return erro(janela, MENSAGENS.semConexao);
    }

    if (resposta.ok) return true;

    const corpo = await resposta.json().catch(() => ({}));

    // 5o erro: a conta foi bloqueada e a sessao encerrada. A mensagem fica na janela; fechar leva ao login.
    if (resposta.status === 401) {
        estado.encerrada = true;
        erro(janela, corpo.message || MENSAGENS.falha);
        Swal.hideLoading();
        Swal.getConfirmButton().style.display = 'none';
        Swal.getCancelButton().textContent = 'Ir para o login';

        return false;
    }

    // Token CSRF vencido (pagina aberta ha muito tempo): recarregar e o caminho.
    if (resposta.status === 419) {
        window.location.reload();

        return new Promise(() => {});
    }

    if (resposta.status === 429) return erro(janela, MENSAGENS.muitasTentativas);

    if (resposta.status === 422) {
        const mensagem = corpo.errors?.valor?.[0] || corpo.message || MENSAGENS.falha;

        return erro(janela, mensagem, corpo.restantes ?? undefined);
    }

    return erro(janela, MENSAGENS.falha);
}

// ── Formularios ───────────────────────────────────────────────────────────

function partesDo(form) {
    const partes = (form.dataset.confirmarIdentidade || '').split(',').map((p) => p.trim()).filter(Boolean);

    if (form.hasAttribute('data-confirmar-se-admin')) {
        const opcao = form.querySelector('select[name="papel"]')?.selectedOptions?.[0];
        if (opcao?.hasAttribute('data-perfil-admin') && !partes.includes('contas_admin')) partes.push('contas_admin');
    }

    return partes;
}

document.addEventListener('submit', (evento) => {
    const form = evento.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirmar-identidade') || evento.defaultPrevented) return;

    // Reenvio depois de confirmar: segue.
    if (form.dataset.identidadeConfirmada === 'true') {
        delete form.dataset.identidadeConfirmada;

        return;
    }

    evento.preventDefault();
    const botao = evento.submitter && evento.submitter.form === form ? evento.submitter : null;

    confirmarIdentidade(partesDo(form)).then((seguir) => {
        if (!seguir) return;
        form.dataset.identidadeConfirmada = 'true';
        // O "Tem certeza?" ja foi respondido: o reenvio nao pergunta de novo.
        if (form.hasAttribute('data-confirm')) form.dataset.confirmed = 'true';
        form.requestSubmit(botao || undefined);
    });
});

window.MN = Object.assign(window.MN || {}, { confirmarIdentidade });
