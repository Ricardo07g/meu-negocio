# Aprovação de desconto — Etapa 1 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** O servidor calcula o desconto de toda venda nova (diferença para o preço do cadastro), recusa o
que passa do limite do perfil de quem vende, e a tela de venda mostra tabela, cobrado, desconto e limite
no layout aprovado.

**Architecture:** Um valor-objeto `CalculoDoDesconto` (centavos inteiros) é a fonte única da conta, usado
pelo Request (soma dos recebimentos), pelo controller (guarda do limite) e pelas Actions (o que gravar).
O limite mora em `roles.limite_desconto` e só o Admin do sistema o muda ou atribui perfil que o tenha.
O título (`pagamentos`) guarda `valor_tabela` e `vendedor_id`, o que dá à listagem e ao recibo o desconto
de qualquer tipo de venda.

**Tech Stack:** Laravel 13 / PHP 8.3, Postgres 18, spatie/laravel-permission, Blade + JS do Vite
(`resources/js/venda-create.js`), PHPUnit no container.

**Spec:** `docs/superpowers/specs/2026-12-22-aprovacao-de-desconto-design.md` (seções 7, 8, 9, 12, 13).
A etapa 2 (pedido, espera, aprovação, sino) **não** entra aqui.

## Global Constraints

- Tudo em português; `declare(strict_types=1)`; Pint; PHPStan nível 5 (`composer phpstan`).
- Comandos sempre no container: `docker exec meu-negocio-app <cmd>`.
- Dinheiro em centavos inteiros até exibir; percentual com 2 casas.
- Desconto da venda = `max(0, Σ tabela − Σ cobrado)`; percentual = desconto ÷ Σ tabela; acréscimo nunca pede aprovação.
- Limite: `roles.limite_desconto` decimal(5,2), default 0, 0–100. Admin do sistema = sem limite (`null`).
- Precisa barrar quando percentual > limite de quem está **logado** (não o atendente).
- Etapas: tabela = `round(servico.valor_centavos × sessões / servico.qtd_etapas)`; sem `qtd_etapas` ≥ 1, tabela = `servico.valor`.
- Cobrança de atendimento continua com valor fixo (`servico.valor`) — sem campo "Cobrado".
- Etapa 1 não tem aprovação: acima do limite a venda é **recusada** com mensagem; o botão fica travado na tela.
- Nenhuma regra só na tela: toda recusa vive no servidor e tem teste.
- CSP: `<script>` inline com `@nonce`, nada de `on*=`; SweetAlert 9.7.1 (`result.value`).

## Review Focus

1. **Preço adulterado no POST** (`itens.*.valor_unitario`, `desconto`, `acrescimo` antigos) — o servidor ignora e calcula pela tabela. Teste em Task 3.
2. **Produto de outra rede no carrinho** — a busca da tabela usa o escopo do model (404/validação), nunca preço do request. Teste em Task 3.
3. **Venda com recebimentos somando o "total antigo"** (cliente que manda desconto pelo campo velho) — a soma é conferida contra o cobrado calculado. Teste em Task 3.
4. **Não-Admin editando usuário que já tem perfil com limite, sem trocar o perfil** — tem de continuar salvando. Teste em Task 2.
5. **Venda antiga sem `valor_tabela`** — listagem e recibo sem etiqueta e sem quebrar. Teste em Task 4.

---

### Task 1: Cálculo do desconto e limite por usuário

**Files:**
- Create: `app/Support/Venda/CalculoDoDesconto.php`
- Create: `app/Modules/PerfilAcesso/Migrations/2026_12_23_100001_add_limite_desconto_to_roles_table.php`
- Modify: `app/Modules/PerfilAcesso/Models/PerfilAcesso.php` (cast `limite_desconto` => `decimal:2`, `@property`, `temPoderSobreDesconto(): bool` = limite > 0)
- Modify: `app/Modules/Usuario/Models/Usuario.php` (`limiteDeDesconto(): ?float`)
- Test: `tests/Unit/Venda/CalculoDoDescontoTest.php`, `tests/Feature/Venda/LimiteDoUsuarioTest.php`

