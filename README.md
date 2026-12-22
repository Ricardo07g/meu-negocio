# Meu Negócio

> SaaS multi-tenant para a gestão de pequenos negócios — clínicas, salões, massoterapia e profissionais autônomos. Agenda, vendas, financeiro, caixa diário e estoque em um único produto, isolado por rede e por empresa.

[![CI](https://github.com/Ricardo07g/meu-negocio/actions/workflows/ci.yml/badge.svg)](https://github.com/Ricardo07g/meu-negocio/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%5E8.3-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![Laravel](https://img.shields.io/badge/Laravel-%5E13.0-FF2D20?logo=laravel&logoColor=white)](https://laravel.com)
[![PostgreSQL](https://img.shields.io/badge/PostgreSQL-18-4169E1?logo=postgresql&logoColor=white)](https://www.postgresql.org/)
[![Docker](https://img.shields.io/badge/Docker-Compose-2496ED?logo=docker&logoColor=white)](https://docs.docker.com/compose/)
[![License](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)

Projeto de **portfólio**: foco em demonstrar arquitetura modular, multi-tenancy single-DB, padrão Título + Parcela + Baixa, Service/Action layer, DTOs unificados (Spatie Laravel Data) e Policies de autorização. A evolução planejada — gateway de pagamento, relatórios, notificações e API — está no [Roadmap](#roadmap).

---

## Sumário

- [Pitch](#pitch)
- [Screenshots](#screenshots)
- [Stack & Arquitetura](#stack--arquitetura)
- [Setup local com Docker](#setup-local-com-docker)
- [Credenciais demo](#credenciais-demo)
- [Estrutura de pastas](#estrutura-de-pastas)
- [Roadmap](#roadmap)
- [Licença](#licença)

---

## Pitch

Donas de pequenos salões, clínicas e profissionais autônomos costumam viver com planilha + WhatsApp + bloco de papel. **Meu Negócio** consolida o operacional do dia-a-dia em uma só ferramenta:

- **Agenda** com bloqueio de conflito de horário e múltiplos atendentes (calendário Toast UI).
- **Vendas** de serviços únicos, serviços em etapas (várias sessões) e produtos físicos, com carrinho multi-item.
- **Financeiro** modelado como Título + Parcela + Baixa: aceita pagamento à vista, à prazo, parcial e renegociação.
- **Caixa diário** com abertura/fechamento, sangria, reforço e estorno automático ao cancelar venda.
- **Estoque** com movimentos de entrada/saída/ajuste vinculados a vendas de produto.
- **Auditoria** por rede: o dono consulta, dia a dia, o que ele e a equipe fizeram (alterações, acessos, exportações), com pontos de atenção e exportação em CSV/XLSX/PDF ([ADR-0026](docs/ADR/0026-auditoria-por-rede-e-logs-estruturados.md)).
- **Multi-tenant single-DB** com isolamento por `rede_id` e `empresa_id` via Eloquent global scopes.

Stack moderna (PHP 8.3 + Laravel 13), código em português, padrões consistentes módulo a módulo.

---

## Screenshots

Imagens capturadas após rodar o `DesenvolvimentoSeeder` (rede demo com 500 clientes, 600 agendamentos, 160 vendas e 45 dias de caixa retroativo).

### Dashboard
Cards de agendamentos do dia, clientes, receita e contas a receber, com fluxo financeiro (6 meses) e agendamentos por status.

![Dashboard](docs/screenshots/dashboard.png)

### Agenda
Calendário semanal (Toast UI) com cores por atendente e múltiplas empresas.

![Agenda](docs/screenshots/agenda.png)

### Nova venda
Fluxo de venda — serviço único, serviço em etapas ou produto — com busca AJAX de cliente/serviço/produto e condição de pagamento (à vista / à prazo).

![Nova venda](docs/screenshots/venda.png)

### Contas a Receber
Parcelas pendentes com filtros por empresa/status/competência, badges de situação, baixa parcial e renegociação.

![Contas a Receber](docs/screenshots/contas-a-receber.png)

### Caixa diário
Saldo de abertura, entradas/saídas, sangria, reforço e fechamento — com navegação por dia e abertura retroativa.

![Caixa diário](docs/screenshots/caixa.png)

> Para recapturar localmente: suba o ambiente, rode o `DesenvolvimentoSeeder` e siga [`docs/screenshots/README.md`](docs/screenshots/README.md).

---

## Stack & Arquitetura

### Backend
- **PHP** ^8.3
- **Laravel** ^13.0
- **Postgres** 18 — a mesma versão em produção, no ambiente local, nos testes e no CI ([ADR-0027](docs/ADR/0027-postgres-como-banco-do-projeto.md), [ADR-0032](docs/ADR/0032-ambiente-local-igual-a-producao.md))
- **Spatie Laravel Permission** ^7.2 (RBAC)
- **Spatie Laravel Data** ^4.20 (DTOs imutáveis)
- **Spatie Laravel Activitylog** ^4.12 (auditoria)
- **barryvdh/laravel-dompdf** (recibos PDF)

### Frontend
- **Vite** ^8.0 + **Tailwind CSS** ^4.0
- **@toast-ui/calendar** ^2.1.3 (agenda)
- **Bootstrap 5** (template Duralux Admin)
- **SweetAlert2** (modais de confirmação)

### Infra de dev
- **Docker Compose** (app FrankenPHP na 8080, a mesma imagem da produção + Postgres 18 na 5433; agendador/fila e MySQL/Redis legados em perfis opcionais)

### Padrões aplicados

- **Estrutura modular**: cada domínio em `app/Modules/{Modulo}/` com Controllers / Services / Actions / DTOs / Requests / Policies / Models / Views / Migrations.
- **Multi-tenant single-DB**: traits `RedeTrait` (rede) e `EmpresaTrait` (empresa, com bypass para Admin). Aplicadas via `BaseModel` para consistência.
- **Controllers thin**: pegam request e devolvem response. Toda a regra fica em Service ou Action.
- **Requests unificados**: `SalvarXxxRequest` com `isMethod('post')` para diferenciar criação e atualização.
- **DTOs unificados**: um `XxxData` (Spatie Data) usado tanto para criar quanto para atualizar.
- **Views com partial**: `_form.blade.php` recebe `$entidade` e é incluído por `create.blade.php` e `edit.blade.php`.
- **Modelo financeiro**: Título (`Pagamento` / `Despesa`) + Parcela + Baixa. `condicao_pagamento` (à vista / à prazo) decide o fluxo, `forma_pagamento` fica na parcela/baixa, não no título.
- **Permissões dinâmicas**: catálogo de permissions fixo no código (`recurso.acao`), Roles criados pelo Admin via UI (`/perfis-acesso`). Apenas o Admin master é seedado.

### Desenvolvimento assistido por IA (medido)

O repositório é também uma vitrine de **como desenvolver com IA mantendo qualidade**. A automação vive em [`.claude/`](.claude/), auto-descoberta pelo Claude Code:

- **Conhecimento lazy** — a [`CLAUDE.md`](CLAUDE.md) é um índice enxuto; o domínio detalhado fica em [`.claude/rules/`](.claude/rules/) como *path-scoped rules* que só entram em contexto ao editar arquivos do escopo (a regra do Pagamento carrega ao mexer em `app/Modules/Pagamento/`). Substituiu a antiga pasta `.ai/`, que o assistente nunca lia.
- **Skills** ([`.claude/skills/`](.claude/skills/)) para procedimentos repetíveis (validar uma feature, revisar código, depurar, criar migration…), além de **subagents**, **hooks** (Pint/guards) e **slash commands**.
- **Fonte única** — o plugin distribuível em `devkit/` é **gerado** de `.claude/` por `bin/sync-devkit.sh`, e o CI **barra drift** entre os dois.
- **Qualidade medida** — as 3 skills-flagship passaram por um harness de avaliação A/B (com vs sem a skill, 6 cenários reais sobre este código): **100% vs 90%** de acerto, **~24% mais rápido** e **~20% menos tokens**. O baseline já forte (90%) confirma que as *rules* carregam o conhecimento; a skill agrega consistência e foco.

Detalhes, metodologia e o comparativo em [`docs/AUTOMACAO.md`](docs/AUTOMACAO.md).

### Decisões arquiteturais (ADRs)

As decisões marcantes da arquitetura estão registradas em [`docs/ADR/`](docs/ADR/README.md) no formato MADR-light. Tópicos cobertos: multi-tenant single-DB, modelo financeiro Título+Parcela+Baixa, estrutura modular, BaseModel+traits para tenancy, caixa diário retroativo e padrões de foreign keys.

---

## Setup local com Docker

Pré-requisitos: Docker e Docker Compose v2.

```bash
# 1. Clonar
git clone https://github.com/<seu-usuario>/meu-negocio.git
cd meu-negocio

# 2. Copiar .env exemplo
cp .env.example .env

# 3. Subir os containers (app FrankenPHP na 8080 e pgsql:5433 — o mesmo servidor e o mesmo Postgres 18 da producao)
docker compose up -d

# 4. Instalar dependências PHP e gerar APP_KEY
docker compose exec app composer install
docker compose exec app php artisan key:generate

# 5. Rodar migrations + seeders base (planos + permissões + Admin)
docker compose exec app php artisan migrate:fresh --seed

# 6. (Opcional) Popular com dados volumosos para demonstração
docker compose exec app php artisan db:seed --class=DesenvolvimentoSeeder

# 7. Build dos assets (o Node roda no host, nao no container)
npm install
npm run build
```

Acesse [http://localhost:8080](http://localhost:8080).

### Dia-a-dia

```bash
# Ver logs
docker compose logs -f app

# Shell no container PHP
docker compose exec app bash

# Rodar testes (Postgres 18, banco proprio `meu_negocio_testes`)
docker compose exec app composer test

# O padrao sobe so app (FrankenPHP) + Postgres 18, como a producao (ADR-0032/ADR-0033).
# Vindo do ambiente antigo (nginx + php-fpm)? Uma vez: docker compose up -d --build --remove-orphans
# Mexeu no Caddyfile ou num .ini? O container le do projeto: docker compose restart app
# Agendador e worker de fila, quando precisar:
docker compose --profile processos up -d scheduler
# MySQL/Redis legados (dados preservados):
docker compose --profile legado up -d mysql

# Lint (PSR-12 via Laravel Pint)
docker compose exec app vendor/bin/pint --test
```

---

## Credenciais demo

Após o `DesenvolvimentoSeeder`:

| Email | Senha | Papel |
|-------|-------|-------|
| `admin@teste.com` | `password` | Admin (acesso total) |
| `atendente1@teste.com` ... `atendente5@teste.com` | `password` | Admin com `atende = true` (aparece no select da agenda) |

> Para fluxo de **reset de senha**: tela de login → "Esqueci minha senha" → digite o email → o email vai para `storage/logs/laravel.log` (driver `log`, sem necessidade de SMTP real). Para ver a mensagem renderizada numa caixa de entrada de verdade, aponte as variáveis `MAIL_*` para um sandbox de SMTP (Mailtrap e similares) — em produção o transporte é outro, ver [ADR-0020](docs/ADR/0020-email-transacional-pela-api-do-resend.md).
>
> **Contas novas confirmam o e-mail** antes de entrar: o link de confirmação também cai no `laravel.log`. Os usuários do seeder já nascem confirmados.
>
> **Verificação em duas etapas**: em *Meu Perfil → Segurança*, escaneie o QR code com um app autenticador (Google Authenticator, Authy...). O Admin pode torná-la obrigatória para a rede inteira em *Usuários*. Ativar desconecta os outros aparelhos. Se um **administrador** perder o celular, só o suporte redefine: `docker exec meu-negocio-app php artisan usuarios:redefinir-2fa admin@teste.com --motivo="..."`. Decisões em [ADR-0022](docs/ADR/0022-verificacao-de-email-e-2fa-totp.md).

---

## Estrutura de pastas

```
meu-negocio/
├── .claude/                # Automação de dev com IA: rules (lazy), skills, agents, hooks
├── bin/sync-devkit.sh      # Gera o devkit/ a partir de .claude/ (CI valida a sincronia)
├── app/
│   ├── Modules/{Modulo}/   # 14 módulos (Tenant, Auth, Usuario, Cliente, Servico, Agenda,
│   │                       # Venda, Pagamento, Despesa, Caixa, Estoque, Produto, PerfilAcesso,
│   │                       # Dashboard); cada um com Controllers, Services, Actions, DTOs,
│   │                       # Requests, Policies, Models, Views ({modulo}::nome) e Migrations
│   ├── Enums/              # Status do domínio
│   ├── Http/Middleware/    # verificar.rede, verificar.empresa, verificar.plano
│   ├── Models/BaseModel    # Eloquent base com RedeTrait
│   ├── Support/            # CalculadoraParcelas e helpers do domínio
│   └── Traits/             # RedeTrait, EmpresaTrait, RegistraAtividade, TratamentoErros
├── cloudflare/agendador/   # Worker (Cron Trigger) que aciona o agendador HTTP em produção
├── database/seeders/       # PlanoSeeder, PermissaoSeeder (+ Admin master), DesenvolvimentoSeeder (demo)
├── docker/, docker-compose.yml
├── docs/                   # ADR/, AUTOMACAO.md, FECHAMENTO_PORTFOLIO.md, screenshots/
├── resources/              # views/layouts/ (Duralux), js/calendar.js (Toast UI)
└── routes/                 # web.php, console.php, cron.php
```

---

## Roadmap

Próximas evoluções planejadas, em ordem de prioridade. A base modular (Service/Action, DTOs, Policies, multi-tenancy) foi pensada para absorver cada uma sem reescrita.

| # | Evolução | O que entrega |
|---|----------|---------------|
| 1 | **Notificações & lembretes de agendamento** | Lembrete por e-mail/WhatsApp via fila — reduz no-show, com confirmação/cancelamento pelo cliente. |
| 2 | **Relatórios & exportações** | Faturamento, contas, ranking de serviços e comissões; exportação em CSV/PDF. |
| 3 | **Gateway de pagamento** (Stripe / Mercado Pago / Asaas) | Cobrança online e PIX, com conciliação automática das baixas. |
| 4 | **API REST + tokens (Sanctum)** | Superfície para integrações e um futuro app mobile. |
| 5 | **Observabilidade** (Sentry + métricas) | Rastreio de erros e saúde da aplicação em produção. |
| 6 | **Tempo real** (WebSockets) | Agenda colaborativa e atualização ao vivo entre atendentes. |
| 7 | **Internacionalização (i18n)** | Hoje PT-BR by design; abrir o caminho para outros idiomas. |

> **Para colocar em produção** (auto-hospedagem): APP_KEY real, fila de jobs com supervisor, um transporte de e-mail de verdade (ver abaixo), backup do Postgres, HTTPS na borda (Caddy/Traefik) e log centralizado.

### Runtime de produção

O `Dockerfile` da raiz sobe a aplicação com **FrankenPHP** (Caddy + PHP embarcado), não com
`php artisan serve`. A política de cache dos estáticos fica em
[`docker/railway/Caddyfile`](docker/railway/Caddyfile): `immutable` de um ano para `/build/*` (Vite
gera nomes com hash) e uma semana com revalidação por `ETag` para os assets do template. Antes disso,
sem nenhum cabeçalho de cache, cada navegação rebaixava ~285 KB de CSS/JS —
ver [ADR-0017](docs/ADR/0017-frankenphp-no-lugar-do-artisan-serve.md).

### Variáveis de produção

O `.env.example` descreve o ambiente de **desenvolvimento**. O deploy de demonstração diverge dele em
alguns pontos, e os segredos vivem só nas variáveis da plataforma — nunca no repositório:

| Variável | Papel |
|---|---|
| `APP_URL` | Origem HTTPS real. Não é cosmético: o cabeçalho dos e-mails usa `config('app.url')` direto, então errado aqui o link da marca aponta para `localhost` na caixa de quem recebeu. |
| `DB_CONNECTION` / `DB_URL` | `pgsql` com a URL do serviço Postgres 18 da plataforma (ADR-0027). |
| `QUEUE_CONNECTION` | `sync` — não há worker; a exportação de extrato roda inline. |
| `CACHE_STORE` / `SESSION_DRIVER` | `database` / `file`. `SESSION_DRIVER=database` **não** funciona: não existe migration da tabela `sessions`. |
| `MAIL_MAILER` | `resend` — a API HTTPS, não SMTP. Voltar para `log` desliga o envio sem deploy. |
| `RESEND_API_KEY` | Chave do provedor de e-mail. |
| `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | Remetente, num domínio **verificado** no provedor (DKIM + SPF + MX de return-path). |
| `LOG_STACK` | `stderr` — logs em JSON (uma linha por evento, com `request_id`, `usuario_id`, `rede_id` e `empresa_id` em `extra`) direto para o log da plataforma. O mesmo `request_id` volta no cabeçalho `X-Request-Id`. |
| `LOG_SEGURANCA_CANAIS` | Canais do log de segurança, separados por vírgula; hoje recebe a tentativa de entrada com e-mail sem conta (senha errada e 2FA vão para a trilha de auditoria). Vazio, segue o `LOG_STACK`. |
| `AUDITORIA_RETENCAO_DIAS` | Dias que a trilha de auditoria fica guardada, a mesma para todos os planos (padrão 365). A poda diária roda pelo agendador (`activitylog:clean`). Vazio ou inválido volta ao padrão. |
| `AUDITORIA_FUSO` | Fuso do "dia" do relatório de auditoria (padrão `America/Sao_Paulo`; o app roda em UTC). |
| `R2_*` | Bucket, credenciais e URL pública do Cloudflare R2 ([ADR-0008](docs/ADR/0008-armazenamento-de-arquivos-r2.md)). |
| `CRON_TOKEN` | Segredo compartilhado com o gatilho do agendador HTTP. Vazio, o endpoint responde 404. |
| `TURNSTILE_SITE_KEY` / `TURNSTILE_SECRET_KEY` | Anti-bot nos formulários públicos. Vazias, o recurso se desliga por inteiro. |

> Sobre o e-mail: o transporte é a **API HTTPS do Resend**, e não SMTP, porque a hospedagem usada
> (Railway) só libera SMTP no plano Pro e descarta a conexão em silêncio nos demais — o request fica
> pendurado até o timeout, sem erro no log. Detalhes e alternativas em
> [ADR-0020](docs/ADR/0020-email-transacional-pela-api-do-resend.md).

### Tarefas agendadas

As rotinas de limpeza (`config/cron.php`) rodam pelo serviço `scheduler` do Docker Compose
(`schedule:work`). Onde não há como manter um processo de pé — o deploy de demonstração é um único
container que dorme quando ocioso —, existe um caminho alternativo: `POST /cron/executar`, protegido
por token e acionado por um Cron Trigger do Cloudflare Workers
([`cloudflare/agendador/`](cloudflare/agendador/)). A aplicação roda o que ficou devido desde o último
acionamento, então a frequência do gatilho não precisa acompanhar a das tarefas —
ver [ADR-0016](docs/ADR/0016-agendador-por-cron-http-externo.md).

---

## Licença

Este projeto está sob a licença MIT — ver [`LICENSE`](LICENSE). O MIT cobre **o código da aplicação**; os assets em `public/assets/**` (template Duralux Admin + bibliotecas de terceiros) seguem suas próprias licenças — ver [`NOTICE.md`](NOTICE.md).

---

Built with [Laravel](https://laravel.com), [Tailwind CSS](https://tailwindcss.com), [Toast UI Calendar](https://github.com/nhn/tui.calendar), e a stack Spatie. Template visual: [Duralux Admin](https://duralux.minible.com/) (Bootstrap 5).
