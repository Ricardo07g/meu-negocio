# Vendas › Aprovação de desconto a distância: desconto acima do limite só com o "sim" de quem pode

> Spec de design. Base visual: protótipos aprovados pelo dono do projeto em 2026-12-22 (mantidos fora
> do repositório, em `.superpowers/brainstorm/`): tela de venda inteira (computador + celular), linha
> de incluir "B com a clareza da C" com campos padronizados, e o cartão da listagem com o desconto.
> Esta spec descreve o que os protótipos mostram; onde os dois divergirem, vale a spec.
>
> **Projeto 1 de 2.** O dono decidiu também que **a agenda passa a nascer da venda** (sem venda, nem
> reserva). Esse é o **projeto 2**, com spec própria, feito **depois** deste. Tudo o que o projeto 2 vai
> apagar (cobrança de atendimento, "finalizar sem cobrar", cancelamento depois do horário) fica **fora**
> desta spec — ver seção 5.

## 1. Intenção e porquê

Hoje o vendedor dá o desconto que quiser e ninguém fica sabendo. Não precisa nem usar o campo
"Desconto": o servidor aceita o **preço unitário** que a tela manda (`CriarVendaRequest`
`itens.*.valor_unitario`, `CriarVendaProdutoAction` usa `$item['valor_unitario'] ?? $produto->valor_venda`),
e no serviço em etapas o **valor total é digitado livre**.

O dono quer que o Admin defina, **por perfil**, até quanto de desconto cada um pode dar. Acima disso, o
vendedor **pede aprovação** (com motivo) e um aprovador — o Admin ou alguém com alçada, como um gerente
— aprova **a distância**, na própria máquina, avisado pelo **sino**. Aprovado, a venda sai **exatamente**
como foi aprovada; qualquer mudança derruba a aprovação.

O mecanismo precisa ser **à prova de fraude**: nenhuma regra mora só na tela. Mandar a venda direto pela
URL, adulterar os dados depois de aprovar, reusar uma aprovação, aprovar o próprio pedido, aprovar
acima do teto ou se promover a um perfil com mais alçada — tudo é recusado pelo servidor, e cada recusa
tem teste.

## 2. O que já existe

- **Venda** (`app/Modules/Venda`): entrada única `POST vendas` → `VendaController::store` →
  `processarVenda` por tipo (produto / serviço único pré-pago / etapas / cobrança de atendimento com
  `agendamento_id`), tudo em `comEmpresaDeCriacao`. Não existe edição de venda (só cancelar/excluir).
  `CriarVendaRequest` é o único Request do módulo; autoriza por `agendamento.criar` (não há `venda.*`).
- **Colunas de desconto já existentes:** `vendas_produto.subtotal/desconto/acrescimo`,
  `venda_produto_itens.valor_unitario/desconto/acrescimo/subtotal`, `vendas_etapas.desconto/acrescimo`
  (hoje sempre 0), `pagamentos.desconto`. `App\Support\Venda\TotalVenda::deItem`.
- **Tela de venda**: `Venda/Views/create.blade.php` + `resources/js/venda-create.js` (dois modos: venda e
  cobrança de atendimento; carrinho em tabela no desktop e cartões no celular; resumo embaixo do carrinho;
  `x-form-botoes` no fim).
- **Listagem de vendas**: `VendaService::listar` junta etapas + únicos (com título) + produtos; cartão em
  `_venda_card.blade.php`, detalhe em `_venda_detalhe.blade.php`.
- **Molde de pedido → espera → aprovação** (ADR-0037, computador autorizado): pedido com teto de
  pendentes, tela que consulta a situação a cada 5 s (`resources/js/computador-autorizacao.js`), sino no
  cabeçalho (`partials/sino-computadores.blade.php`, polling de 60 s em `public/js/mn-admin.js`, só com
  interação nos últimos 15 min, nunca tira a pessoa da página), tela de gestão, trilha de auditoria.
