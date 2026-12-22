# Computador autorizado — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Item opcional em Segurança › Configurações que só deixa a equipe usar o sistema nos navegadores que um Admin aprovou (o Admin aprova o próprio pelo e-mail), com pedido, sino, tela Computadores e prazo que, mudado, cancela todas as autorizações.

**Architecture:** Um cookie `mn_computador` (token aleatório; no banco só o SHA-256) identifica o navegador; a tabela `autorizacoes_computador` liga pessoa + navegador + situação + validade. Uma barreira (`exigir.computador.autorizado`) no grupo autenticado manda quem não tem autorização válida à tela de pedido. Toda regra mora no service `ComputadorAutorizado`; telas, item do catálogo, e-mails e comando só chamam o service.

**Tech Stack:** Laravel 13, PHP 8.3, Postgres, Blade + Duralux (Bootstrap 5, Feather), SweetAlert 9.7.1, Vite (entradas JS), PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-22-computador-autorizado-design.md`

## Global Constraints

- Comandos no container **deste worktree**: `docker exec meu-negocio-paralelo-app <cmd>` (o `meu-negocio-app` monta o checkout principal, não este). App em `http://localhost:8081`.
- `declare(strict_types=1)`; Pint (`vendor/bin/pint`); PHPStan `composer phpstan` (512M).
- Models sem `HasFactory`: `XxxFactory::new()->create([...])`; testes com `CriaTenant` + `DoisFatores` + `RefreshDatabase`.
- CSP com nonce: nenhum `<script>` inline sem `@nonce`, nenhum `on*=`; SweetAlert: `result.value`.
- Política de segurança fora do `$fillable` (`forceFill`).
- Datas gravadas em UTC; exibidas em `config('auditoria.fuso')` (America/Sao_Paulo).
- Token/hash do crachá **nunca** em log, trilha, tela ou e-mail.
- Voltar/Sair/ações secundárias = botões (`btn btn-light`), nunca link de texto.
- Textos visíveis em português com acento; código e identificadores sem acento.
- Rota POST pública nova leva `guarda-bot` (o `IntegracaoTest` do pacote confere).
- Commits `tipo(seguranca): mensagem` com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. **Um navegador, duas pessoas:** Maria aprovada; Ana entra no mesmo navegador → Ana é barrada (o crachá é do navegador, a autorização é da pessoa). Teste na Task 3.
2. **Pedir sem crachá** (primeira visita, cookie apagado entre a tela e o clique): o POST cria o crachá e grava o pedido com o hash dele. Teste na Task 4.
3. **Duplo clique em "Pedir autorização"**: continua uma linha viva por pessoa + navegador. Teste na Task 2.
4. **Pessoa desativada/excluída com pedido pendente**: a lista e o sino não quebram e não a mostram. Teste na Task 6.
5. **Rede trancada** (único Admin sem e-mail): o comando de suporte e a chave `COMPUTADOR_AUTORIZADO_MODO=desligado` liberam. Testes nas Tasks 3 e 8.

---

### Task 1: Dados (migrations, model, enums, factory)

**Files:**
- Create: `app/Modules/Tenant/Migrations/2026_12_22_100001_add_computador_autorizado_to_redes_table.php`
- Create: `app/Modules/Seguranca/Migrations/2026_12_22_100002_create_autorizacoes_computador_table.php`
- Create: `app/Modules/Seguranca/Models/AutorizacaoDeComputador.php`
- Create: `app/Modules/Seguranca/Enums/{SituacaoDaAutorizacao,FormaDeAprovacao,MotivoDoEncerramento}.php`
- Create: `database/factories/AutorizacaoDeComputadorFactory.php`
- Modify: `app/Modules/Tenant/Models/Rede.php` (docblock, `$attributes`, `casts`)
- Modify: `tests/Feature/_FactoriesSmokeTest.php`