**Interfaces — Produces:**
- `CalculoDoDesconto::deProdutos(array $itens): self` — `$itens[] = ['produto_id','quantidade','valor_cobrado']`; tabela de `Produto::findOrFail()->valor_venda`.
- `CalculoDoDesconto::deServicoUnico(Servico $servico, ?float $cobrado): self` (null = tabela).
- `CalculoDoDesconto::deEtapas(Servico $servico, int $sessoes, float $cobrado): self`.
- `->tabela(): float`, `->cobrado(): float`, `->desconto(): float` (líquido), `->descontoBruto(): float`, `->acrescimoBruto(): float`, `->percentual(): float`, `->excede(?float $limite): bool`, `->linhas(): array` (por produto: `produto_id, descricao, quantidade, valor_unitario` = tabela unitária, `desconto`, `acrescimo`, `subtotal` = cobrado da linha).
- `->exigirDentroDoLimite(?float $limite): void` — `NegocioException` "O desconto desta venda (8,70%) passa do seu limite (5,00%). Ajuste os valores ou peça a um administrador para registrar a venda." (limite 0: "Seu perfil não permite dar desconto. …").
- `Usuario::limiteDeDesconto(): ?float` — null para `hasRole('Admin')`; senão o maior `limite_desconto` dos perfis (0.0 sem perfil).

- [ ] Testes unitários: `test_desconto_liquido_compensa_acrescimo` (linhas 100→90 e 50→60: tabela 150, cobrado 150, desconto 0), `test_percentual_com_duas_casas` (230→210: 8,70), `test_excede_e_estrito` (5% exato com limite 5 → false; 5,01% → true), `test_limite_nulo_nunca_excede`, `test_etapas_proporcional_sem_sobra` (500/3 sessões do cadastro, vende 3 → 500,00; vende 10 com cadastro 5 → 1000,00), `test_etapas_sem_qtd_no_cadastro_e_pacote_fechado`.
- [ ] Feature: `test_admin_nao_tem_limite`, `test_perfil_novo_nasce_com_zero`, `test_maior_limite_entre_perfis`.
- [ ] Implementar; migration com `down()`; rodar e ver verde. Commit `feat(venda): calcula o desconto pela tabela do cadastro e o limite do perfil`.

### Task 2: Limite no perfil e atribuição restrita ao Admin

**Files:**
- Modify: `app/Modules/PerfilAcesso/{Requests/SalvarPerfilAcessoRequest.php, Policies/PerfilAcessoPolicy.php, Controllers/PerfilAcessoController.php, Services/PerfilAcessoService.php, Views/_form.blade.php, Views/show.blade.php, Views/index.blade.php}`
- Modify: `app/Modules/Usuario/{Policies/UsuarioPolicy.php, Controllers/UsuarioController.php, Views/_form.blade.php}`
- Modify: Narrador do perfil (frase da mudança de limite)
- Test: `tests/Feature/PerfilAcesso/LimiteDeDescontoNoPerfilTest.php`, `tests/Feature/Usuario/AtribuicaoDePerfilComDescontoTest.php`

**Interfaces:**
- `PerfilAcessoPolicy::alterarLimiteDeDesconto(Usuario $usuario): bool` = Admin do sistema.
- `PerfilAcessoService::criar(int $redeId, string $nome, array $permissoes = [], float $limiteDesconto = 0.0)`, `atualizar(PerfilAcesso, string, array = [], ?float $limiteDesconto = null)` (null = não muda); trilha com `limite_desconto` (antes/depois).
- `UsuarioPolicy::create`/`alterarPapel`: não-Admin não dá, troca nem tira perfil com `temPoderSobreDesconto()`; mensagem "Somente um administrador dá ou tira perfil com limite de desconto." Manter o mesmo perfil passa.

