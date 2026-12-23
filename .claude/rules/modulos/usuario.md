---
paths:
  - "app/Modules/Usuario/**"
---

# Modulo: Usuario

CRUD de usuarios da rede (admin) + "Meu Perfil" self-service. Usuario e a entidade autenticavel
(`config/auth.php` -> `App\Modules\Usuario\Models\Usuario`, guard `web`).

## Entidades & status
- Model `Usuario` (tabela `usuarios`). Estende `Authenticatable` (NAO BaseModel).
  Traits: `HasRoles` (Spatie), `Notifiable`, `RedeTrait`, `SoftDeletes`.
- **Rede-level apenas**: usa `RedeTrait` (global scope `rede_id`), **NAO** usa `EmpresaTrait`.
  Aplicar EmpresaTrait quebraria `auth()->user()` quando o contexto difere do `empresa_id` default.
- Fillable: `rede_id, empresa_id, nome, email, password, ativo, atende`.
  Casts: `email_verified_at => datetime`, `password => hashed`, `ativo => boolean`, `atende => boolean`. Hidden: `password, remember_token`.
- `ativo` (bool, default true): se false, login bloqueado e o `verificar.conta` derruba a sessao. `atende` (bool, default false): aparece como atendente em Agenda/Venda.
- **Ativar/inativar pela lista (ADR-0038):** `PATCH usuarios/{usuario}/ativo` (`UsuarioController::ativo`, JSON;
  `confirmar.identidade:usuarios`, que vira `contas_admin` com alvo Admin) -> `UsuarioService::definirAtivo`.
  Interruptor `input[data-ativo-usuario]` + `resources/js/usuarios-ativo.js` (pergunta antes de inativar,
  com os agendamentos futuros de `agendamentosFuturosPorUsuario`: rede toda para o Admin, unidades em
  contexto para os outros). `ativo` fica fora da trilha generica: linhas `InativouUsuario`/`AtivouUsuario`;
  inativar Admin avisa os outros (`TipoAviso::AdminInativado`). O assento continua contando.
- **Trava do ultimo Admin:** `garantirOutroAdminAtivo` em inativar, excluir e tirar o perfil Admin
  (`atualizar`, uma transacao so); "A rede precisa de pelo menos um Admin ativo.". Trava a **linha da
  rede** primeiro e conta os Admins numa consulta nova — **nao** troque por `lockForUpdate` nas linhas
  dos Admins: no Postgres (read committed) a contagem que espera a trava le os perfis antigos e dois
  rebaixamentos simultaneos passam.
  Ninguem se inativa (`MSG_INATIVAR_A_SI`) nem se exclui (`MSG_EXCLUIR_A_SI`): `excluir($autor, $alvo)`.

## Camadas-chave
- `UsuarioController` — CRUD admin; `index/create/store/edit/update/destroy` (NAO ha `show` — sempre edicao). `authorize(...)` em cada metodo.
- `PerfilController` — self-service "Meu Perfil": `index`, `atualizar` (nome/email), `atualizarSenha`.
- `UsuarioService` — `listar` (paginate 20, com `roles`), `buscar`, `criar` (delega Action), `atualizar`, `excluir($autor, $alvo)` (soft delete), `definirAtivo`.
- `CriarUsuarioAction` — valida plano (`ValidarPlanoAction->executar($rede, 'usuario')`), cria, atribui o perfil por `PerfilAcesso::atribuivelNaRede($rede->id, $papel)` (nunca `assignRole` com nome solto), sincroniza pivot.
- `UsuarioData` (DTO unico criar/editar): `nome, email, ?password, ?empresa_id, ?papel, ?ativo, ?atende, ?empresas[]`.
- `SalvarUsuarioRequest` (`isMethod('post')` decide criar/editar). `AtualizarPerfilRequest`, `AtualizarSenhaPerfilRequest` (self-service).
- `UsuarioPolicy` — `viewAny/create` por permissao `usuario.*`; `update` **e `delete`** exigem mesma
  `rede_id` + alcance (Admin alcanca toda a rede; nao-admin so quem compartilha empresa).
  **Alcada sobre o Admin:** so um Admin atribui o perfil Admin (`create` recebe o papel escolhido —
  o `store` autoriza `create` com ele; `alterarPapel` na edicao), altera o perfil de um Admin e edita
  ou exclui um Admin. Qualquer grafia de "admin" conta (`PerfilAcesso::nomeReservado`). O form so
  oferece o Admin a quem pode atribui-lo (`atribuirAdmin`).
  **Nao autorize por `$alvo->empresa_id`**: e preferencia de login, costuma ser nulo (a tela nem tem
  o campo) e `podeAcessarEmpresa(null)` devolve false ANTES de checar o papel — era o 403 que batia
  ate no Admin.

