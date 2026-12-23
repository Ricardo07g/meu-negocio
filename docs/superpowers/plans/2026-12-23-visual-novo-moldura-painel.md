# Visual novo do painel, parte 1 (moldura e painel inicial): plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Levar a linguagem visual nova a todas as telas logadas por meio da moldura (menu azul, faixa de cima, avisos, barra e gaveta no celular) e redesenhar o painel inicial, sem mudar quem vê o quê nem como os números são calculados (salvo o que a spec pede).

**Architecture:** O layout logado (`layouts/app.blade.php`) troca o menu, o cabeçalho e a faixa de título do Duralux por marcação própria, desenhada por uma camada CSS com escopo `body.mn-painel` (`public/css/mn-painel.css`, só com `var(--mn-*)`) e um JS pequeno fora do Vite (`public/js/mn-painel.js`). Bootstrap e o tema continuam carregados por baixo para o miolo das telas. O menu continua sendo dado (`App\Support\Menu\MenuLateral`), agora em grupos de uso com uma seção recolhida ("Ajustes"); a barra do celular é derivada dele. O painel ganha consultas novas no `DashboardService` e perde os blocos e atalhos que saem.

**Tech Stack:** PHP 8.3 / Laravel 13, Blade, Bootstrap 5 + Duralux (por baixo), ApexCharts (gráficos que já existem), PHPUnit em Postgres 18 no container, Vite só para o `venda-create.css`.

**Spec:** `docs/superpowers/specs/2026-12-23-visual-novo-moldura-painel-design.md`. Leia a spec inteira antes de cada tarefa. Os textos de tela estão lá, e o plano não os repete quando a spec já os fixa.

## Global Constraints

- Tudo roda no container: testes `docker exec meu-negocio-app php artisan test --filter=<Nome>`; Pint `docker exec meu-negocio-app vendor/bin/pint`; PHPStan `docker exec meu-negocio-app vendor/bin/phpstan analyse --no-progress --memory-limit=512M`. Node só no host: `npm run build`.
- **Cores, fontes e medidas só de `public/css/mn-tokens.css`.** Valor novo entra primeiro lá. `mn-painel.css` não tem `#hex`, `rgb(` literal, `border-radius`/`min-height`/`height` em px soltos nem `font-size` de 12 a 17 px soltos (o `TokensDoVisualTest` barra).
- Quebra computador × celular em **992 px**. Texto de leitura ≥ 15 px, títulos de grupo ≥ 12 px, alvo de toque ≥ 44 px, contraste ≥ 4,5:1, nada rola para o lado a 360 px.
- Todo `<script>` inline leva `@nonce`; nenhum atributo `on*=`; nenhuma origem nova na CSP (fontes: as mesmas do `layouts/auth`). `BladeLintTest` conta `@if`/`@endif`: use `@if(\Illuminate\Support\Facades\View::hasSection(...))`, nunca `@hasSection`.
- Ações são **botões com texto** (nada de ícone sozinho nem link miúdo). "Menu", "Fechar", "Abrir caixa", "Ver caixa", "Abrir a agenda".
- `MenuLateral` é a única fonte do que aparece no menu **e** na barra do celular; nenhuma regra de permissão ou licença muda (só a arrumação). O que sai do painel sai também do cálculo (ADR-0035).
- `layouts/auth`, `mn-entrada.css`, `<x-codigo-verificacao>`, `mn-admin.js` e o miolo das telas internas não mudam (exceto o que a Tarefa 5 tira dos filtros e a Tarefa 4 muda na faixa da venda).
- Commits `tipo(modulo): mensagem` em português, terminando com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Branch `feat/visual-novo-moldura-painel`. Mexeu em `.claude/`: `bash bin/sync-devkit.sh`.

## Review Focus

1. **Menu mais alto que a janela** (Admin com tudo liberado num notebook de 768 px de altura): o menu rola por dentro, sem cortar o "Ajustes", e o item ativo fica visível. → Tarefa 2, conferência no navegador a 1366×768.
2. **Perfil mínimo** (sem nenhuma permissão): menu só com "Início", barra só com "Início" e "Menu", painel só com a saudação, e nenhuma seção vazia. → Testes nas Tarefas 2, 4 e 6.
3. **Formulário longo no celular** (cadastro de cliente, nova despesa): a barra azul não cobre o botão de salvar no fim, nem o último item de uma lista longa. → Tarefa 4, conferência no navegador a 390 px.
4. **Voltar pelo cache do navegador com a gaveta aberta** (`pageshow` com `persisted`): a página volta com a gaveta fechada e a tela rolando. → Tarefa 4, no `mn-painel.js` + clique real.
5. **Nome de unidade longo e muitas unidades** no seletor do topo (computador e celular): o texto corta com reticências dentro da pílula, sem empurrar o sino e a pessoa para fora nem rolar para o lado. → Tarefa 5, conferência no navegador com uma unidade de 40 caracteres.

---

### Task 1: Tokens da moldura, a camada `mn-painel.css` e as fontes no layout logado

**Files:**
- Modify: `public/css/mn-tokens.css` (tokens novos)
- Create: `public/css/mn-painel.css`
- Modify: `resources/views/layouts/app.blade.php` (só o `<head>` e a classe do `<body>`)
- Test: `tests/Feature/TokensDoVisualTest.php` (casos novos), `tests/Feature/LayoutDoPainelTest.php` (novo)

