# Segurança › Confirmação de identidade: a rede escolhe onde o sistema pede "Confirme que é você"

> Desenho combinado em conversa com o dono do projeto em 2026-12-22 (seção 7). A seção 12 traz as
> decisões do autor, a conferir na leitura. Branch
> `feat/confirmacao-de-identidade`. Vira o ADR-0038 (na `main`: 0035 painel por perfil, 0036 relógio do
> negócio; 0037 é o computador autorizado, PR #60). Altera o ADR-0028 (confirmação nas rotas
> críticas), o ADR-0030 (item "2FA para exportar") e o ADR-0031 (modos da exportação).
> **Depende do PR #60** (computador autorizado): a aprovação de computador é uma das exceções.

## 1. Intenção e porquê

Hoje o sistema pede "Confirme que é você" em 19 lugares fixos, inclusive ao **abrir** telas (novo
usuário, editar usuário, novo/editar perfil). Na gestão de usuários isso atrapalha o dia a dia de
quem só quer corrigir o telefone da recepcionista. O dono quer, nas palavras dele, "deixar o sistema
mais flexível ao usuário final, sem tanta burocracia, mas tentando manter o mínimo de segurança".

A virada: **por padrão o sistema não pede confirmação** (salvo três exceções, seção 8.6). Quem quer
mais segurança liga o item **Confirmação de identidade** nas Configurações e escolhe onde e como
confirmar. A nota de segurança da rede mostra o custo de deixar desligado — o sistema informa, não
impõe.

Junto vem um pedido antigo: **ativar e inativar usuários pela lista**. Hoje a lista mostra o selo
"Ativo/Inativo", o login já recusa quem está inativo, mas não há como inativar pela tela — só excluir.

## 2. O que já existe (o builder parte daqui)

- **`confirmar.identidade`** (`App\Http\Middleware\ConfirmarIdentidade`): pede a tela
  `identidade.confirmar` quando não há janela válida. Parâmetros `:email` (só se o e-mail muda) e
  `:voltar` (downloads). A janela vive na sessão (`ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_EM`,
  `minutos()` = `CONFIRMACAO_IDENTIDADE_MINUTOS`, 15) e guarda **como** foi confirmada
  (`CHAVE_CONFIRMADA_POR`: `senha`, `codigo`, `recuperacao`; `validaPorSegundoFator`).
  Com 2FA a tela aceita só código do app ou de recuperação; sem 2FA, a senha. 5 erros encerram a
  sessão e bloqueiam a conta 10 min (ADR-0031); código já usado é recusado sem contar.
  Numa ação (POST), a pessoa confirma e **volta à página anterior para repetir** — o que digitou no
  formulário se perde (`guardarDestino`, `CHAVE_DESTINO_REPETIR`).
- **Rotas com confirmação hoje:** `usuarios.create/store/edit/update/destroy`, `usuarios.reativar`,
  `usuarios.redefinir-2fa`, `perfis-acesso.create/store/edit/update/destroy`, `perfil.atualizar`
  (`:email`), `perfil.senha`, `contas.exportar`, `contas.exportacoes.baixar`, `auditoria.exportar`,
  `auditoria.pdf` (as três de download com `:voltar`) e, no PR #60, `seguranca.computadores.aprovar`.
- **Item `DoisFatoresParaExportar`** (chave `dois_fatores_exportar`, peso 20; colunas
  `redes.exigir_2fa_exportar` e `redes.exigir_2fa_exportar_modo` = `janela|cada_download`) e a barreira
  `exportar.exige.2fa` (`ExigirDoisFatoresParaExportar`): sem 2FA, tela
  `seguranca.exportacao-exige-2fa`; com 2FA, só janela aberta por segundo fator; em `cada_download`,
  um código por arquivo (`PasseDeDownload`). Vale mesmo com `CONFIRMACAO_IDENTIDADE_MODO=desligado`
  (política da rede, ADR-0030).
- **Confirmação por suspeita:** `ConfirmacaoDeIdentidade::exigir()` marcada pela resposta ao GuardaBot
  (Admin com sessão de risco alto) e pelo `guarda-bot.volume` no limite suave (clientes, usuários,
  exportações — `config/seguranca.php`).