- **Perfis por rede** (ADR-0025): `roles.rede_id`, model `PerfilAcesso`, Admin é o único perfil de
  sistema (somente leitura). `PerfilAcessoPolicy::update` = `papel.editar` + mesma rede. Catálogo de
  permissões sem permissão morta (`CatalogoDePermissoesTest`; remover permissão exige migration).
- **Quem atribui perfil a usuário**: `UsuarioPolicy` (`create`, `update`, `alterarPapel`, com `alcanca`
  por unidade e `podeMexerEm` protegendo só alvos Admin) + `SalvarUsuarioRequest` + `_form` de usuário.
  Hoje um não-Admin com `usuario.editar` troca o **próprio** perfil e o de colegas da mesma unidade para
  qualquer perfil da rede que não seja o Admin.
- **Acesso a unidades**: `Usuario::podeAcessarEmpresa(?int)` (pivot `empresa_usuario`; Admin acessa
  todas), usado por todas as Policies; `EmpresaTrait` isola o transacional.
- **`confirmar.identidade`** (ADR-0028): código do app ou senha, janela de 15 min na sessão; em POST, volta
  à página anterior com "repita a ação".
- **Auditoria** (ADR-0026): `activity_log` por rede, model `Atividade`, Narrador com descritores.
- **Relógio do negócio** (ADR-0036): instantes em UTC, exibição por `Relogio::local()`.

## 3. Decisões do dono (como ele decidiu)

1. **Desconto = diferença para o preço do cadastro**, calculado no servidor. Abaixo da tabela é desconto,
   acima é acréscimo. O item sempre entra com o cobrado **igual** ao de tabela.
2. **Vale para os caminhos de criar venda** (produto, serviço único, serviço em etapas), com
   consistência entre eles.
3. **O limite é sobre o total da venda.**
4. **Limite por perfil de acesso, em %.** **Um número só** vale para dar e para aprovar ("Gerente: 15%"
   = dá até 15% sozinho e aprova pedidos dos outros até 15%).
5. **Aprova quem tiver a permissão "aprovar desconto", até o próprio teto**; acima, só o Admin. O Admin
   aprova qualquer valor e não tem limite para vender.
6. **Só aprovação a distância** nesta entrega. Presencial (na máquina do vendedor) fica fora.
7. **Aviso só pelo sino.** E-mail e preferências de notificação ficam para depois.
8. **Todo perfil nasce com 0%** — os existentes (migration) e os criados depois. No deploy, todo desconto
   de quem não é Admin passa a pedir aprovação até o Admin configurar.
9. **Todos os planos** (Grátis e Pro). Sem `verificar.plano`.
10. **Serviço em etapas**: a tabela acompanha as sessões vendidas (proporcional ao pacote do cadastro).
11. **A conta vai sempre pelos totais** (linha e venda), não pelo preço unitário.
12. **Tudo registrado** na venda e na trilha de auditoria.
13. **Só o Admin dá, troca ou tira perfil com poder sobre desconto** (limite > 0% ou `desconto.aprovar`),
    e só o Admin muda esses dois atributos num perfil.
14. **Tela de venda remodelada** conforme os protótipos (seção 8).
15. **Desconto primeiro, agenda depois**: o projeto 2 ("a agenda nasce da venda") vem em seguida, com
    spec própria.

## 4. Objetivos

- Calcular tabela, cobrado, desconto/acréscimo e percentual **no servidor** para venda de produto,
  serviço único e serviço em etapas.
- Campo **Limite de desconto (%)** no perfil; permissão **`desconto.aprovar`**; atribuição de perfil com
  poder sobre desconto restrita ao Admin.
- **Pedido de aprovação** com motivo, foto da venda, prazos, estados e uso único.
- **Tela de espera** do vendedor e **tela de aprovação** do aprovador; pendências no **sino**.
- **Venda gravada só se for idêntica à aprovada.**
- Desconto visível na **listagem** e no **detalhe** da venda.
- Tela de venda remodelada (os dois modos: venda e cobrança de atendimento).
- Trilha de auditoria de todo o ciclo.

## 5. Não objetivos

