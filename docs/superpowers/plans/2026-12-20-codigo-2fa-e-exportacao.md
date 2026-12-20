# Código do 2FA em 6 espaços, modos da exportação e bloqueio de 10 minutos — plano

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** um componente de código em 6 espaços com verificação automática nas quatro telas de código;
o item "2FA para exportar" com os modos "a cada 15 minutos" e "a cada download"; e uma regra única de
bloqueio: 5 erros de confirmação encerram a sessão e bloqueiam a conta por 10 minutos, com e-mails e
registro.

**Architecture:**
- **Componente:** Blade anônimo (`<x-codigo-verificacao>`) para a marcação, mais um módulo JS
  (`resources/js/codigo-verificacao.js`) que as telas e a janela do SweetAlert reutilizam.
- **Bloqueio:** coluna `usuarios.bloqueado_ate`, centralizada num serviço `BloqueioDeConta`. Os dois
  contadores que já existem disparam o bloqueio: a pendência do login e o
  `confirmacao-identidade:{usuario}`.
- **Modo da exportação:** coluna `redes.exigir_2fa_exportar_modo`. O modo "a cada download" usa uma
  passagem de uso único na sessão (`PasseDeDownload`), presa à URL exata do download.

**Tech Stack:** Laravel 13 / PHP 8.3, Blade, Vite (JS puro), SweetAlert2 9.7.1 do tema,
spatie/activitylog, Postgres 17 (testes) e SQLite (produção até a troca).

**Spec:** `docs/superpowers/specs/2026-12-20-codigo-2fa-e-exportacao-design.md` (aprovada).
Protótipo: `.superpowers/prototipos/codigo-6-espacos-e-exportacao.html` (abas 1–7; a ajuda é a da
aba 7, Opção A).

## Global Constraints

- Tudo em pt-BR: código, rotas, textos e nomes de teste.
- **Sem PHP no host:**
  - testes: `docker compose run --rm --no-deps app php artisan test --filter=X`;
  - Pint: `docker compose run --rm --no-deps app vendor/bin/pint`;
  - PHPStan: `docker compose run --rm --no-deps app vendor/bin/phpstan analyse --memory-limit=1G --no-progress`;
  - build no host: `npm run build`, nunca `npm run dev`.
- **SweetAlert do tema é a 9.7.1:** resolve com `{value}`, sem `isConfirmed`. Os hooks são
  `onBeforeOpen`, `onOpen` e `onAfterClose`.
- **CSP com nonce:** todo `<script>` inline leva `@nonce`; nada de `on*=`; o JS vem de entry do Vite.
- **SQL e migrations portáveis** (SQLite **e** Postgres). Colunas novas usam tipos de
  `ImportadorDoSqlite::TIPOS`: `character varying` e `timestamp without time zone` servem. Toda
  migration tem `down()`.
- **Colunas de política ficam fora do `$fillable`.** Grave com `forceFill`.
- **"Voltar" e ações secundárias são sempre botões** (`btn btn-light`, com seta e texto), nunca link
  de texto. O público inclui idosos.
- **Repositório público (regra 10):** nada de segredo, e-mail real ou IP. Nos testes, e-mails em
  `@exemplo.test`.
