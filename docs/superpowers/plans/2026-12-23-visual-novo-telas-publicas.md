# Visual novo das telas públicas: plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Dar à página inicial e às 9 telas de entrada a linguagem visual nova aprovada, sem mudar nenhuma regra de negócio nem de segurança.

**Architecture:** As telas de entrada continuam em Blade com Bootstrap e o tema carregados (as peças compartilhadas com o painel dependem deles); o visual novo é uma camada de CSS própria (`public/css/mn-entrada.css`) com escopo em `body.mn-entrada`, mais um JS pequeno (`public/js/mn-entrada.js`) para "Mostrar" a senha e as regras ao vivo. O layout `layouts/auth` ganha um painel azul por tela (seção Blade) e uma etiqueta para o celular. A página inicial segue em Tailwind 4 via Vite (`landing.css` + `landing.js`), servida por um controller que lê os planos do banco.

**Tech Stack:** PHP 8.3 / Laravel 13, Blade, Bootstrap 5 + Duralux (só nas telas de entrada), Tailwind 4 + Vite (página inicial), PHPUnit em Postgres 18 no container.

**Spec:** `docs/superpowers/specs/2026-12-23-visual-novo-telas-publicas-design.md`. Leia a spec inteira antes de cada tarefa: os textos de tela estão lá, e o plano não os repete quando a spec já os fixa.

## Global Constraints

- Tudo roda no container: testes `docker exec meu-negocio-app php artisan test --filter=<Nome>`; Pint `docker exec meu-negocio-app vendor/bin/pint`. Node só no host: `npm run build`.
- Todo `<script>` inline leva `@nonce`; nenhum atributo `on*=`; nenhuma origem nova na CSP (`BladeLintTest`, `CabecalhosSegurancaTest`).
- Valores visuais exatamente os da spec, seção 3 (cores, fontes Bricolage Grotesque + Hanken Grotesk, cartão 540 px / canto 28 px, campo 56 px / canto 16 px, botão principal 58 px em pílula, secundário 50 px, quebra em 992 px).
- Texto de leitura ≥ 15 px; etiquetas e títulos de grupo ≥ 12 px; alvo principal ≥ 44 px; nada rola para o lado a 390 px.
- Ações secundárias e saídas são **botões**. As saídas mantêm a marcação `class="btn btn-light w-100"` (o `DoisFatoresLoginTest` confere essa string antes de "Voltar para o login"); a camada nova as desenha pelo seletor `.mn-entrada .btn-light`. Botão secundário suave = `btn mn-btn-suave`; principal = `btn btn-primary` (redesenhado pela camada).
- Textos fixos: os da spec. Os marcados **[teste]** na spec não mudam.
- Página inicial: sem "GitHub", sem "código aberto", sem "CPF", sem "robô", sem depoimento ou número inventado de clientes.
- `<x-codigo-verificacao>`, `<x-ajuda-codigo>` e `public/js/mn-admin.js` não mudam (servem ao painel). Ajuste visual deles só por CSS com escopo `.mn-entrada`.
- Regras intocadas: mensagem genérica do esqueci a senha (ADR-0020), GuardaBot/Turnstile nas mesmas posições, throttles, fluxos do 2FA e do computador autorizado.
- Commits `tipo(modulo): mensagem` em português, terminando com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Branch `feat/visual-novo-telas-publicas`.

## Review Focus

1. **E-mail longo** ("Confira seu e-mail", "Conta: …" na redefinição, "Enviamos um link para …" na confirmação de e-mail) a 390 px: o texto quebra dentro do cartão (`overflow-wrap: anywhere`), sem rolar para o lado. → Tarefas 4 e 5, conferência no navegador com um e-mail de 60 caracteres.
2. **Erro de validação** (e-mail já usado, senhas diferentes, credencial inválida): mensagem embaixo do campo, borda vermelha, `aria-invalid="true"`, valores digitados mantidos (menos a senha). → Testes nas Tarefas 2 e 3.
3. **Sem JavaScript:** o botão "Mostrar" fica escondido (`hidden` no HTML, o JS revela); a lista de regras é só texto; as abas do "Por dentro" mostram os quatro painéis. → Asserts nas Tarefas 2, 3 e 6.
4. **Tabela `planos` sem Grátis ou sem Pro** (banco novo, seed não rodou): a página inicial responde 200, a seção Planos e a pergunta "Quantas pessoas podem usar?" somem. → Teste na Tarefa 7.
5. **Gerenciador de senhas e preenchimento automático:** `autocomplete` certo em cada campo (`username`/`email`, `current-password`, `new-password`, `name`, `organization`). → Asserts nas Tarefas 2, 3 e 4.

