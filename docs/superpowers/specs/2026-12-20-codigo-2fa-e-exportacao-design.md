# Código do 2FA em 6 espaços, modos da exportação e limites de erro — design

Data: 2026-12-20 · Status: aprovado pelo dono · Continua: ADR-0030 (Segurança › Configurações),
ADR-0028 (confirmação de identidade), ADR-0022 (2FA).
Protótipo aprovado como direção: `.superpowers/prototipos/codigo-6-espacos-e-exportacao.html` (local).

## 1. Por que

Ao validar a tela de Configurações com perfis diferentes, o dono notou três coisas:

1. **As telas que pedem o código do aplicativo não seguem um padrão.** O login tem um campo único
   centralizado. O "Confirme que é você" tem título à esquerda, campo sem dica e o código de
   recuperação misturado no mesmo campo. A janela das Configurações tem um campo dentro do
   SweetAlert. No Meu Perfil, código e senha ficam lado a lado. O dono quer **um padrão só: 6 espaços,
   e o sexto dígito já verifica**.
2. **O item "Verificação em duas etapas para exportar", quando ligado, só tem um jeito de funcionar**
   (o código vale 15 minutos). O dono quer que o Admin possa escolher **pedir o código a cada
   download**.
3. **Ele perguntou quantas vezes dá para errar o código.** A resposta mostrou um ponto frouxo: na
   janela das Configurações dá para errar sem fim, a 5 por minuto.

## 2. Objetivos

1. Um componente de código em 6 espaços, com verificação automática no sexto dígito, nas **quatro**
   telas que pedem o código do aplicativo.
2. Alinhar o "Confirme que é você" ao visual do login: card centralizado e a ajuda "Precisa de
   ajuda?" com a recuperação.
3. Com o item de exportação ligado, o Admin escolhe **como** o código é pedido: uma vez a cada 15
   minutos (padrão, igual a hoje) ou a cada download.
4. O ⓘ do item explica os três estados, inclusive o **desligado**, que continua pedindo senha ou código.
5. Mostrar as **tentativas que restam** onde o erro tem consequência.
6. Uma regra única de bloqueio: **5 erros de confirmação em qualquer lugar encerram a sessão e
   bloqueiam a conta por 10 minutos**, com e-mail à pessoa e aos Admins e registro na auditoria e no
   log de segurança.

## 3. Não-objetivos

- Mudar o comportamento com o item **desligado**. O dono decidiu manter: senha ou código, valendo 15
  minutos (ADR-0028).
- Mudar a duração da janela (15 min) ou criar janelas separadas por tela. O dono decidiu que a
  confirmação segue valendo para todas as ações protegidas daquele navegador, como hoje.
- Valer entre aparelhos. A confirmação continua presa à sessão do navegador.
- Código por SMS ou e-mail, chave física (WebAuthn), "lembrar este aparelho".
- Mexer no peso ou na nota: o modo escolhido **não** muda os +30 pts do item.

## 4. Anti-objetivos (fracasso mesmo funcionando)

- A verificação automática **enviar duas vezes** o mesmo código, ou gastar tentativa com código
  incompleto.
- Quebrar **colar**, o **preenchimento automático do celular** (código sugerido pelo aparelho) ou o
  **leitor de tela**. Por isso há um campo real por baixo dos 6 espaços, e não 6 campos.
- A tela **mentir**: o ⓘ, a janela de confirmação e os avisos dizem exatamente o que vai acontecer.
- **Trancar** quem é legítimo além do que já acontece hoje no login e no "Confirme que é você".

## 5. O componente de código

**Aparência.** Seis espaços iguais (48×56 px, borda de 8 px), **sem tracinho no meio**: o público inclui idosos, e um traço sugere que é preciso digitar um hífen. O
espaço ativo fica realçado na cor primária (`#3454d1`). Estados visuais:

- **Verificando:** espaços acinzentados e "Verificando…".
- **Erro:** borda vermelha, tremor curto, os espaços se limpam e o foco volta ao primeiro.
- **Certo:** borda verde e o fluxo segue.

**Comportamento.**

- **Um único `<input>` real** desenhado como 6 caixas: `inputmode="numeric"`,
  `autocomplete="one-time-code"`, `maxlength="6"`, com rótulo acessível e `aria-describedby` apontando
  a mensagem.
- Aceita só dígitos. Colar "123 456", "123-456" ou o código com espaços preenche tudo. O Backspace
  volta.
- **No sexto dígito, envia uma vez.** Enquanto verifica, o campo fica travado: nada de segundo envio.
  Um código incompleto nunca é enviado.
- **O servidor recusou:** mensagem na região viva (`role="status"`/`aria-live`), espaços limpos e foco no primeiro.
  Onde há limite, a mensagem diz quantas tentativas restam (seção 7).