**Interfaces:**
- Produces (tokens): `--mn-largura-menu: 248px`, `--mn-folga-menu: 12px`, `--mn-altura-barra-celular: 68px`, `--mn-folga-barra: 10px`, `--mn-contorno-foco-no-azul` (3 px sólido branco), `--mn-sombra-menu`, `--mn-escurecer` (fundo da gaveta, `--mn-noite` translúcido), `--mn-altura-topo-item: 44px`. Nomes exatos à escolha do implementador **se** documentados no próprio arquivo; os que as tarefas seguintes usam são estes.
- Produces (CSS): `body.mn-painel` com fundo `--mn-fundo` + brilho verde; peças reaproveitáveis `.mn-cartao` (branco, `--mn-raio-painel`, sombra macia), `.mn-pilula` / `.mn-pilula-primaria` / `.mn-pilula-secundaria` (botões), `.mn-etiqueta` + variantes `-azul`, `-verde`, `-amarela`, `-vermelha` (situação em pílula suave), `.mn-aviso` + variantes `-amarelo`, `-verde`, `-vermelho`, `-azul` (avisos em bloco arredondado).
- Produces (layout): `<head>` carrega, nesta ordem, depois de `mn-tipografia.css`: as fontes do `layouts/auth` (Bricolage Grotesque + Hanken Grotesk), `css/mn-tokens.css` e `css/mn-painel.css`, todos com `?v={{ filemtime(...) }}`. `<body class="mn-painel">`.

- [ ] **Step 1: Write the failing tests**

```php
// tests/Feature/TokensDoVisualTest.php — casos novos
public function test_camada_do_painel_so_usa_tokens(): void
{
    $css = (string) file_get_contents(public_path('css/mn-painel.css'));

    $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b/i', $css, 'Cor solta: use var(--mn-*).');
    $this->assertDoesNotMatchRegularExpression('/\brgba?\(\s*\d/i', $css, 'Cor solta: use var(--mn-*-rgb).');
    $this->assertDoesNotMatchRegularExpression('/border-radius:\s*\d+px/', $css);
    $this->assertDoesNotMatchRegularExpression('/(min-)?height:\s*\d+px/', $css);
    $this->assertDoesNotMatchRegularExpression('/font-size:\s*1[2-7]px/', $css);
}

public function test_contador_vermelho_e_texto_branco_tem_contraste(): void
{
    $tokens = $this->tokens();
    $this->assertGreaterThanOrEqual(4.5, $this->contraste($tokens['--mn-vermelho-500'], $tokens['--mn-branco']));
    $this->assertGreaterThanOrEqual(4.5, $this->contraste($tokens['--mn-azul-700'], $tokens['--mn-branco']));
}
```

```php
// tests/Feature/LayoutDoPainelTest.php
public function test_layout_logado_carrega_tokens_antes_da_camada_do_painel(): void
{
    $this->criarRedeAutenticada();
    $html = (string) $this->get(route('dashboard'))->assertOk()->getContent();

    $this->assertStringContainsString('<body class="mn-painel"', $html);
    $tokens = strpos($html, 'css/mn-tokens.css');
    $painel = strpos($html, 'css/mn-painel.css');
    $this->assertNotFalse($tokens);
    $this->assertNotFalse($painel);
    $this->assertLessThan($painel, $tokens);
    $this->assertLessThan($tokens, strpos($html, 'assets/css/theme.min.css'));
}
```

- [ ] **Step 2: Run to verify they fail**

Run: `docker exec meu-negocio-app php artisan test --filter='TokensDoVisualTest|LayoutDoPainelTest'`
Expected: FAIL (`mn-painel.css` não existe; o layout não tem a classe nem os links).

- [ ] **Step 3: Implement** os tokens, a camada com as peças da Interface e o `<head>`/`<body>` do layout. As peças ainda não são usadas por nenhuma tela; o visual muda nas tarefas seguintes.

- [ ] **Step 4: Run to verify they pass**

Run: `docker exec meu-negocio-app php artisan test --filter='TokensDoVisualTest|LayoutDoPainelTest|BladeLintTest|CabecalhosSeguranca'`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add public/css/mn-tokens.css public/css/mn-painel.css resources/views/layouts/app.blade.php tests/Feature/TokensDoVisualTest.php tests/Feature/LayoutDoPainelTest.php
git commit -m "feat(visual): tokens e camada da moldura do painel"
```

---

### Task 2: O menu em grupos de uso, com o "Ajustes" recolhido

**Files:**
- Modify: `app/Support/Menu/MenuLateral.php`, `app/Support/Menu/SecaoDoMenu.php`, `app/Support/Menu/ItemDoMenu.php`
- Modify: `resources/views/partials/menu-lateral.blade.php` (reescrita)
- Modify: `resources/views/layouts/app.blade.php` (o `<nav>` do menu; o cabeçalho antigo continua até a Tarefa 3)
- Modify: `public/css/mn-painel.css` (menu azul flutuante), Create: `public/js/mn-painel.js` (acordeão), carregado no layout com `asset()` + `?v=filemtime`
- Test: `tests/Feature/PerfilAcesso/MenuLateralPorPerfilTest.php` (ajuste), `tests/Feature/PerfilAcesso/MenuEmGruposTest.php` (novo)

**Interfaces:**
- Produces (dado):
  - `SecaoDoMenu::__construct(string $chave, ?string $titulo, array $itens, bool $recolhida = false)`. Métodos: `contador(): int` (soma de `contador` dos itens, inclusive filhos); `aberta(): bool` (algum item `ativo()`); `blocos(): array<string, list<ItemDoMenu>>` (itens agrupados por `bloco`, na ordem em que aparecem).
  - `ItemDoMenu` ganha o parâmetro nomeado final `?string $bloco = null`.
  - Chaves das seções, nesta ordem: `inicio`, `dia-a-dia`, `clientes`, `financeiro`, `estoque`, `ajustes`. Os itens e as regras de cada um estão na spec §5.1–5.2. O Caixa passa para `dia-a-dia` **com** `$temFinanceiro && financeiro.ver`. O submenu "Segurança" deixa de existir: os filhos entram em `ajustes`, no bloco "Equipe e acesso", e "Configurações" vira "Segurança" (rota `seguranca.configuracoes`, `rotasAtivas` exatas como hoje). `ajustes` é `recolhida: true`.
- Produces (marcação):
  - `<nav class="mn-menu" id="menu-principal" data-menu aria-label="Menu principal">`. Grupo: `<p class="mn-menu-grupo" data-menu-secao="{chave}">`. Item: `<a class="mn-menu-item" href="…" [aria-current="page"]>`. Contador: `<span class="mn-contador" data-contador-menu>N<span class="visually-hidden"> {descrição}</span></span>`.
  - O "Ajustes" é `<button type="button" class="mn-menu-item" data-ajustes-alternar aria-expanded="true" aria-controls="menu-ajustes">`, com `<span class="mn-contador" data-contador-secao>{soma}</span>` (só se a soma > 0; o CSS o esconde com `aria-expanded="true"`). O conteúdo é `<div id="menu-ajustes" data-ajustes-conteudo [data-ajustes-fechar-ao-carregar]>`.
  - **Sem JS, o "Ajustes" vem aberto.** O `mn-painel.js` fecha ao carregar quando há `data-ajustes-fechar-ao-carregar` (seção não está `aberta()`), e alterna `hidden`/`aria-expanded` no clique.

- [ ] **Step 1: Write the failing tests**

```php
// tests/Feature/PerfilAcesso/MenuEmGruposTest.php (CriaTenant + RefreshDatabase)
// Helpers: funcionario() é o mesmo do MenuLateralPorPerfilTest. admin() = criarRedeAutenticada()['usuario'].
// secaoOuNull($chave, $usuario): actingAs($usuario); MenuLateral::para($usuario, PlanoVigente::resolver()),
//   procura a seção pela chave. secao() = secaoOuNull() + assertNotNull. rotasDa($chave, $u) = rotas dos itens
//   da seção. rotasDaPagina($u) = rotas de todas as seções.
public function test_caixa_fica_no_dia_a_dia_e_continua_exigindo_financeiro(): void
{
    $pro = $this->funcionario(['financeiro.ver']);
    $this->assertContains('caixas.index', $this->rotasDa('dia-a-dia', $pro));

    $gratis = $this->funcionario(['financeiro.ver'], Plano::GRATIS);
    $this->assertNotContains('caixas.index', $this->rotasDaPagina($gratis));
}