**Interfaces:**
- Produces: colunas `redes.computador_autorizado` (bool, false) e `redes.computador_autorizado_meses` (smallint, 3); tabela da spec 8.2 (nomes exatos de lá); `SituacaoDaAutorizacao::{Pendente,Aprovada,Recusada,Encerrada}` (`'pendente'`…); `FormaDeAprovacao::{Admin,Email,AoConfigurar}` (`'admin'`,`'email'`,`'ao_configurar'`); `MotivoDoEncerramento::{Revogada,PrazoAlterado,Substituida}` (`'revogada'`,`'prazo_alterado'`,`'substituida'`), cada enum com `rotulo(): string`.
- Model `AutorizacaoDeComputador extends BaseModel` (rede scope), casts dos enums e datas, relações `usuario()`, `decididaPor()`, `encerradaPor()`; `scopeVivas` (pendente|aprovada); `estaValida(): bool` (aprovada e `expira_em` futuro); `$fillable` sem `rede_id`/`situacao`/hashes (gravação pelo service com `forceFill`). Sem `RegistraAtividade` (a trilha é manual, Task 2).

- [ ] **Step 1:** Escrever no `_FactoriesSmokeTest` o caso `AutorizacaoDeComputadorFactory::new()->create()` gera linha pendente com `computador_hash` de 64 caracteres e `rede_id` do usuário.
- [ ] **Step 2:** Rodar `docker exec meu-negocio-paralelo-app php artisan test --filter=_FactoriesSmokeTest` → FAIL (classe não existe).
- [ ] **Step 3:** Criar migrations (índices `(rede_id, situacao)` e `(usuario_id, computador_hash)`, FKs `usuarios` com `nullOnDelete` nos `*_por_id`, `down()` reversível), enums, model, factory; Rede: `@property`, `$attributes` (`computador_autorizado` false, `computador_autorizado_meses` 3), casts `boolean`/`integer`.
- [ ] **Step 4:** Rodar o smoke + `php artisan migrate:rollback --step=2 --database=pgsql` e `migrate` no banco de testes (ou o teste de migrations reversíveis do repo, se existir) → PASS.
- [ ] **Step 5:** Commit `feat(seguranca): guarda as autorizacoes de computador por pessoa e navegador`.

### Task 2: A regra (service, crachá, rótulo do navegador, trilha)

**Files:**
- Create: `app/Modules/Seguranca/Services/ComputadorAutorizado.php`
- Create: `app/Modules/Seguranca/Support/RotuloDoNavegador.php`
- Modify: `app/Modules/Auditoria/Enums/DescricaoAtividade.php`, `app/Modules/Auditoria/Narrador/FrasesManuais.php`
- Modify: `config/seguranca.php` (bloco `computador_autorizado`)
- Test: `tests/Feature/Seguranca/ComputadorAutorizadoRegraTest.php`, `tests/Unit/Seguranca/RotuloDoNavegadorTest.php`

