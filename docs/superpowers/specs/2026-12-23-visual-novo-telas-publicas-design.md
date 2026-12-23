# Visual novo das telas públicas: página inicial e telas de entrada

> Spec de design. Base visual: protótipos aprovados pelo dono do projeto em 2026-12-23 (mantidos fora
> do repositório, em `.superpowers/brainstorm/`, que o git ignora). Esta spec descreve o que os
> protótipos mostram e acrescenta as telas que mudam junto sem terem sido desenhadas. Onde os dois
> divergirem, vale a spec. Decisões que não vieram do dono estão marcadas **(decisão do redator)**.

## 1. Intenção e porquê

O dono quer uma **cara nova e mais moderna**. A queixa concreta é com o tema Duralux: "meio quadrado
demais", e algumas organizações de tela de que ele não gosta. Hoje há dois visuais: a página inicial
já é Tailwind (fontes próprias, cantos arredondados), mas quem clica em "Entrar" cai no cartão padrão
do Duralux. Parece outro produto.

Esta é a **etapa 1 de 3** de um "pente fino" do sistema:

1. **Esta spec.** Página inicial e telas de entrada. Aqui nasce a **linguagem visual nova** (cores,
   fontes, cantos, sombras, tamanho de campo e botão).
2. **Depois.** Levar a linguagem ao painel inteiro com uma camada de CSS por cima do Duralux, sem
   trocar a tecnologia. A troca de front foi analisada e adiada pelo dono: o desejo é melhorar o
   visual, não mudar o jeito de escrever as telas.
3. **Depois.** Pente fino tela a tela, uma área por PR (painel, agenda, venda, financeiro, caixa,
   cadastros, configurações), mexendo na organização que incomoda.

**O público inclui idosos.** Regras que já valem no projeto e pesam aqui: "Voltar" e ações
secundárias são **botões**, nunca link solto; texto de leitura a partir de 15 px; alvo de toque de
44 px nos controles principais (`docs/GUIA_DE_INTERFACE.md`).

**Sucesso:** quem sai da página inicial para o login sente que continua no mesmo produto; as telas
de entrada ficam mais claras para quem lê de óculos; nada do que protege essas telas se perde.

## 2. Objetivos, não-objetivos e antiobjetivos

**Objetivos**
- Página inicial remodelada, com mais seções (seção 6).
- Um layout novo para **todas** as telas de entrada (seção 4), com o conteúdo de cada uma revisto
  (seção 5).
- Rótulo em cima de cada campo, botão "Mostrar" na senha, regras da senha ao vivo no cadastro e na
  redefinição, e uma tela nova "Confira seu e-mail" depois de pedir o link.

**Não-objetivos (desta etapa)**
- O painel interno (`layouts/app`) não muda. As páginas de erro (`errors/minimal`) e os e-mails
  (`emails/*`) também ficam como estão: aparecem dentro do sistema e entram na etapa 2.
- Nenhuma regra de negócio muda: limites de tentativa, throttles, GuardaBot, Turnstile, mensagem
  genérica do "esqueci a senha", fluxos do 2FA e do computador autorizado seguem idênticos.
- Sem preço cobrado: os planos aparecem só como informação (não há gateway).

**Antiobjetivos (seria fracasso mesmo funcionando)**
- **Anunciar dados ou defesas.** Em tela pública, segurança aparece como **controle de acesso do
  administrador**. Nunca dizer que o sistema guarda CPF, telefone ou histórico dos clientes, nem
  detalhar as defesas (anti-robô, número de tentativas antes do bloqueio, acesso em massa). Pedido
  explícito do dono: isso chama atacantes a "tirar a prova".
- **Prova social inventada.** Sem depoimentos, logos de clientes ou "mais de mil negócios": o sistema
  ainda não tem clientes reais.
- **GitHub ou "código aberto" na página inicial.** O dono pediu para tirar. Sai também o link
  "GitHub" do menu e do rodapé de hoje.
- **Link minimalista** no lugar de botão, ou texto de leitura abaixo de 15 px.
- **Quebrar um componente compartilhado** com o painel interno (`<x-ajuda-codigo>`,
  `<x-codigo-verificacao>`, `mn-admin.js`) para servir às telas de entrada.