public function test_ajustes_reune_equipe_e_negocio_para_o_admin(): void
{
    $secao = $this->secao('ajustes', $this->admin());
    $this->assertTrue($secao->recolhida);
    $this->assertSame(['Equipe e acesso', 'Negócio'], array_keys($secao->blocos()));
    $this->assertSame(
        ['usuarios.index', 'perfis-acesso.index', 'seguranca.computadores', 'seguranca.configuracoes', 'auditoria.index'],
        array_map(fn ($i) => $i->rota, $secao->blocos()['Equipe e acesso']),
    );
    $this->assertSame(
        ['empresas.index', 'assinatura.index', 'formas-pagamento.index', 'categorias-produto.index', 'categorias-despesa.index'],
        array_map(fn ($i) => $i->rota, $secao->blocos()['Negócio']),
    );
}

public function test_sem_nada_de_ajuste_o_grupo_nao_aparece(): void
{
    $recepcao = $this->funcionario(['cliente.ver', 'agendamento.ver']);
    $this->assertNull($this->secaoOuNull('ajustes', $recepcao));
}

public function test_contador_da_secao_soma_os_itens_de_dentro(): void
{
    $secao = new SecaoDoMenu('ajustes', 'Ajustes', [
        new ItemDoMenu('A', '', 'dashboard', contador: 2),
        new ItemDoMenu('B', '', 'dashboard', contador: 3),
    ], recolhida: true);
    $this->assertSame(5, $secao->contador());
    $html = view('partials.menu-lateral', ['secoes' => [$secao]])->render();
    $this->assertMatchesRegularExpression('#data-contador-secao[^>]*>5<#', $html);
}

public function test_sem_js_o_ajustes_vem_aberto_e_o_script_fecha_fora_dele(): void
{
    $admin = $this->admin();
    $fora = (string) $this->actingAs($admin)->get(route('dashboard'))->getContent();
    $this->assertStringContainsString('data-ajustes-fechar-ao-carregar', $fora);
    $this->assertDoesNotMatchRegularExpression('#id="menu-ajustes"[^>]*\shidden#', $fora);

    $dentro = (string) $this->actingAs($admin)->get(route('usuarios.index'))->getContent();
    $this->assertStringNotContainsString('data-ajustes-fechar-ao-carregar', $dentro);
}
```

Também no `MenuLateralPorPerfilTest`: `menuDe()` passa a extrair `#<nav class="mn-menu"[^>]*>.*?</nav>#s`; as chaves `atendimento`/`cadastros`/`administracao` viram `dia-a-dia`/`clientes`/`ajustes`; o `test_perfil_financeiro_nao_ve_a_secao_de_atendimento` passa a esperar `dia-a-dia` **visível** (só com o Caixa). Os destinos de cada perfil não mudam.

- [ ] **Step 2: Run to verify they fail**

Run: `docker exec meu-negocio-app php artisan test --filter='MenuEmGruposTest|MenuLateralPorPerfilTest'`
Expected: FAIL (chaves e blocos novos não existem; o `<nav>` ainda é `nxl-navigation`).

- [ ] **Step 3: Implement** o dado, o partial, o `<nav>` no layout, o CSS do menu azul flutuante (spec §4.1: degradê, pílula branca no ativo, rola por dentro, foco com `--mn-contorno-foco-no-azul`) e o acordeão no `mn-painel.js` (delegação de evento; sem `on*=`).

- [ ] **Step 4: Run to verify they pass**

Run: `docker exec meu-negocio-app php artisan test --filter='MenuEmGruposTest|MenuLateralPorPerfilTest|CatalogoDePermissoesTest|BladeLintTest'`
Expected: PASS.

