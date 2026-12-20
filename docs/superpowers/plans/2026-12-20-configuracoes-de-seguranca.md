# Segurança › Configurações — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Tela Administração › Segurança › Configurações com nota de segurança da rede, três itens
(senha forte, 2FA obrigatória, 2FA para exportar) e mudança de item só com o código do app.

**Architecture:** Um catálogo de itens (`ItemDeSeguranca`) no módulo Seguranca alimenta a tela, a
nota e a rota de mudança. A senha forte vira regra única (`Password::defaults`). A exigência de 2FA
para exportar é uma coluna em `redes` aplicada por um middleware novo nas quatro rotas de
exportação, que exige janela de confirmação aberta por segundo fator. JS da tela em entry do Vite.

**Tech Stack:** Laravel 13 / PHP 8.3, PHPUnit em Postgres 17 (Docker), Blade + Duralux (Bootstrap
5, Feather), Vite, `pragmarx/google2fa`.

**Spec:** `docs/superpowers/specs/2026-12-20-configuracoes-de-seguranca-design.md` — leia antes de
cada tarefa; os textos de tela vêm de lá (tabela da seção 8.2 e seções 8.3–8.6).

## Global Constraints

- Branch `feat/configuracoes-seguranca` (já existe, com o submenu Segurança e a spec commitados). Sem push.
- Rodar tudo no Docker; **não há PHP no host**. Testes: `docker compose run --rm --no-deps app php artisan test --filter=<Filtro>`. Pint: `docker compose run --rm --no-deps app vendor/bin/pint <arquivos>`. PHPStan: `docker compose run --rm --no-deps app vendor/bin/phpstan analyse --memory-limit=1G --no-progress`.
- Nunca `docker compose down/restart/up --force-recreate`; não tocar em `.worktrees/`; não rodar comando destrutivo em banco.
- Seguir `CLAUDE.md`: controller fino com `tratarErro`, Service com `DB::transaction`, `declare(strict_types=1)`, `@nonce` em todo `<script>` inline, sem `on*=`, ícones `feather-*`, SQL que roda em SQLite **e** Postgres, migration com `down()`.
- Repositório público: nenhum e-mail real, IP, URL interna ou segredo em código, teste, commit ou doc. E-mails de teste `@exemplo.test`.
- Commits `tipo(modulo): mensagem` em português, terminando com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Pesos: senha forte **20** (sempre ativa), duas etapas obrigatória **50**, duas etapas para exportar **30**. Nota = `round(100 × soma dos pesos ativos ÷ soma de todos os pesos)`. Níveis: Básica < 40 ≤ Boa < 70 ≤ Forte < 100 = Excelente.
- Chaves dos itens: `senha_forte`, `dois_fatores_obrigatorio`, `dois_fatores_exportar`.
- Senha: **mínimo 10, com letras e números**. Mensagem de repetição: "A nova senha precisa ser diferente da atual."
- Mensagens do código: formato — "Digite os 6 números do aplicativo."; inválido — "Código inválido. Confira o horário do celular e tente o código atual do aplicativo."; já usado — "Esse código já foi usado. Espere o aplicativo mostrar o próximo (até 30 segundos)."
- Testes de 2FA: use `Tests\Concerns\DoisFatores` (`ativarDoisFatores`, `codigoAtual`). O google2fa lê `time()`, não o Carbon: para um segundo código válido no mesmo teste, zere `two_factor_ultimo_passo` como o helper faz.

## Review Focus

1. **Oráculo na redefinição por e-mail:** sem token válido, "senha igual à atual" deve dar a mesma resposta que qualquer outra senha (Task 1 testa).
2. **Janela aberta com senha antes de ligar o 2FA** não pode liberar exportação com a exigência ligada (Task 3 testa).
3. **Duas mudanças seguidas com o mesmo código:** a segunda é recusada como "já usado", e o estado não muda (Task 4 testa).
4. **Exportação bloqueada pedida por AJAX/JSON** recebe 403 JSON, não um redirect HTML (Task 3 testa).
5. **Contagem *N* de *M* na listagem** ignora usuários inativos e suspensos (Task 6 testa).

