---
paths:
  - "resources/js/**"
  - "public/js/**"
  - "**/*.blade.php"
---

# JavaScript de tela — armadilhas deste projeto

Carrega ao mexer em JS (arquivo proprio ou inline em Blade). Existe porque este e o unico codigo do
repo que **nenhuma camada da porta de qualidade enxerga**: o Pint pula Blade, o PHPStan nao le
template, e os testes Feature batem em HTTP — nao no navegador. Um handler pode nunca disparar e a
suite fica verde. Ja aconteceu duas vezes.

## SweetAlert2 do Duralux e ANTIGO — nao tem `isConfirmed`

O bundle embarcado (`public/assets/vendors/js/sweetalert2.min.js`) e a **9.7.1, sem `isConfirmed`** (so a v10+ tem): resolve com
**`{value: true}`**. Ler so `result.isConfirmed` da `undefined`, o `if` nunca entra, e o modal fecha
como se nada fosse — **sem erro no console**, que e o que torna a falha invisivel em revisao.

```js
// ERRADO — abre o modal e o botao nao faz nada
Swal.fire({...}).then(r => { if (r.isConfirmed) form.submit(); });

// CERTO — padrao do repo
Swal.fire({...}).then(r => { if (r.value) form.submit(); });

// CERTO — quando o codigo precisa sobreviver a uma futura atualizacao do bundle
Swal.fire({...}).then(r => { if (r && (r.value === true || r.isConfirmed === true)) form.submit(); });
```

Com `preConfirm`, o que importa e ter `res.value` (o retorno do `preConfirm`), nao um booleano —
veja o handler de renegociacao em `layouts/app.blade.php`.

O teste `tests/Feature/BladeLintTest.php` barra o PR que reintroduzir isso, e o hook
`.claude/hooks/blade-lint.sh` avisa na hora da edicao.

## Interpolar Blade em JS: `@json`, nunca aspas simples

```blade
{{-- ERRADO — vira &quot; na tela e quebra o script inteiro se o texto tiver apostrofo --}}
<script>Swal.fire({ text: '{{ session('sucesso') }}' });</script>

{{-- CERTO --}}
<script>Swal.fire({ text: @json(session('sucesso')) });</script>
```

Vale para qualquer **texto livre**: mensagem de flash, nome digitado pelo cliente, observacao.
`'{{ route('clientes.buscar') }}'` continua liberado — URL de rota nao tem aspas nem apostrofo.

## CSP com nonce: todo `<script>` inline leva `@nonce` (ADR-0023)

A resposta HTML sai com `Content-Security-Policy` sem `'unsafe-inline'` em `script-src`. Script inline
sem o nonce da requisicao **nao executa** — a tela fica sem JS e so o console diz por que.

```blade
{{-- ERRADO — bloqueado pela CSP --}}
<script>document.querySelector(...)</script>
<select onchange="this.form.submit()">

{{-- CERTO --}}
<script @nonce>document.querySelector(...)</script>
<select data-submeter-ao-mudar>
```

- **Atributo de evento (`onclick=`, `onchange=`...) nao tem como carregar nonce.** Ligue por
  `addEventListener` no script da tela; para "mudou o campo, envia o form" use `data-submeter-ao-mudar`
  (listener delegado em `public/js/mn-admin.js`). O mesmo vale para HTML montado por JS com `on*=` em
  string.
- Bloco de dados `<script type="application/json">` e `<script src="...">` da propria origem nao
  precisam de nonce. `@vite` ja recebe o nonce sozinho.
- **Servico externo novo no navegador** (widget, CDN, API chamada por `fetch`) precisa da origem em
  `config/seguranca.php` — sem isso o navegador bloqueia em silencio.
- `style=` e `<style>` continuam liberados (`style-src 'unsafe-inline'`).
- `BladeLintTest` e o hook `blade-lint.sh` barram script sem `@nonce` e atributo `on*=`.
- Para depurar: `CSP_MODO=relatorio` no `.env` troca o bloqueio por aviso no console.

## Submit programatico

`form.submit()` **nao dispara** o evento `submit`, entao pula todo listener — inclusive o
`data-confirm` do layout e o loading de botao do `mn-admin.js`. Quando quiser passar por eles, use
`form.requestSubmit()`. Quando quiser justamente pular (o SweetAlert ja confirmou), `submit()` e o
certo — e o padrao dos forms ocultos da assinatura.

## "Confirme que e voce" ao salvar: `data-confirmar-identidade` (ADR-0038)
Form de gestao de usuarios/perfis leva `data-confirmar-identidade="<partes>"` (`usuarios`,
`contas_admin`, `perfis`, `exportacoes`, `descontos`; virgula separa) e, no cadastro, `data-confirmar-se-admin` (le
o `option[data-perfil-admin]` do `select[name=papel]`). O `resources/js/confirmar-identidade.js` (no
layout logado) segura o submit, pergunta `identidade.situacao` e, se precisa, abre a janela (6 caixas
ou senha) e reenvia com `requestSubmit(submitter)` — o que foi digitado fica. Ordem: o listener do
proprio form (`data-confirm`) roda antes; o reenvio marca `data-confirmed`. Acao que nao e form:
`await MN.confirmarIdentidade(partes)` (true = seguir). O spinner do `mn-admin.js` decide num
`setTimeout(0)`, depois de todos os listeners: um submit barrado por listener do document nao acende.
**Form com `<x-codigo-verificacao>` nao leva `data-confirm`**: o 6o digito envia sozinho e trava as
caixas em "verificando"; cancelar a pergunta deixaria a tela presa.

