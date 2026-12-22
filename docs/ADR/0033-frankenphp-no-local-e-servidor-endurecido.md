# ADR-0033 — FrankenPHP também no ambiente local, com o servidor endurecido

- **Status:** Aceito
- **Data:** 2026-12-21
- **Contexto:** `Dockerfile`, `docker-compose.yml`, `docker/railway/Caddyfile`,
  `docker/railway/php.ini`, `docker/railway/entrypoint.sh`, `docker/frankenphp/dev.ini`;
  completa o ADR-0032 (ambiente local igual à produção) e atualiza o ADR-0017 (FrankenPHP)

## Contexto

O ADR-0032 alinhou banco, fila, sessão e modos de segurança entre o local e a produção, mas deixou o
servidor web para uma decisão própria. A produção roda FrankenPHP (Caddy com o PHP embutido, ADR-0017);
o local rodava nginx + php-fpm. Eram duas configurações de servidor e dois `php.ini` para manter em
sincronia. Os limites de upload, por exemplo, eram diferentes nos dois: o local aceitava 64 MB e a
produção, o padrão do PHP (2 MB), abaixo do anexo de 8 MB que o app aceita (`config/arquivos.php`).

Uma única imagem dá a oportunidade de revisar o servidor com as recomendações do FrankenPHP, do Caddy,
do Laravel e do OWASP para PHP, e de testar essa configuração no local antes do deploy.

## Decisão

**Uma imagem só, do `Dockerfile` da raiz, para a produção e para o local.** Estágios:

- `base`: FrankenPHP, extensões, `php.ini`, Caddyfile e usuário sem root;
- `dev`: o serviço `app` do compose. O código vem montado do computador, o servidor lê o Caddyfile e
  os `.ini` direto do projeto montado (editou, `docker compose restart app`) e o OPcache revalida os
  arquivos (`docker/frankenphp/dev.ini`);
- `vendor`: o build da produção (`composer install` e autoloader), com `composer`, `git` e `unzip`;
- `app`: a produção, só com o runtime e o resultado do `vendor`, sem ferramenta de build. É o último
  estágio, o alvo padrão do build da plataforma.

O compose sobe `app` (porta 8080) e `pgsql`. Saem o nginx, `docker/nginx/` e `docker/php/`. O worker e o
agendador do perfil `processos` usam a mesma imagem. O local só difere em três pontos: o código
montado, a revalidação do OPcache e o caminho (`APP_ROOT=/var/www/html`, o mesmo de antes, do qual os
hooks do Claude Code dependem).

**O servidor passa a garantir:**

1. **Só o front controller executa PHP.** Um caminho com extensão de script responde 404, mesmo que o
   arquivo exista em `public/`. Vale para `.php`, `.php5`, `.phtml`, `.phar` e afins, em qualquer pasta,
   em qualquer caixa e com sufixo depois (`/x.php/y`). Só `/index.php` passa. O `php_server` usa
   `try_files {path} index.php`, sem o `{path}/index.php` do padrão: uma pasta nunca executa um
   `index.php` próprio. Equivale ao `location ~ ^/index\.php(/|$)` da configuração de servidor que a
   documentação do Laravel recomenda. Os uploads já iam para o R2 (ADR-0008), fora do servidor, e
   continuam indo.
2. **O processo roda sem root.** O usuário é `app`. O código pertence ao root e é só de leitura para o
   processo, que escreve apenas em `storage/`, `bootstrap/cache/` e no estado do Caddy
   (`/var/lib/frankenphp`). O link `public/storage` nasce no build. A porta 8080 dispensa privilégio.
3. **O PHP da web não abre processo nem shell.** `disable_functions` desliga `exec`, `shell_exec`,
   `system`, `passthru`, `proc_open`, `popen` e `pcntl_exec`. A diretiva vai no `php_ini` do Caddyfile,
   que só o servidor lê. O `php` de linha de comando, que roda o artisan no deploy, segue com tudo. O app
   não usa nenhuma dessas funções, e as tarefas agendadas por HTTP rodam no próprio processo
   (`Artisan::call`, ADR-0016).