- [ ] Testes: `test_admin_define_o_limite`, `test_nao_admin_com_papel_editar_nao_muda_o_limite` (403, limite intacto) e `..._mas_edita_o_nome`, `test_nao_admin_nao_cria_perfil_com_limite` (403), `test_limite_fora_de_0_a_100_e_recusado`, `test_mudanca_de_limite_vai_para_a_trilha`, `test_rede_a_nao_altera_limite_da_rede_b`; usuário: `test_nao_admin_nao_atribui_perfil_com_limite_ao_criar`, `..._nao_troca_o_proprio_perfil_por_um_com_limite`, `..._nao_tira_perfil_com_limite_de_colega`, `..._edita_colega_com_limite_sem_trocar_o_perfil`, `test_nao_admin_atribui_perfil_sem_limite`, `test_admin_atribui_perfil_com_limite`, `test_formulario_do_nao_admin_nao_oferece_perfil_com_limite`.
- [ ] Formulário do perfil: campo "Limite de desconto (%)" (0–100, passo 0,5), só leitura para não-Admin, com ajuda. Formulário de usuário: select sem perfis com limite para não-Admin; alvo com perfil com limite fica travado com hidden do perfil atual e o texto da Policy.
- [ ] Commit `feat(perfilacesso): limite de desconto no perfil, so o Admin define e atribui`.

### Task 3: Venda grava pela tabela e recusa acima do limite

**Files:**
- Create: `app/Modules/Pagamento/Migrations/2026_12_23_100002_add_valor_tabela_e_vendedor_to_pagamentos_table.php` (`valor_tabela` decimal(10,2) nullable; `vendedor_id` FK `usuarios` nullable, `nullOnDelete`)
- Modify: `app/Modules/Pagamento/{DTOs/CriarPagamentoData.php, Actions/CriarPagamentoComParcelasAction.php, Models/Pagamento.php}` (`valor_tabela`, `vendedor_id`, relação `vendedor()`, `percentualDeDesconto(): ?float`)
- Modify: `app/Modules/Venda/Requests/CriarVendaRequest.php` (`itens.*.valor_cobrado` required numeric min:0; sem `valor_unitario/desconto/acrescimo`; `valor_cobrado` nullable numeric min:0 no serviço único; total por `CalculoDoDesconto`)
- Modify: `app/Support/Venda/TotalVenda.php` (remover; o Request e a Action passam a usar `CalculoDoDesconto`)
- Modify: `app/Modules/Venda/Controllers/VendaController.php` (calcula por tipo, `exigirDentroDoLimite($usuario->limiteDeDesconto())` antes da transação, passa o cálculo)
- Modify: `app/Modules/Venda/Services/VendaService.php`, `Actions/CriarVendaProdutoAction.php`, `Actions/VenderEtapasAction.php`, `DTOs/VenderEtapasData.php`
- Test: `tests/Feature/Venda/DescontoNaVendaTest.php`; ajustar os testes que postam `itens.*.valor_unitario`.

**Interfaces — Consumes:** Task 1. **Produces:** `pagamentos.valor_tabela`, `pagamentos.vendedor_id`; `VendaProduto.subtotal` = Σ tabela, `desconto`/`acrescimo` brutos, `valor_total` = cobrado; `VendaEtapas.desconto/acrescimo`.