---

### Task 1: Senha forte como regra do sistema

**Files:**
- Modify: `app/Providers/AppServiceProvider.php` (registrar `Password::defaults`)
- Modify: `app/Modules/Auth/Requests/RegistrarRequest.php:21`, `app/Modules/Auth/Controllers/RedefinirSenhaController.php:40`, `app/Modules/Usuario/Requests/SalvarUsuarioRequest.php:40`, `app/Modules/Usuario/Requests/AtualizarSenhaPerfilRequest.php:30`
- Create: `tests/Feature/Auth/SenhaForteTest.php`
- Modify: testes existentes que definem senha nova fraca (rode a suíte e ajuste só os que quebrarem pela regra nova)

**Interfaces:**
- Produces: `Password::defaults()` = `Password::min(10)->letters()->numbers()`, usado nas quatro entradas no lugar de `'min:8'`.

- [ ] **Step 1: Escrever os testes que falham** em `SenhaForteTest`:
  - `test_registro_recusa_senha_curta` (`'abc12345'`, 8 chars) e `test_registro_recusa_senha_sem_numero` (`'senhasemnumero'`) → erro em `password`.
  - `test_redefinicao_recusa_senha_fraca`, `test_admin_nao_cria_usuario_com_senha_fraca`, `test_perfil_recusa_senha_fraca` → erro em `password`.
  - `test_redefinicao_recusa_repetir_a_senha_atual`: token válido (`Password::createToken($usuario)`), senha nova = senha atual do usuário → erro `password` com "A nova senha precisa ser diferente da atual."; hash não muda.
  - `test_redefinicao_sem_token_valido_nao_revela_a_senha_atual`: token inválido + senha atual e token inválido + outra senha forte → **as mesmas** mensagens de erro (nenhuma contém "diferente da atual").
  - `test_admin_editando_com_a_senha_atual_do_funcionario_nao_recebe_aviso_de_repeticao`: Admin faz `PUT usuarios/{id}` com `password` = senha atual do funcionário → sem erro em `password` (sem a sessão de confirmação de identidade a suíte já roda com `CONFIRMACAO_IDENTIDADE_MODO=desligado`).
  - `test_senha_forte_passa_nas_quatro_entradas` (`'senhaForte2026'`).
- [ ] **Step 2:** `docker compose run --rm --no-deps app php artisan test --filter=SenhaForteTest` → FAIL.
- [ ] **Step 3: Implementar.** `Password::defaults(fn () => Password::min(10)->letters()->numbers())` no `boot()` do `AppServiceProvider`; nas quatro entradas, `Password::defaults()` no lugar de `'min:8'` (mantém `confirmed` onde existe). Na redefinição: **só depois** de confirmar que o token pertence ao usuário do e-mail (`Password::getUser([...])` + `Password::tokenExists($usuario, $token)`), compare `Hash::check($novaSenha, $usuario->password)` e devolva o erro de repetição; com token inválido siga o fluxo atual sem comparar. Meu Perfil mantém o `Rule::notIn([senha_atual])`, com a mensagem acima. Edição pelo Admin: **não** compara.
- [ ] **Step 4:** rodar `SenhaForteTest` → PASS; depois a suíte inteira (`docker compose run --rm --no-deps app php artisan test`) e corrigir os testes antigos que usam senha nova fraca (troque por uma forte; não mude o que o teste prova).
- [ ] **Step 5:** Pint nos arquivos tocados; commit `feat(auth): senha forte como regra do sistema e sem repetir a atual na redefinicao`.

### Task 2: Catálogo de itens, nota e coluna da exigência para exportar

