import Calendar from '@toast-ui/calendar';
import '@toast-ui/calendar/dist/toastui-calendar.min.css';

// Helpers de AJAX do public/js/mn-admin.js (window.MN, carregado antes no layout): cabecalho
// dos sinais do GuardaBot e 423 ("confirme que e voce" leva para a tela). Lidos a cada
// chamada; sem eles, a chamada segue como antes.
const cabecalhosAjax = (cabecalhos) => (window.MN?.cabecalhosAjax ? window.MN.cabecalhosAjax(cabecalhos) : cabecalhos);
const pediuConfirmacao = (resp) => Boolean(window.MN?.pedirConfirmacaoSeNecessario?.(resp));

document.addEventListener('DOMContentLoaded', function () {
    const calendarEl = document.getElementById('calendar');
    if (!calendarEl) return;

    const eventsUrl = calendarEl.dataset.eventsUrl;
    const criarUrl = calendarEl.dataset.criarUrl;
    const reagendarTemplate = calendarEl.dataset.reagendarTemplate;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;

    let motivosSemCobranca = [];
    try {
        motivosSemCobranca = JSON.parse(calendarEl.dataset.motivosSemCobranca || '[]');
    } catch (e) {
        console.error('Motivos de não cobrança inválidos:', e);
    }

    // A grade desenha o expediente configurado da unidade. O 8–21 que estava
    // fixo aqui nunca teve relação com o horário real de ninguém.
    const horaInicial = parseInt(calendarEl.dataset.horaInicial, 10);
    const horaFinal = parseInt(calendarEl.dataset.horaFinal, 10);
    const podeForcarHorario = calendarEl.dataset.podeForcarHorario === '1';

    // O que esta pessoa pode fazer na agenda, calculado no servidor pelas mesmas regras das
    // rotas (AgendaController@index): `criar`, `editar` (confirmar, finalizar, reagendar),
    // `cancelar` e `cobrar` (finalizar e cobrar). A tela so oferece a acao que a rota aceita;
    // a rota continua decidindo. Ausente ou ilegivel = nada liberado.
    let permissoes = {};
    try {
        permissoes = JSON.parse(calendarEl.dataset.permissoes || '{}') || {};
    } catch (e) {
        console.error('Permissões da agenda inválidas:', e);
    }
    const pode = (acao) => permissoes[acao] === true;

    let atendenteCalendars = [];
    let eventosCache = [];
    let janelaAtual = {
        inicio: Number.isFinite(horaInicial) ? horaInicial : 8,
        fim: Number.isFinite(horaFinal) ? horaFinal : 21,
    };

    // O Toast UI rotula os dias em ingles por padrao ("Mon", "Tue", ...) e nao
    // olha o locale do navegador. O array comeca no DOMINGO — indice 0 e domingo
    // mesmo com `startDayOfWeek: 1`, que so gira a exibicao.
    const DIAS_DA_SEMANA = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

    const calendar = new Calendar(calendarEl, {
        defaultView: 'week',
        isReadOnly: false,
        useFormPopup: false,
        useDetailPopup: false,
        // Selecionar um horario vazio abre o "Novo agendamento": sem `criar`, a grade nao
        // seleciona. O arrasto dos eventos ja vem travado do servidor (`isReadOnly` no JSON).
        gridSelection: pode('criar'),
        // Ligado por padrao, o Toast UI manda um ping de estatistica ao Google
        // Analytics (um <img> externo) — vazamento de uso que a CSP bloquearia (img-src).
        usageStatistics: false,
        week: {
            startDayOfWeek: 1,
            dayNames: DIAS_DA_SEMANA,
            hourStart: Number.isFinite(horaInicial) ? horaInicial : 8,
            hourEnd: Number.isFinite(horaFinal) ? horaFinal : 21,
            taskView: false,
            eventView: ['time'],
        },
        month: {
            startDayOfWeek: 1,
            dayNames: DIAS_DA_SEMANA,
        },
        template: {
            time(event) {
                const start = new Date(event.start).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
                return `<strong>${start}</strong> ${event.title}`;
            },
            // O que a biblioteca escreve sozinha, em ingles: o "N more" dos dias
            // cheios (mes e semana) e o popup que ele abre.
            monthGridHeaderExceed: (quantos) => `+${quantos} mais`,
            monthGridFooterExceed: (quantos) => `+${quantos} mais`,
            weekGridFooterExceed: (quantos) => `+${quantos} mais`,
            monthMoreClose: () => 'Fechar',
            collapseBtnTitle: () => 'Recolher',
            // A regua de horas vinha em 12h americano ("8 am", "12 pm"). Aqui
            // hora e 24h — e o expediente na barra lateral ja fala essa lingua.
            //
            // Nesses templates `time` e um TZDate do Toast UI, NAO um Date: tem
            // getHours()/getMinutes(), mas nao toLocale*(). Um override do rotulo
            // da linha do "agora" chamava toLocaleTimeString — o render lancava
            // sempre que o horario atual estava na grade, e a agenda congelava na
            // semana corrente (setas mudavam o titulo, a grade nao). O padrao da
            // biblioteca para esse rotulo ja e "HH:mm", entao ele fica sem override.
            timegridDisplayPrimaryTime: ({ time }) => `${String(time.getHours()).padStart(2, '0')}:00`,
        },
    });

    /**
     * Envia uma escrita da agenda tratando o "fora do expediente".
     *
     * Conflito de horário é um não seco. Fora do expediente é uma pergunta: o
     * servidor devolve 422 com `codigo: fora_expediente`, e quem tem permissão
     * de encaixe reenvia com `forcar_horario`. Quem não tem só vê a recusa —
     * por isso a decisão de perguntar mora aqui e não no servidor.
     *
     * Retorna a resposta ok, ou `null` quando o usuário desistiu do encaixe ou
     * está indo confirmar a identidade (423).
     */
    async function enviarComEncaixe(url, method, corpo) {
        const enviar = (payload) => fetch(url, {
            method,
            headers: cabecalhosAjax({
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf,
                'X-Requested-With': 'XMLHttpRequest',
                Accept: 'application/json',
            }),
            body: JSON.stringify(payload),
        });

        let resp = await enviar(corpo);
        if (resp.ok) return resp;
        if (pediuConfirmacao(resp)) return null;

        let err = await resp.json().catch(() => ({}));

        if (resp.status === 422 && err.codigo === 'fora_expediente' && podeForcarHorario) {
            const confirmado = await confirmarEncaixe(err.message);
            if (!confirmado) return null;

            resp = await enviar(Object.assign({}, corpo, { forcar_horario: true }));
            if (resp.ok) return resp;
            if (pediuConfirmacao(resp)) return null;

            err = await resp.json().catch(() => ({}));
        }

        throw new Error(err.message || 'Erro na operação');
    }

    function confirmarEncaixe(mensagem) {
        return new Promise((resolve) => {
            Swal.fire({
                title: 'Fora do expediente',
                text: `${mensagem} Deseja encaixar mesmo assim?`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Encaixar',
                cancelButtonText: 'Voltar',
                confirmButtonColor: '#e49e3d',
            }).then(function (result) {
                // O SweetAlert2 do tema e anterior ao `isConfirmed`: resolve com
                // `{value: true}`. Aceitar os dois sobrevive a uma atualizacao.
                resolve(!!(result && (result.value === true || result.isConfirmed === true)));
            });
        });
    }

    // ——— Carregar eventos ———
    /** `2026-08-30 23:59:59` — hora de parede, que e como o banco guarda. */
    function paraServidor(data, hora) {
        const pad = (n) => String(n).padStart(2, '0');
        return `${data.getFullYear()}-${pad(data.getMonth() + 1)}-${pad(data.getDate())} ${hora}`;
    }

    async function carregarEventos() {
        const inicio = calendar.getDateRangeStart().toDate();
        const fim = calendar.getDateRangeEnd().toDate();

        /*
         * Nada de `toISOString()` aqui, por dois motivos que se somavam:
         *
         * 1. Ele converte para UTC. A app roda em UTC e os agendamentos sao
         *    gravados como hora de parede, entao a meia-noite local virava
         *    03:00Z e a janela inteira andava 3 horas.
         * 2. `getDateRangeEnd()` devolve o ULTIMO DIA as 00:00, nao o fim dele.
         *
         * Juntos, faziam o ultimo dia da semana nunca carregar: a busca terminava
         * antes de ele comecar. Domingo aparecia vazio toda semana, e qualquer
         * atendimento nele — encaixe ou nao — sumia da tela sem deixar rastro.
         */
        const url = `${eventsUrl}?start=${encodeURIComponent(paraServidor(inicio, '00:00:00'))}`
            + `&end=${encodeURIComponent(paraServidor(fim, '23:59:59'))}`;

        try {
            const resp = await fetch(url, { headers: cabecalhosAjax({ Accept: 'application/json' }) });
            if (pediuConfirmacao(resp)) return;
            if (!resp.ok) throw new Error('HTTP ' + resp.status);
            const data = await resp.json();

            atendenteCalendars = data.calendars || [];
            eventosCache = data.events || [];
            calendar.setCalendars(atendenteCalendars);
            renderEventos();
            renderFiltrosAtendente();
        } catch (e) {
            console.error('Erro ao carregar agendamentos:', e);
        }
    }

    /**
     * Abre a janela de horas o suficiente para caber TODO atendimento carregado.
     *
     * A grade e desenhada a partir do expediente da unidade (±1h de folga), e o
     * Toast UI simplesmente nao desenha o que cai fora de `hourStart`/`hourEnd`.
     * O efeito era o pior possivel: um encaixe as 20:00 — justamente o caso que
     * o ADR-0019 existe para permitir — era criado, vinha no JSON e ficava
     * INVISIVEL na agenda. O atendimento existia e a tela dizia que nao.
     *
     * Esticar so quando precisa mantem a semana comum enxuta: desenhar 00:00–24:00
     * sempre espremeria o horario util todo dia por causa da excecao.
     */
    function ajustarJanelaAosEventos(eventos) {
        const base = {
            inicio: Number.isFinite(horaInicial) ? horaInicial : 8,
            fim: Number.isFinite(horaFinal) ? horaFinal : 21,
        };

        let menor = base.inicio;
        let maior = base.fim;

        eventos.forEach((ev) => {
            const ini = new Date(ev.start);
            const fim = new Date(ev.end);
            menor = Math.min(menor, ini.getHours());
            // Minuto > 0 precisa da hora seguinte inteira, senao o evento fica
            // cortado no rodape da grade: 20:30 exige que a grade va ate 21.
            maior = Math.max(maior, fim.getMinutes() > 0 ? fim.getHours() + 1 : fim.getHours());
        });

        menor = Math.max(0, menor);
        maior = Math.min(24, maior);

        if (menor === janelaAtual.inicio && maior === janelaAtual.fim) return;

        janelaAtual = { inicio: menor, fim: maior };
        calendar.setOptions({ week: { hourStart: menor, hourEnd: maior } });
    }

    function renderEventos() {
        const statusAtivos = Array.from(document.querySelectorAll('.filtro-status:checked')).map((c) => c.value);
        const visiveis = statusAtivos.length
            ? eventosCache.filter((ev) => statusAtivos.includes(ev.raw?.status))
            : eventosCache;

        // Antes de desenhar: a grade precisa ter altura para o que vai entrar.
        ajustarJanelaAosEventos(visiveis);

        calendar.clear();
        calendar.createEvents(visiveis);
    }

    // ——— Sidebar: filtros de atendente ———
    function renderFiltrosAtendente() {
        const container = document.getElementById('filtros-atendentes');
        if (!container) return;

        container.innerHTML = atendenteCalendars.map((c) => `
            <div class="form-check d-flex align-items-center gap-2 py-1">
                <input class="form-check-input filtro-atendente" type="checkbox"
                       id="filtro-at-${c.id}" value="${c.id}" checked>
                <label class="form-check-label d-flex align-items-center flex-grow-1" for="filtro-at-${c.id}">
                    <span class="d-inline-block rounded-circle me-2"
                          style="width:12px;height:12px;background:${c.backgroundColor};"></span>
                    ${escapeHtml(c.name)}
                </label>
            </div>
        `).join('');

        container.querySelectorAll('.filtro-atendente').forEach((cb) => {
            cb.addEventListener('change', () => {
                calendar.setCalendarVisibility(cb.value, cb.checked);
            });
        });

        const todos = document.getElementById('filtro-todos');
        if (todos) {
            todos.onchange = () => {
                container.querySelectorAll('.filtro-atendente').forEach((cb) => {
                    cb.checked = todos.checked;
                    calendar.setCalendarVisibility(cb.value, todos.checked);
                });
            };
        }
    }

    // ——— Sidebar: filtros de status ———
    document.querySelectorAll('.filtro-status').forEach((cb) => {
        cb.addEventListener('change', renderEventos);
    });

    // ——— Toolbar ———
    document.getElementById('cal-prev')?.addEventListener('click', () => { calendar.prev(); atualizarRange(); carregarEventos(); });
    document.getElementById('cal-next')?.addEventListener('click', () => { calendar.next(); atualizarRange(); carregarEventos(); });
    document.getElementById('cal-today')?.addEventListener('click', () => { calendar.today(); atualizarRange(); carregarEventos(); });
    document.querySelectorAll('[data-view]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const view = btn.dataset.view;
            calendar.changeView(view);
            document.querySelectorAll('[data-view]').forEach((b) => b.classList.remove('active'));
            btn.classList.add('active');
            atualizarRange();
            carregarEventos();
        });
    });

    function atualizarRange() {
        const range = document.getElementById('cal-range');
        if (!range) return;
        const ini = calendar.getDateRangeStart().toDate();
        const fim = calendar.getDateRangeEnd().toDate();
        const fmt = (d) => d.toLocaleDateString('pt-BR', { day: '2-digit', month: 'short', year: 'numeric' });
        range.textContent = `${fmt(ini)} – ${fmt(fim)}`;
    }

    // ——— Criar evento ao selecionar no calendário ———
    calendar.on('selectDateTime', (info) => {
        calendar.clearGridSelections();
        if (!pode('criar')) return;
        const inicio = info.start instanceof Date ? info.start : new Date(info.start);
        abrirModalCriar(inicio);
    });

    /*
     * O modal de criação tem DUAS portas: clicar num horário da grade e o botão
     * "Novo Agendamento" da sidebar — este último é Bootstrap puro
     * (`data-bs-toggle="modal"`), não passa por JS nenhum.
     *
     * O submit é ligado UMA vez, aqui. Enquanto ele morava dentro de
     * `abrirModalCriar`, só a porta do calendário saía com handler: pela
     * sidebar o formulário abria sem `onsubmit` e, como ele não tem `action`
     * nem `method`, o clique em "Agendar" virava um GET nativo para a própria
     * URL. A página recarregava, o modal fechava, os dados viravam query string
     * e nada era criado — sem erro no console e sem nada no servidor.
     */
    const modalCriarEl = document.getElementById('modalNovoAgendamento');

    if (modalCriarEl) {
        const formCriar = modalCriarEl.querySelector('form');

        // Limpa ao fechar, não ao abrir: a porta do calendário preenche o
        // `inicio` ANTES de mostrar, e um reset no `show` apagaria justamente o
        // horário que o usuário acabou de clicar.
        modalCriarEl.addEventListener('hidden.bs.modal', () => formCriar.reset());

        formCriar.addEventListener('submit', async (e) => {
            e.preventDefault();
            const data = Object.fromEntries(new FormData(formCriar).entries());

            // `required` mora nos campos de texto da busca, mas quem vai para o
            // servidor são os ids escondidos — e `required` em input `hidden` é
            // inerte por especificação. Sem esta guarda, digitar "Maria" sem
            // escolher ninguém da lista manda cliente_id vazio e volta um 422
            // que não explica o que fazer.
            if (!data.cliente_id || !data.servico_id) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Escolha na lista',
                    text: 'Selecione o cliente e o serviço nas sugestões — digitar o nome não basta.',
                });
                return;
            }

            try {
                const resp = await enviarComEncaixe(criarUrl, 'POST', data);
                if (!resp) return; // desistiu do encaixe: modal segue aberto
                bootstrap.Modal.getOrCreateInstance(modalCriarEl).hide();
                carregarEventos();
            } catch (err) {
                Swal.fire({ icon: 'error', title: 'Não foi possível agendar', text: err.message });
            }
        });
    }

    function abrirModalCriar(inicio) {
        if (!modalCriarEl) return;

        const form = modalCriarEl.querySelector('form');
        form.reset();
        const pad = (n) => String(n).padStart(2, '0');
        const iso = `${inicio.getFullYear()}-${pad(inicio.getMonth() + 1)}-${pad(inicio.getDate())}T${pad(inicio.getHours())}:${pad(inicio.getMinutes())}`;
        form.querySelector('[name="inicio"]').value = iso;

        bootstrap.Modal.getOrCreateInstance(modalCriarEl).show();
    }

    // ——— Drag-drop reagendar ———
    calendar.on('beforeUpdateEvent', async (info) => {
        const { event, changes } = info;
        if (!changes || (!changes.start && !changes.end)) return;

        // Reagendar exige `editar`. O servidor ja manda os eventos travados para quem nao
        // pode; se algum arrasto escapar, o evento volta ao lugar gravado.
        if (!pode('editar')) {
            carregarEventos();

            return;
        }

        const novoInicio = changes.start ? changes.start.toDate() : event.start.toDate();
        const novoFim = changes.end ? changes.end.toDate() : event.end.toDate();
        const url = reagendarTemplate.replace('__ID__', event.id);

        try {
            const resp = await enviarComEncaixe(url, 'PATCH', {
                inicio: toLocalIso(novoInicio),
                fim: toLocalIso(novoFim),
            });

            // Recusado ou desistido: recarrega para o evento voltar ao lugar em
            // vez de ficar onde o arrasto o largou — a tela mentiria sobre o que
            // esta gravado.
            if (!resp) {
                carregarEventos();

                return;
            }

            calendar.updateEvent(event.id, event.calendarId, changes);
        } catch (err) {
            Swal.fire({ icon: 'error', title: 'Não foi possível reagendar', text: err.message });
            carregarEventos();
        }
    });

    function toLocalIso(d) {
        const pad = (n) => String(n).padStart(2, '0');
        return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}:00`;
    }

    // ——— Click em evento: mostra detalhes ———
    calendar.on('clickEvent', (info) => {
        abrirModalDetalhes(info.event);
    });

    function abrirModalDetalhes(ev) {
        const props = ev.raw || {};
        const inicioDate = new Date(ev.start);
        const fimDate = new Date(ev.end);
        const dataTexto = inicioDate.toLocaleDateString('pt-BR', { weekday: 'long', day: '2-digit', month: 'long', year: 'numeric' });
        const horaInicio = inicioDate.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
        const horaFim = fimDate.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });

        const corStatus = {
            agendado: 'info',
            confirmado: 'primary',
            finalizado: 'success',
            cancelado: 'danger',
        }[props.status] || 'secondary';

        // O desfecho financeiro do atendimento e explicito: quem ja tem titulo
        // so finaliza; quem nao tem escolhe entre cobrar ou registrar por que
        // nao cobrou. "Finalizar" mudo era o que fazia atendimento virar
        // historico sem nunca virar receita.
        const jaCobrado = props.situacao === 'a_receber' || props.situacao === 'pago';
        const emAberto = props.status === 'agendado' || props.status === 'confirmado';

        let actionsHtml = '';
        if (emAberto) {
            const botoes = [];

            // Cada botao so aparece para quem a rota correspondente aceita (ver `permissoes`).
            if (props.status === 'agendado' && pode('editar')) {
                botoes.push('<button type="button" class="btn btn-primary" data-acao="confirmar"><i class="feather-check-circle me-1"></i>Confirmar</button>');
            }

            if (jaCobrado) {
                if (pode('editar')) {
                    botoes.push('<button type="button" class="btn btn-success" data-acao="finalizar"><i class="feather-flag me-1"></i>Finalizar</button>');
                }
            } else {
                if (pode('cobrar')) {
                    botoes.push('<button type="button" class="btn btn-success" data-acao="cobrar"><i class="feather-dollar-sign me-1"></i>Finalizar e cobrar</button>');
                }
                if (pode('editar')) {
                    botoes.push('<button type="button" class="btn btn-outline-secondary" data-acao="finalizar-sem-cobrar"><i class="feather-gift me-1"></i>Finalizar sem cobrar</button>');
                }
            }

            if (pode('editar')) {
                botoes.push('<button type="button" class="btn btn-warning" data-acao="reagendar"><i class="feather-calendar me-1"></i>Reagendar</button>');
            }
            if (pode('cancelar')) {
                botoes.push('<button type="button" class="btn btn-outline-danger" data-acao="cancelar"><i class="feather-x-circle me-1"></i>Cancelar</button>');
            }

            actionsHtml = botoes.join('');
        }

        Swal.fire({
            // titleText (e nao title): o titulo e nome do cliente + servico, texto do cadastro; a
            // 9.7.1 trata `title` como HTML.
            titleText: ev.title,
            customClass: { popup: 'swal-agenda' },
            width: 520,
            showConfirmButton: false,
            showCloseButton: true,
            html: `
                <div class="swal-status mb-3">
                    <span class="swal-status-pill bg-soft-${corStatus} text-${corStatus}">
                        <span class="dot bg-${corStatus}"></span>${escapeHtml(props.status_label || props.status)}
                    </span>
                    <span class="swal-status-pill bg-soft-${props.situacao_cor || 'secondary'} text-${props.situacao_cor || 'secondary'} ms-2">
                        <span class="dot bg-${props.situacao_cor || 'secondary'}"></span>${escapeHtml(props.situacao_label || '—')}
                    </span>
                    ${props.fora_expediente ? '<span class="swal-status-pill bg-soft-warning text-warning ms-2"><span class="dot bg-warning"></span>Encaixe</span>' : ''}
                </div>
                <div class="swal-info">
                    <div class="swal-info-row"><span class="label">Cliente</span><span class="value">${escapeHtml(props.cliente || '-')}</span></div>
                    <div class="swal-info-row"><span class="label">Serviço</span><span class="value">${escapeHtml(props.servico || '-')}</span></div>
                    <div class="swal-info-row"><span class="label">Atendente</span><span class="value">${escapeHtml(props.atendente || '-')}</span></div>
                    <div class="swal-info-row"><span class="label">Data</span><span class="value">${dataTexto}</span></div>
                    <div class="swal-info-row"><span class="label">Horário</span><span class="value">${horaInicio} – ${horaFim}</span></div>
                    <div class="swal-info-row"><span class="label">Valor</span><span class="value">R$ ${formatarValor(props.valor)}</span></div>
                    ${props.motivo_sem_cobranca ? `<div class="swal-info-row"><span class="label">Não cobrado</span><span class="value">${escapeHtml(props.motivo_sem_cobranca)}</span></div>` : ''}
                </div>
                ${props.observacoes ? `<div class="swal-obs"><strong>Observações:</strong> ${escapeHtml(props.observacoes)}</div>` : ''}
                ${actionsHtml ? `<div class="swal-actions">${actionsHtml}</div>` : ''}
            `,
            onOpen: function (popup) {
                popup.querySelectorAll('[data-acao]').forEach((btn) => {
                    btn.addEventListener('click', function () {
                        const acao = this.dataset.acao;
                        if (acao === 'reagendar') {
                            Swal.close();
                            abrirModalReagendar(ev);
                        } else if (acao === 'cancelar') {
                            confirmarCancelamento(props);
                        } else if (acao === 'confirmar') {
                            executarAcao(props.confirmar_url, 'Agendamento confirmado!');
                        } else if (acao === 'finalizar') {
                            executarAcao(props.finalizar_url, 'Agendamento finalizado!');
                        } else if (acao === 'cobrar') {
                            // A cobranca acontece na tela de venda: la mora o
                            // split de formas, o crediario e o preview do carne.
                            window.location.href = props.cobrar_url;
                        } else if (acao === 'finalizar-sem-cobrar') {
                            Swal.close();
                            abrirModalSemCobranca(props);
                        }
                    });
                });
            },
        });
    }

    async function executarAcao(url, msgSucesso, corpo) {
        try {
            const resp = await fetch(url, {
                method: 'PATCH',
                headers: cabecalhosAjax(Object.assign(
                    {
                        'X-CSRF-TOKEN': csrf,
                        'X-Requested-With': 'XMLHttpRequest',
                        Accept: 'application/json',
                    },
                    corpo ? { 'Content-Type': 'application/json' } : {},
                )),
                body: corpo ? JSON.stringify(corpo) : undefined,
            });
            if (pediuConfirmacao(resp)) return;
            if (!resp.ok) {
                const err = await resp.json().catch(() => ({}));
                throw new Error(err.message || 'HTTP ' + resp.status);
            }
            Swal.fire({ icon: 'success', title: msgSucesso, timer: 1500, showConfirmButton: false });
            carregarEventos();
        } catch (err) {
            Swal.fire({ icon: 'error', title: 'Erro', text: err.message });
        }
    }

    /**
     * Finalizar sem cobrar exige um motivo — o servidor recusa (422) sem ele.
     * A pergunta e o ponto da tela: e o que separa "cortesia" de "esqueci de
     * cobrar", que antes eram o mesmo agendamento finalizado e mudo.
     */
    function abrirModalSemCobranca(props) {
        const opcoes = motivosSemCobranca
            .map((m) => `<option value="${escapeHtml(m.valor)}">${escapeHtml(m.label)}</option>`)
            .join('');

        Swal.fire({
            title: 'Finalizar sem cobrar',
            iconHtml: '<i class="feather-gift" style="font-size:28px;color:#3454d1;"></i>',
            customClass: { popup: 'swal-reagendar' },
            width: 460,
            html: `
                <div class="swal-hint mb-3">O atendimento será encerrado sem gerar cobrança. O motivo fica registrado no histórico.</div>
                <div class="swal-field">
                    <label>Motivo</label>
                    <select id="swal-motivo-sem-cobranca" class="form-control">${opcoes}</select>
                </div>
            `,
            showCancelButton: true,
            confirmButtonText: 'Finalizar sem cobrar',
            cancelButtonText: 'Voltar',
            confirmButtonColor: '#3454d1',
            focusConfirm: false,
            preConfirm: function () {
                const motivo = document.getElementById('swal-motivo-sem-cobranca').value;
                if (!motivo) {
                    Swal.showValidationMessage('Selecione o motivo.');
                    return false;
                }
                return { motivo_sem_cobranca: motivo };
            },
        }).then(function (result) {
            if (!result.value) return;
            executarAcao(props.finalizar_url, 'Atendimento finalizado sem cobrança.', result.value);
        });
    }

    function formatarValor(valor) {
        const n = parseFloat(valor);
        return Number.isFinite(n) ? n.toFixed(2).replace('.', ',') : '0,00';
    }

    function confirmarCancelamento(props) {
        const jaCobrado = props.situacao === 'a_receber' || props.situacao === 'pago';

        Swal.fire({
            title: 'Cancelar agendamento?',
            text: jaCobrado
                ? 'A cobrança deste atendimento será estornada. Essa ação não pode ser desfeita.'
                : 'Essa ação não pode ser desfeita.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#d13b4c',
            confirmButtonText: 'Sim, cancelar',
            cancelButtonText: 'Voltar',
        }).then(function (result) {
            // O SweetAlert2 do tema e anterior ao `isConfirmed`: resolve com
            // `{value: true}`. Aceitar os dois sobrevive a uma atualizacao.
            if (result && (result.value === true || result.isConfirmed === true)) {
                executarAcao(props.cancelar_url, 'Agendamento cancelado.');
            }
        });
    }

    function abrirModalReagendar(ev) {
        const isoInicio = toLocalIsoInput(new Date(ev.start));
        const isoFim = toLocalIsoInput(new Date(ev.end));

        Swal.fire({
            title: 'Reagendar atendimento',
            iconHtml: '<i class="feather-calendar" style="font-size:28px;color:#3454d1;"></i>',
            customClass: { popup: 'swal-reagendar' },
            width: 460,
            html: `
                <div class="swal-hint mb-3">Defina o novo início e fim. O atendimento será movido no calendário.</div>
                <div class="swal-field">
                    <label>Novo início</label>
                    <input id="swal-reagendar-inicio" type="datetime-local" class="form-control" value="${isoInicio}">
                </div>
                <div class="swal-field">
                    <label>Novo fim</label>
                    <input id="swal-reagendar-fim" type="datetime-local" class="form-control" value="${isoFim}">
                </div>
            `,
            showCancelButton: true,
            confirmButtonText: 'Reagendar',
            cancelButtonText: 'Voltar',
            confirmButtonColor: '#3454d1',
            focusConfirm: false,
            preConfirm: function () {
                const inicio = document.getElementById('swal-reagendar-inicio').value;
                const fim = document.getElementById('swal-reagendar-fim').value;
                if (!inicio || !fim) {
                    Swal.showValidationMessage('Preencha início e fim.');
                    return false;
                }
                if (new Date(fim) <= new Date(inicio)) {
                    Swal.showValidationMessage('O fim deve ser posterior ao início.');
                    return false;
                }
                return { inicio: inicio + ':00', fim: fim + ':00' };
            },
        }).then(async function (result) {
            if (!result.value) return;
            const url = reagendarTemplate.replace('__ID__', ev.id);
            try {
                const resp = await enviarComEncaixe(url, 'PATCH', result.value);
                if (!resp) return;
                Swal.fire({ icon: 'success', title: 'Reagendado!', timer: 1500, showConfirmButton: false });
                carregarEventos();
            } catch (err) {
                Swal.fire({ icon: 'error', title: 'Erro', text: err.message });
            }
        });
    }

    function toLocalIsoInput(d) {
        const pad = (n) => String(n).padStart(2, '0');
        return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
    }

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    calendar.render();
    atualizarRange();
    carregarEventos();
});