**Interfaces:**
- Produces (`ComputadorAutorizado`):
  - `const COOKIE = 'mn_computador'`; `exigido(Usuario $u): bool` (rede com o item ligado **e** `config('seguranca.computador_autorizado.modo')` ≠ `desligado`, normalizado; desconhecido = ativo);
  - `token(Request $r): ?string` (lê o cookie); `garantirToken(Request $r): string` (lê ou gera 40 chars e enfileira `Cookie::queue` com 400 dias, `httpOnly`, `sameSite lax`, `secure` = `$r->isSecure()`); `hash(string $token): string` (sha256);
  - `autorizacaoValida(Usuario $u, Request $r): ?AutorizacaoDeComputador`; `ultima(Usuario $u, Request $r): ?AutorizacaoDeComputador` (a mais recente da pessoa + navegador, qualquer situação — a tela de pedido escolhe o estado por ela);
  - `pedir(Usuario $u, Request $r, ?string $nome): AutorizacaoDeComputador` (transação + `lockForUpdate` nas vivas da pessoa; pendente/recusada/encerrada anterior do mesmo navegador → nova pendente, a antiga pendente vira `encerrada/substituida`; mais de 3 pendentes vivas da pessoa → encerra a mais antiga; grava `navegador` por `RotuloDoNavegador::de($r->userAgent())`; trilha `PediuAutorizacaoDeComputador`); **não** envia e-mail (Task 4 faz);
  - `aprovar(AutorizacaoDeComputador $a, Usuario $admin): void` (recusa com `NegocioException` se não pendente, se a pessoa é Admin do sistema, se rede diferente; `forma = admin`); `aprovarPorEmail(AutorizacaoDeComputador $a): void` (`forma = email`, `decidida_por_id` nulo); `recusar(...)`, `revogar(AutorizacaoDeComputador $a, Usuario $admin, Request $r): void` (recusa se não aprovada ou se é o navegador em uso do próprio admin);
  - `autorizarNavegadorDoAdmin(Usuario $admin, Request $r): AutorizacaoDeComputador` (`forma = ao_configurar`, já aprovada);
  - `encerrarTodasPorPrazo(Rede $rede): int` (um UPDATE nas aprovadas → `encerrada/prazo_alterado`; devolve quantas);
  - `vencimento(CarbonInterface $aprovadaEm, int $meses): CarbonImmutable` = 00:00 (fuso `auditoria.fuso`) do dia seguinte a `aprovadaEm + meses`, devolvido em UTC;
  - `validasDaRede(Rede $rede): int`.
- `RotuloDoNavegador::de(?string $userAgent): string` → "Chrome no Windows", "Safari no iPhone", "Navegador desconhecido"… (Edge antes de Chrome; Chrome antes de Safari; iPhone/iPad/Android antes de macOS/Linux).
- `DescricaoAtividade` novos (categoria Acessos): `PediuAutorizacaoDeComputador = 'Pediu autorização de computador'`, `AutorizouComputador = 'Autorizou um computador'`, `RecusouComputador = 'Recusou um computador'`, `RevogouComputador = 'Revogou um computador'`, `RedePassouAExigirComputadorAutorizado = 'Rede passou a exigir computador autorizado'`, `RedeDeixouDeExigirComputadorAutorizado = 'Rede deixou de exigir computador autorizado'`, `PrazoDoComputadorAutorizadoAlterado = 'Mudou o prazo do computador autorizado'`. Propriedades só: `nome`, `navegador`, `forma`, `vale_ate`, `meses`, `de`, `para`, `canceladas` — `performedOn` = a autorização (ou a rede), `causedBy` = quem fez (nulo no e-mail → `causedBy` o próprio Admin dono).

- [ ] **Step 1: Testes da regra** (`ComputadorAutorizadoRegraTest`), cada um com asserts:
  - `test_vencimento_cai_na_virada_do_dia_em_sao_paulo`: aprovada 2026-12-22 15:00 UTC (12:00 em SP), 3 meses → último dia inteiro 22/03/2027 → `expira_em` = 2027-03-23 03:00:00 UTC (00:00 em SP).
  - `test_pedir_duas_vezes_mantem_uma_linha_viva` (Review Focus 3): duas chamadas → `vivas()->count() === 1`.
  - `test_quarto_pedido_encerra_o_mais_antigo`: 4 navegadores → 3 pendentes vivas.
  - `test_token_nunca_vai_ao_banco_em_claro`: o token gerado não aparece em nenhuma coluna; `computador_hash === hash('sha256', $token)`.
  - `test_aprovar_recusa_o_que_nao_esta_pendente`, `test_aprovar_recusa_pedido_de_admin`, `test_aprovar_recusa_outra_rede`, `test_revogar_recusa_o_navegador_em_uso_do_proprio_admin`, `test_revogar_recusa_o_que_nao_esta_aprovado`.
  - `test_encerrar_por_prazo_encerra_todas_as_aprovadas_da_rede_e_so_dela`: rede B intacta.
  - `test_modo_desligado_no_ambiente_dispensa_a_exigencia` e `test_modo_desconhecido_vale_ativo`.
  - `test_trilha_nao_guarda_token_nem_hash`.