**Files:**
- Create: `app/Modules/Tenant/Migrations/2026_12_20_100001_add_exigir_2fa_exportar_to_redes_table.php` (bool, default `false`, `after('exigir_2fa')` só se o driver suportar; `down()` remove)
- Modify: `app/Modules/Tenant/Models/Rede.php` (cast `exigir_2fa_exportar => boolean`, `@property bool $exigir_2fa_exportar`; **fora** do `$fillable`)
- Modify: `app/Modules/Auditoria/Narrador/Descritores/Rede.php` (campo `exigir_2fa_exportar` => "a exigência de verificação em duas etapas para exportar")
- Modify: `app/Modules/Auditoria/Enums/DescricaoAtividade.php` (casos `RedePassouAExigirDoisFatoresParaExportar` = "Rede passou a exigir verificação em duas etapas para exportar" e `RedeDeixouDeExigirDoisFatoresParaExportar` = "Rede deixou de exigir verificação em duas etapas para exportar", nas mesmas listas/categorias em que estão os dois casos de `RedePassouAExigirDoisFatores`/`RedeDeixouDeExigirDoisFatores`)
- Modify: `app/Modules/Seguranca/Enums/TipoAviso.php` (caso `ExigenciaDoisFatoresExportarAlterada`, assunto "Exigência de verificação em duas etapas para exportar alterada — Meu Negócio", texto "A exigência de verificação em duas etapas para exportar da sua rede foi alterada.")
- Create: `app/Modules/Seguranca/Configuracoes/ItemDeSeguranca.php` (interface), `app/Modules/Seguranca/Configuracoes/NivelDeSeguranca.php` (enum), `app/Modules/Seguranca/Configuracoes/CatalogoDeSeguranca.php`, `app/Modules/Seguranca/Configuracoes/Itens/{SenhaForte,DoisFatoresObrigatorio,DoisFatoresParaExportar}.php`
- Modify: provider que registra serviços do app (`AppServiceProvider`): singleton de `CatalogoDeSeguranca` com os três itens nessa ordem
- Create: `tests/Feature/Seguranca/CatalogoDeSegurancaTest.php`

**Interfaces:**
- Produces:
  ```php
  interface ItemDeSeguranca {
      public function chave(): string;
      public function nome(): string;
      public function descricao(): string;
      public function icone(): string;            // classe Feather, ex. 'feather-shield'
      public function peso(): int;
      public function sempreAtivo(): bool;
      /** @return list<string> */
      public function oQueMuda(): array;
      public function semIsso(): string;
      public function comoFunciona(): string;
      public function ativo(Rede $rede): bool;
      public function definir(Rede $rede, bool $ativo): void; // sempreAtivo() => LogicException
  }
  enum NivelDeSeguranca: string { Basica, Boa, Forte, Excelente;
      public static function daNota(int $nota): self; public function rotulo(): string; public function cor(): string; }
  final class CatalogoDeSeguranca {
      /** @param list<ItemDeSeguranca> $itens */ public function __construct(array $itens);
      /** @return list<ItemDeSeguranca> */ public function itens(): array;
      public function item(string $chave): ?ItemDeSeguranca;
      public function nota(Rede $rede): int;
      /** @return list<ItemDeSeguranca> inativos, maior peso primeiro */ public function faltam(Rede $rede): array;
  }
  ```
  `cor()` devolve uma cor CSS (Básica `#b42318`, Boa `#a15c07`, Forte e Excelente `#0f6b37`). Rótulos: "Básica", "Boa", "Forte", "Excelente". Textos dos itens: tabela da seção 8.2 da spec, literalmente. Ícones: senha `feather-lock`, obrigatória `feather-shield`, exportar `feather-download`.
- `DoisFatoresObrigatorio::definir` delega a `DoisFatoresService::definirExigencia`. `DoisFatoresParaExportar::definir` faz o mesmo papel para a coluna nova: `forceFill` + `save`, `activity('acessos')->performedOn($rede)->causedBy(auth()->user())` com os casos novos e `AvisosDeSeguranca::avisarAdminsDaRede($rede->id, TipoAviso::ExigenciaDoisFatoresExportarAlterada, excetoUsuarioId: auth()->id())`; não faz nada se o valor já for o pedido.