---

### Task 1: Layout das telas de entrada e camada visual

**Files:**
- Create: `public/css/mn-entrada.css`
- Create: `public/js/mn-entrada.js` (só o esqueleto `onReady`; os comportamentos chegam nas Tarefas 2 e 3)
- Create: `resources/views/components/entrada/lista.blade.php`, `passos.blade.php`, `recado.blade.php`, `saida.blade.php`
- Modify: `resources/views/layouts/auth.blade.php` (reescrita)
- Modify: `.claude/rules/ui-duralux.md` (novo item "Telas de entrada")
- Test: `tests/Feature/Auth/LayoutDeEntradaTest.php`

**Interfaces:**
- Produces (layout): a view define `@section('painel')` (miolo do painel azul: `<h2>` + listas/passos + `<x-entrada.recado>`) e `@section('etiqueta', '…')` (texto da etiqueta no celular). Sem `painel`, o painel mostra só o logo. `@section('sem-voltar-ao-site')` continua: tira o link do logo (painel e topo do celular). `<body class="mn-entrada">`.
- Produces (componentes):
  - `<x-entrada.lista titulo="No dia a dia" :itens="['…', '…']" />`: título de grupo em caixa alta + lista com ✓.
  - `<x-entrada.passos :passos="['…', '…', '…']" :atual="0" />`: passos numerados; índices `< atual` com ✓ verde, `== atual` destacado (`aria-current="step"`).
  - `<x-entrada.recado titulo="…">texto</x-entrada.recado>`: cartão translúcido no rodapé do painel.
  - `<x-entrada.saida>…botão(ões)…</x-entrada.saida>`: linha "ou" + o slot.
- Produces (CSS): classes `.mn-entrada-campo` (envoltório de campo com ícone), `.mn-btn-suave`, `.mn-regras` (lista de regras; `li.ok`), `.mn-quebra` (`overflow-wrap:anywhere`).

- [ ] **Step 1: Write the failing test**

```php
class LayoutDeEntradaTest extends TestCase
{
    use CriaTenant; use RefreshDatabase;

    public function test_tela_de_entrada_usa_o_layout_novo(): void
    {
        $this->get(route('login'))->assertOk()
            ->assertSee('class="mn-entrada"', false)
            ->assertSee('css/mn-entrada.css', false)
            ->assertSee('js/mn-entrada.js', false)
            ->assertSee('fonts.googleapis.com/css2?family=Bricolage+Grotesque', false)
            ->assertDontSee('auth-minimal-wrapper', false);
    }

    public function test_logo_leva_a_pagina_inicial_fora_das_telas_sem_saida(): void
    {
        $this->get(route('login'))->assertSee('href="'.route('home').'"', false);
    }

    public function test_tela_sem_voltar_ao_site_nao_tem_link_para_a_pagina_inicial(): void
    {
        // usa a troca de senha obrigatoria (ja tem @section('sem-voltar-ao-site'))
        // siga o arranjo de tests/Feature/Seguranca/TelaDeTrocaDeSenhaTest.php para chegar a tela
        $resposta = /* GET route('senha.trocar') como usuario que precisa trocar */;
        $resposta->assertOk()->assertDontSee('href="'.route('home').'"', false)->assertDontSee('Voltar ao site');
    }

    public function test_aviso_de_sucesso_aparece_no_cartao(): void
    {
        $this->withSession(['sucesso' => 'Tudo certo por aqui.'])
            ->get(route('login'))->assertSee('Tudo certo por aqui.')->assertSee('role="alert"', false);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker exec meu-negocio-app php artisan test --filter=LayoutDeEntradaTest`
Expected: FAIL (`mn-entrada` não existe).

- [ ] **Step 3: Rewrite `resources/views/layouts/auth.blade.php` and create the CSS, JS and components**

