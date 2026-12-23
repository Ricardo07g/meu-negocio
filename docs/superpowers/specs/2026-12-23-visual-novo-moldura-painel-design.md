# Visual novo do painel, parte 1: a moldura (menu e faixa de cima) e o painel inicial

> Spec de design. Base visual: protótipos aprovados pelo dono do projeto em 2026-12-23 (mantidos fora
> do repositório, em `.superpowers/brainstorm/`, que o git ignora): direção **C, menu azul da marca**
> no computador, e **barra azul embaixo** no celular. Esta spec descreve o que os protótipos mostram
> e acrescenta o que muda junto sem ter sido desenhado. Onde os dois divergirem, vale a spec.
> Decisões que não vieram do dono estão marcadas **(decisão do redator)**.

## 1. Intenção e porquê

A etapa 1 (PR #66, em produção) deu cara nova às telas públicas e criou a linguagem visual em
`public/css/mn-tokens.css`. Quem entra, porém, cai no painel do Duralux: "quadrado demais". A queixa
do dono, nas palavras dele, é com **o painel inicial, os cartões quadrados, o menu e a área de cima**.

Esta é a **etapa 2, parte 1**. A etapa 2 leva a linguagem ao sistema inteiro **parte a parte, com
protótipo antes de cada parte**:

1. **Esta spec.** A moldura (o que envolve todas as telas: menu, faixa de cima, avisos, celular) e o
   painel inicial. Como a moldura está em todas as telas, o sistema inteiro já muda de sensação aqui.
2. **Depois, uma área por PR**, cada uma com protótipo próprio: vendas, agenda, cadastros,
   financeiro, caixa, ajustes. É nessas partes que o miolo de cada tela (listas, formulários,
   filtros) ganha o visual novo.

**O público inclui idosos.** Valem as regras do projeto: ação é botão com texto, nunca link miúdo
nem ícone sozinho; alvo de toque com 44 px no mínimo; texto de leitura nunca abaixo de 15 px;
contraste de 4,5:1.

## 2. Objetivos, não-objetivos e antiobjetivos

**Objetivos**
- A moldura nova em **todas** as telas logadas (`layouts/app.blade.php`): menu azul flutuante no
  computador, faixa de cima única, avisos no estilo novo, barra azul embaixo e menu em gaveta no
  celular.
- O menu reorganizado em grupos de uso (seção 5), sem mudar quem vê o quê.
- O painel inicial redesenhado (seção 7): sem atalhos, um aviso de caixa com botão, uma família só de
  cartões com os números do dia, a agenda de hoje como lista.
- Cores, fontes e medidas **só** de `public/css/mn-tokens.css`, como na etapa 1.

**Não-objetivos**
- O miolo das outras telas (listas, formulários, filtros, tabelas, a agenda, a venda): continua com o
  visual de hoje até a parte de cada área. Aqui muda só a moldura em volta.
- Trocar a tecnologia de front. Bootstrap e o tema Duralux continuam por baixo, porque o miolo das
  telas depende deles.
- Mudar regra de negócio, permissão, licença ou o cálculo de qualquer número do painel.

**Antiobjetivos (seria falha mesmo funcionando)**
- Alguém perder acesso a uma tela que alcança hoje. **Todo item do menu atual continua alcançável**,
  com a mesma regra de permissão e de licença.
- Uma tela interna quebrar ou ficar torta por causa da moldura (sobreposição, conteúdo escondido
  atrás da barra do celular, rolagem para o lado).
- A tarefa do dia ficar mais longe: Agenda, Vendas e Caixa continuam a um clique.
- Um item que exige atenção sumir de vista porque o grupo está recolhido (seção 5.3).
- Um número calculado e não mostrado: bloco que sai do painel sai também do cálculo (ADR-0035).

## 3. Linguagem visual

Os valores são os da etapa 1 e moram em `public/css/mn-tokens.css` (`--mn-*`). Esta parte usa:

- **Menu e barra do celular:** o degradê da marca (o mesmo do painel das telas de entrada), texto
  `--mn-no-azul-texto` **sem opacidade** (contraste de leitura sobre o ponto mais claro do degradê),
  item ativo em pílula branca com texto `--mn-azul-700`.
- **Fundo das telas:** `--mn-fundo` com o brilho verde suave no canto, como no protótipo.
- **Cartões:** branco, canto `--mn-raio-painel` (24 px), a sombra macia dos cartões da etapa 1, sem
  borda.
- **Botões:** pílula. Primário em `--mn-azul-500`; secundário branco com borda `--mn-borda`.
- **Etiquetas de situação:** pílula suave (fundo claro da cor + texto escuro da mesma cor), nunca bloco
  de cor chapada.
- **Fontes:** títulos em `--mn-fonte-titulo`, o resto em `--mn-fonte-texto`.
- **Foco pelo teclado:** visível em tudo. Sobre o azul, o contorno é branco (o contorno azul da etapa 1
  some no menu): novo token, por exemplo `--mn-contorno-foco-no-azul`.

Medida nova (largura do menu, altura da barra do celular, contorno no azul) entra **primeiro** em
`mn-tokens.css`. A camada nova não escreve cor nem medida solta, e um teste barra isso, como o
`TokensDoVisualTest` faz com a camada de entrada.

## 4. A moldura no computador (a partir de 992 px) **(o corte de 992 px é decisão do redator)**

### 4.1 Menu azul flutuante
- Painel arredondado (`--mn-raio-painel`) solto das bordas, com 12 px de folga em cima, à esquerda e
  embaixo, e o degradê da marca. Fica fixo enquanto a página rola. Se não couber na altura da janela,
  rola por dentro.
- No alto, a marca: o "MN" num quadrado claro sobre o azul e "Meu Negócio".
- Grupos com título curto em caixa alta (12 px, negrito) e itens com ícone + texto. Item ativo em
  pílula branca; passar o mouse clareia o fundo do item.
- **Sem o modo recolhido (só ícones)**: o menu fica sempre aberto no computador **(decisão do
  redator)**. Saem o botão de recolher e o script do "minimenu".

### 4.2 Faixa de cima (uma só)
- Some a barra branca de hoje e a segunda faixa com o título. A faixa nova não tem fundo próprio: fica
  sobre o fundo da tela, com o título à esquerda e os controles à direita.
- **À esquerda:** o título da tela (`@yield('titulo-pagina')`, em `--mn-fonte-titulo`, 26 px) e, quando
  a tela tem trilha (`@section('breadcrumb')`), a trilha em texto pequeno logo abaixo. No painel
  inicial, o título é a saudação e a data (seção 7.1).
- **À direita, nesta ordem:**
  - o seletor de **unidade** (seção 6);
  - o sino (`partials.sino`, como é hoje);
  - a pessoa: pílula com a foto ou a inicial, o nome e o perfil, que abre o menu de hoje (Meu perfil,
    Sair).
- A faixa rola junto com a página, não fica grudada no topo **(decisão do redator)**.

### 4.3 Avisos e mensagens
- Ficam logo abaixo da faixa de cima, com os mesmos textos e botões de hoje, no estilo do aviso do
  caixa do protótipo: pílula ou bloco arredondado, fundo claro e texto escuro da mesma família de cor.
  São eles:
  - o aviso dos dias de teste e de teste vencido (só o Admin vê, como hoje);
  - o aviso de troca de senha chegando;
  - os flashes de sucesso, erro e informação;
  - a lista de erros de validação do layout.
- As cores: amarelo para aviso, verde para sucesso, vermelho para erro e azul para informação.
- O SweetAlert e as janelas que já existem não mudam nesta parte.

## 5. O menu: organização

### 5.1 Grupos e itens
Quem decide o que aparece continua sendo `App\Support\Menu\MenuLateral` (permissão + licença da
unidade): o menu é dado, e a tela só desenha. Muda a arrumação:

| Grupo | Itens (cada um com a mesma regra de hoje) |
|---|---|
| *(sem título)* | Início |
| **Dia a dia** | Agenda · Vendas · Aprovações de desconto (com contador) · **Caixa** |
| **Clientes e catálogo** | Clientes · Carteira de clientes · Produtos · Serviços |
| **Financeiro** | Contas a receber · Contas a pagar · Recebimentos · Contas |
| **Estoque** | Movimentações |
| **Ajustes** (recolhido, no fim) | ver 5.2 |

- O **Caixa** sai do Financeiro e vai para o Dia a dia, mas **leva junto a exigência de licença com
  financeiro** e a permissão de hoje. No plano Grátis ele continua não aparecendo.
- Os rótulos passam a usar maiúscula só na primeira palavra ("Contas a receber", "Formas de
  pagamento") **(decisão do redator)**. Os nomes não mudam.
- Grupo sem nenhum item visível não aparece, nem o título (regra atual,
  `MenuLateralPorPerfilTest`).

### 5.2 Ajustes
Um item "Ajustes" no fim do menu, que abre ali mesmo (acordeão) com dois blocos:

- **Equipe e acesso:** Usuários · Perfis de acesso · Computadores (com contador) · Segurança (a tela
  hoje chamada "Configurações", dentro de Segurança) · Auditoria.
- **Negócio:** Minhas empresas · Minha assinatura · Formas de pagamento · Categorias de produto ·
  Categorias de despesa.

Some o submenu "Segurança", que hoje abre por dentro da Administração: os quatro itens dele entram
direto em "Equipe e acesso". Cada item mantém a sua regra (Formas de pagamento e Categorias de
despesa continuam exigindo licença com financeiro, Minha assinatura continua só do Admin etc.). Bloco
sem item não aparece; "Ajustes" sem nenhum item também não.

O acordeão já nasce aberto quando a tela atual está dentro dele. Abrir e fechar mexe em
`aria-expanded`.

### 5.3 Contadores
Os contadores de hoje (aprovações de desconto pendentes, computadores esperando aprovação) continuam
nos itens. **Com o "Ajustes" fechado, o próprio "Ajustes" mostra a soma dos contadores de dentro.**
Nada que pede ação pode sumir dentro de um grupo fechado. O contador é uma pílula vermelha com
número, e o texto oculto para leitor de tela continua o de hoje.

## 6. A unidade na faixa de cima **(decisões do redator)**

Hoje o "Empresa: Todas as empresas" fica no meio de algumas telas e grava o contexto na sessão
(`aplicar.contexto.empresa`). Esta parte leva o seletor para a faixa de cima, **mas só nas telas que
mostram dados por unidade e já têm esse filtro hoje**:
- o painel inicial e a agenda;
- as listas de vendas, contas a receber, contas a pagar, contas, formas de pagamento e movimentações
  de estoque.

- Nessas telas, **o filtro do meio da tela sai** e o do topo o substitui.
  - Escolher uma unidade recarrega a mesma tela já nela.
  - Os outros filtros que a pessoa usou na tela (busca, período, situação) ficam na URL.
  - Como o contexto continua na sessão, enviar o formulário de filtros da tela mantém a unidade.
- **Não aparece:**
  - em cadastro, edição ou detalhe: trocar ali mudaria a unidade do registro sem a pessoa perceber,
    ou daria "não encontrado";
  - nas telas da rede inteira (Clientes, Serviços, Usuários…), onde não muda nada;
  - no **Caixa**, que exige uma unidade só e continua com o próprio seletor.
- Aparece **só para quem tem mais de uma unidade**, igual ao filtro de hoje. Tem a opção "Todas as
  unidades" e uma para cada unidade.
- Escolher uma unidade sem a licença da tela tem o mesmo efeito que tem hoje pelo filtro. Nada muda
  nessa regra.
- O rótulo é **"Unidade"**, como no protótipo. O termo "empresa" das outras telas se unifica na parte
  de cada área.
- No celular, o seletor fica nas mesmas telas, abaixo do título. No painel inicial, isso é abaixo da
  saudação, como no protótipo.
- O construtor escolhe como o seletor monta a URL, desde que **nunca exista um seletor sem efeito**.

## 7. O painel inicial (`dashboard`)

### 7.1 De cima para baixo
1. **Saudação e data:** "Olá, {primeiro nome}" e o dia por extenso ("Quarta-feira, 23 de dezembro"),
   pelo `Relogio` (o dia do negócio, não o UTC).
2. **Unidade** (só no celular, seção 6).
3. **Aviso do caixa** (seção 7.3).
4. **Os números do dia** (seção 7.2).
5. **Agenda de hoje** e **Agendamentos do mês** (a rosca), lado a lado no computador e um embaixo do
   outro no celular. São os dados dos blocos de agenda de hoje.
6. **Abaixo da dobra**, com o visual novo e os mesmos dados e regras de hoje: "Receitas e despesas"
   (o gráfico de 6 meses), "A receber nos próximos 7 dias" e "Contas" **(decisão do redator: o
   protótipo não mostrou essa parte)**.

Saem os títulos de seção em caixa alta ("ATENDIMENTO", "FINANCEIRO"): o título de cada cartão basta
**(decisão do redator)**.

### 7.2 Os números do dia: uma família só
São cartões iguais, com ícone num quadrado de cor suave, o rótulo em texto normal (sem caixa alta), o
número grande em `--mn-fonte-titulo` e um pé curto:

| Cartão | Bloco (`BlocosDoPainel`) | Pé |
|---|---|---|
| Agendamentos hoje | agenda | "N ainda por vir" |
| Receita do mês | resultado | "X% menos que {mês anterior}" ou "X% mais que…" |
| Despesas do mês | resultado | idem |
| A receber | aReceber | "N parcelas em aberto" |

- "N ainda por vir" é **novo**: são os agendamentos de hoje com horário a partir de agora (relógio de
  parede do negócio, `Relogio::parede()`), sem os cancelados e os finalizados. Com zero, o pé diz
  "Nenhum ainda por vir".
- A comparação com o mês anterior é a de hoje, escrita por extenso. A cor diz se é bom ou ruim:
  receita subindo ou despesa caindo em verde (`--mn-verde-700`), receita caindo em vermelho
  (`--mn-vermelho-800`) e despesa subindo em amarelo (`--mn-amarelo-700`).
- Só aparecem os cartões do perfil, e a grade se ajusta (1 a 4, sem buraco). No celular, a grade é
  2×2.
- **Saem do painel** os cartões "Clientes cadastrados" e "Serviços cadastrados". Junto saem os blocos
  `clientes` e `servicos` de `BlocosDoPainel` e a conta deles: o que não aparece não é calculado.

### 7.3 O caixa vira aviso
O cartão "Caixa de hoje" vira um aviso em pílula logo abaixo da saudação. Segue a mesma regra do bloco
`caixa` de hoje (licença com financeiro + `financeiro.ver`) e mostra os mesmos dados (inclusive a
soma das unidades com "Todas" e o que há na gaveta):
- **Fechado:** amarelo, cadeado, "Caixa de hoje fechado" e o botão **"Abrir caixa"**. Quem vê o caixa
  mas não pode abri-lo recebe "Ver caixa" **(decisão da execução: o botão promete o que a tela deixa
  fazer)**.
- **Aberto:** verde, "Caixa de hoje aberto · R$ X na gaveta" e o botão **"Ver caixa"**.
- **Com "Todas as unidades" e só parte delas aberta:** amarelo, "2 de 3 caixas abertos · R$ X na
  gaveta" e o botão "Ver caixa". O verde fica para quando todas estão abertas **(decisão do
  redator)**. Só contam as unidades cuja licença tem o financeiro: a do plano Grátis não abre caixa
  **(decisão da execução)**.
- O botão leva à tela do Caixa e **só aparece para quem pode usar aquela tela**: botão e rota dizem a
  mesma coisa (ADR-0035).

### 7.4 Saem os atalhos
"Nova venda", "Novo cliente", "Caixa do dia" e "Nova despesa" saem do painel (decisão do dono: são
redundantes com o menu). `AtalhosDoPainel` sai junto, se não sobrar outro uso. No celular, a barra
azul (seção 8) cumpre o papel de atalho.

### 7.5 Agenda de hoje
Lista em vez de tabela. Cada linha tem:
- a hora em negrito;
- uma barrinha vertical com a cor da situação;
- o nome do cliente e, embaixo, "serviço · profissional";
- a etiqueta da situação em pílula suave.

No alto do cartão fica o botão "Abrir a agenda".

A lista mostra **o dia inteiro**, como no protótipo, que traz linhas já em atendimento. Os
agendamentos vêm em ordem de horário, sem os cancelados, até 8 linhas. Passando disso, a última linha
diz "e mais N na agenda". Isso substitui no painel a consulta de hoje, que mostra só os próximos 5. O
"ainda por vir" já está no cartão do número **(decisão do redator)**.

Sem nenhum agendamento, aparece um texto curto ("Nenhum agendamento para hoje") e o botão.

### 7.6 Sem nenhuma permissão
O comportamento de hoje continua: sem nenhum número para mostrar, o painel fica só com a saudação.

## 8. O celular (abaixo de 992 px)

### 8.1 Em cima
A marca (o "MN" e "Meu Negócio") à esquerda e, à direita, o sino e a pessoa (círculo com a inicial,
que abre o mesmo menu de Meu perfil e Sair). Logo abaixo vem o título da tela; no painel, a saudação.

### 8.2 Barra azul embaixo
- É uma barra flutuante, com 10 px de folga das bordas, canto arredondado e o degradê da marca. Fica
  fixa embaixo e respeita a área segura do aparelho (`env(safe-area-inset-bottom)`).
- Tem até 5 espaços: **Início · Agenda · Vendas · Caixa · Menu**. Cada atalho segue a regra do item
  do menu correspondente: quem não vê "Caixa" no menu também não vê na barra. "Menu" sempre aparece.
- Cada atalho tem ícone e texto, sempre os dois. O da tela atual fica em pílula branca. Todo alvo tem
  44 px ou mais.
- O conteúdo da tela ganha espaço embaixo para a barra **nunca cobrir o último item**, nem o botão de
  salvar de um formulário.

### 8.2a Telas que já têm uma faixa fixa embaixo (a nova venda)
Hoje a nova venda (`resources/css/venda-create.css`, `.mn-rodape-venda`) tem uma faixa fixa embaixo,
abaixo de 1200 px, com o total e o único botão de salvar do celular. O dono viu três saídas no
protótipo e escolheu **as duas empilhadas** por enquanto: a faixa da venda fica logo acima da barra
azul.

**Nesta parte, a faixa só muda de lugar.** Ela sobe para cima da barra no celular. Entre 992 e
1199 px, começa depois do menu flutuante, em vez de passar por baixo dele. O visual e o conteúdo da
faixa não mudam, e o espaço embaixo do formulário cresce para as duas faixas não cobrirem nada. A tela
de vendas inteira, no computador e no celular, será repensada na parte de Vendas, com protótipo
próprio.

### 8.3 Menu aberto (gaveta)
- "Menu" abre o painel azul deslizando da esquerda (até 88% da largura) sobre a tela escurecida. No
  alto ficam a marca e o botão **"Fechar"**, com texto. Depois vêm os mesmos grupos do computador, com
  o "Ajustes" em acordeão.
- A gaveta fecha pelo "Fechar", pela tecla Esc e por um toque na parte escurecida.
- Ao abrir, o foco vai para o "Fechar" e a tela de trás não rola. Ao fechar, o foco volta para o
  "Menu". `aria-expanded` acompanha.

## 9. Comportamentos com JavaScript

São quatro, num arquivo próprio da moldura fora do Vite, com `asset()` e `?v=filemtime`, como o
`mn-admin.js`:
- a gaveta do celular;
- o acordeão do "Ajustes";
- o seletor de unidade;
- o fechamento por Esc.

Valem as regras de `.claude/rules/javascript-telas.md`: nada de atributo `on*=`, script inline só com
`@nonce`, e delegação de evento quando fizer sentido. Sem JS, o menu do computador e a barra do
celular continuam funcionando, porque são links. O "Ajustes" fica aberto, e o "Menu" do celular leva
a uma lista do menu ou abre sem animação: o construtor escolhe, mas ninguém fica sem caminho.

O tema Duralux tem scripts que procuram as peças do menu antigo (`.nxl-navigation`, o botão de
recolher). Trocar a marcação do menu **não pode gerar erro no console** nem quebrar outro
comportamento do tema que o miolo das telas usa.

## 10. Restrições
- A camada nova fica num arquivo próprio (por exemplo `public/css/mn-painel.css`). Ele carrega depois
  do tema, depois de `mn-tokens.css`, e só vale dentro do layout logado. Só usa `var(--mn-*)`.
- `layouts/auth` (etapa 1) não muda.
- `MenuLateral` continua a única fonte do que aparece. A barra do celular **lê do mesmo lugar**, não
  repete as regras.
- CSP com nonce, como hoje. Nenhuma origem externa nova. As fontes são as da etapa 1.
- O que é texto para pessoa fica em português claro. Nenhuma tela pública ganha detalhe de defesa.

## 11. Verificação

**Testes** (a régua de `.claude/rules/testes-por-feature.md`):
- **Menu por perfil, com os grupos novos:**
  - cada perfil vê os mesmos destinos de hoje;
  - o Caixa no "Dia a dia" continua exigindo licença com financeiro;
  - Formas de pagamento e Categorias de despesa dentro do "Ajustes" também;
  - grupo e "Ajustes" sem item não aparecem;
  - o contador do "Ajustes" fechado é a soma dos de dentro.
- **Barra do celular por perfil:** os atalhos seguem os itens do menu, e "Menu" sempre aparece.
- **Painel:**
  - os atalhos não aparecem mais;
  - "Clientes cadastrados" e "Serviços cadastrados" não aparecem nem são calculados;
  - o aviso do caixa segue a regra do bloco, e "Abrir caixa" só aparece para quem chega à tela do
    Caixa;
  - "N ainda por vir" conta só os de hoje a partir de agora, sem cancelados e finalizados, no fuso do
    negócio;
  - cartões e grade só com o que o perfil vê.
- **Unidade:**
  - o seletor só aparece com mais de uma unidade, e só nas telas da seção 6;
  - cadastro, edição, detalhe, telas da rede e Caixa ficam sem ele;
  - escolher grava o contexto e recarrega a tela nele, sem perder os outros filtros;
  - as telas da seção 6 não mostram mais o filtro do meio.
- **Tokens:** a camada nova sem cor ou medida solta, e o contraste das cores novas sobre o azul.

**Clique real no navegador**, no computador (1280 e 1440 px) e no celular (360 e 390 px):
- a gaveta abre e fecha pelos três caminhos, e o foco volta ao "Menu";
- o "Ajustes" abre e fecha;
- trocar a unidade recarrega a tela nela;
- a barra não cobre o fim de uma lista longa nem o botão de salvar de um formulário;
- na nova venda, a faixa do total fica acima da barra azul no celular e depois do menu entre 992 e
  1199 px, e o "Salvar venda" continua visível e clicável;
- nenhuma tela rola para o lado;
- o console fica sem erro (inclusive de CSP);
- **passar por todas as telas do menu como Admin**: todas abrem, com a moldura nova e o miolo de
  sempre.

## 11a. Tema escuro **(decisão do redator)**

O botão do tema escuro do Duralux (`app-skin-dark`) já está desligado no layout, e o script e a
proteção contra piscar estão comentados. Ninguém usa tema escuro hoje. A moldura nova é só clara, e o
código comentado sai junto com o cabeçalho antigo.

## 12. O que fica para o construtor
- A marcação exata do menu, da faixa de cima e da barra, e como ela convive com o CSS do tema.
- O caminho do seletor de unidade (seção 6), desde que nunca exista seletor sem efeito.
- Como os avisos de hoje (alertas do Bootstrap) ganham o estilo novo: classe nova ou camada sobre
  `.alert`.
- O comportamento sem JS do "Menu" do celular (seção 9).
- Os textos curtos que a spec não fixou, no mesmo tom das telas de entrada.
