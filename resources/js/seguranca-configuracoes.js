// Tela Seguranca > Configuracoes (`[data-configuracoes-seguranca]`, spec 8.1 e 8.3): o (i) abre e
// fecha os detalhes na propria linha, e a chave (switch) abre a janela que pede o codigo do app
// autenticador antes de mudar o item. A chave nao muda na tela: o servidor grava e a pagina
// recarrega com a nota nova (e o aviso de sucesso que ele deixou na sessao).
//
// Janela: o SweetAlert do tema (9.7.1). Ele e anterior ao `isConfirmed`, mas o `preConfirm`
// assincrono (devolvendo `false`) mantem a janela aberta com o erro DENTRO dela. O codigo e o
// componente de 6 espacos (`codigo-verificacao.js`: `criarCodigo` + `montarCodigo`), nao o `input`
// do SweetAlert; ao completar o 6o digito, ele clica em Confirmar. O erro e as tentativas
// restantes saem na regiao de status do componente. O 5o erro bloqueia a conta (401 `encerrada`):
// a janela mostra a mensagem, trava o envio e o botao Cancelar vira "Ir para o login".
//
// CSP com nonce (ADR-0023): nada inline — so listeners daqui. Texto dos data-attributes (nome,
// efeitos) e mensagens do servidor entram como texto: textContent/titleText, ou escapados antes do
// `showValidationMessage`, que grava com innerHTML.
//
// Ganchos para o clique de verdade: a chave `button.chave-seguranca[data-chave]`, o campo
// `#seg-janela-codigo` e os botoes `[data-seg-janela="confirmar"]`/`[data-seg-janela="cancelar"]`;
// o erro aparece em `[data-codigo-aviso]` e as tentativas em `[data-codigo-restantes]`; o estado do
// codigo fica em `[data-codigo-verificacao][data-estado]` (`verificando`, `erro`, `encerrada`).
//
// Tentativas: a tela chega com as que restam no contador da conta (`data-restantes` e
// `data-limite-tentativas` na raiz). Abaixo do limite, a janela ja abre dizendo quantas restam; cada
// 422 com `restantes` atualiza o numero para a proxima janela (a pagina nao recarrega no erro).

import { criarCodigo, montarCodigo } from './codigo-verificacao.js';

const MENSAGENS = {
    formato: 'Digite os 6 números do aplicativo.',
    muitasTentativas: 'Muitas tentativas. Espere um minuto e tente de novo.',
    confirmarIdentidade: 'Confirme que é você para continuar.',
    trocarSenha: 'Sua senha precisa ser trocada. Abrindo a tela de troca…',
    computadorNaoLiberado: 'Este computador precisa de autorização. Abrindo a tela de pedido…',
    semConexao: 'Sem conexão com o servidor. Confira a internet e tente de novo.',
    falha: 'Não foi possível mudar a configuração. Recarregue a página e tente de novo.',
    nenhumaParte: 'Marque pelo menos uma parte. Para não pedir em nenhuma, desligue o item.',
};

const AJUDA = 'Abra o aplicativo autenticador no celular e digite o código de 6 dígitos. '
    + 'A senha não vale para mudar configurações de segurança.';

const URL_LOGIN = '/login';

const raiz = document.querySelector('[data-configuracoes-seguranca]');
const tentativas = { limite: 5, restantes: 5 };
if (raiz) {
    tentativas.limite = inteiroOu(raiz.dataset.limiteTentativas, 5);
    tentativas.restantes = inteiroOu(raiz.dataset.restantes, tentativas.limite);
    ligarDetalhes(raiz);
    ligarChaves(raiz);
    ligarModos(raiz);
    ligarAjustes(raiz);
    ligarPedidoDeTroca(raiz);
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

        const ativar = chave.getAttribute('aria-checked') !== 'true';
        const { conteudo, raizCodigo } = montarConteudo(chave, ativar);

        abrirJanela({
            conteudo,
            raizCodigo,
            foco: chave,
            titulo: `${ativar ? 'Ativar' : 'Desativar'} ${minusculaInicial(chave.dataset.nome || '')}?`,
            confirmar: ativar ? 'Ativar' : 'Desativar',
            cor: ativar ? '#3454d1' : '#d33',
            perigo: !ativar,
            url: `${urlBase}/${encodeURIComponent(chave.dataset.chave || '')}`,
            corpo: (codigo) => ({ ativa: ativar, codigo }),
        });
    });
}