Estrutura da spec, seção 4: duas colunas ≥ 992 px (painel ~38% / cartão), tela limpa < 992 px (logo no alto, `@yield('etiqueta')` como pílula, sem painel nem cartão). Mantenha do layout de hoje: `csrf-token`, `download-automatico` (meta e botão no aviso de sucesso), `@yield('titulo')`, os avisos `sucesso`/`erro` (agora no alto do cartão, com `role="alert"`), `theme.min.css`, `bootstrap`, `mn-tipografia.css`, `mn-admin.js` e `@stack('js')`. Carregue `mn-entrada.css` **depois** de `mn-tipografia.css` e `mn-entrada.js` depois de `mn-admin.js`, os dois por `asset()` + `?v={{ filemtime(...) }}`, mais o `<link>` das fontes (mesma URL da página inicial de hoje). Some a seta "Voltar ao site" do canto. O logo do painel é branco translúcido; o do celular é o colorido (`partials.logo-mark`). Os seletores da camada copiam a especificidade dos do tema quando precisam vencê-los (veja o cabeçalho de `mn-tipografia.css`); o botão do tema vem em caixa alta de 13 px e precisa voltar a 17/16 px sem caixa alta dentro de `.mn-entrada`. Respeite `prefers-reduced-motion`.

- [ ] **Step 4: Run the test and the whole Auth/Seguranca suites**

Run: `docker exec meu-negocio-app php artisan test --filter='LayoutDeEntradaTest|Auth|Seguranca'`
Expected: PASS (as 9 telas ainda com o conteúdo antigo, dentro do layout novo).

- [ ] **Step 5: Add the rule to `.claude/rules/ui-duralux.md`**

Um item "Telas de entrada (`layouts/auth`)": camada `mn-entrada.css` com escopo `.mn-entrada`; seções `painel`/`etiqueta`; componentes `x-entrada.*`; saída no fim do cartão com `<x-entrada.saida>` e `btn btn-light w-100`; em tela pública, segurança = controle de acesso (nunca dados guardados nem defesas).

- [ ] **Step 6: Pint, lint e commit**

Run: `docker exec meu-negocio-app vendor/bin/pint && docker exec meu-negocio-app php artisan test --filter=BladeLintTest` → PASS.
`git commit -m "feat(auth): layout novo das telas de entrada"`

---

### Task 2: Login e o botão "Mostrar" a senha

**Files:**
- Create: `resources/views/components/entrada/campo.blade.php`
- Modify: `app/Modules/Auth/Views/login.blade.php`, `public/js/mn-entrada.js`
- Test: `tests/Feature/Auth/LoginTest.php` (casos novos)

**Interfaces:**
- Consumes: layout e `x-entrada.*` da Tarefa 1.
- Produces: `<x-entrada.campo name="password" id="password" label="Senha" type="password" icone="cadeado" autocomplete="current-password" :mostrar="true" />`. Atributos: `name`, `id` (padrão = `name`), `label`, `type` (padrão `text`), `icone` (`envelope|cadeado|pessoa|loja`), `autocomplete`, `value` (padrão `old(name)`; nunca para `password`), `mostrar` (bool), `descricao` (id extra para `aria-describedby`), e os atributos restantes (`required`, `autofocus`, `minlength`, `readonly`) repassados ao `<input>`. Erro: `$errors->first(name)` vira `is-invalid` + `aria-invalid="true"` + `<div id="{id}-erro" class="invalid-feedback">`, ligado por `aria-describedby`.
- Produces (JS): botão `<button type="button" data-mostrar-senha="{id}" hidden aria-pressed="false" aria-label="Mostrar a senha">Mostrar</button>`; `mn-entrada.js` tira o `hidden` e alterna `type`, o texto ("Mostrar"/"Esconder"), `aria-pressed` e `aria-label` ("Mostrar a senha"/"Esconder a senha").

- [ ] **Step 1: Write the failing tests**

```php
public function test_login_tem_rotulos_e_preenchimento_automatico(): void
{
    $this->get(route('login'))->assertOk()
        ->assertSee('for="email"', false)->assertSee('autocomplete="username"', false)
        ->assertSee('for="password"', false)->assertSee('autocomplete="current-password"', false)
        ->assertSee('Que bom te ver de novo')->assertSee('Esqueci minha senha')
        ->assertSee('Criar conta grátis')->assertSee('Voltar ao site')
        ->assertSee('Quem decide o acesso é você');
}

public function test_botao_mostrar_nasce_escondido_ate_o_js(): void
{
    $this->get(route('login'))->assertSee('data-mostrar-senha="password" hidden', false);
}

public function test_credencial_invalida_aparece_embaixo_do_campo(): void
{
    // POST route('login') com senha errada (veja os casos de recusa ja existentes no arquivo)
    // seguir o redirect: a resposta mostra "Credenciais inválidas." e aria-invalid="true", e mantem o e-mail digitado
}
```