**Vão para o projeto 2 ("a agenda nasce da venda")** — não construir aqui o que ele vai apagar:
- Desconto na **cobrança de atendimento** (`/vendas/nova?agendamento=`). Continua como hoje: valor fixo
  em `servico.valor`, sem campo "Cobrado" (o modo cobrança ganha só o layout novo).
- Aprovação do **"Finalizar sem cobrar"**. Fica para o projeto 2, em que a cortesia vira venda com 100%
  de desconto aprovado.
- Aprovação para **cancelar depois do horário** do atendimento.
- **Sessão de pacote em etapas** aparecendo "a cobrar" na agenda (`Agendamento::foiCobrado()` só olha
  `pagamentos.agendamento_id`).
- Atendimento sem cobrança na listagem de vendas.

**Fora de vez nesta entrega:**
- Aprovação **presencial** (código do aprovador na máquina do vendedor). O desenho deixa espaço: seria
  outro caminho até o mesmo registro de aprovação.
- **E-mail** ou outros canais; tela de preferências de notificação.
- **Contas a Receber** (baixa de parcela): fora desta entrega.
- **Separar `venda.criar` de `agendamento.criar`**. Quem vende continua sendo quem tem `agendamento.criar`.
- Edição de venda depois de gravada (continua não existindo).
- Limite individual por usuário (só por perfil).
- Central de notificações genérica além de reunir os dois tipos de pendência no sino.

## 6. Antiobjetivos (falharia mesmo "funcionando")

- Qualquer regra que exista **só na tela** (esconder botão, desabilitar campo) sem a conferência
  equivalente no servidor.
- Aprovação que sirva para **outra venda**, para **outra pessoa**, para **outra unidade** ou **duas vezes**.
- Aprovação que continue valendo depois de mexer em item, preço, quantidade, cliente ou pagamento.
- **Balcão travado sem saída**: o vendedor sempre pode desistir do pedido, editar a venda ou baixar o
  desconto; pedido sem resposta vence.
- Quem não pode aprovar **ficar sabendo** do pedido (ver o pedido de outra unidade, por exemplo).
- Um não-Admin conseguir **aumentar o próprio teto** ou o de um colega — mudando o limite do perfil,
  concedendo `desconto.aprovar` ou **trocando o perfil** de alguém.
- Venda antiga (anterior à funcionalidade) aparecer com desconto inventado.

## 7. Regras de cálculo

Tudo em **centavos** (inteiros) até a exibição.

- **Produto**: tabela da linha = `quantidade × produto.valor_venda` (lido do cadastro no servidor, nunca
  do request). O vendedor informa o **cobrado unitário**; cobrado da linha = `quantidade × cobrado`.
- **Serviço único (pré-pago)**: tabela = `servico.valor`. O vendedor informa o **cobrado** (campo novo;
  nasce igual à tabela).
- **Serviço em etapas**: tabela = `round(servico.valor × sessões_vendidas / servico.qtd_etapas)` (em
  centavos). Sem `qtd_etapas` válido no cadastro (dado antigo), a tabela é `servico.valor` como pacote
  fechado. Cobrado = o valor total digitado.
- **Diferença por linha** = tabela − cobrado: positiva é **desconto** da linha, negativa é **acréscimo**
  (exibidos por linha, em R$ e %).
- **Desconto da venda** = `max(0, Σ tabela − Σ cobrado)` — líquido, sobre o total, como o dono pediu
  ("sempre total da venda"). Acréscimo numa linha compensa desconto noutra. **Percentual** =
  desconto da venda ÷ Σ tabela.
- **Acréscimo nunca pede aprovação.**
- **Precisa de aprovação** quando o percentual da venda > limite de quem está **logado e gravando** a
  venda (não o atendente escolhido no formulário). Admin do sistema nunca precisa.
- O que se grava na venda (para listagem e detalhe): tabela total, desconto e acréscimo da venda, e por
  item de produto `valor_unitario` = tabela unitária, `desconto`/`acrescimo` da linha e `subtotal` =
  cobrado da linha. Serviço único não tem model de venda: o construtor escolhe onde guardar tabela e
  desconto (o `Pagamento` já tem `desconto`), desde que a listagem e o detalhe consigam mostrar.
