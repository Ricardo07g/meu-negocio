# Troca de senha periódica e pedida pelo Admin — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Item "Troca de senha periódica" em Segurança › Configurações, ação "Pedir troca de senha a toda a equipe" (agora/amanhã) e a barreira que leva quem precisa trocar à tela "Crie uma senha nova".

**Architecture:** Estado na rede (`redes.troca_senha_*`) e na pessoa (`usuarios.senha_alterada_em`, gravado pelo próprio model). Um serviço (`TrocaDeSenha`) decide motivo, prazo, aviso e progresso; o item do catálogo e o pedido gravam; o middleware `exigir.troca.senha` barra; a tela de troca grava a senha nova com as mesmas proteções do resto do sistema.

**Tech Stack:** Laravel 13, PHP 8.3, Postgres 17 nos testes (SQL portável para SQLite), Blade + Duralux, SweetAlert 9.7.1, Vite.

**Spec:** `docs/superpowers/specs/2026-12-21-troca-de-senha-design.md`

## Global Constraints

- Comandos no container: `docker exec meu-negocio-paralelo-app <cmd>` (este worktree); testes `php artisan test --filter=...`.
- `declare(strict_types=1)`, imports agrupados; `vendor/bin/pint` depois de editar PHP.
- SQL portável: query builder, nada de função de um banco só; colunas só com tipos do `ImportadorDoSqlite::TIPOS` (boolean, smallint, timestamp).
- Política de segurança fora do `$fillable` da `Rede` (`forceFill`).
- Datas exibidas no fuso `config('auditoria.fuso')`; gravadas em UTC.
- Pesos do catálogo: senha forte 20, 2FA obrigatória 50, 2FA para exportar **20**, troca periódica **10**.
- Períodos: `30`, `45`, `60`, `90`; padrão `45`. Aviso: 7 dias antes.
- JS só em `resources/js/seguranca-configuracoes.js`; Swal 9.7.1 (`result.value`), textos por `textContent`.
- Textos em português do Brasil, com acentos, no tom das telas existentes.

## Review Focus

1. Rede que exige 2FA + pessoa sem 2FA + senha vencida → sem laço de redirecionamento (troca primeiro, depois Meu Perfil). Teste na Task 5.
2. Pedido "amanhã" feito às 23:30 de São Paulo (02:30 UTC do dia seguinte) → vale a partir da meia-noite **de São Paulo** do dia seguinte ao local, não de UTC. Teste na Task 2.
3. Pessoa que troca a senha pelo Meu Perfil ou pelo "Esqueci minha senha" depois do pedido → não é barrada. Teste na Task 2 (via `senha_alterada_em` da Task 1).
4. Requisição AJAX/JSON de quem precisa trocar (ex.: busca de clientes) → 403 JSON, não HTML de redirecionamento. Teste na Task 5.
5. Rede com o item ligado e período reduzido de 90 para 30 → ninguém é barrado no ato. Teste na Task 2.

---

### Task 1: Colunas e `senha_alterada_em` automático

**Files:**
- Create: `app/Modules/Usuario/Migrations/2026_12_21_100001_add_senha_alterada_em_to_usuarios_table.php`
- Create: `app/Modules/Tenant/Migrations/2026_12_21_100002_add_troca_de_senha_to_redes_table.php`
- Modify: `app/Modules/Usuario/Models/Usuario.php` (cast, `@property`, `$atividadeIgnorar`, `booted()` com `saving`)
- Modify: `app/Modules/Tenant/Models/Rede.php` (casts, `$attributes` com `troca_senha_dias = 45`, `@property`)
- Test: `tests/Feature/Seguranca/SenhaAlteradaEmTest.php`

**Interfaces:**
- Produces: `usuarios.senha_alterada_em` (Carbon|null); `redes.troca_senha_periodica` (bool), `troca_senha_dias` (int), `troca_senha_desde`, `troca_senha_pedida_em`, `troca_senha_vale_a_partir` (Carbon|null).

