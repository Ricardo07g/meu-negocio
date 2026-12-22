// Tela de pedido de autorizacao do computador (spec 2026-12-22, 8.5). Nos estados `esperando` e
// `admin`, consulta a situacao a cada 5 s; aprovada, vai ao `destino` (a propria tela, que segue
// para onde a pessoa ia). Para depois de 30 min, avisando para recarregar. Sem JS, o botao
// "Verificar agora" faz o mesmo papel.
//
// Toda resposta passa por `MN.pedirConfirmacaoSeNecessario` (401 = sessao encerrada: recarrega).
// CSP com nonce (ADR-0023): nada inline — este arquivo entra pelo @vite.

const INTERVALO_MS = 5000;
const DESISTE_APOS_MS = 30 * 60 * 1000;

const raiz = document.querySelector('[data-computador-autorizacao]');

if (raiz && ['esperando', 'admin'].includes(raiz.dataset.estado || '')) {
    const url = raiz.dataset.situacaoUrl || '';
    const aviso = raiz.querySelector('[data-aviso-consulta]');
    const inicio = Date.now();
    let parado = false;

    const parar = (texto) => {
        parado = true;
        if (aviso && texto) {
            aviso.textContent = texto;
            aviso.hidden = false;
        }
    };

    const consultar = async () => {
        if (parado) return;

        if (Date.now() - inicio > DESISTE_APOS_MS) {
            parar('Ainda sem resposta. Recarregue a página para continuar esperando.');
            return;
        }

        try {
            const resposta = await fetch(url, {
                headers: window.MN ? MN.cabecalhosAjax({ Accept: 'application/json' }) : { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });

            if (window.MN && MN.pedirConfirmacaoSeNecessario(resposta)) {
                parar(null);
                return;
            }

            if (resposta.ok) {
                const dados = await resposta.json();

                if (dados && dados.situacao === 'aprovada' && typeof dados.destino === 'string') {
                    parar(null);
                    window.location.assign(dados.destino);
                    return;
                }

                // Recusado ou encerrado enquanto esperava: a tela mostra o estado novo.
                if (dados && ['recusada', 'encerrada', 'nenhuma'].includes(dados.situacao)) {
                    parar(null);
                    window.location.reload();
                    return;
                }
            }
        } catch (erro) {
            // Sem conexao por um instante: tenta de novo na proxima volta.
        }

        window.setTimeout(consultar, INTERVALO_MS);
    };

    window.setTimeout(consultar, INTERVALO_MS);

    // Voltou do cache do navegador (botao Voltar): recarrega para nao ficar com o estado velho.
    window.addEventListener('pageshow', (evento) => {
        if (evento.persisted) window.location.reload();
    });
}