- **Meu Perfil:** trocar a senha pede a confirmação **e** a senha atual (`AtualizarSenhaPerfilRequest`).
  2FA: ligar pede senha + código (a senha alimenta o `logoutOtherDevices`); novos códigos de
  recuperação e desligar pedem a senha (`SenhaDoisFatoresRequest`, campo `senha_2fa`).
- **Usuários:** coluna `usuarios.ativo`; o login recusa inativo ("Sua conta está desativada.") e o
  `verificar.conta` derruba a sessão. `SalvarUsuarioRequest` aceita `ativo`, mas o `_form` não tem o
  campo. `UsuarioPolicy` (`alcanca`, `podeMexerEm`: Admin só é alcançado por Admin). **A exclusão não
  impede excluir a si mesmo nem o último Admin.**
- **Catálogo das Configurações** (ADR-0030): `ItemDeSeguranca` (interruptor + peso), `ItemComModos`
  (**um** grupo de opções), `ItemComAlertaDosModos`, `ItemComConfirmacaoPropria`, `ItemOpcional`.
  Pesos hoje: senha forte 20, 2FA obrigatório 50, 2FA para exportar 20, troca de senha 10 (+ computador
  autorizado 0, no PR #60). Mudar qualquer item pede o código do app no próprio PATCH.
- JS: `resources/js/seguranca-configuracoes.js` (janela SweetAlert 9.7.1 com as caixas do código:
  `criarCodigo`/`montarCodigo`), `public/js/mn-admin.js` (`MN.pedirConfirmacaoSeNecessario`, 423).

## 3. Objetivos

1. Por padrão, nenhuma confirmação além das três exceções (8.6).
2. O Admin liga o item e escolhe **partes**, **método**, **validade do código** e o **modo das
   exportações**.
3. A confirmação acontece **ao salvar**, numa janela por cima do formulário, **sem perder o que foi
   digitado**. Abrir uma tela nunca pede nada.
4. Trocar a própria senha no Meu Perfil pede só a senha atual.
5. Interruptor ativo/inativo na lista de usuários.
6. Nenhuma rede fica sem Admin ativo por inativação, exclusão ou rebaixamento.
7. No dia do deploy, a nota de nenhuma rede muda, e quem escolheu "2FA para exportar" continua com ele.

## 4. Não objetivos

- Mudar o login, o código das Configurações, a troca de senha obrigatória, os limites do GuardaBot ou
  as regras do computador autorizado.
- Exceção por pessoa ou por perfil ("a gerente não precisa confirmar").
- Confirmação em outros cadastros (vendas, pagamentos, clientes...). Fica para depois, se pedirem.
- Trocar o fluxo das exportações (link → confirmar → baixar): continua como hoje.

## 5. Anti-objetivos (fracasso mesmo funcionando)

- A pessoa digita um usuário inteiro, clica em Salvar, confirma — e o formulário volta vazio.
- A nota de uma rede cai (ou sobe) no dia do deploy sem ninguém ter mexido.
- Uma rede que escolheu exigir o código para exportar passa a exportar só com a senha.
- A rede fica sem nenhum Admin ativo por um clique.
- "Só o código do app" trava a recepção que abriu muitas fichas de cliente (confirmação por volume).
- A janela de confirmação entra em laço com a tela de confirmação.

## 6. Restrições

Multi-tenant (`rede_id`; o item e as regras são por rede; nenhuma rede enxerga a configuração de
outra). CSP com nonce e sem `on*=`. SweetAlert 9.7.1 (`result.value`). Tudo em pt-BR. Postgres 18 e
query builder. Chave publicada de item nunca muda (`dois_fatores_exportar` fica). Migrations com
`down()`. Repositório público: nada de segredo, valor de cookie, e-mail real. Régua de testes
(`.claude/rules/testes-por-feature.md`): isolamento, 403, uma recusa por teste, clique real no JS.

## 7. Decisões já tomadas pelo dono do projeto

- Por padrão o sistema não pede nada; ao ligar a configuração, pede.
- Exceções sempre ligadas: trocar o e-mail no Meu Perfil, as confirmações por suspeita do anti-robô,
  aprovar um computador.
- Partes que o Admin escolhe: Exportações, Contas de Admin, Gestão de usuários, Perfis de acesso.
- Método escolhido pelo Admin: "senha ou código" ou "só o código do app". As regras do código valem
  (bloqueio, código já usado, recuperação).
- Validade do código: 15 min, 30 min ou 1 h. A senha vale 5 min, fixo (incentivo ao 2FA).
- Pedir só ao salvar, nunca ao abrir.
- O Admin pode deixar tudo desligado e correr o risco.
- No deploy, as partes opcionais começam desligadas.
- Trocar a própria senha: só a senha atual.
- Ativar/inativar: interruptor na lista; mexer num Admin segue a parte "Contas de Admin".
- Nota: o item ligado vale 20 pontos; ninguém muda de nota no deploy.
- "Um código a cada arquivo" só com "só o código"; suspeita aceita senha mesmo com "só o código";
  a trava do último Admin vale também na exclusão; novos códigos e desligar o 2FA passam a pedir o
  código do app.
- **Inativar tira a pessoa das listas de profissionais** da Agenda e das Vendas (novos agendamentos e
  vendas); reativar devolve.
- **Agendamentos futuros da pessoa inativada:** o sistema avisa quantos são e inativa mesmo assim;
  eles continuam lá para remarcar.
- **Inativo continua ocupando assento** do plano (o assento só se libera ao excluir).
- O desenvolvimento começa já, em cima do PR #60 (a aprovação de computador é uma das exceções).

## 8. Desenho

### 8.1 Quem pede o quê (a regra inteira)

| Ação | Item desligado | Item ligado |
|---|---|---|
| Trocar o e-mail (Meu Perfil) | pede (regra padrão) | pede (regra padrão) |
| Suspeita: risco alto / volume | pede (regra padrão) | pede (regra padrão) |
| Aprovar computador | pede (regra padrão) | pede, **com o método do item** |
| Parte marcada | — | pede, com o método e a validade do item |
| Parte desmarcada | — | não pede |
| Abrir qualquer tela | não pede | não pede |

**Regra padrão:** quem tem 2FA confirma com o código do app (ou de recuperação), quem não tem, com a
senha; o código vale 15 min e a senha 5 min.

### 8.2 O item nas Configurações

- **Nome:** "Confirmação de identidade". **Chave:** continua `dois_fatores_exportar`. **Peso:** 20.
  **Ativo** = interruptor ligado. Desligado entra em "O que falta" como os outros.
- **Ligado**, o cartão mostra quatro escolhas:
  1. **Partes** (caixinhas): Exportações, Contas de Admin, Gestão de usuários, Perfis de acesso.
     Pelo menos uma marcada (recusa clara se desmarcar a última).
  2. **Como confirmar:** "Senha ou código do app" | "Só o código do app".
  3. **Validade do código:** 15 min | 30 min | 1 h. Texto: "Quanto mais tempo, mais cômodo — e mais
     tempo para alguém usar um computador que ficou aberto." A senha vale sempre 5 min.
  4. **Exportações:** "Uma confirmação vale pelo tempo escolhido" | "Um código a cada arquivo".
     "Um código a cada arquivo" só aparece habilitado com "Só o código do app" e Exportações marcada;
     ao trocar para "Senha ou código", volta para a primeira opção (aviso na janela).
- **Ao ligar pela primeira vez:** Exportações e Contas de Admin marcadas, "Senha ou código", 15 min,
  "uma confirmação vale pelo tempo". Desligar **guarda** as escolhas; religar as recupera.
- Cada mudança (interruptor, partes, método, validade, modo) pede **o código do app** no próprio
  PATCH, como todo item (ADR-0030); linha própria na trilha; aviso por e-mail aos outros Admins.
- As mudanças valem **na próxima ação**: ninguém é derrubado. Ex.: passou para "só o código" — quem
  confirmou com senha há 2 min é perguntado de novo na próxima ação de parte marcada.
- O catálogo hoje só tem **um** grupo de opções por item; este precisa de quatro (uma delas de
  caixinhas). A forma (interface nova, item com sub-escolhas) fica com o builder, sem quebrar os
  outros itens.

### 8.3 Método e validade

- A janela continua na sessão, com `CHAVE_CONFIRMADA_POR`. A validade passa a depender de **como**
  foi confirmada: senha = 5 min; código/recuperação = validade do item (ligado) ou 15 min (desligado).
- "Só o código do app": nas partes marcadas e na aprovação de computador, só vale janela aberta por
  segundo fator. Quem não tem 2FA vê a explicação e o botão para configurar no Meu Perfil (o mesmo
  papel da tela `seguranca.exportacao-exige-2fa` de hoje).
- "Senha ou código": vale qualquer janela válida.
- Trocar o e-mail e a suspeita **sempre** aceitam a senha de quem não tem 2FA, mesmo com "só o código".
- Quem confirmou com a senha vê, na janela e na tela de confirmação: "Com o código do celular, você
  fica liberado por N minutos." + botão "Configurar no Meu Perfil".
- `CONFIRMACAO_IDENTIDADE_MINUTOS` deixa de ser lido (a validade vem da rede); a decisão de
  removê-lo ou mantê-lo como padrão do item desligado é do builder, documentada.

### 8.4 Onde e como se pede: ao salvar, por cima do formulário

- Nas partes **Gestão de usuários**, **Contas de Admin** e **Perfis de acesso**, a confirmação sai
  das rotas de abrir (`create`, `edit`) e fica só nas de gravar (`store`, `update`, `destroy`,
  interruptor, `reativar`, `redefinir-2fa`).
- Ao clicar em Salvar/Excluir/no interruptor sem janela válida, abre uma **janela sobre a página**
  (mesmo visual da janela das Configurações: 6 caixas centralizadas, ou campo de senha quando o método
  permite e a pessoa não tem 2FA). Código certo → a ação original segue sozinha, com tudo o que foi
  digitado. Erro → "Restam N" na própria janela; 5º erro → bloqueio (ADR-0031). Cancelar → nada
  acontece, formulário intacto.
- Como a página sabe que precisa confirmar (perguntar antes, ou tentar e receber 423 com os dados) é
  do builder. Exigência: o servidor continua sendo a barreira (sem janela válida a gravação é recusada),
  e sem JavaScript a pessoa cai no fluxo de hoje (tela + repetir), nunca num erro cru.
- **Exportações** e **aprovar computador** mantêm o fluxo de hoje (link/botão → tela → volta e
  baixa / volta e repete): não há formulário a perder.
- **Trocar o e-mail** mantém o fluxo de hoje (o dono gostou).

### 8.5 As partes, exatamente

- **Contas de Admin** (alvo com o perfil de sistema Admin, `ehAdminDoSistema`/`PerfilAcesso::ADMIN`):
  criar usuário com perfil Admin; editar um Admin; dar o perfil Admin a alguém; tirar o perfil Admin de
  alguém; inativar, reativar ou excluir um Admin. (2FA de Admin continua só pelo suporte.)
- **Gestão de usuários** (alvo que não é Admin): criar, editar, excluir, inativar, reativar (inclusive
  conta suspensa pelo anti-robô) e redefinir o 2FA.
- **Perfis de acesso:** criar, editar e excluir perfis.
- **Exportações:** `contas.exportar`, `contas.exportacoes.baixar`, `auditoria.exportar`,
  `auditoria.pdf`.
- Uma ação que toca duas partes (ex.: editar alguém e dar o perfil Admin) pede se **qualquer** delas
  estiver marcada, com a regra mais forte entre elas.
- Vale para **quem age**, seja Admin ou um perfil com permissão de gerir usuários.

### 8.6 As três exceções sempre ligadas

1. **Trocar o e-mail no Meu Perfil** (`perfil.atualizar`, `:email`): regra padrão, fluxo de hoje.
2. **Suspeita do anti-robô** (Admin com sessão de risco alto; volume acima do limite suave): regra
   padrão, sempre aceitando senha de quem não tem 2FA.
3. **Aprovar um computador** (PR #60): sempre pede; com o item ligado, segue o método e a validade do
   item; desligado, a regra padrão.

`CONFIRMACAO_IDENTIDADE_MODO=desligado` (chave do ambiente), como hoje, desliga só as confirmações
**por rota**: as exceções 1 e 3 (trocar o e-mail e aprovar computador, inclusive com o item ligado).
**Não** desliga a suspeita (exceção 2, regida pelos modos do GuardaBot, `GUARDA_BOT_AREA_LOGADA_MODO`
e `_VOLUME_MODO`, como hoje) nem as partes que a rede marcou no item (política da rede, como o 2FA
para exportar no ADR-0030).

### 8.7 Meu Perfil e 2FA

- **Trocar a senha:** sem `confirmar.identidade`; pede só a senha atual. Senha atual errada **conta**
  no bloqueio de 5 (como na troca obrigatória, `OrigemDoBloqueio::TrocaDeSenha` ou origem nova).
- **Novos códigos de recuperação:** pede o código do app (não a senha).
- **Desligar o 2FA:** pede o código do app ou um código de recuperação (não a senha). A regra "a rede
  exige 2FA → não desliga" continua.
- **Ligar o 2FA:** continua pedindo senha + código (a senha encerra as outras sessões).
- Erros de código nessas telas contam no mesmo bloqueio de 5.

### 8.8 Ativar e inativar pela lista

- Interruptor em cada linha da lista de usuários (só para quem pode editar aquele usuário, pela
  `UsuarioPolicy`). Sem recarregar a página; com a confirmação da seção 8.4 quando a parte pedir.
- **Inativar:** a pessoa sai na próxima ação e, ao entrar, vê "Sua conta está desativada." Não mexe
  em suspensão (o botão "Reativar" da conta suspensa continua na edição).
- **Agenda e Vendas:** inativo some das listas de profissionais (`Usuario::scopeAtendentesDaEmpresa`,
  usado na Agenda, na Venda e em `RegrasDeVinculo`), então não recebe agendamento nem venda nova.
  Agendamentos e vendas já gravados com ele continuam aparecendo e podem ser abertos e remarcados
  (a tela que edita um agendamento antigo não pode quebrar por o profissional ter saído da lista).
- **Agendamentos futuros:** ao inativar, se a pessoa tem agendamentos de hoje em diante ainda não
  concluídos nem cancelados, a confirmação do interruptor diz quantos são ("Ela tem N agendamentos
  marcados a partir de hoje. Eles continuam na agenda para você remarcar.") e inativa mesmo assim.
- **Assento:** o inativo continua contando no plano (`Empresa::contarUsuarios()` não muda); reativar
  não precisa de assento livre.
- **Recusas** (servidor, cada uma com mensagem clara): inativar a si mesmo; inativar o último Admin
  ativo da rede; alvo fora da alçada.
- **A si mesmo:** ninguém se inativa nem se exclui (outro Admin faz). Tirar o próprio perfil Admin só
  é aceito se restar outro Admin ativo (a trava da seção 8.9 cobre o resto).
- Trilha: linhas próprias "inativou" / "reativou" com o alvo. Inativar um Admin avisa os outros
  Admins por e-mail.
- A lista deixa claro o estado (o selo atual) e o interruptor tem rótulo acessível
  ("Ativo"/"Inativo", leitor de tela).

### 8.9 A trava do último Admin

Nenhuma ação deixa a rede sem Admin **ativo e não excluído**: inativar, excluir ou tirar o perfil Admin
do último. Vale no interruptor, na exclusão (hoje sem trava) e na edição (rebaixamento). Recusa com
mensagem: "A rede precisa de pelo menos um Admin ativo."

### 8.10 Dia do deploy (migração)

- Colunas novas em `redes` para partes, método e validade (nomes e tipos do builder; fora do
  `$fillable`, como as outras políticas; e no `$atividadeIgnorar` se tiverem linha própria).
- Mapeamento: rede com `exigir_2fa_exportar = true` → item **ligado**, partes = Exportações, método
  "só o código", validade 15 min, modo da exportação como estava. As demais → **desligado** (com os
  padrões de "ao ligar pela primeira vez" guardados).
- A nota de toda rede fica igual (mesmo peso, mesmo "ativo"). Teste da migração confere isso.
- `down()` volta ao desenho de hoje sem perder o `exigir_2fa_exportar` nem o modo.
- **Efeito para quem não tinha o 2FA para exportar** (a maioria): deixa de ser perguntado ao exportar,
  ao mexer em usuários, perfis e contas de Admin. É a decisão do dono; o ADR registra.

### 8.11 Auditoria e avisos

- Linhas próprias para: ligar/desligar o item, mudar partes, método, validade e modo da exportação
  (com o antes/depois em propriedades legíveis), inativar/reativar usuário. As frases antigas
  (`RedePassouAExigirDoisFatoresParaExportar`, `ModoDaExportacaoAlterado`...) continuam narradas.
- Confirmações seguem registrando como hoje (`IdentidadeConfirmada`/`IdentidadeRecusada`).
- Aviso por e-mail aos outros Admins em toda mudança do item (como os outros itens) e ao inativar um
  Admin.

## 9. Testes e validação

- **Regra (8.1):** para cada ação da tabela, item desligado e ligado; parte marcada e desmarcada;
  método senha × só código; pessoa com e sem 2FA.
- **Validade:** senha expira em 5 min; código em 15/30/60 conforme o item; mudança do item vale na
  próxima ação.
- **Recusas:** última parte desmarcada; "um código a cada arquivo" sem "só o código"; inativar a si
  mesmo; último Admin (interruptor, exclusão, rebaixamento); alçada; não-Admin mexendo nas
  Configurações (403).
- **Isolamento:** a configuração da rede A não afeta a rede B; o interruptor não alcança usuário de
  outra rede.
- **Exceções:** e-mail, suspeita (com "só o código" aceita senha), aprovar computador.
- **Meu Perfil:** troca de senha sem confirmação, senha atual errada conta no bloqueio; novos códigos e
  desligar 2FA por código.
- **Migração:** mapeamento, nota igual antes/depois, `down()`.
- **Clique real** (Chrome, um perfil por pessoa): salvar um usuário com a parte ligada → janela →
  código → salvo com os dados digitados; cancelar mantém o formulário; interruptor
  inativar/reativar; "só o código" sem 2FA leva ao Meu Perfil; as quatro escolhas do item nas
  Configurações; erro de código mostra "Restam N".

## 10. Documentação

ADR-0038 (altera 0028, 0030, 0031), `.claude/rules/modulos/seguranca.md`,
`.claude/rules/javascript-telas.md` (a janela de confirmação ao salvar), CLAUDE.md (bullet da
confirmação de identidade e do item), `bin/sync-devkit.sh`.

## 11. Deixado para quem implementa

Nomes de colunas, enums, rotas e classes; a forma de o catálogo suportar várias escolhas num item; como
a página descobre que precisa confirmar (perguntar antes ou tratar o 423); se o interruptor da lista é
um formulário por linha ou AJAX; o texto final das frases da trilha e dos e-mails (no tom dos
existentes); a disposição visual do cartão nas Configurações (seguindo o padrão Duralux e a tela atual).

## 12. Decisões do autor da spec (a conferir pelo dono)

- Ao ligar pela primeira vez: Exportações + Contas de Admin marcadas, "senha ou código", 15 min.
- Desligar guarda as escolhas; religar as recupera.
- Pelo menos uma parte marcada com o item ligado.
- Reativar conta suspensa entra em "Gestão de usuários" (opcional), não nas exceções.
- Ação que toca duas partes: pede se qualquer uma estiver marcada.
- A chave do ambiente desliga as exceções, mas não a escolha da rede.
- Inativar um Admin avisa os outros Admins por e-mail.
- A trava do último Admin também barra o rebaixamento pela edição.
- Ninguém exclui a si mesmo (simetria com o interruptor); tirar o próprio Admin só com outro Admin
  ativo na rede.
- A chave do ambiente desliga só as confirmações por rota (e-mail e computador), não a suspeita.