## Regras de negocio / gotchas
- **Pivot `empresa_usuario`** (`rede_id, empresa_id, usuario_id`) e a fonte de verdade do conjunto de empresas
  acessiveis (relacao `empresas()`). `empresa_id` na tabela e so a empresa default ao logar (preferencia, NAO barreira de tenancy).
  O form **nao tem** campo de empresa default — `CriarUsuarioAction`/`UsuarioService` preenchem com a
  primeira empresa do pivot (antes nascia nulo, e o usuario ficava sem unidade para abrir no login).
- `SalvarUsuarioRequest`: nao-admin exige `empresas` array com `min:1`; Admin nao precisa de pivot (acessa tudo). `empresa_id` e `empresas.*` validados como pertencentes a propria `rede_id` (sem rede, nenhuma e aceita) e, para quem nao e Admin, as unidades que ele acessa ou que o alvo ja tem.
- Ao sincronizar pivot (Action e Service): o `sync` precisa preencher `rede_id` no pivot — `mapWithKeys(fn($id) => [(int)$id => ['rede_id' => $usuario->rede_id]])`.
- `CriarUsuarioAction`: `atende` default = `($papel === 'Admin')` quando nao informado; `ativo` sempre true na criacao.
- `Service::atualizar`: password so atualiza se informado; `syncRoles([PerfilAcesso::atribuivelNaRede(...)])` so se papel presente (perfil de outra rede e recusado); `empresas` so sincroniza se `!== null`.
- `scopeAtendentesDaEmpresa($empresaId, $incluirInativos = false)` — `atende=true`, `ativo=true` (salvo `incluirInativos`) E (pivot contem a empresa OU Role `Admin`). `scopeAtendentesDoContexto(?$empresaId, $incluirInativos)` e o que Agenda/Venda usam: listas de atendimento NOVO sem inativos; calendario e filtro de vendas com eles (`nomeNaLista()` = "Ana (inativo)"); editar/cobrar mantem o atendente atual (`RegrasDeVinculo::paraAgendamento(..., $atendenteAtual)`).
- `podeAcessarEmpresa(?int)`: null => false; Admin => true; senao checa pivot. Usado por TODAS as Policies.
- Migration original cria `conta_id` (FK `contas`); renomeado para `rede_id`/`redes` por `Tenant/.../2026_03_22_300001_rename_contas_to_redes`. Cria tambem `password_reset_tokens` e `sessions`.
- `sendPasswordResetNotification` sobrescrito para enviar `RecuperacaoSenhaMailable` (branding) em vez da notification default.
- **`MustVerifyEmail`** (ADR-0022): `email_verified_at` fora do `$fillable` (use `markEmailAsVerified()`/`forceFill`). `sendEmailVerificationNotification` envia `VerificacaoEmailMailable`. `UsuarioService::criar` dispara o link (a Action NAO — ela tambem serve registro e seeders). `revalidarEmailSeAlterado()` depois do `update` (Service e `PerfilController`) zera a verificacao e reenvia quando o e-mail muda; o Perfil entao redireciona para `verificacao.aviso`.
- **2FA (ADR-0022)**: colunas `two_factor_secret` (`encrypted`), `two_factor_recovery_codes` (`encrypted:array`), `two_factor_confirmed_at`, `two_factor_ultimo_passo` — todas fora do `$fillable` (o `DoisFatoresService` usa `forceFill`); segredo e codigos em `$hidden`. `temDoisFatoresAtivo()` = segredo + confirmado. `DoisFatoresController` (deste modulo): aba **Seguranca** do Meu Perfil (`perfil.dois-fatores.*`, partial `_dois-fatores`, abre por `?aba=seguranca`; **confirmar** (que liga o 2FA e derruba os outros aparelhos) exige `senha_2fa` via `SenhaDoisFatoresRequest` (o `ConfirmarDoisFatoresRequest` estende e soma o `codigo`); **regenerar e desativar pedem o codigo do app** (`codigo_2fa`, 6 caixas, `CodigoDoisFatoresRequest` — desativar aceita codigo de recuperacao com `origem=recuperacao`, erro em `codigo_recuperacao`; ADR-0038), conferido no controller: errado conta no bloqueio de 5 (origem Confirmacao), ja usado nao conta, rede exigindo recusa antes do codigo. Cada request escolhe o **error bag pela rota** (`confirmar`/`codigos`/`desativar`) — os forms ficam lado a lado e o erro aparece no form certo; cada um com throttle de prefixo proprio). **Trocar a senha** (`perfil.senha`) pede so a senha atual, conferida no `PerfilController` (o erro conta no bloqueio, origem `TrocaDeSenha`) + a acao do Admin `usuarios.redefinir-2fa` (a exigencia de 2FA da rede mora em **Seguranca › Configuracoes** — ADR-0030, `rules/modulos/seguranca.md` —; a listagem so mostra o alerta de recomendacao; `UsuarioPolicy::redefinirDoisFatores` = Admin, mesma rede, nunca a si mesmo e **nunca outro Admin** — esse so o suporte, pelo comando `usuarios:redefinir-2fa`; a edicao de um Admin mostra "fale com o suporte"). **`UsuarioPolicy::alterarPapel`** (checada no `update` quando vem `papel`): recusa quem nao e Admin ao dar ou tirar o perfil Admin; e Admin nao rebaixa outro Admin com 2FA ativo — fecha o contorno rebaixar->redefinir->promover; o `_form` trava o select (`data-papel-travado` + hidden `papel=Admin`).
- `TratamentoErros` nunca devolve segredo no `withInput()` (`camposQueNaoVoltam` = `CamposSecretos::CAMPOS`: password, senha_atual, senha_2fa, codigo_2fa, codigo_recuperacao). **`codigo` volta de proposito**: e o SKU do form de Produto.
- Rotas: `Route::resource('usuarios')->except(['show'])` sob `auth + verificar.rede + verificar.empresa`. **A URI de edicao e `usuarios/{id}/editar`** (resource localizado), nao `/edit`. Perfil: `GET/POST perfil` + `POST perfil/senha` (fora de `verificar.empresa`).

