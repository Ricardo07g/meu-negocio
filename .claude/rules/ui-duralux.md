---
paths:
  - "app/Modules/**/Views/**"
  - "resources/views/**"
  - "**/*.blade.php"
---

# UI — padrao Duralux Admin

Carrega ao mexer em Blade/Views. **Sempre** busque o padrao visual no template Duralux (comercial;
mantenha uma copia local para referencia — ver `NOTICE.md`) antes de criar UI. Base: Bootstrap 5,
icones Feather, modais SweetAlert2.

## Icones Feather (gotcha importante)
O tema usa Feather como **fonte CSS**: use a classe `feather-nome` (ex.: `<i class="feather-edit-3">`).
**Nao** use `data-feather="..."` — nao renderiza neste tema.

## Padroes consolidados
- **"Voltar" e acoes secundarias sao sempre botoes**: `btn btn-light` com seta (`feather-arrow-left`) e
  texto, nunca link de texto — o publico inclui idosos, que nao reconhecem link minimalista como acao.
  Nao vale na janela de Configuracoes (SweetAlert, ADR-0030).
- **Codigo de 6 digitos**: use `<x-codigo-verificacao name restantes erro exigeCampo rotulo>` (um
  `<input>` real desenhado como 6 caixas; o sexto digito envia o form; sem JS vira campo comum) e
  `<x-ajuda-codigo admin chamando acao erro>` (o "Precisa de ajuda?" com o codigo de recuperacao). O
  componente empurra o script sozinho (`@once`): nao repita `@vite`. Textos fixos na spec
  `2026-12-20-codigo-2fa-e-exportacao-design.md`; nunca invente variante do campo de codigo.
- **Form CRUD**: `_form.blade.php` partial compartilhado (create/edit) com
  `@php $entidade = $entidade ?? null; @endphp`.
- **Botoes de form**: componente `<x-form-botoes>` (Voltar/Salvar, min-width 300px).
- **Botao Voltar (show)**: `btn btn-light px-5 py-2` com `min-width: 300px`.
- **Busca de entidades**: AJAX via `initAjaxSearch()` (global no layout) — **nunca** `<select>`
  carregando tudo. Endpoints: `GET clientes/buscar?q=`, `produtos/buscar?q=`, `servicos/buscar?q=`.
- **Tabelas**: `table table-hover` ou `table table-striped table-hover`.
- **Badges de status**: `bg-success` (ativo/pago), `bg-warning` (pendente), `bg-danger` (cancelado),
  `bg-secondary` (estornado).
- **Modais SweetAlert**: inputs `width:100%;max-width:100%;box-sizing:border-box;`, textareas
  `rows="3"`, cor primaria `#3454d1`.
- **SweetAlert2 do Duralux e a 9.7.1, sem `isConfirmed`** (`public/assets/vendors/js/sweetalert2.min.js`): resolve com
  `{value: true}`, **nao** tem `isConfirmed`. Confiar so em `result.isConfirmed` faz o modal abrir e
  o botao nao fazer nada ao confirmar — falha silenciosa, sem erro no console, que teste HTTP nao
  pega (so clique real no browser). Use `result.value` (padrao do repo) ou aceite os dois.
- **Flash em Swal**: passe a mensagem com `@json(session('sucesso'))`, nunca `'{{ session(...) }}'` —
  interpolar em aspas simples exibe `&quot;` no lugar das aspas e quebra o script se houver apostrofo.
- **Ações por permissao**: gates `@can(...)` ocultam botoes; checar plano para ocultar
  financeiro/estoque quando o plano nao permite. **Botao e rota dizem a mesma coisa** (ADR-0035): se a
  rota recusa, o botao nao aparece — e JS da tela nao pode quebrar quando o elemento some.
- **Menu lateral**: e dado, nao HTML — item novo entra em `App\Support\Menu\MenuLateral` (permissao,
  plano, `rotasAtivas`); a partial `partials/menu-lateral.blade.php` so desenha e secao sem item some.
- **Botao de acao** `.btn.mn-btn-acao` (`public/css/mn-admin.css`): icone + texto no tamanho da tela,
  sem caixa alta — use em card, cabecalho e linha de tabela; `.mn-btn-acao-lg` (44 px) nos atalhos
  principais. A borda inferior dos botoes na ultima linha de tabela e restaurada no mesmo CSS (o tema
  a apagava).