- [ ] **Step 5: Clique real** (`/private/tmp/.../scratchpad/navegador.mjs`, conta `admin@teste.com`):
  - a 1440 e a 1366×768 o menu aparece flutuante e rola por dentro (Review Focus 1);
  - o "Ajustes" abre e fecha e `aria-expanded` acompanha;
  - numa tela de dentro dele (Usuários) ele já vem aberto;
  - o console fica sem erro, **inclusive do `common-init.min.js` do tema**, que procurava `.nxl-navigation`. Se o tema reclamar, resolva sem esconder o erro (por exemplo, sem carregar o trecho que procura o menu antigo) e registre a decisão no ledger.

- [ ] **Step 6: Commit**

```bash
git add app/Support/Menu resources/views/partials/menu-lateral.blade.php resources/views/layouts/app.blade.php public/css/mn-painel.css public/js/mn-painel.js tests/Feature/PerfilAcesso
git commit -m "feat(menu): grupos de uso, ajustes recolhido e menu azul da marca"
```

---

### Task 3: A faixa de cima, os avisos no estilo novo e o fim do cabeçalho antigo

**Files:**
- Modify: `resources/views/layouts/app.blade.php` (o `<header class="nxl-header">` e o `.page-header` dão lugar à faixa de cima; os avisos e flashes passam para baixo dela; sai o script do "minimenu" e o código comentado do tema escuro)
- Modify: `public/css/mn-painel.css`
- Test: `tests/Feature/LayoutDoPainelTest.php`, `tests/Feature/PerfilAcesso/MenuLateralPorPerfilTest.php` (sai o `test_botao_de_expandir_o_menu_recolhido_usa_o_id_que_o_tema_procura`)

**Interfaces:**
- Produces (layout):
  - `<header class="mn-topo">`. À esquerda: `<h1 class="mn-topo-titulo">@yield('titulo-pagina', 'Início')</h1>`; `@yield('subtitulo-pagina')` num `<p class="mn-topo-subtitulo">`, quando a seção existe; e a trilha `<ol class="mn-trilha" aria-label="Você está em">` com o `@yield('breadcrumb')` de hoje, quando existe.
  - À direita: o espaço `<div class="mn-topo-unidade">` (vazio até a Tarefa 5); `@include('partials.sino')`; a pessoa, uma pílula com a foto ou a inicial, o nome e o perfil. Ela abre o dropdown do Bootstrap de hoje (Meu Perfil, Sair) e mantém a observação do layout sobre não usar a classe `dropdown`.
  - Seção nova opcional para as views: `@section('subtitulo-pagina', '…')`.
- Produces (avisos): o aviso do teste e o de troca de senha, os flashes `sucesso`/`erro`/`info` e a lista de erros usam `.mn-aviso` + variante. **Textos, botões, `role` e condições não mudam.**

- [ ] **Step 1: Write the failing tests**

```php
// tests/Feature/LayoutDoPainelTest.php
public function test_faixa_de_cima_mostra_titulo_e_trilha(): void
{
    $this->criarRedeAutenticada();
    $this->get(route('clientes.index'))->assertOk()
        ->assertSee('<h1 class="mn-topo-titulo">Clientes</h1>', false)
        ->assertSee('class="mn-trilha"', false);
}

public function test_cabecalho_antigo_sumiu(): void
{
    $this->criarRedeAutenticada();
    $this->get(route('dashboard'))->assertOk()
        ->assertDontSee('menu-mini-button', false)
        ->assertDontSee('menu-expend-button', false)
        ->assertDontSee('themeToggle', false)
        ->assertDontSee('app-skin-dark', false)
        ->assertDontSee('class="page-header"', false)
        ->assertDontSee('minimenu', false);
}

public function test_pessoa_no_topo_tem_nome_e_sair(): void
{
    $contexto = $this->criarRedeAutenticada();
    $this->get(route('dashboard'))->assertOk()
        ->assertSee($contexto['usuario']->nome)
        ->assertSee('action="'.route('logout').'"', false)
        ->assertSee(route('perfil.index'), false);
}
```

- [ ] **Step 2: Run to verify they fail**

Run: `docker exec meu-negocio-app php artisan test --filter=LayoutDoPainelTest`
Expected: FAIL.

- [ ] **Step 3: Implement.** Antes, rode `grep -rn "page-header\|m-b-10\|mn-titulo-sem-trilha" tests app/Modules resources/views` e ajuste quem dependia do nome antigo. A faixa rola com a página (spec §4.2).

- [ ] **Step 4: Run to verify they pass**

Run: `docker exec meu-negocio-app php artisan test --filter='LayoutDoPainelTest|MenuLateralPorPerfilTest|Assinatura|Trial|TrocaDeSenha|Sino|BladeLintTest'`
Expected: PASS. Os testes dos avisos e do sino que já existem continuam verdes sem mudança de texto.

- [ ] **Step 5: Clique real a 1440 px:**
  - o título e a trilha aparecem em Clientes, Agenda e Usuários;
  - o dropdown da pessoa abre e o "Sair" funciona;
  - o sino abre;
  - forçar um flash (salvar um cliente) mostra o aviso verde novo;
  - nada rola para o lado e o console fica sem erro.

- [ ] **Step 6: Commit**

```bash
git add resources/views/layouts/app.blade.php public/css/mn-painel.css tests/Feature/LayoutDoPainelTest.php tests/Feature/PerfilAcesso/MenuLateralPorPerfilTest.php
git commit -m "feat(visual): faixa de cima unica e avisos no visual novo"
```

---

### Task 4: O celular: barra azul embaixo, gaveta do menu e a faixa da venda

