# ADR-0035 — Painel, menu e telas pelo perfil de acesso

- **Status:** Aceito
- **Data:** 2026-12-22
- **Contexto:** perfis de acesso por rede (ADR-0025), licença por empresa (ADR-0013). Código:
  `App\Support\Menu\MenuLateral`, `App\Modules\Dashboard\Support\{BlocosDoPainel, AtalhosDoPainel}`,
  `PerfilAcessoService::GRUPOS/ACOES`, migration `2026_12_22_100001_remove_permissoes_sem_efeito`.
  Guia de interface: `docs/GUIA_DE_INTERFACE.md`.

> **Ampliado pelo ADR-0040** (2026-12-23): o menu ganha "Aprovações de desconto", com contador, para o
> Admin e para quem tem `desconto.aprovar`; e o sino passa a reunir as pendências de quem decide.

## Contexto

Os perfis de acesso existiam desde a ADR-0025, mas a interface não acompanhava a permissão de forma
uniforme:

- **O painel inicial era o mesmo para todos.** Receita, despesa, saldo das contas e valores a receber
  apareciam para qualquer perfil, inclusive para quem atende no balcão e não deveria ver o resultado
  da empresa.
- **O menu era escrito à mão no layout**, com `@can` item a item. Um título de seção ("Financeiro")
  continuava visível quando nenhum item embaixo dele aparecia.
- **Botões e rotas nem sempre concordavam.** Havia botão visível para quem não tinha a permissão (o
  clique dava "sem permissão") e tela de leitura que mostrava mais do que o perfil deveria ver (uma
  ficha de cliente com o histórico financeiro, por exemplo).
- **O catálogo de permissões tinha itens sem efeito**: marcar ou desmarcar não mudava nada, porque
  nenhum código os consultava. Na tela de perfis, isso ensina o Admin a desconfiar das caixinhas.

## Decisão

### 1. Painel por perfil: "pontos de partida diferentes, não números diferentes"

O painel é montado por blocos. `BlocosDoPainel::para($usuario, $plano)` decide quais aparecem, e
`DashboardService::indicadores($blocos)` **só calcula o que vai aparecer**: um bloco desligado não
gera consulta nem chega à view.

| Bloco | Exige |
|---|---|
| Agenda de hoje, próximos atendimentos, agendamentos do mês | `agendamento.ver` |
| Clientes cadastrados | `cliente.ver` |
| Serviços cadastrados | `servico.ver` |
| Receita, despesa e gráfico de 6 meses; caixa de hoje | plano com financeiro + `financeiro.ver` |
| A receber (próximos 7 dias) | plano com financeiro + `pagamento.ver` |
| Saldo das contas | plano com financeiro + `conta.ver` |

Os atalhos do topo (`AtalhosDoPainel`) seguem a policy da tela de destino: "Nova venda" só para quem
pode criar **e listar** vendas (depois de salvar, a tela volta para a listagem), "Caixa do dia" só para
quem abre o caixa, e assim por diante. Quem não tem nenhum
bloco vê uma saudação que indica o menu e diz a quem pedir acesso, nunca um painel vazio. O mesmo número (receita do
mês, por exemplo) é igual para todos os perfis que o veem: o perfil muda o que aparece, não a conta.

### 2. Menu como dado: seção sem item não aparece

`MenuLateral::para($usuario, $plano)` devolve seções (`SecaoDoMenu`) com itens (`ItemDoMenu`), já
filtrados por permissão e plano; seções vazias são descartadas antes de renderizar. A partial
`partials/menu-lateral.blade.php` só desenha. Ordem: Início, Atendimento, Cadastros, Financeiro,
Estoque, Administração. O item fica ativo nas telas internas do módulo (`rotasAtivas`, com
`aria-current="page"`), não só na URL exata da listagem.

### 3. Tela, botão e rota dizem a mesma coisa

A regra é uma só: **se a rota recusa, o botão não aparece; se o botão não aparece, a rota recusa.**
Na prática:

- Caixa: a tela e o relatório por período exigem `financeiro.ver`. Sangria e reforço exigem
  `financeiro.criar` e poder alterar o caixa; fechar e reabrir, poder alterar o caixa
  (`financeiro.editar`). O link para a venda na linha do tempo só aparece para quem abre vendas.
