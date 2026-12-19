# GuardaBot Parte 2 — Fase B (app) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fazer o app agir sobre o que o pacote GuardaBot detecta. Entram:
- resposta em degraus (pedir confirmação de identidade no médio; suspender o usuário comum no alto);
- suspensão de conta com reativação pelo Admin;
- confirmação de identidade nas ações críticas;
- avisos de segurança por e-mail;
- o pacote ligado nas rotas e telas sensíveis.

**Architecture:** Um módulo novo, `app/Modules/Seguranca`, com:
- **Services:** `SuspensaoDeConta`, `ConfirmacaoDeIdentidade`, `AvisosDeSeguranca` e `RespostaDoApp`.
- **Listener:** `ResponderAAutomacao`.
- **Restante:** controllers, mailable, views e a migration.

Esse módulo concentra a regra e evita reescrever arquivos que os PRs #42 e #43 também tocam. O
`SegurancaServiceProvider` faz três coisas: liga o contrato `RespostaADecisao` do pacote à implementação do
app, registra os listeners e define o gate `reativar-usuario`. Os middlewares do app ficam em
`app/Http/Middleware`, como os existentes.

**Tech Stack:** Laravel 13, PHP 8.3, spatie/laravel-permission (papel `Admin`), spatie/laravel-activitylog
(`activity()`), Mailables com markdown, pacote `ricardo07g/laravel-guarda-bot` (fase A).

**Spec:** `docs/superpowers/specs/2026-12-19-guarda-bot-parte-2-design.md`, seções 8.4 (onde aplicar) e 8.7 a
8.12, além de 9, 10 e 14. O pacote já está pronto na branch do PR #45; esta branch parte dela.

## Fora desta fase (registrado)
- **Atualização:** o #43 entrou na `main` durante a execução; a seção 8.10 virou a Task 4b.
- **Seção 8.10, trilha do #43 (texto original):** o model `Atividade`, o relatório diário com pontos de atenção e o canal de
  log `seguranca` do #43 ainda não existem na `main`. Nesta fase:
  - os eventos vão para o log, no canal de `config('seguranca.log_canal')`;
  - suspensão, reativação e confirmação vão para o `activity()` do spatie, como o `DoisFatoresService` já faz.

  Ligar isso à trilha e ao relatório é um ajuste pequeno depois do merge do #43.
- **Sessões no banco:** decisão da spec (seção 14). A queda acontece pela checagem a cada requisição e pela
  troca do `remember_token`. Se o driver for `database`, as linhas do usuário em `sessions` também são
  apagadas.
- **Desligar o 2FA e regenerar códigos** continuam com a conferência de senha por ação que já existe (mais
  forte que uma janela). Não recebem o middleware novo, para não pedir duas vezes.

## Global Constraints

- Tudo em português (classes, métodos, rotas, mensagens). Arquivos PHP com `declare(strict_types=1);` e
  imports agrupados.
- Controller fino, regra em Service, `$this->authorize(...)`, padrão do projeto (skill `padroes-projeto`).
- Multi-tenant: avisos e decisões nunca cruzam rede. O Admin da rede A não recebe nem decide nada da rede B.
- O SQL precisa rodar em SQLite **e** em Postgres (ADR-0027): só query builder, migrations com colunas
  `nullable` e `down()` reversível.
- **Modos:**
  - **Suspensão e confirmação exigida por risco:** só agem quando o evento não é de observação **e**
    `Modo::de('area_logada.modo') === Modo::Ativo`.
  - **Confirmação nas rotas críticas:** tem chave própria, `CONFIRMACAO_IDENTIDADE_MODO=ativo|desligado`,
    padrão `ativo`.
  - **`phpunit.xml`:** desliga `GUARDA_BOT_SINAIS_MODO`, `GUARDA_BOT_VOLUME_MODO`,
    `GUARDA_BOT_AREA_LOGADA_MODO` e `CONFIRMACAO_IDENTIDADE_MODO`. Os testes de cada capacidade ligam o
    modo dentro do próprio teste.
- **E-mail:**
  - enviado depois da resposta (`app()->terminating`);
  - falha de envio é registrada e nunca derruba a ação;
  - conteúdo genérico, com o que aconteceu, quando e um link para o sistema; sem rastreio;
  - nunca nomeia o sinal de automação.
- **Mensagens ao suspenso:** genéricas, sem revelar o sinal: "Sua conta está suspensa por segurança. Fale com
  o administrador da sua rede."
- **CSP:** nada de `<script>` sem `@nonce`, nada de `on*=`; confirmações destrutivas usam o padrão
  `data-confirm` (SweetAlert) do projeto.
- **Não mexer** em `docker-compose.yml`, `Dockerfile`, `config/database.php`,
  `docker/railway/entrypoint.sh` e `.github/workflows/ci.yml` (coordenação com outra sessão).