- [ ] **Step 1: Testes que falham** em `CatalogoDeSegurancaTest`:
  - `test_nota_e_nivel_nas_quatro_combinacoes`: (nenhum) 20/Básica; (exportar) 50/Boa; (obrigatória) 70/Forte; (os dois) 100/Excelente.
  - `test_item_novo_no_catalogo_mantem_a_escala`: catálogo com os três + um item fictício (anônimo) de peso 100 inativo → nota da rede com tudo ligado = 50.
  - `test_faltam_vem_do_maior_peso_para_o_menor`.
  - `test_senha_forte_nao_pode_ser_definida` (LogicException).
  - `test_ligar_exigencia_para_exportar_grava_registra_e_avisa_os_outros_admins` (`Mail::fake`; atividade com a descrição nova; e-mail para o outro Admin, não para quem mudou) e `test_mesmo_valor_nao_registra`.
  - `test_ligar_na_rede_a_nao_mexe_na_rede_b`.
  - `test_migration_desce_e_sobe` (rollback da migration e `Schema::hasColumn`) — ou o padrão que os testes de migration do repo já usam.
- [ ] **Step 2:** `--filter=CatalogoDeSegurancaTest` → FAIL.
- [ ] **Step 3:** implementar arquivos acima; `php artisan migrate` **não** é necessário para a suíte (RefreshDatabase); confira que `boolean` está em `ImportadorDoSqlite::TIPOS`.
- [ ] **Step 4:** `--filter=CatalogoDeSegurancaTest|Auditoria|ExigirDoisFatores` → PASS.
- [ ] **Step 5:** Pint; commit `feat(seguranca): catalogo de configuracoes de seguranca com nota por rede`.

### Task 3: Barreira de 2FA nas exportações

**Files:**
- Modify: `app/Modules/Seguranca/Services/ConfirmacaoDeIdentidade.php` (guardar o método de abertura da janela; método novo abaixo)
- Create: `app/Http/Middleware/ExigirDoisFatoresParaExportar.php`; registrar alias `exportar.exige.2fa` em `bootstrap/app.php` ao lado de `confirmar.identidade`
- Modify: `routes/web.php` — nas rotas `contas.exportar`, `contas.exportacoes.baixar`, `auditoria.exportar`, `auditoria.pdf`, `exportar.exige.2fa` entra **antes** de `confirmar.identidade`; rota nova `GET seguranca/exportacao-exige-2fa` (`seguranca.exportacao-exige-2fa`) no mesmo grupo de `identidade.confirmar`
- Create: `app/Modules/Seguranca/Views/exportacao-exige-2fa.blade.php` (layout admin; título "Sua rede exige a verificação em duas etapas para exportar"; texto da seção 8.5 da spec; botões **Configurar agora** → `route('perfil.index', ['aba' => 'seguranca'])` e **Voltar** → `url()->previous(route('dashboard'))`) e uma ação de controller fina para ela (pode ser `Route::view` se não precisar de dado)
- Create: `tests/Feature/Seguranca/ExportacaoExigeDoisFatoresTest.php`

**Interfaces:**
- Consumes: `Rede::$exigir_2fa_exportar` (Task 2).
- Produces: `ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_POR = 'seguranca.identidade_confirmada_por'` (valores `'codigo'`, `'recuperacao'`, `'senha'`) e `public function validaPorSegundoFator(Request $request): bool` (= `valida()` **e** método `codigo` ou `recuperacao`). `tentar()` grava o método junto com `CHAVE_CONFIRMADA_EM`; `confere()` passa a informar qual caminho conferiu.
- Middleware: coluna desligada → segue. Sem 2FA ativo → JSON: 403 `{"message": "Sua rede exige a verificação em duas etapas para exportar."}`; página: redirect para `seguranca.exportacao-exige-2fa`. Com 2FA: `validaPorSegundoFator` → segue; senão `ConfirmacaoDeIdentidade::pedir($request)`. **Não** consulta `CONFIRMACAO_IDENTIDADE_MODO`.