- [ ] **Step 1: testes que falham** — `test_criar_usuario_grava_senha_alterada_em`, `test_trocar_senha_no_perfil_grava` (POST `perfil.senha` com `confirmar.identidade` desligada por config), `test_redefinir_por_email_grava` (fluxo `Password::reset`), `test_admin_editar_senha_grava` (PUT `usuarios.update` com `password`), `test_salvar_outro_campo_nao_mexe`, `test_coluna_fora_da_trilha` (nenhuma `activity` com `senha_alterada_em` nas `properties`), `test_migrations_sao_reversiveis` (require do arquivo, `down()` → `assertFalse(Schema::hasColumn)`, `up()` → `assertTrue`).
- [ ] **Step 2: rodar e ver falhar** — `php artisan test --filter=SenhaAlteradaEmTest` → FAIL (coluna inexistente).
- [ ] **Step 3: migrations + models.** Em `Usuario::booted()`: `static::saving(fn (self $u) => $u->isDirty('password') ? $u->senha_alterada_em = now() : null)`. `down()` remove as colunas.
- [ ] **Step 4: rodar e ver passar.**
- [ ] **Step 5: commit** `feat(seguranca): grava quando a senha foi trocada e as colunas da troca de senha`.

### Task 2: A regra — `TrocaDeSenha`

**Files:**
- Create: `app/Modules/Seguranca/Enums/MotivoTrocaDeSenha.php` (`Periodica = 'periodica'`, `PedidoDoAdmin = 'pedido_do_admin'`, `rotulo()`: "Troca periódica" / "Pedido do administrador")
- Create: `app/Modules/Seguranca/Enums/QuandoTrocarSenha.php` (`Agora = 'agora'`, `Amanha = 'amanha'`)
- Create: `app/Modules/Seguranca/Services/TrocaDeSenha.php`
- Test: `tests/Feature/Seguranca/TrocaDeSenhaRegraTest.php`

**Interfaces:**
- Consumes: colunas da Task 1.
- Produces (`TrocaDeSenha`):
  - `const DIAS_DE_AVISO = 7`
  - `motivo(Usuario $u): ?MotivoTrocaDeSenha` — pedido vigente vence a periódica.
  - `venceEm(Usuario $u): ?CarbonImmutable` — só com o item ligado: `max(senha_alterada_em, troca_senha_desde) + dias`.
  - `aviso(Usuario $u): ?string` — texto da faixa (≤ 7 dias para vencer, ou pedido agendado não cumprido); null com motivo vigente.
  - `podeTrocar(Usuario $u): bool` — motivo ou aviso.
  - `pedir(Rede $rede, QuandoTrocarSenha $quando): CarbonImmutable` — grava `pedida_em = now`, `vale_a_partir` (agora, ou `amanhã 00:00` no fuso `auditoria.fuso` convertido para UTC) e devolve `vale_a_partir`. Só grava (trilha e aviso ficam com quem chama).
  - `progresso(Rede $rede): ?array{pedida_em: CarbonImmutable, vale_a_partir: CarbonImmutable, trocaram: int, total: int, faltam: list<string>, mais: int}` — usuários **ativos** da rede (consulta com `rede_id` explícito); `faltam` = até 10 nomes por ordem alfabética.