- **Sem JavaScript**, o formulário continua funcionando com o botão de enviar. Com o componente ativo,
  o botão some, porque o sexto dígito o substitui. *(Decisão do autor.)*
- **Uma implementação só**, usada nas quatro telas e na janela do SweetAlert 9.7.1. Respeita a CSP:
  nada inline sem nonce, nada de `on*=`.

**Onde entra:**

| Tela | Hoje | Depois |
|---|---|---|
| Login › Verificação em duas etapas (`auth::dois-fatores`) | campo único + botão | 6 espaços, verifica sozinho; "Precisa de ajuda?" com a recuperação |
| Confirme que é você (`seguranca::confirmar-identidade`) | campo único que aceita código **ou** recuperação | card centralizado como o login, 6 espaços, "Precisa de ajuda?" com a recuperação; **quem não tem 2FA continua com o campo de senha + botão** |
| Janela das Configurações (SweetAlert) | campo único + "Ativar" | 6 espaços; o sexto dígito confirma; "Cancelar" fica |
| Ativar no Meu Perfil (`_dois-fatores`) | código e senha lado a lado | **senha primeiro, código depois**; o sexto dígito envia; com a senha vazia, **nada é enviado nem contado como erro**: o código fica nos espaços e o foco vai à senha com "Digite sua senha para concluir" (Enter na senha envia) |

**Ajuda e código de recuperação — Opção A, escolhida pelo dono.** O código de recuperação **não**
entra nos 6 espaços. Abaixo deles fica o **botão "Precisa de ajuda?"**, que abre duas respostas em
linguagem simples:

- **"O código não funciona":** confira se o horário do celular está automático e use o código
  novo que aparecer (muda a cada 30 s).
- **"Perdi ou troquei de celular":** campo e botão do código de recuperação, mais o que fazer sem
  os códigos: "peça ao administrador da sua empresa"; quem é Admin lê "fale com o suporte do Meu
  Negócio", porque o 2FA de Admin só o suporte redefine.

**Depois do 2º erro**, o botão chama a atenção (cor de aviso) e passa a dizer "Está com dificuldade?
Veja as opções". A ajuda aparece no login e no "Confirme que é você" para quem tem 2FA. Não
aparece na janela das Configurações, onde a recuperação não vale e a mensagem de erro já dá a dica
do horário, nem no Meu Perfil, onde a pessoa está ativando.

**"Voltar" e ações secundárias são sempre botões, nunca link de texto** (decisão do dono). O público
inclui idosos, que não reconhecem link minimalista como ação. Nas telas deste trabalho, "Voltar" e
"Voltar para o login" viram botão claro de largura cheia (`btn btn-light`, com seta). A regra entra
em `.claude/rules/ui-duralux.md` para valer nas próximas telas. Ele continua **não** valendo na
janela das Configurações (ADR-0030).

## 6. Modos do item "Verificação em duas etapas para exportar"

| Estado | Para exportar | Observação |
|---|---|---|
| **Desligado** | senha **ou** código; vale 15 min no navegador | igual a hoje (`confirmar.identidade`) |
| **Ligado — uma vez a cada 15 minutos** (padrão) | **só** código do app ou de recuperação; vale 15 min no navegador | igual ao ligado de hoje |
| **Ligado — a cada download** (novo) | **um código novo a cada download** | código do app ou de recuperação; nunca a senha |

- **Onde se escolhe:** na própria linha do item, em "Como pedir o código". A escolha aparece com o
  item ligado e fica esmaecida com ele desligado.
- **Trocar o modo** segue a regra de qualquer mudança da tela: só o código do aplicativo, registro na
  trilha de auditoria e aviso por e-mail aos outros Admins.
- **Guardar o modo:** coluna em `redes` (padrão "a cada 15 minutos"), fora do `$fillable`. O tipo
  precisa estar em `ImportadorDoSqlite::TIPOS`, e o SQL deve rodar em SQLite **e** Postgres.
- **"A cada download" vale para o que entrega o arquivo:**
  - `contas.exportacoes.baixar` (o arquivo do extrato);
  - `auditoria.exportar` (planilha);
  - `auditoria.pdf`.

  O código passa **um** download e não serve para o seguinte. Se não for usado logo, expira em
  **5 minutos**. *(Decisão do autor.)*
- **Pedir o extrato (`contas.exportar`)** não entrega arquivo. No modo "a cada download", ele **não**
  exige o código do app: segue só a confirmação normal das rotas críticas (senha ou código, 15 min),
  como com o item desligado. Assim, quem já confirmou nos últimos 15 minutos digita um código só, na
  hora de baixar. *(Decisão do autor — conferir na seção 12.)*
