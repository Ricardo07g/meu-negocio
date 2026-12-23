---
paths:
  - "app/Modules/Dashboard/**"
---

# Modulo: Dashboard

Painel inicial pos-login. Apenas leitura: agrega indicadores de varios modulos
(agenda, financeiro, caixa) em cartoes, listas e graficos. Sem escrita. Visual novo (etapa 2, spec
`2026-12-23-visual-novo-moldura-painel-design.md` secao 7): saudacao e data na faixa de cima, aviso do
caixa, os numeros do dia, agenda de hoje + rosca do mes e, abaixo, o financeiro. **Sem atalhos**
(decisao do dono: repetiam o menu; no celular a barra azul faz esse papel).
**O painel depende do perfil e do plano (ADR-0035)**: cada bloco tem permissao propria, e o que nao
aparece nao e calculado.

## Entidades & status
Nao tem model proprio. Le de: `Agendamento` (status `App\Enums\StatusAgendamento`),
`Empresa` (licenca das unidades do filtro, para o aviso do caixa), `ParcelaPagamento` (`StatusParcela`),
`BaixaPagamento`/`BaixaDespesa`/`Caixa` (`StatusCaixa`) e `Conta` (saldo por conta).

## Camadas-chave
- `DashboardController::index(Request)` — metodo unico; monta `BlocosDoPainel::para($usuario, PlanoVigente::resolver())` e passa `DashboardService::indicadores($blocos)` para `dashboard::dashboard`. Sem `authorize`: todo autenticado tem painel, e o recorte e por bloco. Rota: `GET dashboard` (`name('dashboard')`), dentro de `verificar.empresa` + `aplicar.contexto.empresa`.
- **`Support/BlocosDoPainel`** (readonly): `agenda` (`agendamento.ver`), `resultado` e `caixa` (plano `tem_financeiro` + `financeiro.ver`), `aReceber` (plano + `pagamento.ver`), `contas` (plano + `conta.ver`). `algum()` (sem nenhum: so a saudacao e as boas-vindas) e `algumFinanceiro()` (a area abaixo da agenda). Os cartoes de clientes e servicos cadastrados sairam (spec secao 7.2).
- `DashboardService::indicadores(BlocosDoPainel $blocos): array` — calcula **so as chaves dos blocos ligados** e devolve tambem `blocos`. A view usa `?? []`/`isset` para as chaves ausentes; bloco novo entra nos tres lugares (BlocosDoPainel, indicadores, view) e no `DashboardPorPerfilTest`. Metodos:
  - `agendamentosHoje()`; `agendamentosAindaPorVir()` (hoje, `inicio >= Relogio::parede()`, so Agendado/Confirmado — o pe do cartao, "N ainda por vir"); `agendaDeHoje($limite=8)` → `{itens, total}` (o dia inteiro do negocio, sem Cancelado, por horario, com cliente/servico/atendente; passando de 8, a lista termina em "e mais N na agenda"); `agendamentosPorStatusMes()` (a rosca, todos os `StatusAgendamento::cases()` com label/total).
  - `receitaMes()`/`receitaMesAnterior()`, `despesaMes()`/`despesaMesAnterior()` e `fluxoUltimos6Meses()` (label `MMM/YY` pt_BR) — todos passam pelo helper privado **`somaLiquida(Builder)`**: soma `valor + multa + juros − desconto` (a conta de `valorTotal()`), **nao** so `valor`. A receita ainda filtra **`whereNull('estornado_em')`**: venda cancelada nao e faturamento. Despesa nao tem estorno (`BaixaDespesa` usa SoftDeletes; o global scope ja tira as apagadas).
  - `contasReceberQuantidade()`/`contasReceberTotal()` (parcelas `Pendente`; total = `SUM(valor - valor_pago)`), `caixasAbertosHoje(): Collection<Caixa>` (abertos HOJE nas empresas em contexto, com `empresa:id,nome`; o aviso soma `saldoCalculado()` = dinheiro na gaveta agora) e `unidadesNoFiltro()` (1 com unidade escolhida; senao as do filtro **com licenca de financeiro** — a do Gratis nao abre caixa).
  - `saldoPorConta(): Collection<Conta>` (contas ativas com saldo atual e `empresa:id,nome`, por empresa e caixa-padrao primeiro — card "Contas"; com varias unidades a linha mostra a unidade, e conta nao-caixa mostra "Saldo nao controlado", ADR-0011).

## Regras de negocio / gotchas
- **Tenancy e automatica pelos models** — o service NAO filtra `empresa_id`/`rede_id` manualmente; confia nos global scopes (RedeTrait/EmpresaTrait). Cards transacionais (agendamentos, baixas, parcelas, caixa) respeitam `empresa_contexto_atual`/`empresas_atuais` via EmpresaTrait.
- **O caixa e um aviso** (`data-painel-bloco="caixa"`): nenhum aberto → amarelo, "Caixa de hoje fechado" ("Caixas de hoje fechados" com varias unidades) e "Abrir caixa" (so com `create` Caixa; sem ele, "Ver caixa"); todos abertos → verde, "Caixa de hoje aberto · R$ X na gaveta"; com "Todas" e so parte aberta → amarelo, "N de M caixas abertos · R$ X na gaveta". O botao vai para `caixas.index` e so aparece com `viewAny` Caixa (ADR-0035).
- **Cores so dos tokens**: a rosca e desenhada pelo CSS (`conic-gradient` montado na view com `var(--mn-*)`) e o grafico de 6 meses le as cores por `getComputedStyle` — nada de hex no JS. A mesma cor por situacao na lista e na rosca: Agendado amarelo, Confirmado azul, Finalizado verde, Cancelado vermelho.
- O seletor de unidade fica na faixa de cima (`@section('unidade-no-topo', '1')`).
- **Receita e liquida e sem estorno** — o dashboard tem de bater com o caixa do dia e com o extrato
  da conta. Somar `valor` cru (ou esquecer o `estornado_em`) faz o painel anunciar faturamento de uma
  venda desfeita enquanto a tela do Caixa mostra resultado zero. Travado por `DashboardReceitaTest`.
- `parcelasVencendo()` cobre so "a receber" (`ParcelaPagamento`, status Pendente/Vencido, vencimento entre hoje e +7 dias). Despesa fica de fora por decisao de simplicidade visual.
- `caixasAbertosHoje()` pode trazer varios caixas (Admin em "Todas as empresas"): o aviso mostra a soma. Caixa aberto de outro dia nao conta.
- **Perfil restrito nao ve financeiro**: Recepcao/Vendedor sem `financeiro.ver`/`pagamento.ver`/`conta.ver` nao recebem nem as chaves. Travado por `DashboardPorPerfilTest` (inclusive "bloco desligado nao e calculado").
- Mes anterior usa `subMonthNoOverflow()` (evita pular para 2 meses em dias 29-31).
- Atencao: o Dashboard NAO e "implementacao minima". Ha um `DashboardService` com agregacoes reais
  (numeros do dia, agenda de hoje, parcelas vencendo, grafico de 6 meses, rosca do mes) — nao o
  trate como stub ao mexer aqui.

## Veja tambem
- `.claude/rules/multi-tenant-seguranca.md` — por que nao filtrar tenant na mao (global scopes), catalogo (rede) x transacional (empresa).
- `.claude/rules/modulos/caixa.md`, `conta.md`, `pagamento.md`, `agenda.md` — fonte dos dados agregados.
