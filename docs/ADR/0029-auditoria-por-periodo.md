# ADR-0029 — Auditoria por período

- **Status:** Aceito
- **Data:** 2026-12-19
- **Contexto:** `app/Modules/Auditoria/` (`Support/PeriodoAuditoria`, `Services/AuditoriaService`, views da
  tela), `resources/js/auditoria.js`, `config/auditoria.php`; complementa a ADR-0026

## Contexto

A tela `/auditoria` da ADR-0026 era um relatório de **um dia**: cartões de KPI, pontos de atenção, chips
por pessoa, filtros num cartão recolhível e a linha do tempo. Era pesada (muitas consultas por abertura) e
respondia mal à pergunta mais comum do dono: "o que aconteceu **nesta semana**?". Olhar vários dias exigia
trocar a data e perder o contexto. Um protótipo (v3) com período, coluna de resumo ao lado da linha do
tempo e painel de detalhe foi aprovado por quem usa a tela.

## Decisão

A tela passa a trabalhar com um **período de 1 a 31 dias** (`de`/`ate`, no fuso de São Paulo, convertido
para UTC num lugar só). Teto em `config('auditoria.tela_max_dias')`. A barra do topo traz atalhos (hoje,
ontem, semana — começa na segunda —, mês) e setas que andam o período inteiro. `?dia=` continua aceito
(vira `de = ate = dia`); com `de`/`ate`, eles vencem. Não há validação de retenção: período anterior à
poda só volta vazio.

- **Coluna Resumo usa o escopo** — período + unidade — e **não** os demais filtros. Pessoa, categoria,
  módulo e ponto não reduzem as listas da coluna; senão, filtrar uma pessoa faria as outras sumirem do
  resumo. O total da linha do tempo ("N ações · M registros") usa todos os filtros.
- **"Ações" são operações** (lote `batch_uuid`, ou a linha sozinha), a mesma unidade da linha do tempo.
- **Filtros novos** `ponto` (um `TipoPontoDeAtencao`) e `atencao=1` (só pontos de atenção); escolher um
  desliga o outro. Valem para tela, planilha e PDF.
- **Melhoria progressiva:** a lista é renderizada no servidor; o JS carrega o **próximo bloco como JSON
  na mesma rota** (rolagem infinita), com `Vary: Accept` na tela e no bloco para o cache não trocar um
  pelo outro. O JSON só sai para o Admin (`AtividadePolicy`) e sempre filtrado pela rede.
- **PDF continua de um dia** (90 atividades mais recentes; ADR-0026). Com período maior que um dia a rota
  recusa e a tela avisa; o formulário de exportação já leva o período e os filtros da tela. A exportação
  **em segundo plano** (job, mais de 31 dias, lista de trabalhos) é o passo seguinte, fora desta mudança.
- Saem da tela os cartões de KPI, a lista dos 10 pontos recentes (o PDF mantém a sua) e os chips por
  pessoa.

## Consequências

- **Positivas:** uma pergunta de semana/mês se responde numa tela; a primeira abertura carrega só o
  primeiro bloco; os filtros passam a ser links (compartilháveis) e o resumo não some com o filtro.
- **Cabeçalhos de grupo sem contagem** (por hora num dia, por dia num período): contar por hora local em
  SQL portável (SQLite e Postgres) não vale o custo. O JS remove o cabeçalho repetido na emenda dos blocos.
- **Consultas extras por bloco:** cada bloco JSON refaz a seleção das operações partidas na fronteira e
  as opções dos filtros (para saber se há várias unidades); a coluna Resumo (agregada no escopo) só roda
  na tela inteira, não nos blocos. O teto de 31 dias e a paginação por bloco seguram o custo.
- **Gaveta do Bootstrap 5.0.2:** o painel de detalhe e o resumo viram gaveta (offcanvas) em telas
  estreitas. O 5.0.2 deixa a gaveta com `visibility:hidden` se reaberta durante a animação de fechar, e
  prende o foco ao virar coluna; o JS espera o `hidden.bs.offcanvas` e limpa o estado à mão. Some se o
  Bootstrap for atualizado.
- **PDF de um dia só** pode surpreender quem escolheu um período; por isso o aviso na própria tela.

## Alternativas consideradas

- **Manter o dia e só adicionar navegação:** não resolve a leitura de semana/mês.
- **Paginação clássica:** quebra a leitura contínua e o resumo ao lado; rolagem infinita com fallback
  no servidor atende melhor.
- **Resumo reagindo a todos os filtros:** descartado (acima).
- **Exportar tudo por PDF no período:** estoura os 128 MB do dompdf (ADR-0026).
