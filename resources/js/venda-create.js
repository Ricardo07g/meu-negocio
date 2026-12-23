import '../css/venda-create.css';
import { montarAprovacao } from './venda-aprovacao';

const cfg = window.vendaCreateConfig || {};
cfg.itensOld = cfg.itensOld || [];
cfg.parcelasOld = cfg.parcelasOld || [];
cfg.oldDatas = cfg.oldDatas || [];
cfg.oldHorarios = cfg.oldHorarios || [];
cfg.pagamentoDefaults = cfg.pagamentoDefaults || {};
cfg.urls = cfg.urls || {};

document.addEventListener('DOMContentLoaded', function() {
    const diasNomes = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'];
    const tipoVendaInput = document.getElementById('tipoVendaInput');
    const camposServico = document.getElementById('campos-servico');
    const camposProduto = document.getElementById('campos-produto');
    const camposUnico = document.getElementById('campos-unico');
    const camposEtapas = document.getElementById('campos-etapas');
    const previewCard = document.getElementById('previewCard');
    const cardCarrinho = document.getElementById('card-carrinho');

    // Itens selecionados via AJAX (armazenados temporariamente)
    var produtoSelecionado = null;
    var servicoSelecionado = null;

    // Toggle Serviço / Produto
    document.querySelectorAll('.btn-toggle').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const tipo = this.dataset.tipoVenda;
            tipoVendaInput.value = tipo;

            document.querySelectorAll('.btn-toggle').forEach(b => {
                b.classList.remove('btn-primary');
                b.classList.add('btn-outline-primary');
            });
            this.classList.remove('btn-outline-primary');
            this.classList.add('btn-primary');

            if (tipo === 'servico') {
                camposServico.style.display = 'block';
                camposProduto.style.display = 'none';
                cardCarrinho.style.display = 'none';
                habilitarContainer(camposProduto, false);
                habilitarContainer(cardCarrinho, false);
                aplicarTipoServico(servicoSelecionado);
            } else {
                camposServico.style.display = 'none';
                camposProduto.style.display = 'block';
                cardCarrinho.style.display = 'block';
                habilitarContainer(camposUnico, false);
                habilitarContainer(camposEtapas, false);
                habilitarContainer(camposProduto, true);
                habilitarContainer(cardCarrinho, true);
                previewCard.style.display = 'none';
            }
            if (typeof atualizarHabilitacaoPagamento === 'function') atualizarHabilitacaoPagamento();
            atualizarResumoVenda();
        });
    });

    // Toggle Avulso / Pacote conforme tipo do servico selecionado
    function aplicarTipoServico(servico) {
        if (!servico) {
            camposUnico.style.display = 'none';
            camposEtapas.style.display = 'none';
            previewCard.style.display = 'none';
            habilitarContainer(camposUnico, false);
            habilitarContainer(camposEtapas, false);
            // Sem servico escolhido o resumo zera e os botoes destravam (a pendencia pede o servico).
            atualizarResumoVenda();
            return;
        }

        var tipo = servico.tipo;
        if (typeof tipo === 'object' && tipo !== null) tipo = tipo.value || tipo;

        if (tipo === 'unico') {
            camposUnico.style.display = 'block';
            camposEtapas.style.display = 'none';
            previewCard.style.display = 'none';
            habilitarContainer(camposUnico, true);
            habilitarContainer(camposEtapas, false);
            // O cobrado nasce igual a tabela; o que a pessoa digitou (ou voltou do old()) fica.
            var cobradoUnico = document.getElementById('valorCobradoUnico');
            if (cobradoUnico && cobradoUnico.dataset.editado !== '1' && servico.valor) {
                cobradoUnico.value = parseFloat(servico.valor).toFixed(2);
            }
            atualizarFimUnico();
        } else if (tipo === 'etapas') {
            camposUnico.style.display = 'none';
            camposEtapas.style.display = 'block';
            habilitarContainer(camposUnico, false);
            habilitarContainer(camposEtapas, true);
            var qtdEtapasInput = document.getElementById('qtdEtapasInput');
            if (servico.qtd_etapas && !qtdEtapasInput.value) {
                qtdEtapasInput.value = servico.qtd_etapas;
            }
            sugerirCobradoDasEtapas();
            atualizarValorPorSessao();
        }
        atualizarResumoVenda();
    }

    // Etapas: o cobrado acompanha a tabela proporcional enquanto a pessoa nao digita outro valor.
    function sugerirCobradoDasEtapas() {
        var campo = document.getElementById('valorTotal');
        if (!campo || campo.dataset.editado === '1' || !servicoSelecionado) return;
        campo.value = (tabelaDasEtapasC(servicoSelecionado) / 100).toFixed(2);
    }

    function habilitarContainer(container, habilitar) {
        container.querySelectorAll('input, select, textarea, button').forEach(function(el) {
            el.disabled = !habilitar;
        });
    }

    // ===== CARRINHO DE PRODUTOS =====
    // Cada item: { produto_id, nome, imagem_thumb_url, quantidade, valor_tabela, valor_cobrado }.
    // A tabela e o preco do cadastro (so exibida); o servidor a relê e calcula o desconto
    // (spec 2026-12-22, secao 7). O formulario manda so produto, quantidade e cobrado.
    const carrinhoItens = [];
    const carrinhoCards = document.getElementById('carrinhoCards');
    const carrinhoVazioBlock = document.getElementById('carrinhoVazioBlock');
    const carrinhoTabelaWrap = document.getElementById('carrinhoTabelaWrap');
    const carrinhoContador = document.getElementById('carrinhoContador');
    const carrinhoHidden = document.getElementById('carrinhoHiddenInputs');
    const btnAdicionar = document.getElementById('btnAdicionarProduto');
    const produtoQtd = document.getElementById('produtoQtd');
    const produtoPreco = document.getElementById('produtoPreco');
    const produtoSearch = document.getElementById('produtoSearch');
    const produtoHidden = document.getElementById('produtoHidden');

    // Contas em centavos inteiros, como o servidor: 500/3 nao sobra centavo.
    function centavos(valor) {
        return Math.round((parseFloat(valor) || 0) * 100);
    }

    function reais(centavosValor) {
        return centavosValor / 100;
    }

    function formatarMoedaCarrinho(valor) {
        return 'R$ ' + (parseFloat(valor) || 0).toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    // "10%", "7,5%", "8,7%" — mesma regra do servidor (App\Support\Percentual).
    function formatarPercentual(valor) {
        return (Math.round(valor * 100) / 100).toFixed(2).replace(/\.?0+$/, '').replace('.', ',') + '%';
    }

    function percentualDe(descontoC, tabelaC) {
        return tabelaC > 0 ? Math.round(descontoC * 10000 / tabelaC) / 100 : 0;
    }

    function linhaTabelaC(item) { return centavos(item.valor_tabela) * item.quantidade; }
    function linhaCobradoC(item) { return centavos(item.valor_cobrado) * item.quantidade; }

    btnAdicionar.addEventListener('click', function() {
        if (!produtoSelecionado) {
            produtoSearch.focus();
            return;
        }

        const produtoId = produtoSelecionado.id;
        const qtd = Math.max(1, parseInt(produtoQtd.value) || 1);
        const tabela = parseFloat(produtoSelecionado.valor_venda) || 0;
        const precoDigitado = parseFloat(produtoPreco.value);
        const cobrado = isNaN(precoDigitado) || precoDigitado < 0 ? tabela : Math.round(precoDigitado * 100) / 100;
        const existente = carrinhoItens.find(i => i.produto_id === produtoId);

        if (existente) {
            existente.quantidade += qtd;
            existente.valor_cobrado = cobrado;
        } else {
            carrinhoItens.push({
                produto_id: produtoId,
                nome: produtoSelecionado.nome,
                imagem_thumb_url: produtoSelecionado.imagem_thumb_url,
                quantidade: qtd,
                valor_tabela: tabela,
                valor_cobrado: cobrado,
            });
        }

        renderCarrinho();
        produtoSearch.value = '';
        produtoHidden.value = '';
        produtoPreco.value = '';
        produtoQtd.value = 1;
        produtoSelecionado = null;
        produtoSearch.focus();
    });

    function miniaturaCarrinho(item) {
        return item.imagem_thumb_url
            ? '<img src="' + escaparHtml(item.imagem_thumb_url) + '" alt="" class="rounded flex-shrink-0" style="width:36px;height:36px;object-fit:cover;">'
            : '<span class="d-inline-flex align-items-center justify-content-center rounded bg-soft-primary text-primary flex-shrink-0" style="width:36px;height:36px;"><i class="feather-package"></i></span>';
    }

    // Desconto (ou acrescimo) de uma linha, calculado: tabela − cobrado.
    function descontoDaLinhaHtml(item, comPercentualNaLinha) {
        const tabelaC = linhaTabelaC(item);
        const cobradoC = linhaCobradoC(item);
        if (cobradoC < tabelaC) {
            const pct = formatarPercentual(percentualDe(tabelaC - cobradoC, tabelaC));
            return comPercentualNaLinha
                ? '<span class="text-danger">Desconto −' + formatarMoedaCarrinho(reais(tabelaC - cobradoC)) + ' (' + pct + ')</span>'
                : '<span class="text-danger">−' + formatarMoedaCarrinho(reais(tabelaC - cobradoC)) + '<small>' + pct + '</small></span>';
        }
        if (cobradoC > tabelaC) {
            return comPercentualNaLinha
                ? '<span class="text-success">Acréscimo +' + formatarMoedaCarrinho(reais(cobradoC - tabelaC)) + '</span>'
                : '<span class="text-success">+' + formatarMoedaCarrinho(reais(cobradoC - tabelaC)) + '<small>acréscimo</small></span>';
        }
        return comPercentualNaLinha ? '<span class="text-muted">Sem desconto</span>' : '<span class="text-muted">—</span>';
    }

    function botaoRemover(idx, nome) {
        return '<button type="button" class="mn-btn-lixeira" data-remover="' + idx + '" aria-label="Remover ' + nome + '" title="Remover item"><i class="feather-trash-2"></i></button>';
    }

    // Atualiza desconto e total de uma linha nos dois layouts, sem reconstruir (mantem o foco)
    function atualizarLinhaCarrinho(idx) {
        const item = carrinhoItens[idx];
        document.querySelectorAll('[data-total-idx="' + idx + '"]').forEach(function(el) {
            el.textContent = formatarMoedaCarrinho(reais(linhaCobradoC(item)));
        });
        document.querySelectorAll('[data-desconto-idx="' + idx + '"]').forEach(function(el) {
            el.innerHTML = descontoDaLinhaHtml(item, el.dataset.formato === 'linha');
        });
    }

    function atualizarContadorCarrinho() {
        const unidades = carrinhoItens.reduce((acc, i) => acc + i.quantidade, 0);
        carrinhoContador.textContent = carrinhoItens.length + (carrinhoItens.length === 1 ? ' item' : ' itens');
        carrinhoContador.classList.toggle('d-none', carrinhoItens.length === 0);
        return unidades;
    }

    function renderCarrinho() {
        carrinhoTabelaWrap.innerHTML = '';
        carrinhoCards.innerHTML = '';

        // Alterna via classes (as utilitarias d-* do Bootstrap sao !important e venceriam style.display)
        if (carrinhoItens.length === 0) {
            carrinhoVazioBlock.classList.remove('d-none');
            carrinhoTabelaWrap.className = 'd-none';
            carrinhoCards.className = 'd-none';
            atualizarContadorCarrinho();
            atualizarResumoVenda();
            return;
        }

        carrinhoVazioBlock.classList.add('d-none');
        carrinhoTabelaWrap.className = 'd-none d-md-block';
        carrinhoCards.className = 'd-md-none';

        // Leitor de tela: a grade se anuncia como tabela, com o cabecalho de cada coluna.
        carrinhoTabelaWrap.setAttribute('role', 'table');
        carrinhoTabelaWrap.setAttribute('aria-label', 'Produtos da venda');
        const cabecalho = document.createElement('div');
        cabecalho.className = 'visually-hidden';
        cabecalho.setAttribute('role', 'row');
        cabecalho.innerHTML = ['Produto', 'Quantidade', 'Valor cobrado', 'Desconto', 'Total', 'Remover']
            .map(function(t) { return '<span role="columnheader">' + t + '</span>'; }).join('');
        carrinhoTabelaWrap.appendChild(cabecalho);

        carrinhoItens.forEach(function(item, idx) {
            const nome = escaparHtml(item.nome);
            const mini = miniaturaCarrinho(item);
            const tabelaUnit = '<span class="mn-carrinho-tabela">tabela ' + formatarMoedaCarrinho(item.valor_tabela) + '</span>';
            const total = formatarMoedaCarrinho(reais(linhaCobradoC(item)));

            // Linha da grade (computador)
            const linha = document.createElement('div');
            linha.className = 'mn-carrinho-linha mn-carrinho-item';
            linha.setAttribute('role', 'row');
            linha.innerHTML =
                '<div class="mn-carrinho-produto" role="cell">' + mini + '<div><span class="mn-carrinho-nome" title="' + nome + '">' + nome + '</span>' + tabelaUnit + '</div></div>' +
                '<div role="cell"><input type="number" class="form-control mn-campo-qtd" value="' + item.quantidade + '" min="1" step="1" data-idx="' + idx + '" data-campo="quantidade" aria-label="Quantidade de ' + nome + '"></div>' +
                '<div role="cell"><input type="number" class="form-control mn-campo-valor" value="' + Number(item.valor_cobrado).toFixed(2) + '" min="0" step="0.01" data-idx="' + idx + '" data-campo="valor_cobrado" aria-label="Valor cobrado de ' + nome + '"></div>' +
                '<div class="mn-carrinho-desconto" role="cell" data-desconto-idx="' + idx + '">' + descontoDaLinhaHtml(item, false) + '</div>' +
                '<div class="mn-carrinho-total" role="cell" data-total-idx="' + idx + '">' + total + '</div>' +
                '<div role="cell">' + botaoRemover(idx, nome) + '</div>';
            carrinhoTabelaWrap.appendChild(linha);

            // Cartao do item (celular)
            const card = document.createElement('div');
            card.className = 'mn-carrinho-cartao';
            card.innerHTML =
                '<div class="d-flex gap-2 align-items-start">' +
                    '<div class="mn-carrinho-produto flex-grow-1">' + mini + '<div><span class="mn-carrinho-nome">' + nome + '</span>' + tabelaUnit + '</div></div>' +
                    botaoRemover(idx, nome) +
                '</div>' +
                '<div class="mn-campos">' +
                    '<div><label class="form-label fs-12 text-muted mb-1">Qtd</label><input type="number" class="form-control mn-campo-qtd" value="' + item.quantidade + '" min="1" step="1" data-idx="' + idx + '" data-campo="quantidade"></div>' +
                    '<div><label class="form-label fs-12 text-muted mb-1">Cobrado</label><input type="number" class="form-control mn-campo-valor" value="' + Number(item.valor_cobrado).toFixed(2) + '" min="0" step="0.01" data-idx="' + idx + '" data-campo="valor_cobrado"></div>' +
                '</div>' +
                '<div class="mn-linha-total"><span data-desconto-idx="' + idx + '" data-formato="linha">' + descontoDaLinhaHtml(item, true) + '</span><b data-total-idx="' + idx + '">' + total + '</b></div>';
            carrinhoCards.appendChild(card);
        });

        atualizarContadorCarrinho();
        atualizarResumoVenda();

        // Edicao inline: atualiza modelo, linha e resumo sem reconstruir (mantem o foco no campo)
        document.querySelectorAll('#carrinhoTabelaWrap input[data-campo], #carrinhoCards input[data-campo]').forEach(function(input) {
            input.addEventListener('input', function() {
                const idx = parseInt(this.dataset.idx);
                const campo = this.dataset.campo;
                let val = parseFloat(this.value);
                if (campo === 'quantidade') {
                    val = Math.max(1, Math.round(val || 1));
                } else if (isNaN(val) || val < 0) {
                    val = 0;
                } else {
                    // Em centavos, como as contas da tela e o que vai no formulario.
                    val = Math.round(val * 100) / 100;
                }
                carrinhoItens[idx][campo] = val;

                // Mantem o mesmo campo em sincronia no outro layout (grade/cartoes)
                document.querySelectorAll('[data-idx="' + idx + '"][data-campo="' + campo + '"]').forEach(function(el) {
                    if (el !== input) el.value = input.value;
                });

                atualizarLinhaCarrinho(idx);
                atualizarContadorCarrinho();
                atualizarResumoVenda();
            });

            // Ao sair do campo, nunca deixa vazio: reexibe o valor do modelo
            input.addEventListener('blur', function() {
                const idx = this.dataset.idx;
                const campo = this.dataset.campo;
                const item = carrinhoItens[parseInt(idx)];
                if (!item) return;
                const valor = campo === 'quantidade' ? item.quantidade : Number(item.valor_cobrado).toFixed(2);
                // O mesmo campo no outro layout (grade/cartoes) recebe o valor corrigido, nao o digitado.
                document.querySelectorAll('[data-idx="' + idx + '"][data-campo="' + campo + '"]').forEach(function(el) {
                    el.value = valor;
                });
            });
        });

        // Remover item
        document.querySelectorAll('#carrinhoTabelaWrap button[data-remover], #carrinhoCards button[data-remover]').forEach(function(btn) {
            btn.addEventListener('click', function() {
                carrinhoItens.splice(parseInt(this.dataset.remover), 1);
                renderCarrinho();
            });
        });
    }

    // Montar hidden inputs antes do submit: so produto, quantidade e o cobrado.
    document.getElementById('formNovaVenda').addEventListener('submit', function() {
        carrinhoHidden.innerHTML = '';
        if (tipoVendaInput.value !== 'produto') return;
        carrinhoItens.forEach(function(item, idx) {
            [['produto_id', item.produto_id], ['quantidade', item.quantidade], ['valor_cobrado', Number(item.valor_cobrado).toFixed(2)]].forEach(function(par) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'itens[' + idx + '][' + par[0] + ']';
                input.value = par[1];
                carrinhoHidden.appendChild(input);
            });
        });
    });

    // ===== RESUMO DA VENDA (tabela x cobrado x limite) =====
    // Muda se o servidor disser outro (o Admin subiu o limite com esta tela aberta).
    let limite = (cfg.limiteDesconto === null || cfg.limiteDesconto === undefined) ? null : parseFloat(cfg.limiteDesconto);
    const MODO_COBRANCA = !!cfg.agendamento;
    const resumoQtd = document.getElementById('resumoQtd');
    const resumoTabela = document.getElementById('resumoTabela');
    const resumoDescontoLinha = document.getElementById('resumoDescontoLinha');
    const resumoDesconto = document.getElementById('resumoDesconto');
    const resumoAcrescimoLinha = document.getElementById('resumoAcrescimoLinha');
    const resumoAcrescimo = document.getElementById('resumoAcrescimo');
    const resumoTotal = document.getElementById('resumoTotal');
    const resumoLimite = document.getElementById('resumoLimite');
    const resumoLimiteTexto = document.getElementById('resumoLimiteTexto');
    const resumoLimiteBarra = document.getElementById('resumoLimiteBarra');
    const rodape = document.querySelector('[data-rodape-venda]');
    const rodapeTotal = document.getElementById('rodapeTotal');
    const rodapeDesconto = document.getElementById('rodapeDesconto');
    const rodapeBarra = document.getElementById('rodapeBarra');
    const valorCobradoUnico = document.getElementById('valorCobradoUnico');
    const tabelaUnico = document.getElementById('tabelaUnico');
    const tabelaEtapas = document.getElementById('tabelaEtapas');
    const botoesSalvar = Array.from(document.querySelectorAll('#resumoVenda [data-submit-unico], #btnSalvarRodape'));
    let pagamentoIniciado = false;
    let excedeLimite = false;
    let aprovacao = null; // o pedido de aprovacao do desconto (venda-aprovacao.js); null na cobranca

    function tipoDoServico(servico) {
        if (!servico) return null;
        const tipo = servico.tipo;
        return (typeof tipo === 'object' && tipo !== null) ? (tipo.value || tipo) : tipo;
    }

    // Sessoes da venda em etapas: as do preview gerado; antes dele, a quantidade digitada.
    function sessoesDaVenda() {
        const linhas = document.querySelectorAll('#sessoesTbody tr').length;
        if (linhas > 0) return linhas;
        return parseInt(document.getElementById('qtdEtapasInput').value) || 0;
    }

    // Tabela das etapas: o preco do cadastro vale para as sessoes do cadastro; outra
    // quantidade acompanha na proporcao (sem qtd no cadastro, preco fechado). Igual ao servidor.
    function tabelaDasEtapasC(servico) {
        const valorC = centavos(servico.valor);
        const doPacote = parseInt(servico.qtd_etapas) || 0;
        const sessoes = sessoesDaVenda();
        return (doPacote >= 1 && sessoes >= 1) ? Math.round(valorC * sessoes / doPacote) : valorC;
    }

    // Tabela e cobrado da venda, em centavos, conforme o tipo.
    function calcularVenda() {
        if (tipoVendaInput.value === 'produto') {
            return {
                tabelaC: carrinhoItens.reduce((acc, i) => acc + linhaTabelaC(i), 0),
                cobradoC: carrinhoItens.reduce((acc, i) => acc + linhaCobradoC(i), 0),
                rotulo: carrinhoItens.length ? carrinhoItens.reduce((acc, i) => acc + i.quantidade, 0) + ' unid.' : '',
            };
        }
        if (!servicoSelecionado) return { tabelaC: 0, cobradoC: 0, rotulo: '' };

        const valorC = centavos(servicoSelecionado.valor);
        if (MODO_COBRANCA) return { tabelaC: valorC, cobradoC: valorC, rotulo: '1 serviço' };

        if (tipoDoServico(servicoSelecionado) === 'etapas') {
            const sessoes = sessoesDaVenda();
            return {
                tabelaC: tabelaDasEtapasC(servicoSelecionado),
                cobradoC: centavos(document.getElementById('valorTotal').value),
                rotulo: sessoes ? sessoes + (sessoes === 1 ? ' sessão' : ' sessões') : '',
            };
        }

        const digitado = valorCobradoUnico.value === '' ? null : parseFloat(valorCobradoUnico.value);
        return {
            tabelaC: valorC,
            cobradoC: digitado === null || isNaN(digitado) ? valorC : centavos(digitado),
            rotulo: '1 serviço',
        };
    }

    // Mesma conta exata do servidor (CalculoDoDesconto::excede): 5,00% com limite de 5% cabe.
    function passaDoLimite(descontoC, tabelaC) {
        if (limite === null || descontoC <= 0) return false;
        return descontoC * 10000 > Math.round(limite * 100) * tabelaC;
    }

    function pintarBarra(barra, pct) {
        if (!barra) return;
        const mostrar = limite !== null && limite > 0 && pct > 0;
        barra.classList.toggle('d-none', !mostrar);
        if (!mostrar) return;
        const escala = Math.max(limite * 2, pct);
        barra.querySelector('i').style.width = Math.min(100, pct / escala * 100) + '%';
        barra.querySelector('b').style.left = Math.min(100, limite / escala * 100) + '%';
    }

    function atualizarResumoVenda() {
        const { tabelaC, cobradoC, rotulo } = calcularVenda();
        const descontoC = Math.max(0, tabelaC - cobradoC);
        const acrescimoC = Math.max(0, cobradoC - tabelaC);
        const pct = percentualDe(descontoC, tabelaC);

        resumoQtd.textContent = rotulo;
        resumoQtd.classList.toggle('d-none', !rotulo);
        resumoTabela.textContent = formatarMoedaCarrinho(reais(tabelaC));
        resumoDescontoLinha.classList.toggle('d-none', descontoC <= 0);
        resumoDesconto.textContent = '−' + formatarMoedaCarrinho(reais(descontoC)) + ' (' + formatarPercentual(pct) + ')';
        resumoAcrescimoLinha.classList.toggle('d-none', acrescimoC <= 0);
        resumoAcrescimo.textContent = '+' + formatarMoedaCarrinho(reais(acrescimoC));
        resumoTotal.textContent = formatarMoedaCarrinho(reais(cobradoC));
        rodapeTotal.firstChild.textContent = formatarMoedaCarrinho(reais(cobradoC)) + ' ';

        // Tabela ao lado do campo "Valor cobrado" do servico
        if (servicoSelecionado && tipoVendaInput.value !== 'produto') {
            const texto = 'Tabela: ' + formatarMoedaCarrinho(reais(tabelaC));
            if (tabelaUnico) tabelaUnico.textContent = texto;
            if (tabelaEtapas) {
                const sessoes = sessoesDaVenda();
                tabelaEtapas.textContent = texto + (sessoes ? ' (' + sessoes + (sessoes === 1 ? ' sessão)' : ' sessões)') : '') + '.';
            }
        }

        excedeLimite = !MODO_COBRANCA && passaDoLimite(descontoC, tabelaC);
        let estado = 'neutro';
        let texto = '';
        let rodapeTexto = '';
        const limiteTexto = limite === null ? '' : formatarPercentual(limite);

        if (MODO_COBRANCA || tabelaC === 0) {
            texto = '';
        } else if (limite === null) {
            texto = descontoC > 0 ? 'Desconto de ' + formatarPercentual(pct) + '. Administrador: sem limite de desconto.' : 'Administrador: sem limite de desconto.';
            rodapeTexto = descontoC > 0 ? '−' + formatarPercentual(pct) : '';
        } else if (excedeLimite) {
            estado = 'acima';
            const maximoC = Math.floor(tabelaC * Math.round(limite * 100) / 10000);
            texto = limite > 0
                ? '<b>Acima do seu limite.</b> Você pode dar até <b>' + limiteTexto + ' (' + formatarMoedaCarrinho(reais(maximoC)) + ')</b>; esta venda tem <b>' + formatarPercentual(pct) + ' (' + formatarMoedaCarrinho(reais(descontoC)) + ')</b>. Para salvar, peça a aprovação do desconto ou ajuste os valores.'
                : '<b>Qualquer desconto precisa de aprovação.</b> Esta venda tem <b>' + formatarPercentual(pct) + ' (' + formatarMoedaCarrinho(reais(descontoC)) + ')</b>. Peça a aprovação ou cobre o preço de tabela.';
            rodapeTexto = '−' + formatarPercentual(pct) + ' · seu limite ' + limiteTexto;
        } else if (descontoC > 0) {
            estado = 'dentro';
            texto = 'Dentro do seu limite de ' + limiteTexto + '.';
            rodapeTexto = '−' + formatarPercentual(pct) + ' · seu limite ' + limiteTexto;
        } else {
            texto = limite > 0 ? 'Você pode dar até ' + limiteTexto + ' de desconto.' : 'Qualquer desconto precisa de aprovação.';
        }

        resumoLimite.dataset.estado = estado;
        resumoLimite.classList.toggle('d-none', texto === '');
        resumoLimiteTexto.innerHTML = texto;
        pintarBarra(resumoLimiteBarra, pct);
        rodape.dataset.estado = estado;
        rodapeDesconto.textContent = rodapeTexto;
        rodapeDesconto.className = 'mn-rodape-desconto ' + (estado === 'acima' ? 'mn-rodape-acima' : (descontoC > 0 ? 'text-danger' : 'text-muted'));
        pintarBarra(rodapeBarra, pct);

        // Voltou para dentro do limite: a resposta do pedido anterior nao vale mais nada.
        if (aprovacao && !excedeLimite) aprovacao.esquecerResposta();
        pintarBotoes();

        if (pagamentoIniciado) aoMudarTotalVenda();
    }

    // Acima do limite, o mesmo botao pede a aprovacao; com ela dada, volta a salvar (ADR-0040).
    function precisaPedir() {
        return excedeLimite && !(aprovacao && aprovacao.situacao() === 'aprovado');
    }

    function pintarBotoes() {
        const conteudo = precisaPedir()
            ? '<i class="feather-send me-2"></i>Pedir aprovação do desconto'
            : '<i class="feather-save me-2"></i>Salvar venda';
        botoesSalvar.forEach(function(botao) { botao.innerHTML = conteudo; });
    }

    // Os numeros da janela do pedido, iguais aos do resumo.
    function resumoDoDesconto() {
        const { tabelaC, cobradoC } = calcularVenda();
        const descontoC = Math.max(0, tabelaC - cobradoC);
        const moeda = (c) => formatarMoedaCarrinho(reais(c));

        return {
            tabela: moeda(tabelaC),
            cobrado: moeda(cobradoC),
            desconto: moeda(descontoC) + ' (' + formatarPercentual(percentualDe(descontoC, tabelaC)) + ')',
            limite: formatarPercentual(limite || 0),
        };
    }

    // Tocar no total do rodape leva ao resumo completo.
    rodapeTotal.addEventListener('click', function() {
        document.getElementById('resumoVenda').scrollIntoView({ behavior: 'smooth', block: 'start' });
    });

    if (valorCobradoUnico) valorCobradoUnico.addEventListener('input', atualizarResumoVenda);

    // Valor por etapa (servico em etapas)
    const valorTotal = document.getElementById('valorTotal');
    const qtdEtapasInput = document.getElementById('qtdEtapasInput');
    const valorPorSessao = document.getElementById('valorPorSessao');

    // Valor que voltou do old() (erro de validacao) e o que a pessoa digitou: nao sobrescreve.
    if (valorTotal.value) valorTotal.dataset.editado = '1';
    if (valorCobradoUnico && valorCobradoUnico.value) valorCobradoUnico.dataset.editado = '1';
    if (valorCobradoUnico) valorCobradoUnico.addEventListener('input', function() { this.dataset.editado = '1'; });

    valorTotal.addEventListener('input', function() {
        valorTotal.dataset.editado = '1';
        atualizarValorPorSessao();
    });
    qtdEtapasInput.addEventListener('input', function() {
        sugerirCobradoDasEtapas();
        atualizarValorPorSessao();
    });

    function atualizarValorPorSessao() {
        const qtd = parseInt(qtdEtapasInput.value) || 0;
        const val = parseFloat(valorTotal.value) || 0;
        if (qtd > 0 && val > 0) {
            valorPorSessao.textContent = 'R$ ' + (val / qtd).toFixed(2).replace('.', ',') + ' por etapa';
        } else {
            valorPorSessao.textContent = '';
        }
        atualizarResumoEtapas();
        atualizarResumoVenda();
    }

    // ===== Preview de etapas: render reativo + validação de duplicatas =====
    const sessoesTbody = document.getElementById('sessoesTbody');
    const resumoEtapas = document.getElementById('resumoEtapas');
    const avisoEtapasDuplicadas = document.getElementById('avisoEtapasDuplicadas');
    let temEtapasDuplicadas = false;

    function formatarReais(valor) {
        return 'R$ ' + (parseFloat(valor) || 0).toFixed(2).replace('.', ',');
    }

    function duracaoServico() {
        return parseInt(servicoSelecionado && servicoSelecionado.duracao) || 0;
    }

    function calcularFimSessao(horario, duracao) {
        if (!horario || duracao <= 0) return '—';
        const partes = horario.split(':').map(Number);
        if (partes.length < 2 || isNaN(partes[0]) || isNaN(partes[1])) return '—';
        const totalMin = partes[0] * 60 + partes[1] + duracao;
        return String(Math.floor(totalMin / 60) % 24).padStart(2, '0') + ':' + String(totalMin % 60).padStart(2, '0');
    }

    function ehFimDeSemana(dia) {
        return dia === 0 || dia === 6;
    }

    // Monta a <tr> de uma sessão (usada tanto ao gerar o preview quanto ao repopular após erro)
    function renderLinhaSessao(indice, dataStr, horarioStr) {
        const dia = new Date(dataStr + 'T12:00:00').getDay();
        const tr = document.createElement('tr');
        tr.dataset.fds = ehFimDeSemana(dia) ? '1' : '0';
        tr.innerHTML =
            '<td class="text-muted">' + (indice + 1) + '</td>' +
            '<td data-cel="dia" class="fw-medium">' + diasNomes[dia] + '</td>' +
            '<td><input type="date" name="datas[]" value="' + dataStr + '" class="form-control form-control-sm" required></td>' +
            '<td><input type="time" name="horarios[]" value="' + horarioStr + '" class="form-control form-control-sm" required></td>' +
            '<td data-cel="fim" class="text-muted">' + calcularFimSessao(horarioStr, duracaoServico()) + '</td>';
        return tr;
    }

    function atualizarResumoEtapas() {
        if (!resumoEtapas || !sessoesTbody) return;
        const qtd = sessoesTbody.querySelectorAll('tr').length;
        const total = parseFloat(valorTotal.value) || 0;
        const celTotal = resumoEtapas.querySelector('[data-cel="resumo-total"]');
        const celEtapa = resumoEtapas.querySelector('[data-cel="resumo-etapa"]');
        if (celTotal) celTotal.textContent = formatarReais(total);
        if (celEtapa) celEtapa.textContent = (qtd > 0 && total > 0) ? (formatarReais(total / qtd) + ' por etapa') : '';
    }

    // Marca em vermelho as sessões com a mesma data+horário e liga o flag de bloqueio do submit
    function revalidarEtapas() {
        if (!sessoesTbody) return;
        const linhas = Array.from(sessoesTbody.querySelectorAll('tr'));
        const contagem = {};
        linhas.forEach(function(tr) {
            const d = tr.querySelector('input[name="datas[]"]');
            const h = tr.querySelector('input[name="horarios[]"]');
            if (!d || !h) return;
            const chave = d.value + '|' + h.value;
            contagem[chave] = (contagem[chave] || 0) + 1;
        });

        temEtapasDuplicadas = false;
        linhas.forEach(function(tr) {
            const d = tr.querySelector('input[name="datas[]"]');
            const h = tr.querySelector('input[name="horarios[]"]');
            if (!d || !h) return;
            const duplicada = contagem[d.value + '|' + h.value] > 1;
            tr.classList.toggle('table-danger', duplicada);
            if (duplicada) {
                temEtapasDuplicadas = true;
                tr.classList.remove('table-secondary');
            } else {
                tr.classList.toggle('table-secondary', tr.dataset.fds === '1');
            }
        });

        if (avisoEtapasDuplicadas) avisoEtapasDuplicadas.classList.toggle('d-none', !temEtapasDuplicadas);
        atualizarResumoEtapas();
    }

    // Edição inline de uma sessão: recalcula o dia da semana e o término, e revalida duplicatas
    function aoEditarSessao(e) {
        const alvo = e.target;
        const tr = alvo.closest ? alvo.closest('tr') : null;
        if (!tr) return;

        if (alvo.matches('input[name="datas[]"]') && alvo.value) {
            const dia = new Date(alvo.value + 'T12:00:00').getDay();
            if (!isNaN(dia)) {
                const celDia = tr.querySelector('[data-cel="dia"]');
                if (celDia) celDia.textContent = diasNomes[dia];
                tr.dataset.fds = ehFimDeSemana(dia) ? '1' : '0';
            }
        }

        if (alvo.matches('input[name="datas[]"]') || alvo.matches('input[name="horarios[]"]')) {
            const h = tr.querySelector('input[name="horarios[]"]');
            const celFim = tr.querySelector('[data-cel="fim"]');
            if (h && celFim) celFim.textContent = calcularFimSessao(h.value, duracaoServico());
        }

        revalidarEtapas();
    }

    if (sessoesTbody) {
        sessoesTbody.addEventListener('input', aoEditarSessao);
        sessoesTbody.addEventListener('change', aoEditarSessao);
    }

    // Calcula e exibe o horario de termino para servico unico
    const horarioUnico = document.getElementById('horarioUnico');
    const fimCalculadoUnico = document.getElementById('fimCalculadoUnico');

    horarioUnico.addEventListener('input', atualizarFimUnico);

    function atualizarFimUnico() {
        if (!servicoSelecionado || !horarioUnico.value) {
            fimCalculadoUnico.textContent = '';
            return;
        }
        const duracao = parseInt(servicoSelecionado.duracao) || 0;
        if (duracao <= 0) {
            fimCalculadoUnico.textContent = '';
            return;
        }
        const [h, m] = horarioUnico.value.split(':').map(Number);
        const totalMin = h * 60 + m + duracao;
        const hFim = String(Math.floor(totalMin / 60) % 24).padStart(2, '0');
        const mFim = String(totalMin % 60).padStart(2, '0');
        fimCalculadoUnico.textContent = 'Termina às ' + hFim + ':' + mFim;
    }

    // Gerar preview das etapas (servico em etapas)
    document.getElementById('btnGerarPreview').addEventListener('click', function() {
        const dataInicio = document.getElementById('dataInicio');
        const horario = document.getElementById('horario');

        if (!servicoSelecionado) { swalAlerta('Selecione um serviço.'); return; }
        if (!dataInicio.value) { swalAlerta('Informe a data de início.'); return; }

        const qtdEtapas = parseInt(qtdEtapasInput.value);
        if (!qtdEtapas || qtdEtapas < 2) { swalAlerta('Informe a quantidade de etapas (mínimo 2).'); qtdEtapasInput.focus(); return; }

        const diasSemana = [];
        document.querySelectorAll('.dias-semana-check:checked').forEach(cb => diasSemana.push(parseInt(cb.value)));
        if (diasSemana.length === 0) { swalAlerta('Selecione pelo menos um dia da semana.'); return; }

        const inicio = new Date(dataInicio.value + 'T12:00:00');
        const datas = [];
        let cursor = new Date(inicio);
        let seguranca = 0;

        while (datas.length < qtdEtapas && seguranca < 365) {
            if (diasSemana.includes(cursor.getDay())) datas.push(new Date(cursor));
            cursor.setDate(cursor.getDate() + 1);
            seguranca++;
        }

        sessoesTbody.innerHTML = '';
        datas.forEach((data, i) => {
            sessoesTbody.appendChild(renderLinhaSessao(i, data.toISOString().split('T')[0], horario.value));
        });

        document.getElementById('qtdEtapasBadge').textContent = datas.length + (datas.length === 1 ? ' etapa' : ' etapas');
        previewCard.style.display = 'block';
        previewCard.scrollIntoView({ behavior: 'smooth' });
        sugerirCobradoDasEtapas();
        atualizarValorPorSessao();
        revalidarEtapas();
    });

    // Inicializar estado
    if (tipoVendaInput.value === 'produto') {
        habilitarContainer(camposProduto, true);
        habilitarContainer(cardCarrinho, true);
    }

    // Restaurar estado apos erro de validacao
    if (cfg.itensOld.length) {
        cfg.itensOld.forEach(function(item) {
            carrinhoItens.push({
                produto_id: item.produto_id,
                nome: item.nome,
                imagem_thumb_url: item.imagem_thumb_url || null,
                quantidade: parseInt(item.quantidade) || 1,
                valor_tabela: parseFloat(item.valor_tabela) || 0,
                valor_cobrado: parseFloat(item.valor_cobrado) || 0,
            });
        });
        renderCarrinho();
    }

    if (cfg.servicoOld) {
        servicoSelecionado = cfg.servicoOld;
        aplicarTipoServico(servicoSelecionado);
    }

    // ===== MODO COBRANCA =====
    // O atendimento ja existe na agenda: cliente, servico, atendente e horario
    // nao sao escolhidos aqui. Em vez de abrir um segundo caminho pela tela,
    // preenchemos o MESMO estado que o fluxo normal produziria e o Blade esconde
    // os campos — assim total, pendencias e habilitacao do pagamento continuam
    // passando por um codigo so. O servidor ignora estes campos e le do
    // agendamento; eles existem para o JS, nao como fonte de verdade.
    if (cfg.agendamento) {
        const ag = cfg.agendamento;

        servicoSelecionado = ag.servico;
        document.getElementById('clienteHidden').value = ag.cliente_id;
        document.getElementById('servicoHidden').value = ag.servico.id;

        // O atendente pode nao estar na lista da empresa (saiu da equipe, por
        // exemplo). Sem a opcao, o select fica vazio e o submit acusa pendencia
        // num campo que o usuario nem ve.
        const selectAtendente = document.getElementById('atendenteSelect');
        if (!selectAtendente.querySelector('option[value="' + ag.atendente_id + '"]')) {
            selectAtendente.add(new Option(ag.atendente_nome, ag.atendente_id));
        }
        selectAtendente.value = ag.atendente_id;

        aplicarTipoServico(servicoSelecionado);
        document.getElementById('dataUnico').value = ag.data;
        document.getElementById('horarioUnico').value = ag.horario;
    }

    if (cfg.oldDatas && cfg.oldDatas.length) {
        (function() {
            const oldDatas = cfg.oldDatas;
            const oldHorarios = cfg.oldHorarios || [];
            // Sessao sem horario proprio usa o da venda, como no servidor: outro aqui mudaria a venda
            // que ja foi aprovada (ADR-0040).
            const horarioDaVenda = document.getElementById('horario').value || '09:00';
            sessoesTbody.innerHTML = '';
            oldDatas.forEach(function(dataStr, i) {
                sessoesTbody.appendChild(renderLinhaSessao(i, dataStr, oldHorarios[i] || horarioDaVenda));
            });
            document.getElementById('qtdEtapasBadge').textContent = oldDatas.length + (oldDatas.length === 1 ? ' etapa' : ' etapas');
            previewCard.style.display = 'block';
            revalidarEtapas();
        })();
    }

    // ===== RECEBIMENTOS (split de formas de pagamento) =====
    // Sem toggle à vista/a prazo: o comportamento é derivado da(s) forma(s).
    const numeroParcelasInput = document.getElementById('numeroParcelas');
    const primeiroVencimento = document.getElementById('primeiroVencimento');
    const mesReferencia = document.getElementById('mesReferencia');
    const valorPorParcelaHint = document.getElementById('valorPorParcelaHint');
    const crediarioCampos = document.getElementById('crediarioCampos');
    const formaRecebPrazoSelect = document.getElementById('formaRecebimentoPrazoSelect');

    const previewCarneCard = document.getElementById('previewCarneCard');
    const previewCarneBadge = document.getElementById('previewCarneBadge');
    const previewCarneInfo = document.getElementById('previewCarneInfo');
    const carneTbody = document.getElementById('carneTbody');
    const carneTotalFoot = document.getElementById('carneTotalFoot');

    // Catálogo de formas da empresa (embarcado; a busca é client-side).
    const FORMAS = cfg.formas || [];

    const recebToolbar = document.getElementById('recebToolbar');
    const recebVazio = document.getElementById('recebVazio');
    const recebFormaBusca = document.getElementById('recebFormaBusca');
    const recebDropdown = document.getElementById('recebDropdown');
    const recebValorNovo = document.getElementById('recebValorNovo');
    const recebParcelasNovoWrap = document.getElementById('recebParcelasNovoWrap');
    const recebParcelasNovo = document.getElementById('recebParcelasNovo');
    const btnAdicionarRecebimento = document.getElementById('btnAdicionarRecebimento');
    const recebToolbarAviso = document.getElementById('recebToolbarAviso');
    const recebCompletoInfo = document.getElementById('recebCompletoInfo');
    const recebTotalVenda = document.getElementById('recebTotalVenda');
    const recebTotalInformado = document.getElementById('recebTotalInformado');
    const recebDiferenca = document.getElementById('recebDiferenca');

    // Itens já adicionados: { formaId, formaNome, valor, parcelasCartao } (strings).
    let recebimentos = [];
    // Forma escolhida na toolbar (ainda não adicionada).
    let formaNovaToolbar = null;

    // Empresa selecionada no sub-seletor da tela: as formas listadas são só dela.
    const empresaSelect = document.getElementById('empresa_id');
    function empresaSelecionadaId() {
        const v = empresaSelect ? parseInt(empresaSelect.value) : null;
        return v || cfg.empresaId || null;
    }
    function formasDaEmpresa() {
        const eid = empresaSelecionadaId();
        return eid ? FORMAS.filter(f => String(f.empresa_id) === String(eid)) : FORMAS;
    }
    if (empresaSelect) {
        empresaSelect.addEventListener('change', function () {
            // Trocar de empresa invalida as formas escolhidas: recomeça do zero.
            recebimentos = [];
            limparToolbar();
            renderRecebimentos();
            atualizarHabilitacaoPagamento();
        });
    }

    function formaPorId(id) {
        return FORMAS.find(f => String(f.id) === String(id)) || null;
    }

    // Retorna a forma crediário selecionada (se houver) — dita o modo a prazo.
    function linhaCrediario() {
        for (const r of recebimentos) {
            const f = formaPorId(r.formaId);
            if (f && f.forca_a_prazo) return f;
        }
        return null;
    }

    function ehModoCrediario() {
        return !!linhaCrediario();
    }

    function somaRecebimentos() {
        return recebimentos.reduce((acc, r) => acc + (parseFloat(r.valor) || 0), 0);
    }

    function somaCarneAtual() {
        let soma = 0;
        carneTbody.querySelectorAll('input[data-parcela-valor]').forEach(function (el) { soma += parseFloat(el.value) || 0; });
        return soma;
    }

    // O que ainda falta receber (joga a diferença/centavo na próxima forma adicionada).
    function restanteAReceber() {
        return Math.round((obterTotalVenda() - somaRecebimentos()) * 100) / 100;
    }

    function recalcularRecebimentos() {
        const total = obterTotalVenda();
        const soma = somaRecebimentos();
        recebTotalVenda.textContent = 'R$ ' + formatarBR(total);
        recebTotalInformado.textContent = 'R$ ' + formatarBR(soma);

        const diff = Math.round((soma - total) * 100) / 100;
        let txt = 'R$ 0,00';
        let cls = 'text-muted';
        let rotulo = 'Falta';
        if (total > 0 && Math.abs(diff) < 0.01) {
            cls = 'text-success';
        } else if (total > 0 && diff < 0) {
            txt = 'R$ ' + formatarBR(Math.abs(diff));
            cls = 'text-danger';
        } else if (total > 0 && diff > 0) {
            rotulo = 'Passou';
            txt = 'R$ ' + formatarBR(diff);
            cls = 'text-danger';
        }
        const rotuloEl = document.getElementById('recebDiferencaRotulo');
        if (rotuloEl) rotuloEl.textContent = rotulo;
        recebDiferenca.textContent = txt;
        recebDiferenca.className = 'fw-bold ' + cls;
        atualizarValorNovoDefault();
        atualizarToolbarEstado();
    }

    // Quando o total já foi coberto, não há mais o que receber: inativa a barra
    // de inclusão (não deixa adicionar valor além do total). Excluir um item reabre.
    function atualizarToolbarEstado() {
        if (!recebToolbar) return;
        // Card não pronto: quem controla o disable é atualizarHabilitacaoPagamento.
        if (cardPagamento && cardPagamento.classList.contains('opacity-50')) return;
        // No crediário a barra já fica escondida; nada a inativar.
        if (ehModoCrediario()) {
            if (recebCompletoInfo) recebCompletoInfo.style.display = 'none';
            return;
        }
        const completo = obterTotalVenda() > 0 && restanteAReceber() <= 0.001;
        [recebFormaBusca, recebValorNovo, recebParcelasNovo, btnAdicionarRecebimento].forEach(function (el) {
            if (el) el.disabled = completo;
        });
        recebToolbar.classList.toggle('opacity-50', completo);
        if (recebCompletoInfo) recebCompletoInfo.style.display = completo ? '' : 'none';
        if (completo && recebDropdown) recebDropdown.style.display = 'none';
    }

    // Valor sugerido para o PRÓXIMO recebimento = o que falta. Não atropela o
    // que o usuário está digitando na toolbar.
    function atualizarValorNovoDefault() {
        if (!recebValorNovo || document.activeElement === recebValorNovo) return;
        if (formaNovaToolbar && formaNovaToolbar.forca_a_prazo) {
            recebValorNovo.value = (obterTotalVenda() || 0).toFixed(2);
            return;
        }
        const restante = restanteAReceber();
        recebValorNovo.value = restante > 0 ? restante.toFixed(2) : '';
    }

    function avisarToolbar(msg) {
        if (!recebToolbarAviso) return;
        recebToolbarAviso.textContent = msg || '';
        recebToolbarAviso.style.display = msg ? '' : 'none';
    }

    function limparToolbar() {
        formaNovaToolbar = null;
        if (recebFormaBusca) recebFormaBusca.value = '';
        if (recebDropdown) recebDropdown.style.display = 'none';
        if (recebParcelasNovoWrap) recebParcelasNovoWrap.style.display = 'none';
        if (recebParcelasNovo) recebParcelasNovo.value = '1';
        avisarToolbar('');
    }

    // A forma é de parcelamento no cartão? (cartão de crédito parcelável)
    // `permite_parcelas` é derivado do tipo e só o crédito o tem — é o eixo único.
    // Espelha a guarda do LeitorDaVenda::recebimentos.
    function formaParcelavel(forma) {
        return !!(forma && forma.permite_parcelas);
    }

    // Dropdown de busca de formas da toolbar (filtro client-side, só da empresa).
    function montarDropdownToolbar(filtro) {
        const q = (filtro || '').toLowerCase();
        const itens = formasDaEmpresa().filter(f => f.nome.toLowerCase().includes(q));
        recebDropdown.innerHTML = '';
        if (itens.length === 0) {
            const vazio = document.createElement('div');
            vazio.className = 'px-3 py-2 text-muted fs-13';
            vazio.textContent = 'Nenhuma forma encontrada.';
            recebDropdown.appendChild(vazio);
        } else {
            itens.forEach(f => {
                const item = document.createElement('button');
                item.type = 'button';
                item.className = 'dropdown-item text-wrap';
                item.textContent = f.nome;
                item.addEventListener('mousedown', function (e) {
                    e.preventDefault(); // evita o blur antes do clique
                    escolherFormaToolbar(f);
                });
                recebDropdown.appendChild(item);
            });
        }
        recebDropdown.style.display = '';
    }

    function escolherFormaToolbar(forma) {
        formaNovaToolbar = forma;
        recebFormaBusca.value = forma.nome;
        recebDropdown.style.display = 'none';
        avisarToolbar('');
        // Parcelas só entram na barra quando a forma é de parcelamento (cartão),
        // pois o item, depois de adicionado, não é mais editável (só excluído).
        const parcelavel = formaParcelavel(forma);
        if (recebParcelasNovoWrap) recebParcelasNovoWrap.style.display = parcelavel ? '' : 'none';
        if (recebParcelasNovo) {
            recebParcelasNovo.value = '1';
            if (parcelavel && forma.max_parcelas) recebParcelasNovo.max = forma.max_parcelas;
        }
        atualizarValorNovoDefault();
        recebValorNovo.focus();
    }

    // Adiciona um recebimento a partir da toolbar (forma + valor).
    function tentarAdicionar() {
        if (!formaNovaToolbar) {
            avisarToolbar('Busque e selecione uma forma de recebimento.');
            recebFormaBusca.focus();
            return;
        }
        const forma = formaNovaToolbar;

        if (forma.forca_a_prazo) {
            // Crediário é single-line e financia o total; não combina com outras formas.
            if (recebimentos.length > 0) {
                avisarToolbar('Crediário não pode ser combinado com outras formas de recebimento.');
                return;
            }
            recebimentos.push({ formaId: String(forma.id), formaNome: forma.nome, valor: (obterTotalVenda() || 0).toFixed(2), parcelasCartao: '' });
        } else {
            if (ehModoCrediario()) {
                avisarToolbar('Há um crediário na venda. Remova-o para usar outras formas.');
                return;
            }
            const valor = parseFloat(recebValorNovo.value);
            if (!(valor > 0)) {
                avisarToolbar('Informe o valor deste recebimento.');
                recebValorNovo.focus();
                return;
            }
            // Parcelas do cartão definidas AGORA (o item não será mais editável).
            let parcelasCartao = '';
            if (formaParcelavel(forma)) {
                const p = parseInt(recebParcelasNovo.value) || 1;
                const max = forma.max_parcelas || 1;
                parcelasCartao = String(Math.min(Math.max(1, p), max));
            }
            recebimentos.push({
                formaId: String(forma.id),
                formaNome: forma.nome,
                valor: valor.toFixed(2),
                parcelasCartao: parcelasCartao,
            });
        }
        limparToolbar();
        renderRecebimentos();
        recebFormaBusca.focus();
    }

    if (recebFormaBusca) {
        recebFormaBusca.addEventListener('focus', function () { montarDropdownToolbar(recebFormaBusca.value); });
        recebFormaBusca.addEventListener('input', function () {
            formaNovaToolbar = null; // digitar limpa a seleção até escolher de novo
            if (recebParcelasNovoWrap) recebParcelasNovoWrap.style.display = 'none';
            montarDropdownToolbar(recebFormaBusca.value);
        });
        recebFormaBusca.addEventListener('blur', function () {
            setTimeout(function () { recebDropdown.style.display = 'none'; }, 150);
        });
    }
    btnAdicionarRecebimento.addEventListener('click', tentarAdicionar);

    // Item já adicionado: SOMENTE-LEITURA (forma + valor + parcelas). Para alterar,
    // exclua e adicione de novo. Os valores vão ao backend por hidden inputs.
    function criarItemRecebimento(r, idx) {
        const forma = formaPorId(r.formaId);
        const parcelas = parseInt(r.parcelasCartao) || 0;
        const badgeParc = parcelas > 1
            ? '<span class="badge bg-soft-primary text-primary ms-2">' + parcelas + 'x no cartão</span>'
            : '';
        const wrap = document.createElement('div');
        wrap.className = 'receb-linha border rounded p-3 mb-2';
        wrap.dataset.recebIdx = idx;
        wrap.innerHTML =
            '<div class="d-flex align-items-center justify-content-between gap-3">' +
                '<div class="flex-grow-1" style="min-width:0;">' +
                    '<div class="fw-semibold text-dark">' + escaparHtml(r.formaNome || (forma ? forma.nome : '')) + badgeParc + '</div>' +
                    '<div class="fs-13 text-muted">R$ ' + formatarBR(parseFloat(r.valor) || 0) + '</div>' +
                '</div>' +
                '<button type="button" class="btn btn-sm btn-light text-danger receb-remover flex-shrink-0"><i class="feather-trash-2 me-1"></i>Excluir</button>' +
                '<input type="hidden" name="recebimentos[' + idx + '][forma_pagamento_id]" value="' + escaparHtml(r.formaId || '') + '">' +
                '<input type="hidden" name="recebimentos[' + idx + '][valor]" value="' + escaparHtml(r.valor || '') + '">' +
                (r.parcelasCartao ? '<input type="hidden" name="recebimentos[' + idx + '][parcelas_cartao]" value="' + escaparHtml(r.parcelasCartao) + '">' : '') +
            '</div>';

        wrap.querySelector('.receb-remover').addEventListener('click', function () {
            recebimentos.splice(idx, 1);
            renderRecebimentos();
        });

        return wrap;
    }

    function renderRecebimentos() {
        recebimentosLista.innerHTML = '';
        recebimentos.forEach(function (r, idx) {
            recebimentosLista.appendChild(criarItemRecebimento(r, idx));
        });
        if (recebVazio) recebVazio.style.display = recebimentos.length ? 'none' : '';
        sincronizarModoPagamento();
        recalcularRecebimentos();
        atualizarPreviewCarne();
    }

    // Ajusta a UI ao modo derivado das formas: crediário (a prazo, single-line,
    // mostra o carnê e esconde a toolbar) x imediato (split via toolbar).
    function sincronizarModoPagamento() {
        const formaCred = linhaCrediario();
        const modoCred = !!formaCred;

        crediarioCampos.style.display = modoCred ? '' : 'none';
        crediarioCampos.querySelectorAll('input, select').forEach(function (el) { el.disabled = !modoCred; });
        previewCarneCard.style.display = modoCred ? '' : 'none';
        if (recebToolbar) recebToolbar.style.display = modoCred ? 'none' : '';

        numeroParcelasInput.max = (modoCred && formaCred.max_parcelas) ? formaCred.max_parcelas : 24;
    }

    // Total da venda = o cobrado (o que o cliente paga), pela mesma conta do resumo.
    function obterTotalVenda() {
        return calcularVenda().cobradoC / 100;
    }

    // So para exibir (nunca para valor de campo): "5.077,16", como o resumo da venda.
    function formatarBR(v) { return v.toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }

    function formatarDataBR(dateObj) {
        const d = String(dateObj.getDate()).padStart(2, '0');
        const m = String(dateObj.getMonth() + 1).padStart(2, '0');
        return d + '/' + m + '/' + dateObj.getFullYear();
    }

    function adicionarMeses(base, meses) {
        const d = new Date(base.getFullYear(), base.getMonth() + meses, base.getDate());
        return d;
    }

    function dataIsoToMonth(iso) { return iso.substring(0, 7); }

    function recalcularSomaCarne() {
        const inputs = carneTbody.querySelectorAll('input[data-parcela-valor]');
        let soma = 0;
        inputs.forEach(function (el) { soma += parseFloat(el.value) || 0; });

        carneTotalFoot.textContent = 'R$ ' + formatarBR(soma);

        const total = obterTotalVenda();
        const diff = Math.round((soma - total) * 100) / 100;
        const badge = document.getElementById('carneDiferencaBadge');
        const badgeTxt = document.getElementById('carneDiferencaTexto');
        if (badge) {
            if (Math.abs(diff) < 0.01 || total <= 0) {
                badge.style.display = 'none';
            } else {
                badge.style.display = '';
                badgeTxt.textContent = (diff > 0 ? 'Excedendo' : 'Faltando') + ' R$ ' + formatarBR(Math.abs(diff));
            }
        }
    }

    function atualizarPreviewCarne() {
        if (!ehModoCrediario()) {
            valorPorParcelaHint.textContent = '';
            previewCarneBadge.textContent = '';
            carneTbody.innerHTML = '';
            carneTotalFoot.textContent = 'R$ 0,00';
            return;
        }

        const n = parseInt(numeroParcelasInput.value) || 0;
        const total = obterTotalVenda();

        if (n < 2 || n > 24) {
            valorPorParcelaHint.textContent = 'Informe entre 2 e 24 parcelas.';
            carneTbody.innerHTML = '<tr><td colspan="4" class="text-center text-muted py-4">Informe 2 a 24 parcelas.</td></tr>';
            previewCarneBadge.textContent = '';
            carneTotalFoot.textContent = 'R$ 0,00';
            return;
        }
        if (total <= 0) {
            valorPorParcelaHint.textContent = '';
            carneTbody.innerHTML = '<tr><td colspan="4" class="text-center text-muted py-4">Informe o valor da venda para simular as parcelas.</td></tr>';
            previewCarneBadge.textContent = n + 'x';
            carneTotalFoot.textContent = 'R$ 0,00';
            return;
        }

        const vencRaw = primeiroVencimento.value;
        if (!vencRaw) {
            carneTbody.innerHTML = '<tr><td colspan="4" class="text-center text-muted py-4">Informe o primeiro vencimento.</td></tr>';
            return;
        }

        const porParcela = Math.round((total / n) * 100) / 100;
        const ultima = Math.round((total - porParcela * (n - 1)) * 100) / 100;

        valorPorParcelaHint.textContent = n + 'x de R$ ' + formatarBR(porParcela);
        previewCarneBadge.textContent = n + ' parcelas';
        previewCarneInfo.textContent =
            'Ajuste valor, vencimento e competência de cada parcela se necessário. A soma precisa bater com o total da venda.';

        const baseVenc = new Date(vencRaw + 'T12:00:00');
        const linhas = [];
        for (let i = 1; i <= n; i++) {
            const venc = adicionarMeses(baseVenc, i - 1);
            const vencIso = venc.getFullYear() + '-' +
                String(venc.getMonth() + 1).padStart(2, '0') + '-' +
                String(venc.getDate()).padStart(2, '0');
            // Competencia da parcela = mes do seu vencimento.
            const mesRefParcela = vencIso.substring(0, 7);
            const val = i === n ? ultima : porParcela;
            const idx = i - 1;
            linhas.push(
                '<tr>' +
                '<td><span class="fw-semibold">' + i + '/' + n + '</span>' +
                '<input type="hidden" name="parcelas[' + idx + '][numero]" value="' + i + '">' +
                '<input type="hidden" name="parcelas[' + idx + '][total]" value="' + n + '">' +
                '</td>' +
                '<td><input type="date" name="parcelas[' + idx + '][data_vencimento]" ' +
                '       class="form-control form-control-sm" data-parcela-vencimento value="' + vencIso + '" required></td>' +
                '<td><input type="month" name="parcelas[' + idx + '][mes_referencia]" ' +
                '       class="form-control form-control-sm" data-parcela-mes-ref value="' + mesRefParcela + '" required></td>' +
                '<td class="text-end"><input type="number" step="0.01" min="0.01" data-parcela-valor ' +
                '       name="parcelas[' + idx + '][valor]" ' +
                '       class="form-control form-control-sm text-end" value="' + val.toFixed(2) + '" required></td>' +
                '</tr>'
            );
        }
        carneTbody.innerHTML = linhas.join('');

        // Quando o usuario muda o vencimento de uma parcela manualmente, atualiza
        // a competencia daquela linha (a menos que ja tenha sido editada manual).
        carneTbody.querySelectorAll('input[data-parcela-vencimento]').forEach(function (el) {
            el.addEventListener('change', function () {
                const tr = el.closest('tr');
                const mesRefInput = tr.querySelector('input[data-parcela-mes-ref]');
                if (mesRefInput && el.value) {
                    mesRefInput.value = el.value.substring(0, 7);
                }
            });
        });

        carneTbody.querySelectorAll('input[data-parcela-valor]').forEach(function (el) {
            el.addEventListener('input', recalcularSomaCarne);
        });

        recalcularSomaCarne();
    }

    // Quando o total da venda muda (valor das etapas ou carrinho), reavalia o card,
    // atualiza o resumo e o valor sugerido; no crediário mantém o item = total.
    function aoMudarTotalVenda() {
        atualizarHabilitacaoPagamento();
        if (cardPagamento.classList.contains('opacity-50')) return;
        if (ehModoCrediario() && recebimentos[0]) {
            recebimentos[0].valor = (obterTotalVenda() || 0).toFixed(2);
            renderRecebimentos();
        } else {
            recalcularRecebimentos();
        }
    }

    numeroParcelasInput.addEventListener('input', atualizarPreviewCarne);
    primeiroVencimento.addEventListener('change', atualizarPreviewCarne);
    mesReferencia.addEventListener('change', atualizarPreviewCarne);
    // O total muda pelo atualizarResumoVenda (carrinho, cobrado, etapas), que chama aoMudarTotalVenda.

    // ── Habilitação do card de Pagamento conforme estado da venda ──
    const cardPagamento = document.getElementById('cardPagamento');
    const pagamentoAvisoInline = document.getElementById('pagamentoAvisoInline');
    const pagamentoAvisoTexto = document.getElementById('pagamentoAvisoTexto');

    function obterEstadoVenda() {
        const tipo = tipoVendaInput.value;
        if (tipo === 'produto') {
            if (carrinhoItens.length === 0) {
                return { pronto: false, motivo: 'Adicione ao menos 1 produto ao carrinho.' };
            }
            return { pronto: true, motivo: '' };
        }
        if (!servicoSelecionado) {
            return { pronto: false, motivo: 'Selecione um serviço para a venda.' };
        }
        const tipoServ = (typeof servicoSelecionado.tipo === 'object' && servicoSelecionado.tipo !== null)
            ? (servicoSelecionado.tipo.value || servicoSelecionado.tipo)
            : servicoSelecionado.tipo;
        if (tipoServ === 'etapas') {
            const vt = parseFloat(document.getElementById('valorTotal').value) || 0;
            if (vt <= 0) return { pronto: false, motivo: 'Informe o valor cobrado da venda.' };
            if (temEtapasDuplicadas) return { pronto: false, motivo: 'Há sessões repetidas (mesma data e horário). Ajuste as datas destacadas antes de salvar.' };
        }
        return { pronto: true, motivo: '' };
    }

    // Coleta TODAS as pendencias que impedem salvar, com rotulo amigavel e o
    // elemento a destacar/focar — usado no submit para dizer exatamente o que falta.
    function coletarPendencias() {
        const pend = [];
        const add = (el, label) => pend.push({ el: el || null, label });
        const tipo = tipoVendaInput.value;

        if (tipo === 'produto') {
            if (carrinhoItens.length === 0) {
                add(document.getElementById('produtoSearch'), 'Adicione ao menos 1 produto ao carrinho');
            }
        } else {
            if (!document.getElementById('clienteHidden').value) {
                add(document.getElementById('clienteSearch'), 'Selecione o cliente');
            }
            if (!servicoSelecionado) {
                add(document.getElementById('servicoSearch'), 'Selecione o serviço');
            }
            if (!document.getElementById('atendenteSelect').value) {
                add(document.getElementById('atendenteSelect'), 'Selecione o atendente');
            }
            if (servicoSelecionado) {
                const tipoServ = (typeof servicoSelecionado.tipo === 'object' && servicoSelecionado.tipo !== null)
                    ? (servicoSelecionado.tipo.value || servicoSelecionado.tipo)
                    : servicoSelecionado.tipo;
                if (tipoServ === 'etapas') {
                    if (!document.getElementById('horario').value) add(document.getElementById('horario'), 'Informe o horário das sessões');
                    if ((parseFloat(document.getElementById('valorTotal').value) || 0) <= 0) add(document.getElementById('valorTotal'), 'Informe o valor cobrado');
                    if (sessoesTbody.querySelectorAll('tr').length === 0) add(document.getElementById('btnGerarPreview'), 'Gere o preview das etapas para definir as datas');
                    if (temEtapasDuplicadas) add(sessoesTbody, 'Há sessões repetidas (mesma data e horário)');
                } else {
                    if (!document.getElementById('dataUnico').value) add(document.getElementById('dataUnico'), 'Informe a data do atendimento');
                    if (!document.getElementById('horarioUnico').value) add(document.getElementById('horarioUnico'), 'Informe o horário');
                    if (!MODO_COBRANCA && valorCobradoUnico.value !== '' && !(parseFloat(valorCobradoUnico.value) > 0)) add(valorCobradoUnico, 'Informe o valor cobrado');
                }
            }
        }

        // Recebimentos: so cobra quando o card ja esta habilitado (dados basicos ok).
        if (!cardPagamento.classList.contains('opacity-50')) {
            if (!mesReferencia.value) add(mesReferencia, 'Informe a competência (mês de referência)');

            if (recebimentos.length === 0) {
                add(recebFormaBusca, 'Adicione ao menos uma forma de recebimento');
            } else if (ehModoCrediario()) {
                if (!(parseInt(numeroParcelasInput.value) >= 2)) add(numeroParcelasInput, 'Informe o número de parcelas (mínimo 2)');
                if (!primeiroVencimento.value) add(primeiroVencimento, 'Informe o primeiro vencimento');
                if (formaRecebPrazoSelect && !formaRecebPrazoSelect.value) add(formaRecebPrazoSelect, 'Selecione a forma de recebimento');
                const totalCred = obterTotalVenda();
                if (totalCred > 0 && Math.abs(somaCarneAtual() - totalCred) > 0.01) {
                    add(carneTbody, 'A soma das parcelas deve ser igual ao total da venda');
                }
            } else {
                const total = obterTotalVenda();
                const soma = somaRecebimentos();
                if (total > 0 && Math.abs(soma - total) > 0.01) {
                    add(recebimentosLista, 'A soma dos recebimentos (R$ ' + formatarBR(soma) + ') deve bater com o total da venda (R$ ' + formatarBR(total) + ')');
                }
            }
        }

        return pend;
    }

    // Parcelas ajustadas a mao que voltaram do servidor (erro de validacao ou pedido de aprovacao): o
    // carne acabou de ser recalculado em partes iguais e so aqui recebe de volta o que foi digitado.
    function restaurarParcelas() {
        const linhas = Array.from(carneTbody.querySelectorAll('tr')).filter(tr => tr.querySelector('input[data-parcela-valor]'));
        if (!cfg.parcelasOld.length || linhas.length !== cfg.parcelasOld.length) return;

        linhas.forEach(function(tr, i) {
            const parcela = cfg.parcelasOld[i];
            const valor = parseFloat(parcela.valor);
            if (!isNaN(valor)) tr.querySelector('input[data-parcela-valor]').value = valor.toFixed(2);
            if (parcela.data_vencimento) tr.querySelector('input[data-parcela-vencimento]').value = parcela.data_vencimento;
            if (parcela.mes_referencia) tr.querySelector('input[data-parcela-mes-ref]').value = String(parcela.mes_referencia).slice(0, 7);
        });
        recalcularSomaCarne();
    }

    const PAGAMENTO_DEFAULTS = {
        numeroParcelas: '2',
        primeiroVencimento: cfg.pagamentoDefaults.primeiroVencimento,
        mesReferencia: cfg.pagamentoDefaults.mesReferencia,
    };

    function resetarPagamentoDefault() {
        recebimentos = [];
        limparToolbar();
        numeroParcelasInput.value = PAGAMENTO_DEFAULTS.numeroParcelas;
        primeiroVencimento.value = PAGAMENTO_DEFAULTS.primeiroVencimento;
        mesReferencia.value = PAGAMENTO_DEFAULTS.mesReferencia;
        if (formaRecebPrazoSelect) formaRecebPrazoSelect.value = 'carne';
        valorPorParcelaHint.textContent = '';
        previewCarneBadge.textContent = '';
        previewCarneInfo.textContent = 'Simulação das parcelas que serão geradas ao salvar.';
        carneTbody.innerHTML = '';
        carneTotalFoot.textContent = 'R$ 0,00';
        renderRecebimentos();
    }

    let ultimoEstadoPronto = null;

    function atualizarHabilitacaoPagamento() {
        const { pronto, motivo } = obterEstadoVenda();

        // Reset só na transição pronto → não pronto, pra não apagar old() após erro de validação
        if (ultimoEstadoPronto === true && !pronto) {
            resetarPagamentoDefault();
        }
        ultimoEstadoPronto = pronto;

        cardPagamento.classList.toggle('opacity-50', !pronto);
        cardPagamento.querySelectorAll('input, select, textarea').forEach(function(el) {
            el.disabled = !pronto;
        });

        if (pronto) {
            pagamentoAvisoInline.style.display = 'none';
            sincronizarModoPagamento();
            recalcularRecebimentos();
            atualizarPreviewCarne();
        } else {
            pagamentoAvisoTexto.textContent = motivo;
            pagamentoAvisoInline.style.display = '';
            previewCarneCard.style.display = 'none';
        }
    }

    // Recalcular habilitação quando o carrinho é alterado
    const origRenderCarrinho = renderCarrinho;
    renderCarrinho = function() {
        origRenderCarrinho.apply(this, arguments);
        atualizarHabilitacaoPagamento();
    };

    // Repopula os recebimentos a partir do old() (após erro de validação).
    if (Array.isArray(cfg.recebimentosOld) && cfg.recebimentosOld.length) {
        recebimentos = cfg.recebimentosOld.map(function (o) {
            const forma = formaPorId(o.forma_pagamento_id);
            return {
                formaId: o.forma_pagamento_id ? String(o.forma_pagamento_id) : '',
                formaNome: forma ? forma.nome : '',
                valor: (o.valor !== undefined && o.valor !== null) ? String(o.valor) : '',
                parcelasCartao: (o.parcelas_cartao !== undefined && o.parcelas_cartao !== null) ? String(o.parcelas_cartao) : '',
            };
        });
    }

    renderRecebimentos();
    atualizarHabilitacaoPagamento();
    pagamentoIniciado = true;
    atualizarResumoVenda();
    restaurarParcelas();

    // Bloqueia o submit e lista TUDO que falta, destacando e rolando ate o 1o campo.
    const formNovaVenda = document.getElementById('formNovaVenda');

    formNovaVenda.addEventListener('submit', function(e) {
        formNovaVenda.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));

        // Esperando a resposta: nao ha o que enviar.
        if (aprovacao && aprovacao.situacao() === 'pendente') { e.preventDefault(); return; }

        const pendencias = coletarPendencias();
        if (pendencias.length === 0) {
            if (!precisaPedir()) return; // tudo certo — deixa enviar (o servidor confere de novo)

            e.preventDefault();
            if (aprovacao) aprovacao.pedir();
            return;
        }

        e.preventDefault();
        pendencias.forEach(function(p) {
            if (p.el && p.el.classList) p.el.classList.add('is-invalid');
        });

        const primeiro = pendencias[0].el;
        if (primeiro) {
            primeiro.scrollIntoView({ behavior: 'smooth', block: 'center' });
            if (typeof primeiro.focus === 'function') {
                try { primeiro.focus({ preventScroll: true }); } catch (_) { primeiro.focus(); }
            }
        }

        const itens = pendencias.map(function(p) {
            const d = document.createElement('div');
            d.textContent = p.label;
            return '<li>' + d.innerHTML + '</li>';
        }).join('');
        window.Swal.fire({
            icon: 'warning',
            title: 'Faltam dados para concluir a venda',
            html: '<ul style="text-align:left;margin:0;padding-left:1.2rem;line-height:1.7;">' + itens + '</ul>',
            confirmButtonColor: '#3454d1',
        });
    });

    if (document.getElementById('aprovacaoPainel')) {
        aprovacao = montarAprovacao({
            form: formNovaVenda,
            campos: document.getElementById('vendaCampos'),
            urls: { aprovacoes: cfg.urls.aprovacoes, vendas: cfg.urls.vendas },
            pedido: cfg.pedido || null,
            resumo: resumoDoDesconto,
            aoMudar: pintarBotoes,
            aoMudarLimite: function(novo) {
                limite = novo === null || novo === undefined ? null : parseFloat(novo);
                atualizarResumoVenda();
            },
        });
        aprovacao.retomar();
    }

    // Limpa o destaque de erro assim que o usuario corrige o campo.
    formNovaVenda.addEventListener('input', function(e) {
        if (e.target && e.target.classList) e.target.classList.remove('is-invalid');
    });
    formNovaVenda.addEventListener('change', function(e) {
        if (e.target && e.target.classList) e.target.classList.remove('is-invalid');
    });

    // AJAX Search — Serviço
    initAjaxSearch({
        inputId: 'servicoSearch',
        hiddenId: 'servicoHidden',
        url: cfg.urls.servicos,
        renderItem: function(item) {
            var tipo = item.tipo;
            if (typeof tipo === 'object' && tipo !== null) tipo = tipo.value || tipo;
            var badge = tipo === 'etapas' ? '<span class="badge bg-info ms-1">Etapas</span>' : '<span class="badge bg-secondary ms-1">Único</span>';
            var mini = item.imagem_thumb_url ? '<img src="' + escaparHtml(item.imagem_thumb_url) + '" class="rounded me-2" style="width:32px;height:32px;object-fit:cover;vertical-align:middle;">' : '';
            return mini + '<strong>' + escaparHtml(item.nome) + '</strong> ' + badge + '<br><small class="text-muted">R$ ' + parseFloat(item.valor).toFixed(2).replace('.', ',') + ' — ' + escaparHtml(item.duracao) + ' min</small>';
        },
        displayText: function(item) { return item.nome; },
        onSelect: function(item) {
            servicoSelecionado = item;
            // Servico novo, tabela nova: o cobrado volta a acompanhar a tabela.
            delete document.getElementById('valorTotal').dataset.editado;
            delete document.getElementById('valorCobradoUnico').dataset.editado;
            aplicarTipoServico(item);
            atualizarHabilitacaoPagamento();
        },
        onClear: function() {
            servicoSelecionado = null;
            aplicarTipoServico(null);
            atualizarHabilitacaoPagamento();
        },
    });

    // ===== Card do cliente selecionado =====
    function escaparHtml(valor) {
        if (valor === null || valor === undefined) return '';
        return String(valor)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function limparClienteCard() {
        var card = document.getElementById('clienteCard');
        if (!card) return;
        card.innerHTML = '';
        card.style.display = 'none';
    }

    function trocarCliente() {
        var input = document.getElementById('clienteSearch');
        var hidden = document.getElementById('clienteHidden');
        if (input) { input.value = ''; input.disabled = false; }
        if (hidden) hidden.value = '';
        limparClienteCard();
        if (input) input.focus();
    }

    function renderClienteCard(item) {
        var card = document.getElementById('clienteCard');
        if (!card || !item) return;

        var fichaCompleta = Object.prototype.hasOwnProperty.call(item, 'cpf');
        var inicial = item.nome ? item.nome.trim().charAt(0).toUpperCase() : '?';
        var fotoUrl = item.imagem_thumb_url || item.imagem_url;
        var avatar = fotoUrl
            ? '<img src="' + escaparHtml(fotoUrl) + '" alt="' + escaparHtml(item.nome) + '" class="rounded-circle flex-shrink-0" style="width:40px;height:40px;object-fit:cover;">'
            : '<div class="bg-primary text-white rounded-circle fw-bold d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width:40px;height:40px;">' + escaparHtml(inicial) + '</div>';

        var telefone = item.telefone ? escaparHtml(item.telefone) : '-';
        if (item.telefone && item.telefone_whatsapp) {
            telefone += ' <span class="badge bg-success ms-1"><i class="feather-message-circle me-1"></i>WhatsApp</span>';
        }

        var sexo = item.sexo === 'M' ? 'Masculino'
            : item.sexo === 'F' ? 'Feminino'
            : item.sexo === 'outro' ? 'Outro'
            : '-';

        var nascimento = '-';
        if (item.data_nascimento) {
            nascimento = escaparHtml(item.data_nascimento);
            if (item.idade !== null && item.idade !== undefined) {
                nascimento += ' <small class="text-muted">(' + escaparHtml(item.idade) + ' anos)</small>';
            }
        }

        var endLinhas = [];
        if (item.logradouro) {
            endLinhas.push(escaparHtml(item.logradouro)
                + (item.numero ? ', ' + escaparHtml(item.numero) : '')
                + (item.complemento ? ' - ' + escaparHtml(item.complemento) : ''));
        }
        if (item.bairro) endLinhas.push(escaparHtml(item.bairro));
        if (item.cidade || item.estado) {
            endLinhas.push(escaparHtml(item.cidade || '')
                + (item.estado ? (item.cidade ? ' - ' : '') + escaparHtml(item.estado) : ''));
        }
        if (item.cep) endLinhas.push('CEP: ' + escaparHtml(item.cep));
        var endereco = endLinhas.length ? endLinhas.join('<br>') : '-';

        function campo(label, valor, colClass) {
            return '<div class="' + colClass + '">'
                + '<div class="fs-11 text-uppercase text-muted mb-1">' + label + '</div>'
                + '<div class="fw-semibold">' + valor + '</div>'
                + '</div>';
        }

        card.innerHTML =
            '<div class="card border shadow-none mb-0">'
                + '<div class="card-body">'
                    + '<div class="d-flex align-items-center justify-content-between mb-3">'
                        + '<div class="hstack gap-3">'
                            + avatar
                            + '<h6 class="mb-0 fw-bold">' + escaparHtml(item.nome || '') + '</h6>'
                        + '</div>'
                        + '<button type="button" id="clienteTrocar" class="btn btn-sm btn-light">'
                            + '<i class="feather-refresh-cw me-1"></i>Trocar cliente'
                        + '</button>'
                    + '</div>'
                    + '<div class="row g-3">'
                        + campo('Telefone', telefone, 'col-6 col-md-4')
                        // Ficha completa so para quem pode ver clientes: a busca de quem so vende
                        // devolve nome e telefone. Sem as linhas, nao parece "cliente sem CPF".
                        + (fichaCompleta
                            ? campo('Email', item.email ? escaparHtml(item.email) : '-', 'col-6 col-md-4')
                                + campo('CPF', item.cpf ? escaparHtml(item.cpf) : '-', 'col-6 col-md-4')
                                + campo('Nascimento', nascimento, 'col-6 col-md-4')
                                + campo('Sexo', sexo, 'col-6 col-md-4')
                                + campo('Endereço', endereco, 'col-12 col-md-8')
                            : '')
                    + '</div>'
                + '</div>'
            + '</div>';

        card.style.display = '';

        // Trava o campo de busca enquanto há cliente selecionado (evita troca acidental)
        var clienteInput = document.getElementById('clienteSearch');
        if (clienteInput) clienteInput.disabled = true;

        var btnTrocar = document.getElementById('clienteTrocar');
        if (btnTrocar) btnTrocar.addEventListener('click', trocarCliente);
    }

    // AJAX Search — Cliente
    initAjaxSearch({
        inputId: 'clienteSearch',
        hiddenId: 'clienteHidden',
        url: cfg.urls.clientes,
        renderItem: function(item) {
            var mini = item.imagem_thumb_url ? '<img src="' + escaparHtml(item.imagem_thumb_url) + '" class="rounded-circle me-2" style="width:32px;height:32px;object-fit:cover;vertical-align:middle;">' : '';
            return mini + '<strong>' + escaparHtml(item.nome) + '</strong>' + (item.telefone ? '<br><small class="text-muted">' + escaparHtml(item.telefone) + '</small>' : '');
        },
        displayText: function(item) { return item.nome; },
        onSelect: function(item) { renderClienteCard(item); },
        onClear: function() { limparClienteCard(); },
    });

    // Renderiza o card se houver cliente pré-selecionado (repopulação após erro de validação)
    if (cfg.clienteSelecionado) {
        renderClienteCard(cfg.clienteSelecionado);
    }

    // AJAX Search — Produto
    initAjaxSearch({
        inputId: 'produtoSearch',
        hiddenId: 'produtoHidden',
        url: cfg.urls.produtos,
        renderItem: function(item) {
            var mini = item.imagem_thumb_url ? '<img src="' + escaparHtml(item.imagem_thumb_url) + '" class="rounded me-2" style="width:32px;height:32px;object-fit:cover;vertical-align:middle;">' : '';
            return mini + '<strong>' + escaparHtml(item.nome) + '</strong><br><small class="text-muted">R$ ' + parseFloat(item.valor_venda).toFixed(2).replace('.', ',') + ' — ' + escaparHtml(item.quantidade) + ' em estoque</small>';
        },
        displayText: function(item) { return item.nome; },
        onSelect: function(item) {
            produtoSelecionado = item;
            produtoPreco.value = parseFloat(item.valor_venda).toFixed(2);
            produtoQtd.value = 1;
            produtoQtd.focus();
        },
        onClear: function() {
            produtoSelecionado = null;
            produtoPreco.value = '';
        },
    });
});
