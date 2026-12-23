# ADR-0025 — Perfis de acesso pertencem à rede

## Status

Aceito — novembro/2026. Estende o modelo de tenancy do ADR-0001 aos perfis de acesso.

Ampliado pelo **ADR-0039** (dezembro/2026): o perfil ganha o limite de desconto (`roles.limite_desconto`,
padrão 0%), que só o Admin define, e só o Admin dá, troca ou tira um perfil com limite acima de zero.
O **ADR-0040** estende a mesma regra à permissão `desconto.aprovar`: só o Admin a concede ou tira de um
perfil, e só ele dá, troca ou tira um perfil que a tenha.

## Contexto

O catálogo de permissões (`permissions`) é fixo e vem de seed. Já os **perfis de acesso** (`roles`)
são cadastro do cliente: cada rede cria os seus em `/perfis-acesso`, com o conjunto de permissões que
faz sentido para o seu negócio.

A tabela `roles` não tinha `rede_id` (`teams => false`). Esta decisão aplica aos perfis a regra "toda
linha de cadastro tem dono" (`RedeTrait`, ADR-0004).

O pacote `spatie/laravel-permission` traz duas particularidades que condicionam o desenho:

- as relações `Permission::roles()` e o cache de permissões do Spatie são **únicos para o processo**:
  o cache guarda "permissão → perfis" sem distinguir rede, então não pode ser montado com um escopo
  de rede ativo;
- resolver perfil **por nome** (`findByName`, `assignRole('X')`, `syncRoles(['X'])`) é o caminho
  padrão do pacote e acontece também fora de uma sessão (seeders, comandos, cron HTTP), onde não existe
  usuário logado para dizer de qual rede é o perfil.

## Decisão

**O perfil de acesso passa a pertencer a uma rede.** `roles.rede_id` (nulo apenas para o perfil de
sistema), com `unique (rede_id, name, guard_name)`.

1. **Model próprio.** `App\Modules\PerfilAcesso\Models\PerfilAcesso` estende o `Role` do Spatie e é
   registrado como o model de role em `config/permission.php`. Um escopo global
   (`PerfilDaRedeScope`) recorta por `rede_id` da rede do usuário logado, no mesmo espírito do
   `RedeTrait`. O código de aplicação não importa `Spatie\Permission\Models\Role`/`Permission`: um
   teste de arquitetura barra o import em `app/`, `database/` e `routes/`.
2. **`Admin` é o único perfil de sistema.** `rede_id` nulo, visível a todas as redes, somente leitura
   pela UI e com nome **reservado** em qualquer grafia (caixa, acento, espaços, caracteres invisíveis —
   `PerfilAcesso::nomeReservado`). Como o sistema decide acesso total por `hasRole('Admin')` —
   comparação pelo nome —, reservar o nome é o que torna essa checagem segura: só existe um perfil
   com ele.
3. **Resolução explícita.** `PerfilAcesso::admin()` devolve o perfil de sistema;
   `PerfilAcesso::daRede($redeId, $nome)` devolve um perfil de uma rede; e
   `PerfilAcesso::atribuivelNaRede($redeId, $nome)` é o que o cadastro de usuário usa — resolve pelo
   model, confere a posse e só então o perfil é atribuído. A atribuição nunca passa o nome solto ao
   Spatie.
4. **Busca por nome sem login só resolve o perfil de sistema.** O ponto único por onde o Spatie
   resolve por nome (`findByParam`) fecha quando não há usuário logado: sem rede para desempatar, só
   o nome `Admin` é resolvido, e só para o perfil de sistema. Qualquer outro nome não é encontrado —
   inclusive um perfil sem rede que tenha sobrado da migração —; o resto passa pelos resolvedores
   explícitos acima.
5. **`Permissao::roles()` sem o escopo de rede.** O cache do Spatie é único (ver Contexto); por isso a
   relação inversa usa um model de permissão (`Permissao`) cujos perfis vêm sem o escopo. O recorte
   por rede acontece onde o perfil é listado ou atribuído, não dentro do cache.
6. **Criação sempre com a rede.** `PerfilAcesso::create` e o Service preenchem `rede_id` da rede do
   usuário (ou a explícita, em seeders); perfil que não é o `Admin` e ficaria sem rede é recusado; a
   rede de um perfil não muda depois de criado; a unicidade do nome é verificada na rede de destino.

### Migração

A migration adiciona `rede_id` e roda `RepartirPerfisPorRede` (só query builder, idempotente, sem
models/escopos/cache):

- `Admin` permanece sem rede;
- cada perfil usado por usuários de **uma** rede passa a pertencer a ela;
- perfil usado por **mais de uma** rede é clonado (com as permissões): cada rede fica com o seu e os
  usuários são reapontados;
- perfil sem nenhum usuário fica sem rede — invisível para todas as redes, e não é apagado; quem
  precisar dele recria o perfil na própria rede.

O `up()` pode rodar de novo se uma execução parar no meio: pula a coluna e os índices que já existem.
O `down()` funde de volta: reunifica os perfis homônimos num só (agrupando no banco, pela collation da
coluna) e reaponta as atribuições, depois remove a coluna e o índice composto.

## Consequências

**Positivas**

- Perfil de acesso segue a mesma regra de dono do resto do cadastro: cada rede enxerga, edita e atribui
  apenas os seus.
- Redes diferentes podem ter perfis com o mesmo nome e permissões diferentes sem conflito.
- `hasRole('Admin')` continua simples e seguro, graças ao nome reservado.
- Os seeders e comandos (sem login) ficam explícitos sobre a rede em que operam.

**Negativas**

- Um model a mais e uma regra a conhecer: quem escreve código novo precisa usar `PerfilAcesso` e os
  resolvedores, não o `Role` do Spatie nem o nome solto (o teste de arquitetura avisa).
- O `Admin` de sistema é uma exceção ao "tudo tem rede": o escopo e as policies precisam tratar o
  `rede_id` nulo.
- A migração clona perfis compartilhados; após ela, ajustes de perfil passam a ser feitos por rede.

**Neutras**

- O catálogo de permissões continua global e vindo de seed.
- O slug `papel.*` das permissões do módulo é mantido.
- Cada usuário continua pertencendo a uma única rede.

## Alternativas consideradas

1. **O recurso `teams` do Spatie** (`teams => true`, `team_foreign_key = rede_id`). Mudaria as chaves
   das tabelas pivot e exigiria `setPermissionsTeamId()` em **todo** contexto de execução: registro
   (ainda deslogado), cron HTTP, seeders, comandos e cerca de cem testes. Custo alto e espalhado, sem
   ganho: cada usuário tem uma rede só, então o "time" do usuário é sempre o dono do perfil — o que o
   `rede_id` na própria tabela já expressa. Descartada.
2. **Manter perfis globais e só prefixar nomes por rede.** Convenção sem garantia estrutural; não
   resolve listagem, edição nem atribuição. Descartada.
3. **Tabela própria de perfis, sem o Spatie.** Reescreveria um pacote maduro (cache, gates, middleware)
   para um ajuste que cabe num model derivado. Descartada.
