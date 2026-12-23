// Pedido de aprovacao do desconto na tela de venda (ADR-0040): pedir com motivo, esperar, e salvar
// com a aprovacao. Usado por `venda-create.js`.
//
// Estados: '' (nenhum pedido), 'pendente' e 'aprovado'. Nos dois ultimos a venda fica so leitura
// (`inert`, para os campos continuarem no envio): qualquer mudanca derrubaria a aprovacao, e o
// servidor confere tudo de novo ao gravar. Recusado, vencido ou cancelado destravam.
//
// CSP com nonce (ADR-0023): nada inline. SweetAlert 9.7.1: o botao confirma com `result.value`.

const INTERVALO_MS = 5000;
const MOTIVO_MAX = 300;
const VIVAS = ['pendente', 'aprovado'];

const ERRO_DE_REDE = 'Sem conexão com o sistema. Confira a internet e tente de novo.';
const ERRO_GERAL = 'Não foi possível concluir. Tente de novo.';

/**
 * @param {object} opcoes
 * @param {HTMLFormElement} opcoes.form
 * @param {HTMLElement} opcoes.campos  a coluna que fica so leitura
 * @param {{aprovacoes: string, vendas: string}} opcoes.urls
 * @param {object|null} opcoes.pedido  o pedido em aberto ao abrir a tela
 * @param {() => {tabela: string, cobrado: string, desconto: string, limite: string}} opcoes.resumo
 * @param {() => void} opcoes.aoMudar  o estado mudou: repintar os botoes
 */
