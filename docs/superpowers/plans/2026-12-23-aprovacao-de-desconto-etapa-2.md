# Aprovação de desconto — Etapa 2 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Acima do limite, o vendedor pede a aprovação com motivo e espera na tela; quem tem alçada é
avisado no sino, aprova ou recusa; a venda só grava se for idêntica à aprovada.

**Architecture:** O pedido (`aprovacoes_desconto`, por unidade) guarda uma **foto** da venda montada no
servidor e a impressão digital dela. Pedir e gravar leem o formulário pela mesma classe (`LeitorDaVenda`)
e fotografam pelos mesmos construtores (`FotoDaVenda`). Toda mudança de situação é um `UPDATE`
condicional, e o uso da aprovação acontece na transação da venda.

**Tech Stack:** Laravel 13 / PHP 8.3, Postgres 18, spatie/laravel-permission, Blade + JS do Vite,
SweetAlert 9.7.1, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-22-aprovacao-de-desconto-design.md` (seções 6, 9 a 11, 13 a 17;
da 8, botão principal e modal; da 12, etiqueta "aprovado" e quadro). Onde a spec pede
`confirmar.identidade` sempre, vale a decisão do dono de 2026-12-23: **parte nova, desmarcada por padrão**.

## Global Constraints

- Tudo em português; `declare(strict_types=1)`; Pint; PHPStan nível 5.
- Contêiner `meu-negocio-desconto-app`. Testes: `docker exec -e DB_DATABASE=meu_negocio_desconto_testes meu-negocio-desconto-app vendor/bin/phpunit [caminho]` (nunca `php artisan test`).
- Pedido pendente vence em **15 min**; aprovação não usada, **15 min** depois de aprovada. Vencimento calculado na leitura, sem agendador.
- **Um pedido vivo por vendedor** (pendente ou aprovado sem uso): pedir de novo cancela o anterior.
- Motivo obrigatório para pedir e para recusar, até 300 caracteres.
- Aprova: Admin do sistema, ou quem tem `desconto.aprovar` + teto ≥ desconto + acesso à unidade. **Nunca o próprio solicitante**, nem sendo Admin. Conferido na hora de decidir.
- Teto de quem aprova = maior limite entre os perfis dele **que têm** `desconto.aprovar`.
- Quem não pode aprovar não fica sabendo do pedido: não aparece em lista, sino nem detalhe.
- Espera do vendedor: consulta a cada **5 s**. Sino: a cada **15 s**, só com interação nos últimos 15 min, sem nunca tirar a pessoa da página.
- Vale em todos os planos (sem `verificar.plano`). Sem e-mail. Não se aprova pelo sino.
- Cobrança de atendimento (`agendamento_id`) fica fora: não pede aprovação e não tem desconto.
- Nenhuma regra só na tela. Trilha sem código, senha ou segredo.
- CSP: `<script>` inline com `@nonce`, nada de `on*=`; SweetAlert: ler `result.value`. Voltar e ações secundárias são sempre botões.

## Review Focus

1. **Navegador ainda não autorizado (ADR-0037)**: o layout aparece nas telas de identidade; o sino não pode mostrar pedidos ali. Teste na Task 6.
2. **Aprovador com o filtro na unidade A e pedido na unidade B, as duas dele**: sino e detalhe têm de abrir, sem 404. Teste na Task 4.
3. **Desconto que só parece caber no teto**: 3.001,00 em 30.000,00 é 10,0033%, a tela diz "10%" e o teto é 10%. Não aparece nem se aprova. Teste na Task 4.
4. **Recarregar com carnê de parcelas editadas à mão**: as parcelas voltam como estavam; senão a foto muda e a aprovação se perde. Teste na Task 7.
5. **Outra aba**: a venda B, dentro do limite, salva normalmente enquanto a A espera, e a A continua viva. Teste na Task 5.

---

### Task 1: Permissão `desconto.aprovar` e alçada

**Files:**
- Modify: `database/seeders/PermissaoSeeder.php` (o deploy roda `migrate` e `db:seed`: não precisa de migration), `database/seeders/DesenvolvimentoSeeder.php` (Gerente ganha a permissão)
- Modify: `app/Modules/PerfilAcesso/{Models/PerfilAcesso.php, Policies/PerfilAcessoPolicy.php, Controllers/PerfilAcessoController.php, Services/PerfilAcessoService.php, Views/_form.blade.php, Views/index.blade.php}`
- Modify: `app/Modules/Usuario/{Models/Usuario.php, Policies/UsuarioPolicy.php, Controllers/UsuarioController.php}`
- Test: `tests/Feature/PerfilAcesso/PermissaoDeAprovarDescontoTest.php`; ampliar `tests/Feature/Usuario/AtribuicaoDePerfilComDescontoTest.php` e `tests/Feature/Venda/LimiteDoUsuarioTest.php`

**Interfaces — Produces:**
- `PerfilAcesso::APROVAR_DESCONTO = 'desconto.aprovar'`; `->aprovaDesconto(): bool`; `->temPoderSobreDesconto(): bool` = limite > 0 **ou** `aprovaDesconto()`; `temPoderSobreDescontoNaRede()` com a mesma regra.
- `PerfilAcessoPolicy::alterarPoderSobreDesconto(Usuario): bool` = Admin do sistema (substitui `alterarLimiteDeDesconto` nos usos atuais; vale para limite e permissão).
- `Usuario::tetoDeAprovacaoDeDesconto(): ?float` — `null` = Admin do sistema (sem teto); `0.0` = não aprova nada.
- Grupo `desconto` em `GRUPOS`, depois de `agendamento`: "Aprovação de desconto", `feather-percent`, "Aprovar os pedidos de desconto dos outros, até o limite deste perfil."; ação `aprovar` => "Aprovar".

- [ ] Testes do perfil: `test_admin_concede_a_permissao`, `test_nao_admin_nao_concede` (403, perfil intacto), `test_nao_admin_nao_retira` (403), `test_nao_admin_nao_cria_perfil_com_a_permissao` (403), `test_nao_admin_edita_o_nome_de_perfil_que_aprova` (a permissão fica), `test_formulario_do_nao_admin_trava_a_caixa`, `test_mudanca_vai_para_a_trilha`.
- [ ] Testes do usuário, com perfil de limite 0% **e** a permissão: não-Admin não dá ao criar, não dá a si, não dá a colega, não tira de colega; edita o colega sem trocar o perfil; o select não oferece; Admin atribui.
- [ ] Testes do teto: Admin → `null`; perfil 10% com a permissão → `10.0`; perfil 10% sem → `0.0`; perfis 20% sem e 10% com → `10.0`, e `limiteDeDesconto()` continua `20.0`.
- [ ] Implementar. O controller compara a permissão enviada com a atual e só autoriza se mudou. No formulário de quem não é Admin, a caixa e o "marcar todas" do grupo ficam desabilitados e um `hidden` reenvia a permissão se ela já existe. Mensagem da Policy: "Somente um administrador dá ou tira perfil que dá ou aprova desconto." A etiqueta "Desconto até X%" passa a olhar só o limite, e entra a etiqueta "Aprova desconto".
- [ ] Aviso no formulário (JS da tela) com a permissão marcada e limite 0: "Este perfil não vai conseguir aprovar nada: o limite de desconto está em 0%."
- [ ] Rodar `tests/Feature/PerfilAcesso tests/Feature/Usuario tests/Feature/Venda/LimiteDoUsuarioTest.php`: verde (o `CatalogoDePermissoesTest` passa porque a constante cita a permissão). Commit `feat(perfilacesso): permissao de aprovar desconto, so o Admin concede`.

### Task 2: Leitura única do formulário e foto da venda

**Files:**
- Create: `app/Modules/Venda/Support/{LeitorDaVenda.php, VendaLida.php, PagamentoDaVenda.php, FotoDaVenda.php}`
- Modify: `app/Modules/Venda/Controllers/VendaController.php` (`processarVenda`, `extrairRecebimentos` e `extrairParcelasPersonalizadas` saem para o leitor), `app/Support/Venda/CalculoDoDesconto.php`
- Test: `tests/Feature/Venda/FotoDaVendaTest.php`

**Interfaces — Produces:**
- `LeitorDaVenda::ler(CriarVendaRequest $request, int $empresaId): VendaLida`; `->exigirCaixaAberto(VendaLida): void` (`NegocioException` com o texto atual).
- `VendaLida` (readonly): `tipo` (`produto|unico|etapas|cobranca`), `empresaId`, `clienteId`, `itens`, `servico`, `atendenteId`, `inicio`, `datas`, `horarios`, `valorCobrado`, `mesReferencia`, `pagamento`; `calculo(): CalculoDoDesconto`; `foto(CalculoDoDesconto): FotoDaVenda`.
- `PagamentoDaVenda` (readonly): `condicao`, `recebimentos` (`list<RecebimentoData>`), `numeroParcelas`, `primeiroVencimento`, `parcelasPersonalizadas`, `formaRecebimentoPrazo`.
- `FotoDaVenda::deProdutos(int $empresaId, ?int $clienteId, CalculoDoDesconto, PagamentoDaVenda)`, `::deServicoUnico(int $empresaId, AgendamentoData, CalculoDoDesconto, PagamentoDaVenda)`, `::deEtapas(int $empresaId, VenderEtapasData, CalculoDoDesconto, PagamentoDaVenda)`; `->dados(): array`; `->impressao(): string` (sha256); `->soMudouATabela(array $outra): bool`.
- `CalculoDoDesconto::linhasEmCentavos(): list<array<string, mixed>>`.

**O que entra na foto:** tipo, unidade, cliente, itens (produto, quantidade, tabela e cobrado da linha), serviço, profissional, data e horário de cada sessão, recebimentos (forma, valor, parcelas no cartão) e, no crediário, forma do carnê, número de parcelas, primeiro vencimento e cada parcela (valor e vencimento). Dinheiro em centavos; itens e recebimentos em ordem canônica. **Ficam de fora:** observação e competência. Nomes (cliente, produto, serviço, profissional, forma) vão em `dados()` para o detalhe, mas **não** entram na impressão digital.

- [ ] Testes: `test_mesma_venda_mesma_impressao` (itens e recebimentos em outra ordem), `test_renomear_produto_ou_cliente_nao_muda`, `test_observacao_e_competencia_nao_mudam`, um que muda a impressão para cada um de: quantidade, cobrado, tabela do cadastro, cliente, unidade, forma, valor do recebimento, parcelas do cartão, vencimento e valor de uma parcela do carnê, profissional, horário de uma sessão; `test_a_vista_nao_depende_do_dia` (fotos em dias diferentes são iguais); `test_so_mudou_a_tabela`.
- [ ] Implementar e mover o código do controller sem mudar comportamento. Rodar `tests/Feature/Venda tests/Feature/Caixa tests/Feature/Pagamento tests/Feature/Agenda`: verde **sem editar** os testes existentes. Commit `refactor(venda): le o formulario num lugar so e fotografa a venda`.

### Task 3: O pedido do vendedor

**Files:**
- Create: `app/Modules/Venda/Migrations/2026_12_24_100001_create_aprovacoes_desconto_table.php`, `app/Modules/Venda/Models/AprovacaoDeDesconto.php`, `app/Enums/SituacaoAprovacaoDesconto.php`, `app/Modules/Venda/Services/AprovacoesDeDesconto.php`, `app/Modules/Venda/Controllers/PedidoDeDescontoController.php`, `app/Modules/Venda/Requests/PedirAprovacaoRequest.php` (estende `CriarVendaRequest` + `motivo`), `database/factories/AprovacaoDeDescontoFactory.php`
- Modify: `routes/web.php`; trilha: `DescricaoAtividade`, `ModuloAuditoria` (Vendas), `Narrador/FrasesManuais.php`, `Narrador/Descritores/AprovacaoDeDesconto.php` (novo)
- Test: `tests/Feature/Venda/PedidoDeDescontoTest.php`

**Tabela** `aprovacoes_desconto` (BaseModel + EmpresaTrait; trilha manual, sem `RegistraAtividade`): `rede_id`, `empresa_id`, `solicitante_id`, `aprovador_id?`, `pagamento_id?` (único, `nullOnDelete`; é a referência à venda dos três tipos), `tipo(20)`, `foto` json, `impressao(64)`, `formulario` json?, `valor_tabela`, `valor_cobrado` decimal(10,2), `percentual`, `limite_solicitante` decimal(5,2), `motivo(300)`, `motivo_recusa(300)?`, `situacao(20)`, `pedido_em`, `expira_em`, `decidido_em?`, `usado_em?`, timestamps. Índices `(rede_id, empresa_id)` e `(rede_id, situacao, expira_em)`, mais o único **parcial** em `solicitante_id` onde `situacao in ('pendente','aprovado')`. `formulario` serve para restaurar a tela e vira nulo quando o pedido deixa de estar vivo.

**Interfaces — Produces:**
- `SituacaoAprovacaoDesconto`: `Pendente, Aprovado, Recusado, Cancelado, Vencido, Usado` (`label()`, `cor()`).
- `AprovacaoDeDesconto->viva(): bool`, `->segundosRestantes(): int`, `->cabeNoTeto(?float $teto): bool` (conta exata em centavos), relações `solicitante`, `aprovador` (com excluídos), `pagamento`.
- `AprovacoesDeDesconto::pedir(Usuario, VendaLida, string $motivo, array $formulario): AprovacaoDeDesconto`; `cancelar(AprovacaoDeDesconto, Usuario): void`; `vivaDe(Usuario): ?AprovacaoDeDesconto`; `doSolicitante(Usuario, int $id): AprovacaoDeDesconto` (404 se não for dele); `registrarVencimentos(Builder): void` (UPDATE condicional + uma linha na trilha por pedido, sem autor).
- Rotas (`{aprovacao}` com `IdDeRota::PADRAO`): `POST vendas/aprovacoes` `vendas.aprovacao.pedir` (`throttle:10,1`), `GET vendas/aprovacoes/{aprovacao}/situacao` `vendas.aprovacao.situacao` (`throttle:30,1`), `POST vendas/aprovacoes/{aprovacao}/cancelar` `vendas.aprovacao.cancelar`. JSON: `{id, situacao, aprovador, motivo_recusa, segundos_restantes}`; recusa de regra é 422 com `message`.
- `DescricaoAtividade`: `PediuAprovacaoDeDesconto`, `CancelouPedidoDeDesconto`, `PedidoDeDescontoVenceu`, `AprovouDesconto`, `RecusouDesconto`, `UsouAprovacaoDeDesconto` (categoria Alterações).

- [ ] Testes do pedido: `test_pede_e_guarda_foto_motivo_limite_e_prazo` (tabela 230,00, cobrado 210,00, limite 5% → 8,70%, vence em 15 min), `test_preco_adulterado_no_pedido_e_ignorado`, um para cada tipo (único, etapas), `test_pedir_de_novo_cancela_o_anterior`, `test_cancelar_destrava`, `test_vence_depois_de_15_minutos_e_vai_para_a_trilha` (uma linha só, mesmo consultando duas vezes).
- [ ] Um teste por recusa: sem motivo; motivo com 301 caracteres; dentro do limite ("Esta venda está dentro do seu limite. Salve sem pedir aprovação."); com `agendamento_id`; soma dos recebimentos errada; dinheiro com caixa fechado; horário já ocupado (único e etapas); sem `agendamento.criar` (403).
- [ ] Isolamento: outro vendedor da mesma unidade, de outra unidade e de outra rede recebem 404 em `situacao` e `cancelar`.
- [ ] Implementar. `pedir` trava a linha do usuário, como `ComputadorAutorizado::pedir`, e confere antes o que a gravação recusaria (caixa e `VerificarDisponibilidadeAction`), para ninguém esperar por uma venda que não vai gravar.
- [ ] Commit `feat(venda): pedido de aprovacao de desconto com foto da venda`.

### Task 4: Aprovar e recusar

**Files:**
- Create: `app/Modules/Venda/Policies/AprovacaoDeDescontoPolicy.php` (registrar no `AppServiceProvider`), `app/Modules/Venda/Controllers/AprovacoesDeDescontoController.php`, `app/Modules/Venda/Requests/RecusarDescontoRequest.php`, `app/Modules/Venda/Views/aprovacoes/{index,show}.blade.php`
- Modify: `AprovacoesDeDesconto`, `routes/web.php`, `app/Support/Menu/MenuLateral.php`, `TipoPontoDeAtencao` (`DescontoRecusado`, "Desconto recusado", `warning`)
- Test: `tests/Feature/Venda/AprovarDescontoTest.php`, `tests/Feature/MultiEmpresa/AprovacaoDeDescontoIsolamentoTest.php`; ampliar `MenuLateralPorPerfilTest`

**Interfaces — Produces:**
- Policy: `viewAny` (Admin ou a permissão), `view`, `aprovar` e `recusar` (mesma regra).
- `AprovacoesDeDesconto::alcancadasPor(Usuario): Builder` — tira só o escopo `empresa` (que segue o filtro da listagem) e filtra por `rede_id`, unidades acessíveis, teto exato e "não é meu"; o Admin vê a rede toda; quem decidiu continua vendo o que decidiu. `pendentesPara(Usuario): Builder`, `historicoPara(Usuario): Builder`, `encontrarPara(Usuario, int): AprovacaoDeDesconto`, `aprovar(AprovacaoDeDesconto, Usuario): void`, `recusar(AprovacaoDeDesconto, Usuario, string $motivo): void`.
- Rotas `aprovacoes-desconto.{index,show,aprovar,recusar}` em `aprovacoes-desconto[/{aprovacao}[/aprovar|/recusar]]`.

- [ ] Testes de alçada: gerente 10% aprova 8,70%; Admin aprova 50%; 403 para: sem a permissão, acima do teto, o próprio pedido, o próprio pedido de quem virou Admin; os mesmos quatro em `recusar`; perfil rebaixado entre abrir a tela e aprovar → 403.
- [ ] `test_desconto_que_arredonda_para_o_teto_nao_cabe` (30.000,00 → 26.999,00, teto 10%: fora da lista e 403).
- [ ] Decisão: aprovar dá mais 15 min; recusar sem motivo é recusado; pedido vencido, cancelado ou já decidido não se decide ("Este pedido já foi decidido ou venceu. Atualize a página."); duas decisões seguidas → vale a primeira. Trilha narrada nos três casos, e a recusa é ponto de atenção.
- [ ] Isolamento: rede A não vê nem decide pedido da B (404); gerente só da unidade A não vê nem decide o da B (404); gerente das duas, com o filtro em A, abre e aprova o da B.
- [ ] Telas: lista com pendentes no topo e histórico paginado (20); detalhe com vendedor, cliente, unidade, linhas com tabela/cobrado/desconto, totais, limite do vendedor, formas de pagamento, motivo e prazo; botões só para quem pode; estado vazio com texto. Menu "Aprovações de desconto" (Atendimento, `feather-percent`) com contador.
- [ ] Commit `feat(venda): aprova e recusa desconto a distancia, ate o teto de quem aprova`.

### Task 5: Gravar a venda com a aprovação

**Files:**
- Create: `app/Modules/Venda/DTOs/AprovacaoInformada.php` (readonly `id`, `empresaId`)
- Modify: `VendaService` (`criarUnico`, `criarEtapas`, `criarVendaProduto` ganham `?AprovacaoInformada $aprovacao = null` como **último** parâmetro), `VendaController::store`, `CriarVendaRequest` (`aprovacao_id` nullable integer), `CalculoDoDesconto::exigirDentroDoLimite` (texto), `AprovacoesDeDesconto`
- Test: `tests/Feature/Venda/VendaComAprovacaoTest.php`; ajustar os textos em `DescontoNaVendaTest`

**Interfaces — Produces:**
- `AprovacoesDeDesconto::conferir(AprovacaoInformada, FotoDaVenda, Usuario $vendedor): AprovacaoDeDesconto` — **antes** da transação; foto diferente **cancela** a aprovação e recusa.
- `->usar(AprovacaoDeDesconto): void` — **dentro** da transação: UPDATE com `id`, `situacao = aprovado`, `usado_em is null`, `expira_em > agora` e `impressao`; se não afetou 1 linha, recusa.
- `->vincular(AprovacaoDeDesconto, Pagamento): void` — recusa se a unidade do título não for a do pedido.

**Textos:** sem aprovação "… Ajuste os valores ou peça a aprovação do desconto."; limite 0% "Qualquer desconto precisa de aprovação. Ajuste os valores ou peça a aprovação do desconto."; foto "A venda mudou depois da aprovação. Peça a aprovação de novo."; só a tabela "Os preços do cadastro mudaram depois do pedido. Peça a aprovação de novo."; vencida "A aprovação venceu. Peça de novo."; usada "Esta aprovação já foi usada em outra venda."; pendente, recusada ou cancelada "Este desconto não está aprovado."; de outra pessoa ou inexistente "Aprovação não encontrada para esta venda."

- [ ] Caminho feliz nos três tipos, mais cartão em 3x e crediário com parcelas editadas: título com o cobrado, situação `usado`, `pagamento_id` preenchido, trilha.
- [ ] Um teste por recusa, sempre conferindo que venda, estoque, agendamento e título não nasceram: sem aprovação; item, quantidade, preço, cliente e forma de pagamento trocados; de outro vendedor; de outra unidade; já usada; vencida; pendente; recusada; cancelada; preço do cadastro mudou.
- [ ] `test_mudar_a_venda_derruba_a_aprovacao` (depois da tentativa adulterada, nem a venda original passa).
- [ ] `test_falha_na_gravacao_devolve_a_aprovacao` (horário ocupado depois de aprovada: continua `aprovado`).
- [ ] `test_mesma_aprovacao_nao_grava_duas_vendas` e, com o model carregado antes do primeiro uso, `test_uso_condicional_recusa_a_segunda`.
- [ ] `test_venda_dentro_do_limite_nao_gasta_a_aprovacao_de_outra`; `test_cancelar_venda_aprovada_estorna_o_cobrado_e_nao_libera_a_aprovacao`.
- [ ] Commit `feat(venda): grava acima do limite so com a aprovacao da mesma venda`.

### Task 6: Sino com as duas pendências

**Files:**
- Create: `app/Support/Sino/PendenciasDoSino.php`, `app/Http/Controllers/SinoController.php`, `resources/views/partials/{sino.blade.php, sino-descontos.blade.php}`
- Modify: `resources/views/layouts/app.blade.php`, `public/js/mn-admin.js` (`sinoDeComputadores` → `sinoDePendencias`, 15 s), `routes/web.php` (entra `GET sino` `sino.pendencias`, `throttle:30,1`; sai `seguranca.computadores.pendentes`), `ComputadoresController`, `tests/Feature/Seguranca/ComputadoresTest.php`
- Delete: `resources/views/partials/sino-computadores.blade.php` (o conteúdo vira um grupo do sino novo e mantém `data-sino-computadores`)
- Test: `tests/Feature/Venda/SinoDeDescontoTest.php`

**Interfaces — Produces:** `PendenciasDoSino::para(Usuario): ?array{total: int, computadores: ?array, descontos: ?array}`; JSON `{total, computadores, descontos_html}`.

- [ ] Testes: Admin vê os dois grupos; gerente vê só os de desconto que pode aprovar (fora: acima do teto, outra unidade, o próprio); vendedor sem a permissão não tem sino e recebe 403 em `sino.pendencias`; pedido vencido não conta; item "Joana pede 8,7% de desconto · Maria Souza · R$ 210,00 · há 2 min" com link para o detalhe e **sem** botão de aprovar; navegador não autorizado e telas `identidade.*` sem sino.
- [ ] Implementar. O grupo de desconto se atualiza sozinho (só links, HTML já escapado no servidor); o de computadores mantém o botão "Há pedidos novos — atualizar", porque os formulários dele perderiam o `data-confirm` ao serem trocados.
- [ ] Commit `feat(sino): reune pedidos de computador e de desconto`.

### Task 7: Tela do vendedor

**Files:**
- Create: `resources/js/venda-aprovacao.js` (importado por `venda-create.js`)
- Modify: `resources/js/venda-create.js`, `resources/css/venda-create.css`, `app/Modules/Venda/Views/create.blade.php`, `VendaController::create`
- Test: ampliar `tests/Feature/Venda/TelaDeVendaTest.php`; clique real na Task 10

**Comportamento:**
- Botão principal: "Salvar venda" dentro do limite, "Pedir aprovação do desconto" acima. Limite 0%: "Qualquer desconto precisa de aprovação", sem barra.
- O botão confere primeiro as pendências da tela; depois abre o modal com tabela, cobrado, desconto e limite, mais o motivo. Erro do servidor aparece no modal.
- Espera: a venda fica só leitura (`inert`, para os campos continuarem no envio), com "Aguardando aprovação…" e o tempo restante. "Editar venda" cancela o pedido e destrava com tudo preenchido; "Desistir" pergunta, cancela e volta para Vendas. No celular, a faixa do rodapé mostra o estado e "Editar venda".
- Aprovado: "Desconto aprovado por Fulano" + "Salvar venda" com `aprovacao_id`. Recusado: motivo e destrava. Vencido: "Ninguém aprovou a tempo" e destrava. Falha de rede tenta de novo; toda resposta passa por `MN.pedirConfirmacaoSeNecessario`.
- Recarregar: `create()` põe o `formulario` do pedido vivo como `old()` só nesta requisição e a tela volta ao mesmo estado. Exceções: na cobrança nada muda; se a unidade for outra, ou se a tela voltou com o erro de **outra** venda, aparece só o aviso "Você tem um pedido de desconto em andamento" com o botão "Abrir o pedido".

- [ ] Testes de tela: pendente e aprovado restauram itens, cliente, recebimentos e **parcelas editadas** (`parcelasOld` no JS, que hoje não existe); a cobrança não restaura; o vendedor não recebe pedido de outra pessoa; os dois casos do aviso.
- [ ] Implementar; `npm run build`. Commit `feat(venda): pede, espera e salva com a aprovacao na tela de venda`.

### Task 8: Parte "Aprovação de desconto" na Confirmação de identidade

**Files:**
- Create: `app/Modules/Tenant/Migrations/2026_12_24_100002_add_confirmacao_descontos_to_redes_table.php` (boolean, padrão `false`)
- Modify: `ParteDaConfirmacao` (`AprovacaoDeDesconto = 'descontos'`), `ConfirmacaoDaRede` (textos), `Rede` (padrão, cast, `$atividadeIgnorar`), a rota `aprovacoes-desconto.aprovar` (`confirmar.identidade:descontos`), o formulário de aprovar (`data-confirmar-identidade="descontos"`)
- Test: `tests/Feature/Venda/ConfirmacaoAoAprovarDescontoTest.php`; ampliar `ItemConfirmacaoDaRedeTest` e `RotasProtegidasTest`

- [ ] Testes: item desligado não pede; ligado sem a parte não pede; ligado com a parte pede e, confirmado, aprova; "só o código" sem 2FA leva a `seguranca.exige-2fa`; **recusar nunca pede**; rede que já tinha o item ligado continua sem a parte depois da migration.
- [ ] Textos: "Aprovar o desconto que alguém da equipe pediu." / "Aprovar um desconto passa a pedir a confirmação." / "Aprovar um desconto deixa de pedir a confirmação."
- [ ] Commit `feat(seguranca): a rede escolhe se aprovar desconto pede confirmacao`.

### Task 9: Listagem e detalhe da venda

**Files:**
- Modify: `Pagamento` (relação `aprovacaoDeDesconto()`), `VendaService::{listar, detalhar}` (carregar junto), `_venda_card.blade.php`, `_venda_detalhe.blade.php`
- Test: ampliar `tests/Feature/Venda/DescontoNaListagemTest.php`

- [ ] Testes: vermelha "Desconto 8,7% · aprovado" com aprovação; cinza sem; venda antiga sem etiqueta; quadro "Desconto aprovado" com quem pediu, quando, motivo, quem aprovou, quando e "a distância"; quem aprovou excluído depois continua com o nome; a listagem não consulta a aprovação venda a venda.
- [ ] Commit `feat(venda): mostra o desconto aprovado na listagem e no detalhe`.

### Task 10: Documentação, validação e PR

- [ ] ADR-0040 (reconferir se está livre), índice e notas nos ADR-0025, 0035, 0037 (sino), 0038 (parte nova) e 0039 (fim da recusa transitória); nota na spec sobre a confirmação; `CLAUDE.md` e rules `venda`, `perfilacesso`, `usuario`, `seguranca`, `auditoria`, `fluxos`, `javascript-telas`; `bin/sync-devkit.sh --check`.
- [ ] Skill `validar-implementacao`: suíte inteira (base: 2930), PHPStan, Pint, `migrate` e `migrate:rollback` das duas migrations no banco de testes do worktree.
- [ ] Navegador em `localhost:8184`, vendedor e gerente em sessões separadas, com Admin e recepção (0%): pedir, sino em até 15 s, aprovar, a tela do vendedor destravar, salvar; recusar com motivo; "Editar venda", "Desistir", vencer e recarregar em cada estado; os três tipos de venda; cobrança de atendimento igual a antes; confirmação ligada e desligada; 390 px sem rolagem lateral; console limpo.
- [ ] Concorrência real: dois `POST vendas` simultâneos com a mesma aprovação → uma venda só.
- [ ] `tenancy-security-reviewer` e revisão independente (subagente sem este contexto); corrigir o que acharem; abrir o PR com o resultado. **Sem merge.**