- [ ] **Step 2: Run to verify they fail**

Run: `docker exec meu-negocio-app php artisan test --filter=LoginTest` → os três casos novos FAIL.

- [ ] **Step 3: Create `x-entrada.campo`, rewrite `login.blade.php` (spec 5.1) and add the "Mostrar" handler to `mn-entrada.js`**

Painel com `<x-entrada.lista>` (dois grupos) e `<x-entrada.recado>`; etiqueta da spec. `<x-guarda-bot::protecao />` logo antes do botão "Entrar", como hoje. "Esqueci minha senha" e "Criar conta grátis" são `<a class="btn mn-btn-suave">` lado a lado (empilhados < 992 px); "Voltar ao site" dentro de `<x-entrada.saida>`. Listener delegado em `document` (o `click` em `[data-mostrar-senha]`), sem depender de `DOMContentLoaded` para o clique.

- [ ] **Step 4: Run to verify they pass**

Run: `docker exec meu-negocio-app php artisan test --filter='LoginTest|TurnstileTest|RateLimitTest|IntegracaoTest|DoisFatoresLoginTest'` → PASS.

- [ ] **Step 5: Clique real**

Run: `npm run build` e, com o app em `http://localhost:8080`, `node .claude/skills/validar-implementacao/scripts/smoke.cjs "/login"` e `... --mobile "/login"` → sem erro de console nem de CSP. Dirija o navegador: clicar em "Mostrar" troca o campo para texto e o botão para "Esconder"; a 390 px a página não rola para o lado.

- [ ] **Step 6: Commit**

`git commit -m "feat(auth): login no visual novo, com botao para mostrar a senha"`

---

### Task 3: Cadastro e as regras da senha ao vivo

**Files:**
- Create: `resources/views/components/entrada/regras-senha.blade.php`
- Modify: `app/Modules/Auth/Views/registrar.blade.php`, `public/js/mn-entrada.js`
- Modify: `tests/Feature/Auth/SenhaForteTest.php` (só o assert do texto antigo `'mín. 10 caracteres'`)
- Test: `tests/Feature/Auth/RegistroTest.php` (casos novos)

**Interfaces:**
- Consumes: `x-entrada.campo` (Tarefa 2).
- Produces: `<x-entrada.regras-senha id="regras-da-senha" campo="password" />` → `<ul id="regras-da-senha" class="mn-regras" data-regras-senha="password" aria-live="polite">` com `<li data-regra="tamanho">10 caracteres ou mais</li>` e `<li data-regra="mistura">Letras e números</li>`. O campo de senha aponta para a lista por `descricao="regras-da-senha"`. `mn-entrada.js`: a cada `input` no campo `#{campo}`, `tamanho` = comprimento ≥ 10 e `mistura` = `/\p{L}/u` e `/\d/` — as mesmas regras do servidor (`RegraDeSenha::defaults()`, ADR-0030) — alternam `li.ok`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_cadastro_tem_os_campos_rotulados_na_ordem_da_spec(): void
{
    $this->get(route('registrar'))->assertOk()->assertSeeInOrder(
        ['Seu nome', 'Nome do seu negócio', 'E-mail', 'Crie uma senha', '10 caracteres ou mais', 'Letras e números', 'Repita a senha', 'Criar minha conta', 'Já tenho conta', 'Voltar ao site'])
        ->assertSee('autocomplete="name"', false)->assertSee('autocomplete="organization"', false)
        ->assertSee('autocomplete="new-password"', false)->assertSee('minlength="10"', false)
        ->assertSee('data-regras-senha="password"', false)->assertSee('Sem cartão de crédito');
}