- **Depois de confirmar, a pessoa chega ao download sem clicar de novo**, sempre que o download for
  GET. Se não der, a tela diz "repita a ação", como hoje.
- **Como a passagem de uso único funciona** *(decisões do autor, depois da revisão de construção)*:
  - **Fica presa ao download exato que pediu o código:** a URL inteira, com o id da exportação, o
    período, o formato ou o dia. Um código digitado para um PDF não serve para outro arquivo.
    Planilha CSV, planilha XLSX e PDF são downloads diferentes, e cada um pede o seu.
  - **Só nasce da confirmação que o próprio download pediu.** O código digitado para abrir a janela
    de 15 minutos, em outra ação ou nas Configurações, não vira passagem. Nesse modo, a janela é
    **ignorada** nos três downloads, mas continua valendo para `contas.exportar` e para as outras
    ações protegidas.
  - **Anti-replay continua:** cada código do aplicativo só entra uma vez. Dois downloads no mesmo
    intervalo de 30 s pedem a pessoa esperar o próximo código. A mensagem de "código já usado" já
    diz isso.
- **ⓘ do item:** explica os três estados, quem não tem a verificação e o que é coberto (extrato,
  planilha e PDF da auditoria). O texto é o do protótipo.
- A **nota** não muda com o modo (+30 pts com o item ligado, em qualquer modo).

## 7. Limites de erro do código

Hoje:

| Onde | Teto | Depois do teto |
|---|---|---|
| Login | 5 erros por tentativa de login (5 min) | volta à senha e, em produção, ao Turnstile |
| Confirme que é você | 5 erros em 10 min | encerra a sessão e emite `ConfirmacaoDeIdentidadeEstourada` |
| Janela das Configurações | **5 por minuto, sem teto** | só espera |
| Ativar no Meu Perfil | 5 por minuto | só espera (pede também a senha) |

Mudanças:

### 7.1 Regra única de bloqueio (decisão do dono)

> **5 erros na confirmação, em qualquer lugar (login, "Confirme que é você" ou janela das
> Configurações), encerram a sessão e bloqueiam a conta por 10 minutos.**

- **Os dois contadores que já existem disparam o bloqueio:**
  - **login:** o 5º erro da pendência (`PendenciaDoisFatores::MAXIMO_DE_ERROS`);
  - **confirmação:** o 5º erro em 10 min do contador `confirmacao-identidade:{usuario}`, por pessoa,
    que zera num acerto.

  A janela das Configurações passa a **somar no contador da confirmação**: hoje ela erra sem teto,
  a 5/min, e o throttle de 5/min continua como freio de rajada. No contador da confirmação contam
  código do app, código de recuperação e, para quem não tem 2FA, a senha. *(Decisão do autor: a
  senha errada na confirmação segue a mesma regra.)*
- **O bloqueio é da conta, não do navegador nem do endereço:**
  - todas as sessões dela caem na próxima requisição (como faz o `verificar.conta` com a conta
    suspensa);
  - o login com a senha certa é recusado até o fim do bloqueio;
  - durante o bloqueio, a conta não recebe código nenhum.
- **Mensagem do bloqueio só para quem acertou a senha:** "Por segurança, esta conta está bloqueada
  até as HH:MM por causa de várias tentativas com o código errado. Se não foi você, redefina sua
  senha." Quem erra a senha vê o "Credenciais inválidas." de sempre, para não revelar quais contas
  existem nem quais estão bloqueadas. Horário no fuso de São Paulo.
- **Saída do dono legítimo:** "Esqueci minha senha" funciona durante o bloqueio, e redefinir a
  senha **libera a conta na hora**. Não há desbloqueio manual pelo Admin: o bloqueio termina
  sozinho.
- **Anti-robô:** quando a confirmação foi exigida pelo risco da sessão (GuardaBot), vale a mesma
  regra.
- **O bloqueio precisa durar mesmo com o cache limpo ou o app reiniciado.** Onde guardar fica com
  quem implementa; se for coluna, entra em `ImportadorDoSqlite::TIPOS` e roda em SQLite e Postgres.
- **E-mails** (via `defer()`; falha de envio não derruba nada; sem IP nem dado técnico; horário no
  fuso de São Paulo):
  - **para a pessoa:** "alguém tentou entrar ou confirmar uma ação na sua conta e errou o código do
    aplicativo 5 vezes; a conta ficou bloqueada por 10 minutos. Se não foi você, troque a senha";
  - **para os Admins da rede**, sem a própria pessoa se ela for Admin: "a conta de Fulano ficou
    bloqueada por 10 minutos por erros no código; ela libera sozinha";
  - **no máximo 1 aviso por hora por pessoa**, seguindo o teto de `AvisosDeSeguranca`.