- **Nada de menu ou coluna vazia**: `<x-acoes-linha>` nao desenha nada sem acao para a pessoa (e o
  divisor so aparece com algo antes do Excluir). Listagem em que toda acao depende de permissao
  esconde a coluna: `@php $podeAgir = auth()->user()->canAny([...]) @endphp` + `@if($podeAgir)` no
  `<th>Ações</th>`, no `<td>` e no `colspan` da linha vazia. Menu feito a mao: so com pelo menos um
  item garantido. Travado por `MenuDeAcoesSemItemVazioTest`.
- **Tipografia legivel** (publico mais velho): a escala mora em `public/css/mn-tipografia.css`
  (carregado pelos layouts `app` e `auth`) — texto 15 px, rotulos/menu 14 px, botoes 13 px **sem
  caixa alta**, cabecalho de tabela 12 px, nenhum texto de leitura abaixo de 12 px, campo de
  formulario 16 px no celular. Regra nova copia a especificidade do seletor do tema (senao perde, mesmo
  vindo depois). Nao reduza fonte por tela; se nao cabe, reorganize (ex.: `.mn-titulo-cabecalho`
  empilha o cartao de titulo no celular).
- **Breadcrumb**: o layout omite o que so repete o titulo (um item, sem link). Breadcrumb util tem o
  caminho de volta (`<a>` para a lista).
- **Paginas de erro** (visual novo, direcao C): `resources/views/errors/minimal.blade.php` desenha
  (numero grande em degrade ao lado do titulo; no celular, tudo no centro) e as views do Laravel e as
  nossas `4xx`/`5xx` so dizem o codigo. **Titulo, explicacao e botoes moram em
  `App\Support\PaginaDeErro`** (o 403 mostra o motivo **so** quando vem de Policy —
  `AuthorizationException`; link assinado vencido tem texto proprio; mensagem de qualquer outra excecao
  nunca vai para a tela). Botoes sem JS: "Ir para o inicio" (`/`, que leva quem esta logado ao painel),
  "Voltar a pagina anterior" (so com pagina anterior **do proprio sistema** — senao some; num envio, o
  formulario que mandou vale), "Tentar de novo" (num envio, volta ao formulario em vez de reenviar) e
  "Entrar"; toda pagina tem pelo menos um botao. Sem script e sem consultar
  banco ou pessoa logada (a do 500 abre com o banco fora). Camada `public/css/mn-erro.css`, so tokens
  (`--mn-erro-*`, `--mn-degrade-erro`). Travado por `PaginasDeErroTest` e `TokensDoVisualTest`.
- **Data e hora na tela**: instante gravado em UTC (`created_at`, data da baixa, `fechado_em`) sai por
  `\App\Support\Relogio::local($instante)`; o "hoje" de `max`/`value` de campo de data e
  `Relogio::hoje()` (ADR-0036).
- **Celular (390 px)**: a pagina nao pode rolar para o lado; alvo de toque >= 24 px (44 px nos
  principais). Guia completo e fontes: `docs/GUIA_DE_INTERFACE.md`.
- **Confirmacao destrutiva**: SweetAlert2 via `data-confirm`.
- **Layout admin** usa `asset()` (assets pre-compilados do Duralux em `public/assets/`), **nao** Vite;
  a landing publica e telas novas com Vite usam entries dedicados. **Excecao unica:**
  `@vite('resources/js/confirmar-identidade.js')` no layout (a janela "Confirme que e voce" sobre
  qualquer formulario, ADR-0038). Toda pagina admin depende dessa entry: o
  `ConfirmacaoNaPaginaTest` vigia que ela continua no `vite.config.js` (a suite roda com `withoutVite()`).