// ── Modo (radio) -> janela do codigo ─────────────────────────────────────────

function ligarModos(raiz) {
    const urlBase = raiz.dataset.urlBase || '';

    raiz.addEventListener('change', (evento) => {
        const radio = evento.target.closest('[data-modos-seguranca] input[type="radio"]');
        if (!radio || !raiz.contains(radio) || radio.disabled) return;

        const grupo = radio.closest('[data-modos-seguranca]');
        const anterior = grupo.dataset.modoAtual || '';
        const voltar = () => {
            grupo.querySelectorAll('input[type="radio"]').forEach((r) => { r.checked = r.value === anterior; });
        };

        if (typeof window.Swal === 'undefined') {
            console.error('[seguranca] SweetAlert2 (Swal) nao carregado');
            voltar();
            return;
        }

        const conteudo = elemento('div', 'seg-janela-corpo');
        // Efeito colateral que precisa de destaque (mudar o prazo do computador autorizado cancela
        // todas as autorizacoes): bloco vermelho ANTES do efeito, e o botao vira acao de perigo.
        const alerta = radio.dataset.alerta || '';
        if (alerta !== '') {
            conteudo.append(elemento('div', 'seg-janela-alerta', alerta));
        }
        const efeito = elemento('div', 'seg-janela-efeito');
        efeito.append(elemento('p', 'mb-0', radio.dataset.efeito || ''));
        const raizCodigo = criarCodigo({ name: 'codigo', rotulo: 'Código do aplicativo autenticador', id: 'seg-janela-codigo' });
        conteudo.append(
            efeito,
            elemento('p', 'seg-janela-rotulo', 'Código do aplicativo autenticador'),
            raizCodigo,
            elemento('p', 'seg-janela-ajuda', AJUDA),
        );

        abrirJanela({
            conteudo,
            raizCodigo,
            foco: radio,
            // O texto e do item (`ItemComModos::perguntaDoModo`): exportacao, periodo da troca de senha...
            titulo: radio.dataset.pergunta || 'Confirmar a mudança?',
            confirmar: radio.dataset.botao || 'Confirmar',
            cor: alerta !== '' ? '#d33' : '#3454d1',
            perigo: alerta !== '',
            url: `${urlBase}/${encodeURIComponent(grupo.dataset.chave || '')}/modo`,
            corpo: (codigo) => ({ modo: radio.value, codigo }),
            aoCancelar: voltar,
        });
    });
}

// ── Escolha (radio ou caixinha) de um item com varias -> janela do codigo ────
//
// ADR-0038 (Confirmacao de identidade): `[data-ajustes-seguranca][data-chave]` com um
// `fieldset[data-ajuste][data-tipo][data-valor-atual]` por escolha. Caixinha manda a lista marcada;
// radio, o valor. Cancelar (ou a recusa) volta ao `data-valor-atual`; o sucesso recarrega a pagina.
// Desmarcar a ultima parte nem abre a janela: o servidor recusaria antes de olhar o codigo.

