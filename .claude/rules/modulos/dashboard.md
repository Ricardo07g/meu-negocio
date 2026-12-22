---
paths:
  - "app/Modules/Dashboard/**"
---

# Modulo: Dashboard

Painel inicial pos-login. Apenas leitura: agrega indicadores de varios modulos
(agenda, financeiro, caixa, catalogo) em cards, listas e graficos. Sem escrita.
**O painel depende do perfil e do plano (ADR-0035)**: cada bloco tem permissao propria, e o que nao
aparece nao e calculado.

## Entidades & status
Nao tem model proprio. Le de: `Agendamento` (status `App\Enums\StatusAgendamento`),
`Cliente`, `Servico` (catalogo de rede), `ParcelaPagamento` (`StatusParcela`),
`BaixaPagamento`/`BaixaDespesa`/`Caixa` (`StatusCaixa`) e `Conta` (saldo por conta).

## Camadas-chave
- `DashboardController::index(Request)` — metodo unico; monta `BlocosDoPainel::para($usuario, PlanoVigente::resolver())`, passa `DashboardService::indicadores($blocos)` + `atalhos` (`AtalhosDoPainel::para`) para `dashboard::dashboard`. Sem `authorize`: todo autenticado tem painel, e o recorte e por bloco. Rota: `GET dashboard` (`name('dashboard')`), dentro de `verificar.empresa` + `aplicar.contexto.empresa`.
- **`Support/BlocosDoPainel`** (readonly): `agenda` (`agendamento.ver`), `clientes` (`cliente.ver`), `servicos` (`servico.ver`), `resultado` e `caixa` (plano `tem_financeiro` + `financeiro.ver`), `aReceber` (plano + `pagamento.ver`), `contas` (plano + `conta.ver`). `algum()` (sem nenhum: card de boas-vindas) e `algumFinanceiro()`.
- **`Support/AtalhosDoPainel::para()`** — atalhos do topo, cada um pela policy da tela de destino: Nova venda (`create` Agendamento, principal), Novo cliente (`create` Cliente), Caixa do dia (plano + `viewAny` Caixa), Nova despesa (plano + `create` Despesa).
- `DashboardService::indicadores(BlocosDoPainel $blocos): array` — calcula **so as chaves dos blocos ligados** e devolve tambem `blocos`. A view usa `?? []`/`isset` para as chaves ausentes; bloco novo entra nos tres lugares (BlocosDoPainel, indicadores, view) e no `DashboardPorPerfilTest`. Metodos:
  - `agendamentosHoje()`, `proximosAgendamentos($limite=5)` (status Agendado/Confirmado, hoje a partir de agora), `agendamentosPorStatusMes()` (donut, todos os `StatusAgendamento::cases()` com label/cor).
  - `receitaMes()`/`receitaMesAnterior()`, `despesaMes()`/`despesaMesAnterior()` e `fluxoUltimos6Meses()` (label `MMM/YY` pt_BR) — todos passam pelo helper privado **`somaLiquida(Builder)`**: soma `valor + multa + juros − desconto` (a conta de `valorTotal()`), **nao** so `valor`. A receita ainda filtra **`whereNull('estornado_em')`**: venda cancelada nao e faturamento. Despesa nao tem estorno (`BaixaDespesa` usa SoftDeletes; o global scope ja tira as apagadas).
  - `contasReceberQuantidade()`/`contasReceberTotal()` (parcelas `Pendente`; total = `SUM(valor - valor_pago)`), `caixasAbertosHoje(): Collection<Caixa>` (abertos HOJE nas empresas em contexto, com `empresa:id,nome`; o card soma `saldoCalculado()` = dinheiro na gaveta agora).
  - `saldoPorConta(): Collection<Conta>` (contas ativas com saldo atual e `empresa:id,nome`, por empresa e caixa-padrao primeiro — card "Contas"; com varias unidades a linha mostra a unidade, e conta nao-caixa mostra "Saldo nao controlado", ADR-0011).
  - `totalClientes()`, `servicosAtivos()`.

## Regras de negocio / gotchas
- **Tenancy e automatica pelos models** — o service NAO filtra `empresa_id`/`rede_id` manualmente; confia nos global scopes (RedeTrait/EmpresaTrait). Cards transacionais (agendamentos, baixas, parcelas, caixa) respeitam `empresa_contexto_atual`/`empresas_atuais` via EmpresaTrait.
- **`totalClientes()` e `servicosAtivos()` sao por REDE de proposito** — Cliente e Servico sao catalogo de rede (sem `empresa_id`), entao contam toda a rede, nao a empresa em contexto. Comportamento intencional (docblocks no service marcam isso).
- **Receita e liquida e sem estorno** — o dashboard tem de bater com o caixa do dia e com o extrato
  da conta. Somar `valor` cru (ou esquecer o `estornado_em`) faz o painel anunciar faturamento de uma
  venda desfeita enquanto a tela do Caixa mostra resultado zero. Travado por `DashboardReceitaTest`.
- `parcelasVencendo()` cobre so "a receber" (`ParcelaPagamento`, status Pendente/Vencido, vencimento entre hoje e +7 dias). Despesa fica de fora por decisao de simplicidade visual.
- `caixasAbertosHoje()` pode trazer varios caixas (Admin em "Todas as empresas"): o card mostra a soma e "N caixas abertos hoje". Caixa aberto de outro dia nao conta.
- **Perfil restrito nao ve financeiro**: Recepcao/Vendedor sem `financeiro.ver`/`pagamento.ver`/`conta.ver` nao recebem nem as chaves. Travado por `DashboardPorPerfilTest` (inclusive "bloco desligado nao e calculado").
- Mes anterior usa `subMonthNoOverflow()` (evita pular para 2 meses em dias 29-31).
- Atencao: o Dashboard NAO e "implementacao minima". Ha um `DashboardService` com agregacoes reais
  (cards, proximos agendamentos, parcelas vencendo, grafico de 6 meses, donut de status) — nao o
  trate como stub ao mexer aqui.

## Veja tambem
- `.claude/rules/multi-tenant-seguranca.md` — por que nao filtrar tenant na mao (global scopes), catalogo (rede) x transacional (empresa).
- `.claude/rules/modulos/caixa.md`, `conta.md`, `pagamento.md`, `agenda.md` — fonte dos dados agregados.
