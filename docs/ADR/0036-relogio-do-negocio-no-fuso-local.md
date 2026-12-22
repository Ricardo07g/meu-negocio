# ADR-0036 — Relógio do negócio no fuso local

- **Status:** Aceito
- **Data:** 2026-12-22
- **Contexto:** o app roda em UTC (`config/app.php`). A auditoria e a IA já tinham fuso próprio
  (`auditoria.fuso`, `ia.fuso`, `App\Support\DiaLocal`). Código: `App\Support\Relogio`,
  `config('app.fuso_local')`.

## Contexto

O servidor e o banco trabalham em UTC, e isso está certo: um instante gravado em UTC não muda de
sentido quando o horário de verão volta ou quando uma unidade fica em outro estado. Mas o negócio
vive no relógio de Brasília, e o código perguntava "que dia é hoje?" ao servidor (`today()`,
`now()->toDateString()`). A partir das 21h de Brasília, o servidor já está no dia seguinte:

- a tela do Caixa abria no dia seguinte, e o caixa aberto de manhã "sumia";
- a venda em dinheiro das 22h procurava o caixa de amanhã e era recusada por "caixa fechado";
- o recebimento da noite aparecia no dia seguinte e com a hora três horas adiantada;
- a parcela que vence hoje aparecia como vencida;
- o painel contava os agendamentos de amanhã como "hoje", e a venda da noite de 31/12 entrava na
  receita de janeiro.

É o horário em que salão e clínica ainda estão abertos. Não se trata de um caso raro.

## Decisão

**O app continua em UTC, e o "hoje" e o "agora" do negócio passam por uma fonte só:
`App\Support\Relogio`**, no fuso de `config('app.fuso_local')` (`APP_FUSO_LOCAL`, padrão
`America/Sao_Paulo`). Código de negócio não chama `today()` para saber o dia.

Cada coluna de data pertence a uma de três famílias, e cada família tem uma regra:

| Família | Exemplos | Gravar | Comparar / filtrar | Exibir |
|---|---|---|---|---|
| **Data do calendário** (`date`) | `caixas.data`, `lancamentos.data`, `data_vencimento`, `vendas_produto.data`, `mes_referencia` | `Relogio::hoje()` | com `Relogio::hoje()` | como está |
| **Instante em UTC** (`datetime`/`timestamp`) | `baixas_*.data`, `estornado_em`, `fechado_em`, `created_at` | `now()`, em UTC como sempre | dia/mês local por `Relogio::diaEmUtc()` / `mesEmUtc()` (intervalo semiaberto) | `Relogio::local($instante)` |
| **Relógio de parede** (gravado como digitado) | `agendamentos.inicio`/`fim` | como digitado | com `Relogio::parede()` / `Relogio::hoje()` | como está |

- `Relogio::hoje()` devolve a data `Y-m-d` local. `agora()` devolve o instante no fuso local, de
  onde saem semana e mês. `parede()` devolve `Y-m-d H:i:s` sem fuso. `diaEmUtc()`/`mesEmUtc()`
  convertem o dia ou o mês local nas bordas UTC (reaproveitam o `DiaLocal`).
- Validação também segue o dia local: o "não abre caixa de amanhã" compara com
  `Relogio::hoje()`, e não com o `today` do validador.
- **Nenhuma migração reescreve datas.** Coluna `date` antiga fica como está: um lançamento gravado
  depois das 21h com o dia UTC continua com aquele dia. Já a leitura por instante muda de dia: a
  baixa antiga feita entre 21h e 24h passa a aparecer no dia local na linha do tempo, no resumo por
  forma, no painel e no extrato. No caso raro de um caixa aberto "para amanhã" antes desta mudança
  (a validação aceitava), a conferência daquele fechamento pode não bater com a linha do tempo.
- Sangria e reforço levam a data do **próprio caixa** (num caixa de ontem esquecido aberto, são
  movimento de ontem). A baixa lê o dia uma vez só, para o caixa achado e o lançamento não caírem
  em dias diferentes na virada da meia-noite.
- A expiração do teste grátis roda às 03:00 UTC (meia-noite em Brasília), que coincide com um dos
  disparos do Cron Trigger da Cloudflare (ADR-0016).
- **Testes:** o `phpunit.xml` fixa `APP_FUSO_LOCAL=UTC`. Os testes antigos montam datas com
  `today()`, e o "hoje" deles não pode depender da hora em que a suíte roda. Um teste de fuso liga
  `America/Sao_Paulo` e congela o relógio às 22h de Brasília (`01:00 UTC`). Os testes de fuso falham
  com o comportamento antigo (conferido trocando o fuso por UTC); os de recusa e de robustez do mesmo
  arquivo (vencimento de ontem, data inválida) protegem a regra sem depender do fuso.

## Consequências

**Positivas**
- O dia do sistema é o dia de quem trabalha, no caixa, no painel, nos vencimentos e nos filtros.
- Uma regra explícita por família de coluna substitui o "depende de onde a data veio".
- Mudar o fuso de uma instalação é uma variável de ambiente.

**Negativas / trade-offs**
- **Um fuso por instalação, não por unidade.** Uma rede com unidades em fusos diferentes (Manaus,
  por exemplo) ainda veria o dia de Brasília. Fuso por empresa fica para quando houver esse
  cliente: a troca acontece dentro do `Relogio`, sem mexer nos chamadores.
- `auditoria.fuso` e `ia.fuso` continuam existindo, com o mesmo padrão. Unificar em
  `app.fuso_local` é uma limpeza possível, mas sem pressa: hoje os três apontam para o mesmo fuso.
- `today()`/`now()->toDateString()` continuam disponíveis e corretos para o que é UTC de verdade
  (TTL, expiração de link, agendador). Quem revisa precisa perguntar "isto é dia do negócio?".

## Alternativas consideradas

- **Rodar o app em `America/Sao_Paulo`** (`app.timezone`). Resolve o "hoje" com uma linha, mas
  muda o sentido de todo `created_at` e de toda baixa já gravada em UTC, e o horário de verão volta
  a criar hora repetida e hora inexistente nos instantes. Descartado.
- **Converter caso a caso, sem helper.** Era o que a auditoria e a IA já faziam, cada uma com sua
  chave. Espalhar isso por Caixa, Venda, Pagamento, Despesa e painel garantiria divergência na
  próxima tela.