- [ ] **Step 2:** Testes unitários do `RotuloDoNavegador` (6 UAs reais + vazio).
- [ ] **Step 3:** Rodar `--filter='ComputadorAutorizadoRegraTest|RotuloDoNavegadorTest'` → FAIL.
- [ ] **Step 4:** Implementar service, rótulo, casos de `DescricaoAtividade` (+ `categoria()`), frases do Narrador (`"{$quem} pediu autorização para um computador"`, `"{$quem} autorizou o computador de '{$alvo}'"`, `"{$quem} recusou…"`, `"{$quem} revogou…"`, `"{$quem} ligou/desligou a exigência de computador autorizado"`, `"{$quem} mudou o prazo do computador autorizado"` com De/Para/Canceladas) e `config('seguranca.computador_autorizado')` = `['modo' => env('COMPUTADOR_AUTORIZADO_MODO', 'ativo'), 'teto_emails_por_hora' => 20, 'max_pendentes' => 3]`; `phpunit.xml` `COMPUTADOR_AUTORIZADO_MODO=ativo`; `.env.example` documentado.
- [ ] **Step 5:** Rodar os filtros → PASS; rodar `--filter=Narrador` (frases) → PASS.
- [ ] **Step 6:** Commit `feat(seguranca): regra do computador autorizado`.

### Task 3: Barreira `exigir.computador.autorizado`

**Files:**
- Create: `app/Http/Middleware/ExigirComputadorAutorizado.php`
- Modify: `bootstrap/app.php` (alias), `routes/web.php` (grupo autenticado: `… 'verificar.rede', 'exigir.computador.autorizado', 'exigir.troca.senha', 'exigir.2fa'`; grupo novo da tela de pedido, ver Task 4), `public/js/mn-admin.js` (`pedirConfirmacaoSeNecessario`: 403 com `X-Computador-Autorizado: 1` → `computador_url` da mesma origem, senão recarrega; atualizar o cabeçalho de comentário)
- Test: `tests/Feature/Seguranca/BarreiraDoComputadorTest.php`

**Interfaces:**
- Consumes: `ComputadorAutorizado::exigido`, `autorizacaoValida`.
- Produces: `ExigirComputadorAutorizado::CABECALHO = 'X-Computador-Autorizado'`, `MENSAGEM = 'Este computador ainda não foi liberado para você. Peça a autorização para continuar.'`; JSON 403 `{message, computador_autorizado: true, computador_url}`; página → `setIntendedUrl` (GET) + redirect `computador.autorizacao`; libera `identidade.*`.

- [ ] **Step 1: Testes** (`BarreiraDoComputadorTest`): item desligado passa; sem cookie → redirect `computador.autorizacao`; cookie sem autorização → redirect; aprovada passa; vencida (`travelTo` virada) → redirect; revogada → redirect; **`test_crachá_de_outra_pessoa_nao_vale`** (Review Focus 1); JSON → 403 + cabeçalho `X-Computador-Autorizado: 1`; GET guarda `url.intended`; `identidade.confirmar` passa; Admin também é barrado; **sem laço** com troca de senha obrigatória (rede com pedido de troca + item ligado → primeiro a tela de pedido; aprovado, a de troca); `COMPUTADOR_AUTORIZADO_MODO=desligado` passa com o item ligado (Review Focus 5).
- [ ] **Step 2:** Rodar `--filter=BarreiraDoComputadorTest` → FAIL.
- [ ] **Step 3:** Implementar o middleware (molde: `ExigirTrocaDeSenha`), alias e ordem nas rotas; `mn-admin.js`.
- [ ] **Step 4:** Rodar o filtro + `--filter='Seguranca|Auth'` → PASS (nenhuma barreira existente quebrou).
- [ ] **Step 5:** Commit `feat(seguranca): barra quem entra por computador nao autorizado`.

### Task 4: Tela de pedido + e-mails