function ligarAjustes(raiz) {
    const urlBase = raiz.dataset.urlBase || '';

    raiz.addEventListener('change', (evento) => {
        const campo = evento.target.closest('[data-ajustes-seguranca] [data-ajuste] input');
        if (!campo || !raiz.contains(campo) || campo.disabled) return;

        const grupo = campo.closest('[data-ajuste]');
        const item = campo.closest('[data-ajustes-seguranca]');
        const caixas = grupo.dataset.tipo === 'caixas';
        const gravado = lerJson(grupo.dataset.valorAtual);
        const voltar = () => {
            grupo.querySelectorAll('input').forEach((opcao) => {
                opcao.checked = Array.isArray(gravado) ? gravado.includes(opcao.value) : opcao.value === gravado;
            });
        };

        if (typeof window.Swal === 'undefined') {
            console.error('[seguranca] SweetAlert2 (Swal) nao carregado');
            voltar();
            return;
        }

        const valor = caixas
            ? Array.from(grupo.querySelectorAll('input:checked')).map((opcao) => opcao.value)
            : campo.value;

        if (caixas && valor.length === 0) {
            voltar();
            window.Swal.fire({ icon: 'info', text: MENSAGENS.nenhumaParte, confirmButtonColor: '#3454d1' });
            return;
        }

        const desmarcando = caixas && !campo.checked;
        const conteudo = elemento('div', 'seg-janela-corpo');
        const efeito = elemento('div', 'seg-janela-efeito');
        efeito.append(elemento('p', 'mb-0', (desmarcando ? campo.dataset.efeitoDesmarcar : campo.dataset.efeito) || ''));
        const raizCodigo = criarCodigo({ name: 'codigo', rotulo: 'Código do aplicativo autenticador', id: 'seg-janela-codigo' });
        conteudo.append(
            efeito,
            elemento('p', 'seg-janela-rotulo', 'Código do aplicativo autenticador'),
            raizCodigo,
            elemento('p', 'seg-janela-ajuda', AJUDA),
        );

        abrirJanela({
            conteudo,
            raizCodigo,
            foco: campo,
            titulo: (desmarcando ? campo.dataset.perguntaDesmarcar : campo.dataset.pergunta) || 'Confirmar a mudança?',
            confirmar: 'Confirmar',
            cor: '#3454d1',
            perigo: false,
            url: `${urlBase}/${encodeURIComponent(item.dataset.chave || '')}/ajustes/${encodeURIComponent(grupo.dataset.ajuste || '')}`,
            corpo: (codigo) => ({ valor, codigo }),
            aoCancelar: voltar,
        });
    });
}

// ── Pedir troca de senha a toda a equipe -> janela do codigo ─────────────────
//
// Uma acao, nao uma chave: a janela pergunta QUANDO (agora ou amanha) e pede o codigo. Aqui o 6o
// digito NAO envia sozinho: a acao interrompe a equipe inteira, e quem digitasse o codigo antes de
// escolher "Amanha" pediria "Agora" sem querer. Gancho: `button[data-pedir-troca-senha][data-url][data-total]`;
// a escolha fica em `input[name="seg-quando"]`.

const QUANDO = [
    {
        valor: 'agora',
        rotulo: 'Agora',
        explicacao: 'No próximo clique de cada pessoa, o sistema para tudo e pede a senha nova.',
    },
    {
        valor: 'amanha',
        rotulo: 'Amanhã',
        explicacao: 'Hoje ninguém é interrompido. A partir da meia-noite, a troca é pedida no primeiro acesso.',
    },
];