export function montarAprovacao({ form, campos, urls, pedido, resumo, aoMudar }) {
    const painel = document.getElementById('aprovacaoPainel');
    const parte = (nome) => document.querySelector('#resumoVenda [data-aprovacao="' + nome + '"]');
    const [titulo, texto, tempo, erro, acoes] = ['titulo', 'texto', 'tempo', 'erro', 'acoes'].map(parte);
    const rodapeTexto = document.getElementById('rodapeAprovacao');
    const token = (form.querySelector('input[name="_token"]') || {}).value || '';

    let atual = null; // o pedido vivo: { id, situacao, aprovador }
    let venceEm = 0; // relogio deste navegador
    let relogio = null;
    let consulta = null;
    let ocupado = false;

    // ── Servidor ──────────────────────────────────────────────────────────

    // Devolve { ok, status, dados }; `null` quando a pagina ja esta saindo (sessao encerrada etc.).
    async function chamar(url, opcoes) {
        const cabecalhos = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token };
        const resposta = await fetch(url, Object.assign({
            credentials: 'same-origin',
            headers: window.MN ? window.MN.cabecalhosAjax(cabecalhos) : cabecalhos,
        }, opcoes));

        if (window.MN && window.MN.pedirConfirmacaoSeNecessario(resposta)) return null;

        let dados = null;
        try { dados = await resposta.json(); } catch (_) { /* resposta sem JSON: fica so o status */ }

        return { ok: resposta.ok && dados !== null, status: resposta.status, dados: dados || {} };
    }

    function mensagemDe(resposta) {
        if (resposta.status === 419) return 'Esta página ficou aberta por muito tempo. Recarregue e tente de novo.';
        if (resposta.status === 429) return 'Muitas tentativas seguidas. Espere um minuto e tente de novo.';
        if (resposta.status === 403) return 'Você não tem permissão para fazer isso.';
        if (resposta.status !== 422) return ERRO_GERAL;

        const erros = Object.values(resposta.dados.errors || {}).flat();

        return erros.length ? erros.join(' ') : (resposta.dados.message || ERRO_GERAL);
    }

    // ── Tela ──────────────────────────────────────────────────────────────

    function mostrarErro(mensagem) {
        erro.textContent = mensagem || '';
        erro.hidden = !mensagem;
    }

    function mostrarTempo() {
        const segundos = Math.max(0, Math.ceil((venceEm - Date.now()) / 1000));
        const relogioTexto = Math.floor(segundos / 60) + ':' + String(segundos % 60).padStart(2, '0');

        if (atual.situacao === 'aprovado') {
            tempo.textContent = segundos > 0 ? 'Salve em até ' + relogioTexto + '.' : 'Conferindo a aprovação…';
            rodapeTexto.textContent = 'Desconto aprovado · ' + relogioTexto;
            // Aprovado nao consulta sozinho: so quando o prazo acaba.
            if (segundos === 0) agendarConsulta();
        } else {
            tempo.textContent = segundos > 0 ? 'O pedido vale por mais ' + relogioTexto + '.' : 'Conferindo o pedido…';
            rodapeTexto.textContent = 'Aguardando aprovação · ' + relogioTexto;
        }
    }

    function pintar(estado, tituloTexto, corpo) {
        painel.dataset.estado = estado;
        painel.hidden = false;
        titulo.textContent = tituloTexto;
        texto.textContent = corpo;
        acoes.hidden = !atual;
        tempo.hidden = !atual;
        mostrarErro('');
    }

    function parar() {
        window.clearInterval(relogio);
        window.clearTimeout(consulta);
        relogio = null;
        consulta = null;
    }

    function campoDaAprovacao(id) {
        let campo = form.querySelector('input[name="aprovacao_id"]');

        if (id === null) {
            if (campo) campo.remove();
            return;
        }
        if (!campo) {
            campo = document.createElement('input');
            campo.type = 'hidden';
            campo.name = 'aprovacao_id';
            form.appendChild(campo);
        }
        campo.value = String(id);
    }

    // A venda fica travada (pedido vivo) ou volta a ser editavel.
    function assumir(dados) {
        const vivo = dados && VIVAS.includes(dados.situacao);

        parar();
        atual = vivo ? dados : null;
        campos.inert = !!vivo;
        campos.toggleAttribute('aria-disabled', !!vivo);
        form.dataset.aprovacao = vivo ? dados.situacao : '';
        campoDaAprovacao(vivo && dados.situacao === 'aprovado' ? dados.id : null);

        if (vivo) {
            venceEm = Date.now() + dados.segundos_restantes * 1000;

            if (dados.situacao === 'aprovado') {
                pintar('aprovado', dados.aprovador ? 'Desconto aprovado por ' + dados.aprovador : 'Desconto aprovado',
                    'Salve a venda como está. Se mudar alguma coisa, será preciso pedir de novo.');
            } else {
                pintar('pendente', 'Aguardando aprovação…', 'Quem aprova já recebeu o pedido. Esta tela avisa quando houver resposta.');
                agendarConsulta();
            }
            mostrarTempo();
            relogio = window.setInterval(mostrarTempo, 1000);
        } else {
            rodapeTexto.textContent = '';
        }

        aoMudar();
    }

    // Encerrou sem aprovar: destrava e diz por que, no painel e numa janela (no celular o painel
    // fica no fim da pagina).
    function encerrar(dados) {
        assumir(null);

        const avisos = {
            recusado: ['Desconto recusado' + (dados.aprovador ? ' por ' + dados.aprovador : ''), dados.motivo_recusa ? 'Motivo: ' + dados.motivo_recusa : '', 'error'],
            vencido: ['Ninguém aprovou a tempo', 'O pedido venceu. Você pode ajustar a venda ou pedir de novo.', 'warning'],
            aprovacaoVencida: ['A aprovação venceu', 'Ela valia por 15 minutos. Peça de novo para salvar com este desconto.', 'warning'],
        };
        const aviso = avisos[dados.situacao === 'vencido' && dados.eraAprovado ? 'aprovacaoVencida' : dados.situacao]
            || ['Pedido encerrado', 'Este pedido de desconto não vale mais. Você pode ajustar a venda ou pedir de novo.', 'info'];

        pintar('encerrado', aviso[0], aviso[1]);
        window.Swal.fire({ icon: aviso[2], titleText: aviso[0], text: aviso[1], confirmButtonText: 'Entendi', confirmButtonColor: '#3454d1' });
    }

    // Outra aba ja salvou esta venda: nada mais a fazer aqui.
    function jaSalva() {
        parar();
        window.Swal.fire({
            icon: 'info', titleText: 'Esta venda já foi salva', text: 'Ela foi registrada com a aprovação em outra janela.',
            confirmButtonText: 'Ver vendas', confirmButtonColor: '#3454d1', allowOutsideClick: false, allowEscapeKey: false,
        }).then(() => { window.location.href = urls.vendas; });
    }

    function receber(dados) {
        if (dados.situacao === 'usado') { jaSalva(); return; }
        if (!VIVAS.includes(dados.situacao)) {
            encerrar(Object.assign({ eraAprovado: atual !== null && atual.situacao === 'aprovado' }, dados));
            return;
        }
        if (atual === null || dados.situacao !== atual.situacao) {
            assumir(dados);
            return;
        }
        // Mesma situacao: so acerta o relogio (o do computador pode estar errado ou ter dormido).
        venceEm = Date.now() + dados.segundos_restantes * 1000;
        if (dados.situacao === 'pendente') agendarConsulta();
    }

    // ── Espera ────────────────────────────────────────────────────────────

    function agendarConsulta() {
        if (consulta === null) consulta = window.setTimeout(consultar, INTERVALO_MS);
    }

    async function consultar() {
        const id = atual && atual.id;
        consulta = null;
        if (!id) return;

        try {
            const resposta = await chamar(urls.aprovacoes + '/' + id + '/situacao');

            // A pessoa cancelou (ou esta cancelando) enquanto a resposta vinha.
            if (ocupado || !atual || atual.id !== id) return;
            if (resposta && resposta.ok) { receber(resposta.dados); return; }
            if (resposta && resposta.status === 404) { encerrar({ situacao: 'encerrado' }); return; }
        } catch (_) {
            // Sem conexao por um instante: tenta de novo na proxima volta.
        }

        if (atual && atual.id === id) agendarConsulta();
    }

    // ── Acoes de quem vende ───────────────────────────────────────────────

    async function cancelar() {
        if (!atual || ocupado) return false;

        ocupado = true;
        mostrarErro('');

        try {
            const resposta = await chamar(urls.aprovacoes + '/' + atual.id + '/cancelar', { method: 'POST' });

            if (resposta === null) return false;
            if (resposta.ok && resposta.dados.situacao === 'usado') { jaSalva(); return false; }
            // 404: o pedido ja nao existe para esta pessoa, o que da no mesmo que cancelado.
            if (resposta.ok || resposta.status === 404) return true;
            mostrarErro(mensagemDe(resposta));
        } catch (_) {
            mostrarErro(ERRO_DE_REDE);
        } finally {
            ocupado = false;
        }

        // Nao cancelou: a espera continua (uma consulta pode ter sido descartada no meio).
        if (atual && atual.situacao === 'pendente') agendarConsulta();

        return false;
    }

    function perguntar(tituloTexto, corpo, confirmar) {
        return window.Swal.fire({
            icon: 'warning', titleText: tituloTexto, text: corpo, showCancelButton: true, reverseButtons: true,
            confirmButtonText: confirmar, cancelButtonText: 'Voltar', confirmButtonColor: '#3454d1', cancelButtonColor: '#6c757d',
        }).then((resultado) => !!(resultado && resultado.value));
    }

    async function editar() {
        // Pendente cancela direto; ja aprovado, a pessoa perderia a aprovacao sem saber.
        if (atual && atual.situacao === 'aprovado'
            && !await perguntar('Editar a venda?', 'O desconto já foi aprovado. Se editar, a aprovação é cancelada e será preciso pedir de novo.', 'Editar venda')) return;

        if (await cancelar()) {
            assumir(null);
            painel.hidden = true;
            campos.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    async function desistir() {
        if (await perguntar('Desistir da venda?', 'O pedido de desconto é cancelado e a venda não será salva.', 'Desistir da venda') && await cancelar()) {
            parar();
            window.location.href = urls.vendas;
        }
    }

    // O pedido: o resumo, o motivo e o envio, na mesma janela. O erro do servidor aparece nela.
    function pedir() {
        if (atual || ocupado) return;

        const valores = resumo();
        const corpo = document.createElement('div');
        corpo.className = 'mn-pedido';
        [['Total de tabela', valores.tabela], ['Total cobrado', valores.cobrado], ['Desconto', valores.desconto], ['Seu limite', valores.limite]].forEach(([rotulo, valor]) => {
            const linha = document.createElement('div');
            linha.className = 'mn-pedido-linha';
            [rotulo, valor].forEach((conteudo) => {
                const celula = document.createElement('span');
                celula.textContent = conteudo;
                linha.appendChild(celula);
            });
            corpo.appendChild(linha);
        });

        const rotulo = document.createElement('label');
        rotulo.className = 'form-label mt-3';
        rotulo.htmlFor = 'motivoDoDesconto';
        rotulo.textContent = 'Por que este desconto?';
        const motivo = document.createElement('textarea');
        motivo.id = 'motivoDoDesconto';
        motivo.className = 'form-control';
        motivo.rows = 3;
        motivo.maxLength = MOTIVO_MAX;
        motivo.placeholder = 'Ex.: cliente antiga, levou três produtos';
        corpo.append(rotulo, motivo);

        const recusar = (mensagem) => {
            // `showValidationMessage` recebe HTML: o texto do servidor entra escapado.
            const seguro = document.createElement('div');
            seguro.textContent = mensagem;
            window.Swal.showValidationMessage(seguro.innerHTML);

            return false;
        };

        window.Swal.fire({
            titleText: 'Pedir aprovação do desconto',
            html: corpo,
            showCancelButton: true,
            reverseButtons: true,
            confirmButtonText: 'Enviar pedido',
            cancelButtonText: 'Voltar',
            confirmButtonColor: '#3454d1',
            cancelButtonColor: '#6c757d',
            showLoaderOnConfirm: true,
            allowEscapeKey: () => !window.Swal.isLoading(),
            allowOutsideClick: () => !window.Swal.isLoading(),
            onOpen: () => motivo.focus(),
            preConfirm: async () => {
                if (motivo.value.trim() === '') {
                    motivo.focus();
                    return recusar('Escreva o motivo do desconto.');
                }

                const dados = new FormData(form);
                dados.set('motivo', motivo.value.trim());

                try {
                    const resposta = await chamar(urls.aprovacoes, { method: 'POST', body: dados });

                    if (resposta === null) return recusar('Aguarde…');

                    return resposta.ok ? resposta.dados : recusar(mensagemDe(resposta));
                } catch (_) {
                    return recusar(ERRO_DE_REDE);
                }
            },
        }).then((resultado) => {
            if (!resultado || !resultado.value || !resultado.value.id) return;

            assumir(resultado.value);
            // Depois que a janela devolve o foco ao botao (que acabou de sumir).
            window.setTimeout(() => {
                painel.scrollIntoView({ behavior: 'smooth', block: 'center' });
                painel.focus({ preventScroll: true });
            }, 200);
        });
    }

    document.querySelectorAll('[data-aprovacao-editar]').forEach((botao) => botao.addEventListener('click', editar));
    document.querySelectorAll('[data-aprovacao-desistir]').forEach((botao) => botao.addEventListener('click', desistir));

    // Voltou do cache do navegador (botao Voltar) com um pedido na tela: o estado pode ser velho.
    window.addEventListener('pageshow', (evento) => {
        if (evento.persisted && atual) window.location.reload();
    });

    return {
        pedir,
        /** Chamar depois que a tela terminou de se montar. */
        retomar: () => { if (pedido) assumir(pedido); },
        situacao: () => (atual ? atual.situacao : ''),
        /** A pessoa voltou a mexer na venda: a resposta anterior sai da frente. */
        esquecerResposta: () => { if (!atual) painel.hidden = true; },
    };
}