- [ ] **Step 1: Testes que falham** (coluna ligada salvo indicação):
  - `test_sem_2fa_nao_exporta_o_extrato` (POST `contas.exportar` → redirect `seguranca.exportacao-exige-2fa`; nenhuma exportação criada), `test_sem_2fa_nao_baixa_exportacao_do_extrato`, `test_admin_sem_2fa_nao_exporta_a_auditoria` (`auditoria.exportar`) e `test_admin_sem_2fa_nao_gera_o_pdf_da_auditoria`.
  - `test_pedido_json_bloqueado_recebe_403` (`postJson`).
  - `test_com_2fa_pede_confirmacao_mesmo_com_a_confirmacao_desligada` (`config(['seguranca.confirmacao_identidade.modo' => 'desligado'])`; sem janela → redirect `identidade.confirmar`).
  - `test_janela_aberta_com_codigo_do_app_libera`, `test_janela_aberta_com_codigo_de_recuperacao_libera` (abrindo a janela pelo `POST` real de `identidade.confirmar.enviar`).
  - `test_janela_aberta_com_senha_antes_de_ligar_o_2fa_nao_libera` (confirma com senha sem 2FA, liga o 2FA, tenta exportar → redirect `identidade.confirmar`).
  - `test_sem_a_exigencia_tudo_como_hoje` (coluna desligada, sem 2FA, confirmação desligada → exporta).
  - `test_exigencia_de_outra_rede_nao_afeta` (rede B ligada, usuário da rede A sem 2FA exporta).
  - `test_tela_de_bloqueio_mostra_o_caminho` (200, título, "Configurar agora", link para `perfil.index` com `aba=seguranca`).
- [ ] **Step 2:** `--filter=ExportacaoExigeDoisFatoresTest` → FAIL.
- [ ] **Step 3:** implementar.
- [ ] **Step 4:** `--filter=ExportacaoExigeDoisFatoresTest|ConfirmacaoDeIdentidade|RotasProtegidas|Exportacao|Auditoria` → PASS.
- [ ] **Step 5:** Pint; commit `feat(seguranca): exportacao exige 2FA quando a rede pede`.

### Task 4: Tela de configurações e mudança de item (servidor)

**Files:**
- Modify: `app/Modules/Auth/Services/DoisFatoresService.php` — `public function conferirCodigo(Usuario $usuario, string $codigo): ResultadoCodigo` (consome o passo quando válido; distingue reuso: `verifyKeyNewer` devolve `true` para código válido de passo já usado) e `verificarCodigo()` passa a ser `conferirCodigo(...) === ResultadoCodigo::Valido`
- Create: `app/Modules/Auth/Enums/ResultadoCodigo.php` (`Valido`, `Invalido`, `JaUsado`)
- Create: `app/Modules/Seguranca/Services/ConfiguracoesDeSeguranca.php`, `app/Modules/Seguranca/Controllers/ConfiguracoesDeSegurancaController.php`, `app/Modules/Seguranca/Requests/AlterarConfiguracaoRequest.php`, `app/Modules/Seguranca/Views/configuracoes.blade.php`
- Modify: `routes/web.php` (grupo de Administração): `GET seguranca/configuracoes` (`seguranca.configuracoes`) e `PATCH seguranca/configuracoes/{chave}` (`seguranca.configuracoes.alterar`, `->where('chave', '[a-z0-9_]+')`, `throttle:5,1,configuracoes-seguranca`, **sem** `confirmar.identidade`)
- Modify: `resources/views/layouts/app.blade.php` — no submenu Segurança, **Configurações** primeiro, com `@can('configurarSeguranca', auth()->user()->rede)`; a condição de exibir o submenu e a de rota ativa passam a incluir `seguranca.configuracoes`
- Create: `tests/Feature/Seguranca/ConfiguracoesDeSegurancaTest.php`