- Agenda: criar (botão, modal e seleção na grade) exige `agendamento.criar`; arrastar, reagendar,
  confirmar e finalizar exigem `agendamento.editar`; cancelar, `agendamento.cancelar`; cobrar exige
  criar e editar. Sem `agendamento.editar` o calendário é só leitura.
- Buscas por AJAX (cliente, serviço, produto) atendem também quem vende sem ver o cadastro; para quem
  não tem `cliente.ver`, a busca de cliente devolve só nome e telefone, e a tela da venda mostra só
  esses dois campos.
- Fichas: o histórico de agendamentos (cliente, serviço) exige `agendamento.ver`; o de pagamentos do
  cliente, `pagamento.ver` e plano com financeiro; as movimentações do produto, `movimento_estoque.ver`
  e plano com estoque. Aba sem permissão não renderiza.
- Telas de baixa de parcela usam a mesma permissão do envio (`pagamento.editar` / `despesa.editar`).
  Recibos usam a policy da venda. Excluir uma exportação do extrato fica com quem a gerou ou com quem
  tem `conta.editar`.
- Dado da ficha do cliente (CPF, e-mail, endereço) só com `cliente.ver`, também nos recibos em PDF:
  quem só vende imprime o recibo com nome e telefone. O filtro "Situação financeira" da lista de
  clientes segue a regra da aba de pagamentos (`pagamento.ver` e plano com financeiro).
- Preço de custo e margem do produto só para quem edita o produto (`produto.editar`), que já vê o
  custo no formulário.
- Pedir uma análise por IA devolve o texto da análise, então exige também poder lê-las (`ia.ver`).
- A Carteira de clientes (tela, análise e item do menu) exige `cliente.ver` **e** `pagamento.ver`.
  Ela é o valor de cada cliente: receita, ticket médio e total gasto. Os segmentos e o texto da IA
  também saem desse valor, então esconder só uma coluna deixaria o número vazar por eles.

### 4. Catálogo de permissões: só o que tem efeito

Toda permissão do `PermissaoSeeder` precisa ser consultada em algum lugar do código.
`CatalogoDePermissoesTest` falha quando aparece uma permissão sem uso. A migration
`2026_12_22_100001_remove_permissoes_sem_efeito` remove do banco as 16 que não tinham efeito (rede,
estoque genérico, plano, partes de financeiro, pagamento e empresa), e o `down()` as recria. Remover
exige migration, porque o deploy roda `migrate` e depois `db:seed`, e o seeder só acrescenta.

Contratar ou encerrar uma unidade é ato do operador, não da rede, então a `EmpresaPolicy` não tem mais
`create`/`delete`. Pela mesma razão (o título nasce da venda e sai pelo cancelamento), a
`PagamentoPolicy` não tem `create`/`delete`.

Na tela de perfis, as permissões aparecem agrupadas na ordem do menu, com nome e descrição de cada
grupo (`PerfilAcessoService::GRUPOS`) e as ações em ordem fixa (`ACOES`: Visualizar, Criar, Editar,
Cancelar, Excluir...).

## Consequências

- **Positivas:**
  - Cada perfil vê um painel útil para o próprio trabalho, sem dado financeiro para quem não deve.
  - O painel faz menos consultas para perfis restritos.
  - O menu não mostra mais título órfão.
  - Botão e rota não divergem mais, o que acaba com o clique que termina em "sem permissão".
  - O catálogo de permissões ficou menor e cada caixinha tem efeito.
- **Negativas:**
  - Perfis criados pela rede que tinham alguma das 16 permissões removidas as perdem. Nenhuma delas
    liberava nada, então ninguém perde acesso real; um perfil cuja única permissão era uma delas fica
    sem nenhuma permissão.
  - O menu deixou de ser HTML editável no layout: item novo entra em `MenuLateral`, com permissão e
    plano declarados ali.
- **Neutras:**
  - A venda continua usando as permissões `agendamento.*` (vender serviço é marcar horário). Separar
    `venda.*` fica como evolução, se algum cliente pedir "vende, mas não mexe na agenda".
  - Os demos ganharam um perfil **Vendedor** (vende e marca horário, sem financeiro nem ficha completa
    de clientes), para comparar painéis no ambiente local.