**Files:**
- Create: `app/Modules/Seguranca/Controllers/AutorizacaoDoComputadorController.php` (`mostrar`, `pedir`, `situacao`, `reenviar`)
- Create: `app/Modules/Seguranca/Requests/PedirAutorizacaoDeComputadorRequest.php` (`nome`: `nullable|string|max:40`, aparado e `Str::squish`)
- Create: `app/Modules/Seguranca/Views/computador-autorizacao.blade.php` (`layouts.auth`, `@section('sem-voltar-ao-site')`)
- Create: `resources/js/computador-autorizacao.js` (+ entrada no `vite.config.js`)
- Create: `app/Modules/Seguranca/Mail/{PedidoDeComputadorMailable,ConfirmarComputadorMailable}.php` + views em `Views/emails/`
- Modify: `app/Modules/Seguranca/Services/ComputadorAutorizado.php` (`avisarAdmins(AutorizacaoDeComputador)`, `enviarLinkAoAdmin(AutorizacaoDeComputador): void` — gera token de uso único, grava `link_hash` + `link_expira_em` = +30 min, URL `URL::temporarySignedRoute('computador.email.mostrar', 30 min, ['autorizacao' => id, 'token' => $token])`)
- Modify: `routes/web.php`
- Test: `tests/Feature/Seguranca/PedidoDeComputadorTest.php`

**Interfaces:**
- Rotas (grupo `['auth','auth.session','verificar.conta','verified:verificacao.aviso','verificar.rede']`): `GET computador/autorizacao` → `computador.autorizacao`; `POST computador/autorizacao` (`throttle:5,1,computador-pedir`) → `computador.autorizacao.pedir`; `GET computador/autorizacao/situacao` (`throttle:30,1,computador-situacao`) → `computador.autorizacao.situacao` JSON `{situacao: 'aprovada'|'pendente'|'recusada'|'encerrada'|'nenhuma', destino: ?string}`; `POST computador/autorizacao/reenviar` (`throttle:1,1,computador-reenviar` + 5/h no service) → `computador.autorizacao.reenviar` (só Admin).
- `mostrar`: item não exigido ou autorização válida → `redirect()->intended(route('dashboard'))`; Admin sem pendente → cria o pedido e envia o link **uma vez** (não a cada recarga); estados da spec 8.5 com os textos de lá; e-mail mascarado (`r•••••@dominio`).
- E-mails: `PedidoDeComputadorMailable(AutorizacaoDeComputador)` aos Admins do sistema ativos e não suspensos da rede, via `defer()`, teto `teto_emails_por_hora` por rede (`RateLimiter`, chave `computador-pedidos:rede:{id}`), acima retém com linha no log `seguranca` (só ids); `ConfirmarComputadorMailable(AutorizacaoDeComputador, string $url)` ao próprio Admin. Textos: spec 8.6/8.9.
- JS: consulta `situacao` a cada 5 s (`fetch` + `MN.pedirConfirmacaoSeNecessario`), `aprovada` → `location.assign(destino)`; para após 30 min mostrando "Recarregue a página"; sem JS, botão "Já fui aprovado(a)" (GET da mesma tela).

- [ ] **Step 1: Testes** (`PedidoDeComputadorTest`): tela 200 com "Este computador ainda não foi liberado para você"; **`test_pedir_sem_cracha_cria_o_cracha_e_grava_o_hash_dele`** (Review Focus 2: resposta com `Set-Cookie mn_computador`); pedir grava `nome`/`navegador` e manda `PedidoDeComputadorMailable` a cada Admin (não ao comum, não a Admin de outra rede, não a suspenso); nome com 41 caracteres → 422/erro; throttle do pedir (6º → 429); estados: esperando, recusado ("Pedir de novo"), encerrado por prazo ("O Admin mudou o prazo"), revogado, vencido; `situacao` devolve `aprovada` + destino guardado; Admin: chegar à tela cria o pedido e manda `ConfirmarComputadorMailable` uma vez (recarregar não manda de novo); reenviar (2º no mesmo minuto → 429); teto: 21º pedido da rede na hora não envia e-mail mas grava o pedido; tela já autorizada → redirect intended.
- [ ] **Step 2:** Rodar `--filter=PedidoDeComputadorTest` → FAIL.
- [ ] **Step 3:** Implementar controller, request, view (protótipo aba 2 e 5), JS, mails, rotas.
- [ ] **Step 4:** Rodar o filtro + `--filter=BladeLintTest` → PASS; `npm run build` (no host) sem erro.
- [ ] **Step 5:** Commit `feat(seguranca): tela de pedido de autorizacao do computador`.

