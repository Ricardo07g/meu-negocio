# ADR-0031 — Código do 2FA em 6 espaços, modos da exportação e bloqueio da conta

- **Status:** Aceito
- **Data:** 2026-12-21
- **Contexto:** `app/Modules/Seguranca/` (`BloqueioDeConta`, `PasseDeDownload`, `ConfirmacaoDeIdentidade`,
  `ModoExportacao`), `resources/views/components/codigo-verificacao.blade.php`,
  `resources/js/codigo-verificacao.js`; **altera o ADR-0028** e complementa os ADR-0022 e ADR-0030.
  Spec: `docs/superpowers/specs/2026-12-20-codigo-2fa-e-exportacao-design.md`

## Contexto

As telas que pedem o código do aplicativo não seguiam um padrão (campo único no login, outro no
"Confirme que é você", outro na janela das Configurações), a ajuda para quem perdeu o aparelho ficava
escondida, e o limite de erros variava por lugar: a janela das Configurações errava sem teto, só
esperando o freio por minuto. Além disso, a exigência de 2FA para exportar tinha um único jeito de
valer (uma confirmação por janela de 15 minutos), sem opção para redes que querem um código por arquivo.

## Decisão

**Componente de código único.** Seis espaços sobre **um** `<input>` real (`inputmode="numeric"`,
`autocomplete="one-time-code"`): aceita só dígitos, cola "123 456" ou "123-456", envia uma vez no sexto
dígito e trava enquanto verifica. Sem JavaScript, o campo vira texto comum e o botão de enviar
continua. Uma implementação serve o login, o "Confirme que é você", o Meu Perfil e a janela do
SweetAlert das Configurações (que monta o mesmo DOM por `criarCodigo`/`montarCodigo`). O código de
recuperação **não** entra nos 6 espaços: fica no "Precisa de ajuda?" (que chama a atenção a partir do
2º erro). No Meu Perfil a senha vem primeiro e, com ela vazia, nada é enviado nem contado como erro.