**Interfaces:**
- Consumes: `CatalogoDeSeguranca`, `NivelDeSeguranca`, `ItemDeSeguranca` (Task 2).
- Produces:
  - `ConfiguracoesDeSeguranca::alterar(Usuario $autor, string $chave, bool $ativa, string $codigo): ItemDeSeguranca` — 404 (`abort`) chave fora do catálogo; `ValidationException` em `configuracao` para item sempre ativo ("Esta configuração é padrão do sistema e não pode ser alterada.") e para autor sem 2FA ("Para mudar as configurações de segurança, ative a verificação em duas etapas na sua conta."); `ValidationException` em `codigo` com as mensagens de inválido/já usado (Global Constraints); mesmo estado → devolve sem gravar; senão `DB::transaction(fn () => $item->definir($autor->rede, $ativa))`.
  - `AlterarConfiguracaoRequest`: `authorize()` = `configurarSeguranca` na rede do usuário; `ativa` `required|boolean`; `codigo` `required|regex:/^\d{6}$/` com a mensagem de formato (código de recuperação e senha caem aqui).
  - Controller `index()` passa à view: `itens` (cada um com chave, nome, descrição, ícone, peso, sempreAtivo, ativo, oQueMuda, semIsso, comoFunciona), `nota`, `nivel`, `faltam`, `podeAlterar` (= `temDoisFatoresAtivo()`). `alterar()` devolve JSON 200 `{"mensagem": "<Nome> ativada. Registrado na auditoria."}` (ou "desativada") e faz `session()->flash('sucesso', <mesma mensagem>)`.
  - View: marcação da seção 8.1 da spec, com estes ganchos para a Task 5: cada chave `button.chave-seguranca[role=switch][aria-checked][data-chave][data-nome][data-peso]` (+ `data-o-que-muda`, `data-sem-isso` em JSON via `@json`) e `disabled` quando `! $podeAlterar`; cada ⓘ `button[data-detalhe-seguranca][aria-expanded=false][aria-controls]`, painel `hidden`; contêiner `[data-configuracoes-seguranca][data-url-base="{{ url('seguranca/configuracoes') }}"]`. `@vite('resources/js/seguranca-configuracoes.js')` no fim (a Task 5 cria o arquivo; até lá **não** inclua a diretiva, para a view renderizar no teste).

- [ ] **Step 1: Testes que falham:**
  - `test_admin_ve_nota_nivel_e_os_tres_itens` (200; "20 de 100 pontos", "Básica", os três nomes, "Sempre ativa").
  - `test_admin_sem_2fa_ve_so_leitura` ("Só leitura."; chaves com `disabled`).
  - `test_nao_admin_nao_ve_a_tela_nem_altera` (gerente com `papel.ver` → 403 no GET e no PATCH).
  - `test_menu_mostra_configuracoes_so_para_o_admin`.
  - `test_admin_liga_e_desliga_a_exigencia_para_exportar` e `test_admin_liga_a_exigencia_obrigatoria` (JSON 200; coluna muda; atividade registrada).
  - Recusas, cada uma deixando o estado igual: `test_recusa_sem_2fa_na_conta` (422 `configuracao`), `test_recusa_codigo_errado` (422 `codigo`, mensagem de inválido), `test_recusa_codigo_ja_usado` (mesmo código duas vezes; a 2ª com a mensagem de já usado), `test_recusa_codigo_de_recuperacao`, `test_recusa_senha_no_lugar_do_codigo`, `test_recusa_formato_invalido`, `test_chave_desconhecida_da_404`, `test_senha_forte_nao_se_altera` (422 `configuracao`), `test_sexta_tentativa_no_minuto_recebe_429`.
  - `test_mesmo_estado_nao_registra_atividade` e `test_codigo_errado_nao_registra_atividade_nem_avisa` (spec 8.8).
  - `test_admin_da_rede_a_so_muda_a_rede_a` (rede B intacta).
  - `test_conferir_codigo_distingue_valido_invalido_e_ja_usado` (unitário do `DoisFatoresService`).