function ligarPedidoDeTroca(raiz) {
    raiz.addEventListener('click', (evento) => {
        const botao = evento.target.closest('button[data-pedir-troca-senha]');
        if (!botao || !raiz.contains(botao) || botao.disabled) return;

        evento.preventDefault();

        if (typeof window.Swal === 'undefined') {
            console.error('[seguranca] SweetAlert2 (Swal) nao carregado');
            return;
        }

        const total = inteiroOu(botao.dataset.total, 0);
        const conteudo = elemento('div', 'seg-janela-corpo');
        const efeito = elemento('div', 'seg-janela-efeito');
        efeito.append(elemento('p', 'mb-0', total > 1
            ? `As ${total} pessoas da rede, inclusive você, vão precisar criar uma senha nova.`
            : 'Você vai precisar criar uma senha nova.'));

        const grupo = elemento('fieldset', 'seg-janela-quando');
        grupo.append(elemento('legend', 'seg-janela-rotulo', 'Quando começa'));
        QUANDO.forEach((opcao, indice) => {
            const rotulo = elemento('label', 'seg-modo');
            const radio = document.createElement('input');
            radio.type = 'radio';
            radio.name = 'seg-quando';
            radio.value = opcao.valor;
            radio.checked = indice === 0;
            const texto = elemento('span', '', opcao.rotulo);
            texto.append(elemento('small', '', opcao.explicacao));
            rotulo.append(radio, texto);
            grupo.append(rotulo);
        });

        const raizCodigo = criarCodigo({ name: 'codigo', rotulo: 'Código do aplicativo autenticador', id: 'seg-janela-codigo' });
        conteudo.append(
            efeito,
            grupo,
            elemento('p', 'seg-janela-rotulo', 'Código do aplicativo autenticador'),
            raizCodigo,
            elemento('p', 'seg-janela-ajuda', AJUDA),
        );

        abrirJanela({
            conteudo,
            raizCodigo,
            foco: botao,
            titulo: 'Pedir troca de senha a toda a equipe?',
            confirmar: 'Pedir troca',
            cor: '#d33',
            perigo: true,
            metodo: 'POST',
            envioAutomatico: false,
            url: botao.dataset.url || '',
            corpo: (codigo) => ({
                quando: conteudo.querySelector('input[name="seg-quando"]:checked')?.value || 'agora',
                codigo,
            }),
        });
    });
}