**Regra única de bloqueio.** 5 erros de código na confirmação, em qualquer lugar (login, "Confirme que
é você" ou janela das Configurações), **encerram a sessão e bloqueiam a conta por 10 minutos**.

- No **login**, os erros do código contam na pendência (teto de 5) **e por conta**
  (`PendenciaDoisFatores::chaveDosErrosDaConta`, 5 em 10 minutos, somando pendências e navegadores);
  o 5º erro de qualquer um dos dois bloqueia, e a tela mostra o que resta pelo menor dos dois. Um
  acerto zera o contador da conta.
- Na **confirmação**, o contador por pessoa (`ConfirmacaoDeIdentidade::chaveDasTentativas`). A janela
  das Configurações (mudar item ou modo) soma nesse contador; nele contam código do app, código de
  recuperação e, para quem não tem 2FA, a senha.
- **Código certo já usado** (o mesmo passo de 30 s, recusado pelo anti-replay) **não conta**: a tela
  pede para esperar o próximo, sem "Restam N", sem a linha de recusa na trilha e sem andar contador
  nenhum — fica só uma linha no log de segurança, com ids.
- O estado vive no banco (`usuarios.bloqueado_ate`), então sobrevive a cache limpo e reinício.
  `BloqueioDeConta` é a única porta (`OrigemDoBloqueio`: login, confirmação, configurações). O
  bloqueio gira o `remember_token`, zera os contadores (o da confirmação e o do código no login) e o
  `verificar.conta` derruba toda sessão autenticada antes dele (marca gravada na sessão pelo evento
  de login, inclusive o do "manter conectado").
- Quem **acerta a senha** durante o bloqueio vê a mensagem com o horário (fuso de São Paulo); quem erra
  a senha vê o "Credenciais inválidas." de sempre, para não revelar quais contas existem ou estão
  bloqueadas. A mensagem segue o método da pessoa: com 2FA, "várias tentativas com o código errado";
  sem 2FA (que só confirma com a senha), "várias tentativas com a senha errada". Quem foi suspenso no
  mesmo estouro (usuário comum, área logada ativa) vê a mensagem da suspensão. O bloqueio termina
  sozinho; **redefinir a senha libera na hora**; o Admin não desbloqueia.
- A tela diz quantas tentativas restam depois do primeiro erro (texto fixo, 422 com `restantes`; sessão
  já encerrada devolve 401 com `encerrada`).
- E-mail para a pessoa e para os Admins da rede (sem a própria pessoa), no máximo 1 por hora por
  pessoa, via `defer()`, com texto genérico ("errou a confirmação 5 vezes (o código do aplicativo ou a
  senha)"). A trilha ganha `ContaBloqueadaPorErrosDeCodigo`, que aparece como **ponto de
  atenção** no relatório; o log de segurança leva só ids e o lugar.
- **Muda o ADR-0028:** o 5º erro da confirmação só encerrava a sessão e emitia o evento; passa a
  também bloquear a conta por 10 minutos. O bloqueio vale com **qualquer** modo do GuardaBot
  (`observar`, `ativo` ou `desligado`): é regra do app, não resposta do anti-robô. Os modos do
  GuardaBot seguem governando só a suspensão e os avisos de automação (o ouvinte que suspende no
  estouro, em `area_logada` ativo, ficou como estava).

**Modos do item "2FA para exportar" (ADR-0030).** A coluna `redes.exigir_2fa_exportar_modo`
(`ModoExportacao`: `janela`, o padrão, ou `cada_download`) escolhe como o código é pedido:

- **janela:** como antes, um código do app ou de recuperação vale 15 minutos no navegador.
- **cada_download:** um código novo por arquivo, nunca a senha, nos downloads `contas.exportacoes.baixar`,
  `auditoria.exportar` e `auditoria.pdf`. Pedir o extrato (`contas.exportar`) não entrega arquivo e
  segue a confirmação normal das rotas críticas.
- Trocar o modo exige o código do app, entra na trilha e avisa os outros Admins. A nota não muda.
- **Passagem de uso único** (`PasseDeDownload`, na sessão): nasce só do código digitado para aquele
  download, fica presa à URL exata (arquivo, período, formato) e vale 5 minutos ou um download. O
  **pedido** (o download barrado, esperando o código) tem validade própria de **15 minutos**, para quem
  demora a achar o celular. Depois de confirmar, a pessoa chega ao download sozinha
  (`download_automatico` na sessão, `<meta>` e `public/js/mn-admin.js`), e o botão de baixar vira o
  aviso de que o download começou; sem JavaScript, o botão continua. O anti-replay segue: o mesmo
  código do app não entra duas vezes (`ResultadoConfirmacao::JaUsado`, que não conta como erro).

**Botões, não links.** "Voltar" e ações secundárias são sempre botões `btn btn-light` com seta e texto:
o público inclui idosos, que não reconhecem link minimalista como ação.

## Consequências

- **Positivas:** um padrão visual só para o código; o erro diz quanto resta; força bruta do código
  passa a ter custo real em qualquer tela; redes mais exigentes têm um código por arquivo.
- **O bloqueio também atinge o dono legítimo:** quem erra 5 vezes sozinho espera 10 minutos ou
  redefine a senha. É o preço aceito pela decisão do dono; a ajuda e o contador de tentativas existem
  para evitar isso.
- **Contas bloqueadas por terceiros:** alguém que conheça a senha pode forçar o bloqueio. Mitigado pela mensagem só para quem acerta a senha, pelo teto de 1 e-mail por
  hora e pela liberação por redefinição de senha.
- **Tentativas restantes visíveis** dizem ao atacante quanto falta; o teto baixo torna isso aceitável.
- **Janela de corrida:** uma requisição simultânea à que bloqueia pode ser servida com a sessão ainda
  sem o bloqueio; a próxima já cai. Aceito: o bloqueio vale a partir da requisição seguinte.
- **Sessões antigas** de contas já bloqueadas pedem login de novo uma vez (a marca de autenticação).
- **O pedido sem código** expira em 15 minutos e **a passagem não usada** em 5; dois downloads no mesmo
  intervalo de 30 s pedem esperar o próximo código (o anti-replay recusa o repetido como "já usado",
  sem contar para o bloqueio).
- **Sem desbloqueio manual** pelo Admin, para não virar caminho de engenharia social.

## Alternativas consideradas

- **Código de recuperação dentro dos 6 espaços:** descartada; confunde quem não perdeu o aparelho. Fica
  na ajuda.
- **Bloqueio por IP ou por cache:** descartado; o ataque é à conta, e cache limpo desfaria a medida.
- **Desbloqueio pelo Admin:** descartado (acima).
- **Bloqueio só em modo ativo do GuardaBot:** descartado; a regra é do app, "5 erros em qualquer lugar".
- **Passagem válida para qualquer download:** descartada; presa à URL exata, um código para um PDF não
  serve a outro arquivo.
