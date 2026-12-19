---
paths:
  - "packages/guarda-bot/**"
  - "tests/Feature/GuardaBot/**"
---

# Pacote: GuardaBot (anti-bot)

Proteção contra bots, browsers automatizados e agentes de IA (ADR-0024). **Não é módulo**: é um
pacote Composer em `packages/guarda-bot/` (`ricardo07g/laravel-guarda-bot`, namespace
`Ricardo07g\GuardaBot`), consumido pelo app por um *path repository* (versão fixa `0.1.0` no
`composer.json` da raiz) e destinado a publicação via `git subtree split`.

## Fronteira (a regra que mais importa)
- O pacote **nunca** importa `App\...`, model, trait de tenant ou config do app. O que precisar do
  hospedeiro entra por `config/guarda-bot.php`, contratos ou eventos. Se um teste do pacote precisar do
  Meu Negócio, ele está no lugar errado: vai para `tests/Feature/GuardaBot/` do app.
- Sem dado de tenant. Na área logada só usa o que é do Laravel (`$request->user()?->getAuthIdentifier()`,
  sessão, cache, eventos).
- **O pacote detecta, pontua e emite; o app decide** (suspender, avisar o Admin, pedir 2FA). Essa
  política é a fase B (spec `docs/superpowers/specs/2026-12-19-guarda-bot-parte-2-design.md`) e **já
  existe no app**: ele ouve os eventos, aplica `guarda-bot.volume` e `guarda-bot.sessao` nas rotas
  sensíveis e responde `ExigirVerificacao` com a confirmação de identidade (ADR-0028). O módulo do
  app é `app/Modules/Seguranca` -> `.claude/rules/modulos/seguranca.md`.

## Peças
- `AvaliadorDeRisco` roda os detectores (`guarda-bot.detectores`, ou a lista passada) e soma os pesos de
  `guarda-bot.pesos` (teto 100; motivo repetido conta uma vez, com o maior peso). Detector =
  `Contratos\Detector::avaliar(Request): list<Sinal>`, local e sem rede. `Contratos\TemModoProprio`
  dá ao detector um interruptor (`Modo::de('chave')`).
- Detectores: `AgenteDeUsuario` (UA + `Signature-Agent`, usa `jaybizzle/crawler-detect`),
  `CabecalhosDeNavegador`, `Armadilha` (honeypot `website` + `Carimbo` em `guarda_bot_t`) e
  `SinaisDoNavegador` (carga `guarda_bot_s` / cabeçalho `X-Guarda-Bot`; modo próprio).
- `Carimbo`: `"{ms}|{vinculo}"` criptografado; vínculo = sha256 truncado do **token CSRF** da sessão.
- Script `resources/js/sinais.js`, servido por `Http\Controllers\ScriptDosSinais` na rota
  `guarda-bot.sinais` (fora do grupo `web`, `?v=` com hash do arquivo) e incluído por
  `<x-guarda-bot::sinais />` (`@once`; já vem dentro de `::armadilha`).
- Middlewares: `guarda-bot` (POST público), `guarda-bot.turnstile` (desafio, **fail-open**),
  `guarda-bot.volume:{balde},{suave},{duro},{janela_s}` (`LimitarVolume`) e `guarda-bot.sessao`
  (`AvaliarSessao`, detectores de `area_logada.detectores`, nunca recusa). Ordem na rota pública:
  throttle → `guarda-bot` → `guarda-bot.turnstile`.
- `RiscoDaSessao` (janela de motivos por sessão no cache → `NivelDeRisco` baixo/médio/alto) e
  `Contexto` (usuário, hash da sessão, nome/molde da rota — sem dado pessoal).