public function test_erro_de_validacao_mostra_mensagem_e_mantem_os_campos(): void
{
    // POST route('registrar') com e-mail ja cadastrado e senhas diferentes; seguir o redirect:
    // aparecem as mensagens dos dois campos, aria-invalid="true", e os valores de nome/negocio/e-mail continuam preenchidos
}
```

- [ ] **Step 2: Run to verify they fail**

Run: `docker exec meu-negocio-app php artisan test --filter=RegistroTest` → os casos novos FAIL.

- [ ] **Step 3: Create `x-entrada.regras-senha`, rewrite `registrar.blade.php` (spec 5.2) and add the rules handler**

Campo `empresa` com rótulo "Nome do seu negócio" e ícone `loja`. Troque em `SenhaForteTest` o `assertSee('mín. 10 caracteres', false)` do cadastro por `assertSee('10 caracteres ou mais')`; o `minlength="10"` fica.

- [ ] **Step 4: Run to verify they pass**

Run: `docker exec meu-negocio-app php artisan test --filter='RegistroTest|SenhaForteTest|TurnstileTest'` → PASS.

- [ ] **Step 5: Clique real**

`npm run build`; dirija o navegador em `/registrar`: digitar `abc` deixa as duas regras apagadas; `abc123` acende "Letras e números"; `abcdef1234` acende as duas. Sem erro de console. A 390 px não rola para o lado.

- [ ] **Step 6: Commit**

`git commit -m "feat(auth): cadastro no visual novo, com as regras da senha ao vivo"`

---

### Task 4: Recuperação de senha (pedir o link, confira seu e-mail, senha nova)

**Files:**
- Modify: `app/Modules/Auth/Controllers/EsqueciSenhaController.php` (`sendResetLinkEmail`)
- Modify: `app/Modules/Auth/Views/esqueci-senha.blade.php`, `app/Modules/Auth/Views/redefinir-senha.blade.php`
- Test: `tests/Feature/Auth/RecuperacaoSenhaTest.php`

**Interfaces:**
- Consumes: `x-entrada.campo`, `x-entrada.regras-senha`, `x-entrada.passos`, `x-entrada.recado`, `x-entrada.saida`.
- Produces: `sendResetLinkEmail` grava `$request->session()->put('esqueci_senha.email', <e-mail validado>)` e devolve `back()->with('link_enviado', true)` — **em todos os casos** (conta existe, não existe, envio falhou), sem olhar o retorno de `Password::sendResetLink`. A flash `sucesso` sai. A view: `session('link_enviado')` → estado "confira seu e-mail" com `session('esqueci_senha.email')`; senão, estado "pedir" com `value = old('email', session('esqueci_senha.email'))`. "Enviar o link de novo" é `<a href="{{ route('senha.solicitar') }}" class="btn mn-btn-suave">`.

- [ ] **Step 1: Rewrite the three tests that read the old flash and add the new ones**

`test_pedido_envia_o_email_e_cria_o_token`, `test_email_inexistente_recebe_a_mesma_mensagem` e `test_falha_no_envio_nao_revela_que_o_email_existe` passam a conferir `assertSessionHas('link_enviado', true)` e `assertSessionHas('esqueci_senha.email', <e-mail digitado>)`. Novos:

```php
public function test_confirmacao_e_igual_com_e_sem_conta_e_com_falha_no_envio(): void
{
    // tres pedidos com followingRedirects(): e-mail cadastrado, nao cadastrado, cadastrado com Mail lancando TransportException
    // em cada pagina: assertSee('Confira seu e-mail'), assertSee('Se existir uma conta com'), assertSee(<e-mail digitado>),
    // assertSee('O link vale por 60 minutos'); e as tres, com o e-mail trocado por um marcador, sao identicas entre si
}

public function test_enviar_de_novo_volta_ao_formulario_com_o_email_preenchido(): void
{
    // depois do pedido, GET route('senha.solicitar'): estado "pedir" (assertSee('Enviar o link')), value="<e-mail>", sem 'Confira seu e-mail'
}

public function test_email_digitado_nao_vai_para_a_url(): void
{
    // o redirect do POST nao contem o e-mail (nem codificado) no Location
}

