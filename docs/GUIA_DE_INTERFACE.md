# Guia de interface

Como as telas do Meu Negócio devem se comportar, de onde vêm essas regras e o que a revisão de
dezembro de 2026 mudou. Vale para tela nova e para ajuste em tela existente. O padrão visual (tema
Duralux, ícones Feather, SweetAlert) está em `.claude/rules/ui-duralux.md`. A decisão de painel e menu
por perfil está na ADR-0035.

## Princípios

1. **Cada perfil vê um ponto de partida próprio.** O painel e o menu mostram o que aquela pessoa usa
   no dia a dia. O que ela não pode abrir não aparece, nem como título de seção vazio. O mesmo número
   é igual para todos os perfis que o veem: o perfil muda o que aparece, não a conta.
2. **Botão e rota dizem a mesma coisa.** Se a rota recusa, o botão não aparece; se o botão aparece, o
   clique funciona. Clique que termina em "sem permissão" é defeito de interface, não de quem clicou.
3. **Ação é botão, e o botão é legível.** "Voltar" e ações secundárias são botões com ícone e texto,
   nunca link solto (o público inclui pessoas mais velhas). O texto do botão tem o tamanho do texto da
   tela, sem caixa alta forçada.
4. **Alvo de toque confortável.** No mínimo 24×24 px em qualquer controle (WCAG 2.2, nível AA). Nos
   controles principais e no celular, 44×44 px.
5. **Nada escapa da tela no celular.** A página não rola para o lado em 390 px; tabela larga rola
   dentro do próprio cartão.
6. **Português correto.** Acento e cedilha em todo texto visível, inclusive no título da aba do
   navegador.
7. **Nada de menu ou coluna vazia.** Se a pessoa não tem nenhuma ação numa linha, o botão "mais
   ações" (⋯) não aparece; se não tem nenhuma ação na tela inteira, a coluna "Ações" some. Um menu
   que abre vazio parece defeito.
8. **Estado vazio explica o próximo passo.** Painel sem bloco, lista sem item e card sem dado dizem o
   que fazer ("Abrir a agenda", "fale com o administrador da conta"), em vez de só mostrar vazio.
9. **Texto que se lê sem esforço.** Texto da tela em 15 px, rótulos e menu em 14 px, botões em 13 px
   sem caixa alta, cabeçalho de tabela e título de seção do menu em 12 px. Campo de formulário vai a
   16 px no celular (abaixo disso o iPhone dá zoom ao tocar). Nenhum texto de leitura abaixo de 12 px
   (`.fs-10`/`.fs-11` sobem para 12). A escala mora em `public/css/mn-tipografia.css`, carregado pelo
   painel e pelas telas de entrada (login, código, troca de senha).
10. **Erro tem saída.** Toda página de erro (404, 403, 419, 500 e as sem página própria, por
   `errors/4xx` e `errors/5xx`) sai em português, com o motivo em palavras e um botão "Voltar ao
   início" (`resources/views/errors/minimal.blade.php`, textos em `lang/pt_BR.json`).

## Componentes deste projeto

| Componente | Uso |
|---|---|
| `.btn.mn-btn-acao` (`public/css/mn-admin.css`) | Ação em card, cabeçalho ou linha de tabela: ícone + texto, 13 px, sem caixa alta, largura do conteúdo. Combine com a cor (`btn-light`, `btn-outline-primary`, `btn-primary`). |
| `.mn-btn-acao-lg` | Atalho principal (ex.: os atalhos do painel): alvo de 44 px. |
| `<x-acoes-linha>` | Menu "mais ações" da linha. Não desenha nada quando a pessoa não tem nenhuma ação, e o divisor só aparece quando há algo antes de "Excluir". Na listagem em que toda ação depende de permissão, esconda também a coluna (`@php $podeAgir = auth()->user()->canAny([...]) @endphp`). |
| `App\Support\Menu\MenuLateral` | Única fonte do menu lateral. Item novo entra aqui, com permissão e plano; a seção sem item some sozinha. |
| `App\Modules\Dashboard\Support\BlocosDoPainel` | Decide os blocos do painel por permissão e plano; o serviço só calcula o que vai aparecer. |
| `App\Modules\Dashboard\Support\AtalhosDoPainel` | Atalhos do topo do painel, cada um seguindo a policy da tela de destino. |

A borda inferior dos botões na última linha de uma tabela é restaurada globalmente em
`mn-admin.css`. O tema a apagava, e o botão parecia cortado ("tampado").

## O que a revisão de dezembro de 2026 mudou

Revisão feita no navegador, tela a tela, com um usuário de cada perfil (Admin, Recepção, Profissional,
Vendedor e Financeiro), no computador (1440 px) e no celular (390 px).

### Painel inicial

- Montado por blocos conforme o perfil (ADR-0035). Recepção e Vendedor não veem receita, despesa,
  saldo nem valores a receber; Financeiro não vê a agenda; quem não tem nenhum bloco vê uma saudação.
- Atalhos no topo ("Nova venda", "Novo cliente", "Caixa do dia", "Nova despesa"), cada um só para quem
  pode usar a tela de destino.
- Cartão do caixa mostra o dinheiro na gaveta agora (abertura + movimentos), não só "aberto/fechado".
- Cartão **Contas**: os botões "Extrato" e "Ver todas as contas" seguem o padrão de botão de ação,
  alinhados e inteiros. Com várias unidades, cada conta mostra a unidade; conta que não é o caixa
  mostra "Saldo não controlado" (o sistema não acompanha saldo de banco, ADR-0011).