**Files:**
- Create: `app/Support/Menu/BarraDoCelular.php`, `resources/views/partials/moldura/barra-celular.blade.php`
- Modify: `resources/views/layouts/app.blade.php` (a barra, o "Fechar" da gaveta, o fundo escurecido, a marca no topo do celular), `public/css/mn-painel.css`, `public/js/mn-painel.js`
- Modify: `resources/css/venda-create.css` (só a posição de `.mn-rodape-venda` e o espaço embaixo de `.mn-venda-form`), depois `npm run build`
- Test: `tests/Feature/PerfilAcesso/BarraDoCelularTest.php` (novo)

**Interfaces:**
- Produces (dado): `BarraDoCelular::para(array $secoes): array`. Recebe a saída de `MenuLateral::para()` e devolve a lista de `ItemDoMenu` de Início, Agenda, Vendas e Caixa, **só os que existem no menu**, nessa ordem. Pega pelo nome da rota (`dashboard`, `agenda.index`, `vendas.index`, `caixas.index`). Não repete nenhuma regra.
- Produces (marcação):
  - a barra é `<nav class="mn-barra" data-barra-celular aria-label="Atalhos">`, com um `<a class="mn-barra-item" href="…" [aria-current="page"]>` (ícone + texto) para cada item;
  - no fim da barra fica sempre o **"Menu"**: `<a class="mn-barra-item" href="#menu-principal" data-menu-abrir aria-controls="menu-principal" aria-expanded="false">`;
  - dentro do `<nav class="mn-menu">` entra a marca e o botão `<a class="mn-pilula-secundaria mn-menu-fechar" href="#" data-menu-fechar>Fechar</a>`, que só aparece abaixo de 992 px;
  - o fundo escurecido é `<div class="mn-escurecer" data-menu-escurecer hidden>`.
- Produces (sem JS): `#menu-principal:target` mostra a gaveta e o "Fechar" (`href="#"`) a esconde.
- Produces (JS): o `mn-painel.js` intercepta abrir e fechar. Ele cuida de:
  - abrir pelo "Menu" e fechar pelo "Fechar", pelo Esc e por um toque no escurecido;
  - mover o foco para o "Fechar" ao abrir e devolvê-lo ao "Menu" ao fechar;
  - manter `aria-expanded` em dia e travar a rolagem da tela de trás;
  - fechar no `pageshow` com `persisted` (Review Focus 4).
- Produces (CSS):
  - abaixo de 992 px, o conteúdo ganha embaixo `calc(var(--mn-altura-barra-celular) + 2 * var(--mn-folga-barra) + env(safe-area-inset-bottom))`;
  - na venda, a faixa fica com `bottom` acima da barra no celular e, entre 992 e 1199 px, com `left` depois do menu (spec §8.2a);
  - o visual da faixa da venda não muda.

- [ ] **Step 1: Write the failing tests**

```php
// tests/Feature/PerfilAcesso/BarraDoCelularTest.php (CriaTenant + RefreshDatabase; funcionario() é o
// mesmo helper do MenuLateralPorPerfilTest; no DashboardPorPerfilTest, use o helper de perfil que o arquivo já tem)
private function barraDe(Usuario $usuario): string
{
    $html = (string) $this->actingAs($usuario)->get(route('dashboard'))->assertOk()->getContent();
    $this->assertSame(1, preg_match('#<nav class="mn-barra"[^>]*>.*?</nav>#s', $html, $barra));
    return $barra[0];
}

public function test_barra_segue_os_itens_do_menu(): void
{
    $recepcao = $this->barraDe($this->funcionario(['agendamento.ver', 'cliente.ver']));
    $this->assertStringContainsString(route('agenda.index'), $recepcao);
    $this->assertStringContainsString(route('vendas.index'), $recepcao);
    $this->assertStringNotContainsString(route('caixas.index'), $recepcao);

    $financeiro = $this->barraDe($this->funcionario(['financeiro.ver']));
    $this->assertStringContainsString(route('caixas.index'), $financeiro);
    $this->assertStringNotContainsString(route('agenda.index'), $financeiro);
}

public function test_caixa_some_da_barra_no_plano_gratis(): void
{
    $this->assertStringNotContainsString(route('caixas.index'), $this->barraDe($this->funcionario(['financeiro.ver'], Plano::GRATIS)));
}

public function test_sem_permissao_sobram_inicio_e_menu(): void
{
    $barra = $this->barraDe($this->funcionario([]));
    $this->assertSame(2, substr_count($barra, 'class="mn-barra-item'));
    $this->assertStringContainsString(route('dashboard'), $barra);
    $this->assertStringContainsString('data-menu-abrir', $barra);
}
```

- [ ] **Step 2: Run to verify they fail**

Run: `docker exec meu-negocio-app php artisan test --filter=BarraDoCelularTest`
Expected: FAIL (`mn-barra` não existe).

- [ ] **Step 3: Implement** a barra, a gaveta, o JS e o CSS, e a posição da faixa da venda. Depois rode `npm run build`.

- [ ] **Step 4: Run to verify they pass**

Run: `docker exec meu-negocio-app php artisan test --filter='BarraDoCelularTest|MenuEmGruposTest|MenuLateralPorPerfilTest|LayoutDoPainelTest|BladeLintTest'`
Expected: PASS.

- [ ] **Step 5: Clique real a 390 e 360 px, e a 1100 px na venda:**
  - **Gaveta:**
    - abre pelo "Menu" e fecha pelos três caminhos;
    - o foco volta ao "Menu";
    - Voltar pelo cache com a gaveta aberta faz a página voltar fechada (Review Focus 4);
    - sem JS (desligue no DevTools), o "Menu" ainda abre a gaveta pelo `:target`.
  - **Barra:** não cobre o fim da lista de Clientes rolada até embaixo nem o "Salvar" do cadastro de cliente (Review Focus 3).
  - **Nova venda:** a faixa do total fica acima da barra a 390 px e depois do menu a 1100 px, e "Salvar venda" continua clicável.
  - Nada rola para o lado e o console fica sem erro.

- [ ] **Step 6: Commit**