- [ ] **Step 2:** `--filter=ConfiguracoesDeSegurancaTest` → FAIL.
- [ ] **Step 3:** implementar.
- [ ] **Step 4:** `--filter=ConfiguracoesDeSegurancaTest|DoisFatores|BladeLint|TelaAuditoria|PerfilAcesso` → PASS.
- [ ] **Step 5:** Pint; commit `feat(seguranca): tela de configuracoes de seguranca com mudanca por codigo do app`.

### Task 5: Interação da tela (JS) — ⓘ e janela de confirmação

**Files:**
- Create: `resources/js/seguranca-configuracoes.js`; registrar em `vite.config.js` (`input`); incluir `@vite('resources/js/seguranca-configuracoes.js')` na view da Task 4
- Modify: `app/Modules/Seguranca/Views/configuracoes.blade.php` (só se a janela precisar de marcação própria)
- Test: `tests/Feature/Seguranca/ConfiguracoesDeSegurancaTest.php` (asserção de que a página referencia o entry) + `BladeLintTest`

**Interfaces:**
- Consumes: ganchos da view (Task 4); `PATCH {data-url-base}/{chave}` com JSON `{ativa, codigo}`; respostas 200/422 (`errors.codigo[0]` ou `errors.configuracao[0]`)/429/401/419/423; `window.MN.cabecalhosAjax(cabecalhos)` e `window.MN.pedirConfirmacaoSeNecessario(resposta)`; meta `csrf-token`.

- [ ] **Step 1:** decidir a janela: abra `public/assets/vendors/js/sweetalert2.min.js` e confira a versão e se ela mostra erro **dentro** da janela sem fechar (`showValidationError`/`showValidationMessage` com `preConfirm` assíncrono). Se sim, use SweetAlert (lembrando: resolve com `{value}`, sem `isConfirmed`); se não, modal do Bootstrap do tema (JS 5.0.2) com o mesmo visual. Registre a escolha no commit.
- [ ] **Step 2: Implementar** o comportamento da seção 8.3 da spec: ⓘ alterna o painel (`aria-expanded`/`hidden`); clicar na chave abre a janela com título "Ativar *nome*?"/"Desativar *nome*?", bloco de efeito (ativar: `o-que-muda`; desativar: "A nota da sua rede cai *peso* pontos. " + `sem-isso`), campo do código (só dígitos, `maxlength=6`, `inputmode=numeric`, `autocomplete=one-time-code`), ajuda, botões Cancelar e Ativar/Desativar; foco no campo; Enter confirma; Esc cancela e devolve o foco à chave; 422 mostra a mensagem na janela, mantém e seleciona o campo; 429 → "Muitas tentativas. Espere um minuto e tente de novo."; 200 → `location.reload()`; 401/419/423 → helpers do `MN`. Botão de confirmar travado enquanto a requisição corre.
- [ ] **Step 3:** `npm run build` no host (nunca `npm run dev`); `--filter=ConfiguracoesDeSegurancaTest|BladeLint` → PASS.
- [ ] **Step 4:** (o controlador já terá aplicado a migration da Task 2 no banco local, conferindo o alvo antes) smoke: `node .claude/skills/validar-implementacao/scripts/smoke.cjs "/seguranca/configuracoes" "[data-configuracoes-seguranca]"` → status 200, sem erro de console. (O clique completo com código real é feito pelo controlador no fim.)
- [ ] **Step 5:** commit `feat(seguranca): janela de confirmacao e detalhes na tela de configuracoes`.

### Task 6: Listagem de usuários com recomendação e saída da rota antiga