## 3. Linguagem visual (os valores)

Os mesmos valores servem à página inicial (Tailwind, `resources/css/landing.css`, que já tem a
paleta da marca em `@theme`) e às telas de entrada.

**Onde os valores moram (pedido do dono durante a construção):** num arquivo só,
`public/css/mn-tokens.css` (`:root { --mn-* }`). A camada das telas de entrada só usa `var(--mn-*)`,
o `@theme` da página inicial aponta para as mesmas variáveis e o painel (etapa 2) também partirá
dele. Cor nova entra primeiro nesse arquivo; trocar uma cor não pode exigir caçar valores espalhados.

**Cores**
| Papel | Valor |
|---|---|
| Azul da marca (botão principal, destaque) | `#3454d1`; mais escuro `#2740b4`, `#21358f`; claro `#eef1fd`, `#bdc8f6` |
| Painel azul (degradê, 150°) | `#3f5fe0` → `#2740b4` (55%) → `#1d2f86`, com um brilho verde `rgba(14,166,111,.35)` desfocado num canto |
| Verde de acento (ok, ligado) | `#0ea66f`; fundo claro `#e6f6ef`; texto `#0b7f55` |
| Texto | `#0f1729`; secundário `#4a5468` |
| Borda de campo | `#d5d9e2` (1,5 px) |
| Fundo "malha" | `#f6f7fb` com dois brilhos radiais: azul `#dfe5fb` no alto à esquerda, verde `#d9f2e6` embaixo à direita |
| Bloco escuro (controle de acesso) | `#0e1640` com brilho azul `rgba(63,95,224,.45)` no alto à direita |

**Fontes** (Google Fonts, origens já liberadas na CSP em `config/seguranca.php`):
**Bricolage Grotesque** nos títulos (500 a 800) e **Hanken Grotesk** no texto (400 a 700), as mesmas
da página inicial de hoje.

**Formas e tamanhos**
| Peça | Valor |
|---|---|
| Cartão do formulário | 540 px de largura, canto 28 px, respiro 38/40 px, sombra `0 24px 60px rgba(39,64,180,.12), 0 2px 6px rgba(15,23,41,.05)` |
| Painel azul | canto 24 px, afastado 14 px da borda da janela |
| Título do cartão | 32 px (27 px no celular), Bricolage 800 |
| Subtítulo e texto | 16 px |
| Rótulo do campo | 16 px, peso 600, **acima** do campo, ligado por `for`/`id` |
| Campo | 56 px de altura (54 px no celular), canto 16 px, texto 16 px, ícone à esquerda |
| Botão principal | pílula (`999px`), 58 px de altura, 17 px, sombra azul suave |
| Botão secundário | pílula, 50 px, fundo `#eef1fd`, texto `#21358f` |
| Botão de saída ("Voltar…", "Sair") | pílula, 50 px, fundo branco, borda 1,5 px `#d5d9e2`, seta à esquerda |
| Foco | contorno visível (`0 0 0 4px rgba(52,84,209,.25)` ou equivalente) em campo e botão |

Nada de texto de leitura abaixo de 15 px; rótulos pequenos (etiquetas, títulos de grupo em caixa
alta) a partir de 12 px. Animações respeitam `prefers-reduced-motion`.

## 4. Layout das telas de entrada (`layouts/auth.blade.php`)

O layout é reescrito; o arquivo e o nome continuam (as 9 telas abaixo já o estendem).

**Computador (≥ 992 px).** A janela é dividida em duas colunas (~38% / 62%) sobre o fundo "malha":

- **Esquerda: painel azul da marca.** Logo branco + "Meu Negócio" no alto; um **título** e um
  **miolo** próprios de cada tela (seção 5); um **cartão translúcido** no rodapé do painel, também por
  tela. O logo é link para a página inicial, salvo nas telas com `@section('sem-voltar-ao-site')`.
- **Direita: cartão branco** centralizado, com o conteúdo da tela.