- [ ] **Step 1: testes que falham** (com `travel`):
  - `test_sem_item_e_sem_pedido_ninguem_troca`
  - `test_ligar_da_o_prazo_inteiro_a_quem_tem_senha_antiga` (senha de 200 dias, liga 45 → `motivo` null hoje, `Periodica` em 45 dias)
  - `test_vence_pela_ultima_troca_da_pessoa` (troca depois da ativação conta dali)
  - `test_reduzir_o_periodo_nao_barra_ninguem_no_ato` (90 → 30 regrava `desde`)
  - `test_aviso_aparece_a_7_dias_e_nao_a_8` (texto contém "vence em 7 dias")
  - `test_pedido_agora_barra_quem_tem_senha_anterior`
  - `test_pedido_amanha_so_vale_da_meia_noite_de_sao_paulo` (`travel` para 2026-12-22 02:30 UTC = 23:30 SP do dia 21 → `vale_a_partir` = 2026-12-22 03:00 UTC)
  - `test_quem_trocou_depois_do_pedido_passa` e `test_usuario_criado_depois_do_pedido_passa`
  - `test_pedido_vence_a_periodica_no_motivo`
  - `test_progresso_conta_so_ativos_da_rede_e_lista_quem_falta` (isolamento: usuário da rede B fora da conta)
- [ ] **Step 2: ver falhar.**
- [ ] **Step 3: implementar.** Comparações de data em PHP (Carbon), sem SQL de data; o progresso usa `whereNull('senha_alterada_em')->orWhere('senha_alterada_em', '<', $pedida)` agrupado.
- [ ] **Step 4: ver passar.**
- [ ] **Step 5: commit** `feat(seguranca): regra da troca de senha (prazo, pedido, aviso e progresso)`.

### Task 3: Item "Troca de senha periódica" no catálogo

**Files:**
- Modify: `app/Modules/Seguranca/Configuracoes/ItemComModos.php` (+ `legendaDosModos(): string`, `explicacaoDoModo(string $modo): string` (vazia = radios em linha), `efeitoDoModo(string $modo): string`, `perguntaDoModo(string $modo): string`, `confirmacaoDoModo(string $modo): string`, `avisoDosModosDesligados(): string`, `recusaDoModoInvalido(): string`, `recusaDoItemDesligado(): string`)
- Modify: `app/Modules/Seguranca/Configuracoes/Itens/DoisFatoresParaExportar.php` (implementa com os textos de hoje; peso **20**)
- Create: `app/Modules/Seguranca/Configuracoes/Itens/TrocaDeSenhaPeriodica.php` (chave `troca_senha_periodica`, `feather-refresh-cw`, peso 10, modos `'30' => '30 dias'`…`'90' => '90 dias'`)
- Modify: `app/Modules/Seguranca/Services/ConfiguracoesDeSeguranca.php` (recusas de modo pelo item)
- Modify: `app/Modules/Seguranca/Controllers/ConfiguracoesDeSegurancaController.php` (confirmação do modo pelo item; `legenda`/`explicacoes`/`efeitos`/`perguntas`/`avisoDesligado` no array do item)
- Modify: `app/Modules/Seguranca/Views/configuracoes.blade.php` (fieldset genérico; `.seg-modos-em-linha` quando nenhuma explicação; `data-pergunta` no radio)
- Modify: `resources/js/seguranca-configuracoes.js` (`ligarModos`: título de `radio.dataset.pergunta`)
- Modify: `app/Providers/AppServiceProvider.php` (4º item no singleton)
- Modify: `app/Modules/Auditoria/Enums/DescricaoAtividade.php` (+ `RedePassouAExigirTrocaDeSenhaPeriodica = 'Rede passou a exigir troca de senha periódica'`, `RedeDeixouDeExigirTrocaDeSenhaPeriodica = 'Rede deixou de exigir troca de senha periódica'`, `PeriodoDaTrocaDeSenhaAlterado = 'Mudou o período da troca de senha'`; categoria Acessos)
- Modify: `app/Modules/Auditoria/Narrador/FrasesManuais.php` (frases; "Período" com `dias`, "De"/"Para")
- Modify: `app/Modules/Seguranca/Enums/TipoAviso.php` (+ `TrocaDeSenhaPeriodicaAlterada`)
- Test: `tests/Feature/Seguranca/CatalogoDeSegurancaTest.php` (ordem com o 4º item; combinações 20/40/70/90 com o item desligado e 100 com tudo); `tests/Feature/Seguranca/TrocaDeSenhaPeriodicaTest.php`