- **Vendas anteriores** à funcionalidade não ganham desconto calculado: sem a tabela gravada, nada de
  etiqueta.

## 8. A tela de venda (protótipos aprovados)

**Carrinho (produto)**
- Colunas: Produto | Qtd | **Cobrado** | **Desconto** (calculado, R$ em cima e % embaixo; mostra o
  acréscimo quando o cobrado passa da tabela; "—" sem diferença) | Total | lixeira. Somem as colunas
  digitáveis "Vl. unit.", "Desconto" e "Acréscimo".
- Preço de tabela em cinza **embaixo do nome**. Nome em até **2 linhas** e "…", nome inteiro no `title`.
  Números **nunca quebram** (`white-space: nowrap`); quem cede largura é a coluna do nome.
- **Linha de incluir = primeira linha da tabela**, alinhada às colunas, com fundo azul bem claro e borda
  tracejada, título "＋ Incluir produto", rótulo em cima de cada campo (Produto, Qtd, Preço — o preço já
  vem com a tabela e pode ser mudado antes de incluir) e botão "＋ Incluir" escrito.
- **Campos de quantidade e de preço com largura e altura fixas em todas as linhas** (incluir e itens),
  qualquer que seja o valor.
- **Lixeira vermelha sem fundo**, com fundo vermelho bem claro no hover; área de clique de botão,
  `aria-label="Remover item"`.
- **Celular**: itens viram cartões (nome em 2 linhas + tabela em cinza, lixeira, campos Qtd e Cobrado,
  linha "Desconto −R$ x (y%)" + total do item); a linha de incluir vira o quadro azul, em cima dos itens.

**Serviço único e em etapas**: o mesmo par — tabela em cinza e campo **Cobrado** — junto do serviço (em
etapas, o "Valor total" passa a ser o cobrado, com a tabela proporcional ao lado). Mesmo resumo e mesmo
botão. **Modo cobrança de atendimento**: ganha o layout novo (resumo, recebimentos), mas o valor
continua fixo — sem campo "Cobrado" (projeto 2).

**Resumo da venda**
- **Computador**: coluna fixa à direita (`position: sticky`) com total de tabela, desconto (R$ e %),
  total, **aviso do limite com barra** (laranja acima, verde dentro; o traço marca o limite) e os botões.
  Os botões saem do fim da página (`x-form-botoes`) e vão para o resumo: principal + "← Voltar"
  (botão, não link).
- **Celular**: faixa fixa no rodapé com total, "−8,0% · seu limite 5%", barra e o botão principal;
  tocar no total abre o resumo completo por cima.
- **Botão principal**: "Salvar venda" dentro do limite; "Pedir aprovação do desconto" acima. Com limite
  0%: o aviso diz "Qualquer desconto precisa de aprovação" (sem barra vazia).

**Recebimentos**: totais (Competência, Total, Recebido, Falta) como **etiquetas no cabeçalho** do cartão;
quadro azul tracejado "＋ Adicionar forma de recebimento" com rótulos, no fim da lista.

**Modal do pedido**: abre ao tocar "Pedir aprovação do desconto"; mostra o resumo (tabela, cobrado,
desconto, seu limite) e pede o **motivo** (obrigatório). Ao enviar, a tela entra em espera (seção 10).

## 9. Limite, alçada e quem configura

- `roles.limite_desconto` (decimal 5,2, 0–100, **default 0**, not null). O perfil `Admin` (sistema)
  ignora a coluna.