- Seções com título ("Atendimento", "Financeiro"), rótulos em português claro ("Agendamentos do mês
  por situação", "Receitas e despesas") e eixo do gráfico em "R$ 80 mil".
- No celular, a página não rola mais para o lado.

### Menu e cabeçalho

- Seção sem item visível não aparece, para qualquer perfil e plano.
- O item continua marcado nas telas internas do módulo (editar cliente, por exemplo).
- Recolher e expandir o menu voltou a funcionar nos dois sentidos.
- Botões do cabeçalho com nome para leitor de tela; no celular, o botão do menu tem 44×44 px e saiu o
  botão que não abria nada.

### Telas por perfil

- Caixa, Agenda, Contas a receber, Contas a pagar, Carteira de clientes, fichas de cliente, serviço e
  produto, extrato da conta e Nova venda mostram só as ações e os dados que o perfil pode usar (regras
  na ADR-0035).
- Agenda: o botão **Cancelar** do detalhe do agendamento voltou a funcionar (o SweetAlert do tema não
  conhece `isConfirmed`; ver `.claude/rules/javascript-telas.md`).
- Nova venda: para quem não vê o cadastro de clientes, o cartão do cliente mostra nome e telefone, sem
  campos "-" que pareciam cadastro incompleto.
- Perfis de acesso: permissões agrupadas na ordem do menu, com descrição do que cada grupo libera.
- Menu "mais ações" nunca abre vazio: em categorias de produto e de despesa, usuários, formas de
  pagamento e unidades, quem só consulta não vê o botão nem a coluna "Ações"; nas parcelas de
  Contas a receber e a pagar, a coluna só aparece quando alguma parcela tem ação.

### Tipografia, fuso e erros (segunda passada, dezembro de 2026)

- Escala de texto do princípio 9 (`public/css/mn-tipografia.css`), conferida em 24 telas no desktop e
  no celular (390 px) sem rolagem lateral, também nas telas de entrada.
- Cartão de Contas a receber e a pagar no celular: nome em cima (até 2 linhas) e valores embaixo. Antes,
  as três colunas espremiam o nome em reticências e quebravam a data no meio.
- Breadcrumb que só repetia o título ("Caixa | Caixa") não aparece mais, nem a barra que apontava para
  ele.
- Caixa: a coluna "Conta" diz **Gaveta** por escrito, e não com um ícone solto, nas linhas em
  dinheiro.
- Cartão de título: o selo "x/y pagas" foi para a linha do número (dentro do nome cortado ele sumia no
  celular), e o nome usa o tamanho do texto da tela, não o do botão.
- Botões Voltar/Salvar dos formulários nunca passam da metade da barra (entre 576 e 620 px a página
  rolava para o lado).
- Horários e datas na hora de Brasília (ADR-0036): a venda das 22h aparece às 22h, no dia em que
  aconteceu.
- Endereço com texto no lugar do número e registro de outra unidade respondem "Página não
  encontrada", e não mais "erro inesperado".

### Consistência

- Cor primária única (#3454d1) também na paginação, nas abas e nos botões de contorno.
- Caixa: "Voltar para hoje" e "Ver por período" no padrão de botão de ação.
- Acentos corrigidos em Clientes, Usuários, Assinatura, aviso de limite do plano, confirmação de
  identidade e título das abas ("Meu Negócio").

## Recomendações para depois

- **Permissões de venda separadas da agenda** (`venda.*`), se algum cliente pedir "vende, mas não mexe
  na agenda".
- **Texto ajustável pela pessoa** (A+ / A−), como recomenda a Nielsen Norman Group para o público mais
  velho. A escala atual já atende ao mínimo; o ajuste seria por preferência.

## Fontes

- Nielsen Norman Group, *10 Usability Heuristics for User Interface Design*:
  https://www.nngroup.com/articles/ten-usability-heuristics/
- Nielsen Norman Group, *Usability for Senior Citizens* (alvos maiores, texto ajustável):
  https://www.nngroup.com/articles/usability-seniors-improvements/
- U.S. HHS, *Health Literacy Online*, seção 3.3 (texto de no mínimo 16 px; maior para idosos):
  https://odphp.health.gov/healthliteracyonline/2016/display/section-3-3/
- Stanford University IT, *All caps* (caixa alta reduz a legibilidade do texto):
  https://uit.stanford.edu/accessibility/learn-about/typography/all-caps
- W3C, *Understanding SC 2.5.8: Target Size (Minimum)*, WCAG 2.2:
  https://www.w3.org/WAI/WCAG22/Understanding/target-size-minimum.html
- Toptal, *Dashboard Design Best Practices*:
  https://www.toptal.com/designers/ui/dashboard-design-best-practices
- JourneyTeam, *Role-Based Dashboards* (painéis por papel mudam o ponto de partida, não os números):
  https://www.journeyteam.com/resources/blog/role-based-dashboards-10-dashboard-tiles-every-cfo-and-coo-should-have/
- Microsoft, *Role Centers* (página inicial por papel no Dynamics NAV):
  https://learn.microsoft.com/en-us/previous-versions/dynamicsnav-2015/jj651625(v=nav.80)