### Task 5: Link do e-mail do Admin

**Files:**
- Create: `app/Modules/Seguranca/Controllers/ConfirmacaoDoComputadorPorEmailController.php` (`mostrar`, `confirmar`)
- Create: `app/Modules/Seguranca/Views/computador-email.blade.php` (`layouts.auth`)
- Modify: `routes/web.php` (fora de qualquer grupo `auth`/`guest`)
- Test: `tests/Feature/Seguranca/ComputadorPorEmailTest.php`

**Interfaces:**
- `GET computador/email/{autorizacao}` (`signed`, `throttle:10,1,computador-email`) → `computador.email.mostrar`: página com o que/quando/onde e o botão POST; **não muda nada**.
- `POST computador/email/{autorizacao}` (`signed`, `throttle:10,1,computador-email`, `guarda-bot`) → `computador.email.confirmar`: confere `hash(token) === link_hash`, `link_expira_em` futuro, situação pendente e dono Admin do sistema → `aprovarPorEmail`, apaga `link_hash`. Busca `AutorizacaoDeComputador::withoutGlobalScopes()->find($id)` (justificativa no comentário: rota sem usuário logado). O form POST reenvia a mesma URL assinada (query `token`, `expires`, `signature`).
- Mensagens: sucesso "Pronto. Pode voltar ao computador: ele entra sozinho."; inválido/vencido/usado/decidido: "Este link não vale mais. Peça um link novo na tela do computador." (uma frase só, sem dizer qual motivo).

- [ ] **Step 1: Testes:** GET 200 e a linha continua pendente; POST aprova (`forma = email`) e a barreira deixa o navegador original passar; segundo POST → mensagem de link inválido; `travel(31)->minutes()` → inválido; assinatura adulterada → 403; token trocado → inválido; pedido já recusado/encerrado → inválido; id de outra rede com token de outra → inválido; POST sem `guarda-bot` não existe (rota registrada com o middleware — o `IntegracaoTest` do GuardaBot passa).
- [ ] **Step 2:** Rodar `--filter='ComputadorPorEmailTest|IntegracaoTest'` → FAIL.
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Rodar os filtros → PASS.
- [ ] **Step 5:** Commit `feat(seguranca): admin autoriza o proprio computador pelo link do e-mail`.

### Task 6: Gestão — tela Computadores, sino e menu

**Files:**
- Create: `app/Modules/Seguranca/Policies/AutorizacaoDeComputadorPolicy.php` (`viewAny`, `aprovar`, `recusar`, `revogar`: Admin do sistema **da mesma rede**; registrar em `AppServiceProvider::$policies`)
- Create: `app/Modules/Seguranca/Controllers/ComputadoresController.php` (`index`, `aprovar`, `recusar`, `revogar`, `pendentes`)
- Create: `app/Modules/Seguranca/Views/computadores.blade.php`, `resources/views/partials/sino-computadores.blade.php`
- Create: `resources/js/sino-computadores.js` (ou bloco no `public/js/mn-admin.js` — escolha do implementador)
- Modify: `resources/views/layouts/app.blade.php` (submenu Segurança: "Computadores" + contador; sino no `header-right`, antes do avatar, **sem** a classe `dropdown` — ver o comentário existente do menu do usuário)
- Modify: `routes/web.php` (dentro do grupo `verificar.empresa`, junto das Configurações)
- Test: `tests/Feature/Seguranca/ComputadoresTest.php`