4. **Os limites são explícitos e encadeados.**
   - O PHP aceita arquivo de até 20 MB, acima do anexo de 8 MB do app e do tamanho de uma foto de
     celular. Com isso, um arquivo grande recebe a mensagem da validação do app ("não deve ser maior
     que..."), e não um descarte silencioso.
   - Acima do post de 24 MB, o Laravel responde 413 com a página dele.
   - O Caddy limita o corpo em 32 MiB, acima do post: até ali, quem responde é o app.
   - O cabeçalho da requisição tem 10 s para chegar, contra 1 min no padrão. Os tempos de escrita
     ficam no padrão, porque as exportações saem em streaming.
   - Cada requisição tem 128 MB de memória e 30 s de execução. É o teto medido para o PDF da
     auditoria; não suba sem medir.
   - Um teste (`tests/Feature/Arquivo/LimitesDoServidorTest.php`) lê o `php.ini` e o Caddyfile e
     recusa um limite abaixo do anexo do app.
5. **O `php.ini` parte do `php.ini-production` do próprio PHP.** Por cima, o deste sistema deixa
   explícitos:
   - `zend.exception_ignore_args = On`: senha, token ou dado pessoal passados a uma função não vão
     para o rastro de erro;
   - `allow_url_include = Off`;
   - `variables_order = "EGPCS"`: a produção não tem `.env`, e as variáveis da plataforma também são
     lidas por `$_ENV`;
   - `expose_php` e `display_errors` desligados (ADR-0023).
6. **O OPcache é configurado para imagem imutável.** Na produção, `validate_timestamps = 0`: o código
   nunca muda dentro do container, porque um deploy é uma imagem nova. Os ajustes de tamanho
   (`max_accelerated_files = 20000`, `interned_strings_buffer = 16`) cobrem os cerca de 14 mil arquivos
   PHP do app e do vendor.
7. **O Laravel sobe com cache.** O entrypoint roda `php artisan optimize` depois do migrate e do seed,
   cobrindo configuração, rotas, eventos e views. Se o comando falhar, o app segue sem cache, como
   antes. Nenhum `env()` fora de `config/` impede o cache da configuração. O passo do
   spatie/laravel-data fica de fora (`--except=laravel-data`): ele grava as estruturas dos DTOs na
   tabela `cache`, sem validade, e faria o boot depender do banco.

8. **As imagens têm versão fixa, e as atualizações chegam por PR.**
   - A imagem de execução vai fixa por versão e digest (`dunglas/frankenphp:1.14.2-php8.3@sha256:…`):
     o que vai para o ar é sempre o que foi testado.
   - As imagens de build vão pela versão maior: `node:26-alpine`, a LTS (a 20 já saiu de suporte), e
     `composer:2`. O Node só monta o CSS/JS e não vai para a imagem de produção; na troca do 24 para o
     26 o resultado saiu idêntico, arquivo por arquivo.
   - O Dependabot (`.github/dependabot.yml`, só para Docker, semanal) abre um PR quando sai versão
     nova. É por ele que as correções de segurança do PHP chegam. Antes chegavam sozinhas a cada
     deploy, mas sem revisão.
   - O job `Imagem Docker` (`.github/workflows/imagem.yml`) monta a imagem de produção no PR e a confere
     com `bin/conferir-imagem.sh`: sobe contra um Postgres descartável e confere o servidor (só o
     `index.php` executa PHP, processo sem root, nenhuma ferramenta de build, cabeçalhos). Os testes
     rodam o PHP direto e não enxergam a imagem. Sem esse job, um build quebrado só apareceria no
     deploy, depois do merge. O job roda como o CI, só no PR para a `main` e no push dela, e só quando
     muda algo que entra na imagem.

## Alternativas consideradas

- **nginx + php-fpm também na produção.** Igualaria o par no sentido contrário. Custaria dois
  processos no container e mais memória no plano. O FrankenPHP já está em produção e serve os
  estáticos com cache (ADR-0017).
- **`allow_url_fopen = Off`**, como sugere o OWASP. Quebraria o download em streaming do R2: o SDK
  (Guzzle) usa o stream handler do PHP. Fica ligado, e `allow_url_include` fica desligado.
- **Lista longa de `disable_functions`** e **`open_basedir`.** A lista longa desliga funções que
  bibliotecas usam sem aviso. O `open_basedir` desliga o cache de caminhos do PHP e custa desempenho em
  toda requisição. Com o código só de leitura e só o `index.php` executando, o ganho é pequeno.
- **Modo worker do FrankenPHP.** Mantém o app na memória entre requisições. Pede revisar todo estado
  estático do app (tenant, contexto da empresa) e fica fora deste ADR.

## Consequências

- Mudança de servidor, de estático ou de `php.ini` se testa no local antes do deploy. Não há mais duas
  configurações para manter em sincronia.
- Um `.php` que apareça em `public/`, por qualquer caminho, não executa. O processo também não tem
  permissão para gravar no código.
- Anexos de até 8 MB chegam ao app em qualquer ambiente.
- O primeiro `docker compose up` builda o estágio `dev` (imagem `meu-negocio-dev`), sem assets nem
  composer: o código vem montado. O Node continua só no host (`npm run build`). Quem já tinha o
  ambiente antigo sobe com `docker compose up -d --build --remove-orphans`, que também apaga o
  container do nginx.
- O PHP do container tem os 128 MB da produção também na linha de comando. O PHPStan roda com o
  limite do CI (`--memory-limit=512M`, ou `composer phpstan`).
- Com o debug ligado (só no local), a página de erro detalhada do Laravel mostra o corpo da
  requisição: um envio perto dos 32 MiB estoura a memória e responde 500. Na produção, sem debug, o
  mesmo envio recebe 413.
- Dentro do container, o `php artisan` roda como o usuário `app`. No build, o UID e o GID podem seguir
  os do host (`UID`/`GID`); um GID que já exista na imagem é aceito.
- Alterar configuração ou rota na produção exige deploy, como já acontecia com a imagem imutável. O
  cache é refeito a cada subida.
- O `railway.json` saiu: o Railway deixa de ler esse tipo de arquivo (Config as Code) em 2027-01-01. O
  build usa o `Dockerfile` da raiz, que o Railway detecta sozinho, e reinício e hibernação ficam nas
  configurações do serviço. Antes de remover o arquivo, o serviço deixou de ler Config as Code
  (`railway config migrate cutover`, que se desfaz com `railway config migrate undo`).
- A imagem de produção não herda o `HEALTHCHECK` da imagem base, que consultava o painel do Caddy (o
  painel fica desligado). A saúde é conferida pela plataforma. No local, a conferência usa o `/up`.