public function test_redefinicao_mostra_a_conta_como_texto_e_as_regras(): void
{
    // GET route('senha.redefinir.form', token) com ?email=: assertSee('Conta:'), assertSee(<e-mail>), input hidden name="email",
    // assertSee('data-regras-senha="password"', false), assertSee('autocomplete="new-password"', false), assertSee('Salvar a senha nova')
}
```

`test_tela_de_recuperacao_responde` continua conferindo "Esqueci minha senha": deixe esse texto no título da aba (`@section('titulo', 'Esqueci minha senha - Meu Negócio')`).

- [ ] **Step 2: Run to verify they fail**

Run: `docker exec meu-negocio-app php artisan test --filter=RecuperacaoSenhaTest` → os casos novos e reescritos FAIL.

- [ ] **Step 3: Change the controller and rewrite the two views (spec 5.3 e 5.4)**

Mantenha o `try/catch` interno do envio e o log de hoje. Painel das duas views: `<x-entrada.passos>` com os três passos da spec (`atual` 0 no pedido, 1 na confirmação, 2 na redefinição) e o recado "Senha nova". O e-mail exibido passa pelo `{{ }}` e leva `.mn-quebra`.

- [ ] **Step 4: Run to verify they pass**

Run: `docker exec meu-negocio-app php artisan test --filter='RecuperacaoSenhaTest|SenhaForteTest|BloqueioDeContaTest|IntegracaoTest'` → PASS.

- [ ] **Step 5: Clique real, com um e-mail longo**

`npm run build`; no navegador a 390 px e a 1280 px, pedir o link com `nome.sobrenome.bem.comprido.para.testar@clinicabemestar.com.br`: a confirmação quebra o e-mail dentro do cartão, sem rolar para o lado; "Enviar o link de novo" volta ao formulário preenchido; na redefinição (link do log de e-mail do dev), as regras acendem e "Mostrar" funciona.

- [ ] **Step 6: Commit**

`git commit -m "feat(auth): recuperacao de senha no visual novo, com a tela de confira seu e-mail"`

---

### Task 5: As outras cinco telas no layout novo

**Files:**
- Modify: `app/Modules/Auth/Views/dois-fatores.blade.php`, `app/Modules/Auth/Views/verificar-email.blade.php`
- Modify: `app/Modules/Seguranca/Views/trocar-senha.blade.php`, `computador-autorizacao.blade.php`, `computador-email.blade.php`
- Test: `tests/Feature/Auth/DoisFatoresLoginTest.php`, `tests/Feature/Auth/VerificacaoEmailTest.php`, `tests/Feature/Seguranca/TelaDeTrocaDeSenhaTest.php`, `tests/Feature/Seguranca/BarreiraDoComputadorTest.php`, `tests/Feature/Seguranca/ComputadorPorEmailTest.php` (um caso novo em cada)

**Interfaces:**
- Consumes: layout, `x-entrada.*`, `.mn-regras`, `.mn-quebra`.
- Produces: nada novo. Cada view ganha `@section('painel')` e `@section('etiqueta')` da spec (5.5 a 5.9) e a saída dentro de `<x-entrada.saida>`; o resto do conteúdo, os textos, os `data-*` e os formulários ficam como estão. Na troca de senha, a lista `.troca-regras` passa a usar o visual `.mn-regras` (o `<style>` inline da view sai; o script com nonce continua). No computador autorizado, o `atual` dos passos sai do `$estado` (`pedir`/`recusado` → 0, `esperando` → 1; `admin`/`admin-sem-link` usam os passos do Admin, `admin` → 1, `admin-sem-link` → 0).

- [ ] **Step 1: Write one failing test per screen**

```php
// DoisFatoresLoginTest
public function test_desafio_mostra_o_painel_do_codigo(): void
{ /* GET do desafio com pendencia valida: assertSee('Falta só o código do celular'), assertSee('O código muda a cada 30 segundos') */ }

// VerificacaoEmailTest
public function test_sair_e_entrar_com_outra_conta_e_um_botao(): void
{ /* GET route('verificacao.aviso'): assertSeeInOrder(['class="btn btn-light w-100"', 'Sair e entrar com outra conta'], false), assertSee('Falta só um passo') */ }

// TelaDeTrocaDeSenhaTest
public function test_troca_de_senha_mostra_o_painel_e_as_saidas_no_fim(): void
{ /* assertSee('Hora de criar uma senha nova'), assertSeeInOrder(['Salvar senha nova', 'Sair do sistema']) */ }

// BarreiraDoComputadorTest
public function test_pedido_mostra_o_passo_atual_no_painel(): void
{ /* estado "esperando": assertSee('aria-current="step"', false) no passo "O administrador aprova" */ }