**Interfaces:**
- `GET seguranca/computadores?aba=pedidos|autorizados|encerrados` → `seguranca.computadores` (paginado 20); `POST seguranca/computadores/{autorizacao}/aprovar` (`confirmar.identidade`) → `.aprovar`; `POST …/recusar` → `.recusar`; `POST …/revogar` → `.revogar`; `GET seguranca/computadores/pendentes` (JSON `{total}`) → `.pendentes`. Redirect `back()` com `sucesso`; recusas de regra vêm do service (`NegocioException` → `erro`).
- Listas: pedidos só de pessoas **comuns, ativas e não excluídas** (Review Focus 4); autorizados com selo "Admin", "pelo e-mail"/"ao ligar", "vence em N dias" (≤ 15); botão Revogar desabilitado no navegador em uso do próprio admin; encerrados com o motivo (`rotulo()`).
- Sino: só `ehAdminDoSistema()` e (item ligado ou pendentes > 0); até 5 pedidos; contador atualizado por `pendentes` a cada 60 s; mudou → "Há pedidos novos — atualizar".

- [ ] **Step 1: Testes** (`ComputadoresTest`): Admin vê as três abas com os dados-chave; comum → 403 na tela, no aprovar, no recusar, no revogar e no `pendentes`; Admin da rede B → 403/404 nos pedidos da A e não os vê; aprovar exige confirmação (sem janela → redirect `identidade.confirmar`; com `confirmarIdentidade()` helper existente → aprova e trilha `AutorizouComputador`); recusar e revogar gravam trilha; não revoga o próprio navegador em uso (erro e linha intacta); **pessoa excluída/desativada com pendente não aparece e a tela não quebra**; o layout mostra o sino com o número para o Admin e não mostra para o comum; `pendentes` devolve o total.
- [ ] **Step 2:** Rodar `--filter=ComputadoresTest` → FAIL.
- [ ] **Step 3:** Implementar (protótipo abas 3 e 4).
- [ ] **Step 4:** Rodar o filtro + `--filter=BladeLintTest` → PASS.
- [ ] **Step 5:** Commit `feat(seguranca): tela Computadores e sino de pedidos para o Admin`.

### Task 7: Item em Configurações (fora da nota)

**Files:**
- Create: `app/Modules/Seguranca/Configuracoes/ItemOpcional.php` (interface marcadora, sem métodos)
- Create: `app/Modules/Seguranca/Configuracoes/ItemComAlertaDosModos.php` (`avisoDosModos(Rede $rede): ?string`; `alertaDoModo(Rede $rede, string $modo): ?string`; `botaoDoModo(string $modo): ?string`)
- Create: `app/Modules/Seguranca/Configuracoes/Itens/ComputadorAutorizado.php` (implementa `ItemDeSeguranca`, `ItemComModos`, `ItemOpcional`, `ItemComAlertaDosModos`; peso **0**; chave `computador_autorizado`; ícone `feather-monitor`; textos da spec 8.7 e do protótipo aba 1)
- Modify: `CatalogoDeSeguranca::faltam()` (ignora `ItemOpcional`), `AppServiceProvider` (5º item, depois da troca periódica), `ConfiguracoesDeSegurancaController::index` (+ `opcional`, `avisoDosModos`, e em `opcoes()` `alerta`/`botao`), `Views/configuracoes.blade.php` ("Opcional: não muda a nota" no lugar de "+N pts"; aviso âmbar `.seg-pedido` sob as opções; radios com `data-alerta`/`data-botao`), `resources/js/seguranca-configuracoes.js` (`ligarModos`: `data-alerta` vira bloco vermelho **antes** do efeito; `data-botao` vira o texto do confirmar, cor de perigo), `TipoAviso` (`ComputadorAutorizadoAlterado`)
- Test: `tests/Feature/Seguranca/ItemComputadorAutorizadoTest.php`; ajustar `test_pesos_do_catalogo_somam_100` se ele contar itens