## Conteudo injetado por AJAX perde os handlers

Handlers ligados no `DOMContentLoaded` so alcancam o que existia no load. Telas com polling (extrato
de conta, exportacoes) precisam **re-ligar** apos injetar linhas — veja `bindConfirm()` em
`Conta/Views/extrato.blade.php` — ou usar delegacao de evento no `document`, como faz o
`public/js/mn-admin.js`.

## Codigo de 6 digitos (`resources/js/codigo-verificacao.js`)

Entry do Vite (importa `resources/css/codigo-verificacao.css`), usado pelo componente Blade
`<x-codigo-verificacao>`. Exporta: `montarCodigo(raiz, opcoes)` (liga caixas, colar, apagar, envio no
6o digito, tremor/erro, foco), `criarCodigo({name, rotulo, id})` (monta o mesmo DOM por JS, para telas
que nascem por script) e `textoRestantes(restantes)` (o texto fixo das tentativas; uma copia no JS, a
do PHP e `ConfirmacaoDeIdentidade::textoDasTentativasRestantes`).
O painel devolvido tem `verificando()` (trava e escreve "Verificando…"), `erro(msg, restantes)`,
`restantes(n)`, `informar(msg)`, `limpar()` e `focar()`. Estado explicito em `data-estado` na raiz
(`verificando`, `erro`; a janela das Configuracoes acrescenta `encerrada`). Mudar o valor apaga o erro e
as tentativas antigas (`aria-invalid` volta a `false`); colar com o campo travado nao envia de novo; o
`maxlength` sai quando o JS assume (o `limpo()` corta em 6). As caixas sao fluidas (ate 338 px).
A janela do SweetAlert das Configuracoes (`seguranca-configuracoes.js`) monta com `criarCodigo` +
`montarCodigo` e cuida do proprio envio; a 9.7.1 nao tem `isConfirmed` e os hooks sao `onOpen` etc.
Download automatico apos confirmar: `public/js/mn-admin.js` le `<meta name="download-automatico">` e
troca o botao `[data-download-automatico-botao]` pelo aviso de que o download comecou.

## `fetch` interno: passe a resposta por `MN.pedirConfirmacaoSeNecessario`

Todo `fetch` das telas internas entrega a resposta ao helper de `public/js/mn-admin.js` antes de ler o
corpo. Ele devolve `true` e **ja leva a pessoa** em quatro casos: 401 (sessao encerrada: recarrega),
403 com `X-Troca-Senha: 1` (vai a troca de senha), 403 com `X-Computador-Autorizado: 1` (vai ao pedido
de autorizacao do computador, ADR-0037) e 423 (vai confirmar a identidade). Com `true`, pare: a
operacao nao aconteceu. Se a tela mostrar alguma mensagem nesse instante, escolha pelo status **e pelo
cabecalho** — "confirme sua identidade" e **so do 423**, e os dois 403 se distinguem pelo cabecalho (o
`seguranca-configuracoes.js` e o `produto-imagens.js` ja mostraram o texto errado nos dois casos).
A espera da aprovacao de desconto (`venda-aprovacao.js`) usa o helper: a pessoa esta parada naquela tela.
Consulta **de fundo** (polling sem acao da pessoa, como o sino) nao passa pelo helper: 401, 403 e 423 so a
interrompem — tirar a pessoa da pagina no meio da digitacao e pior — e qualquer outro erro (502, 429) espera a
proxima volta. A rota dela leva `sessao.leitura`, para nao regravar a sessao por cima de um envio. So o 401 e os dois 403
**sempre** saem da pagina; no 423 sem destino valido (corpo ilegivel, `confirmar_url` de outra origem) a pessoa fica onde
esta — entao nunca trave a tela no 423. Quem trava a tela ate a pagina sair (`esperar()`) tambem cuida
do Voltar: a pagina volta do cache do navegador (`pageshow` com `persisted`) ainda travada, e o certo e
recarregar.

## Onde cada coisa mora

- **`public/js/mn-admin.js`** — comportamento global do admin (loading de submit). Fora do Vite,
  servido por `asset()` com `?v=filemtime` nos dois layouts. Mexeu aqui, afeta o sistema inteiro.
- **`resources/js/**`** — entries do Vite (calendario da agenda, recorte de imagem do produto).
- **Inline em Blade** — comportamento de uma tela so. E o caso mais comum e o mais arriscado: nao
  passa por lint nem por build.

## Verificacao — a unica que vale

Teste HTTP nao prova que um botao funciona. Depois de mexer em JS de tela, **clique de verdade**:

```
node .claude/skills/validar-implementacao/scripts/smoke.cjs "/minha-assinatura" ".btn-renovar-teste"
```

O smoke confere status, erros de console e a presenca do seletor. Para provar o **efeito** do clique
(o form submeteu? o flash apareceu?), dirija o navegador e leia o resultado — foi assim que os dois
bugs de SweetAlert apareceram, depois de passarem por 339 testes verdes.

## Veja tambem

- `.claude/rules/ui-duralux.md` — padroes visuais, icones Feather, componentes.
- `tests/Feature/BladeLintTest.php` — as regras acima como teste.