// ComputadorPorEmailTest
public function test_link_do_email_mostra_o_painel_de_aprovacao(): void
{ /* estado "confirmar": assertSee('Aprovar um computador novo') */ }
```

- [ ] **Step 2: Run to verify they fail**

Run: `docker exec meu-negocio-app php artisan test --filter='test_desafio_mostra_o_painel_do_codigo|test_sair_e_entrar_com_outra_conta_e_um_botao|test_troca_de_senha_mostra_o_painel_e_as_saidas_no_fim|test_pedido_mostra_o_passo_atual_no_painel|test_link_do_email_mostra_o_painel_de_aprovacao'` → FAIL.

- [ ] **Step 3: Edit the five views (spec 5.5 a 5.9)**

- [ ] **Step 4: Run the full Auth and Seguranca suites**

Run: `docker exec meu-negocio-app php artisan test --filter='Auth|Seguranca|Usuario'` → PASS (o `Usuario` cobre o `x-ajuda-codigo` do Meu Perfil, que não pode ter mudado).

- [ ] **Step 5: Clique real**

`npm run build`; no navegador: o código de 6 caixas no desafio do login envia no 6º dígito; a tela de espera do computador autorizado consulta e mostra o spinner; a troca de senha acende as quatro regras. A 390 px, nenhuma rola para o lado. Sem erro de console.

- [ ] **Step 6: Commit**

`git commit -m "feat(seguranca): telas de codigo, e-mail, troca de senha e computador no visual novo"`

---

### Task 6: Página inicial, do cabeçalho ao "Como funciona"

**Files:**
- Create: `app/Http/Controllers/PaginaInicialController.php`
- Create: `resources/views/landing/` (partials por seção: `_cabecalho`, `_topo`, `_para-quem`, `_recursos`, `_por-dentro`, `_como-funciona`, e as da Tarefa 7)
- Modify: `routes/web.php:28`, `resources/views/landing.blade.php`, `resources/css/landing.css` (`@source '../views/landing/**/*.blade.php'`), `resources/js/landing.js`
- Test: `tests/Feature/PaginaInicialTest.php`; manter `tests/Feature/ExampleTest.php`

**Interfaces:**
- Produces: `PaginaInicialController::__invoke(): View|RedirectResponse`; logado → `redirect()->route('dashboard')`; visitante → `view('landing', ['planos' => Collection<string, Plano>])`, coleção `keyBy('slug')` só com `Plano::GRATIS` e `Plano::PRO`. A rota segue `->name('home')`.
- Produces (JS): `[data-abas]` com `[role="tab"][aria-controls]` e `[role="tabpanel"]`; sem JS, todos os painéis visíveis (o JS esconde os não selecionados e liga clique + setas esquerda/direita).

- [ ] **Step 1: Write the failing tests**

```php
class PaginaInicialTest extends TestCase
{
    use CriaTenant; use RefreshDatabase;

    protected function setUp(): void { parent::setUp(); $this->withoutVite(); }

    public function test_mostra_as_secoes_de_cima_na_ordem(): void
    {
        $this->get('/')->assertOk()->assertSeeInOrder([
            'Recursos', 'Por dentro', 'Controle de acesso', 'Planos', 'Dúvidas',
            '15 dias do plano Pro grátis, sem cartão', 'Tudo do seu negócio',
            'Feito para quem atende e vende todo dia', 'Do agendamento ao caixa, sem trocar de sistema',
            'E também', 'Veja como é usar no dia a dia', 'Comece em três passos']);
    }

    public function test_caixa_e_maquininha_levam_o_selo_pro(): void
    { /* o bloco "Caixa do dia" e as etiquetas "Taxa da maquininha por forma de pagamento" e "Recebíveis do cartão" contem o selo Pro (use um marcador estavel, ex.: data-pro) */ }

    public function test_abas_do_por_dentro_funcionam_sem_js(): void
    { /* quatro role="tabpanel", nenhum com o atributo hidden no HTML */ }

    public function test_nao_fala_de_github_dados_nem_defesas(): void
    {
        $this->get('/')->assertDontSee('GitHub')->assertDontSee('github.com', false)
            ->assertDontSee('código aberto')->assertDontSee('CPF')->assertDontSee('robô');
    }