**Interfaces:**
- Consumes: `ComputadorAutorizado::autorizarNavegadorDoAdmin(auth()->user(), request())`, `encerrarTodasPorPrazo`, `validasDaRede`.
- `definir(true)`: grava a chave, autoriza o navegador do autor, trilha `RedePassouAExigirComputadorAutorizado` (`meses`), aviso aos outros Admins. `definir(false)`: trilha + aviso, linhas intactas. `definirModo`: encerra todas, grava `computador_autorizado_meses`, reautoriza o navegador do autor, trilha `PrazoDoComputadorAutorizadoAlterado` (`de`, `para`, `canceladas`), aviso. Modos `['1' => '1 mês', '3' => '3 meses', '6' => '6 meses', '12' => '1 ano']`, legenda "A autorização vale por".

- [ ] **Step 1: Testes:** ligar com o código → `computador_autorizado` true, resposta com cookie `mn_computador` e autorização `ao_configurar` válida para o autor, trilha e aviso ao outro Admin; mudar o prazo 3→6 → as N aprovadas da rede viram `encerrada/prazo_alterado`, a do autor é nova e vale 6 meses, `canceladas = N` na trilha; rede B intacta; desligar mantém as linhas; **nota da rede não muda** ligando o item e ele **não aparece em `faltam()`**; a tela mostra "Opcional: não muda a nota" e o aviso "Mudar o prazo cancela todas as autorizações" com o número de válidas; radios com `data-alerta` contendo "serão canceladas"; comum → 403 no PATCH; código inválido conta, já usado não conta, prazo fora da lista e item desligado recusados (mesmas mensagens do item).
- [ ] **Step 2:** Rodar `--filter='ItemComputadorAutorizadoTest|ConfiguracoesDeSeguranca'` → FAIL.
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Rodar os filtros + `--filter='Seguranca|Auditoria'` → PASS.
- [ ] **Step 5:** Commit `feat(seguranca): item computador autorizado nas configuracoes, fora da nota`.

### Task 8: Saída de emergência

**Files:**
- Create: `app/Console/Commands/DesligarComputadorAutorizado.php` (`seguranca:desligar-computador-autorizado {rede} {--motivo=}`; molde: o comando `usuarios:redefinir-2fa`)
- Test: `tests/Feature/Seguranca/DesligarComputadorAutorizadoCommandTest.php`

- [ ] **Step 1: Testes:** sem `--motivo` → falha com mensagem; rede inexistente → falha; rede com o item ligado → desliga, trilha `RedeDeixouDeExigirComputadorAutorizado` com `motivo` e sem causador, aviso aos Admins; a barreira deixa passar depois.
- [ ] **Step 2:** FAIL → implementar → PASS.
- [ ] **Step 3:** Commit `feat(seguranca): comando de suporte desliga o computador autorizado de uma rede`.

### Task 9: Documentação

**Files:** `docs/ADR/0037-computador-autorizado.md` (+ índice `docs/ADR/README.md`), `.claude/rules/modulos/seguranca.md` (seção nova), `CLAUDE.md` (módulo Segurança, tabela `autorizacoes_computador`, colunas de `redes`, contagem de testes), `.env.example`; `bash bin/sync-devkit.sh`.

- [ ] **Step 1:** Escrever (skill `documentar-adr` para o ADR).
- [ ] **Step 2:** `bash bin/sync-devkit.sh --check` → OK.
- [ ] **Step 3:** Commit `docs(seguranca): registra o computador autorizado no ADR-0037 e nas regras`.

### Task 10: Porta de qualidade, navegador, PR e revisão

- [ ] **Step 1:** Suíte inteira, Pint `--test`, PHPStan, testes do pacote GuardaBot → tudo verde.
- [ ] **Step 2:** Clique real (Chrome por DevTools Protocol, perfil temporário, um navegador por pessoa) em `http://localhost:8081` com **todos os perfis** do seeder: o roteiro da spec 9 ("Clique real"). Corrigir o que aparecer, com teste, no mesmo PR. Restaurar o banco de dev ao fim.
- [ ] **Step 3:** `git push -u origin feat/computador-autorizado` + `gh pr create` (template; sem merge).
- [ ] **Step 4:** `/code-review max` (pedido do dono), corrigir os achados válidos, atualizar o PR com o resultado.