- **Perfil com poder de desconto so o Admin da, troca ou tira** (ADR-0039/0040: limite > 0 ou `desconto.aprovar`). `UsuarioPolicy::create` e
  `alterarPapel` passam por `podeMexerNoDesconto`: quem nao e Admin nao atribui perfil com
  poder sobre desconto nem tira um que o colega ja tem ("Somente um administrador dá ou tira perfil que dá
  ou aprova desconto."). `UsuarioController::papeisAtribuiveis` nao oferece esses perfis (nem o Admin) a
  quem nao e Admin, e o `_form` trava o select com o motivo da Policy (`Gate::inspect`) e manda o perfil
  atual num hidden. `Usuario::limiteDeDesconto()` = maior limite entre os perfis; `null` para o Admin.
  `Usuario::tetoDeAprovacaoDeDesconto()` = maior limite entre os perfis **com** `desconto.aprovar`; `null` = Admin
  (sem teto), `0.0` = nao aprova.
- **Senha e e-mail de quem da ou aprova desconto** (ADR-0040): so o Admin ou a propria pessoa troca
  (`UsuarioPolicy::trocarAcesso`, checada no `update` quando vem senha ou o e-mail muda); o `_form` trava os
  dois campos com `data-acesso-travado`. O resto do cadastro segue em `update`.
- **Unidades**: quem nao e Admin so da ou tira acesso as que ele acessa (`Usuario::unidadesAcessiveis()`;
  `SalvarUsuarioRequest::empresaAlcancada` vale para `empresas.*` e `empresa_id`). As outras do alvo nao
  aparecem como caixa ("Também acessa: X") e o `UsuarioService` as preserva no `sync`
  (`unidadesForaDoAlcanceDe`).

## Veja tambem
- `.claude/rules/multi-tenant-seguranca.md` — RedeTrait, pivot `empresa_usuario`, `podeAcessarEmpresa`, camadas de autorizacao, Policies.
- `.claude/rules/modulos/perfilacesso.md` — perfis de acesso por rede (ADR-0025) e permissoes Spatie (slug `papel.*`).