- Campo **"Limite de desconto (%)"** no formulário do perfil, com ajuda curta ("vale para dar desconto e,
  com a permissão Aprovar desconto, para aprovar pedidos dos outros").
- Permissão nova **`desconto.aprovar`** no catálogo (seed + migration, com efeito real para o
  `CatalogoDePermissoesTest`).
- Aviso no formulário quando **`desconto.aprovar` estiver marcada com limite 0%** ("este perfil não vai
  conseguir aprovar nada").
- **Perfil "com poder sobre desconto"** = limite > 0% **ou** `desconto.aprovar`.
- **Só o Admin do sistema**:
  - muda o limite e concede/retira `desconto.aprovar` num perfil (quem tem `papel.editar` sem ser Admin
    continua editando o resto do perfil);
  - **dá, troca ou tira** de um usuário um perfil com poder sobre desconto — vale para o próprio usuário
    e para colegas, na criação e na edição (`UsuarioPolicy::create`/`alterarPapel`,
    `SalvarUsuarioRequest`). O select de perfil do `_form` de usuário só oferece o que a pessoa pode
    atribuir. Um não-Admin continua cadastrando gente em perfis sem poder sobre desconto.
  - Conferência no servidor; esconder no formulário é só consequência.
- **Teto do aprovador** = limite do perfil dele (com `desconto.aprovar`). Se a pessoa tiver mais de um
  perfil, vale o **maior** limite entre os perfis dela que tenham a permissão (para aprovar) e o maior
  limite entre todos os perfis (para dar).
- **Quem pode aprovar um pedido**: Admin do sistema da rede, **ou** quem tem `desconto.aprovar` com teto
  ≥ percentual do pedido **e** `podeAcessarEmpresa(pedido.empresa_id)`, **e nunca** o próprio
  solicitante. Tudo conferido **na hora de aprovar** (limites e acessos atuais), não só ao listar.

## 10. O pedido de aprovação

**Registro** (`aprovacoes_desconto`; BaseModel + EmpresaTrait — transacional, por unidade):
solicitante, unidade, tipo (produto / único / etapas), **foto** (JSON canônico da venda), **impressão
digital** (hash da foto), tabela, cobrado, desconto (R$ e %), limite do solicitante no momento, motivo,
situação, aprovador, motivo da recusa, `pedido_em`, `expira_em`, `decidido_em`, `usado_em` e a venda em
que foi usado. O tipo e a referência à venda ficam abertos o bastante para o projeto 2 reaproveitar.

**A foto** contém tudo o que muda **valor, quem, o quê e como paga**: tipo, unidade, cliente, itens
(produto, quantidade, tabela e cobrado em centavos — em ordem canônica), serviço/sessões, recebimentos
(forma, valor, parcelas no cartão) e condição/carnê. Fica de fora o que não muda o negócio (observação,
competência — o construtor confirma a lista). A foto é **montada pelo servidor** a partir do request +
cadastro, nunca recebida pronta do navegador.

**Situações**: `pendente` → `aprovado` | `recusado` | `cancelado` (o vendedor desistiu ou mandou outro) |
`vencido`; `aprovado` → `usado` | `vencido`.
- Pedido pendente vence em **15 min**; aprovação não usada vence **15 min** após aprovada. Vencimento
  calculado na leitura (sem depender de agendador).
- **Um pedido pendente por vendedor**: mandar outro cancela o anterior.
- Recusa exige motivo curto, mostrado ao vendedor.

**Gravação da venda com aprovação** (`POST vendas` com `aprovacao_id`), na mesma transação da venda:
1. Recalcula a foto do request + cadastro atual; impressão digital **igual** à do pedido.
2. Pedido `aprovado`, não vencido, do **mesmo usuário** e da **mesma unidade**.
3. Marca `usado` com UPDATE condicional (`where situação = aprovado and usado_em is null`) — se não
   afetou 1 linha, recusa. Falhou a venda, a transação desfaz e a aprovação continua disponível.
- Preço do cadastro mudou entre o pedido e a gravação → a foto muda → recusa ("os preços mudaram, peça
  de novo").
- Sem `aprovacao_id` e acima do limite → recusa (mesmo vindo direto pela URL).

**Tela de espera do vendedor**: depois de enviar, a venda fica **só leitura** com "Aguardando aprovação…",
consultando a situação a cada **5 s** (como `computador-autorizacao.js`). Botões: **"Editar venda"**
(cancela o pedido e destrava) e "Desistir". Aprovado: aparece "Desconto aprovado por Fulano" e o botão
"Salvar venda". Recusado: mostra o motivo e destrava. Vencido: "Ninguém aprovou a tempo" e destrava.
Recarregar a página com um pedido pendente/aprovado volta ao mesmo estado (o construtor decide como
restaurar o carrinho — o servidor tem a foto).

## 11. Sino e tela de aprovações

- O sino passa a reunir as **pendências de aprovação da pessoa**: Admin vê pedidos de computador e de
  desconto; quem tem `desconto.aprovar` vê só os de desconto que **pode** aprovar. Quem não tem nenhum
  dos dois não vê sino de pendências.
- Polling do sino: **15 s** (era 60 s), mantendo as regras atuais (só com interação nos últimos 15 min,
  nunca tirar a pessoa da página, resposta não-200 só interrompe).
  > **Decidido depois (2026-12-23):** só 401, 403 e 423 interrompem. Um erro de passagem (502 durante um
  > deploy) desligaria, sem sinal, o único aviso de um pedido que vence em 15 minutos.
- Item do sino: "Joana pede 8% de desconto · Maria Souza · R$ 14.010,00 · há 2 min" → abre o pedido.
  Desconto **não** se aprova direto do sino: o aprovador vê os detalhes antes.
- **Tela "Vendas › Aprovações de desconto"** (menu para Admin e `desconto.aprovar`): pendentes no topo,
  histórico embaixo (aprovados, recusados, vencidos, cancelados, usados), filtrado pelo que a pessoa pode
  ver (unidade).
- **Detalhe do pedido**: vendedor, cliente, unidade, itens com tabela/cobrado/desconto por linha, total de
  tabela, desconto (R$ e %), limite do vendedor, formas de pagamento, motivo, prazo restante. Botões
  **Aprovar** e **Recusar** (com motivo). Aprovar passa por **`confirmar.identidade`**.
  > **Decidido depois (2026-12-23):** a confirmação virou parte opcional do item "Confirmação de
  > identidade" (`descontos`), desmarcada por padrão. Ver ADR-0040.

## 12. Listagem e detalhe da venda

- Etiqueta ao lado da forma de pagamento: **cinza "Desconto 3%"** (dentro do limite, sem aprovação);
  **vermelha "Desconto 8% · aprovado"** (com aprovação).
- Detalhe (aba Resumo): total de tabela, desconto (R$ e %), valor total, vendido por, limite de quem
  vendeu (perfil), e o quadro **"Desconto aprovado"**: pedido por quem, quando e com que motivo; aprovado
  por quem, quando e "a distância".

## 13. Segurança: cada tentativa e onde é recusada (servidor)

| Tentativa | Fechada por |
|---|---|
| Baixar o preço do item sem usar o campo de desconto | tabela lida do cadastro; desconto = tabela − cobrado |
| Mandar a venda direto pela URL, acima do limite, sem aprovação | `store` recusa |
| Alterar item/preço/quantidade/cliente/pagamento depois de aprovado | impressão digital da foto |
| Usar a aprovação de outro vendedor, de outra unidade ou duas vezes | dono + unidade + UPDATE condicional |
| Aprovar o próprio pedido | regra no servidor (inclusive para gerente) |
| Aprovar acima do teto, sem permissão ou sem acesso à unidade | Policy na hora de aprovar (403) |
| Aprovar por link sem estar na própria sessão confirmada | `confirmar.identidade` |
| Ver pedido de outra rede/unidade | `EmpresaTrait` + Policy (isolamento) |
| Aumentar o limite do perfil ou se dar `desconto.aprovar` | só o Admin do sistema muda esses dois |
| Trocar o próprio perfil (ou o de um comparsa) por um com mais alçada | só o Admin atribui perfil com poder sobre desconto |
| Aprovação velha esperando a hora certa | vencimento de 15 min |

## 14. Auditoria

- Trilha (`activity_log`) para: pedido criado, cancelado, aprovado, recusado e usado (na venda);
  vencimento registrado quando percebido. Mudança de `limite_desconto`/`desconto.aprovar` no perfil e
  atribuição de perfil com poder sobre desconto também.
- Na trilha: percentual, valores, motivo do pedido e da recusa (texto do negócio, não dado pessoal
  sensível); nada de código ou segredo. Frases no Narrador.
- Sugestão: pedido **recusado** como ponto de atenção (`TipoPontoDeAtencao`) — o construtor confirma.

## 15. Testes (régua do projeto)

- **Isolamento**: rede A não vê/aprova pedido da rede B; gerente da unidade A não vê nem aprova pedido
  da unidade B.
- **403**: aprovar sem `desconto.aprovar`; aprovar acima do teto; aprovar o próprio; recusar idem;
  mudar limite/permissão sem ser Admin; **não-Admin dar/trocar/tirar perfil com poder sobre desconto**
  (o próprio e o de colega, na criação e na edição); não-Admin atribuir perfil sem poder continua
  passando.
- **Uma recusa por regra** em `store`: sem aprovação acima do limite; foto diferente; aprovação de outro
  usuário; de outra unidade; já usada; vencida; recusada; preço do cadastro mudou.
- **Cálculo**: produto com cobrado abaixo/acima; acréscimo compensando desconto; etapas proporcional
  (inclusive 500/3 sem sobra); `qtd_etapas` ausente; serviço único; limite 0%; Admin sem limite; modo
  cobrança continua com valor fixo.
- **Dinheiro**: venda com desconto aprovado gera título com o cobrado; cancelar/estornar continua certo.
- **Concorrência**: duas gravações com a mesma aprovação → uma só passa.
- **Listagem**: etiquetas cinza e vermelha; venda antiga sem etiqueta.
- **Tela**: 200 + elementos-chave (venda nos dois modos, aprovações, detalhe, perfil, usuário).
- **JS — clique real**: incluir item, mudar cobrado (desconto e barra recalculam), lixeira, botão vira
  "Pedir aprovação", modal do motivo, espera, aprovação noutra sessão destrava, "Editar venda" cancela,
  sino conta e abre o pedido; modo cobrança continua funcionando; celular sem rolagem lateral.
- `CatalogoDePermissoesTest`, `BladeLintTest`, `MenuLateralPorPerfilTest` continuam verdes.

## 16. Deixado para o construtor

- Nomes de tabela/colunas/rotas/classes (respeitando o português do projeto), e se o pedido mora em
  `app/Modules/Venda` ou num módulo próprio.
- Onde guardar tabela/desconto do serviço único (seção 7).
- A lista final de campos da foto (seção 10), desde que cubra valor, quem, o quê e como paga.
- Como restaurar o carrinho ao recarregar com pedido em andamento.
- Fatiar a entrega em PRs (sugestão: 1) cálculo no servidor + limite no perfil + atribuição restrita +
  recusa sem aprovação; 2) pedido/espera/aprovação/sino; a tela nova acompanha a fatia 1 ou 2).
- ADR novo com o próximo número livre (o 0038 pode estar reservado por trabalho empilhado), atualizando
  o ADR-0035 (sino reúne pendências) e o ADR-0025 (atribuição de perfil com poder sobre desconto).

## 17. Chamadas que eu (não o dono) fiz

- **Não separar `venda.criar`** nesta entrega (proposta inicial abandonada para não misturar assuntos).
- **A foto inclui as formas de pagamento** — trocar Pix por crediário derruba a aprovação.
- **Prazos de 15 min** (pedido e aprovação) e **um pedido pendente por vendedor**.
- **Recusa com motivo obrigatório.**
- **Desconto não se aprova pelo sino**, só na tela do pedido; aprovar passa por `confirmar.identidade`.
- **Polling do sino de 60 s → 15 s**; espera do vendedor a cada 5 s.
- **Desconto líquido sobre o total** (acréscimo compensa desconto), seguindo "sempre total da venda".
- **Mais de um perfil**: vale o maior limite.
- **Aviso no perfil** quando `desconto.aprovar` está com limite 0%.
- **Vendas antigas sem etiqueta** de desconto.
- **Lixeira sem fundo com hover vermelho claro** (mantém a regra de ação reconhecível como botão).
- **Modo cobrança ganha o layout novo sem o campo "Cobrado"** (o desconto ali é do projeto 2).