- **Commits:** `tipo(modulo): mensagem`, terminando com
  `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- **Textos fixos da spec, verbatim:**
  - **Tentativas restantes:**
    - `Restam N tentativas. Depois disso, sua sessão é encerrada e a conta fica bloqueada por 10 minutos.`
    - com 1 restante: `Resta 1 tentativa. Depois disso, sua sessão é encerrada e a conta fica bloqueada por 10 minutos.`
  - **Bloqueio:** `Por segurança, esta conta está bloqueada até as HH:MM por causa de várias tentativas com o código errado. Se não foi você, redefina sua senha.`
    O horário sai no fuso `config('auditoria.fuso')`.
  - **Ajuda (Opção A):**
    - botão: `Precisa de ajuda?`; a partir do 2º erro: `Está com dificuldade? Veja as opções`;
    - respostas: `O código não funciona` e `Perdi ou troquei de celular`;
    - sem os códigos: funcionário lê `Não tem os códigos? Peça ao administrador da sua empresa para redefinir sua verificação.`;
      Admin lê `Não tem os códigos? Fale com o suporte do Meu Negócio.`

## Review Focus

1. **Dois downloads no mesmo intervalo de 30 s, no modo "a cada download".** O segundo código digitado
   é o mesmo, então é recusado como "já usado" e **não** cria passagem; a pessoa espera o próximo.
   Fica no teste da Task 8.
2. **Sessão aberta na tela de Configurações quando a conta é bloqueada em outro lugar.** O próximo
   PATCH recebe 401 JSON (sessão encerrada) e a janela leva ao login com a mensagem. Fica no teste da
   Task 6.
3. **Código colado com espaço ou hífen** ("123 456"): o servidor normaliza e aceita no login, no
   "Confirme que é você" e nas Configurações. Fica nos testes das Tasks 2, 3 e 6.
4. **O bloqueio vence sozinho.** Depois de `bloqueado_ate`, o login com a senha certa funciona e o
   `verificar.conta` deixa passar. Fica no teste da Task 4.
5. **O horário da mensagem sai no fuso de São Paulo, com o app em UTC.** Fica no teste da Task 4.

---

### Task 1: Componente de código em 6 espaços

**Files:**
- Create: `resources/views/components/codigo-verificacao.blade.php`
- Create: `resources/views/components/ajuda-codigo.blade.php`
- Create: `resources/js/codigo-verificacao.js`
- Modify: `vite.config.js` (entry nova)
- Modify: `resources/views/layouts/auth.blade.php` (`@stack('js')` antes de `</body>`)
- Test: `tests/Feature/Seguranca/ComponenteCodigoTest.php`

**Interfaces:**
- Produces:
  - `<x-codigo-verificacao name="codigo" :restantes="?int" :erro="?string" exige-campo="?id" rotulo="Código de 6 dígitos" />`
    renderiza:
    - `<div data-codigo-verificacao …>`;
    - **um** `<input name="{name}" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="\d{6}">`
      com `aria-describedby` apontando o status;
    - 6 `<span class="codigo-caixa">` com `aria-hidden="true"`;
    - status `<div role="status" aria-live="polite">` com o erro e as tentativas restantes (texto
      fixo).
  - `<x-ajuda-codigo :admin="bool" :chamando="bool" acao="url" campo="codigo_recuperacao|valor" rotulo-botao="..." />`
    renderiza:
    - o botão `Precisa de ajuda?` (`Está com dificuldade? Veja as opções` quando `chamando`);
    - o painel com as duas respostas (`<details>`), incluindo o formulário do código de recuperação
      (POST para `acao`, campo `campo`).
  - JS `montarCodigo(raiz: HTMLElement, opcoes?: { aoCompletar?: (valor: string) => void }): { limpar(): void; erro(mensagem: string): void; focar(): void }`
    (export nomeado).
  - Na carga, a página inicializa todo `[data-codigo-verificacao]` dentro de um `<form>`. Ao
    completar os 6 dígitos:
    - **com `data-exige-campo` vazio:** foca esse campo e mostra `Digite sua senha para concluir`;
      nada é enviado;
    - **senão:** `form.requestSubmit()` uma vez, com o campo travado.
  - O botão de enviar do formulário com `data-codigo-enviar` fica oculto pelo JS e continua sem JS.

- [ ] **Step 1: Teste da marcação** em `ComponenteCodigoTest` com `$this->blade(...)`:
  - `test_componente_tem_um_campo_real_e_seis_caixas`: um único `input[name=codigo]` com
    `inputmode="numeric"`, `autocomplete="one-time-code"` e `maxlength="6"`; 6 ocorrências de
    `codigo-caixa`; `role="status"`.
  - `test_componente_mostra_tentativas_restantes`: `:restantes="3"` mostra o texto fixo com "Restam
    3 tentativas"; `:restantes="1"`, com "Resta 1 tentativa".
  - `test_ajuda_muda_o_rotulo_quando_chamando` e `test_ajuda_fala_do_suporte_para_o_admin`, que
    conferem os textos da Opção A.
  - `test_entry_do_codigo_esta_no_vite`: `vite.config.js` contém `resources/js/codigo-verificacao.js`.
  - `test_layout_de_login_tem_pilha_de_scripts`: o layout `auth` contém `@stack('js')`.
- [ ] **Step 2:** rodar `--filter=ComponenteCodigoTest`. Esperado: FAIL, porque os componentes não
  existem.
- [ ] **Step 3:** implementar os componentes Blade, o módulo JS e a entry. Regras do JS:
  - **Dígitos:** aceita só dígitos e limpa o que vier colado (espaço, hífen).
  - **Caixas:** desenha as caixas a partir do valor do campo real e realça a caixa ativa.
  - **Envio:** dispara uma vez por valor completo e não envia valor incompleto.
  - **`erro(msg)`:** limpa, treme (classe CSS), escreve no status e foca.
  - **Ajuda:** o botão alterna o painel com `aria-expanded`.
  - **CSS:** nos próprios componentes ou em `resources/css/app.css`. Visual do protótipo, aba 1:
    caixas de 48×56 px, sem tracinho entre elas.
- [ ] **Step 4:** rodar o filtro (PASS), depois `npm run build` e a suíte `--filter=BladeLintTest` (PASS).
- [ ] **Step 5: Commit** `feat(seguranca): componente de codigo em 6 espacos com verificacao automatica`.

### Task 2: Login › Verificação em duas etapas no padrão novo

**Files:**
- Modify: `app/Modules/Auth/Views/dois-fatores.blade.php`
- Modify: `app/Modules/Auth/Controllers/DesafioDoisFatoresController.php` (`mostrar` passa `restantes`, `admin` e `chamando`)
- Modify: `app/Modules/Auth/Support/PendenciaDoisFatores.php`
- Test: `tests/Feature/Auth/DoisFatoresLoginTest.php`

**Interfaces:**
- Consumes: os componentes da Task 1.
- Produces: `PendenciaDoisFatores::errosRestantes(): int` = `MAXIMO_DE_ERROS` menos os erros da
  pendência (5 sem erro).

- [ ] **Step 1: Testes** (todos com um usuário com 2FA e a pendência criada pelo login):
  - `test_desafio_usa_o_componente_e_a_ajuda`: GET mostra `data-codigo-verificacao`,
    `Precisa de ajuda?`, o formulário de recuperação (`codigo_recuperacao`) e o botão
    `Voltar para o login` com classe `btn`.
  - `test_desafio_mostra_tentativas_restantes_depois_do_erro`: depois de 1 código errado, mostra
    "Restam 4 tentativas"; depois de 2, mostra `Está com dificuldade? Veja as opções`.
  - `test_desafio_do_admin_aponta_o_suporte`.
  - `test_codigo_com_espaco_entra` (POST `codigo='123 456'` com o código certo formatado assim,
    redireciona ao dashboard).
- [ ] **Step 2:** rodar `--filter=DoisFatoresLoginTest`. Esperado: FAIL nos novos.
- [ ] **Step 3:** montar a view no visual do protótipo (aba 2):
  - `<x-codigo-verificacao>` dentro do formulário que já existe;
  - `<x-ajuda-codigo campo="codigo_recuperacao">`;
  - "Voltar para o login" como botão (`btn btn-light w-100`, com seta);
  - `@push('js') @vite('resources/js/codigo-verificacao.js') @endpush`.
- [ ] **Step 4:** rodar o filtro (PASS).
- [ ] **Step 5: Commit** `feat(auth): desafio do 2FA com o codigo em 6 espacos e a ajuda`.

### Task 3: "Confirme que é você" alinhado ao login

**Files:**
- Modify: `app/Modules/Seguranca/Views/confirmar-identidade.blade.php`
- Modify: `app/Modules/Seguranca/Controllers/ConfirmacaoDeIdentidadeController.php` (`mostrar` passa `restantes`, `admin` e `chamando`; `Recusada` traz o texto das tentativas)
- Modify: `app/Modules/Seguranca/Services/ConfirmacaoDeIdentidade.php`
- Test: `tests/Feature/Seguranca/ConfirmacaoDeIdentidadeTest.php`

**Interfaces:**
- Produces: `ConfirmacaoDeIdentidade::tentativasRestantes(Usuario $usuario): int`, que é
  `RateLimiter::remaining('confirmacao-identidade:{id}', limite)`.

- [ ] **Step 1: Testes:**
  - `test_tela_com_2fa_usa_o_componente_e_a_ajuda`: componente, `Precisa de ajuda?`, recuperação
    (campo `valor`, outro formulário) e botão `Voltar`.
  - `test_tela_sem_2fa_continua_com_senha_e_botao`: `type="password"`, sem `data-codigo-verificacao`.
  - `test_erro_mostra_tentativas_restantes`: depois de 1 erro, "Restam 4 tentativas".
  - `test_codigo_com_espaco_confirma`.
- [ ] **Step 2:** rodar `--filter=ConfirmacaoDeIdentidadeTest` (FAIL nos novos).
- [ ] **Step 3:** card centralizado como no protótipo (aba 3):
  - para quem tem 2FA: componente e ajuda;
  - para quem não tem: o campo de senha e o botão de hoje;
  - `Voltar` como botão.
- [ ] **Step 4:** PASS.
- [ ] **Step 5: Commit** `feat(seguranca): confirme que e voce no padrao do login`.

### Task 4: Bloqueio de conta — mecanismo

**Files:**
- Create: `app/Modules/Usuario/Migrations/2026_12_20_300001_add_bloqueado_ate_to_usuarios_table.php`
  (`timestamp('bloqueado_ate')->nullable()`)
- Create: `app/Modules/Seguranca/Services/BloqueioDeConta.php`
- Create: `app/Modules/Seguranca/Enums/OrigemDoBloqueio.php` (`Login = 'login'`,
  `Confirmacao = 'confirmacao'`, `Configuracoes = 'configuracoes'`)
- Modify:
  - `app/Modules/Usuario/Models/Usuario.php` (cast `bloqueado_ate` → `datetime`, fora do `$fillable`);
  - `app/Modules/Auth/Controllers/LoginController.php`;
  - `app/Http/Middleware/VerificarSituacaoDaConta.php`;
  - `app/Modules/Auth/Controllers/RedefinirSenhaController.php`;
  - `app/Modules/Auditoria/Enums/DescricaoAtividade.php`;
  - `app/Modules/Auditoria/Narrador/FrasesManuais.php`;
  - `app/Modules/Seguranca/Enums/TipoAviso.php`.
- Test: `tests/Feature/Seguranca/BloqueioDeContaTest.php`

**Interfaces:**
- Produces:
  - `Usuario::estaBloqueado(): bool` (`bloqueado_ate` no futuro).
  - `BloqueioDeConta::MINUTOS = 10`.
  - `BloqueioDeConta::bloquear(Usuario $usuario, OrigemDoBloqueio $origem): void`:
    - grava `bloqueado_ate = now()+10min`;
    - trilha `activity('acessos')`, `DescricaoAtividade::ContaBloqueadaPorErrosDeCodigo`, com
      `properties.origem`;
    - log no canal `seguranca` com `evento='seguranca.conta_bloqueada'`, `usuario_id`, `rede_id` e
      `origem`;
    - e-mails, só se `Cache::add("aviso-bloqueio:{id}", 1, 3600)` (1 por hora por pessoa):
      `avisarUsuario(TipoAviso::ContaBloqueadaPorErros)` e
      `avisarAdminsDaRede(TipoAviso::ContaDeUsuarioBloqueada, ['usuario' => nome], excetoUsuarioId: id)`;
    - falhas de aviso são reportadas e não derrubam nada.
  - `BloqueioDeConta::liberar(Usuario $usuario): void` (zera `bloqueado_ate`).
  - `BloqueioDeConta::mensagem(Usuario $usuario): string` (o texto fixo, com o horário no fuso de
    `config('auditoria.fuso')`).
  - `DescricaoAtividade::ContaBloqueadaPorErrosDeCodigo = 'Conta bloqueada por 10 minutos por erros no código'`,
    incluída em `tentativasDeEntrada()`, para virar ponto de atenção (`EntradaFalha`).
  - `TipoAviso::ContaBloqueadaPorErros`:
    - assunto: `Sua conta foi bloqueada por 10 minutos — Meu Negócio`;
    - texto: `Alguém tentou entrar ou confirmar uma ação na sua conta e errou o código do aplicativo 5 vezes. A conta ficou bloqueada por 10 minutos. Se não foi você, troque a senha.`
  - `TipoAviso::ContaDeUsuarioBloqueada`:
    - assunto: `Conta bloqueada por erros no código — Meu Negócio`;
    - texto: `Uma conta da sua rede ficou bloqueada por 10 minutos por erros no código do aplicativo. Ela libera sozinha.`
    - o nome da pessoa vai em `detalhes.usuario`, no molde do `UsuarioSuspenso`.

- [ ] **Step 1: Testes** em `BloqueioDeContaTest`:
  - **Ao bloquear:**
    - `test_bloquear_grava_trilha_log_e_avisa_pessoa_e_outros_admins`: e-mails só para a pessoa e
      os outros Admins da mesma rede; ninguém de outra rede.
    - `test_avisos_saem_no_maximo_uma_vez_por_hora`: bloquear duas vezes manda um e-mail por
      destinatário.
  - **No login:**
    - `test_senha_certa_durante_o_bloqueio_mostra_o_horario`: erro em `email` com o texto fixo e
      `HH:MM` do fuso de São Paulo.
    - `test_senha_errada_durante_o_bloqueio_mostra_credenciais_invalidas`.
    - `test_bloqueio_vence_sozinho`: com `travel(11)->minutes()`, entra.
  - **Sessões abertas:** `test_sessao_aberta_cai_durante_o_bloqueio` (GET dashboard → login com a
    mensagem; JSON → 401).
  - **Redefinir senha:** `test_redefinir_a_senha_libera_na_hora`.
  - **Auditoria:** `test_bloqueio_aparece_como_ponto_de_atencao` (relatório).
  - **Falha de envio:** `test_falha_de_envio_nao_derruba` (mailer que lança).
- [ ] **Step 2:** rodar `--filter=BloqueioDeContaTest` (FAIL).
- [ ] **Step 3:** implementar:
  - **Migration:** antes de rodar, conferir o alvo com `php artisan db:show`.
  - **Login:** depois do `Auth::validate` e da checagem de suspensão, `estaBloqueado()` devolve
    `withErrors(['email' => mensagem])`.
  - **`verificar.conta`:** encerra com `EncerramentoDeSessao` e a mensagem.
  - **Redefinir senha:** `liberar()` no callback do `Password::reset`.
  - Frase do narrador e casos dos enums.
- [ ] **Step 4:** PASS. Rodar também `--filter='Auditoria|Login|RedefinirSenha'`.
- [ ] **Step 5: Commit** `feat(seguranca): bloqueio de conta por 10 minutos com avisos e trilha`.

### Task 5: Gatilhos do bloqueio — login e "Confirme que é você"

**Files:**
- Modify:
  - `app/Modules/Auth/Controllers/DesafioDoisFatoresController.php`;
  - `app/Modules/Seguranca/Services/ConfirmacaoDeIdentidade.php` (`estourar`);
  - `app/Modules/Seguranca/Controllers/ConfirmacaoDeIdentidadeController.php`.
- Test: `tests/Feature/Seguranca/BloqueioDeContaTest.php`

**Interfaces:**
- Consumes: `BloqueioDeConta::bloquear` e `OrigemDoBloqueio` (Task 4).

- [ ] **Step 1: Testes:**
  - `test_quinto_erro_no_login_bloqueia`: a pendência estoura, a conta fica bloqueada
    (`origem=login`) e o login seguinte, com a senha certa, mostra o horário.
  - `test_quinto_erro_na_confirmacao_encerra_e_bloqueia`: o 5º erro faz logout, redireciona ao
    login com a mensagem do bloqueio e grava `origem=confirmacao`.
  - `test_confirmacao_exigida_por_risco_segue_a_mesma_regra` (com `area_logada` ativo e a confirmação
    exigida pela sessão).
  - `test_senha_errada_de_quem_nao_tem_2fa_tambem_bloqueia`.
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** implementar:
  - quando `registrarErro()` devolve `false` no desafio, chamar `bloquear(Login)` antes de
    `voltarAoLogin`, com a mensagem do bloqueio;
  - `estourar()` chama `bloquear(Confirmacao)` antes do evento, e o controller usa a mensagem do
    bloqueio no redirect;
  - o ouvinte `ResponderAAutomacao::aoEstourarConfirmacao` **fica como está**.
- [ ] **Step 4:** PASS. Rodar também `--filter='ConfirmacaoDeIdentidade|DoisFatoresLogin|ResponderAAutomacao'`.
- [ ] **Step 5: Commit** `feat(seguranca): cinco erros no login ou na confirmacao bloqueiam a conta`.

### Task 6: Janela das Configurações — contador, bloqueio e componente

**Files:**
- Modify:
  - `app/Modules/Seguranca/Services/ConfiguracoesDeSeguranca.php`;
  - `app/Modules/Seguranca/Controllers/ConfiguracoesDeSegurancaController.php`;
  - `app/Modules/Seguranca/Services/ConfirmacaoDeIdentidade.php`;
  - `resources/js/seguranca-configuracoes.js`.
- Test: `tests/Feature/Seguranca/ConfiguracoesDeSegurancaTest.php`

**Interfaces:**
- Produces:
  - `ConfirmacaoDeIdentidade::registrarErroDeCodigo(Usuario $usuario, OrigemDoBloqueio $origem): ResultadoConfirmacao`.
    Usa o mesmo `RateLimiter` de `tentar()`, devolve `Recusada` ou `Estourada` e, no estouro, segue o
    caminho de `estourar()` com a origem dada.
  - **422 do código recusado:** passa a trazer `restantes` (int) no JSON, além de
    `errors.codigo`.
  - **Estourada:** logout + invalidate. A resposta é `401 {"message": <mensagem do bloqueio>, "encerrada": true}`.
- Consumes: `montarCodigo` (Task 1), por `import` dentro de `seguranca-configuracoes.js`.

- [ ] **Step 1: Testes:**
  - `test_erros_nas_configuracoes_somam_no_contador_da_confirmacao`: 2 erros na tela de
    confirmação e mais 3 no PATCH. O 5º devolve 401 `encerrada`, a conta fica bloqueada com
    `origem=configuracoes` e o usuário fica deslogado.
  - `test_recusa_traz_tentativas_restantes`: o primeiro erro devolve `restantes=4`.
  - `test_sessao_encerrada_responde_401_json` (Review Focus 2): com a conta bloqueada em outro lugar,
    o PATCH devolve 401.
  - `test_codigo_com_espaco_muda_a_configuracao`.
  - Os testes que já existem continuam verdes (código já usado, recuperação recusada etc.).
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** implementar:
  - o service chama `registrarErroDeCodigo(..., Configuracoes)` quando `conferirCodigo` não é
    `Valido`;
  - num acerto, `RateLimiter::clear` no mesmo contador, como em `tentar()`;
  - JS:
    - troca o campo da janela pelo componente (`montarCodigo`); `aoCompletar` →
      `Swal.clickConfirm()`;
    - o 422 mostra o erro e o texto fixo das tentativas a partir de `restantes`;
    - o 401 com `encerrada` mostra a mensagem e vai para `/login`;
  - sem ajuda nem recuperação na janela.
- [ ] **Step 4:** PASS. `npm run build`.
- [ ] **Step 5: Commit** `feat(seguranca): janela das configuracoes com o codigo em 6 espacos e o bloqueio`.

### Task 7: Modos do item "2FA para exportar"

**Files:**
- Create: `app/Modules/Tenant/Migrations/2026_12_20_300002_add_exigir_2fa_exportar_modo_to_redes_table.php`
  (`string('exigir_2fa_exportar_modo', 20)->default('janela')`)
- Create: `app/Modules/Seguranca/Enums/ModoExportacao.php` (`Janela = 'janela'`, `CadaDownload = 'cada_download'`, `rotulo(): string`)
- Create: `app/Modules/Seguranca/Configuracoes/ItemComModos.php`
- Create: `app/Modules/Seguranca/Requests/AlterarModoRequest.php`
- Modify:
  - `app/Modules/Tenant/Models/Rede.php` (cast para `ModoExportacao`);
  - `app/Modules/Seguranca/Configuracoes/Itens/DoisFatoresParaExportar.php`;
  - `ConfiguracoesDeSeguranca.php`;
  - `ConfiguracoesDeSegurancaController.php`;
  - `routes/web.php`;
  - `app/Modules/Seguranca/Views/configuracoes.blade.php`;
  - `resources/js/seguranca-configuracoes.js`;
  - `DescricaoAtividade.php`;
  - `FrasesManuais.php`.
- Test: `tests/Feature/Seguranca/ModoDaExportacaoTest.php`

**Interfaces:**
- Produces:
  - Interface `ItemComModos`:
    - `modos(): array<string,string>` (valor → rótulo);
    - `modo(Rede $rede): string`;
    - `definirModo(Rede $rede, string $modo): void`.
    Implementada por `DoisFatoresParaExportar`. Rótulos: `janela` → `Uma vez a cada 15 minutos`;
    `cada_download` → `A cada download`.
  - `ConfiguracoesDeSeguranca::alterarModo(Usuario $autor, string $chave, string $modo, string $codigo): array{item: ItemDeSeguranca&ItemComModos, mudou: bool}`.
    Mesmas recusas de `alterar`. Recusas extras com 422 em `configuracao`:
    - item sem modos (404);
    - modo fora da lista;
    - item desligado: `Ligue o item antes de escolher como o código é pedido.`
  - Rota `PATCH seguranca/configuracoes/{chave}/modo`, nome `seguranca.configuracoes.modo`,
    `throttle:5,1,configuracoes-seguranca`, autorização `configurarSeguranca`.
  - `DescricaoAtividade::ModoDaExportacaoAlterado = 'Mudou como o código é pedido para exportar'`,
    com `properties.de` e `properties.para`. O aviso é o
    `TipoAviso::ExigenciaDoisFatoresExportarAlterada`, para os outros Admins.
  - **Textos do ⓘ** em `DoisFatoresParaExportar` (verbatim do protótipo, aba 6):
    - `oQueMuda()`, três estados:
      - `Desligado: para exportar, o sistema pede a senha ou o código do aplicativo. A confirmação vale por 15 minutos neste navegador.`
      - `Ligado — a cada 15 minutos: só o código do aplicativo, nunca a senha. Depois dele, a pessoa exporta à vontade por 15 minutos neste navegador.`
      - `Ligado — a cada download: cada download pede um código novo do aplicativo. No extrato, o código é pedido na hora de baixar o arquivo; pedir a exportação não pede.`
    - `comoFunciona()`: `Vale para extrato de conta (planilha) e relatório de auditoria (planilha e PDF). Com o item ligado, quem não tem a verificação não exporta até configurar no Meu Perfil.`

- [ ] **Step 1: Testes** em `ModoDaExportacaoTest`:
  - `test_modo_padrao_e_a_cada_15_minutos`;
  - `test_admin_troca_o_modo_com_codigo_valido` (coluna, trilha com `de`/`para` e e-mail só aos
    outros Admins);
  - um teste por recusa: sem 2FA, código errado, código já usado, código de recuperação, senha, modo
    inválido, item desligado;
  - `test_quem_nao_e_admin_recebe_403`;
  - `test_admin_de_outra_rede_nao_altera`;
  - `test_tela_mostra_os_modos_e_o_info_dos_tres_estados`;
  - `test_modos_ficam_desabilitados_com_o_item_desligado`;
  - `test_modo_nao_muda_a_nota`.
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** implementar:
  - **View:** bloco "Como pedir o código" com os radios, como no protótipo (aba 6);
  - **JS:** trocar o radio abre a janela com o componente
    (`Pedir o código a cada download?` / `Pedir o código uma vez a cada 15 minutos?`) e faz o PATCH
    do modo; Cancelar volta o radio;
  - **Migration:** conferir o alvo com `db:show`.
- [ ] **Step 4:** PASS. `npm run build`.
- [ ] **Step 5: Commit** `feat(seguranca): escolha de como o codigo e pedido para exportar`.

### Task 8: Barreira "a cada download"

**Files:**
- Create: `app/Modules/Seguranca/Support/PasseDeDownload.php`
- Modify:
  - `app/Http/Middleware/ExigirDoisFatoresParaExportar.php`;
  - `app/Modules/Seguranca/Services/ConfirmacaoDeIdentidade.php`;
  - `app/Modules/Seguranca/Controllers/ConfirmacaoDeIdentidadeController.php`;
  - `resources/views/layouts/app.blade.php` e `resources/views/layouts/auth.blade.php` (meta);
  - `public/js/mn-admin.js` (download automático).
- Test: `tests/Feature/Seguranca/ExportacaoACadaDownloadTest.php`

**Interfaces:**
- Produces:
  - `PasseDeDownload`:
    - `ROTAS = ['contas.exportacoes.baixar', 'auditoria.exportar', 'auditoria.pdf']`;
    - `VALIDADE_MINUTOS = 5`;
    - `pedir(Request $request): void`: guarda a `fullUrl()` pedida e o horário;
    - `emitir(Request $request): void`: chamado só num acerto por `codigo`/`recuperacao`, com pedido
      fresco; transforma o pedido em passe `{url, expira}`;
    - `consumir(Request $request): bool`: só a mesma `fullUrl()` e dentro da validade; apaga ao usar.
- Comportamento do middleware com o item ligado e `ModoExportacao::CadaDownload`:
  - `contas.exportar` → `$next` (segue só o `confirmar.identidade`);
  - rotas de `ROTAS`:
    - `consumir()` → `$next`;
    - senão, `pedir()` e `ConfirmacaoDeIdentidade::pedir()`, **mesmo com a janela de 15 min
      aberta**;
  - modo `Janela` → exatamente como hoje.
- **Depois de confirmar, o arquivo baixa sem clicar de novo** (spec, seção 6). O controller volta
  para a página anterior (o destino que já existe; sem destino, o painel) com o flash
  `download_automatico` = a URL do passe.
  - **Layouts:** `app` e `auth` imprimem `<meta name="download-automatico" content="…">` quando o
    flash existe.
  - **`public/js/mn-admin.js`:** se o meta existir, faz `window.location.assign(url)` uma vez. O
    arquivo baixa e a pessoa continua na tela de onde pediu; sem script inline.
  - **Sucesso:** `Identidade confirmada. O download vai começar.`
  - **Sem JS, ou se não começar:** o mesmo flash traz um botão `Baixar o arquivo` (`btn`) com a URL
    do passe.

- [ ] **Step 1: Testes:**
  - `test_cada_download_pede_codigo_mesmo_com_janela_aberta`;
  - `test_codigo_vale_um_download_so`;
  - `test_passe_nao_serve_para_outro_arquivo` (outro `dia` ou formato);
  - `test_passe_expira_em_5_minutos`;
  - `test_senha_nao_gera_passe`;
  - `test_codigo_digitado_em_outra_acao_nao_gera_passe`;
  - `test_mesmo_codigo_no_mesmo_intervalo_nao_gera_segundo_passe` (Review Focus 1);
  - `test_pedir_o_extrato_segue_a_confirmacao_normal`;
  - `test_modo_janela_continua_como_hoje`;
  - `test_depois_de_confirmar_volta_com_o_download_automatico`: o redirect vai à página anterior,
    a sessão tem `download_automatico` igual à URL pedida e a página mostra o meta e o botão
    `Baixar o arquivo`;
  - as quatro rotas cobertas.
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** implementar:
  - `tentar()` chama `PasseDeDownload::emitir` quando confere por segundo fator;
  - o controller escolhe o flash e o `download_automatico` quando existe passe emitido;
  - prova por clique na Task 10: o arquivo baixa e a tela de origem continua aberta.
- [ ] **Step 4:** PASS. Rodar também `--filter='ExportacaoExigeDoisFatores|Conta|Auditoria'`.
- [ ] **Step 5: Commit** `feat(seguranca): exportacao com codigo a cada download`.

### Task 9: Ativar no Meu Perfil — senha primeiro, código depois

**Files:**
- Modify: `app/Modules/Usuario/Views/_dois-fatores.blade.php` (formulário `data-form-2fa="confirmar"`)
- Modify: a view do Meu Perfil, para `@push('js') @vite('resources/js/codigo-verificacao.js')`
- Test: `tests/Feature/Usuario/DoisFatoresPerfilTest.php`

- [ ] **Step 1: Testes:**
  - `test_confirmar_pede_senha_antes_do_codigo`: no HTML, `name="senha_2fa"` vem antes de
    `data-codigo-verificacao`, e o componente traz `data-exige-campo` com o id da senha.
  - Os testes que já existem de confirmar continuam verdes.
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** reordenar como no protótipo (aba 5): passo 1 senha, passo 2 componente. O erro do
  código vai para o status do componente; o erro da senha continua no campo. Enter na senha envia
  o formulário.
- [ ] **Step 4:** PASS.
- [ ] **Step 5: Commit** `feat(usuario): ativar o 2FA com a senha primeiro e o codigo em 6 espacos`.

### Task 10: Documentação e prova por clique

**Files:**
- Create: `docs/ADR/0031-codigo-2fa-modos-da-exportacao-e-bloqueio.md` (+ linha no índice
  `docs/ADR/README.md`)
- Modify:
  - `.claude/rules/modulos/seguranca.md`;
  - `.claude/rules/modulos/auth.md`;
  - `.claude/rules/ui-duralux.md` (regra do "Voltar" botão + o componente de código);
  - `.claude/rules/javascript-telas.md` (componente);
  - `CLAUDE.md` (bullets de 2FA/confirmação: bloqueio e modos; tabela `usuarios`/`redes`; contagem
    de testes).

- [ ] **Step 1: ADR-0031.** Contexto, decisões (spec seções 5–7), consequências e a mudança em
  relação ao ADR-0028: o 5º erro passa a também bloquear a conta.
- [ ] **Step 2:** atualizar as regras e o CLAUDE.md. Rodar `bash bin/sync-devkit.sh` e depois
  `--check`.
- [ ] **Step 3: Porta completa:**
  - suíte inteira, sozinha;
  - Pint `--test`;
  - PHPStan;
  - pacote GuardaBot;
  - devkit.
- [ ] **Step 4: Prova por clique**, feita pelo controlador. Em navegador real, com um navegador por
  pessoa:
  - as quatro telas: digitar, colar, apagar, o sexto dígito envia uma vez e o erro limpa e mostra o
    que resta;
  - a ajuda chama a atenção no 2º erro;
  - o 5º erro bloqueia: mensagem com o horário e redefinir libera;
  - troca de modo, e "a cada download" pedindo um código por arquivo;
  - no fim, restaurar o banco local.
- [ ] **Step 5: Commit** `docs(seguranca): ADR-0031 e regras do codigo, modos e bloqueio`.