function abrirJanela(opcoes) {
    const Swal = window.Swal;
    const { conteudo, raizCodigo } = opcoes;
    const estado = { encerrada: false };
    // Por padrao o 6o digito envia (ADR-0031); o pedido de troca pede o clique (ver acima).
    const envioAutomatico = opcoes.envioAutomatico !== false;
    const painel = montarCodigo(raizCodigo, {
        aoCompletar: () => { if (envioAutomatico && !estado.encerrada) Swal.clickConfirm(); },
    });
    // Erros de antes (aqui, no "Confirme que e voce" ou no login) ja contam: a janela diz quanto resta.
    if (tentativas.restantes < tentativas.limite) painel.restantes(tentativas.restantes);
    const campo = raizCodigo.querySelector('input');
    const janela = { campo, painel, estado };

    const customClass = { popup: 'seg-janela' };
    if (opcoes.perigo) customClass.icon = 'seg-janela-icone-desligar';

    Swal.fire({
        icon: 'warning',
        titleText: opcoes.titulo,
        html: conteudo,
        showCancelButton: true,
        reverseButtons: true,
        confirmButtonText: opcoes.confirmar,
        cancelButtonText: 'Cancelar',
        confirmButtonColor: opcoes.cor,
        cancelButtonColor: '#6c757d',
        customClass,
        // Com a requisicao correndo, a janela nao fecha por Esc nem por clique fora (os botoes
        // ja estao travados): o resultado chegaria a uma janela que nao existe mais.
        allowEscapeKey: () => !Swal.isLoading(),
        allowOutsideClick: () => !Swal.isLoading(),
        onBeforeOpen: () => {
            Swal.getConfirmButton().setAttribute('data-seg-janela', 'confirmar');
            Swal.getCancelButton().setAttribute('data-seg-janela', 'cancelar');
        },
        onOpen: () => painel.focar(),
        // So fecha sem mudar nada (Cancelar, Esc, clique fora): no sucesso a pagina recarrega com
        // a janela aberta. O foco volta para a chave — no Safari o clique nao foca o botao, e o
        // SweetAlert devolveria o foco ao <body>.
        onAfterClose: () => {
            // Conta bloqueada: a sessao acabou, nao ha o que fazer nesta tela. O radio volta ao
            // modo gravado antes de sair (nada foi salvo).
            if (estado.encerrada) {
                opcoes.aoCancelar?.();
                window.location.assign(URL_LOGIN);

                return;
            }
            opcoes.aoCancelar?.();
            if (opcoes.foco.isConnected) opcoes.foco.focus();
        },
        preConfirm: () => enviar(Swal, janela, opcoes),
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
        // Item opcional (fora da nota, ADR-0037): a nota nao cai; fica so o "sem isso".
        if (!('opcional' in chave.dataset)) {
            paragrafo.append(elemento('strong', '', `A nota da sua rede cai ${chave.dataset.peso || ''} pontos.`), ' ');
        }
        paragrafo.append(typeof semIsso === 'string' ? semIsso : '');
        efeito.append(paragrafo);
    }

    const rotulo = elemento('p', 'seg-janela-rotulo', 'Código do aplicativo autenticador');
    const raizCodigo = criarCodigo({ name: 'codigo', rotulo: 'Código do aplicativo autenticador', id: 'seg-janela-codigo' });
    const ajuda = elemento('p', 'seg-janela-ajuda', AJUDA);

    conteudo.append(efeito, rotulo, raizCodigo, ajuda);

    return { conteudo, raizCodigo };
}

// ── Envio ────────────────────────────────────────────────────────────────────

/**
 * `preConfirm` da janela. Devolver `false` (depois de mostrar o erro no componente) mantem a
 * janela aberta e destrava os botoes; uma Promise que nunca resolve mantem a janela travada
 * enquanto a pagina recarrega ou sai para a confirmacao de identidade.
 */
async function enviar(Swal, janela, opcoes) {
    const { campo, painel } = janela;
    // Sessao encerrada: nada mais e enviado e o aviso do bloqueio nunca e sobrescrito.
    if (janela.estado.encerrada) return false;
    const codigo = campo.value.replace(/\D/g, '');
    if (codigo.length !== 6) return recusar(painel, MENSAGENS.formato);

    // O SweetAlert ja desabilitou Ativar/Cancelar ao clicar; o loading troca o botao pelo
    // spinner e trava o Esc (allowEscapeKey). O codigo trava e diz "Verificando…".
    Swal.showLoading();
    painel.verificando();

    let resposta;
    try {
        const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const cabecalhos = {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': token,
        };
        resposta = await fetch(opcoes.url, {
            method: opcoes.metodo || 'PATCH',
            headers: window.MN?.cabecalhosAjax ? window.MN.cabecalhosAjax(cabecalhos) : cabecalhos,
            credentials: 'same-origin',
            body: JSON.stringify(opcoes.corpo(codigo)),
        });
    } catch (erro) {
        return recusar(painel, MENSAGENS.semConexao);
    }

    // Sucesso: a nota, o nivel e a chave vem do servidor, com o aviso deixado na sessao.
    if (resposta.ok) return recarregar();

    // 401: sessao encerrada (conta bloqueada aqui ou em outro lugar, suspensa, desativada). A
    // mensagem do servidor fica na janela e a pessoa segue para o login; sem mensagem, recarrega.
    if (resposta.status === 401) {
        const mensagem = await mensagemDoServidor(resposta);
        return mensagem ? encerrar(Swal, janela, mensagem) : recarregar();
    }

    // Helper global, que ja navega: 423 leva a confirmar a identidade, o 403 com X-Troca-Senha a
    // trocar a senha e o 403 com X-Computador-Autorizado ao pedido de autorizacao do computador. A janela so diz para onde — a mensagem de identidade e so do 423 (que pode
    // ficar na pagina, sem destino valido: por isso destrava). Na troca o helper sempre navega ou
    // recarrega, entao a janela fica travada ate a pagina sair; se o Voltar a trouxer do cache do
    // navegador ainda travada, recarrega e o servidor decide (a troca, se continuar pendente).
    if (window.MN?.pedirConfirmacaoSeNecessario?.(resposta)) {
        if (resposta.status === 423) return recusar(painel, MENSAGENS.confirmarIdentidade);
        // 403 desviado: o computador perdeu a autorizacao (X-Computador-Autorizado) ou a senha vence.
        painel.informar(resposta.headers.get('X-Computador-Autorizado') === '1' ? MENSAGENS.computadorNaoLiberado : MENSAGENS.trocarSenha);
        window.addEventListener('pageshow', (evento) => {
            if (evento.persisted) window.location.reload();
        }, { once: true });

        return esperar();
    }

    // 419: o token CSRF venceu (pagina aberta ha muito tempo).
    if (resposta.status === 419) return recarregar();

    if (resposta.status === 429) return recusar(painel, MENSAGENS.muitasTentativas);

    if (resposta.status === 422) {
        const { mensagem, restantes } = await erroDeValidacao(resposta);
        if (restantes !== undefined) tentativas.restantes = restantes;

        return recusar(painel, mensagem || MENSAGENS.falha, restantes);
    }

    return recusar(painel, MENSAGENS.falha);
}

/** Mostra o erro (e as tentativas restantes) no componente e deixa o campo pronto para o proximo codigo. */
function recusar(painel, mensagem, restantes) {
    painel.erro(mensagem, restantes);

    return false;
}

/**
 * Conta bloqueada: so a mensagem do servidor fica na janela. Nada de novo envio (campo travado,
 * Confirmar escondido pelo estilo, `data-estado="encerrada"` na raiz do codigo); o Cancelar vira "Ir para o login" e fechar a janela leva ao login.
 */
function encerrar(Swal, janela, mensagem) {
    janela.estado.encerrada = true;
    janela.painel.erro(mensagem);
    janela.campo.readOnly = true;
    janela.campo.disabled = true;
    janela.campo.closest('[data-codigo-verificacao]')?.setAttribute('data-estado', 'encerrada');
    Swal.hideLoading();

    // O SweetAlert 9.7.1 mostra os botoes com `style.display` inline (vence o atributo `hidden`)
    // e reabilita depois do `preConfirm`: esconde-se pelo estilo; o `enviar` tambem recusa reenvio.
    const confirmar = Swal.getConfirmButton();
    confirmar.style.display = 'none';
    confirmar.disabled = true;

    const cancelar = Swal.getCancelButton();
    cancelar.style.display = 'inline-block';
    cancelar.disabled = false;
    cancelar.textContent = 'Ir para o login';

    return false;
}

/** `message` de um corpo JSON (401), ou null. */
async function mensagemDoServidor(resposta) {
    try {
        const dados = await resposta.json();

        return dados && typeof dados.message === 'string' && dados.message !== '' ? dados.message : null;
    } catch (erro) {
        return null;
    }
}

/** O 422 do Laravel: a primeira mensagem de `errors` (`codigo` antes de `configuracao`) e `restantes`, se vier. */
async function erroDeValidacao(resposta) {
    try {
        const dados = await resposta.json();
        const erros = dados && typeof dados === 'object' ? dados.errors : null;
        const restantes = Number.isInteger(dados?.restantes) ? dados.restantes : undefined;
        if (!erros || typeof erros !== 'object') return { mensagem: null, restantes };

        const lista = erros.codigo || erros.configuracao || Object.values(erros)[0];

        return {
            mensagem: Array.isArray(lista) && typeof lista[0] === 'string' ? lista[0] : null,
            restantes,
        };
    } catch (erro) {
        return { mensagem: null, restantes: undefined };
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

function inteiroOu(valor, padrao) {
    const n = Number.parseInt(valor ?? '', 10);

    return Number.isInteger(n) && n >= 0 ? n : padrao;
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