- **Telas de entrada (`layouts/auth`, spec `2026-12-23-visual-novo-telas-publicas-design.md`)**: visual
  proprio pela camada `public/css/mn-entrada.css` (escopo `.mn-entrada`, carregada depois do tema;
  Bootstrap e tema continuam por causa das pecas compartilhadas) e `public/js/mn-entrada.js`.
  **Cores, fontes, cantos, alturas, escala de texto e sombras moram so em `public/css/mn-tokens.css`**
  (`--mn-*`, fonte unica tambem da landing e, na etapa 2, do painel): a camada so usa `var(--mn-*)`, e o
  `@theme` da landing os expoe como `rounded-cartao`/`rounded-3xl`, `h-alvo`/`h-botao`,
  `text-leitura`/`text-rotulo`. Valor novo entra primeiro no arquivo de tokens (`LayoutDeEntradaTest` e
  `TokensDoVisualTest` barram cor, canto, altura e texto soltos e conferem o contraste de leitura).
  O tema apaga foco e prende o hover com `!important`: estado de botao e campo na camada precisa de
  `!important` no escopo `.mn-entrada`. A view
  define `@section('painel')` (painel azul: `<h2>` + `<x-entrada.lista>`/`<x-entrada.passos>` +
  `<x-entrada.recado>`) e `@section('etiqueta')` (recado curto no celular). A saida vai no fim do
  cartao com `<x-entrada.saida>` e botao `btn btn-light w-100`; secundario suave = `btn mn-btn-suave`.
  Em tela publica, seguranca e **controle de acesso** do administrador: nunca dizer que o sistema
  guarda dados de clientes nem detalhar defesas (anti-robo, numero de tentativas).
- **Moldura do painel (`layouts/app`, spec `2026-12-23-visual-novo-moldura-painel-design.md`)**: camada
  `public/css/mn-painel.css` (escopo `body.mn-painel`, carregada depois do tema e dos tokens) e
  `public/js/mn-painel.js` (fora do Vite, `?v=filemtime`). O miolo de cada tela segue no Duralux ate a
  parte da area dele; a moldura e o painel inicial ja sao do visual novo.
  - **Menu** `nav.mn-menu#menu-principal`, azul e flutuante, em grupos (`MenuLateral`: Inicio, Dia a dia,
    Clientes e catalogo, Financeiro, Estoque e **Ajustes** recolhido — `SecaoDoMenu` com `recolhida`,
    blocos por `ItemDoMenu::$bloco`, contador somado no botao). Ajustes abre sozinho na tela de um item
    dele e, sem JS, fica aberto. Item ativo = `aria-current="page"`.
  - **Faixa de cima** `header.mn-topo`: `@section('titulo-pagina')`, `@section('subtitulo-pagina')`
    (opcional), a trilha `.mn-trilha` (some quando so repete o titulo), a unidade, o sino e a pessoa
    (`.mn-pessoa`: Meu perfil e Sair). Avisos e flash: `.mn-aviso mn-aviso-{azul|verde|amarelo|vermelho}`,
    com o botao "Fechar" escrito.
  - **Unidade na faixa de cima**: a tela que mostra dado por unidade pede com
    `@section('unidade-no-topo', '1')` e **tira o filtro do meio** (partial `filtro-empresa-listagem`, modo
    `topo`: GET para a propria tela com os outros filtros da URL, de volta a pagina 1; nao desenha nada com
    uma unidade so). Nunca um seletor sem efeito. Cadastros, telas da rede e o Caixa (que exige uma
    unidade) ficam sem ele.
  - **Celular (< 992 px)**: o menu vira gaveta (`:target` sem JS; com JS, `body.mn-menu-aberto`; Esc,
    escurecer e "Fechar" fecham, o foco volta, e o Voltar do cache do navegador fecha) e a barra azul
    `.mn-barra` embaixo tem Inicio, Agenda, Vendas, Caixa e Menu, **lida do menu**
    (`App\Support\Menu\BarraDoCelular::para($secoes)`: o que o menu nao mostra, a barra nao mostra).
    Rodape fixo de tela (como o da venda) sobe acima da barra.
  - **Pecas reaproveitaveis**: `.mn-cartao`, `.mn-botao` + `.mn-botao-primario`/`-secundario`,
    `.mn-etiqueta-{azul|verde|amarela|vermelha}`, `.mn-contador`. JS por `data-*`: `data-menu-abrir`,
    `data-menu-fechar`, `data-menu-escurecer`, `data-ajustes-alternar`, `data-so-sem-js` (some com JS).
  - Classe nova da camada **nao repete nome de outra folha das telas logadas** (`TokensDoVisualTest`; o
    `.mn-pilula` da venda ja mordeu) e so usa `var(--mn-*)` que existe. O tema prende estado com
    `!important` e anima `a { transition: all }`: estado na camada leva `!important` no escopo, e link e
    botao do menu so animam cor (senao o foco nao chega no "Fechar" da gaveta).