- **Comandos** (o container ainda não tem `pdo_pgsql`; os testes locais rodam em SQLite e o CI roda em
  Postgres):
  - **app:** `docker exec -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: -w /var/www/html/.worktrees/guarda-bot meu-negocio-app php artisan test --filter=<X>`;
  - **suíte inteira:** o mesmo, sem `--filter`. Os únicos que falham localmente, por ambiente, são
    `AutomacaoIntegridadeTest`, `BuscaSemDiferenciarMaiusculaTest` e `ImportarSqliteTest`;
  - **Pint:** `docker exec -w /var/www/html/.worktrees/guarda-bot meu-negocio-app vendor/bin/pint <paths>`;
  - **PHPStan:** `docker exec -w /var/www/html/.worktrees/guarda-bot meu-negocio-app vendor/bin/phpstan analyse --memory-limit=1G --no-progress`.
- **Commits:** `tipo(seguranca|guarda-bot): mensagem` em português, com o rodapé
  `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Regra 10 (repositório público): nada de
  segredo, IP, e-mail real ou URL de infraestrutura. Nunca `git stash` sem tag; nunca push sem o controller.
- **Régua de testes** (`.claude/rules/testes-por-feature.md`):
  - tenant-aware → teste de isolamento;
  - rota mutável → teste de 403;
  - regra de recusa → um teste por recusa;
  - JS de tela → clique real (fica com o navegador, na Task 9).

## Review Focus

1. **Usuário legítimo trancado por engano:**
   - Admin nunca é suspenso;
   - evento de observação nunca suspende;
   - modo `observar` nunca suspende.

   Testes nas Tasks 4 e 5.
2. **Laço de redirecionamento:** a tela de confirmação, o logout e a verificação de e-mail ficam fora de
   toda exigência de confirmação. Teste na Task 3.
3. **E-mail que vaza entre redes, ou enxurrada:** teste de isolamento e do teto na Task 2.
4. **Ação POST que some ao pedir confirmação:** a pessoa confirma, volta para a página anterior e reenvia.
   Teste na Task 3.
5. **Falha de envio de e-mail derrubando a ação:** teste na Task 2.

---

## Mapa de arquivos

| Arquivo | Responsabilidade |
|---|---|
| `app/Modules/Seguranca/Migrations/2026_12_20_100001_add_suspensao_to_usuarios_table.php` | colunas `suspenso_em`, `motivo_suspensao` |
| `app/Modules/Seguranca/Services/SuspensaoDeConta.php` | suspender e reativar |
| `app/Modules/Seguranca/Services/AvisosDeSeguranca.php` + `Enums/TipoAviso.php` + `Mail/AvisoDeSegurancaMailable.php` + `Views/emails/aviso.blade.php` | avisos por e-mail |
| `app/Modules/Seguranca/Services/ConfirmacaoDeIdentidade.php` + `Enums/ResultadoConfirmacao.php` + `Controllers/ConfirmacaoDeIdentidadeController.php` + `Requests/ConfirmarIdentidadeRequest.php` + `Views/confirmar-identidade.blade.php` + `Eventos/ConfirmacaoDeIdentidadeEstourada.php` | confirmação de identidade |
| `app/Modules/Seguranca/Listeners/ResponderAAutomacao.php` + `Services/RespostaDoApp.php` | política de resposta |
| `app/Modules/Seguranca/Controllers/SuspensaoController.php` | reativação |
| `app/Providers/SegurancaServiceProvider.php` (+ `bootstrap/providers.php`) | binding, listeners, gate |
| `app/Http/Middleware/VerificarSituacaoDaConta.php` (`verificar.conta`) | derruba suspenso/inativo; força confirmação exigida |
| `app/Http/Middleware/ConfirmarIdentidade.php` (`confirmar.identidade`) | confirmação nas rotas críticas |
| `config/seguranca.php` | `log_canal`, `confirmacao_identidade`, `avisos`, `volume` |

---

### Task 1: Suspensão de conta (modelo, serviço, queda por requisição, login)

**Files:**
- Create: a migration; `SuspensaoDeConta`; `VerificarSituacaoDaConta`; `tests/Feature/Seguranca/SuspensaoTest.php`.
- Modify:
  - `app/Modules/Usuario/Models/Usuario.php` (cast + `estaSuspenso()`);
  - `bootstrap/app.php` (alias `verificar.conta`);
  - `routes/web.php` (`verificar.conta` no grupo logado, logo depois de `auth.session`);
  - `app/Modules/Auth/Controllers/LoginController.php` (recusa do suspenso);
  - `app/Modules/Auth/Support/PendenciaDoisFatores.php` (suspenso não completa o 2FA);
  - `config/seguranca.php` (`log_canal => env('SEGURANCA_LOG_CANAL')`).

**Interfaces (Produces):**
- **Migration:** `suspenso_em` timestamp nullable e `motivo_suspensao` string(60) nullable. Ficam fora do
  `$fillable`.
- **`Usuario::estaSuspenso(): bool`** — `suspenso_em !== null`.
- **`SuspensaoDeConta::suspender(Usuario $usuario, string $motivo): bool`:**
  - devolve `false` se já estava suspenso (idempotente);
  - grava `suspenso_em`, `motivo_suspensao` e um `remember_token` novo (`Str::random(60)`), via `forceFill`;
  - se `config('session.driver') === 'database'`, apaga as linhas do usuário em `sessions`;
  - registra `activity()` com `event('suspensao')` e `withProperties(['motivo' => $motivo])`;
  - escreve um `warning` no canal `seguranca.log_canal` com `usuario_id` e `motivo`.
- **`SuspensaoDeConta::reativar(Usuario $usuario, Usuario $ator): void`** — limpa as duas colunas e registra
  `activity()` com `event('reativacao')` e `causedBy($ator)`.
- **`verificar.conta`:** com o usuário logado inativo (`! ativo`) ou suspenso:
  - faz logout, `invalidate()` e `regenerateToken()`;
  - para JSON, responde 401 com `{"message": …}`;
  - para os demais, redireciona para `login` com `withErrors(['email' => mensagem])`. A mensagem do suspenso
    é a genérica das Global Constraints; a do inativo é a atual, "Sua conta está desativada.".

  A Task 4 acrescenta a parte da confirmação exigida.

- [ ] **Step 1: testes que falham** (`SuspensaoTest`):
  - `test_suspender_marca_a_conta_e_gira_o_remember_token`;
  - `test_suspender_de_novo_nao_faz_nada`;
  - `test_suspensao_e_reativacao_entram_no_activity_log`;
  - `test_usuario_suspenso_cai_na_proxima_requisicao`: GET em `dashboard` redireciona para `login` e a
    pessoa vira guest;
  - `test_requisicao_json_de_suspenso_recebe_401`;
  - `test_usuario_desativado_com_sessao_aberta_tambem_cai`;
  - `test_login_de_suspenso_e_recusado_com_mensagem_generica`: afirma a mensagem e que ela não contém o
    motivo;
  - `test_suspenso_nao_completa_o_login_em_duas_etapas`;
  - `test_sessoes_no_banco_do_suspenso_sao_apagadas`: liga o driver `database` por config e insere uma linha
    em `sessions`.
- [ ] **Step 2:** rodar com `--filter=SuspensaoTest` e confirmar a falha.
- [ ] **Step 3:** implementar.
- [ ] **Step 4:** rodar `--filter='SuspensaoTest|LoginTest|DoisFatoresLoginTest'` e confirmar que passa.
- [ ] **Step 5:** Pint e commit `feat(seguranca): suspensao de conta com queda na proxima requisicao`.

### Task 2: Avisos de segurança por e-mail

**Files:**
- Create:
  - `Enums/TipoAviso.php`;
  - `Mail/AvisoDeSegurancaMailable.php`;
  - `Views/emails/aviso.blade.php` (markdown `x-mail::message`);
  - `Services/AvisosDeSeguranca.php`;
  - `tests/Feature/Seguranca/AvisosDeSegurancaTest.php`.
- Modify: `config/seguranca.php`, com `avisos => ['teto' => 10, 'janela_minutos' => 60]`.

**Interfaces (Produces):**
- **`enum TipoAviso: string`:** `UsuarioCriado`, `UsuarioSuspenso`, `UsuarioReativado`, `PermissaoAlterada`,
  `ExigenciaDoisFatoresAlterada`, `AutomacaoAlta`, `EmailAlterado`, `SenhaAlterada`,
  `DoisFatoresDesligado`, `Resumo`. Métodos `assunto(): string` e `texto(): string`, com textos genéricos em
  português.
- **`AvisosDeSeguranca::avisarAdminsDaRede(int $redeId, TipoAviso $tipo, array $detalhes = [], ?int $excetoUsuarioId = null): void`:**
  - destinatários: usuários da rede (`withoutGlobalScopes`, `rede_id`) com papel `Admin`, `ativo`, não
    suspensos e sem soft delete, menos `$excetoUsuarioId`;
  - teto por rede: chave do `RateLimiter` `avisos-seguranca:rede:{id}`.
- **`AvisosDeSeguranca::avisarUsuario(Usuario $usuario, TipoAviso $tipo, array $detalhes = [], ?string $emailExtra = null): void`:**
  - `$emailExtra` é o endereço antigo, no caso do `EmailAlterado`;
  - teto por usuário: chave `avisos-seguranca:usuario:{id}`.
- **Envio:**
  - os destinatários são calculados na hora; o envio é registrado com `app()->terminating(...)`;
  - cada `Mail::to(...)->send(...)` fica num `try/catch (\Throwable)`, com `Log::error` no canal de segurança
    levando só `tipo`, `rede_id` e a classe da exceção.
- **Teto:**
  - até `teto` avisos por janela, envia normalmente;
  - o aviso número `teto + 1` vira um único `TipoAviso::Resumo` ("muitos avisos; os próximos serão retidos
    até HH:MM; confira o sistema");
  - acima disso, não envia e registra um `info` no log.
- **`$detalhes` permitidos:**
  - `usuario` (nome da pessoa afetada, visível só para os Admins da própria rede);
  - `quando` (padrão: agora, no fuso `America/Sao_Paulo`);
  - `link` (padrão: `route('dashboard')`).

- [ ] **Step 1: testes que falham:**
  - `test_avisa_so_os_admins_ativos_da_mesma_rede` (isolamento: Admin de outra rede, Admin suspenso, Admin
    inativo e usuário comum não recebem);
  - `test_exceto_usuario_nao_recebe`;
  - `test_envio_acontece_depois_da_resposta`: nada é enviado antes de `app()->terminate()`; depois, os e-mails
    saem;
  - `test_teto_envia_um_resumo_e_retem_o_resto`: com `teto` 2 e 5 avisos, saem 2 normais e 1 resumo;
  - `test_falha_no_envio_nao_derruba_e_registra`;
  - `test_aviso_ao_usuario_vai_tambem_para_o_email_extra`;
  - `test_conteudo_e_generico_e_tem_link`.
- [ ] **Steps 2 a 4:** falha, implementação, passa.
- [ ] **Step 5:** commit `feat(seguranca): avisos de seguranca por e-mail com teto contra enxurrada`.

### Task 3: Confirmação de identidade

**Files:**
- Create:
  - `Services/ConfirmacaoDeIdentidade.php`;
  - `Enums/ResultadoConfirmacao.php` (`Confirmada|Recusada|Estourada`);
  - `Eventos/ConfirmacaoDeIdentidadeEstourada.php` (final readonly: `int $usuarioId`, `int $redeId`);
  - `Controllers/ConfirmacaoDeIdentidadeController.php`;
  - `Requests/ConfirmarIdentidadeRequest.php` (`valor`: required, string, max:64);
  - `Views/confirmar-identidade.blade.php`;
  - `app/Http/Middleware/ConfirmarIdentidade.php`;
  - `tests/Feature/Seguranca/ConfirmacaoDeIdentidadeTest.php`.
- Modify:
  - `config/seguranca.php`: `confirmacao_identidade => ['modo' => env('CONFIRMACAO_IDENTIDADE_MODO', 'ativo'), 'minutos' => (int) env('CONFIRMACAO_IDENTIDADE_MINUTOS', 15), 'tentativas' => 5, 'decaimento_segundos' => 600]`;
  - `bootstrap/app.php` (alias `confirmar.identidade`);
  - `routes/web.php`: `GET confirmar-identidade` → `identidade.confirmar` e `POST confirmar-identidade` →
    `identidade.confirmar.enviar` com `throttle:10,1,confirmar-identidade`, os dois no grupo logado, fora do
    `verificar.empresa`;
  - `phpunit.xml` (`CONFIRMACAO_IDENTIDADE_MODO=desligado`).

**Interfaces (Produces):**
- **Chaves de sessão:** `seguranca.identidade_confirmada_em` (timestamp), `seguranca.confirmacao_exigida`
  (bool) e `seguranca.identidade_destino` (URL).
- **`ConfirmacaoDeIdentidade::valida(Request $request): bool`** — a confirmação está dentro de `minutos`.
- **`ConfirmacaoDeIdentidade::exigir(Request $request): void`** e **`exigida(Request $request): bool`** — a
  Task 4 usa os dois.
- **`ConfirmacaoDeIdentidade::metodo(Usuario $usuario): string`** — `'codigo'` com 2FA ativo, senão `'senha'`.
- **`ConfirmacaoDeIdentidade::guardarDestino(Request $request): void`** — em GET guarda a URL atual; nos demais
  métodos, guarda `url()->previous()`.
- **`ConfirmacaoDeIdentidade::destino(Request $request): ?string`**.
- **`ConfirmacaoDeIdentidade::tentar(Request $request, Usuario $usuario, string $valor): ResultadoConfirmacao`:**
  - **por código:** `DoisFatoresService::verificarCodigo` ou `usarCodigoRecuperacao`;
  - **por senha:** `Hash::check`;
  - **limite:** `RateLimiter` com a chave `confirmacao-identidade:{usuarioId}`, `tentativas` por
    `decaimento_segundos`;
  - **sucesso:** grava `confirmada_em`, esquece `confirmacao_exigida`, limpa o limiter e registra
    `activity()` com `event('identidade_confirmada')`;
  - **erro:** `hit`, `warning` no log e `activity()` com `event('identidade_recusada')`. Ao estourar, dispara
    `ConfirmacaoDeIdentidadeEstourada` e devolve `Estourada`.
- **Controller:**
  - **`mostrar`:** a view recebe `metodo` e, para o Admin sem 2FA, o convite para ligar o 2FA, com link para
    `perfil.index` e `?aba=seguranca`;
  - **`confirmar`, resultado `Confirmada`:** redireciona para o destino ou para `dashboard`. Se o destino veio
    de um não-GET, flash "Identidade confirmada. Repita a ação.";
  - **`confirmar`, resultado `Recusada`:** `back()->withErrors(['valor' => 'Código ou senha inválidos.'])`;
  - **`confirmar`, resultado `Estourada`:** logout, `invalidate` e redireciona para `login` com "Não foi
    possível confirmar sua identidade. Entre novamente.".
- **`confirmar.identidade`:**
  - modo `desligado` ou confirmação válida: segue;
  - senão, chama `guardarDestino`;
  - JSON: 423 com `{"message": "Confirme sua identidade para continuar.", "confirmar_url": …}`;
  - demais: redireciona para `identidade.confirmar`.
- **View:**
  - usa `layouts.app`, um card no padrão Duralux e label ligado ao campo;
  - o campo tem `autocomplete="one-time-code"`, com `inputmode="numeric"` para código, ou
    `autocomplete="current-password"` para senha;
  - o foco inicial vai pelo atributo `autofocus`, sem script.

- [ ] **Step 1: testes que falham.** Cada teste liga o modo com `config(['seguranca.confirmacao_identidade.modo' => 'ativo'])`
  e usa uma rota de teste protegida, GET e POST:
  - `test_rota_critica_sem_confirmacao_leva_para_a_tela`;
  - `test_json_recebe_423_com_o_endereco_da_confirmacao`;
  - `test_confirma_com_senha_e_volta_para_onde_ia`;
  - `test_confirma_com_codigo_do_app`;
  - `test_confirma_com_codigo_de_recuperacao`;
  - `test_senha_errada_e_recusada`;
  - `test_codigo_errado_e_recusado`;
  - `test_janela_vencida_pede_de_novo` (`travel(16)->minutes()`);
  - `test_estourar_as_tentativas_encerra_a_sessao_e_dispara_o_evento`;
  - `test_acao_post_volta_para_a_pagina_anterior_com_aviso_para_repetir`;
  - `test_modo_desligado_nao_pede`;
  - `test_tela_de_confirmacao_nao_exige_confirmacao` (sem laço);
  - `test_admin_sem_2fa_ve_o_convite`.
- [ ] **Steps 2 a 4:** falha, implementação, passa.
- [ ] **Step 5:** commit `feat(seguranca): confirmacao de identidade com janela e limite de tentativas`.

### Task 4: Política de resposta (listener, Admin × comum, resposta do app ao pacote)

**Files:**
- Create:
  - `Listeners/ResponderAAutomacao.php`;
  - `Services/RespostaDoApp.php`;
  - `app/Providers/SegurancaServiceProvider.php`;
  - `tests/Feature/Seguranca/PoliticaDeRespostaTest.php`.
- Modify:
  - `bootstrap/providers.php`;
  - `app/Http/Middleware/VerificarSituacaoDaConta.php`: com `exigida` e não `valida`, redireciona para
    `identidade.confirmar` (JSON: 423). As rotas `identidade.*`, `logout` e `verificacao.*` ficam livres.

**Interfaces (Produces):**
- **`ResponderAAutomacao::aoDetectar(AutomacaoSuspeita $evento): void`:**
  - registra sempre no canal de segurança: nível, motivos, `usuario_id`, rota e `observacao`;
  - só age quando **todas** estas condições valem:
    - o evento não é de observação;
    - `Modo::de('area_logada.modo') === Modo::Ativo`;
    - o nível é Alto;
    - `usuarioId !== null`;
  - carrega o usuário com `withoutGlobalScopes`;
  - **Admin:** chama `ConfirmacaoDeIdentidade::exigir(request())` só se `$evento->contexto->sessao` for o
    hash da sessão atual (calculado como `Contexto::de(request())->sessao`). Avisa `AutomacaoAlta` aos Admins
    da rede, sem duplicar, com `Cache::add("seguranca:aviso-alto:{id}", 1, 3600)`;
  - **comum:** se `SuspensaoDeConta::suspender($u, 'automacao')` devolver `true`, avisa `UsuarioSuspenso` aos
    Admins da rede, com `detalhes` contendo o nome e um link para `usuarios.edit`.
- **`ResponderAAutomacao::aoEstourarConfirmacao(ConfirmacaoDeIdentidadeEstourada $evento): void`** — mesma
  regra de Admin × comum, condicionada ao modo `area_logada` em `ativo`.
- **`ResponderAAutomacao::registrar(object $evento): void`** — para `VolumeExcedido`, `VerificacaoExigida` e
  `RequisicaoRecusada`: só log.
- **`RespostaDoApp implements RespostaADecisao`:**
  - `ExigirVerificacao` com confirmação válida: `null`;
  - `ExigirVerificacao` sem confirmação válida: chama `guardarDestino`, responde 423 JSON ou redireciona para
    `identidade.confirmar`;
  - `Recusar` e `Permitir`: `null`, e o pacote usa a resposta padrão.
- **`SegurancaServiceProvider`:**
  - em `register`, liga `RespostaADecisao` a `RespostaDoApp`;
  - em `boot`, faz o `Event::listen` dos cinco eventos e define o `Gate::define('reativar-usuario', …)` da
    Task 5. Pode já nascer aqui, sem uso.

- [ ] **Step 1: testes que falham.** Disparam os eventos do pacote com `event(new AutomacaoSuspeita(...))`
  dentro de uma requisição do usuário, ou pelas rotas reais com `GUARDA_BOT_AREA_LOGADA_MODO=ativo` e um UA
  de robô:
  - `test_evento_de_observacao_so_registra`;
  - `test_modo_observar_nunca_suspende`;
  - `test_alto_em_usuario_comum_suspende_e_avisa_os_admins_da_rede`;
  - `test_alto_em_admin_nao_suspende_exige_confirmacao_e_avisa`;
  - `test_admin_confirmado_volta_a_navegar`;
  - `test_medio_nao_suspende`;
  - `test_evento_sem_usuario_nao_faz_nada`;
  - `test_segundo_evento_alto_nao_duplica_o_aviso`;
  - `test_aviso_nao_cruza_rede`;
  - `test_estourar_a_confirmacao_suspende_o_usuario_comum`;
  - `test_resposta_do_app_pede_confirmacao_em_json_e_em_tela`;
  - `test_resposta_do_app_deixa_passar_quem_ja_confirmou`;
  - `test_ponta_a_ponta_robo_na_area_logada_em_modo_ativo` (rota real `clientes.index` com
    `guarda-bot.sessao`; usuário comum com `User-Agent: curl/8.5.0`; resultado: suspenso).
- [ ] **Steps 2 a 4:** falha, implementação, passa.
- [ ] **Step 5:** commit `feat(seguranca): resposta em degraus aos eventos do GuardaBot`.

### Task 4b: Trilha de auditoria e canal `seguranca` (seção 8.10, agora que o #43 está na `main`)

**Contexto:** a `main` trouxe o módulo `Auditoria`:
- o model `Atividade`, imutável, com `rede_id` resolvido pelo subject e pelo causer;
- as categorias por `log_name` (`acessos`, `alteracoes`, `exportacoes`);
- o enum `DescricaoAtividade` com `categoria()` exaustivo;
- o `Narrador` com `FrasesManuais::narrar` exaustivo;
- os pontos de atenção (`TipoPontoDeAtencao` + `AuditoriaService`), que aparecem na tela `auditoria.index`, o "relatório do dia";
- o canal de log `seguranca` (`LOG_SEGURANCA_CANAIS`), com o padrão `['evento' => 'x.y', ...]` e hash no lugar de PII.

As Tasks 1, 3 e 4 gravaram `activity()` sem `log_name`, com `->event(...)`. Na `main`, isso não ganha categoria nem frase.

**Files:**
- Modify:
  - `app/Modules/Auditoria/Enums/DescricaoAtividade.php`: cases novos, todos na categoria `Acessos`:
    - `ContaSuspensa`;
    - `ContaReativada`;
    - `EntradaDeContaSuspensa` (o login recusado do suspenso);
    - `IdentidadeConfirmada`;
    - `IdentidadeRecusada`;
    - `AutomacaoDetectada`.

    O valor de cada um é a frase curta, no estilo dos existentes.
  - `app/Modules/Auditoria/Narrador/FrasesManuais.php`: um ramo por case, mais `Narrador::pessoa()` se for preciso. As linhas da suspensão e da automação são do sistema (`TipoAtor::Sistema`); a tentativa de entrada do suspenso segue o padrão `NaoIdentificado` das tentativas. Mostrar `nivel` e os nomes dos motivos (traduzidos, sem dado bruto) em `Mudanca`.
  - `app/Modules/Auditoria/Enums/TipoPontoDeAtencao.php`: o case `Automacao`, com `label`, `cor` `danger`, `icone` e `restringir`. Ele filtra `log_name='acessos'` e `description` em `AutomacaoDetectada` e `ContaSuspensa`.
  - **`SuspensaoDeConta`, `ConfirmacaoDeIdentidade` e `ResponderAAutomacao`** passam a gravar:
    - o formato: `activity('acessos')->performedOn($usuario)->causedBy(...|causedByAnonymous())->withProperties([...])->log(DescricaoAtividade::X->value)`;
    - o `causedBy`: o próprio usuário na confirmação e o Admin na reativação; sem causer, a linha é do sistema;
    - as `properties`: `motivo` na suspensão, `nivel` e `motivos` (só os nomes) na automação.
  - **`LoginController`:** a recusa do suspenso grava `RegistroDeAcessos::tentativa($u, DescricaoAtividade::EntradaDeContaSuspensa)`, como já é feito para a `ContaInativa`.
  - **`ResponderAAutomacao`:**
    - `AutomacaoSuspeita` **não marcado como observação**, com `usuarioId` e nível médio ou alto, vira uma linha `AutomacaoDetectada` com o usuário como subject;
    - evento de observação vai **só** para o log `seguranca` (Ruling 7).
  - **`Usuario` ou `CamposForaDaTrilha`:** `suspenso_em` e `motivo_suspensao` ficam fora do diff automático do `RegistraAtividade`. A linha manual já conta a história, e a coluna técnica duplicaria a linha.
  - **`config/seguranca.php`:** `log_canal => env('SEGURANCA_LOG_CANAL', 'seguranca')`.
  - **Logs do módulo:** passam a usar a chave `evento` com notação de ponto (`seguranca.suspensao`, `seguranca.identidade_recusada`, `seguranca.automacao`...).
  - **`SegurancaServiceProvider::boot`:** se `config('guarda-bot.log_canal')` for nulo, aponta para o `config('seguranca.log_canal')`. Assim os vereditos do pacote também caem no canal `seguranca`, sem variável nova em produção.
- Create: `tests/Feature/Seguranca/TrilhaDeSegurancaTest.php`.

- [ ] **Step 1: testes que falham:**
  - `test_suspensao_grava_linha_de_acesso_da_rede_com_motivo`: confere `log_name`, `description`, `rede_id` e a frase narrada;
  - `test_reativacao_grava_linha_com_o_admin_como_autor`;
  - `test_confirmacao_e_recusa_gravam_linhas`;
  - `test_login_de_suspenso_grava_tentativa`;
  - `test_automacao_ativa_grava_linha_e_vira_ponto_de_atencao` (via `AuditoriaService::resumoDoDia`);
  - `test_automacao_em_observacao_nao_grava_linha`;
  - `test_linha_de_uma_rede_nao_aparece_na_outra`;
  - `test_colunas_de_suspensao_nao_duplicam_no_diff_automatico`;
  - `test_vereditos_do_pacote_usam_o_canal_seguranca_por_padrao`.
- [ ] **Steps 2 a 4:** falha, implementação, passa. Rodar também `--filter='Auditoria|Seguranca|Narrador'`.
- [ ] **Step 5:** commit `feat(seguranca): eventos de seguranca na trilha de auditoria e no canal seguranca`.

**Ajustes nas tarefas seguintes:**
- **Task 7:** `auditoria.exportar` e `auditoria.pdf` também recebem `confirmar.identidade` e `guarda-bot.volume:exportacoes,…`.
- **Task 8:** documenta a trilha.

### Task 5: Reativação pela gestão de usuários

**Files:**
- Create:
  - `Controllers/SuspensaoController.php`;
  - `tests/Feature/Seguranca/ReativacaoTest.php`.
- Modify:
  - `routes/web.php`: `POST usuarios/{usuario}/reativar` → `usuarios.reativar`, dentro do grupo com
    `verificar.empresa`, com middleware `confirmar.identidade`;
  - `app/Modules/Usuario/Views/index.blade.php`: badge "Suspenso" (`bg-soft-danger`) quando `estaSuspenso()`;
  - `app/Modules/Usuario/Views/edit.blade.php`: alerta "Conta suspensa por segurança em {data}." mais o
    formulário de reativação, com `data-confirm`, só `@can('reativar-usuario', $usuario)`;
  - `SegurancaServiceProvider`: o gate `reativar-usuario` — ator com papel `Admin`, mesma `rede_id`, e ator
    diferente do alvo.

**Interfaces:** `SuspensaoController::reativar(Usuario $usuario): RedirectResponse`:
- `authorize('reativar-usuario', $usuario)`;
- se a conta não está suspensa: `back()` com info;
- `SuspensaoDeConta::reativar($usuario, auth()->user())`;
- aviso `UsuarioReativado` aos Admins da rede, menos o ator;
- `back()` com "Conta reativada.".

- [ ] **Step 1: testes que falham:**
  - `test_admin_reativa_usuario_suspenso`;
  - `test_nao_admin_recebe_403`;
  - `test_usuario_de_outra_rede_404`;
  - `test_reativacao_avisa_os_outros_admins`;
  - `test_lista_mostra_suspenso`;
  - `test_edicao_mostra_o_alerta_e_o_botao_so_para_admin`;
  - `test_reativar_conta_nao_suspensa_nao_faz_nada`.
- [ ] **Steps 2 a 4:** falha, implementação, passa.
- [ ] **Step 5:** commit `feat(seguranca): admin reativa conta suspensa pela gestao de usuarios`.

### Task 6: Avisos nos fluxos existentes

**Files:**
- Modify (uma chamada a `AvisosDeSeguranca` em cada; nada além disso):
  - `UsuarioService::criar` → `UsuarioCriado` aos Admins (menos o criador). Só quando há usuário
    autenticado, nunca no registro.
  - `UsuarioService::atualizar` → `PermissaoAlterada`, quando os papéis mudam.
  - `PerfilAcessoService` → `PermissaoAlterada`, quando as permissões de um perfil mudam.
  - `DoisFatoresService::definirExigencia` → `ExigenciaDoisFatoresAlterada` aos Admins (menos o ator).
  - `DoisFatoresService::desativar` → `DoisFatoresDesligado` ao próprio usuário.
  - `PerfilController::atualizar` → `EmailAlterado` ao novo e-mail e ao antigo, quando o e-mail muda.
  - `PerfilController::atualizarSenha` → `SenhaAlterada`.
  - `RedefinirSenhaController::reset` → `SenhaAlterada`.
- Create: `tests/Feature/Seguranca/AvisosNosFluxosTest.php`.

- [ ] **Step 1: testes que falham:** um por gatilho, com `Mail::fake()`, pela rota HTTP real. Cada teste
  afirma quem recebe e quem não recebe. Mais `test_registro_de_conta_nova_nao_avisa_ninguem`.
- [ ] **Steps 2 a 4:** falha, implementação, passa. Rodar também os testes existentes de Usuario, PerfilAcesso,
  Auth e Usuario/DoisFatores.
- [ ] **Step 5:** commit `feat(seguranca): avisos nos fluxos de usuarios, permissoes, 2FA, e-mail e senha`.

### Task 7: GuardaBot nas rotas e telas sensíveis

**Files:**
- Modify:
  - `config/seguranca.php`: `volume => ['clientes' => env('SEGURANCA_VOLUME_CLIENTES', '150,500,600'), 'exportacoes' => env('SEGURANCA_VOLUME_EXPORTACOES', '10,30,3600'), 'usuarios' => env('SEGURANCA_VOLUME_USUARIOS', '60,200,600')]`.
  - `routes/web.php`:
    - **clientes** (resource, `clientes.buscar`, `clientes.carteira` e `.analisar`):
      `['guarda-bot.sessao', 'guarda-bot.volume:clientes,'.config('seguranca.volume.clientes')]`;
    - **exportações** (`contas.exportar` e `contas.exportacoes.baixar`): `confirmar.identidade`,
      `guarda-bot.sessao` e `guarda-bot.volume:exportacoes,…`;
    - **usuários:**
      - `middlewareFor(['index', 'edit'], 'guarda-bot.volume:usuarios,…')`;
      - `middlewareFor(['create', 'store', 'edit', 'update', 'destroy'], 'confirmar.identidade')`;
      - `confirmar.identidade` também em `usuarios.redefinir-2fa`;
    - **perfis de acesso:** `middlewareFor(['create', 'store', 'edit', 'update', 'destroy'], 'confirmar.identidade')`;
    - **perfil e rede:** `confirmar.identidade` em `perfil.atualizar`, `perfil.senha` e `rede.exigir-2fa`.
  - `resources/views/layouts/app.blade.php`: `<x-guarda-bot::sinais />` antes do `mn-admin.js`. O
    `initAjaxSearch` envia o cabeçalho `window.GuardaBot.cabecalho` com `window.GuardaBot.carga()` quando o
    objeto existe.
  - `app/Modules/Cliente/Views/carteira.blade.php`:
    - o `fetch` do analisar envia o mesmo cabeçalho;
    - uma resposta 423 leva a `confirmar_url`.
  - `phpunit.xml`: `GUARDA_BOT_SINAIS_MODO=desligado`, `GUARDA_BOT_VOLUME_MODO=desligado` e
    `GUARDA_BOT_AREA_LOGADA_MODO=desligado`.
- Create: `tests/Feature/Seguranca/RotasProtegidasTest.php`.
- Também (decidido depois do merge do #43):
  - `auditoria.exportar` e `auditoria.pdf` recebem `confirmar.identidade` e `guarda-bot.volume:exportacoes,…`;
  - toda chamada AJAX do app (`initAjaxSearch`, carteira, `resources/js/calendar.js`) trata o 423 indo para `confirmar_url`.

- [ ] **Step 1: testes que falham.**
  - Uma tabela de rota → middlewares esperados, conferida por `Route::getRoutes()->getByName($nome)->gatherMiddleware()`:
    - `test_rotas_de_clientes_tem_sessao_e_volume`;
    - `test_exportacoes_pedem_confirmacao_e_contam_volume`;
    - `test_acoes_criticas_pedem_confirmacao`.
  - Comportamento:
    - `test_tela_logada_carrega_o_script_dos_sinais` (sinais em `observar`);
    - `test_volume_ativo_avisa_o_admin_no_limite_duro` (ponta a ponta com limites pequenos por config).
- [ ] **Steps 2 a 4:** falha, implementação, passa. Depois, a suíte inteira do app, por causa do `phpunit.xml`
  e das rotas.
- [ ] **Step 5:** commit `feat(seguranca): guarda-bot nas rotas e telas sensiveis`.

### Task 8: Documentação

**Files:**
- Create:
  - `docs/ADR/0028-resposta-em-degraus-e-confirmacao-de-identidade.md` (contexto, decisão, alternativas e
    consequências, a partir da spec e das decisões desta fase, incluindo o que ficou para depois do #43);
  - `.claude/rules/modulos/seguranca.md` (com `paths:` do módulo e gotchas).
- Modify:
  - `docs/ADR/README.md` (índice);
  - `CLAUDE.md`: módulo Seguranca na lista de completos, colunas novas e o bullet do GuardaBot ("o app ouve os
    eventos"). Edição mínima e local, sem acento, como o arquivo;
  - `.claude/rules/modulos/guarda-bot.md` (fase B feita);
  - `.env.example`: `SEGURANCA_LOG_CANAL`, `CONFIRMACAO_IDENTIDADE_MODO`, `CONFIRMACAO_IDENTIDADE_MINUTOS` e
    os três `SEGURANCA_VOLUME_*`, comentados;
  - `packages/guarda-bot/README.md` (o roteiro marca a fase B como feita no app de exemplo).
- [ ] Rodar `bash bin/sync-devkit.sh --check` e commitar o `devkit/`, se o hook o alterar.
- [ ] Commit `docs(seguranca): ADR da resposta em degraus e regras do modulo`.

### Task 9: Validação e PR (controller)

- **Porta de qualidade:**
  - suíte do app em SQLite, com as três exceções de ambiente conhecidas;
  - suíte do pacote;
  - Pint, PHPStan e devkit.
- **Navegador logado em `localhost:8082`,** com os modos em `ativo` só no ambiente local, por variável no
  container:
  - **fluxos humanos:** navegação, busca de clientes, exportação com confirmação de identidade (senha) e
    preenchimento automático, sem falso positivo;
  - **robô na área logada:** o usuário comum é suspenso, cai na requisição seguinte e o Admin vê "Suspenso" e
    reativa;
  - **console:** sem erro de CSP.
- **PR:** push da branch e PR contra a `main`, deixando claro que depende do #45 e que a B2 espera o #43.
  **Sem merge.**