**Celular e tablet em pé (< 992 px).** Sem painel e sem cartão: tela limpa, fundo branco com dois
brilhos discretos nos cantos (azul no alto à direita, verde embaixo à esquerda). No alto, só o logo
colorido + "Meu Negócio" (link para a página inicial, com a mesma exceção). Abaixo, uma **etiqueta**
curta (pílula azul-clara com um ponto verde) com o recado da tela, e então o conteúdo. **A faixa
azul no topo do celular foi reprovada pelo dono**: não usar.

**A saída fica no fim do cartão** (opção "3B" aprovada): depois das ações da tela, uma linha com
"ou" no meio e o botão de saída na largura do cartão. A seta "Voltar ao site" no canto do layout de
hoje **sai**; cada tela escolhe a própria saída (seção 5). No celular isso cai abaixo da dobra: o
dono aceitou.

**O que o layout continua fazendo (sem mudança de comportamento):**
- os avisos `session('sucesso')` e `session('erro')` no alto do cartão (agora arredondados, com
  ícone, verde e vermelho), inclusive o botão "Baixar o arquivo" do `download_automatico` e o
  `<meta name="download-automatico">`;
- `csrf-token`, título da aba por `@yield('titulo')`, `@stack('js')`;
- carregar `mn-tipografia.css` e `public/js/mn-admin.js` (spinner no envio, download automático).

**Bootstrap e o tema continuam carregados neste layout** **(decisão do redator)**. As telas usam
peças que dependem deles e que não são desta spec: `<x-codigo-verificacao>`, `<x-ajuda-codigo>`
(também usado no painel), o `spinner-border` do computador autorizado e a validação
`is-invalid`/`invalid-feedback`. O visual novo entra como **uma camada própria**, carregada depois do
tema (por exemplo `public/css/mn-entrada.css`, servida por `asset()` + `?v=filemtime` como as outras
de `public/css`). É o mesmo caminho que a etapa 2 vai seguir no painel.

## 5. Tela a tela

Textos entre aspas são os da tela. Onde o teste de hoje confere um texto, ele vem marcado
**[teste]** e deve continuar igual.

### 5.1 Login (`auth::login`)
- **Painel.** Título "Sua agenda, suas vendas e seu caixa num lugar só." Grupo **"No dia a dia"**:
  "Agenda por profissional", "Financeiro, caixa e estoque integrados", "Várias unidades, uma conta".
  Grupo **"Controle de acesso"**: "Código do celular para entrar", "Só computadores que você
  autorizou", "Cada pessoa vê só o que o perfil permite". Cartão: **"Quem decide o acesso é você"** /
  "O administrador escolhe quem entra, de qual computador e com quais permissões."
- **Etiqueta no celular:** "Agenda, vendas e caixa num lugar só".
- **Cartão.** "Que bom te ver de novo" / "Entre para ver sua agenda e o caixa do dia." Campos
  **E-mail** (ícone envelope) e **Senha** (ícone cadeado + "Mostrar"). `<x-guarda-bot::protecao />`.
  Botão "Entrar". Lado a lado (empilhados no celular): **"Esqueci minha senha"** **[teste]** e
  "Criar conta grátis". "ou" + **"Voltar ao site"**.
  (No protótipo o botão dizia "Esqueci a senha"; fica "Esqueci minha senha" porque o teste confere e a
  troca de senha cita esse nome **(decisão do redator)**.)

### 5.2 Cadastro (`auth::registrar`)
- **Painel.** "Comece hoje, com 15 dias do Pro grátis." Grupo "O que vem na conta": "Agenda, vendas
  e caixa do dia", "Financeiro e estoque", "Análise da carteira por IA", "Controle de quem acessa".
  Cartão: "Sem cartão de crédito" / "Quando o teste acabar, a conta continua no plano Grátis, sem
  apagar nada."
