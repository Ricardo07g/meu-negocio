---
paths:
  - "app/Modules/Venda/**"
---

# Modulo: Venda

Frente de venda transacional (com `empresa_id`). **Tres tipos**: servico unico, servico em etapas
(`VendaEtapas`) e produtos (`VendaProduto` + carrinho multi-item). Cada venda gera um `Pagamento`
(titulo + parcelas). **Nao existe mais "venda pacote"** — foi renomeado para `VendaEtapas`.

## Entidades & status
- **`VendaEtapas`** (`vendas_etapas`): BaseModel + EmpresaTrait, RegistraAtividade, SoftDeletes.
  Campos: `cliente_id`, `servico_id`, `atendente_id`, `data` (1a sessao), `valor_total`, `desconto`,
  `acrescimo`, `qtd_etapas`, `status`, `observacao`. Relacoes: `agendamentos` (HasMany via
  `venda_etapas_id`), `pagamento` (HasOne). Metodos `etapasRealizadas()`/`etapasPendentes()` contam
  agendamentos por status.
  Enum **`StatusVendaEtapas`**: `Ativo`, `Concluido`, `Cancelado` (label/cor success/primary/danger).
- **`VendaProduto`** (`vendas_produto`): mesmos traits. Campos: `cliente_id` (nullable),
  `usuario_id` (vendedor), `data`, `subtotal`, `desconto`, `acrescimo`, `valor_total`, `status`,
  `observacao`. Relacoes: `itens` (HasMany `VendaProdutoItem`), `pagamento` (HasOne).
  Enum **`StatusVendaProduto`**: `Ativa`, `Cancelada`.
- **`VendaProdutoItem`** (`venda_produto_itens`): `Model` direto (NAO BaseModel — sem tenancy
  proprio, herda da venda). Campos: `produto_id`, `descricao`, `quantidade`, `valor_unitario`,
  `desconto`, `acrescimo`, `subtotal`.
- **Servico unico nao tem model proprio** — a venda "unica" e apenas 1 `Agendamento` (FK
  `venda_etapas_id` NULL) + 1 `Pagamento` (FK `agendamento_id`). Listagem agrega os 3 tipos.
  **So e venda o agendamento que TEM titulo** (`whereHas('pagamento')` em `listar`) — agendamento
  solto e agenda, nao faturamento (ADR-0018).

## Camadas-chave
- **`VendaController`**: `store` -> `processarVenda` roteia por `tipo_venda`/`servico->isEtapas()`.
  Escrita envolta em `comEmpresaDeCriacao($empresaId, fn ...)` (trait `DefineEmpresaDeCriacao`).
  Cancelar e excluir por tipo: `*Unico` / `*Etapas` / `*Produto`; `recibo($tipo,$id)` gera PDF;
  `show($tipo,$id)` = detalhes. **Nao existe edicao de venda** (sem rota/metodo edit|update).
- **`VendaService`**: `criarUnico` (pre-pago: cria agendamento + titulo), **`cobrarAtendimento`**
  (agendamento que ja existe: cria titulo + finaliza; recusa titulo duplicado), `criarEtapas`,
  `criarVendaProduto` (cada um em `DB::transaction`);
  `cancelar*` (estorno); `excluir*`; `detalhar($tipo,$id)`;
  `listar` (merge dos 3 tipos + paginacao manual com filtros pesados). O `listar` faz eager de
  `pagamento.parcelas.baixas` — a forma/parcelamento mora na BAIXA, e o card da listagem os exibe.
- **Actions**: `VenderEtapasAction` (cria VendaEtapas + N Agendamentos, **detecta conflito por
  sessao** e acumula em `ConflitoAgendamentoException` com lista de datas) e
  `CriarVendaProdutoAction` (cria venda + itens, baixa estoque, cria Pagamento).
- **DTOs/Requests**: `VenderEtapasData` (cliente/servico/atendente, `valor_total`, `horario`,
  `datas[]`, `horarios[]?`). `CriarVendaRequest` — o Request da venda; `PedirAprovacaoRequest` o estende (ramifica por
  `tipo_venda` produto/servico e por `isEtapas`). `RecebimentoData` = 1 linha do split de formas
  (`forma`, `valor`, `parcelas_cartao`).
- **`VendaEtapasPolicy`**: usa permissoes do **agendamento** (`agendamento.ver|criar|cancelar`), nao
  `venda.*`. Metodos `viewAny/view/create/cancel`.

## Desconto pela tabela do cadastro (ADR-0039)
- **A tela manda so o cobrado**; a tabela vem do banco. Produto: `itens.*.produto_id/quantidade/valor_cobrado`
  (nao existem mais `valor_unitario/desconto/acrescimo` no formulario). Servico unico: `valor_cobrado`
  (nulo = tabela). Etapas: `valor_total` e o cobrado; a tabela e `servico.valor` proporcional as
  sessoes vendidas (`round(valor * sessoes / qtd_etapas)`; sem `qtd_etapas`, preco fechado). Cobranca
  de atendimento: o valor do cadastro, sem campo de cobrado.