```bash
git add app/Support/Menu/BarraDoCelular.php resources/views/partials/moldura resources/views/layouts/app.blade.php public/css/mn-painel.css public/js/mn-painel.js resources/css/venda-create.css tests/Feature/PerfilAcesso/BarraDoCelularTest.php
git commit -m "feat(visual): barra azul e menu em gaveta no celular"
```

---

### Task 5: A unidade na faixa de cima

**Files:**
- Modify: `resources/views/partials/filtro-empresa-listagem.blade.php` (modo novo `topo`)
- Modify: `resources/views/layouts/app.blade.php` (o espaço `.mn-topo-unidade` inclui o partial quando a tela pede)
- Modify (o filtro do meio sai, a tela pede a unidade no topo): `app/Modules/Dashboard/Views/dashboard.blade.php`, `Agenda/Views/index.blade.php`, `Venda/Views/index.blade.php`, `Pagamento/Views/index.blade.php`, `Despesa/Views/index.blade.php`, `Conta/Views/index.blade.php`, `FormaPagamento/Views/index.blade.php`, `Estoque/Views/movimentos.blade.php`. O `Caixa/Views/index.blade.php` **não muda**.
- Modify: `public/js/mn-painel.js` (esconde o botão "Trocar" quando há JS), `public/css/mn-painel.css`
- Test: `tests/Feature/MultiEmpresa/UnidadeNoTopoTest.php` (novo)

**Interfaces:**
- Consumes: a regra de hoje do partial, que não renderiza com `count(session('empresas_atuais')) <= 1`, e o middleware `aplicar.contexto.empresa`, que já interpreta `?empresa_id=`.
- Produces (views): uma tela pede o seletor com `@section('unidade-no-topo', '1')`. O layout inclui `@include('partials.filtro-empresa-listagem', ['modo' => 'topo'])` só com `@if(\Illuminate\Support\Facades\View::hasSection('unidade-no-topo'))`.
- Produces (modo `topo`): é um `<form method="get" action="{{ url()->current() }}" class="mn-unidade" data-unidade-no-topo>` com:
  - um campo oculto para cada parâmetro de `request()->query()`, menos `empresa_id` e `page`;
  - o `<label>` "Unidade";
  - um `<select name="empresa_id" data-submeter-ao-mudar>`, com "Todas as unidades" (`todas`) e cada unidade;
  - um `<button type="submit" data-so-sem-js>Trocar</button>`.

- [ ] **Step 1: Write the failing tests**

```php
// tests/Feature/MultiEmpresa/UnidadeNoTopoTest.php
private function adminComDuasUnidades(): array
{
    $contexto = $this->criarRedeAutenticada();
    $filial = $this->criarEmpresaExtra($contexto['rede']->id, 'Filial Norte');
    session(['empresas_atuais' => [$contexto['empresa']->id, $filial->id]]);
    return [$contexto, $filial];
}

public function test_seletor_vai_para_o_topo_nas_telas_por_unidade(): void
{
    $this->adminComDuasUnidades();
    foreach (['dashboard', 'agenda.index', 'vendas.index', 'pagamentos.index', 'despesas.index', 'contas.index', 'formas-pagamento.index', 'movimentos-estoque.index'] as $rota) {
        $html = (string) $this->get(route($rota))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-unidade-no-topo'), $rota);
        $this->assertSame(1, substr_count($html, 'name="empresa_id"'), $rota.': o filtro do meio precisa sair');
    }
}

public function test_seletor_nao_aparece_com_uma_unidade_so(): void
{
    $this->criarRedeAutenticada();
    $this->get(route('dashboard'))->assertOk()->assertDontSee('data-unidade-no-topo', false);
}

public function test_seletor_nao_aparece_em_cadastro_detalhe_telas_da_rede_e_caixa(): void
{
    $this->adminComDuasUnidades();
    foreach (['clientes.index', 'clientes.create', 'servicos.index', 'usuarios.index', 'vendas.create', 'caixas.index'] as $rota) {
        $this->get(route($rota))->assertDontSee('data-unidade-no-topo', false);
    }
}

public function test_trocar_mantem_os_outros_filtros_e_volta_para_a_primeira_pagina(): void
{
    $this->adminComDuasUnidades();
    $html = (string) $this->get(route('pagamentos.index', ['busca' => 'Ana', 'page' => 3]))->getContent();
    $this->assertMatchesRegularExpression('#data-unidade-no-topo.*?name="busca" value="Ana"#s', $html);
    $this->assertStringNotContainsString('type="hidden" name="page"', $html);
}

public function test_escolher_grava_o_contexto(): void
{
    [, $filial] = $this->adminComDuasUnidades();
    $this->get(route('pagamentos.index', ['empresa_id' => $filial->id]))->assertOk();
    $this->assertSame($filial->id, (int) session('empresa_contexto_atual'));
}
```

(Se o nome do filtro de busca de `pagamentos.index` não for `busca`, use o nome real do primeiro filtro da tela.)

- [ ] **Step 2: Run to verify they fail**

Run: `docker exec meu-negocio-app php artisan test --filter=UnidadeNoTopoTest`
Expected: FAIL.

- [ ] **Step 3: Implement.** No celular, o CSS põe o seletor abaixo do título (spec §6). Um nome longo corta com reticências dentro da pílula (Review Focus 5).

- [ ] **Step 4: Run to verify they pass**

Run: `docker exec meu-negocio-app php artisan test --filter='UnidadeNoTopoTest|MultiEmpresa|Dashboard|Agenda|Pagamento|Despesa|Conta|FormaPagamento|Estoque|Venda'`
Expected: PASS. Os testes de listagem que mandavam `empresa_id` pelo formulário continuam passando, porque o parâmetro na URL é o mesmo.