- **Etiqueta:** "Comece com 15 dias do Pro grátis".
- **Cartão.** "Crie sua conta grátis" / "Leva um minuto. A conta já começa com 15 dias do plano Pro."
  Campos, nesta ordem: **Seu nome** (ícone pessoa), **Nome do seu negócio** (ícone loja; é o campo
  `empresa`), **E-mail**, **Crie uma senha** (+ "Mostrar"), regras ao vivo (seção 7), **Repita a
  senha** (+ "Mostrar"). `minlength="10"` continua no campo de senha **[teste]**. Proteção do
  GuardaBot. Botão "Criar minha conta". Secundário "Já tenho conta" (vai ao login). "ou" + "Voltar ao
  site".

### 5.3 Esqueci minha senha (`auth::esqueci-senha`), dois estados
- **Painel** (o mesmo nas três telas de recuperação). "Recuperar o acesso é rápido." e três passos
  numerados: "Digite o e-mail da sua conta", "Abra o link que enviamos", "Crie a senha nova". O passo
  atual vem destacado (fundo branco, número azul); os anteriores, com ✓ verde. Cartão: "Senha nova" /
  "10 caracteres ou mais, com letras e números."
- **Etiqueta:** "Recuperar o acesso é rápido".
- **Estado "pedir"** (passo 1). "Esqueceu a senha?" / "Sem problema. Digite o e-mail da sua conta e
  enviaremos um link para você criar uma senha nova." Campo **E-mail da sua conta**. Proteção do
  GuardaBot. Botão "Enviar o link". "ou" + **"Voltar para o login"**.
- **Estado "confira seu e-mail"** (passo 2, **tela nova**). Envelope num quadrado azul-claro.
  "Confira seu e-mail" / "Se existir uma conta com **{e-mail digitado}**, enviamos para ela um link
  para criar uma senha nova. O link vale por 60 minutos." Dica em caixa amarela clara: "Não chegou em
  alguns minutos? Procure na caixa de **spam** ou **lixo eletrônico**." Botão principal "Voltar para o
  login"; secundário "Enviar o link de novo".
  - **A mensagem é a mesma exista ou não a conta, e também quando o envio falha** — é o que impede a
    tela de virar oráculo de cadastro (ADR-0020). O estado vem do envio do formulário, nunca do
    resultado do `Password::sendResetLink`.
  - **"Enviar o link de novo" volta ao estado "pedir" com o e-mail já preenchido** **(decisão do
    redator)**: a pessoa clica em "Enviar o link" de novo e passa outra vez pela proteção (Turnstile).
    Não há reenvio direto a partir da tela de confirmação.
  - O e-mail exibido é o que a pessoa digitou, escapado; não fica na URL.
  - Recarregar a página ou entrar de novo em `senha.solicitar` sem ter enviado mostra o estado "pedir".

### 5.4 Redefinir a senha (`auth::redefinir-senha`, pelo link do e-mail)
- **Painel** de recuperação, passo 3 destacado. **Etiqueta:** "Recuperar o acesso é rápido".
- **Cartão.** "Crie sua senha nova" / "Escolha uma senha que você não use em outro lugar." A conta
  aparece como **texto** numa faixa cinza-clara ("Conta: **{e-mail}**"), não mais como campo travado;
  o `email` e o `token` seguem num campo escondido **[teste: o e-mail e o token aparecem na página]**.
  Campos **Senha nova** (+ "Mostrar"), regras ao vivo, **Repita a senha nova** (+ "Mostrar").
  `<x-guarda-bot::armadilha />`. Botão "Salvar a senha nova". "ou" + "Voltar para o login".
- Ao salvar, volta ao login com o aviso verde **"Senha redefinida com sucesso"** **[teste]**.

### 5.5 Código do 2FA no login (`auth::dois-fatores`) **(decisão do redator; não prototipada)**
- **Painel.** "Falta só o código do celular." Passos: "Abra o aplicativo autenticador", "Procure
  Meu Negócio", "Digite os 6 números". Cartão: "O código muda a cada 30 segundos" / "Se não der
  tempo, espere o próximo e digite de novo."