**Interfaces:**
- Consumes: `TrocaDeSenha::DIAS_DE_AVISO`, colunas da Task 1.
- Produces: item `troca_senha_periodica`; textos fixos:
  - nome "Troca de senha periódica"; descrição "Toda a equipe, inclusive o Admin, cria uma senha nova a cada período. Quem passar do prazo troca no próximo acesso."
  - legenda "Pedir senha nova a cada"; pergunta "Pedir senha nova a cada N dias?"; efeito "A partir de hoje, cada pessoa tem N dias até precisar criar uma senha nova. Avisamos 7 dias antes."; confirmação "Troca de senha periódica: agora a senha vale por N dias."; aviso desligado "Ligue o item para escolher o período."
  - sem isso "Uma senha que vazou sem ninguém perceber continua valendo para sempre."

- [ ] **Step 1: testes que falham** — em `TrocaDeSenhaPeriodicaTest`: `test_admin_liga_com_o_codigo_e_grava_desde` (PATCH `seguranca.configuracoes.alterar` → `troca_senha_periodica` true, `troca_senha_desde` ≈ agora, trilha `RedePassouAExigirTrocaDeSenhaPeriodica` com `dias`, e-mail aos outros Admins), `test_desligar_grava_trilha`, `test_mudar_periodo_com_o_codigo` (PATCH `.../modo` `modo=30` → dias 30, `desde` regravado, trilha com de/para), `test_periodo_fora_da_lista_e_recusado` (422, não conta erro), `test_periodo_com_item_desligado_e_recusado` (422 "Ligue o item antes de escolher o período."), `test_nao_admin_recebe_403`, `test_mudanca_na_rede_a_nao_toca_a_rede_b`, `test_tela_mostra_o_item_e_os_periodos` (assertSee "Troca de senha periódica", "Pedir senha nova a cada", "45 dias"). Os testes de `ModoDaExportacaoTest` continuam verdes sem mudança.
- [ ] **Step 2: ver falhar.**
- [ ] **Step 3: implementar** (o `definir`/`definirModo` seguem o molde de `DoisFatoresParaExportar`: `forceFill`, `activity('acessos')`, `avisarAdminsDaRede(..., excetoUsuarioId)`).
- [ ] **Step 4: ver passar** — `--filter='CatalogoDeSeguranca|TrocaDeSenhaPeriodica|ModoDaExportacao|ConfiguracoesDeSeguranca|Narrador'`.
- [ ] **Step 5: commit** `feat(seguranca): item troca de senha periódica nas Configurações`.

### Task 4: Pedir troca de senha a toda a equipe

**Files:**
- Create: `app/Modules/Seguranca/Requests/PedirTrocaDeSenhaRequest.php` (alçada igual à `AlterarConfiguracaoRequest`; `quando` em `QuandoTrocarSenha`, `codigo` 6 dígitos normalizado)
- Modify: `app/Modules/Seguranca/Services/ConfiguracoesDeSeguranca.php` (+ `pedirTrocaDeSenha(Usuario $autor, QuandoTrocarSenha $quando, string $codigo): CarbonImmutable` — sem 2FA → 422; código pelo `conferirCodigoOuRecusar` (chave `troca_de_senha`); `TrocaDeSenha::pedir` numa transação; trilha `PediuTrocaDeSenhaDaEquipe` com `quando` e `vale_a_partir` (ISO); aviso `TrocaDeSenhaPedida` aos outros Admins)
- Modify: `ConfiguracoesDeSegurancaController` (+ `pedirTrocaDeSenha` com o `responder` existente; flash "Troca de senha pedida para N pessoas. Registrado na auditoria." / "Troca de senha agendada para DD/MM, a partir da meia-noite. Registrado na auditoria."; `index` entrega `progresso` e `totalDaEquipe`)
- Modify: `routes/web.php` (`POST seguranca/configuracoes/troca-de-senha`, `throttle:5,1,configuracoes-seguranca`, nome `seguranca.configuracoes.troca-senha`)
- Modify: `configuracoes.blade.php` (cartão abaixo da lista: título, descrição do protótipo, botão `[data-pedir-troca-senha]` com `data-url`/`data-total`, desabilitado sem 2FA; bloco do progresso com barra e até 10 nomes)
- Modify: `resources/js/seguranca-configuracoes.js` (`ligarPedidoDeTroca`: janela com o efeito "As N pessoas da rede, inclusive você, vão precisar criar uma senha nova.", radios Agora/Amanhã (textos do protótipo), o código; `abrirJanela` ganha `metodo` (padrão `PATCH`))
- Modify: `DescricaoAtividade` (+ `PediuTrocaDeSenhaDaEquipe = 'Pediu a troca de senha de toda a equipe'`), `FrasesManuais` ("Quando": "Agora"/"A partir de DD/MM"), `TipoAviso` (+ `TrocaDeSenhaPedida`)
- Test: `tests/Feature/Seguranca/PedidoDeTrocaDeSenhaTest.php`