    public function test_entrar_aparece_no_cabecalho_do_celular(): void
    { /* o link "Entrar" do cabecalho nao tem classe que o esconda abaixo de sm/md */ }
}
```

- [ ] **Step 2: Run to verify they fail**

Run: `docker exec meu-negocio-app php artisan test --filter='PaginaInicialTest|ExampleTest'` → os novos FAIL.

- [ ] **Step 3: Create the controller, point the route at it, and write the top half (spec 6.1 a 6.6)**

Vitrine e as quatro telas do "Por dentro" desenhadas em HTML/Tailwind, como no protótipo (`.superpowers/brainstorm/…/landing-v3b.html`, só como referência visual local). Ícones em SVG em linha, no estilo dos de hoje. Texto ≥ 15 px; os rótulos minúsculos da vitrine (`text-[10px]` de hoje) sobem para 12 px.

- [ ] **Step 4: Run to verify they pass**

Run: `docker exec meu-negocio-app php artisan test --filter='PaginaInicialTest|ExampleTest|LogoutTest'` → PASS.

- [ ] **Step 5: Clique real**

`npm run build`; `node .claude/skills/validar-implementacao/scripts/smoke.cjs "/"` e `--mobile "/"`; no navegador: as abas trocam por clique e por seta; o menu do celular abre; a 390 px a página não rola para o lado.

- [ ] **Step 6: Commit**

`git commit -m "feat(landing): topo, recursos e por dentro no visual novo"`

---

### Task 7: Página inicial, do "Controle de acesso" ao rodapé

**Files:**
- Create: `resources/views/landing/_controle-de-acesso.blade.php`, `_planos.blade.php`, `_duvidas.blade.php`, `_chamada.blade.php`, `_rodape.blade.php`
- Modify: `resources/views/landing.blade.php`
- Test: `tests/Feature/PaginaInicialTest.php`

**Interfaces:**
- Consumes: `$planos` (Tarefa 6). Preço formatado `R$ 79,90` a partir de `preco_por_licenca` (`number_format($v, 2, ',', '.')`; Grátis com preço 0 = "R$ 0"); pessoas = `max_usuarios`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_planos_vem_do_banco(): void
{
    $this->seed(PlanoSeeder::class);
    Plano::where('slug', Plano::PRO)->update(['preco_por_licenca' => 99.50, 'max_usuarios' => 20]);
    $this->get('/')->assertSee('R$ 99,50')->assertSee('por unidade, por mês')
        ->assertSee('Até 20 pessoas usando')->assertSee('No Pro, até 20.');
}

public function test_sem_planos_no_banco_a_pagina_responde_sem_a_secao(): void
{
    Plano::query()->delete(); // ou banco sem seed
    $this->get('/')->assertOk()->assertDontSee('Comece grátis. Cresça quando precisar.')
        ->assertDontSee('Quantas pessoas podem usar?')->assertSee('Pronto para organizar seu negócio?');
}

public function test_controle_de_acesso_fala_do_administrador(): void
{
    $this->get('/')->assertSee('Você decide quem entra e o que cada pessoa vê')
        ->assertSee('Desligar o acesso de alguém num clique')->assertSee('Nota 90 de 100');
}

public function test_duvidas_abrem_sem_js_e_a_primeira_vem_aberta(): void
{ /* seis <details>; o primeiro com o atributo open; textos das perguntas da spec 6.9 */ }

public function test_rodape_sem_github(): void
{ /* o rodape tem "Produto" e "Acesso", com "Controle de acesso" e "Criar conta", e nenhum link externo */ }
```

- [ ] **Step 2: Run to verify they fail**

Run: `docker exec meu-negocio-app php artisan test --filter=PaginaInicialTest` → os novos FAIL.

- [ ] **Step 3: Write the sections (spec 6.7 a 6.11)**

Sem o Grátis **ou** sem o Pro na coleção, a seção Planos e a pergunta "Quantas pessoas podem usar?" não aparecem (o resto da página fica). Respostas das dúvidas: texto da spec 6.9, com os números vindos de `$planos`.

- [ ] **Step 4: Run to verify they pass**

Run: `docker exec meu-negocio-app php artisan test --filter='PaginaInicialTest|ExampleTest'` → PASS.

- [ ] **Step 5: Clique real e porta de qualidade**

`npm run build`; no navegador a 390 px e a 1280 px: as dúvidas abrem e fecham; os planos empilham no celular; nada rola para o lado; sem erro de console. Depois: `docker exec meu-negocio-app composer phpstan` e `docker exec meu-negocio-app php artisan test` → verdes.

- [ ] **Step 6: Commit**

`git commit -m "feat(landing): controle de acesso, planos e duvidas no visual novo"`