**Files:**
- Modify: `app/Modules/Usuario/Views/index.blade.php` (troca o card da linha ~20-46 pelo alerta da seção 8.6)
- Modify: `app/Modules/Usuario/Services/UsuarioService.php` — `public function resumoDoisFatores(): array` → `array{sem: int, total: int}` (usuários da rede com `ativo = true` e `suspenso_em` nulo; `sem` = sem 2FA ativo: `two_factor_secret` ou `two_factor_confirmed_at` nulo)
- Modify: `app/Modules/Usuario/Controllers/UsuarioController.php` (`index` passa `resumoDoisFatores` só quando `can('configurarSeguranca', rede)`)
- Delete: rota `rede.exigir-2fa` (`routes/web.php`), `DoisFatoresController::exigir`, `app/Modules/Usuario/Requests/ExigirDoisFatoresRequest.php`
- Modify: `tests/Feature/Usuario/ExigirDoisFatoresTest.php` (os testes da rota antiga saem — a Task 4 cobre a nova; o do card vira o do alerta; os de comportamento da exigência ficam), `tests/Feature/Seguranca/RotasProtegidasTest.php:128` (tira `rede.exigir-2fa` da lista de `confirmar.identidade`), `tests/Feature/Seguranca/AvisosNosFluxosTest.php:173-182` (liga/desliga pela rota nova com código válido)

**Interfaces:**
- Consumes: rota `seguranca.configuracoes` (Task 4).

- [ ] **Step 1: Testes que falham** (em `ExigirDoisFatoresTest` ou arquivo novo `tests/Feature/Usuario/AlertaDoisFatoresTest.php`):
  - `test_admin_ve_a_recomendacao_com_a_contagem` (Admin com 2FA + 1 funcionário sem 2FA + 1 inativo + 1 suspenso → "1 de 2 ainda não configuraram"; link "Configurar" para `seguranca.configuracoes`; `feather-shield`).
  - `test_com_exigencia_ligada_mostra_a_linha_de_obrigatoria`.
  - `test_card_antigo_saiu` (sem "Exigir de todos" nem "Tornar opcional").
  - `test_nao_admin_nao_ve_a_recomendacao`.
  - `test_rota_antiga_nao_existe` (`Route::has('rede.exigir-2fa')` falso).
- [ ] **Step 2:** rodar → FAIL.
- [ ] **Step 3:** implementar e ajustar os testes antigos listados.
- [ ] **Step 4:** `--filter=Usuario|ExigirDoisFatores|RotasProtegidas|AvisosNosFluxos|BladeLint` → PASS.
- [ ] **Step 5:** Pint; commit `feat(usuario): listagem recomenda a verificacao em duas etapas e leva a configuracao`.

### Task 7: Documentação e porta de qualidade

**Files:**
- Create: `docs/ADR/0030-configuracoes-de-seguranca-da-rede.md` (padrão dos ADRs do repo; decisão, alternativas — senha, código de recuperação, tabela chave/valor —, consequências) e linha no `docs/ADR/README.md`
- Modify: `CLAUDE.md` (bloco 2FA: a exigência mora em Segurança › Configurações e mudar pede o código do app; bloco Confirmação de identidade: a rota de configurações não usa `confirmar.identidade` e a exigência de 2FA para exportar ignora `CONFIRMACAO_IDENTIDADE_MODO`; senha forte; módulo Seguranca na lista de completos; "30 ADRs"; contagem de testes da suíte final)
- Modify: `.claude/rules/modulos/seguranca.md` (catálogo, como acrescentar um item, barreira de exportação, `CHAVE_CONFIRMADA_POR`) e `.claude/rules/modulos/usuario.md` (tira `rede.exigir-2fa`; aponta para a tela nova); `bash bin/sync-devkit.sh` depois
- Modify: `.claude/rules/modulos/auth.md` se citar `min:8`

- [ ] **Step 1:** escrever os documentos acima.
- [ ] **Step 2:** porta: suíte inteira, Pint `--test`, PHPStan, `bash bin/sync-devkit.sh --check` → tudo verde; anotar a contagem de testes e asserts no `CLAUDE.md`.
- [ ] **Step 3:** varredura de vazamento no diff da branch (e-mails, IPs, URLs, segredos) → nada fora de `@exemplo.test`/`example`.
- [ ] **Step 4:** commit `docs(seguranca): ADR-0030 e regras da tela de configuracoes`.