**Interfaces:**
- Consumes: `TrocaDeSenha::pedir`, `TrocaDeSenha::progresso`, `QuandoTrocarSenha`.

- [ ] **Step 1: testes que falham** — `test_pedir_agora_barra_a_equipe_no_proximo_acesso`, `test_pedir_amanha_grava_meia_noite_de_sao_paulo`, `test_trilha_e_aviso_aos_outros_admins`, `test_sem_dois_fatores_e_recusado_sem_contar`, `test_codigo_invalido_conta_e_diz_quanto_resta`, `test_codigo_ja_usado_nao_conta`, `test_quinto_erro_encerra_a_sessao` (401 `encerrada`), `test_quando_invalido_e_recusado`, `test_nao_admin_recebe_403`, `test_pedido_da_rede_a_nao_barra_a_rede_b`, `test_tela_mostra_o_progresso_e_quem_falta`.
- [ ] **Step 2: ver falhar.** **Step 3: implementar.** **Step 4: ver passar.**
- [ ] **Step 5: commit** `feat(seguranca): Admin pede a troca de senha da equipe`.

### Task 5: Barreira e tela "Crie uma senha nova"

**Files:**
- Create: `app/Http/Middleware/ExigirTrocaDeSenha.php` (alias `exigir.troca.senha` em `bootstrap/app.php`)
- Modify: `app/Http/Middleware/ExigirDoisFatores.php` (libera `senha.trocar*`)
- Modify: `routes/web.php` (no grupo autenticado: `exigir.troca.senha` entre `verificar.rede` e `exigir.2fa`; `GET senha/trocar` `senha.trocar`, `POST senha/trocar` `senha.trocar.salvar` com `throttle:5,1,trocar-senha`)
- Create: `app/Modules/Seguranca/Controllers/TrocaDeSenhaController.php` (`mostrar`, `salvar`)
- Create: `app/Modules/Seguranca/Requests/TrocarSenhaRequest.php` (`senha_atual` required string; `password` `Password::defaults()`, `confirmed`, diferente da atual — a conferência da senha atual fica no controller para contar o erro)
- Create: `app/Modules/Seguranca/Views/trocar-senha.blade.php` (`layouts.auth`, campos do protótipo, "Salvar senha nova" + "Sair do sistema" `btn btn-light` w-100)
- Modify: `resources/views/layouts/auth.blade.php` (o "Voltar ao site" some com `@section('sem-voltar-ao-site')`)
- Modify: `app/Modules/Seguranca/Enums/OrigemDoBloqueio.php` (+ `TrocaDeSenha = 'troca_de_senha'`, "Troca de senha obrigatória")
- Modify: `app/Modules/Auditoria/Support/RegistroDeAcessos.php` (`senhaAlterada(..., ?MotivoTrocaDeSenha $motivo = null)` → propriedade `motivo`) e `FrasesManuais` ("Motivo" em `AlterouAPropriaSenha`)
- Test: `tests/Feature/Seguranca/TelaDeTrocaDeSenhaTest.php`