- **`App\Support\Venda\CalculoDoDesconto`** e a unica conta (centavos inteiros, pelos totais):
  `deProdutos`, `deServicoUnico`, `deEtapas`, `deLinhasEmCentavos`; `tabela/cobrado/desconto/
  descontoBruto/acrescimoBruto/percentual`; `excede(?limite)` (conta exata: 5,00% com limite 5% cabe;
  `null` nunca excede); `exigirDentroDoLimite` (recusa com o texto da tela) e `linhasDeProduto()`
  (itens prontos para `venda_produto_itens`: `valor_unitario` = tabela unitaria). O
  `CriarVendaRequest` calcula o total pela mesma classe (recebimentos somam o cobrado).
- **O limite e conferido no `VendaService` antes da transacao** (`QuemVende::limite()` =
  `Usuario::limiteDeDesconto()`, `null` sem login ou Admin). Acima: so com aprovacao (secao seguinte);
  sem ela, `NegocioException`.
- **A venda guarda a decisao** no titulo: `pagamentos.valor_tabela`, `vendedor_id`,
  `limite_desconto_vendedor` (o limite daquele momento; `null` = Admin). `Pagamento::temPrecoDeTabela()`,
  `percentualDeDesconto()` (null sem tabela) e `valorDoDesconto()`. Venda antiga (sem `valor_tabela`)
  nao ganha etiqueta nem bloco. Listagem: etiqueta cinza `data-etiqueta-desconto` "Desconto X%" (vermelha,
  `="aprovado"`, "Desconto X% · aprovado", quando `Pagamento::aprovacaoDeDesconto()` existe);
  detalhe: tabela, desconto, "Vendido por" e o limite; recibo do unico com o desconto.
- **Tela** (`create.blade.php` + `resources/js/venda-create.js` + `resources/css/venda-create.css`, que o
  JS importa): carrinho em grade CSS (a linha de incluir e a primeira; cartoes abaixo de 768 px), resumo
  fixo a direita a partir de 1200 px e faixa fixa no rodape abaixo disso (o botao principal mora nela).
  `cfg.limiteDesconto` (null = Admin) alimenta o aviso do resumo e troca "Salvar venda" por "Pedir aprovação do desconto" acima do limite — so
  um aviso: o servidor confere de novo. Os cartoes **nao** usam `stretch`/`stretch-full` do tema (dentro
  da coluna de grade o `height: 100%` faz o resumo subir por cima do carrinho).

## Aprovacao de desconto a distancia (ADR-0040)
- **Um leitor so do formulario**: `Support/LeitorDaVenda::ler(CriarVendaRequest, empresaId): VendaLida` serve
  a gravar e a pedir. Campo novo que mude valor, quem, o que ou como paga entra na **`FotoDaVenda`** (dados
  canonicos em centavos; `impressao()` = sha256 sem as chaves `nome_*`); senao a aprovacao deixa passar a
  mudanca. A data da venda de produto entra. Fora da foto: observacao, competencia. O inicio de cada sessao
  das etapas sai so de `VenderEtapasData::sessoes()` (foto e agenda); `datas` e `horarios` sao `list`.
- **Unidade da venda**: gravar e pedir rodam em `naUnidade($empresaId, ...)` (`DefineEmpresaDeCriacao`), que
  fixa tambem o contexto; o filtro da listagem pode estar em outra. No Request, use `empresaDaVenda()`, nunca
  `ContextoEmpresa::resolver()`.
- **`AprovacaoDeDesconto`** (`aprovacoes_desconto`, `$fillable` vazio): situacoes em
  `App\Enums\SituacaoAprovacaoDesconto` (vivas = Pendente e Aprovado; indice unico parcial = um vivo por
  vendedor). **Nunca `save()` de situacao**: tudo passa por `AprovacoesDeDesconto::mudar()` (UPDATE
  condicional), que tambem apaga o `formulario` de quem deixa de viver.
- **Vencimento na leitura** (`registrarVencimentos`, 15 min para o pedido e de novo para a aprovacao): toda
  consulta nova do pedido chama isso antes. Consultas sem o escopo `empresa` (ele segue o filtro da
  listagem), com `rede_id` explicito e a unidade pela pessoa (`dasUnidadesDe`).
