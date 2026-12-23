// Interruptor ativo/inativo da lista de usuarios (ADR-0038). Troca o estado sem recarregar a pagina:
// inativar pergunta antes (e avisa dos agendamentos marcados, que ficam na agenda); depois, se a rede
// pede, a "Confirme que e voce" abre por cima (`MN.confirmarIdentidade`). Cancelar em qualquer passo
// devolve o interruptor para onde estava. O servidor segue sendo a barreira: ele recusa inativar a si
// mesmo e o ultimo Admin ativo (422 com a mensagem, mostrada aqui).
//
// SweetAlert 9.7.1: `result.value`. Ganchos para o clique de verdade: `input[data-ativo-usuario]` e o
// rotulo `[data-ativo-rotulo]` ao lado.

const MENSAGEM_FALHA = 'Não foi possível mudar agora. Tente de novo.';

function meta(nome) {
    return document.querySelector(`meta[name="${nome}"]`)?.getAttribute('content') || '';
}

function cabecalhos() {
    const base = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-TOKEN': meta('csrf-token'),
    };

    return window.MN?.cabecalhosAjax ? window.MN.cabecalhosAjax(base) : base;
}

function textoDosFuturos(nome, futuros) {
    if (futuros <= 0) return '';

    return futuros === 1
        ? `${nome} tem 1 agendamento marcado a partir de hoje. Ele continua na agenda para você remarcar.`
        : `${nome} tem ${futuros} agendamentos marcados a partir de hoje. Eles continuam na agenda para você remarcar.`;
}

async function perguntarAntesDeInativar(interruptor) {
    const nome = interruptor.dataset.nome || 'Esta pessoa';
    const linhas = [
        'A conta sai do sistema na próxima ação e só entra de novo quando for ativada aqui. Ela deixa de aparecer na Agenda e nas Vendas para atendimentos novos.',
        textoDosFuturos(nome, Number(interruptor.dataset.futuros || 0)),
        interruptor.dataset.partes === 'contas_admin' ? 'Os outros Admins da rede recebem um aviso por e-mail.' : '',
    ].filter(Boolean);

    const corpo = document.createElement('div');
    linhas.forEach((linha, i) => {
        const p = document.createElement('p');
        p.className = i === linhas.length - 1 ? 'mb-0' : 'mb-2';
        p.textContent = linha;
        corpo.append(p);
    });

    const resultado = await window.Swal.fire({
        icon: 'warning',
        titleText: `Inativar a conta de ${nome}?`,
        html: corpo,
        showCancelButton: true,
        reverseButtons: true,
        confirmButtonText: 'Inativar',
        cancelButtonText: 'Cancelar',
        confirmButtonColor: '#d33',
        cancelButtonColor: '#6c757d',
    });

    return resultado.value === true;
}

function mostrar(icone, texto) {
    window.Swal.fire({ icon: icone, text: texto, confirmButtonColor: '#3454d1' });
}

function aplicar(interruptor, ativo) {
    interruptor.checked = ativo;
    const rotulo = interruptor.parentElement?.querySelector('[data-ativo-rotulo]');
    if (rotulo) rotulo.textContent = ativo ? 'Ativo' : 'Inativo';
}

async function alternar(interruptor) {
    const desejado = interruptor.checked;
    // Ate o servidor responder, o interruptor mostra o estado de antes.
    aplicar(interruptor, !desejado);
    interruptor.disabled = true;

    try {
        if (!desejado && !(await perguntarAntesDeInativar(interruptor))) return;

        const partes = (interruptor.dataset.partes || 'usuarios').split(',');
        if (window.MN?.confirmarIdentidade && !(await window.MN.confirmarIdentidade(partes))) return;

        let resposta;
        try {
            resposta = await fetch(interruptor.dataset.url, {
                method: 'PATCH',
                headers: cabecalhos(),
                credentials: 'same-origin',
                body: JSON.stringify({ ativo: desejado }),
            });
        } catch (e) {
            mostrar('error', 'Sem conexão com o servidor. Confira a internet e tente de novo.');

            return;
        }

        // Sessao encerrada, computador barrado, troca de senha ou confirmacao: o mn-admin.js leva.
        if (window.MN?.pedirConfirmacaoSeNecessario?.(resposta)) return;

        const dados = await resposta.json().catch(() => ({}));

        if (resposta.ok) {
            aplicar(interruptor, Boolean(dados.ativo));
            window.Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'success',
                // titleText: a mensagem traz o nome da pessoa — texto, nunca HTML.
                titleText: dados.mensagem || (desejado ? 'Conta ativada.' : 'Conta inativada.'),
                showConfirmButton: false,
                timer: 3500,
            });

            return;
        }

        if (resposta.status === 419) {
            window.location.reload();

            return;
        }

        mostrar('error', resposta.status === 422 ? (dados.message || MENSAGEM_FALHA) : MENSAGEM_FALHA);
    } finally {
        interruptor.disabled = false;
    }
}

document.addEventListener('change', (evento) => {
    const interruptor = evento.target;
    if (!(interruptor instanceof HTMLInputElement) || !interruptor.hasAttribute('data-ativo-usuario')) return;
    if (typeof window.Swal === 'undefined') return;

    alternar(interruptor);
});
