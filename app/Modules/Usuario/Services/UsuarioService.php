<?php

declare(strict_types=1);

namespace App\Modules\Usuario\Services;

use App\Enums\StatusAgendamento;
use App\Exceptions\NegocioException;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Support\RegistroDeAcessos;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Services\AvisosDeSeguranca;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Actions\CriarUsuarioAction;
use App\Modules\Usuario\DTOs\UsuarioData;
use App\Modules\Usuario\Models\Usuario;
use App\Support\Relogio;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class UsuarioService
{
    public const MSG_ULTIMO_ADMIN = 'A rede precisa de pelo menos um Admin ativo.';

    public const MSG_INATIVAR_A_SI = 'Você não pode inativar a sua própria conta. Peça a outro Admin.';

    public const MSG_EXCLUIR_A_SI = 'Você não pode excluir a sua própria conta. Peça a outro Admin.';

    public function __construct(
        private CriarUsuarioAction $criarUsuario,
        private AvisosDeSeguranca $avisos,
    ) {}

    public function listar(int $perPage = 20): LengthAwarePaginator
    {
        // `roles`: a lista mostra o perfil e decide o interruptor pelo Admin de sistema, linha a linha.
        return Usuario::with(['arquivoPrincipal', 'roles'])->orderBy('nome')->paginate($perPage);
    }

    /**
     * Base da recomendacao de 2FA: usuarios ativos e nao suspensos da rede e quantos deles
     * ainda nao tem o 2FA ativo (segredo ou confirmacao ausentes).
     *
     * @return array{sem: int, total: int}
     */
    public function resumoDoisFatores(): array
    {
        $base = Usuario::where('ativo', true)->whereNull('suspenso_em');

        return [
            'sem' => (clone $base)->where(fn ($q) => $q->whereNull('two_factor_secret')->orWhereNull('two_factor_confirmed_at'))->count(),
            'total' => $base->count(),
        ];
    }

    public function buscar(int $id): Usuario
    {
        return Usuario::findOrFail($id);
    }

    /**
     * Usuario criado pelo Admin tambem confirma o e-mail (ADR-0022). O envio fica
     * aqui, e nao na Action, porque a Action tambem serve o registro e os seeders.
     */
    public function criar(Rede $rede, UsuarioData $data): Usuario
    {
        $usuario = $this->criarUsuario->executar($rede, $data);
        $usuario->enviarVerificacaoSemFalhar();

        // So quem esta logado cria usuario por aqui; o registro publico nao passa por este metodo.
        if (($ator = auth()->user()) instanceof Usuario) {
            $this->avisos->avisarAdminsDaRede((int) $rede->getKey(), TipoAviso::UsuarioCriado, [
                'usuario' => (string) $usuario->nome,
                'link' => route('usuarios.edit', $usuario),
            ], excetoUsuarioId: (int) $ator->getKey());
        }

        return $usuario;
    }

    public function atualizar(Usuario $usuario, UsuarioData $data): Usuario
    {
        // Uma transacao so: a edicao nao fica pela metade, e a trava do ultimo Admin cobre a troca
        // de perfil. Os avisos por e-mail saem depois da resposta (defer), fora dela.
        return DB::transaction(function () use ($usuario, $data): Usuario {
            // Antes de qualquer escrita: perfil invalido nao deixa a edicao pela metade.
            $perfil = $data->papel ? PerfilAcesso::atribuivelNaRede((int) $usuario->rede_id, $data->papel) : null;

            // Tirar o perfil Admin do ultimo Admin ativo deixaria a rede sem quem a administre (ADR-0038).
            // A trava vale ate o fim desta transacao, que inclui o syncRoles: dois rebaixamentos ao
            // mesmo tempo passam um de cada vez, e o segundo ja ve o primeiro gravado.
            if ($perfil !== null && $usuario->ehAdminDoSistema() && $perfil->name !== PerfilAcesso::ADMIN) {
                $this->garantirOutroAdminAtivo($usuario);
            }

            // Ativar/inativar pela edicao segue as regras do interruptor (a si mesmo, ultimo Admin, trilha).
            if ($data->ativo !== null && $data->ativo !== (bool) $usuario->ativo) {
                $autor = auth()->user();
                $this->definirAtivo($autor instanceof Usuario ? $autor : $usuario, $usuario, $data->ativo);
            }

            $emailAntes = $usuario->email;

            $campos = [
                'nome' => $data->nome,
                'email' => $data->email,
            ];

            if ($data->password) {
                $campos['password'] = $data->password;
            }

            if ($data->empresa_id !== null) {
                $campos['empresa_id'] = $data->empresa_id;
            }

            if ($data->atende !== null) {
                $campos['atende'] = $data->atende;
            }

            $usuario->update($campos);
            $emailMudou = $usuario->wasChanged('email');
            $usuario->revalidarEmailSeAlterado();

            if ($data->password) {
                $quem = auth()->user();
                RegistroDeAcessos::senhaAlterada($usuario, $quem instanceof Usuario ? $quem : null);
                $this->avisos->avisarUsuario($usuario, TipoAviso::SenhaAlterada);
            }

            if ($emailMudou) {
                $this->avisos->avisarUsuario($usuario, TipoAviso::EmailAlterado, emailExtra: $emailAntes);
            }

            if ($perfil !== null) {
                $perfilAntes = $this->nomeDoPerfil($usuario);
                $usuario->syncRoles([$perfil]);

                if ($perfilAntes !== $perfil->name) {
                    activity('alteracoes')
                        ->performedOn($usuario)
                        ->causedBy(auth()->user())
                        ->withProperties(['perfil' => ['antes' => $perfilAntes, 'depois' => $perfil->name]])
                        ->log(DescricaoAtividade::AlterouPerfilDoUsuario->value);

                    $this->avisos->avisarAdminsDaRede((int) $usuario->rede_id, TipoAviso::PermissaoAlterada, [
                        'usuario' => (string) $usuario->nome,
                        'link' => route('usuarios.edit', $usuario),
                    ], excetoUsuarioId: auth()->id() ? (int) auth()->id() : null);
                }
            }

            if ($data->empresas !== null) {
                // As unidades que quem edita nao acessa nem aparecem no formulario dele: ficam como estao.
                $autor = auth()->user();
                $fora = $autor instanceof Usuario ? $usuario->unidadesForaDoAlcanceDe($autor)->pluck('id')->all() : [];

                // Pivot empresa_usuario tem rede_id obrigatorio.
                $sync = collect([...$data->empresas, ...$fora])
                    ->mapWithKeys(fn ($id) => [(int) $id => ['rede_id' => $usuario->rede_id]])
                    ->all();
                $usuario->empresas()->sync($sync);

                // Usuario sem empresa default (criado pela tela, que nao tem o campo)
                // ganha a primeira unidade a que tem acesso — senao fica sem unidade
                // para abrir no login.
                if ($usuario->empresa_id === null && ($primeira = collect($data->empresas)->first()) !== null) {
                    $usuario->update(['empresa_id' => (int) $primeira]);
                }
            }

            return $usuario->fresh();
        });
    }

    private function nomeDoPerfil(Usuario $usuario): ?string
    {
        return $usuario->roles()->value('name');
    }

    /**
     * Ninguem se exclui (outro Admin faz) e a rede nunca fica sem um Admin ativo (ADR-0038). O
     * assento so se libera aqui: inativar nao libera.
     *
     * @throws NegocioException a si mesmo ou o ultimo Admin ativo
     */
    public function excluir(Usuario $autor, Usuario $alvo): void
    {
        if ($autor->is($alvo)) {
            throw new NegocioException(self::MSG_EXCLUIR_A_SI);
        }

        DB::transaction(function () use ($alvo): void {
            $this->garantirOutroAdminAtivo($alvo);
            $alvo->delete();
        });
    }

    /**
     * O interruptor da lista (ADR-0038, spec 8.8). Inativar: a pessoa sai na proxima acao (o
     * `verificar.conta` encerra a sessao) e some das listas de profissionais; os agendamentos dela
     * ficam. Linha propria na trilha; inativar um Admin avisa os outros.
     *
     * @throws NegocioException inativar a si mesmo ou o ultimo Admin ativo
     */
    public function definirAtivo(Usuario $autor, Usuario $alvo, bool $ativo): void
    {
        if ((bool) $alvo->ativo === $ativo) {
            return;
        }

        if (! $ativo && $autor->is($alvo)) {
            throw new NegocioException(self::MSG_INATIVAR_A_SI);
        }

        DB::transaction(function () use ($autor, $alvo, $ativo): void {
            if (! $ativo) {
                $this->garantirOutroAdminAtivo($alvo);
            }

            // `ativo` fica fora da trilha generica (Usuario::$atividadeIgnorar): a linha e esta.
            $alvo->forceFill(['ativo' => $ativo])->save();

            activity('alteracoes')
                ->performedOn($alvo)
                ->causedBy($autor)
                ->log(($ativo ? DescricaoAtividade::AtivouUsuario : DescricaoAtividade::InativouUsuario)->value);
        });

        if (! $ativo && $alvo->ehAdminDoSistema()) {
            $this->avisos->avisarAdminsDaRede((int) $alvo->rede_id, TipoAviso::AdminInativado, [
                'usuario' => (string) $alvo->nome,
                'link' => route('usuarios.edit', $alvo),
            ], excetoUsuarioId: (int) $autor->getKey());
        }
    }

    /**
     * A trava do ultimo Admin (spec 8.9): sem outro Admin ativo e nao excluido na rede, recusa.
     * Trava a linha da rede ate o fim da transacao de quem chama (rebaixar, inativar, excluir): duas
     * dessas acoes ao mesmo tempo passam uma de cada vez, e a segunda ja ve a primeira gravada.
     *
     * @throws NegocioException
     */
    public function garantirOutroAdminAtivo(Usuario $alvo): void
    {
        if (! $alvo->ehAdminDoSistema()) {
            return;
        }

        // Trava a linha da rede ANTES de contar. No Postgres (read committed) a consulta que espera
        // uma trava ainda le os perfis de quando comecou: travar as linhas dos Admins na propria
        // contagem deixaria dois rebaixamentos simultaneos passarem. Com a rede travada primeiro, a
        // contagem e uma consulta nova e ja ve o que o outro gravou.
        Rede::query()->whereKey($alvo->rede_id)->lockForUpdate()->first(['id']);

        $admins = Usuario::withoutGlobalScopes()
            ->where('rede_id', $alvo->rede_id)
            ->whereNull('deleted_at')
            ->adminsDoSistema()
            ->get(['id', 'ativo']);

        $outrosAtivos = $admins->filter(fn (Usuario $admin): bool => (bool) $admin->ativo && $admin->id !== $alvo->id);

        if ($outrosAtivos->isEmpty()) {
            throw new NegocioException(self::MSG_ULTIMO_ADMIN);
        }
    }

    /**
     * Agendamentos de hoje em diante, ainda marcados (agendado ou confirmado), de cada pessoa. Com
     * `todaARede` (o Admin) conta todas as unidades; sem, so as que quem pergunta ve (escopo da
     * empresa) — o numero nao revela agenda de unidade alheia.
     *
     * @param  list<int>  $ids
     * @return array<int, int> id do usuario => quantidade
     */
    public function agendamentosFuturosPorUsuario(array $ids, bool $todaARede = false): array
    {
        if ($ids === []) {
            return [];
        }

        return Agendamento::query()
            ->when($todaARede, fn ($q) => $q->withoutGlobalScope('empresa'))
            ->whereIn('atendente_id', $ids)
            ->whereIn('status', [StatusAgendamento::Agendado, StatusAgendamento::Confirmado])
            // "A partir de hoje": o atendimento de mais cedo, ainda marcado, tambem fica para remarcar.
            ->where('inicio', '>=', Relogio::hoje().' 00:00:00')
            ->groupBy('atendente_id')
            ->selectRaw('atendente_id, count(*) as total')
            ->pluck('total', 'atendente_id')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }

    public function agendamentosFuturos(Usuario $alvo): int
    {
        return $this->agendamentosFuturosPorUsuario([(int) $alvo->id])[(int) $alvo->id] ?? 0;
    }
}
