# Confirmação de identidade escolhida pela rede — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Por padrão o sistema deixa de pedir "Confirme que é você" (salvo três exceções); o Admin liga
o item "Confirmação de identidade" e escolhe partes, método e validade; usuários ganham o interruptor
ativo/inativo com a trava do último Admin.

**Architecture:** Uma política por rede (`PoliticaDeConfirmacao`) lida pelo middleware
`confirmar.identidade`, que passa a receber a **parte** da ação como parâmetro. O item das
Configurações ganha "ajustes" (vários grupos de opções) por uma interface nova do catálogo. A página
pergunta ao servidor se precisa confirmar antes de enviar o formulário e, se precisa, abre a janela
do código por cima (sem perder o que foi digitado); o servidor continua sendo a barreira.

**Tech Stack:** Laravel 13 / PHP 8.3, Postgres 18, Blade + Bootstrap (Duralux), SweetAlert 9.7.1,
Vite, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-22-confirmacao-de-identidade-design.md`

**Base:** a branch `feat/confirmacao-de-identidade` parte do PR #60 (`feat/computador-autorizado`):
a aprovação de computador é uma das exceções. O PR desta branch aponta para ela até o #60 entrar.

**Como rodar** (worktree sem contêiner próprio; o 8081 é do PR #60):
`bash /private/tmp/claude-501/s/646872775431/scratchpad/testar-confirmacao.sh php artisan test --filter=<X>`
(Pint e PHPStan pelo mesmo script; `npm run build` no host, dentro do worktree.)

## Global Constraints

- Chave publicada do item **não muda**: `dois_fatores_exportar`. Peso 20; "ativo" = item ligado.
- Validades do código: **15, 30, 60** min (padrão 15). Senha: **5 min**, fixo.
- Partes: `exportacoes`, `contas_admin`, `usuarios`, `perfis`. Ao ligar pela 1ª vez: exportacoes +
  contas_admin marcadas, método `senha_ou_codigo`, 15 min, exportação `janela`.
- Migração: rede com `exigir_2fa_exportar = true` → ligada, só `exportacoes`, `so_codigo`, 15 min, modo
  mantido; as demais → desligadas com os padrões acima. Nota de nenhuma rede muda.
- Exceções sempre ligadas: trocar o e-mail (Meu Perfil), suspeita do GuardaBot (risco/volume),
  aprovar computador. `CONFIRMACAO_IDENTIDADE_MODO=desligado` desliga só e-mail e computador.
- E-mail e suspeita **sempre** aceitam senha de quem não tem 2FA.
- Mensagem do último Admin: "A rede precisa de pelo menos um Admin ativo."
- Inativo: sai das listas de profissionais (Agenda/Venda); agendamentos futuros ficam (aviso com a
  contagem); **continua ocupando assento**.
- Repositório público, pt-BR, CSP com nonce (sem `on*=`), SweetAlert 9.7.1 (`result.value`),
  colunas de política fora do `$fillable` e no `$atividadeIgnorar` da Rede.

## Review Focus

1. **Janela vence entre a pergunta e o envio** (página aberta há muito tempo): o servidor recusa e a
   pessoa cai no fluxo de hoje (tela + repetir), nunca num erro cru — teste em `ConfirmacaoPorParteTest`.
2. **Dois Admins se inativam ao mesmo tempo** sobrando só eles: a trava do último Admin trava as
   linhas dos Admins da rede (`lockForUpdate`) — teste sequencial em `AtivarUsuarioTest`.
3. **Editar um agendamento antigo de quem foi inativado:** a validação do profissional aceita o atual
   do agendamento — teste em `AtendenteInativoNaAgendaTest`.
4. **Excluir com "tem certeza?" + código:** a pergunta vem primeiro, depois o código; cancelar
   qualquer uma não envia — clique real (Task 7).
5. **"Só o código" e quem não tem 2FA** numa parte marcada: tela/JSON que leva ao Meu Perfil, sem laço
   com a tela de confirmação — teste em `ConfirmacaoPorParteTest`.

---

### Task 1: Dados e política da rede

**Files:**
- Create: `app/Modules/Tenant/Migrations/2026_12_23_100001_confirmacao_de_identidade_na_rede.php`
- Create: `app/Modules/Seguranca/Enums/ParteDaConfirmacao.php`, `app/Modules/Seguranca/Enums/MetodoDeConfirmacao.php`
- Create: `app/Modules/Seguranca/Services/PoliticaDeConfirmacao.php`
- Modify: `app/Modules/Tenant/Models/Rede.php` (casts, `$atividadeIgnorar`), `app/Modules/Seguranca/Services/ConfirmacaoDeIdentidade.php` (`valida`, `validaPorSegundoFator`)
- Test: `tests/Feature/Seguranca/PoliticaDeConfirmacaoTest.php`, `tests/Feature/Seguranca/ConfirmacaoDeIdentidadeMigracaoTest.php`, `tests/Concerns/LigaConfirmacao.php`

**Interfaces:**
- Produces: colunas `redes.confirmacao_ligada` (renomeia `exigir_2fa_exportar`),
  `redes.confirmacao_exportacao_modo` (renomeia `exigir_2fa_exportar_modo`), `confirmacao_exportacoes`
  (bool, default true), `confirmacao_contas_admin` (true), `confirmacao_usuarios` (false),
  `confirmacao_perfis` (false), `confirmacao_metodo` (string 20, default `senha_ou_codigo`),
  `confirmacao_minutos` (smallint, default 15).
- Produces: `enum ParteDaConfirmacao: string { Exportacoes='exportacoes'; ContasDeAdmin='contas_admin'; GestaoDeUsuarios='usuarios'; PerfisDeAcesso='perfis'; rotulo(): string; coluna(): string }`
- Produces: `enum MetodoDeConfirmacao: string { SenhaOuCodigo='senha_ou_codigo'; SoCodigo='so_codigo'; rotulo(): string }`
- Produces: `PoliticaDeConfirmacao` — `ligada(Rede): bool`; `exige(Rede, ParteDaConfirmacao ...$partes): bool`
  (ligada e alguma parte marcada); `metodo(Rede): MetodoDeConfirmacao` (desligada → SenhaOuCodigo);
  `minutosDoCodigo(Rede): int` (desligada → 15); `partesDaAcao(Request, ParteDaConfirmacao $declarada): list<ParteDaConfirmacao>`
  (para `GestaoDeUsuarios`: alvo `usuario` da rota que é Admin → `[ContasDeAdmin]`; `papel` enviado
  que é o nome reservado do Admin → acrescenta `ContasDeAdmin`); consts `MINUTOS_DA_SENHA = 5`,
  `VALIDADES = [15, 30, 60]`.
- Produces: trait de teste `LigaConfirmacao::ligarConfirmacao(Rede $rede, array $partes = [todas], MetodoDeConfirmacao $metodo = SenhaOuCodigo, int $minutos = 15): void`.

- [ ] **Step 1: testes que falham** — `PoliticaDeConfirmacaoTest`: `test_desligada_nao_exige_nenhuma_parte`;
  `test_ligada_exige_so_as_partes_marcadas`; `test_metodo_e_minutos_da_rede_desligada_sao_os_padroes`;
  `test_editar_admin_e_parte_contas_de_admin`; `test_dar_o_perfil_admin_soma_contas_de_admin`;
  `test_senha_vale_5_minutos_e_codigo_a_validade_da_rede` (30 min: confirmar por código, viajar 29 min
  válida, 31 min inválida; senha: 4 válida, 6 inválida); `test_isolamento_a_politica_e_da_rede_de_quem_age`.
  `ConfirmacaoDeIdentidadeMigracaoTest`: `test_rede_que_exigia_2fa_para_exportar_fica_ligada_so_com_exportacoes_e_so_codigo`;
  `test_rede_sem_a_exigencia_fica_desligada_com_os_padroes`; `test_nota_de_toda_rede_fica_igual`;
  `test_down_volta_as_colunas_antigas` (molde: `ComputadorAutorizadoMigracoesTest`).
- [ ] **Step 2:** rodar → FAIL (classe/coluna inexistente).
- [ ] **Step 3:** migration (`renameColumn` + colunas + UPDATE do mapeamento; `down()` inverso), enums,
  política, casts na Rede, `ConfirmacaoDeIdentidade::valida()` com a validade por `CHAVE_CONFIRMADA_POR`
  (senha = 5; código/recuperação = `minutosDoCodigo` da rede do usuário). Atualizar as referências a
  `exigir_2fa_exportar(_modo)` em `app/` (item, barreira, Configurações) para os nomes novos.
- [ ] **Step 4:** rodar os dois testes → PASS; rodar `--filter=Seguranca` e corrigir quem lia as colunas antigas.
- [ ] **Step 5:** commit `feat(seguranca): politica de confirmacao por rede e migracao do 2FA para exportar`.

### Task 2: Middleware por parte, rotas e tela "exige 2FA"

**Files:**
- Modify: `app/Http/Middleware/ConfirmarIdentidade.php`, `app/Http/Middleware/ExigirDoisFatoresParaExportar.php`,
  `app/Modules/Seguranca/Services/ConfirmacaoDeIdentidade.php` (`ehRotaDeDownload`), `app/Http/Middleware/ExigirComputadorAutorizado.php` (`ehDownload` usa o helper),
  `routes/web.php`, controller/view da tela `seguranca.exportacao-exige-2fa` (texto genérico; rota renomeada `seguranca.exige-2fa`)
- Test: `tests/Feature/Seguranca/ConfirmacaoPorParteTest.php`; atualizar `RotasProtegidasTest`, `ConfirmacaoDeIdentidadeTest`, `ExportacaoExigeDoisFatoresTest`, `ExportacaoACadaDownloadTest` e os testes que usavam rota de usuário como "rota crítica" (ligar a parte com `LigaConfirmacao`).

**Interfaces:**
- Consumes: `PoliticaDeConfirmacao` (Task 1).
- Produces: `confirmar.identidade` com parâmetros: partes (`exportacoes|contas_admin|usuarios|perfis`),
  `email`, `voltar` (marcador de download), `computador`. Sem parte = exceção (desligável pelo ambiente);
  `computador` = exceção com o método/validade do item quando ligado; com parte = política da rede
  (ignora o ambiente). "Só o código" + pessoa sem 2FA → página `seguranca.exige-2fa` (JSON: 403
  `{exige_2fa: true, message, perfil_url}`).
- Produces: `ConfirmacaoDeIdentidade::ehRotaDeDownload(Route $rota): bool` (algum `confirmar.identidade:...` com `voltar`).
- Rotas: `usuarios.store/update/destroy`, `usuarios.reativar`, `usuarios.redefinir-2fa` →
  `confirmar.identidade:usuarios` (sem confirmação em `create`/`edit`); `perfis-acesso.store/update/destroy` →
  `confirmar.identidade:perfis`; `contas.exportar` → `exportar.exige.2fa, confirmar.identidade:exportacoes`;
  downloads → `exportar.exige.2fa, confirmar.identidade:exportacoes,voltar`; `perfil.senha` sem
  confirmação; `seguranca.computadores.aprovar` → `confirmar.identidade:computador`.
- `ExigirDoisFatoresParaExportar`: age só se `exige(rede, Exportacoes)` e método `SoCodigo`.

- [ ] **Step 1: testes que falham** (`ConfirmacaoPorParteTest`), um por linha da tabela 8.1 da spec:
  `test_item_desligado_salvar_usuario_nao_pede`; `test_parte_usuarios_marcada_pede_ao_salvar`;
  `test_parte_desmarcada_nao_pede`; `test_abrir_novo_e_editar_nunca_pede`;
  `test_editar_admin_pede_pela_parte_contas_de_admin`; `test_dar_perfil_admin_pede_mesmo_so_com_contas_de_admin`;
  `test_exportacoes_desligada_exporta_sem_pedir`; `test_so_codigo_sem_2fa_leva_a_tela_exige_2fa` (+ JSON 403);
  `test_so_codigo_a_senha_nao_abre_a_janela_da_parte`; `test_trocar_email_sempre_pede_e_aceita_senha`;
  `test_suspeita_com_so_codigo_aceita_senha`; `test_aprovar_computador_segue_o_metodo_do_item`;
  `test_ambiente_desligado_solta_email_e_computador_mas_nao_as_partes`;
  `test_janela_vencida_entre_abrir_e_salvar_cai_na_tela_de_hoje`; `test_isolamento_config_da_rede_a_nao_vale_na_b`;
  `test_trocar_senha_no_perfil_nao_pede_confirmacao`.
- [ ] **Step 2:** rodar → FAIL.
- [ ] **Step 3:** implementar middleware, helper de download, barreira da exportação, rotas, tela genérica.
- [ ] **Step 4:** PASS; atualizar `RotasProtegidasTest` (strings novas) e os testes que dependiam da
  confirmação em rota de usuário; rodar `--filter='Seguranca|Usuario|PerfilAcesso|Auditoria|Conta'` → PASS.
- [ ] **Step 5:** commit `feat(seguranca): confirmacao por parte da acao, escolhida pela rede`.

### Task 3: Item "Confirmação de identidade" com ajustes

**Files:**
- Create: `app/Modules/Seguranca/Configuracoes/ItemComAjustes.php`, `app/Modules/Seguranca/Configuracoes/AjusteDoItem.php`, `app/Modules/Seguranca/Requests/AlterarAjusteRequest.php`
- Rename: `Itens/DoisFatoresParaExportar.php` → `Itens/ConfirmacaoDaRede.php` (deixa de ser `ItemComModos`)
- Modify: `ConfiguracoesDeSeguranca` (`alterarAjuste`), `ConfiguracoesDeSegurancaController` (`alterarAjuste`, dados da view), `routes/web.php`,
  `app/Modules/Seguranca/Views/configuracoes.blade.php`, `resources/js/seguranca-configuracoes.js`,
  `app/Modules/Auditoria/Enums/DescricaoAtividade.php` + `FrasesManuais` (linhas novas), `AppServiceProvider` (catálogo)
- Test: `tests/Feature/Seguranca/ItemConfirmacaoDaRedeTest.php`; reescrever `ModoDaExportacaoTest` no ajuste `exportacao`; atualizar `CatalogoDeSegurancaTest`, `ConfiguracoesDeSegurancaTest`.

**Interfaces:**
- Produces: `interface ItemComAjustes { /** @return list<AjusteDoItem> */ public function ajustes(Rede $rede): array; /** @param string|list<string> $valor */ public function definirAjuste(Rede $rede, string $ajuste, string|array $valor): void; public function confirmacaoDoAjuste(string $ajuste): string; }`
  (`definirAjuste` lança `ValidationException` com a recusa do item).
- Produces: `final readonly class AjusteDoItem { chave, legenda, tipo ('opcoes'|'caixas'), opcoes (array<string,string>), valor (string|list<string>), ajuda (?string), desabilitadas (list<string>) }`.
- Ajustes: `partes` (caixas), `metodo` (opções), `minutos` (`'15'|'30'|'60'`), `exportacao` (`janela|cada_download`; `cada_download` desabilitada sem `so_codigo`+`exportacoes`).
- Produces: `PATCH seguranca/configuracoes/{chave}/ajustes/{ajuste}` (`seguranca.configuracoes.ajuste`, throttle das
  Configurações, `{valor, codigo}`); `ConfiguracoesDeSeguranca::alterarAjuste(Usuario $autor, string $chave, string $ajuste, string|array $valor, string $codigo): array{item: ItemDeSeguranca&ItemComAjustes, mudou: bool}` (mesmas recusas, contador e anti-replay de `alterarModo`).
- Trilha: `DescricaoAtividade::ConfirmacaoDaRedeLigada`, `ConfirmacaoDaRedeDesligada`, `AjusteDaConfirmacaoAlterado` (propriedades legíveis: ajuste, antes, depois). As frases antigas do 2FA para exportar continuam narradas.

- [ ] **Step 1: testes que falham:** `test_ligar_pela_primeira_vez_usa_os_padroes`; `test_desligar_guarda_e_religar_recupera`;
  `test_cada_ajuste_muda_com_o_codigo` (um por ajuste); `test_recusa_desmarcar_a_ultima_parte`;
  `test_recusa_cada_download_sem_so_codigo`; `test_mudar_para_senha_ou_codigo_volta_a_exportacao_para_janela`;
  `test_recusa_ajuste_com_item_desligado`; `test_recusa_valor_fora_da_lista`; `test_nao_admin_recebe_403`;
  `test_codigo_errado_conta_no_bloqueio`; `test_codigo_ja_usado_nao_conta`; `test_cada_mudanca_tem_linha_e_aviso`;
  `test_ajustes_nao_mudam_a_nota`; `test_tela_mostra_os_quatro_ajustes_com_o_item_ligado`; `test_isolamento_ajuste_de_uma_rede_nao_mexe_na_outra`.
- [ ] **Step 2:** FAIL. **Step 3:** implementar (view: um `fieldset[data-ajuste]` por ajuste com `data-url`;
  JS: `ligarAjustes()` reaproveita a janela do código das Configurações; erro devolve o controle ao valor anterior).
- [ ] **Step 4:** PASS + `--filter=Seguranca`. `npm run build`.
- [ ] **Step 5:** commit `feat(seguranca): item Confirmacao de identidade com partes, metodo e validade`.

### Task 4: Confirmar sem sair da página

**Files:**
- Modify: `ConfirmacaoDeIdentidadeController` (JSON em `confirmar`; `situacao`), `routes/web.php`, view da tela de confirmação (incentivo ao 2FA)
- Create: `resources/js/confirmar-identidade.js` (entrada no `vite.config.js`)
- Modify: `public/js/mn-admin.js` (gancho `MN.antesDeEnviar(form)` no fluxo do `data-confirm`), `resources/views/components/acoes-linha.blade.php` (prop `confirmarIdentidade`), `app/Modules/Usuario/Views/_form.blade.php`, `app/Modules/PerfilAcesso/Views/*`, `app/Modules/Usuario/Views/edit.blade.php` (reativar, redefinir 2FA)
- Test: `tests/Feature/Seguranca/ConfirmacaoNaPaginaTest.php`

**Interfaces:**
- Produces: `GET confirmar-identidade/situacao?partes=usuarios,contas_admin` (`identidade.situacao`, throttle 30/min) →
  `{precisa: bool, forma: 'codigo'|'senha'|'configurar_2fa', minutos: int, restantes: int, perfil_url: string}`.
- Produces: `POST identidade.confirmar.enviar` com `Accept: application/json` → 200 `{confirmada: true}` |
  422 `{erro, restantes}` | 401 `{encerrada: true, mensagem}` (estouro) — sem mudar o fluxo de página.
- Produces (JS): `form[data-confirmar-identidade="<partes>"]` (+ `data-confirmar-se-admin` e
  `option[data-perfil-admin]` no formulário de usuário) é interceptado no envio: pergunta a `situacao`;
  se precisa, abre a janela (6 caixas centralizadas de `codigo-verificacao.js`, ou senha), confirma por
  JSON e reenvia o formulário intacto. Cancelar não envia. `MN.confirmarIdentidade(partes): Promise<boolean>`
  para o interruptor da Task 5. Sem JS: fluxo de hoje.
- Incentivo (tela e janela, só quando confirmou/vai confirmar com senha): "Com o código do celular, você fica liberado por N minutos." + botão "Configurar no Meu Perfil".

- [ ] **Step 1: testes que falham:** `test_situacao_diz_se_precisa_e_a_forma` (desligado / parte marcada com 2FA / sem 2FA / só código sem 2FA);
  `test_situacao_exige_login`; `test_confirmar_em_json_abre_a_janela`; `test_confirmar_em_json_erro_traz_restantes`;
  `test_confirmar_em_json_quinto_erro_encerra_com_401`; `test_formularios_levam_a_parte_certa` (novo usuário, editar Admin, perfis, excluir);
  `test_tela_com_senha_mostra_o_incentivo`.
- [ ] **Step 2:** FAIL. **Step 3:** implementar. **Step 4:** PASS + `npm run build`.
- [ ] **Step 5:** commit `feat(seguranca): confirmacao numa janela sobre o formulario`.

### Task 5: Ativar/inativar, trava do último Admin, Agenda

**Files:**
- Modify: `UsuarioController` (`alternarAtivo`, contagem de futuros no `index`), `UsuarioService` (`definirAtivo`, `garantirOutroAdminAtivo`, `agendamentosFuturos`, `excluir`, `atualizar`), `UsuarioPolicy` (exclusão de si), `routes/web.php`,
  `app/Modules/Usuario/Views/index.blade.php` (coluna com o interruptor), `app/Modules/Usuario/Models/Usuario.php` (`scopeAtendentesDaEmpresa` com `ativo`),
  `app/Modules/Venda/Controllers/VendaController.php` (fallback sem empresa), `app/Support/Agenda/RegrasDeVinculo.php` (aceita o profissional atual), `DescricaoAtividade` + `FrasesManuais`, `TipoAviso`
- Create: `resources/js/usuarios-ativo.js` (ou dentro de `confirmar-identidade.js`, se pequeno)
- Test: `tests/Feature/Usuario/AtivarUsuarioTest.php`, `tests/Feature/Agenda/AtendenteInativoNaAgendaTest.php`

**Interfaces:**
- Produces: `PATCH usuarios/{usuario}/ativo` (`usuarios.ativo`, `confirmar.identidade:usuarios`, `{ativo: bool}`) →
  JSON `{ativo, mensagem}`; `UsuarioService::definirAtivo(Usuario $autor, Usuario $alvo, bool $ativo): void`;
  `UsuarioService::garantirOutroAdminAtivo(Usuario $alvo): void` (lança `NegocioException` com a mensagem
  da Global Constraint; trava as linhas dos Admins da rede); `UsuarioService::agendamentosFuturos(Usuario $alvo): int`
  (status Agendado/Confirmado, `inicio >= Relogio::parede()`, todas as empresas da rede).
- Trilha `UsuarioInativado` / `UsuarioReativado`; `TipoAviso::AdminInativado` aos outros Admins.
- `RegrasDeVinculo` aceita, na edição, o `atendente_id` atual mesmo inativo.

- [ ] **Step 1: testes que falham:** `test_inativar_e_reativar_pela_lista`; `test_inativado_sai_na_proxima_acao`;
  `test_recusa_inativar_a_si_mesmo`; `test_recusa_inativar_o_ultimo_admin_ativo`; `test_recusa_excluir_a_si_mesmo`;
  `test_recusa_excluir_o_ultimo_admin`; `test_recusa_tirar_o_admin_do_ultimo_admin`; `test_tirar_o_proprio_admin_com_outro_admin_ativo_e_aceito`;
  `test_fora_da_alcada_recebe_403`; `test_outra_rede_nao_alcanca`; `test_inativar_admin_avisa_os_outros_admins`;
  `test_linhas_na_trilha`; `test_lista_traz_a_contagem_de_agendamentos_futuros`; `test_inativo_continua_ocupando_assento`;
  `test_parte_usuarios_marcada_pede_confirmacao_no_interruptor`.
  `AtendenteInativoNaAgendaTest`: `test_inativo_nao_aparece_para_agendamento_novo`; `test_inativo_nao_aparece_na_venda`;
  `test_agendamento_antigo_do_inativo_abre_e_salva`.
- [ ] **Step 2:** FAIL. **Step 3:** implementar (interruptor `form-switch` com rótulo acessível; desabilitado em si mesmo;
  "Inativar Fulana? Ela tem N agendamentos marcados a partir de hoje. Eles continuam na agenda para você remarcar.";
  depois `MN.confirmarIdentidade('usuarios'|'contas_admin')`; depois o PATCH).
- [ ] **Step 4:** PASS + `--filter='Usuario|Agenda|Venda|Tenant'`. `npm run build`.
- [ ] **Step 5:** commit `feat(usuario): ativar e inativar pela lista com a trava do ultimo Admin`.

### Task 6: Meu Perfil e 2FA

**Files:**
- Modify: `PerfilController::atualizarSenha`, `AtualizarSenhaPerfilRequest` (só formato), `DoisFatoresController` (`regenerarCodigos`, `desativar`), `SenhaDoisFatoresRequest` → `CodigoDoisFatoresRequest` (campo `codigo_2fa`), `app/Modules/Usuario/Views/_dois-fatores.blade.php`
- Test: atualizar `tests/Feature/Usuario/DoisFatoresPerfilTest.php` e o teste da troca de senha do perfil; criar `tests/Feature/Usuario/SenhaDoPerfilTest.php` se não houver.

**Interfaces:**
- Trocar a senha: senha atual errada → `ConfirmacaoDeIdentidade::registrarErroDeCodigo($u, OrigemDoBloqueio::TrocaDeSenha)`; estouro encerra e bloqueia como em `TrocaDeSenhaController`.
- Novos códigos: código do app (`DoisFatoresService::conferirCodigo`). Desligar: código do app ou de recuperação. Erros contam no bloqueio de 5 (`OrigemDoBloqueio::Confirmacao`); código já usado não conta.

- [ ] **Step 1: testes que falham:** `test_trocar_senha_pede_so_a_senha_atual`; `test_senha_atual_errada_conta_no_bloqueio`;
  `test_quinta_senha_errada_bloqueia`; `test_novos_codigos_pedem_o_codigo_do_app`; `test_novos_codigos_recusam_a_senha`;
  `test_desligar_aceita_codigo_de_recuperacao`; `test_desligar_com_a_rede_exigindo_continua_recusado`; `test_codigo_ja_usado_nao_conta`.
- [ ] **Step 2:** FAIL. **Step 3:** implementar. **Step 4:** PASS + `--filter='Usuario|Seguranca'`.
- [ ] **Step 5:** commit `feat(perfil): troca de senha so com a senha atual e 2FA pelo codigo do app`.

### Task 7: Documentação e validação

**Files:** `docs/ADR/0038-confirmacao-de-identidade-escolhida-pela-rede.md` + índice; `.claude/rules/modulos/seguranca.md`,
`.claude/rules/javascript-telas.md` (janela de confirmação ao salvar), `.claude/rules/modulos/usuario.md` (se existir), CLAUDE.md
(bullet da confirmação, item, colunas de `redes`, contagem de testes do CI), `bin/sync-devkit.sh`.

- [ ] **Step 1:** docs + ADR (altera 0028, 0030, 0031).
- [ ] **Step 2:** porta: Pint, PHPStan, suíte inteira (falhas só do `AutomacaoIntegridadeTest`, ambiente), `bin/sync-devkit.sh --check`, `bash bin/conferir-imagem.sh`.
- [ ] **Step 3:** clique real (Chrome headless, um perfil por pessoa, servidor do worktree numa porta própria com banco próprio): os 5 itens do Review Focus + as quatro escolhas nas Configurações + interruptor + Meu Perfil.
- [ ] **Step 4:** commit `docs(seguranca): ADR-0038 e regras da confirmacao escolhida pela rede`; auditoria de tenancy; revisão independente local; PR com base `feat/computador-autorizado`.