- Eventos (`Eventos\`): `AutomacaoSuspeita`, `VolumeExcedido` (com `janela` em segundos),
  `VerificacaoExigida` (com `origem` `volume`|`sessao` e `motivos` da requisição) e
  `RequisicaoRecusada`. `Contratos\RespostaADecisao` (binding padrão `RespostaPadrao`, só recusa) é
  onde o app responde a `Decisao::ExigirVerificacao`.
- Componentes: `<x-guarda-bot::protecao />` (armadilha + Turnstile), `::armadilha`, `::turnstile`,
  `::sinais`.
- Comandos: `guarda-bot:instalar` (só grava `.env` em `local` com confirmação ou `--gravar-env`) e
  `guarda-bot:diagnosticar --ua=` (mostra o modo de cada capacidade).

## Gotchas
- **Peso abaixo do limiar para sinal humano.** Autofill de gerenciador de senha posta em menos de 1s;
  Safari/Firefox não mandam `Sec-CH-UA`; HTTP comum não tem `Sec-Fetch-*`; sem JS = `sem_prova_js`.
  Esses sinais nunca bloqueiam sozinhos — mantenha assim ao mexer nos pesos. Prova de JS, interação e
  `ambiente_incoerente` levam no máximo ao **médio** (`risco.motivos_fortes` / `motivos_de_ambiente`
  decidem o alto; `motivos_de_ambiente` padrão = só `navegador_automatizado`).
- **Modo desconhecido cai em `observar`** (o oposto do `CSP_MODO`): bloqueio por engano tranca gente.
- **Cada capacidade tem chave própria** (`GUARDA_BOT_SINAIS_MODO`, `_VOLUME_MODO`, `_AREA_LOGADA_MODO`).
  `GUARDA_BOT_MODO=desligado` **não** desliga `guarda-bot.sessao` nem `guarda-bot.volume`.
- **Observar = peso 0** só para detector com `TemModoProprio` (sinais) e para o volume. Na área logada em
  `observar`, UA/cabeçalhos mantêm o peso: o risco sobe e o evento sai com `observacao: true`.
- **Carimbo vinculado ao token da sessão.** Teste que posta armadilha ou sinais precisa de
  `withSession(['_token' => TOKEN])` igual ao usado no helper (`armadilha()`, `sinais()`). No máximo um
  sinal de carimbo por requisição (`armadilha_invalida` > `carimbo_de_outra_sessao` >
  `carimbo_vencido`); mudar o formato do carimbo degrada formulários abertos para `armadilha_invalida`.
- **`crypto.subtle` só existe em contexto seguro** (HTTPS ou `localhost`). Em HTTP por IP da rede a
  prova vai vazia: todo POST vira `prova_js_invalida`. Valide o script em `localhost`.
- **Navegação GET não é avaliada** pelos sinais nem pela armadilha (só GET com o cabeçalho). UA e
  cabeçalhos avaliam GET se a rota tiver `guarda-bot.sessao`.
- **`form.submit()` não dispara `submit`**: o campo não é preenchido. Use `requestSubmit()`. AJAX
  precisa do cabeçalho (`window.GuardaBot.carga()`), senão vira `sem_prova_js`.
- **Risco não é atômico** (ler-somar-gravar) e se perde no `session()->regenerate()` do login (chave =
  hash do id da sessão). Ouvintes precisam ser idempotentes. Acima do limite duro, **toda** requisição
  emite `RequisicaoRecusada`: agregue.
- **POST público não persiste risco**: `guarda-bot` chama `RiscoDaSessao::registrar(..., persistir:
  false)` (não lê nem grava o cache; nível só da requisição; emite `AutomacaoSuspeita` a cada POST
  suspeito). Com `persistir: true` a janela só é regravada com motivo novo, peso maior ou `em` com
  mais de 1/4 da janela — teste de "gravou?" precisa de `travel()` além disso.
- **Volume anônimo conta por HMAC do IP** (nunca a sessão, nunca o IP cru): depende de `trustProxies`.
- **Cache falhou → segue** (fail-open, `warning` no log). `GUARDA_BOT_CACHE_STORE` escolhe a loja.
- **Suíte do app roda com `GUARDA_BOT_MODO=desligado`** (`phpunit.xml`): os testes postam sem a
  armadilha e com UA `Symfony`. Testes do GuardaBot ligam o modo com `config([...])`. Quando a fase B
  puser `guarda-bot.sessao`/`volume` em rotas, desligue também as chaves próprias no `phpunit.xml`.
- **`Request::create` injeta `User-Agent: Symfony` e `Accept-Language`** — nos testes do pacote,
  o helper `requisicao()` remove o que o caso não declarou.
- **Prompts em teste**: com `env=local` o `runningUnitTests()` fica falso e o Laravel Prompts vira
  não interativo (o `confirm` devolve o padrão sem perguntar). Teste o caminho local com
  `--no-interaction` + opção explícita, não com `expectsConfirmation`.
- **POST público novo** no grupo `guest` precisa de `guarda-bot`: o `IntegracaoTest` lista as rotas
  e falha se aparecer uma sem ele.
- Honeypot usa `style` inline para sair da tela — depende de `style-src 'unsafe-inline'` (ADR-0023).
  O script dos sinais é arquivo da própria origem: sem nonce, sem `on*=`. CSP com `'strict-dynamic'`
  ignora `'self'`: aí a tag precisa de nonce (views publicadas), senão todo POST vira `sem_prova_js`.
- **`guarda-bot.sessao` só consulta o nível com motivo na requisição**; requisição limpa segue mesmo
  com a sessão em alto. Quem age sobre a sessão é o app (fase B), ouvindo `AutomacaoSuspeita`.
- **Antes de `GUARDA_BOT_SINAIS_MODO=ativo`**, leia `score_se_ativo` no log: combinações humanas
  (gerenciador de senha, webview, sem JS + sem `Sec-Fetch`) chegam a 70 com os pesos padrão.
- **JS sem teste automatizado no repo**: mudou o `sinais.js`, valide no navegador real (o POST leva
  `guarda_bot_s` e o log não registra motivo de sinais para uma pessoa).

## Rodar
```bash
docker exec -w /var/www/html/packages/guarda-bot meu-negocio-app composer install   # 1a vez
docker exec -w /var/www/html/packages/guarda-bot meu-negocio-app vendor/bin/phpunit
docker exec meu-negocio-app php artisan test --filter=GuardaBot                     # integração
docker exec meu-negocio-app php artisan guarda-bot:diagnosticar --ua="curl/8"        # config efetiva
```

## Veja também
- `docs/ADR/0024-guarda-bot-pacote-anti-bot.md` — decisões e limites (agente no Chrome real não é
  detectável de forma confiável).
- `docs/superpowers/specs/2026-12-19-guarda-bot-parte-2-design.md` — Parte 2 (degraus, eventos, fase B).
- `packages/guarda-bot/README.md` — documentação pública do pacote.
- `.claude/rules/modulos/auth.md` — as rotas protegidas.
