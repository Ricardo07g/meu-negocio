# GuardaBot

Proteção em camadas contra bots, browsers automatizados e agentes de IA para aplicações Laravel.

Cada requisição recebe um **score de risco** (0 a 100), somado a partir de sinais baratos e locais. Um
**desafio** opcional (Cloudflare Turnstile) completa a proteção da porta. Depois da porta, o pacote
conta o **volume** de acesso a dados sensíveis, acumula o **risco da sessão** em níveis e **emite
eventos** para a aplicação decidir o que fazer. Tudo começa em modo **observar**: você mede os falsos
positivos antes de bloquear qualquer pessoa.

> Estado: `0.x`, em desenvolvimento dentro do projeto Meu Negócio. A API pode mudar até a primeira
> versão publicada. O pacote entrega as peças (detectar, pontuar, contar, emitir eventos); a política
> (suspender uma conta, avisar quem administra, pedir confirmação de identidade) é da aplicação. No Meu
> Negócio, essa integração é o próximo passo (veja [Roteiro](#roteiro)).

- [Como pensar a defesa contra automação](#como-pensar-a-defesa-contra-automação)
- [O que ele pega (e o que não pega)](#o-que-ele-pega-e-o-que-não-pega)
- [Instalação](#instalação) · [Uso nos formulários públicos](#uso-nos-formulários-públicos)
- [Armadilha com carimbo](#armadilha-com-carimbo) · [Sinais do navegador](#sinais-do-navegador)
- [Limite por volume](#limite-por-volume) · [Área logada e risco da sessão](#área-logada-e-risco-da-sessão)
- [Eventos](#eventos) · [Respondendo às decisões](#respondendo-às-decisões)
- [Modos](#modos) · [Configuração](#configuração) · [Variáveis de ambiente](#variáveis-de-ambiente)

## Como pensar a defesa contra automação

**Camadas, não uma bala de prata.** Nenhum sinal sozinho separa gente de robô. Cada camada encarece um
tipo de ataque barato: o User-Agent pega quem se declara, os cabeçalhos pegam quem imita mal um
navegador, a armadilha pega quem preenche tudo ou posta rápido demais, a prova de JavaScript pega quem
nem executa a página, o desafio pega a automação sem disfarce. O que passa por uma camada ainda precisa
passar pelas outras.

**Pegue o efeito, não a ferramenta.** Um navegador real dirigido por automação, ou um agente de IA no
Chrome do próprio usuário, é praticamente indistinguível de uma pessoa pelos sinais que o servidor
enxerga. O que ele **faz**, porém, aparece: uma pessoa não abre centenas de fichas de cliente em poucos
minutos nem exporta tudo várias vezes numa tarde. Por isso o limite por volume de acesso a dados
sensíveis é a espinha dorsal da defesa dentro do sistema (é a recomendação da OWASP contra extração de
dados, *OAT-011 Scraping*), e os sinais do navegador entram como reforço de confiança, não como base.

**Resposta em degraus.** A força da resposta acompanha a certeza:

| Nível | O que significa | Resposta |
|---|---|---|
| **baixo** | nada, ou um sinal fraco isolado | nada além do registro |
| **médio** | indícios somados, ou ritmo acima do normal | pedir uma verificação (senha, 2FA) |
| **alto** | evidência forte: automação declarada, armadilha acionada, volume muito acima do humano | o pacote recusa onde pode (POST público, volume acima do limite duro); encerrar a sessão, suspender ou avisar quem administra é decisão da aplicação |

Sinal que uma pessoa produz sem querer (autofill rápido, JavaScript bloqueado, navegador antigo) fica
**abaixo** do limiar. Sinal de interação nunca leva ao nível alto sozinho.

**O pacote detecta, a aplicação decide.** O GuardaBot não sabe quem é administrador, não manda e-mail e
não suspende ninguém. Ele pontua, mantém o nível de risco, aplica a decisão imediata do modo e emite
eventos. Quem conhece as regras do negócio escuta esses eventos e aplica a política.

**Observe antes de agir.** Toda capacidade tem modo próprio e começa em `observar`: calcula, registra e
emite eventos marcados como observação, sem bloquear ninguém. Leia os registros por alguns dias, ajuste
pesos e limites e só então ligue o `ativo`.

**Limites honestos.** Tudo o que roda no navegador é território do cliente e pode ser forjado por quem
sabe o que está fazendo. Tecnologia assistiva, gerenciadores de senha e extensões produzem padrões que
parecem automação. Uma defesa que não admite o que não pega vira segurança de fachada: cada camada
abaixo diz o que pega e o que não pega, e os testes do pacote provam as duas coisas.

## O que ele pega (e o que não pega)

| Camada | Pega | Não pega |
|---|---|---|
| `AgenteDeUsuario` | Ferramentas que se declaram (HeadlessChrome, curl, python-requests, PhantomJS), crawlers conhecidos e agentes de IA declarados (ChatGPT-User, Claude-User, Perplexity-User, `Signature-Agent`) | Automação que usa o User-Agent de um Chrome normal |
| `CabecalhosDeNavegador` | Script que copia o UA do Chrome e esquece o resto (`Accept-Language`, `Sec-Fetch-*`, client hint de headless) | Browser real dirigido por automação |
| `Armadilha` (honeypot + carimbo) | Robô que preenche todos os campos, posta assim que a página chega ou reaproveita um formulário de outra sessão | Robô que abre o formulário na própria sessão, preenche só os campos visíveis e espera |
| `SinaisDoNavegador` (prova de JS) | Cliente HTTP que imita um navegador sem executar JavaScript; navegador que declara automação ou carrega artefatos conhecidos de ferramentas de automação | Navegador real automatizado com disfarce; quem estuda o script e forja a carga |
| Limite por volume | Extração em ritmo não humano (raspagem de carteira, exportação repetida), **qualquer que seja a ferramenta**, inclusive agente de IA no Chrome real | Extração lenta, abaixo do limite, ou dividida entre muitas contas |
| Risco da sessão | Indícios fracos que, somados ao longo da sessão, passam a dizer alguma coisa | Indícios espalhados por mais tempo que a janela ou por sessões diferentes (o volume, que conta por usuário, cobre a troca de sessão) |
| Turnstile (desafio) | Playwright, Selenium e Puppeteer sem disfarce, segundo a própria Cloudflare | Automação "stealth" determinada |

**Limite honesto:** um agente de IA rodando como extensão no Chrome **real** do usuário (mesmo IP,
cookies e fingerprint) não é detectável com confiabilidade por nenhuma camada de sinal, e nem pela
própria Cloudflare. O que o pacote faz é limitar o que ele consegue **fazer** (volume) e pedir
verificação quando o risco sobe. Sinais de comportamento são probabilísticos e erram com tecnologia
assistiva: servem para pedir uma verificação extra, nunca para bloquear sozinhos.

## Instalação

```bash
composer require ricardo07g/laravel-guarda-bot
php artisan guarda-bot:instalar
```

O instalador pede o modo de operação e as chaves do Turnstile e confere a secret key com a
Cloudflare. Depois:
- **Em ambiente `local`**, grava no `.env` se você confirmar (ou com `--gravar-env`).
- **Fora de `local`**, só **imprime** as variáveis, para você cadastrá-las no painel da hospedagem.
  Em Railway, Fly e Heroku o `.env` do container não persiste.

Sem interação (CI, script):

```bash
php artisan guarda-bot:instalar --modo=observar --site-key=... --secret-key=... --no-interaction
```

## Uso nos formulários públicos

Na rota, `guarda-bot` (pontuação) antes de `guarda-bot.turnstile` (desafio, que custa uma chamada de
rede):

```php
Route::post('login', [LoginController::class, 'login'])
    ->middleware(['throttle:5,1', 'guarda-bot', 'guarda-bot.turnstile']);
```

No formulário, dentro do `<form>`:

```blade
<x-guarda-bot::protecao />   {{-- armadilha + Turnstile --}}
<x-guarda-bot::armadilha />  {{-- só a armadilha (rota sem Turnstile) --}}
<x-guarda-bot::turnstile />  {{-- só o widget --}}
```

A armadilha já inclui o script dos [sinais do navegador](#sinais-do-navegador). Os campos da armadilha
e o campo dos sinais são retirados da requisição antes de chegar ao controller e, num bloqueio, não
voltam ao formulário (como as senhas).

Para conferir a configuração efetiva (o modo de cada capacidade aparece numa linha; valor desconhecido
é apontado) e simular um User-Agent:

```bash
php artisan guarda-bot:diagnosticar --ua="python-requests/2.31"
```

A simulação monta um POST bem comportado (cabeçalhos de navegador, armadilha correta e prova de
JavaScript válida), para que o resultado isole o efeito do User-Agent informado.

## Armadilha com carimbo

A armadilha tem duas partes: um campo invisível (honeypot) que só um robô preenche e um **carimbo**
(`guarda_bot_t`) com a hora em que o formulário foi renderizado, criptografado com a chave da aplicação.

- **Validade.** O carimbo vence depois de `GUARDA_BOT_CARIMBO_VALIDADE_MIN` minutos (padrão 120).
- **Vínculo com a sessão.** O carimbo leva um resumo do token CSRF da sessão que renderizou o
  formulário. O token, e não o id da sessão, porque ele sobrevive ao `session()->regenerate()` do login.
  Um robô não consegue reaproveitar o carimbo de outra sessão.
- **Um sinal de carimbo por vez.** Carimbo ilegível (`armadilha_invalida`), de outra sessão
  (`carimbo_de_outra_sessao`) ou vencido (`carimbo_vencido`) gera no máximo um desses sinais, nessa
  ordem de prioridade, todos abaixo do limiar. Uma aba aberta há horas, com a sessão já expirada, seria
  os dois ao mesmo tempo, e não pode trancar ninguém.
- **Envio rápido** (`envio_rapido`, abaixo de `GUARDA_BOT_TEMPO_MINIMO_MS`) é independente dos sinais
  acima **quando o carimbo é legível**; carimbo ilegível vira só `armadilha_invalida`. Também fica
  abaixo do limiar: gerenciador de senha preenche o login em menos de um segundo.
- **Formulário aberto antes de um deploy** que mudou o formato do carimbo vira `armadilha_invalida`,
  que não bloqueia sozinho.

## Sinais do navegador

Um script pequeno, servido pelo próprio pacote, roda na página e manda ao servidor uma **carga** com
evidências sobre o ambiente. O detector `SinaisDoNavegador` lê essa carga e devolve sinais.

### O que é coletado

| Categoria | O quê | Para quê |
|---|---|---|
| Prova de JavaScript | o resumo SHA-256 (Web Crypto) de um desafio que o servidor emitiu, vinculado à sessão | mostrar que o cliente executou o script da página (ou o imitou); não prova que há uma pessoa |
| Ambiente | se o navegador declara automação, se há artefatos conhecidos de ferramentas de automação, indícios de navegador sem interface e incoerência entre o User-Agent e o que o navegador informa sobre si | reconhecer automação sem disfarce |
| Interação, agregada | quantos eventos confiáveis (`isTrusted`) de teclado, toque e ponteiro houve, e se o envio veio de um clique gerado por script | distinguir envio por script de envio por pessoa |

**Nunca** é coletado o texto digitado, a trajetória do mouse, o conteúdo da página nem uma impressão
digital persistente. A carga tem algumas centenas de bytes e no servidor vira apenas o nome de um motivo.
A lista exata de verificações mora no script; esta documentação descreve as categorias, não uma receita
para contorná-las.

### Como chega ao servidor

- **Formulários POST:** no envio, o script preenche um campo oculto (`guarda_bot_s`). Formulário com a
  armadilha usa o próprio carimbo como desafio; outros formulários POST da mesma origem usam o desafio
  da página. Formulário GET (o campo iria para a URL) e formulário que envia para outra origem nunca
  recebem o campo.
- **AJAX:** mande a carga no cabeçalho `X-Guarda-Bot`, só para a própria origem:

  ```js
  const cabecalhos = { Accept: 'application/json' };
  const mesmaOrigem = new URL(url, window.location.href).origin === window.location.origin;

  if (window.GuardaBot && mesmaOrigem) {
      cabecalhos[window.GuardaBot.cabecalho] = window.GuardaBot.carga();
  }

  fetch(url, { headers: cabecalhos });
  ```

  Numa requisição para outra origem, um cabeçalho customizado dispara um *preflight* de CORS; se a outra
  origem aceitar o cabeçalho, a carga, com o desafio da sessão, seria entregue a ela. Por isso, adicione
  o cabeçalho só em URLs da mesma origem.

- **Envio por código:** use `form.requestSubmit()`, não `form.submit()`. O `submit()` não dispara o
  evento de envio, então o campo não é preenchido e o servidor vê `sem_prova_js`.

Na área logada, inclua o script no layout com `<x-guarda-bot::sinais />` (uma tag por página, mesmo
que o componente apareça várias vezes).

### Onde ele roda

- **Rota própria** `guarda-bot/sinais` (nome `guarda-bot.sinais`), fora do grupo `web`: sem sessão e sem
  cookie. A URL leva `?v=` com o hash do arquivo, então o cache pode ser longo. Resposta com
  `Content-Type: text/javascript` e `X-Content-Type-Options: nosniff`. Se o arquivo não puder ser lido,
  a rota responde 500 sem cache (`no-store`), nunca um 200 vazio guardado por um ano.
- **CSP estrita:** arquivo externo da própria origem, carregado com `defer`. Nada de script inline,
  atributo `on*=` ou origem nova. Cabe em `script-src 'self'` sem nonce. O script não faz requisições.
- **CSP com `'strict-dynamic'`:** nessa política o navegador ignora `'self'`, e o script só carrega com
  o nonce. Publique as views (`guarda-bot-views`) e acrescente o atributo `nonce` da sua política à tag
  `<script>` de `sinais.blade.php`. Sem isso, o navegador bloqueia o script e todo POST chega como
  `sem_prova_js`.
- **Contexto seguro:** a Web Crypto (`crypto.subtle`) só existe em HTTPS ou em `localhost`. Em HTTP
  comum num outro endereço, a prova vai vazia e o servidor vê `prova_js_invalida` em toda requisição.
- **Navegação comum não é avaliada:** GET e HEAD só passam pelo detector quando trazem o cabeçalho.

### Os sinais

| Motivo | Peso | Quando |
|---|---|---|
| `sem_prova_js` | 40 | POST sem a carga: o JavaScript não rodou, o script não carregou a tempo, ou o POST não veio da tela |
| `prova_js_invalida` | 40 | carga malformada ou grande demais, desafio de outra sessão, prova vazia ou que não confere |
| `navegador_automatizado` | 50 | o navegador declara automação ou carrega artefato conhecido |
| `ambiente_incoerente` | 30 | indício de navegador sem interface ou incoerência com o User-Agent |
| `sem_interacao` | 20 | POST sem nenhum evento confiável de teclado ou ponteiro |
| `eventos_sinteticos` | 20 | o envio veio de um clique gerado por script |

Todos ficam abaixo do limiar de 70: nenhum bloqueia sozinho. Desafio vencido não invalida a prova
(aba aberta há horas continua sendo uma pessoa). A prova também não é de uso único: reenviada na mesma
sessão, é aceita de novo.

### Limites honestos

- **Tudo pode ser forjado.** O navegador é do cliente; quem lê o script consegue produzir uma carga
  válida. Os sinais encarecem a automação barata e alimentam a confiança. Não são prova.
- **Extensões e gerenciadores de senha** às vezes disparam eventos sintéticos ou preenchem e enviam
  sem interação: geram `eventos_sinteticos` ou `sem_interacao`, abaixo do limiar.
- **Navegadores embutidos em aplicativos** podem informar uma janela sem dimensão e parecer um
  navegador sem interface (`ambiente_incoerente`).
- **Quem navega sem JavaScript** gera `sem_prova_js`. Com os sinais em `ativo`, esse peso somado a
  outro sinal fraco pode alcançar o limiar do POST público. Ligue o `ativo` onde o JavaScript já é
  obrigatório (o Turnstile, por exemplo, exige JS).

### Antes de ligar os sinais em `ativo`

Cada sinal fica abaixo do limiar, mas, com os pesos padrão, algumas combinações que uma pessoa produz
sem querer chegam a 70 no POST público:

| Combinação | Score | Quando uma pessoa produz |
|---|---|---|
| `eventos_sinteticos` + `sem_interacao` + `envio_rapido` | 80 | gerenciador de senha que preenche e envia o formulário sozinho |
| `ambiente_incoerente` + `envio_rapido` | 70 | navegador embutido num aplicativo, com preenchimento automático |
| `sem_prova_js` + `sem_sec_fetch` | 70 | navegador antigo que não envia Sec-Fetch **e** sem JavaScript rodando, em HTTPS (um navegador moderno com JavaScript desligado ainda envia Sec-Fetch e pontua 40) |

Durante o `observar`, o log de cada veredito traz `score_se_ativo`: o score que a mesma requisição
teria com os sinais em `ativo`. Procure ali os acessos legítimos que cruzariam o limiar e decida os
pesos (ou o `GUARDA_BOT_LIMIAR`) **antes** de mudar `GUARDA_BOT_SINAIS_MODO` para `ativo`.

## Limite por volume

O middleware `guarda-bot.volume:{balde},{limite_suave},{limite_duro},{janela_segundos}` conta os acessos
a um recurso sensível numa janela (padrão 60 segundos):

```php
// Fichas de cliente: mais de 60 em 10 minutos é risco médio; mais de 200, alto.
Route::get('clientes/{cliente}', [ClienteController::class, 'show'])
    ->middleware(['auth', 'guarda-bot.volume:clientes,60,200,600']);
```

Os números do exemplo são ilustrativos. Os limites certos saem do uso real: comece em `observar`, leia
os eventos e só então fixe.

- **Identidade:** o usuário logado. Sem login, um HMAC do IP com a chave da aplicação (o IP cru nunca
  vai para o cache). A sessão não serve de identidade sem login: o cliente escolhe o próprio cookie.
- **Atrás de proxy**, `$request->ip()` só é o IP real se os proxies confiáveis estiverem configurados
  (`trustProxies`). Sem isso, todos os anônimos caem no balde do proxy.
- **Parâmetros validados:** balde não vazio, inteiros positivos e `limite_duro >= limite_suave`. Um erro
  de digitação ou um parâmetro faltando lança `InvalidArgumentException` com o formato esperado, em vez
  de virar "recusa tudo".
- **Passou do suave:** `VolumeExcedido` com nível médio, uma vez, no cruzamento; o motivo
  `volume_suave` entra no risco da sessão. Em `ativo`, a aplicação recebe a decisão
  `ExigirVerificacao` (veja [Respondendo às decisões](#respondendo-às-decisões)).
- **Passou do duro:** `VolumeExcedido` com nível alto, uma vez, no cruzamento; `volume_duro` leva a
  sessão ao nível alto. Em `ativo`, toda requisição acima do limite é recusada e emite
  `RequisicaoRecusada`: um ouvinte deve agregar, não reagir a cada uma.
- **Em `observar`:** conta e emite os eventos marcados como observação, com peso 0 no risco da sessão.
  Nunca recusa e não escreve no log: para registrar, ouça `VolumeExcedido`.

## Área logada e risco da sessão

O middleware `guarda-bot.sessao` avalia as requisições de quem já entrou, com os detectores de
`area_logada.detectores` (User-Agent, cabeçalhos e sinais do navegador; a armadilha é de formulário
público e fica de fora). Coloque depois do `auth`:

```php
Route::middleware(['auth', 'guarda-bot.sessao'])->group(function () {
    // telas com dados sensíveis
});
```

- Requisição limpa não gera log nem escrita no cache, e o nível da sessão nem é consultado: ela segue,
  mesmo numa sessão já em médio ou alto. O middleware só consulta o nível quando a requisição traz
  algum motivo. Agir sobre a sessão inteira (encerrá-la, suspender a conta) é papel da aplicação, ao
  ouvir `AutomacaoSuspeita` (veja [Eventos](#eventos)).
- Em `ativo`, risco médio ou alto vira a decisão `ExigirVerificacao`. O middleware **nunca recusa**:
  sinal de comportamento sozinho não tem força para barrar quem tem sessão.
- O campo dos sinais é retirado da requisição antes do controller.

### Níveis

Os motivos com peso de cada sessão ficam no cache por `risco.janela_minutos` (padrão 30). Motivo
repetido mantém o maior peso. A janela só é regravada quando aparece motivo novo, quando um peso sobe
ou quando o horário guardado tem mais de um quarto da janela. Assim, um motivo que continua se repetindo
pode expirar até um quarto da janela antes dos 30 minutos exatos desde a última vez em que foi visto.
É uma troca deliberada, para não gravar no cache a cada requisição. O mesmo sinal em toda tela não vira
uma escrita por requisição.

Dois middlewares alimentam a janela: `guarda-bot.sessao` e `guarda-bot.volume`. O `guarda-bot` dos
POSTs públicos calcula o nível só com os motivos da própria requisição e emite `AutomacaoSuspeita`,
sem ler nem gravar o cache: a sessão de quem ainda não entrou é trocada no login, e um robô sem cookie
ganharia uma sessão nova (e uma chave nova no cache) a cada POST.

| Nível | Quando |
|---|---|
| **alto** | algum motivo forte (`automacao_declarada`, `agente_ia_declarado`, `client_hint_headless`, `armadilha_preenchida`, `volume_duro`), ou motivo de ambiente (`navegador_automatizado`) junto com `volume_suave` |
| **médio** | `volume_suave`, ou a soma dos pesos a partir de `risco.limiar_atencao` (padrão 40) |
| **baixo** | o resto |

A falta ou a invalidez da prova de JavaScript leva no máximo ao médio: uma pessoa produz isso sem
querer. Sinal de interação também nunca leva ao alto. `ambiente_incoerente` fica fora dos motivos de
ambiente pelo mesmo motivo: navegadores embutidos em aplicativos e navegadores derivados também o
produzem, e a variante forte (navegador sem interface declarado no User-Agent ou nos client hints) já
é pega no servidor, com peso 100.

Dois cuidados:

- **O login começa uma janela nova.** A chave do risco é um resumo do id da sessão, e o
  `session()->regenerate()` do login troca esse id. O risco acumulado antes do login não atravessa;
  o volume, que conta por usuário, continua.
- **Ler, somar e gravar não é atômico.** Duas requisições simultâneas podem ver o mesmo nível anterior
  e emitir o evento duas vezes. Com o cache fora do ar, cada requisição com motivo forte emite de novo
  (o nível anterior é desconhecido), e no POST público, que não guarda janela, todo POST suspeito
  emite. Ouvintes precisam ser idempotentes.

## Eventos

Eventos do Laravel, síncronos e baratos. Carregam ids e nomes de motivo, nunca dado pessoal: a aplicação
busca o que precisar pelo id.

| Evento | Quando | Campos |
|---|---|---|
| `AutomacaoSuspeita` | na área logada (`guarda-bot.sessao`) e no volume: o nível da sessão sobe; nos POSTs públicos (`guarda-bot`): a cada requisição suspeita (nível acima de baixo) | `nivel`, `motivos` (na área logada e no volume, a janela inteira; nos POSTs públicos, só os da requisição; motivo => peso), `contexto`, `observacao` |
| `VolumeExcedido` | um balde cruza o limite suave ou o duro | `balde`, `contagem`, `limite`, `janela` (segundos), `nivel`, `contexto`, `observacao` |
| `VerificacaoExigida` | a aplicação de fato pediu uma verificação (devolveu uma resposta para `ExigirVerificacao`) | `nivel`, `contexto`, `origem` (`volume` ou `sessao`), `motivos` (os da requisição, motivo => peso; no volume, `volume_suave`) |
| `RequisicaoRecusada` | o modo `ativo` recusou a requisição | `motivos`, `contexto` |

Todos ficam em `Ricardo07g\GuardaBot\Eventos`. O `contexto` traz `usuarioId` (ou `null`), `sessao` (um
resumo SHA-256 truncado do id, nunca o id) e `rota` (o nome da rota, ou o molde da URI, nunca o valor
dos parâmetros). `observacao: true` quer dizer que a capacidade está em `observar`: registre, não aja.

Exemplo de ouvinte na aplicação:

```php
namespace App\Listeners;

use Illuminate\Support\Facades\{Cache, Log};
use Ricardo07g\GuardaBot\Eventos\AutomacaoSuspeita;
use Ricardo07g\GuardaBot\NivelDeRisco;

class ReagirAAutomacao
{
    public function handle(AutomacaoSuspeita $evento): void
    {
        Log::info('guarda-bot: risco da sessao subiu', [
            'nivel' => $evento->nivel->value,
            'motivos' => array_keys($evento->motivos),
            'rota' => $evento->contexto->rota,
            'observacao' => $evento->observacao,
        ]);

        // Em observar o pacote só mede. Sem usuário, a recusa (se houve) já aconteceu.
        if ($evento->observacao || $evento->contexto->usuarioId === null) {
            return;
        }

        // O evento pode chegar repetido: aja uma vez por usuário, sessão e nível.
        $chave = "automacao:{$evento->contexto->usuarioId}:{$evento->contexto->sessao}:{$evento->nivel->value}";

        if (! Cache::add($chave, true, now()->addMinutes(30))) {
            return;
        }

        if ($evento->nivel === NivelDeRisco::Alto) {
            // A política é sua: encerrar as sessões, suspender a conta, avisar quem administra.
        }
    }
}
```

Com a descoberta automática de ouvintes do Laravel, basta a classe em `app/Listeners`. O evento roda
dentro da requisição: o que fala com o mundo (e-mail, webhook) deve sair dela, numa fila ou com
`defer()`, para rodar depois da resposta.

## Respondendo às decisões

`guarda-bot.volume` e `guarda-bot.sessao` não respondem sozinhos: entregam uma `Decisao` (`Permitir`,
`ExigirVerificacao` ou `Recusar`) ao contrato `Contratos\RespostaADecisao`. O binding padrão
(`RespostaPadrao`) só responde à recusa (429, ou de volta ao formulário com uma mensagem genérica) e
deixa `ExigirVerificacao` seguir. Para pedir uma nova autenticação, registre o seu:

```php
use Illuminate\Http\Request;
use Ricardo07g\GuardaBot\Contratos\RespostaADecisao;
use Ricardo07g\GuardaBot\{Decisao, NivelDeRisco};
use Symfony\Component\HttpFoundation\Response;

final class PedirConfirmacaoDeIdentidade implements RespostaADecisao
{
    public function responder(Request $request, Decisao $decisao, NivelDeRisco $nivel): ?Response
    {
        // null em Recusar não relaxa nada: o pacote aplica a recusa padrão.
        if ($decisao !== Decisao::ExigirVerificacao) {
            return null;
        }

        return $request->expectsJson()
            ? response()->json(['message' => 'Confirme que é você.'], 409)
            : redirect()->route('identidade.confirmar'); // ex.: senha ou código do 2FA
    }
}

// Num service provider da aplicação:
$this->app->bind(RespostaADecisao::class, PedirConfirmacaoDeIdentidade::class);
```

Devolver `null` em `ExigirVerificacao` deixa a requisição seguir (sem `VerificacaoExigida`). Em
`Recusar`, `null` **não** relaxa a recusa. O middleware `guarda-bot` dos POSTs públicos tem resposta
própria: volta ao formulário com uma mensagem genérica, ou 403 para quem espera JSON.

## Modos

Cada capacidade tem a própria chave, com os mesmos três valores:

| Variável | Governa |
|---|---|
| `GUARDA_BOT_MODO` | o middleware `guarda-bot` (POSTs públicos) e os componentes da armadilha |
| `GUARDA_BOT_SINAIS_MODO` | o detector `SinaisDoNavegador` (onde quer que rode) e o componente `<x-guarda-bot::sinais />` |
| `GUARDA_BOT_VOLUME_MODO` | o middleware `guarda-bot.volume` |
| `GUARDA_BOT_AREA_LOGADA_MODO` | o middleware `guarda-bot.sessao` |

| Valor | Comportamento |
|---|---|
| `desligado` | Não avalia nem conta; os componentes não renderizam nada. |
| `observar` (padrão) | Avalia e emite eventos marcados como observação. O POST público e a área logada também registram o veredito no log; o volume só emite os eventos. Nunca bloqueia nem pede verificação. Os motivos de um detector com modo próprio aparecem com **peso 0**. |
| `ativo` | Aplica os pesos. O POST público bloqueia a partir de `GUARDA_BOT_LIMIAR` (padrão 70): o formulário volta com uma mensagem genérica, e quem espera JSON recebe 403. O volume pede verificação e recusa; a área logada pede verificação. |

- Valor desconhecido cai em `observar`: um erro de digitação não tranca usuários reais do lado de fora.
- **`GUARDA_BOT_MODO=desligado` não desliga as outras chaves.** Ele desliga o POST público e a
  armadilha (e, com ela, o script nas telas públicas), mas `guarda-bot.sessao` e `guarda-bot.volume`
  seguem as próprias chaves. Na suíte de testes da aplicação, desligue cada uma.
- **Rollout sugerido:** subir tudo em `observar`, ler os registros e os eventos por alguns dias, ajustar
  pesos e limites e só então ligar o `ativo`, uma capacidade por vez.

## Configuração

```bash
php artisan vendor:publish --tag=guarda-bot-config   # config/guarda-bot.php
php artisan vendor:publish --tag=guarda-bot-views    # componentes Blade
```

**Pesos:** os pesos de cada sinal ficam em `pesos`. A regra de desenho é que sinal que um humano
pode produzir sem querer, como o autofill rápido de um gerenciador de senha, fica **abaixo** do
limiar e só bloqueia somado a outros.

**Detector próprio:** implemente `Ricardo07g\GuardaBot\Contratos\Detector` e acrescente a classe em
`detectores` (ou em `area_logada.detectores`):

```php
class PaisBloqueado implements Detector
{
    public function avaliar(Request $request): array
    {
        return $request->header('CF-IPCountry') === 'XX' ? [new Sinal('pais_bloqueado', 100)] : [];
    }
}
```

O peso sugerido no `Sinal` vale enquanto o motivo não estiver em `pesos`. Quando estiver, a config
prevalece. Para dar ao detector um interruptor próprio, implemente também `Contratos\TemModoProprio`.

**Risco da sessão:** `risco.janela_minutos`, `risco.limiar_atencao`, `risco.motivos_fortes` e
`risco.motivos_de_ambiente`.

**Cache:** o risco da sessão e os contadores de volume usam a loja de `GUARDA_BOT_CACHE_STORE` (vazio
usa a loja padrão). Cada contagem é uma escrita: prefira uma loja rápida. Se o cache falhar, a
requisição segue (*fail-open*) e um aviso vai para o log.

**Log:** use `GUARDA_BOT_LOG_CANAL` para mandar os vereditos a um canal próprio. São registrados modo,
ação, score, `score_se_ativo` (o score se toda capacidade em `observar` estivesse em `ativo`), motivos,
método, rota (o nome, ou o molde da URI, nunca o valor dos parâmetros) e IP. O corpo da requisição
nunca é registrado.

## Variáveis de ambiente

| Variável | Padrão | |
|---|---|---|
| `GUARDA_BOT_MODO` | `observar` | POSTs públicos: `desligado`, `observar` ou `ativo` |
| `GUARDA_BOT_SINAIS_MODO` | `observar` | sinais do navegador |
| `GUARDA_BOT_VOLUME_MODO` | `observar` | limite por volume |
| `GUARDA_BOT_AREA_LOGADA_MODO` | `observar` | risco da sessão na área logada |
| `GUARDA_BOT_LIMIAR` | `70` | score a partir do qual o POST público é bloqueado em `ativo` |
| `GUARDA_BOT_TEMPO_MINIMO_MS` | `1500` | envio mais rápido que isto vira sinal |
| `GUARDA_BOT_CARIMBO_VALIDADE_MIN` | `120` | validade do carimbo da armadilha, em minutos |
| `GUARDA_BOT_CACHE_STORE` | (padrão do app) | loja de cache do risco e do volume |
| `GUARDA_BOT_LOG_CANAL` | (padrão do app) | canal de log dos vereditos |
| `TURNSTILE_SITE_KEY` / `TURNSTILE_SECRET_KEY` | (vazio) | sem as duas, o Turnstile fica desligado |

## Content-Security-Policy

O widget do Turnstile precisa de `https://challenges.cloudflare.com` em `script-src` e `frame-src`.
A armadilha usa um atributo `style` para sair da tela, então exige `'unsafe-inline'` em `style-src`
(ou `style-src-attr`). Caso a sua CSP não permita, publique as views e esconda o campo por classe. O
script dos sinais vem da própria origem e cabe em `script-src 'self'`; com `'strict-dynamic'`, ele
precisa do nonce (veja [Onde ele roda](#onde-ele-roda)).

## Testes

O pacote se testa sozinho, com [Orchestra Testbench](https://github.com/orchestral/testbench):

```bash
composer install
vendor/bin/phpunit
```

## Roteiro

- **Integração no app de exemplo (feito):** o Meu Negócio já ouve os eventos e responde em degraus —
  política por papel (usuário comum suspenso no nível alto; administrador registrado, avisado e
  reautenticado), aviso por e-mail a quem administra, tela de confirmação de identidade, rotas com
  `guarda-bot.volume` e `guarda-bot.sessao` e a decisão registrada num ADR. O pacote não depende
  disso: quem o adota escreve a própria política sobre os mesmos eventos e contratos.
- **Depois:** Web Bot Auth (agentes que assinam as próprias requisições) e a publicação no Packagist.

## Licença

MIT. Veja [LICENSE](LICENSE).