- **Gravar com aprovacao** (`VendaService`): `liberarDesconto` -> `conferir()` **antes** da transacao (foto
  diferente cancela de verdade) -> `usar()` no comeco da transacao -> `vincular()` ao titulo. **Dentro do
  limite** (`dentroDoLimite()`): a aprovacao informada que e desta venda se encerra junto — gasta se a foto e
  identica, `dispensar()` se so a tabela mudou —, senao a proxima tela reabriria a venda ja gravada; de outra
  venda, e ignorada. Passe adiante como `AprovacaoLiberada`.
- **Quem pediu saiu** (inativo, suspenso, excluido): o pedido some de `pendentesPara` e `decidir` recusa.
- **Rotas**: de quem vende `vendas.aprovacao.{pedir,situacao,cancelar}` (JSON; so os proprios, 404 no resto;
  recusa de regra = 422 com `message`, pois o `tratarErro` responderia 500); de quem aprova
  `aprovacoes-desconto.{index,show,aprovar,recusar}` (`AprovacaoDeDescontoPolicy`: 404 fora da unidade ou
  rede; 403 sem permissao, acima do teto ou no proprio pedido). Throttle sempre **com prefixo**. `situacao`
  leva `sessao.leitura`. `cancelar` recebe a `situacao` que a tela mostrava: se mudou, nao cancela e devolve
  a decisao. Dentro do limite, `pedir` responde 422 com `codigo: dentro_do_limite` e o `limite` atual.
- **Tela**: `resources/js/venda-aprovacao.js` (`montarAprovacao`) cuida da janela, da espera (5 s) e dos
  estados em `form[data-aprovacao]` (`''`, `pendente`, `aprovado`); a coluna `#vendaCampos` fica `inert` (nao
  `disabled`, que tiraria os campos do envio). `VendaController::retomarPedido` poe o formulario guardado
  como `old()` so naquela requisicao; na cobranca nada muda; outra unidade, erro de outra venda ou `?nova=1`
  (o botao "Nova Venda") = so aviso, com "Abrir o pedido".

## Regras de negocio / gotchas
- A vista pode exigir caixa aberto: `processarVenda` checa `caixaService->exigeCaixaAberto($forma)`
  ANTES da transacao (so quando a forma e imediata e a conta destino e do tipo caixa — dinheiro sim;
  pix-direto/cartao nao). A baixa automatica e `VendaService::baixarAVistaSeAplicavel` ->
  `CaixaService::darBaixaParcelaPagamento` (so quando `AVista` E forma informada).
- **Split de formas**: a venda aceita N `recebimentos` (formas distintas), cuja soma tem de bater com
  o total. Cada linha vira uma Baixa na parcela unica. `parcelas_cartao` (2x, 3x...) so vale em forma
  com `permite_parcelas` (derivado do tipo = so cartao de credito) e e gravado na Baixa —
  informativo, sem derivar datas/valores (ADR-0011). Rotulo via `BaixaPagamento::rotuloForma()`.
- **Estorno ao cancelar** (etapas/produto): `estornarPagamentoSeExistir` ->
  `CaixaService::estornarPagamento` (parcelas Pendente->Cancelado, Pagamento->Estornado; toda baixa
  recebe `estornado_em`; contra-lancamento por-baixa **so quando ha `Lancamento` de origem** — a
  gaveta: `Lancamento` de debito `categoria=estorno` na conta de origem. Cartao/pix nao tem
  lancamento, so a marca). Etapas: cancela tambem agendamentos `agendado|confirmado`.
  Produto: devolve estoque (`increment` + MovimentoEstoque entrada).
- **`cancelarUnico` faz duas coisas diferentes** (ADR-0018): atendimento **em aberto** -> delega a
  `CancelarAgendamentoAction` (cancela E estorna); atendimento **ja Finalizado** -> so estorna, e o
  agendamento continua Finalizado ("o servico foi prestado"). Na tela o botao vira **"Estornar
  cobranca"**. Sem essa distincao, toda cobranca feita na finalizacao ficaria sem caminho de volta.
- **Modo cobranca na tela de venda**: `GET /vendas/nova?agendamento={id}`. O bloco de
  cliente/servico/horario continua no DOM (o `venda-create.js` le `cfg.agendamento` e preenche o
  MESMO estado do fluxo normal) mas sai da tela via `hidden`. Nao ha segunda UI de recebimento —
  quem mexer no `venda-create.js` precisa saber que existem dois modos.
- `qtd_etapas` da venda = `count($data->datas)` (nao vem do servico).

## Veja tambem
- `.claude/rules/modelo-financeiro.md` — Titulo+Parcela+Baixa, `CriarPagamentoComParcelasAction`,
  `CaixaService::darBaixaParcelaPagamento` / `estornarPagamento`, `CondicaoPagamento::geraParcelas()`.
- `.claude/rules/modulos/agenda.md` (conflito/duracao) e `servico.md` (tipo unico/etapas).
- `.claude/rules/multi-tenant-seguranca.md` — `comEmpresaDeCriacao`, contexto de empresa.