- [ ] **Step 5: Clique real:**
  - com o Admin de teste (2 unidades), trocar a unidade no topo de Contas a receber com uma busca preenchida mantém a busca e mostra a unidade escolhida;
  - a 390 px o seletor fica abaixo do título;
  - renomeie uma unidade de teste com 40 caracteres: a pílula corta com reticências e nada sai do lugar (Review Focus 5). Restaure o nome no fim.

- [ ] **Step 6: Commit**

```bash
git add resources/views/partials/filtro-empresa-listagem.blade.php resources/views/layouts/app.blade.php app/Modules/*/Views public/js/mn-painel.js public/css/mn-painel.css tests/Feature/MultiEmpresa/UnidadeNoTopoTest.php
git commit -m "feat(visual): unidade na faixa de cima das telas por unidade"
```

---

### Task 6: O painel inicial

**Files:**
- Modify: `app/Modules/Dashboard/Services/DashboardService.php`, `app/Modules/Dashboard/Support/BlocosDoPainel.php`, `app/Modules/Dashboard/Controllers/DashboardController.php`
- Delete: `app/Modules/Dashboard/Support/AtalhosDoPainel.php` (confirme com `grep -rn AtalhosDoPainel app resources tests` que não sobra uso)
- Modify: `app/Modules/Dashboard/Views/dashboard.blade.php` (reescrita), `public/css/mn-painel.css`
- Modify: `.claude/rules/modulos/dashboard.md`
- Test: `tests/Feature/Dashboard/DashboardPorPerfilTest.php`, `DashboardTest.php`, `PainelNoFusoLocalTest.php`

**Interfaces:**
- Produces (`BlocosDoPainel`): saem `clientes` e `servicos`. Ficam `agenda`, `resultado`, `caixa`, `aReceber` e `contas`. `algum()` e `algumFinanceiro()` são ajustados.
- Produces (`DashboardService`):
  - saem `totalClientes()`, `servicosAtivos()` e `proximosAgendamentos()`;
  - entra `agendamentosAindaPorVir(): int`: hoje, `inicio >= Relogio::parede()`, situação Agendado ou Confirmado;
  - entra `agendaDeHoje(int $limite = 8): array{itens: Collection<int, Agendamento>, total: int}`: o dia inteiro do negócio, sem `Cancelado`, por `inicio`, com cliente, serviço e atendente (confira o nome da relação no model `Agendamento`);
  - entra `unidadesNoFiltro(): int`: 1 com unidade em contexto (`ContextoEmpresa::resolver()`), senão `count(session('empresas_atuais', []))`;
  - em `indicadores()`, as chaves do bloco `agenda` passam a ser `agendamentosHoje`, `aindaPorVir`, `agendaDeHoje` e `agendamentosPorStatusMes`. O bloco `caixa` ganha `unidadesNoFiltro`.
- Produces (controller): não passa mais `atalhos`.
- Produces (view, spec §7):
  - `@section('titulo-pagina', 'Olá, {primeiro nome}')` ("Olá!" sem nome) e `@section('subtitulo-pagina', 'Quarta-feira, 23 de dezembro')`, pelo `Relogio`, e `@section('unidade-no-topo', '1')` (Tarefa 5);
  - o aviso do caixa `data-painel-bloco="caixa"`, com os estados da spec §7.3. "Abrir caixa" e "Ver caixa" vão para `caixas.index` e só aparecem com `@can('viewAny', \App\Modules\Caixa\Models\Caixa::class)`;
  - os cartões `.mn-cartao` com o pé da spec §7.2 (variação com o nome do mês anterior);
  - a "Agenda de hoje" `data-painel-bloco="agenda"`, em lista, com "e mais N na agenda" quando `total > 8`;
  - a rosca (`#chart-status`) e, abaixo, a área `data-painel-bloco="financeiro"` (sem título em caixa alta) com o gráfico (`#chart-fluxo`), "A receber nos próximos 7 dias" e "Contas";
  - as cores do ApexCharts lidas dos tokens (`getComputedStyle(document.documentElement).getPropertyValue('--mn-…')`), nunca hex no JS.

- [ ] **Step 1: Write the failing tests**

```php
// tests/Feature/Dashboard/DashboardTest.php — casos novos (troca o de próximos e o de total de clientes)
public function test_ainda_por_vir_conta_so_os_de_hoje_a_partir_de_agora(): void
{
    $this->travelTo(Carbon::parse('2026-12-23 12:00:00'));     // a suíte roda com APP_FUSO_LOCAL=UTC
    $ctx = $this->criarRedeAutenticada();
    $cria = fn (string $inicio, StatusAgendamento $s) => AgendamentoFactory::new()->create([
        'rede_id' => $ctx['rede']->id, 'empresa_id' => $ctx['empresa']->id, 'inicio' => $inicio, 'status' => $s,
    ]);
    $cria('2026-12-23 09:00:00', StatusAgendamento::Confirmado);   // já passou
    $cria('2026-12-23 15:00:00', StatusAgendamento::Agendado);     // conta
    $cria('2026-12-23 16:00:00', StatusAgendamento::Cancelado);    // não conta
    $cria('2026-12-23 17:00:00', StatusAgendamento::Finalizado);   // não conta
    $cria('2026-12-24 10:00:00', StatusAgendamento::Agendado);     // amanhã

    $this->assertSame(1, app(DashboardService::class)->agendamentosAindaPorVir());
}

public function test_agenda_de_hoje_e_o_dia_inteiro_sem_cancelados_ate_8(): void
{
    $this->travelTo(Carbon::parse('2026-12-23 12:00:00'));
    $ctx = $this->criarRedeAutenticada();
    // 10 de hoje, de 08:00 a 17:00 de hora em hora (o das 08:00 Finalizado, o resto Confirmado),
    // + 1 Cancelado às 12:30 + 1 Agendado amanhã às 09:00 (mesmo $cria do teste acima)

    $agenda = app(DashboardService::class)->agendaDeHoje();
    $this->assertSame(10, $agenda['total']);
    $this->assertCount(8, $agenda['itens']);
    $this->assertSame('08:00', $agenda['itens']->first()->inicio->format('H:i'));
    $this->assertNotContains(StatusAgendamento::Cancelado, $agenda['itens']->pluck('status')->all());
    $this->get(route('dashboard'))->assertOk()->assertSee('e mais 2 na agenda');
}
```