**Interfaces:**
- Consumes: `TrocaDeSenha::motivo|aviso|podeTrocar|venceEm`, `ConfirmacaoDeIdentidade::registrarErroDeCodigo`, `BloqueioDeConta::mensagem`, `AvisosDeSeguranca::avisarUsuario(..., TipoAviso::SenhaAlterada)`.

- [ ] **Step 1: testes que falham:**
  - barreira: `test_pagina_redireciona_para_a_troca_e_guarda_o_destino`, `test_json_recebe_403`, `test_sem_motivo_passa`, `test_rede_que_exige_2fa_nao_entra_em_laco` (troca → depois `perfil.index`), `test_logout_continua_livre`
  - tela: `test_mostra_o_motivo_periodico` ("Sua senha tem mais de 45 dias"), `test_mostra_o_motivo_do_pedido`, `test_sem_motivo_nem_aviso_volta_ao_inicio`, `test_aviso_permite_trocar_antes`
  - salvar: `test_troca_grava_senha_trilha_com_motivo_e_email` (+ volta ao destino guardado, depois a barreira some), `test_senha_atual_errada_conta_tentativa`, `test_quinto_erro_encerra_a_sessao_e_bloqueia` (origem `troca_de_senha`), `test_senha_fraca_e_recusada`, `test_confirmacao_diferente_e_recusada`, `test_igual_a_atual_e_recusada`
- [ ] **Step 2: ver falhar.** **Step 3: implementar** (destino guardado só em GET não-JSON, via `redirect()->setIntendedUrl`). **Step 4: ver passar.**
- [ ] **Step 5: commit** `feat(seguranca): barreira e tela de troca de senha obrigatória`.

### Task 6: Faixa de aviso no layout

**Files:**
- Modify: `resources/views/layouts/app.blade.php` (antes dos flashes: `@inject` do `TrocaDeSenha`; `alert alert-warning` com `feather-clock`, o texto de `aviso()` e o botão "Trocar agora" → `senha.trocar`)
- Test: `tests/Feature/Seguranca/FaixaDeTrocaDeSenhaTest.php`

- [ ] **Step 1: testes que falham** — `test_faixa_aparece_a_7_dias`, `test_faixa_nao_aparece_a_8_dias`, `test_faixa_aparece_com_pedido_agendado` ("A partir de 22/12"), `test_faixa_some_depois_de_trocar`.
- [ ] **Step 2–4.** **Step 5: commit** `feat(seguranca): faixa avisa a troca de senha que se aproxima`.

### Task 7: Documentação

**Files:**
- Create: `docs/ADR/0034-troca-de-senha-periodica-e-pedida.md` + linha no `docs/ADR/README.md`
- Modify: `.claude/rules/modulos/seguranca.md` (seção "Troca de senha"), `CLAUDE.md` (módulo Segurança, colunas, contagem de testes, 32→ ADRs), rodar `bash bin/sync-devkit.sh`
- [ ] **Step 1:** escrever; **Step 2:** `bash bin/sync-devkit.sh --check` limpo; **Step 3: commit** `docs(seguranca): ADR-0034 e regras da troca de senha`.

### Task 8: Porta de qualidade, revisão e validação

- [ ] Suíte inteira, `vendor/bin/pint --test`, `vendor/bin/phpstan`, `npm run build` (sem erro).
- [ ] Revisão do diff (bugs, regressão, segurança) e correção do que for real.
- [ ] Clique real no Chrome (ambiente paralelo, porta 8081): ligar o item, mudar o período, pedir a troca (agora), ser barrado, trocar a senha, ver o progresso; faixa com o prazo perto.
- [ ] PR com o resumo e as decisões da spec §12.