- **Registro:**
  - **trilha de auditoria:** um caso novo de `DescricaoAtividade`, que aparece como **ponto de
    atenção** no relatório do Admin;
  - **log de segurança:** canal `seguranca`, só ids e o lugar (login, confirmação ou configurações),
    nunca senha nem código.
- **Muda uma decisão do ADR-0028**, que só encerrava a sessão: a implementação registra a mudança num
  ADR novo.

### 7.2 Tentativas que restam

Depois do primeiro erro, a tela diz quanto falta:

- **no login, no "Confirme que é você" e na janela das Configurações:** "Restam N tentativas. Depois
  disso, sua sessão é encerrada e a conta fica bloqueada por 10 minutos";
- **com 1 restante:** "Resta 1 tentativa…".

O botão "Precisa de ajuda?" chama a atenção a partir do 2º erro (seção 5).

## 8. Fora do escopo, mas preservado

- Anti-replay do código (`two_factor_ultimo_passo`), janela de tolerância de ±1 passo, código de
  recuperação de uso único.
- Barreira `exportar.exige.2fa` antes de `confirmar.identidade`, que ignora
  `CONFIRMACAO_IDENTIDADE_MODO` (ADR-0030).
- Limites de login e do desafio por pessoa, com teto por IP (PR #48).

## 9. Testes esperados (régua do projeto)

- **Modo de exportação:**
  - trocar o modo com o código certo;
  - cada recusa: sem 2FA, código errado, código já usado, código de recuperação e senha na
    configuração;
  - 403 de quem não é Admin;
  - isolamento entre redes;
  - trilha de auditoria e e-mail só aos outros Admins.
- **"A cada download":**
  - o código vale um download;
  - o segundo download pede outro;
  - expira em 5 min;
  - a senha não vale;
  - `contas.exportar` segue a confirmação normal;
  - o modo "a cada 15 minutos" continua como hoje.
- **Bloqueio:**
  - o 5º erro em cada lugar (login, confirmação, Configurações, risco) encerra a sessão e bloqueia por 10 min;
  - a janela das Configurações soma no contador da confirmação;
  - senha certa durante o bloqueio recebe a mensagem com o horário, e senha errada recebe a mensagem de sempre;
  - as outras sessões da conta caem;
  - redefinir a senha libera na hora, e o bloqueio expira sozinho;
  - e-mails à pessoa e aos outros Admins, no máximo 1 por hora por pessoa, sem que a falha de envio derrube nada;
  - trilha (ponto de atenção) e log;
  - isolamento entre redes nos avisos;
  - as tentativas restantes aparecem.
- **Componente — clique real nas quatro telas:**
  - digitar, colar, apagar;
  - o sexto dígito envia uma vez;
  - o erro limpa e mostra o que resta;
  - sem segundo envio;
  - leitor de tela: rótulo e região viva;
  - no Meu Perfil, senha vazia.

## 10. Restrições

- SweetAlert do tema é a 9.7.1 (`result.value`, sem `isConfirmed`).
- CSP com nonce: nada de script inline sem `@nonce`, nada de `on*=`.
- SQL portável (SQLite e Postgres).
- Repositório público (regra 10): nada de segredo, e-mail real ou IP em commit/PR.

## 11. O que fica para quem implementa

- A organização do JS, desde que seja **um** componente:
  - um entry do Vite importado pelas telas;
  - a janela do SweetAlert reutiliza o mesmo código.
- Como o "a cada download" guarda a passagem de uso único: na sessão, presa à rota de download e com
  validade de 5 min.
- Os nomes da coluna do modo e dos casos novos de `DescricaoAtividade`/`TipoAviso`.
- O desenho exato dos estados, desde que siga o protótipo.

## 12. Decisões do autor para o dono conferir

1. **"A cada download" não pede o código ao *pedir* o extrato**, só ao baixar o arquivo. Pedir
   segue a confirmação normal (senha ou código, 15 min). Alternativa: pedir o código também ao pedir,
   o que dá dois códigos por extrato.
2. **A passagem de "a cada download" expira em 5 minutos** se não for usada.
3. **A senha errada na confirmação (quem não tem 2FA) também conta para o bloqueio.**
4. **Tentativas restantes visíveis** depois do primeiro erro. Ajuda a pessoa, mas também diz ao
   atacante quanto falta; o teto é baixo o bastante para isso não pesar.
5. **O bloqueio derruba todas as sessões da conta** (não só a que errou), e o Admin não desbloqueia
   antes da hora: quem quer liberar redefine a senha.
6. **Sem JavaScript, o botão de enviar continua existindo.** Com o componente ativo, ele some.
7. **O modo não muda a nota** (+30 pts em qualquer modo).
8. **No modo "a cada download", a passagem vale para um download exato** (mesma URL), não para
   "qualquer download", e não nasce de código digitado em outra ação.