```php
// tests/Feature/Dashboard/DashboardPorPerfilTest.php — ajustes
// - "Clientes cadastrados" / "Serviços cadastrados": assertDontSee (antes assertSee)
// - os dois testes de atalhos dão lugar a:
public function test_painel_nao_tem_mais_atalhos(): void
{
    $this->criarRedeAutenticada();
    $this->get(route('dashboard'))->assertOk()
        ->assertDontSee('data-painel-bloco="atalhos"', false)
        ->assertDontSee(route('vendas.create'), false)
        ->assertDontSee(route('clientes.create'), false)
        ->assertDontSee(route('despesas.create'), false);
}

public function test_aviso_do_caixa_fechado_leva_ao_caixa_e_some_para_quem_nao_ve_o_caixa(): void
{
    $this->criarRedeAutenticada();                                  // Admin Pro, nenhum caixa aberto
    $html = (string) $this->get(route('dashboard'))->assertOk()->getContent();
    $this->assertMatchesRegularExpression('#data-painel-bloco="caixa".*?Caixa de hoje fechado.*?'.preg_quote(route('caixas.index'), '#').'.*?Abrir caixa#s', $html);

    $recepcao = $this->funcionario(['agendamento.ver', 'cliente.ver']);
    $this->actingAs($recepcao)->get(route('dashboard'))->assertOk()
        ->assertDontSee('data-painel-bloco="caixa"', false)
        ->assertDontSee('Abrir caixa');
}
// Se `CaixaPolicy::viewAny` pedir algo além de `financeiro.ver`, acrescente o caso
// "vê o aviso, mas sem o botão" e registre no ledger.

// - o teste do caixa com várias unidades passa a esperar:
//   "Todas", as duas abertas → "Caixas de hoje abertos · R$ 150,00 na gaveta"
//   "Todas", só uma aberta    → "1 de 2 caixas abertos"
//   filial escolhida           → "Caixa de hoje aberto · R$ 50,00 na gaveta"
// - test_bloco_fora_do_perfil_nem_e_calculado: troca totalClientes/servicosAtivos por aindaPorVir/agendaDeHoje
```

`PainelNoFusoLocalTest::test_agendamentos_de_hoje_e_proximos_sao_do_dia_local` passa a usar `agendaDeHoje()` e `agendamentosAindaPorVir()`.

- [ ] **Step 2: Run to verify they fail**

Run: `docker exec meu-negocio-app php artisan test --filter='Dashboard|PainelNoFusoLocal'`
Expected: FAIL nos casos novos e ajustados.

- [ ] **Step 3: Implement** o serviço, os blocos, o controller e a view.

- [ ] **Step 4: Run to verify they pass**

Run: `docker exec meu-negocio-app php artisan test --filter='Dashboard|PainelNoFusoLocal|CatalogoDePermissoesTest|BladeLintTest|CabecalhosSeguranca'`
Expected: PASS.

- [ ] **Step 5: Clique real a 1440 e a 390 px** com o Admin de teste. Compare com o protótipo aprovado:
  - computador: saudação, aviso do caixa, 4 cartões, agenda e rosca lado a lado;
  - celular: grade 2×2;
  - os gráficos desenham com as cores dos tokens;
  - um perfil sem permissão nenhuma vê só a saudação (Review Focus 2);
  - o console fica sem erro.

- [ ] **Step 6: Commit**

```bash
git add app/Modules/Dashboard public/css/mn-painel.css .claude/rules/modulos/dashboard.md tests/Feature/Dashboard
git commit -m "feat(dashboard): painel inicial no visual novo, sem atalhos e com a agenda do dia"
```

---

### Task 7: Varredura das telas e documentação

**Files:**
- Modify: `CLAUDE.md` (bullet "Visual novo": a moldura, `mn-painel.css`/`mn-painel.js`, `@section('unidade-no-topo')`, `@section('subtitulo-pagina')`; linha do Dashboard sem atalhos; contagem de testes no fim)
- Modify: `.claude/rules/ui-duralux.md` (seção "Moldura do painel": as peças `.mn-*`, os `data-*` do JS, `!important` no escopo quando o tema prende o estado, a barra lida do menu)
- Modify: `docs/superpowers/specs/2026-12-23-visual-novo-moldura-painel-design.md` só se alguma decisão do ledger mudar a spec
- Run: `bash bin/sync-devkit.sh`

- [ ] **Step 1: Varredura no navegador**, como Admin, a 1440 e 390 px, por **todas as rotas do menu** (incluindo as do "Ajustes"). Para cada uma, confira:
  - status 200;
  - a moldura nova presente;
  - nada rolando para o lado;
  - nenhum erro no console;
  - o miolo com a cara de sempre.

  Anote no ledger qualquer tela torta e corrija só o que for da moldura. Miolo torto que já era torto antes fica registrado para a parte da área.

- [ ] **Step 2: Docs + sync**: atualize os dois arquivos e rode `bash bin/sync-devkit.sh --check`. Expected: "devkit em sincronia".

- [ ] **Step 3: Porta completa**:
  - `docker exec meu-negocio-app vendor/bin/pint --test`
  - `docker exec meu-negocio-app vendor/bin/phpstan analyse --no-progress --memory-limit=512M`
  - `docker exec meu-negocio-app php artisan test`

  Expected: tudo verde. Atualize a contagem no `CLAUDE.md` com o número real.

- [ ] **Step 4: Commit**

```bash
git add CLAUDE.md .claude devkit docs/superpowers/specs
git commit -m "docs: registra a moldura do painel e o painel inicial no visual novo"
```