- **Etiqueta:** "Falta só o código do celular".
- **Cartão.** Título **"Verificação em duas etapas"** **[teste]**, subtítulo "Confirme que é você" e
  o texto de hoje. `<x-codigo-verificacao>` e `<x-ajuda-codigo>` **sem mudança** de texto, de marcação
  nem de comportamento: os textos são fixos (`2026-12-20-codigo-2fa-e-exportacao-design.md`). Só o que
  está em volta muda. "ou" + **"Voltar para o login"** **[teste]**.

### 5.6 Confirme seu e-mail (`auth::verificar-email`) **(decisão do redator; não prototipada)**
- **Painel.** "Falta só um passo." Passos: "Criar a conta" (feito), "Confirmar o e-mail" (atual),
  "Começar a usar". Cartão: "Por que confirmar?" / "Assim, se você esquecer a senha, o link de
  recuperação chega no lugar certo."
- **Etiqueta:** "Falta só um passo".
- **Cartão.** Envelope; "Confirme seu e-mail"; o texto de hoje com o e-mail **[teste]**; a dica do
  spam no mesmo molde do 5.3. Botão "Reenviar link de confirmação". "ou" + botão de saída **"Sair e
  entrar com outra conta"** (era `btn-link`; vira botão).

### 5.7 Troca de senha obrigatória (`seguranca::trocar-senha`) **(decisão do redator; não prototipada)**
- Continua com `sem-voltar-ao-site`: sem link no logo e sem "Voltar ao site".
- **Painel.** "Hora de criar uma senha nova." Cartão: "Dica" / "Uma frase curta com um número é fácil
  de lembrar e difícil de adivinhar."