- [ ] Testes (usuário Vendedor com perfil de limite 5% salvo direto no banco): `test_produto_abaixo_da_tabela_grava_desconto`, `test_preco_unitario_do_request_e_ignorado`, `test_desconto_e_acrescimo_antigos_do_request_sao_ignorados`, `test_acima_do_limite_e_recusado_e_nada_e_gravado` (venda, estoque e título intactos), `test_dentro_do_limite_passa`, `test_perfil_com_zero_recusa_qualquer_desconto`, `test_admin_vende_com_qualquer_desconto`, `test_acrescimo_nunca_e_barrado`, `test_servico_unico_com_valor_cobrado`, `test_etapas_proporcional_grava_desconto`, `test_cobranca_de_atendimento_ignora_valor_cobrado`, `test_titulo_guarda_tabela_e_vendedor`, `test_soma_dos_recebimentos_confere_com_o_cobrado`, `test_produto_de_outra_rede_e_recusado`, `test_cancelar_venda_com_desconto_estorna_o_cobrado`.
- [ ] Implementar; suíte de Venda/Caixa/Pagamento verde. Commit `feat(venda): grava a venda pela tabela do cadastro e recusa desconto acima do limite`.

### Task 4: Desconto na listagem, no detalhe e no recibo

**Files:**
- Modify: `app/Modules/Venda/Services/VendaService.php` (`mapear*` com `desconto_percentual` do título; único com `valor` = cobrado; filtro de valor do único pelo título)
- Modify: `app/Modules/Venda/Views/{_venda_card.blade.php,_venda_detalhe.blade.php}`, `VendaController::dadosReciboUnico`
- Test: `tests/Feature/Venda/DescontoNaListagemTest.php`

- [ ] Testes: `test_etiqueta_cinza_com_o_percentual`, `test_sem_desconto_sem_etiqueta`, `test_venda_antiga_sem_valor_tabela_sem_etiqueta`, `test_detalhe_mostra_tabela_desconto_e_vendedor`, `test_unico_lista_o_valor_cobrado`, `test_recibo_do_unico_mostra_o_desconto`.
- [ ] Commit `feat(venda): mostra o desconto na listagem, no detalhe e no recibo`.

### Task 5: Tela de venda remodelada

**Files:**
- Modify: `app/Modules/Venda/Views/create.blade.php`, `app/Modules/Venda/Controllers/VendaController.php::create` (passa `limiteDesconto`)
- Modify: `resources/js/venda-create.js`; Create: `resources/css/venda-create.css` (importado pelo JS)
- Test: `tests/Feature/Venda/TelaDeVendaTest.php` (200 + elementos) e clique real (Playwright).

Requisitos (spec seção 8): carrinho Produto|Qtd|Cobrado|Desconto(R$ e %)|Total|lixeira; tabela em cinza sob o nome, nome em 2 linhas; linha de incluir em azul tracejado alinhada às colunas (grade), com rótulos e "＋ Incluir"; Qtd 64 px e valor 112 px fixos; lixeira sem fundo com hover; cartões no celular; serviço único com "Cobrado" e tabela; etapas com "Valor cobrado" e tabela proporcional; resumo fixo à direita (≥ lg) com tabela, desconto, total, aviso do limite com barra e botões (principal + Voltar); faixa no rodapé (< lg) com total, % × limite, barra e botão, tocando no total abre o resumo; recebimentos com etiquetas no cabeçalho e quadro azul "＋ Adicionar forma de recebimento" no fim; acima do limite o botão trava com o texto da recusa; modo cobrança sem "Cobrado".

- [ ] Teste de tela; clique real: incluir item, mudar cobrado (desconto/barra recalculam), lixeira, travar acima do limite, salvar dentro do limite, serviço único e etapas, modo cobrança, celular sem rolagem lateral.
- [ ] Commit `feat(venda): remodela a tela de venda com tabela, cobrado e limite de desconto`.

### Task 6: Documentação

- [ ] ADR-0039 (próximo livre; 0038 reservado) — desconto pela tabela, limite por perfil, atribuição restrita; atualiza ADR-0025.
- [ ] `.claude/rules/modulos/{venda,perfilacesso}.md`, `CLAUDE.md` (tabelas/colunas, contagem de testes), seeds de desenvolvimento com perfis de exemplo (Vendedor 5%, Gerente 10%).
- [ ] Commit `docs(venda): registra o desconto pela tabela e o limite por perfil`.
