# GuardaBot Parte 2 — Fase A (pacote) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Entregar no pacote `packages/guarda-bot` as peças da Parte 2 que não dependem do app: carimbo rígido,
sinais do navegador com prova de JavaScript, modos por capacidade, risco da sessão em níveis, eventos,
limite por volume e o middleware da área logada.

**Architecture:** O pacote detecta, pontua, guarda o risco da sessão em cache e **emite eventos**; a decisão
imediata (permitir, exigir verificação, recusar) passa por um contrato (`RespostaADecisao`) que o app
substitui na fase B. Cada capacidade nova tem a própria chave de modo, com `observar` como padrão. Nada aqui
importa `App\...`.

**Tech Stack:** PHP 8.3, Laravel 13 (illuminate/*), Orchestra Testbench 11, PHPUnit 12, JavaScript sem
dependências (ES2017) servido por rota do pacote.

**Spec:** `docs/superpowers/specs/2026-12-19-guarda-bot-parte-2-design.md` (seções 6, 8.1 a 8.6, 8.12, 10 e
13). A fase B (seções 8.7 a 8.11) fica fora: depende do merge do #42 e do #43.

## Global Constraints

- Fronteira: nenhum arquivo do pacote importa `App\...`; o app só entra por config, contrato ou evento.
- Todo arquivo PHP com `declare(strict_types=1);`, imports agrupados (`use A\{B, C};`), nomes em português.
- CSP estrita: script do pacote só como arquivo externo servido pela própria origem, com `defer`; nada de
  `<script>` inline, nada de atributo `on*=`, nenhuma origem externa nova.
- Nenhuma chamada de rede nova no caminho da requisição.
- Toda capacidade nova respeita `desligado|observar|ativo`; valor desconhecido cai em `observar`
  (`Modo::de`). Padrões: `GUARDA_BOT_SINAIS_MODO`, `GUARDA_BOT_VOLUME_MODO`, `GUARDA_BOT_AREA_LOGADA_MODO`,
  todos `observar`.
- Regra de desenho: sinal que um humano produz sem querer fica abaixo do limiar (70); sinal de interação
  nunca leva sozinho ao nível alto.
- Falha de cache nunca derruba a requisição (falha aberta, com `warning` no log).
- Eventos carregam só ids, hash da sessão, rota e motivos; nunca e-mail, IP ou dado digitado.
- Comandos sempre no container:
  - pacote: `docker exec -w /var/www/html/.worktrees/guarda-bot/packages/guarda-bot meu-negocio-app vendor/bin/phpunit`
  - app: `docker exec -w /var/www/html/.worktrees/guarda-bot meu-negocio-app php artisan test`
  - Pint: `docker exec -w /var/www/html/.worktrees/guarda-bot meu-negocio-app vendor/bin/pint`
  - PHPStan: `docker exec -w /var/www/html/.worktrees/guarda-bot meu-negocio-app vendor/bin/phpstan analyse --memory-limit=1G`
- Commits: `tipo(guarda-bot): mensagem` em português, terminando com
  `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Nunca na `main`, nunca `git stash` sem tag.
- Regra 10 (repositório público): nada de segredo, IP, e-mail, URL de infraestrutura nem descrição de
  fraqueza ainda não corrigida em commit, README ou PR.

## Review Focus

1. **Formulário aberto antes do deploy** (carimbo no formato antigo, só o timestamp) enviado depois dele: vira
   `armadilha_invalida` (40) e não bloqueia sozinho. Teste na Task 1.
2. **Dois formulários protegidos na mesma página** (tela do 2FA): o script entra uma vez só, e cada formulário
   usa o próprio carimbo como desafio. Teste na Task 5.
3. **Requisição sem sessão** (rota fora do grupo `web`): carimbo, prova de JS e risco funcionam com vínculo
   vazio, sem exceção. Testes nas Tasks 1, 3 e 4.
4. **Carga malformada ou enorme** no campo ou no cabeçalho: vira `prova_js_invalida`, sem exceção e sem
   decodificar acima de `tamanho_maximo`. Teste na Task 4.
5. **Cache indisponível:** risco e volume falham abertos e a requisição segue. Testes nas Tasks 3 e 6.

---

## Mapa de arquivos

| Arquivo (em `packages/guarda-bot/`) | Responsabilidade |
|---|---|
| `src/Carimbo.php` (novo) | gera e lê o carimbo criptografado (`ms|vinculo`), validade e vínculo com o token da sessão |
| `src/LeituraDoCarimbo.php` (novo) | resultado da leitura |
| `src/Detectores/Armadilha.php` | passa a usar `Carimbo`; motivos novos |
| `src/Modo.php` | `Modo::de(string $chave)` |
| `src/Contratos/TemModoProprio.php` (novo) | detector com chave de modo própria |
| `src/AvaliadorDeRisco.php` | lista de detectores por chamada; modo por detector |
| `src/NivelDeRisco.php`, `src/Decisao.php`, `src/Contexto.php` (novos) | tipos do domínio |
| `src/Eventos/*.php` (novos) | `AutomacaoSuspeita`, `VolumeExcedido`, `VerificacaoExigida`, `RequisicaoRecusada` |
| `src/RiscoDaSessao.php` (novo) | motivos por sessão numa janela, nível, evento na subida |
| `src/Detectores/SinaisDoNavegador.php` (novo) | lê a carga do script, confere a prova, emite sinais |
| `resources/js/sinais.js` (novo) | coleta no navegador |
| `src/Http/Controllers/ScriptDosSinais.php` (novo) | serve o script |
| `resources/views/components/sinais.blade.php` (novo) | `<x-guarda-bot::sinais />` |
| `src/Contratos/RespostaADecisao.php`, `src/Respostas/RespostaPadrao.php` (novos) | resposta à decisão |
| `src/Http/Middleware/LimitarVolume.php` (novo) | `guarda-bot.volume` |
| `src/Http/Middleware/AvaliarSessao.php` (novo) | `guarda-bot.sessao` |
| `src/RegistroDeVeredito.php` (novo) | log do veredito, extraído do `ProtegerContraBots` |
| `src/Http/Middleware/ProtegerContraBots.php` | risco + evento de recusa |
| `src/GuardaBotServiceProvider.php`, `config/guarda-bot.php` | registro e config |

---

### Task 1: Carimbo com validade e vínculo com a sessão

**Files:**
- Create: `packages/guarda-bot/src/Carimbo.php`, `packages/guarda-bot/src/LeituraDoCarimbo.php`, `packages/guarda-bot/tests/CarimboTest.php`
- Modify: `packages/guarda-bot/src/Detectores/Armadilha.php`, `packages/guarda-bot/config/guarda-bot.php`, `packages/guarda-bot/src/GuardaBotServiceProvider.php`, `packages/guarda-bot/tests/TestCase.php`, `packages/guarda-bot/tests/Detectores/ArmadilhaTest.php`, `packages/guarda-bot/tests/ProtegerContraBotsTest.php`, `tests/Feature/GuardaBot/IntegracaoTest.php`

**Interfaces:**
- Produces:
  - `final class Carimbo { __construct(StringEncrypter $encrypter); gerar(?int $emitidoEmMs = null, ?string $tokenDaSessao = null): string; ler(mixed $valor, Request $request): ?LeituraDoCarimbo; static vinculo(?string $tokenDaSessao): string }`
  - `final readonly class LeituraDoCarimbo { int $emitidoEmMs; bool $daMesmaSessao; bool $vencido }`
  - `Armadilha::carimbo(?int $renderizadoEmMs = null, ?string $tokenDaSessao = null): string` (delegação, mantém a API usada pelo app)
  - `TestCase::TOKEN = 'token-de-teste'`; `TestCase::armadilha(int $segundosAtras = 30, string $honeypot = '', ?string $token = self::TOKEN)`; `TestCase::requisicao(array $cabecalhos, array $dados = [], string $metodo = 'POST', bool $https = true, ?string $tokenDaSessao = null)` (anexa uma sessão com `_token` quando o token é dado)
- Valores:
  - formato do texto cifrado: `"{$ms}|{$vinculo}"`;
  - vínculo: `substr(hash('sha256', $token), 0, 16)`, ou `''` sem token;
  - `gerar()` sem token lê `request()->session()->token()` quando há sessão, senão usa `''`;
  - texto decifrado que não casa com `/^(\d+)\|([0-9a-f]{16})?$/`, inclusive o formato antigo só com dígitos, dá `null`;
  - `vencido` = `agora_ms - emitidoEmMs > validade_minutos * 60000`.

- [ ] **Step 1: Write the failing tests**

`tests/CarimboTest.php`:
- `test_carimbo_gerado_e_lido_na_mesma_sessao`: `gerar(agora-10s, 'abc')` lido numa requisição com token
  `'abc'` → `daMesmaSessao === true`, `vencido === false`, `emitidoEmMs` igual ao gerado.
- `test_carimbo_de_outra_sessao_nao_confere`: gerado com `'abc'`, lido com `'xyz'` → `daMesmaSessao === false`.
- `test_carimbo_alem_da_validade_esta_vencido`: `validade_minutos = 120`, emitido há 121 minutos → `vencido === true`.
- `test_carimbo_forjado_ou_no_formato_antigo_e_invalido`: `ler('lixo')` e `ler(encryptString('1734600000000'))` → `null`.
- `test_sem_sessao_o_vinculo_e_vazio_dos_dois_lados`: gerado sem token e lido numa requisição sem sessão →
  `daMesmaSessao === true`.

`tests/Detectores/ArmadilhaTest.php` (acrescentar):
- `test_carimbo_vencido_e_sinalizado` → `['carimbo_vencido']`.
- `test_carimbo_de_outra_sessao_e_sinalizado` → `['carimbo_de_outra_sessao']`.
- `test_formulario_aberto_antes_do_deploy_nao_bloqueia_sozinho`: carimbo no formato antigo → motivos
  `['armadilha_invalida']`, e `config('guarda-bot.pesos.armadilha_invalida') < config('guarda-bot.limiar_bloqueio')`.
- Os testes existentes passam a gerar e ler com `TestCase::TOKEN`.

- [ ] **Step 2: Run the tests to verify they fail**

Run: `docker exec -w /var/www/html/.worktrees/guarda-bot/packages/guarda-bot meu-negocio-app vendor/bin/phpunit --filter 'CarimboTest|ArmadilhaTest'`
Expected: FAIL (class `Carimbo` not found).

- [ ] **Step 3: Implement**
- Implementar `Carimbo` e `LeituraDoCarimbo`.
- `Armadilha` recebe `Carimbo` no construtor.
- `Armadilha::avaliar`:
  - leitura `null` → `armadilha_invalida`;
  - `vencido` → `carimbo_vencido`;
  - `!daMesmaSessao` → `carimbo_de_outra_sessao`;
  - `envio_rapido` como antes, a partir de `emitidoEmMs`.
- Registrar `Carimbo` como singleton.
- Config:
  - `armadilha.validade_minutos => (int) env('GUARDA_BOT_CARIMBO_VALIDADE_MIN', 120)`;
  - pesos `carimbo_vencido => 40` e `carimbo_de_outra_sessao => 40`.
- `ProtegerContraBotsTest`: postar com `withSession(['_token' => self::TOKEN])`.
- App `IntegracaoTest`: as requisições com armadilha passam a levar `withSession(['_token' => 'token-integracao'])`, e o helper passa o mesmo token para `carimbo()`.

- [ ] **Step 4: Run package and app tests**

Run (pacote): `docker exec -w /var/www/html/.worktrees/guarda-bot/packages/guarda-bot meu-negocio-app vendor/bin/phpunit`
Run (app): `docker exec -w /var/www/html/.worktrees/guarda-bot meu-negocio-app php artisan test --filter=GuardaBot`
Expected: PASS nos dois.

- [ ] **Step 5: Commit** — `feat(guarda-bot): carimbo da armadilha com validade e vinculo com a sessao`

---

### Task 2: Modo por capacidade e avaliador com lista de detectores

**Files:**
- Create: `packages/guarda-bot/src/Contratos/TemModoProprio.php`, `packages/guarda-bot/tests/ModoTest.php`
- Modify: `packages/guarda-bot/src/Modo.php`, `packages/guarda-bot/src/AvaliadorDeRisco.php`, `packages/guarda-bot/tests/AvaliadorDeRiscoTest.php`, `packages/guarda-bot/config/guarda-bot.php`

**Interfaces:**
- Produces:
  - `Modo::de(string $chave): Modo`, que lê `config("guarda-bot.{$chave}")`, com `Modo::atual() === Modo::de('modo')`;
  - `interface TemModoProprio { public function chaveDoModo(): string; }`;
  - `AvaliadorDeRisco::avaliar(Request $request, ?array $detectores = null): Veredito` (com `null`, usa `config('guarda-bot.detectores')`).
- Regras do avaliador para detector que implementa `TemModoProprio`:
  - `Desligado`: o detector não roda;
  - `Observar`: os motivos dele entram em `Veredito::motivos` com peso `0`;
  - `Ativo`: peso normal.
- Config:
  - `sinais_navegador.modo => env('GUARDA_BOT_SINAIS_MODO', 'observar')`;
  - `volume.modo => env('GUARDA_BOT_VOLUME_MODO', 'observar')`;
  - `area_logada.modo => env('GUARDA_BOT_AREA_LOGADA_MODO', 'observar')`.

- [ ] **Step 1: Write the failing tests**
- `ModoTest::test_modo_de_uma_capacidade_desconhecido_cai_em_observar`: `volume.modo = 'xyz'` → `Modo::Observar`;
  `'ativo'` → `Modo::Ativo`.
- `AvaliadorDeRiscoTest`: um detector falso com modo próprio (chave `sinais_navegador.modo`), que devolve
  `new Sinal('x', 50)`:
  - `test_detector_com_modo_proprio_em_observar_registra_o_motivo_com_peso_zero` → `motivos === ['x' => 0]`, `score === 0`, `limpo() === false`;
  - `test_detector_com_modo_proprio_desligado_nao_roda` → `motivos === []`;
  - `test_detector_com_modo_proprio_ativo_usa_o_peso` → `['x' => 50]`;
  - `test_lista_de_detectores_pode_ser_passada_na_chamada`: `avaliar($req, [Falso::class])` ignora a lista da config.
- [ ] **Step 2: Run to verify they fail** — `... vendor/bin/phpunit --filter 'ModoTest|AvaliadorDeRiscoTest'` → FAIL.
- [ ] **Step 3: Implement** `Modo::de`, `TemModoProprio`, as mudanças do avaliador e as chaves de config.
- [ ] **Step 4: Run the whole package suite** → PASS.
- [ ] **Step 5: Commit** — `feat(guarda-bot): modo proprio por capacidade no avaliador de risco`

---

### Task 3: Níveis, contexto, eventos e risco da sessão

**Files:**
- Create: `packages/guarda-bot/src/NivelDeRisco.php`, `packages/guarda-bot/src/Contexto.php`, `packages/guarda-bot/src/Eventos/{AutomacaoSuspeita,VolumeExcedido,VerificacaoExigida,RequisicaoRecusada}.php`, `packages/guarda-bot/src/RiscoDaSessao.php`, `packages/guarda-bot/tests/RiscoDaSessaoTest.php`
- Modify: `packages/guarda-bot/config/guarda-bot.php`, `packages/guarda-bot/src/GuardaBotServiceProvider.php`

**Interfaces:**
- Produces:
  - `enum NivelDeRisco: string { Baixo = 'baixo'; Medio = 'medio'; Alto = 'alto'; public function acimaDe(self $outro): bool }`
  - `final readonly class Contexto { int|string|null $usuarioId; ?string $sessao; string $rota; static de(Request $request): self }`:
    - `sessao` = `substr(hash('sha256', session()->getId()), 0, 32)` ou `null` sem sessão;
    - `rota` = nome da rota ou `path()`;
    - `usuarioId` = `$request->user()?->getAuthIdentifier()`.
  - Eventos, todos `final readonly` com propriedades públicas promovidas:
    - `AutomacaoSuspeita(NivelDeRisco $nivel, array $motivos, Contexto $contexto, bool $observacao)`;
    - `VolumeExcedido(string $balde, int $contagem, int $limite, NivelDeRisco $nivel, Contexto $contexto, bool $observacao)`;
    - `VerificacaoExigida(NivelDeRisco $nivel, Contexto $contexto)`;
    - `RequisicaoRecusada(array $motivos, Contexto $contexto)`.

    `$motivos` é sempre `array<string,int>` (motivo => peso).
  - `final class RiscoDaSessao`:
    - `__construct(Illuminate\Contracts\Cache\Factory $cache, Dispatcher $eventos)`;
    - `registrar(Request $request, array $motivos, bool $observacao): NivelDeRisco`;
    - `nivel(Request $request): NivelDeRisco`.
- Regras:
  - chave `guarda-bot:risco:{sessao}` na loja `config('guarda-bot.cache_store')` (com `null`, a loja padrão), guardando `motivo => ['peso' => int, 'em' => timestamp]`, com TTL da janela;
  - motivos mais velhos que `risco.janela_minutos` são descartados;
  - **só motivos com peso > 0 contam para o nível**;
  - nível **alto**: algum motivo de `risco.motivos_fortes`, ou algum de `risco.motivos_de_ambiente` junto com `volume_suave`;
  - nível **médio**: `volume_suave` presente, ou soma dos pesos ≥ `risco.limiar_atencao`;
  - nível **baixo**: o resto;
  - quando o nível novo fica acima do anterior, dispara `AutomacaoSuspeita` com os motivos da janela;
  - sem sessão: calcula só com os motivos da chamada, sem guardar;
  - qualquer `Throwable` do cache: `Log::warning` e cálculo só com os motivos da chamada.
- Config:
  - `cache_store => env('GUARDA_BOT_CACHE_STORE')`;
  - `risco => ['janela_minutos' => 30, 'limiar_atencao' => 40, 'motivos_fortes' => ['automacao_declarada', 'agente_ia_declarado', 'client_hint_headless', 'armadilha_preenchida', 'volume_duro'], 'motivos_de_ambiente' => ['navegador_automatizado', 'ambiente_incoerente', 'sem_prova_js', 'prova_js_invalida']]`.

- [ ] **Step 1: Write the failing tests** (`Event::fake([AutomacaoSuspeita::class])`, requisições com sessão)
- `test_sem_motivos_o_nivel_e_baixo_e_nada_e_emitido`
- `test_soma_acima_do_limiar_de_atencao_sobe_para_medio_e_emite_uma_vez`:
  - `['sem_accept_language' => 30]` → Baixo;
  - depois `['ambiente_incoerente' => 30]` → Medio, com um evento;
  - repetir a chamada não emite um segundo evento.
- `test_motivo_forte_sobe_direto_para_alto`: `['automacao_declarada' => 100]` → Alto, e o evento sai com `nivel === Alto`.
- `test_sinal_de_interacao_nunca_leva_ao_alto`: `['sem_interacao' => 20, 'eventos_sinteticos' => 20, 'sem_accept_language' => 30]` → Medio.
- `test_ambiente_somado_a_volume_suave_e_alto`: `['navegador_automatizado' => 50]` e depois `['volume_suave' => 40]` → Alto.
- `test_motivo_com_peso_zero_nao_conta`: `['automacao_declarada' => 0]` → Baixo, sem evento.
- `test_motivos_expiram_depois_da_janela`: Medio, `travel(31)->minutes()`, `nivel()` → Baixo.
- `test_sessoes_diferentes_nao_se_misturam`
- `test_sem_sessao_calcula_so_com_os_motivos_da_requisicao`: forte → Alto, sem nada gravado no cache.
- `test_falha_no_cache_nao_derruba_a_requisicao`: `Factory` falso cuja loja lança exceção → devolve o nível dos motivos da chamada, sem exceção.
- `test_evento_carrega_o_contexto_sem_dado_pessoal`:
  - usuário `GenericUser(['id' => 7])` → `usuarioId === 7`;
  - `sessao` com 32 caracteres hex, diferente do id cru da sessão;
  - `rota` igual ao nome da rota;
  - `observacao` repassado.
- [ ] **Step 2: Run to verify they fail** — `--filter RiscoDaSessaoTest` → FAIL.
- [ ] **Step 3: Implement** os tipos, os eventos, `RiscoDaSessao` (singleton) e a config.
- [ ] **Step 4: Run the whole package suite** → PASS.
- [ ] **Step 5: Commit** — `feat(guarda-bot): risco da sessao em niveis e eventos de automacao`

---

### Task 4: Detector `SinaisDoNavegador`

**Files:**
- Create: `packages/guarda-bot/src/Detectores/SinaisDoNavegador.php`, `packages/guarda-bot/tests/Detectores/SinaisDoNavegadorTest.php`
- Modify: `packages/guarda-bot/config/guarda-bot.php`

**Interfaces:**
- Consumes: `Carimbo::ler` (Task 1), `TemModoProprio` (Task 2).
- Produces: `final class SinaisDoNavegador implements Detector, TemModoProprio`, com `chaveDoModo()` devolvendo `'sinais_navegador.modo'`.

**Formato da carga:** base64url (sem `=`) de um JSON:

```json
{"v":1,"d":"<carimbo>","p":"<sha256 hex de d>","a":["webdriver"],"i":{"c":3,"s":0}}
```

- `d` e `p` são strings obrigatórias.
- `a` (lista de strings) e `i` (objeto com `c` e `s` inteiros) são opcionais.

**Regras:**
- Onde ler a carga: `input(sinais_navegador.campo)`, senão o cabeçalho `sinais_navegador.cabecalho`.
- **Método seguro** (GET, HEAD) sem o cabeçalho: devolve `[]`, porque a navegação comum não leva carga.
- **Sem carga:** `sem_prova_js`.
- **Carga inválida** → `prova_js_invalida`, quando:
  - a carga tem mais que `sinais_navegador.tamanho_maximo` bytes (verificado antes de decodificar);
  - não é base64url, não é JSON objeto ou tem tipo errado;
  - `Carimbo::ler(d)` dá `null` ou outra sessão;
  - `p !== hash('sha256', d)`.

  Carimbo **vencido não invalida** a prova: uma aba aberta há horas continua válida.
- **Bandeiras em `a`:**
  - `webdriver` ou `artefato` → `navegador_automatizado` (uma vez);
  - `headless` ou `incoerente` → `ambiente_incoerente` (uma vez);
  - outras são ignoradas.
- **Interação:**
  - em método não seguro com `i.c === 0` → `sem_interacao`;
  - `i.s > 0` → `eventos_sinteticos`.
- **Config:**
  - `sinais_navegador => ['modo' => …(Task 2), 'campo' => 'guarda_bot_s', 'cabecalho' => 'X-Guarda-Bot', 'rota' => 'guarda-bot/sinais', 'tamanho_maximo' => 4096]`;
  - pesos `sem_prova_js => 40`, `prova_js_invalida => 40`, `navegador_automatizado => 50`, `ambiente_incoerente => 30`, `sem_interacao => 20`, `eventos_sinteticos => 20`;
  - `SinaisDoNavegador::class` entra no fim de `detectores`.

- [ ] **Step 1: Write the failing tests**

Helper `carga(array $sobrescrever = [], ?string $desafio = null): string` monta uma carga válida com
`Carimbo::gerar(token: TOKEN)`. Testes:
- `test_formulario_com_carga_valida_de_humano_nao_gera_sinal` → `[]`
- `test_post_sem_carga_e_sem_prova_js` → `['sem_prova_js']`
- `test_get_de_navegacao_nao_e_avaliado` → `[]`
- `test_ajax_com_cabecalho_e_avaliado`: GET com cabeçalho válido → `[]`; com cabeçalho inválido → `['prova_js_invalida']`
- `test_prova_que_nao_bate_com_o_desafio_e_invalida`
- `test_desafio_de_outra_sessao_invalida_a_prova`
- `test_desafio_vencido_nao_invalida_a_prova` → `[]`
- `test_carga_malformada_e_invalida_sem_excecao` (data provider):
  - `'nao-base64!!'`;
  - base64 de `'nao json'`;
  - base64 de `'[]'`;
  - JSON com `p` inteiro;
  - `str_repeat('a', 5000)`.

  Todos → `['prova_js_invalida']`.
- `test_sem_sessao_a_prova_continua_valida`: desafio sem token e requisição sem sessão → `[]`
- `test_webdriver_ou_artefato_e_navegador_automatizado`: `['webdriver', 'artefato']` → `['navegador_automatizado']`
- `test_headless_ou_incoerencia_e_ambiente_incoerente`
- `test_bandeira_desconhecida_e_ignorada` → `[]`
- `test_envio_sem_nenhuma_interacao_confiavel_e_sinalizado`: POST com `c = 0` → `['sem_interacao']`; GET com cabeçalho e `c = 0` → `[]`
- `test_clique_sintetico_no_envio_e_sinalizado`: `s = 1` → `['eventos_sinteticos']`
- `test_tem_modo_proprio`: `chaveDoModo() === 'sinais_navegador.modo'`
- `test_em_observar_nao_muda_o_score_do_post_publico`: avaliador com a config padrão, POST sem carga e modo de sinais `observar` → `motivos['sem_prova_js'] === 0` e `score === 0`.
- [ ] **Step 2: Run to verify they fail** — `--filter SinaisDoNavegadorTest` → FAIL.
- [ ] **Step 3: Implement** o detector e a config.
- [ ] **Step 4: Run the package suite and the app's GuardaBot tests** → PASS.
- [ ] **Step 5: Commit** — `feat(guarda-bot): detector de sinais do navegador com prova de JavaScript`

---

### Task 5: Script dos sinais, rota e componente

**Files:**
- Create: `packages/guarda-bot/resources/js/sinais.js`, `packages/guarda-bot/src/Http/Controllers/ScriptDosSinais.php`, `packages/guarda-bot/resources/views/components/sinais.blade.php`, `packages/guarda-bot/tests/ScriptDosSinaisTest.php`
- Modify: `packages/guarda-bot/resources/views/components/armadilha.blade.php`, `packages/guarda-bot/src/GuardaBotServiceProvider.php`, `packages/guarda-bot/tests/ComponentesTest.php`

**Interfaces:**
- Consumes: `Carimbo::gerar` (Task 1); `Modo::de('sinais_navegador.modo')` (Task 2); o formato da carga (Task 4).
- Produces:
  - rota `GET {sinais_navegador.rota}`, com nome `guarda-bot.sinais` e **sem** o grupo `web`, para não abrir sessão nem gravar cookie;
  - componente `<x-guarda-bot::sinais />`;
  - API de navegador `window.GuardaBot = Object.freeze({ cabecalho: string, carga: () => string })`.
- `ScriptDosSinais` (invocável) devolve o arquivo com:
  - `Content-Type: text/javascript; charset=utf-8`;
  - `Cache-Control: public, max-age=31536000, immutable`;
  - `X-Content-Type-Options: nosniff`.
- O componente:
  - só renderiza fora do modo `desligado`, e uma vez por requisição (`@once`);
  - gera `<script src="{{ route('guarda-bot.sinais') }}?v={{ 12 primeiros hex do md5 do arquivo }}" defer data-desafio="…" data-campo="guarda_bot_s" data-cabecalho="X-Guarda-Bot" data-campo-tempo="guarda_bot_t"></script>`.
- A armadilha inclui `<x-guarda-bot::sinais />` no fim.

**Comportamento de `sinais.js`** (IIFE, `'use strict'`, sem dependência, sem global além de `window.GuardaBot`):
1. Lê a configuração de `document.currentScript.dataset`.
2. Conta como `confiaveis` os eventos `keydown`, `pointerdown`, `touchstart`, `click`, `paste` e `input` com
   `isTrusted`, ouvidos no `document` em captura e passivos.
3. Num `click` dentro de um `<form>`, guarda por formulário `{ confiavel: e.isTrusted, em: performance.now() }`.
4. Calcula as bandeiras:
   - `webdriver`: `navigator.webdriver === true`;
   - `artefato`: alguma propriedade de `window` entre `callPhantom`, `_phantom`, `__nightmare`, `domAutomation`, `domAutomationController`, `_selenium`, `__selenium_unwrapped`, `__webdriver_evaluate`, `__driver_evaluate`, `__fxdriver_unwrapped`, `__playwright__binding__` e `__pwInitScripts`, ou alguma chave de `document` que comece com `$cdc_` ou `cdc_`;
   - `headless`: `HeadlessChrome` no UA ou nas marcas de `userAgentData`, ou `outerWidth === 0 && outerHeight === 0`;
   - `incoerente`: UA com `Chrome/`, `isSecureContext` e sem `navigator.userAgentData`.
5. Pré-calcula `p` (SHA-256 hex com `crypto.subtle.digest`) para o `data-desafio` e para o valor de cada
   `input[name=<campo-tempo>]` presente no `DOMContentLoaded`. Sem `crypto.subtle`, `p` fica `''`.
6. `carga(desafio, form)` devolve o JSON da Task 4 em base64url, com:
   - `i.c = confiaveis`;
   - `i.s = 1` se o último clique nesse formulário foi há menos de 2000 ms e não era confiável, senão `0`.
7. No `submit` (captura, no `document`), em formulário que tem o campo do carimbo: cria ou atualiza o
   `<input type="hidden" name="<campo>">` com `carga(valor do carimbo do formulário, form)`.

- [ ] **Step 1: Write the failing tests**
- `test_rota_do_script_devolve_javascript_cacheavel`:
  - responde 200, com `Content-Type` começando com `text/javascript`;
  - `Cache-Control` contém `max-age=31536000` e `immutable`;
  - tem `nosniff`;
  - o corpo contém `GuardaBot`.
- `test_rota_nao_abre_sessao_nem_grava_cookie`: sem `Set-Cookie`.
- `test_componente_sinais_renderiza_script_externo_com_desafio_valido`:
  - o HTML tem `src="…/guarda-bot/sinais?v=`, `defer`, `data-campo="guarda_bot_s"`, `data-cabecalho="X-Guarda-Bot"` e `data-campo-tempo="guarda_bot_t"`;
  - o `data-desafio` é lido por `Carimbo::ler` sem dar `null`.
- `test_componente_sinais_nao_tem_script_inline_nem_atributo_on`: nenhum `<script` sem `src=` e nenhum `\son[a-z]+=`.
- `test_sinais_some_com_o_modo_desligado` → string vazia.
- `test_armadilha_inclui_os_sinais_uma_vez_mesmo_com_dois_formularios`: renderizar duas armadilhas na
  mesma view → `substr_count($html, 'guarda-bot/sinais') === 1` e dois campos `guarda_bot_t`.
- [ ] **Step 2: Run to verify they fail** — `--filter 'ScriptDosSinaisTest|ComponentesTest'` → FAIL.
- [ ] **Step 3: Implement** o script, o controller, a rota no provider (`Route::get(...)->name('guarda-bot.sinais')`), o componente e a inclusão na armadilha.
- [ ] **Step 4: Run the package suite and the app's GuardaBot tests** → PASS. O JavaScript é provado no navegador real na Task 9.
- [ ] **Step 5: Commit** — `feat(guarda-bot): script dos sinais do navegador servido pelo pacote`

---

### Task 6: Decisão, resposta padrão e limite por volume

**Files:**
- Create: `packages/guarda-bot/src/Decisao.php`, `packages/guarda-bot/src/Contratos/RespostaADecisao.php`, `packages/guarda-bot/src/Respostas/RespostaPadrao.php`, `packages/guarda-bot/src/Http/Middleware/LimitarVolume.php`, `packages/guarda-bot/tests/RespostaPadraoTest.php`, `packages/guarda-bot/tests/LimitarVolumeTest.php`
- Modify: `packages/guarda-bot/src/GuardaBotServiceProvider.php`, `packages/guarda-bot/config/guarda-bot.php`

**Interfaces:**
- Consumes: `RiscoDaSessao`, `Contexto`, `NivelDeRisco` e os eventos (Task 3); `Modo::de('volume.modo')` (Task 2).
- Produces:
  - `enum Decisao: string { Permitir = 'permitir'; ExigirVerificacao = 'exigir_verificacao'; Recusar = 'recusar' }`;
  - `interface RespostaADecisao { public function responder(Request $request, Decisao $decisao, NivelDeRisco $nivel): ?Response; }`, com o binding padrão em `RespostaPadrao` (o app troca na fase B);
  - middleware `guarda-bot.volume:{balde},{limite_suave},{limite_duro},{janela_segundos=60}`.
- `RespostaPadrao`:
  - `Permitir` e `ExigirVerificacao` → `null`;
  - `Recusar`, para quem espera JSON → `429` com `{"message": config('guarda-bot.mensagem')}`;
  - `Recusar` em método seguro → `429`, texto puro, com a mensagem;
  - `Recusar` em outro método → `back()->withInput(sem password/password_confirmation/current_password)->withErrors(['guarda_bot' => mensagem])`.
- `LimitarVolume`:
  - **Modo `desligado`:** passa direto.
  - **Identidade:** `u:{id}`, senão `s:{sessao}`, senão `ip:{ip}`.
  - **Contagem:** chave `guarda-bot:volume:{balde}:{identidade}`, contada com `Illuminate\Cache\RateLimiter` sobre a loja `cache_store` (`hit($chave, $janela)` devolve a contagem).
  - **Ao passar do limite suave** (contagem igual ao limite + 1):
    - dispara `VolumeExcedido(…, Medio, …)`;
    - registra `['volume_suave' => peso]` no risco, com peso `0` se o modo é `observar`.
  - **Ao passar do limite duro** (contagem igual ao limite + 1): o mesmo, com `Alto` e `volume_duro`.
  - **Modo `ativo`:**
    - acima do duro: `Decisao::Recusar`, com o evento `RequisicaoRecusada(['volume_duro' => peso], ctx)`;
    - acima do suave: `Decisao::ExigirVerificacao`, que dispara `VerificacaoExigida` só se `responder()` devolver uma resposta.
  - **Modo `observar`:** os eventos saem com `observacao = true` e a requisição sempre passa.
  - **Qualquer `Throwable` do cache:** `Log::warning` e segue.
- Pesos: `volume_suave => 40` e `volume_duro => 100`.

- [ ] **Step 1: Write the failing tests**

`RespostaPadraoTest` cobre os quatro ramos acima, inclusive que a senha não volta no `old()`.

`LimitarVolumeTest` usa a rota `GET /clientes` com `['web', 'guarda-bot.volume:clientes,3,5,60']`, o modo de
volume `ativo` e `Event::fake()`:
- `test_abaixo_do_limite_suave_passa_sem_evento`: 3 GETs → 200, sem `VolumeExcedido`.
- `test_passar_do_limite_suave_emite_evento_medio_uma_vez`: a 4ª e a 5ª passam, com um evento Medio (`contagem 4`, `limite 3`).
- `test_passar_do_limite_duro_emite_alto_e_recusa_no_modo_ativo`: a 6ª → 429, com um `VolumeExcedido` Alto e um `RequisicaoRecusada`.
- `test_modo_observar_conta_emite_marcado_e_nunca_recusa`: 10 GETs → todos 200, com eventos `observacao === true`.
- `test_modo_desligado_nao_conta`: sem eventos.
- `test_conta_por_usuario_e_nao_mistura_baldes`
- `test_recusa_responde_json_para_quem_espera_json`: `getJson` na 6ª → 429 com `message`.
- `test_exigir_verificacao_usa_a_resposta_registrada_pelo_app`: com um `RespostaADecisao` falso que devolve
  `409` para `ExigirVerificacao`, a 4ª → 409 com `VerificacaoExigida`; com o binding padrão → 200 e sem `VerificacaoExigida`.
- `test_falha_no_cache_deixa_passar`: `Factory` falso que lança exceção → 200.
- `test_volume_duro_sobe_o_risco_da_sessao_para_alto`: `AutomacaoSuspeita` Alto disparado.
- [ ] **Step 2: Run to verify they fail** — `--filter 'RespostaPadraoTest|LimitarVolumeTest'` → FAIL.
- [ ] **Step 3: Implement** os tipos, o contrato e o binding padrão (`bindIf`), o middleware, o alias e a config.
- [ ] **Step 4: Run the whole package suite** → PASS.
- [ ] **Step 5: Commit** — `feat(guarda-bot): limite por volume de acesso a dados sensiveis`

---

### Task 7: Middleware da área logada e risco nos POSTs públicos

**Files:**
- Create: `packages/guarda-bot/src/RegistroDeVeredito.php`, `packages/guarda-bot/src/Http/Middleware/AvaliarSessao.php`, `packages/guarda-bot/tests/AvaliarSessaoTest.php`
- Modify: `packages/guarda-bot/src/Http/Middleware/ProtegerContraBots.php`, `packages/guarda-bot/src/GuardaBotServiceProvider.php`, `packages/guarda-bot/config/guarda-bot.php`, `packages/guarda-bot/tests/ProtegerContraBotsTest.php`

**Interfaces:**
- Consumes:
  - `AvaliadorDeRisco::avaliar($request, $detectores)` (Task 2);
  - `RiscoDaSessao` e os eventos (Task 3);
  - `Decisao` e `RespostaADecisao` (Task 6).
- Produces:
  - `final class RegistroDeVeredito { public function registrar(Request $request, Veredito $veredito, Modo $modo, string $acao): void }`. Ele guarda a mensagem `'guarda-bot: requisicao suspeita'` e o contexto atual do `ProtegerContraBots` (modo, acao, score, motivos, metodo, rota, ip), no canal `log_canal`;
  - middleware `guarda-bot.sessao`.
- `AvaliarSessao`:
  1. **Modo `area_logada.modo` em `desligado`:** passa direto.
  2. **Avaliação:** roda o avaliador com `config('guarda-bot.area_logada.detectores')`. Se o veredito tiver
     motivos, vai para o log com a ação `observada` (em `observar`) ou `avaliada` (em `ativo`).
  3. **Nível:** `nivel = risco->registrar($request, $veredito->motivos, observacao: $modo === Observar)`.
  4. **Em `ativo`:** com nível Medio ou Alto, `Decisao::ExigirVerificacao`. Se `responder()` devolver uma
     resposta, dispara `VerificacaoExigida` e devolve a resposta. Senão segue.
  5. **Em `observar`:** sempre segue.
- `ProtegerContraBots`:
  - passa a usar o `RegistroDeVeredito`;
  - registra no risco os motivos de veredito não limpo, com `observacao = ($modo === Observar)`;
  - ao bloquear, dispara `RequisicaoRecusada($veredito->motivos, Contexto::de($request))`;
  - o resto continua igual (a resposta 403 ou o `back()` da Parte 1).
- Config: `area_logada.detectores => [AgenteDeUsuario::class, CabecalhosDeNavegador::class, SinaisDoNavegador::class]`.

- [ ] **Step 1: Write the failing tests**

`AvaliarSessaoTest` usa as rotas `GET /painel` e `POST /painel` com `['web', 'guarda-bot.sessao']`, a área
logada e os sinais em `ativo`, e `Event::fake()`:
- `test_navegador_humano_passa_sem_evento`
- `test_robo_declarado_na_area_logada_sobe_para_alto_e_exige_verificacao`: UA `curl/8.5.0`:
  - com o binding padrão → 200 com `AutomacaoSuspeita` Alto;
  - com um responder falso → 409 com `VerificacaoExigida`.
- `test_modo_observar_emite_marcado_e_nunca_exige`: com o responder falso → 200, `AutomacaoSuspeita` com `observacao === true` e sem `VerificacaoExigida`.
- `test_desligado_nao_avalia`: sem eventos e sem log.
- `test_usa_os_detectores_da_area_logada_e_nao_a_armadilha`: POST sem os campos da armadilha → o log não contém `armadilha_ausente`.
- `test_registra_no_log_o_veredito_com_sinal`: `Log::spy()` recebe `warning('guarda-bot: requisicao suspeita', …)` com `modo` e `acao`.

`ProtegerContraBotsTest` (acrescentar):
- `test_bloqueio_no_modo_ativo_emite_requisicao_recusada`
- `test_sinal_no_post_publico_alimenta_o_risco_da_sessao`: curl em `observar` → `AutomacaoSuspeita` Alto com `observacao === true`.
- Os testes existentes de log continuam passando.
- [ ] **Step 2: Run to verify they fail** — `--filter 'AvaliarSessaoTest|ProtegerContraBotsTest'` → FAIL.
- [ ] **Step 3: Implement** `RegistroDeVeredito`, `AvaliarSessao` (com alias), as mudanças do `ProtegerContraBots` e a config.
- [ ] **Step 4: Run the package suite and the app's GuardaBot tests** → PASS.
- [ ] **Step 5: Commit** — `feat(guarda-bot): risco da sessao na area logada e nos POSTs publicos`

---

### Task 8: Diagnóstico, documentação e integração com o app

**Files:**
- Modify:
  - `packages/guarda-bot/src/Console/DiagnosticarGuardaBot.php` e `packages/guarda-bot/tests/Console/ComandosTest.php`;
  - `packages/guarda-bot/README.md`;
  - `.claude/rules/modulos/guarda-bot.md` (o hook re-sincroniza o `devkit/`: commitar junto);
  - `CLAUDE.md` (o bullet do GuardaBot);
  - `.env.example`;
  - `tests/Feature/GuardaBot/IntegracaoTest.php`.

- [ ] **Step 1: Write the failing tests**
- `ComandosTest::test_diagnosticar_mostra_os_modos_das_capacidades`: a saída contém `Sinais do navegador`,
  `Volume` e `Área logada`, cada um com o modo configurado.
- App `IntegracaoTest`:
  - `test_telas_publicas_carregam_o_script_dos_sinais`: login, registrar, esqueci-senha e redefinir-senha
    `assertSee(route('guarda-bot.sinais'), false)` no modo `observar`;
  - `test_script_dos_sinais_e_servido_pelo_app`: 200, `text/javascript` e o cabeçalho de CSP presente.
- [ ] **Step 2: Run to verify they fail** → FAIL.
- [ ] **Step 3: Implement** o diagnóstico e a documentação:
  - **README:** sinais do navegador, volume, área logada, níveis, eventos (como ouvir, com exemplo de
    listener), modos, tabela "o que pega / o que não pega" atualizada e uma seção didática "Como pensar a
    defesa contra automação" (camadas, efeito em vez de ferramenta, resposta em degraus, limites honestos).
  - **Regras:** peças novas, gotchas (o carimbo é vinculado ao token da sessão; `crypto.subtle` só existe em
    contexto seguro; navegação GET não é avaliada; observar = peso 0), como rodar.
  - **`.env.example`:** `GUARDA_BOT_SINAIS_MODO`, `GUARDA_BOT_VOLUME_MODO`, `GUARDA_BOT_AREA_LOGADA_MODO`,
    `GUARDA_BOT_CARIMBO_VALIDADE_MIN` e `GUARDA_BOT_CACHE_STORE`, comentados.
- [ ] **Step 4: Run the package suite and the app's GuardaBot tests** → PASS.
- [ ] **Step 5: Commit** — `docs(guarda-bot): sinais do navegador, volume e area logada` (com o `devkit/` re-sincronizado).

---

### Task 9: Validação ponta a ponta e PR

- [ ] **Step 1: Porta de qualidade**
  - suíte do pacote → PASS;
  - suíte completa do app (`php artisan test`) → PASS;
  - `vendor/bin/pint --test` → limpo;
  - PHPStan → sem erro;
  - `bash bin/sync-devkit.sh --check` → em sincronia.
- [ ] **Step 2: Navegador real em `http://localhost:8082`** (GuardaBot em `observar`), com Chrome visível
  dirigido por `puppeteer-core`, num script no scratchpad:
  - **Login, cadastro e esqueci-senha** digitando como humano: o corpo do POST leva `guarda_bot_s`, a carga
    decodifica com `p === sha256(d)`, e o `storage/logs/laravel.log` não registra motivo de sinais.
  - **Console:** sem erro de JavaScript nem de CSP; o script carrega da rota do pacote.
  - **Chrome headless:** o log registra `navegador_automatizado` e/ou `ambiente_incoerente` com peso 0.
  - **curl sem JavaScript:** o log registra `sem_prova_js` com peso 0.
- [ ] **Step 3: Push e PR (sem merge)**
  - `git push -u origin feat/guarda-bot-parte-2`;
  - `gh pr create --base main` com o resumo, o plano de testes, o que fica para a fase B e o rollout (as três
    chaves novas começam em `observar`);
  - revisar o texto com a regra 10 antes de publicar;
  - **não mergear.**