- **Etiqueta:** "Hora de criar uma senha nova".
- **Cartão.** Conteúdo e regras de hoje (quatro regras ao vivo, tentativas restantes, frase "Não
  lembra a senha atual?…"), com o visual novo dos campos e da lista de regras. Saídas no fim: "Voltar
  ao sistema" (só na troca opcional) e "Sair do sistema", depois do "ou".

### 5.8 Computador autorizado (`seguranca::computador-autorizacao`) **(decisão do redator; não prototipada)**
- Continua com `sem-voltar-ao-site`. Os cinco estados (`pedir`, `esperando`, `recusado`,
  `admin-sem-link`, `admin`), o JS (`resources/js/computador-autorizacao.js`: raiz
  `[data-computador-autorizacao]`, `data-estado`, consulta a cada 5 s, `[data-verificar-agora]`,
  `[data-aviso-consulta]`) e todos os textos ficam como estão.
- **Painel.** "Este computador precisa de liberação." Passos para a equipe: "Pedir a autorização",
  "O administrador aprova", "O sistema abre sozinho" (atual: 1 em `pedir` e `recusado`, 2 em
  `esperando`). Para o Admin (`admin`, `admin-sem-link`): "Enviar o link", "Abrir o link no e-mail",
  "O computador entra sozinho". Cartão: "A liberação vale para este navegador." / "Outro navegador ou
  janela anônima pedem uma nova."
- **Etiqueta:** "Este computador precisa de liberação".
- **Cartão.** Conteúdo de hoje, com o visual novo; "Sair" vai para o fim, depois do "ou".

### 5.9 Link do e-mail do computador (`seguranca::computador-email`) **(decisão do redator; não prototipada)**
- Pública e com `sem-voltar-ao-site`. Estados `confirmar`, `pronto` e `invalido` e textos de hoje.
- **Painel.** "Aprovar um computador novo." Sem passos nem cartão.
- **Etiqueta:** "Aprovar um computador novo".
- **Cartão.** Conteúdo de hoje com o visual novo; o aviso "Não foi você?" continua vermelho.

## 6. Página inicial (`resources/views/landing.blade.php`)

Reescrita na mesma pilha de hoje (Tailwind 4 via Vite: `landing.css` + `landing.js`). Mesma
linguagem das telas de entrada. A rota `/` continua mandando quem está logado ao painel. De cima para
baixo:

1. **Cabeçalho fixo.** Logo + "Meu Negócio"; menu com âncoras **Recursos · Por dentro · Controle de
   acesso · Planos · Dúvidas**; botões "Entrar" (borda) e "Criar conta grátis" (sólido). Ganha sombra
   ao rolar (já existe). No celular: logo, botão **"Entrar"** visível e o botão do menu, que abre as
   âncoras e "Criar conta grátis" **(decisão do redator: hoje o "Entrar" some no celular)**.
2. **Topo.** Etiqueta "15 dias do plano Pro grátis, sem cartão". Título "Tudo do seu negócio **em um
   só lugar.**" (a parte em negrito em azul). Texto "Agenda, vendas, financeiro, caixa e estoque
   conversando entre si. Feito para clínicas, salões, massoterapia e profissionais autônomos." Botões
   "Começar grátis →" e "Já tenho conta". Linha de ✓: "No computador e no celular", "Várias unidades
   numa conta", "Sem instalar nada", "Código no celular para entrar". À direita, uma **vitrine**: o
   painel do sistema desenhado em HTML dentro de um bloco azul igual ao painel do login (números,
   barras, três horários da agenda), com dois cartões flutuantes ("Venda registrada · R$ 180,00 ·
   Pix", "Caixa de hoje fechado · Conferido às 19:02"). **Os números são ilustração.**
3. **Faixa "Feito para quem atende e vende todo dia".** Quatro etiquetas com ícone: "Clínicas de
   estética e fisioterapia", "Salões e barbearias", "Massoterapia", "Profissionais autônomos". Substitui
   os cartões com emoji.
4. **Recursos (mosaico).** "Do agendamento ao caixa, sem trocar de sistema" / "Os módulos conversam
   entre si: o atendimento finalizado já cobra, lança no financeiro e baixa o estoque." Peças: **Agenda
   por profissional** (grande, com uma miniatura de semana), **Vendas**, **Caixa do dia** (selo Pro),
   **Financeiro** (selo Pro), **Estoque** (selo Pro), **Análise da carteira por IA** (selo Pro; "Quem
   está sumindo, quem compra mais e quem acabou de chegar, explicado em português", com as etiquetas
   de exemplo "Campeões · 12", "Em risco · 5", "Novos · 8"), **Várias unidades, uma conta**. Abaixo, a
   faixa **"E também"**: "Taxa da maquininha por forma de pagamento" (Pro), "Recebíveis do cartão"
   (Pro), "Desconto com limite por perfil", "Perfis de acesso por permissão", "Painel do jeito de cada
   perfil", "Fotos dos produtos", "Exportação para Excel e PDF", "Recibo da venda".
   **(Decisão do redator:** o protótipo não tinha o selo Pro no caixa nem nas duas etiquetas da
   maquininha e dos recebíveis, mas os três estão no grupo `verificar.plano:financeiro` de
   `routes/web.php`. Sem o selo, a página prometeria ao plano Grátis algo que o sistema recusa. Nas
   etiquetas da faixa, o "Pro" é um selo pequeno dentro da própria etiqueta.)
5. **Por dentro.** "Veja como é usar no dia a dia" / "Escolha uma aba para ver." Abas **Agenda ·
   Venda · Caixa do dia · Financeiro**, cada uma com uma tela **desenhada em HTML** (agenda da semana;
   carrinho com itens, total e forma de pagamento; caixa com abertura, entradas, saídas e saldo;
   parcelas a receber com situação). Os painéis de **Caixa do dia** e **Financeiro** levam o selo Pro
   no título. **(Decisão do redator:** desenho em HTML, não captura de tela. As
   etapas 2 e 3 vão mudar as telas internas, e uma captura envelheceria logo. Por isso o texto não diz
   "telas de verdade".)
6. **Como funciona.** "Comece em três passos": "Crie sua conta" (Em um minuto. Ela já nasce com
   exemplos para você explorar sem medo.), "Cadastre sua equipe" (Serviços, produtos e as pessoas que
   atendem, cada uma com o seu perfil de acesso.), "Atenda e acompanhe" (Agende, venda e veja o caixa e
   o financeiro se atualizarem sozinhos.). Números em círculos ligados por uma linha tracejada.
7. **Controle de acesso** (bloco escuro). "Você decide quem entra e o que cada pessoa vê" / "O
   administrador da conta escolhe quem acessa, de qual computador e com quais permissões. Quem saiu da
   equipe perde o acesso num clique, e tudo o que muda fica registrado com o nome de quem fez." Seis
   itens: "Perfis de acesso: cada pessoa vê só o que precisa", "Código do celular para entrar", "Só
   computadores que você autorizou", "Desligar o acesso de alguém num clique", "Confirmação antes de
   mexer em usuários e permissões", "Histórico de quem alterou o quê". Ao lado, cartão branco
   "Configurações de acesso da sua conta" com quatro linhas e selos ("Código do celular para entrar ·
   Ligado", "Só computadores autorizados · Ligado", "Confirmar antes de mexer em usuários · Ligado",
   "Troca de senha a cada 90 dias · Sugerido") e, embaixo, uma barra com "Nota 90 de 100". Respeita o
   antiobjetivo da seção 2.
8. **Planos.** "Comece grátis. Cresça quando precisar." / "Cada unidade tem o seu plano. A conta
   nasce com 15 dias do Pro para você testar tudo." Dois cartões: **Grátis** ("R$ 0", "Para começar a
   organizar uma unidade.", "Agenda e vendas", "Clientes, serviços e produtos", "Até 2 pessoas
   usando", botão "Criar conta grátis") e **Pro** (destacado, selo "Mais completo", "R$ 79,90 por
   unidade, por mês", "Tudo do Grátis, mais o controle do dinheiro.", "Financeiro: a receber, a pagar
   e caixa", "Estoque com baixa automática", "Análise da carteira por IA", "Até 15 pessoas usando",
   botão "Testar 15 dias grátis"). **Preço e número de pessoas vêm da tabela `planos`**
   (`preco_por_licenca`, `max_usuarios`) **(decisão do redator)**, para a página não desmentir o
   sistema. O "por mês" foi confirmado pelo dono.
9. **Dúvidas.** "Perguntas frequentes", em duas colunas (uma no celular), com `<details>`: abre e
   fecha sem JavaScript; a primeira vem aberta.
   - **Como funciona o teste grátis?** A conta nasce com 15 dias do plano Pro. Quando o teste acaba,
     ela passa para o plano Grátis sem apagar nada do que você cadastrou.
   - **Preciso instalar alguma coisa?** Não. O Meu Negócio funciona no navegador do computador, do
     tablet ou do celular. É só entrar com o seu e-mail e a sua senha.
   - **Funciona no celular?** Sim. As telas se ajustam ao aparelho, então dá para consultar a agenda e
     registrar uma venda pelo celular.
   - **Posso ter mais de uma unidade?** Pode. Uma conta reúne várias unidades: clientes, serviços e
     produtos são compartilhados, e agenda, caixa e financeiro ficam separados por unidade. Cada
     unidade tem o seu plano.
   - **Como controlo quem acessa?** O administrador cadastra cada pessoa com um perfil de acesso, que
     define o que ela vê e pode fazer. Ele também pode exigir o código do celular para entrar, limitar
     o acesso aos computadores aprovados e desligar o acesso de quem saiu da equipe.
   - **Quantas pessoas podem usar?** No plano Grátis, até {max_usuarios do Grátis} pessoas por unidade.
     No Pro, até {max_usuarios do Pro}. (Valores da tabela `planos`.)
10. **Chamada final** (bloco azul). "Pronto para organizar seu negócio?" / "Crie sua conta e comece a
    usar agora. Sem cartão, sem instalação." Botões "Criar conta grátis" e "Entrar".
11. **Rodapé.** Logo; "Gestão para pequenos negócios que atendem e vendem todo dia."; colunas
    **Produto** (Recursos, Por dentro, Controle de acesso, Planos) e **Acesso** (Entrar, Criar conta).
    Sem GitHub. Linha de baixo com "© {ano} Meu Negócio".

**No celular** (390 px): tudo numa coluna; o mosaico vira lista; os dois planos empilham; a vitrine
do topo vai para baixo do texto, menor, sem cortar os cartões flutuantes; a página não rola para o
lado.

## 7. Comportamentos com JavaScript

Todo script inline leva `@nonce`; nada de `on*=` (o `BladeLintTest` barra). Sem JS, tudo funciona.

- **"Mostrar" a senha.** Botão (`type="button"`) dentro do campo que alterna `type="password"`/`text`;
  rótulo "Mostrar"/"Esconder", `aria-pressed` e `aria-label` ("Mostrar a senha"/"Esconder a senha").
  Sem JS, o botão não aparece. Um listener delegado serve às telas de entrada (login, cadastro,
  redefinição, troca de senha); onde mora (por exemplo, em `mn-admin.js` com um atributo
  `data-mostrar-senha`) fica para o construtor, desde que não mude nada no painel.
- **Regras da senha ao vivo** (cadastro e redefinição): "10 caracteres ou mais" e "Letras e números",
  com círculo vazio que vira ✓ verde enquanto a pessoa digita, as mesmas regras do servidor (letra
  Unicode + dígito). Lista ligada ao campo por `aria-describedby`. A troca de senha já tem as suas
  quatro regras; o visual da lista passa a ser o mesmo. Sem JS, a lista é só o texto das regras.
- **Abas do "Por dentro"** (`landing.js`): `role="tablist"`/`tab`/`tabpanel`, setas do teclado. Sem
  JS, os quatro painéis aparecem um embaixo do outro.
- **Menu do celular** e **sombra do cabeçalho**: já existem em `landing.js`; continuam.
- **Entrada suave** das seções: pode continuar, desligada com `prefers-reduced-motion`.

## 8. Restrições

- **CSP (ADR-0023):** `@nonce` em todo `<script>` inline; nenhuma origem nova além das que já estão em
  `config/seguranca.php` (Google Fonts, Cloudflare Turnstile).
- **GuardaBot (ADR-0024):** `<x-guarda-bot::protecao />` no login, cadastro e esqueci a senha;
  `<x-guarda-bot::armadilha />` na redefinição, no 2FA e no link do computador. Sem mudar onde ficam
  dentro dos formulários.
- **Mensagem genérica no esqueci a senha (ADR-0020):** seção 5.3.
- **Componentes compartilhados:** `<x-codigo-verificacao>`, `<x-ajuda-codigo>` e `mn-admin.js` também
  servem ao painel. Ajuste visual só por CSS com escopo nas telas de entrada.
- **Testes que conferem texto de tela** (os marcados **[teste]**) continuam passando. Os que conferem
  o texto antigo da regra da senha (`'mín. 10 caracteres'` em `Auth/SenhaForteTest`) passam a conferir
  o texto novo ("10 caracteres ou mais"); `minlength="10"` continua.
- **Celular:** a 390 px nenhuma tela rola para o lado; o widget do Turnstile (300 × 65 px) cabe.

## 9. Verificação

Segue a régua de `.claude/rules/testes-por-feature.md`:
- **Tela:** cada tela de entrada e a página inicial respondem 200 e mostram o texto-chave.
- **Recusa e segurança do esqueci a senha:** o estado "confira seu e-mail" aparece **igual** para
  e-mail cadastrado, não cadastrado e com falha de envio; "Enviar o link de novo" volta ao formulário
  com o e-mail preenchido.
- **Planos:** a página inicial mostra preço e número de pessoas vindos da tabela `planos`.
- **Antiobjetivos:** a página inicial não contém "GitHub", "CPF" nem "robô".
- **JS (clique real no navegador):** "Mostrar" alterna o campo; as regras acendem; as abas trocam; o
  menu do celular abre; nenhum erro de CSP no console. Conferir a 390 px e a 1280 px.

## 10. O que fica para o construtor

- A organização do CSS da camada nova (um arquivo ou mais) e das partials do layout (por exemplo, uma
  seção Blade para o painel e outra para a etiqueta de cada tela).
- Os ícones (SVG em linha, no estilo dos de hoje) e os pequenos ajustes de espaço que a tela real
  pedir.
- Como o estado "confira seu e-mail" chega à view (flash de sessão, por exemplo), respeitando a seção
  5.3.
- A ordem dos commits e a divisão em PRs (landing e telas de entrada podem ir separadas).
