<?php

declare(strict_types=1);

namespace App\Modules\Usuario\Models;

use App\Modules\Arquivo\Contracts\PossuiArquivos;
use App\Modules\Auth\Mail\{RecuperacaoSenhaMailable, VerificacaoEmailMailable};
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Traits\{RedeTrait, RegistraAtividade, ResolveIdNumericoNaRota, TemArquivos};
use Illuminate\Auth\MustVerifyEmail as VerificaEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\{Builder, Collection, SoftDeletes};
use Illuminate\Database\Eloquent\Relations\{BelongsTo, BelongsToMany};
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\{Carbon, Collection as ColecaoSimples};
use Illuminate\Support\Facades\{Log, Mail, URL};
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property int $rede_id
 * @property int|null $empresa_id
 * @property string $nome
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string|null $two_factor_secret
 * @property array<int, string>|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property int|null $two_factor_ultimo_passo
 * @property string $password
 * @property Carbon|null $senha_alterada_em
 * @property bool $ativo
 * @property Carbon|null $suspenso_em
 * @property string|null $motivo_suspensao
 * @property Carbon|null $bloqueado_ate
 * @property bool $atende
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Collection<int, Empresa> $empresas
 * @property-read Empresa|null $empresa
 * @property-read Rede|null $rede
 */
class Usuario extends Authenticatable implements MustVerifyEmail, PossuiArquivos
{
    use HasRoles, Notifiable, RedeTrait, SoftDeletes, TemArquivos, VerificaEmail;
    use RegistraAtividade;
    use ResolveIdNumericoNaRota;

    protected $table = 'usuarios';

    protected $fillable = [
        'rede_id',
        'empresa_id',
        'nome',
        'email',
        'password',
        'ativo',
        'atende',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * Fora da trilha de alteracoes: confirmar o e-mail ja e o acesso "Confirmou o e-mail", e
     * trocar o e-mail ja aparece como mudanca do e-mail (zerar a confirmacao e consequencia).
     * A suspensao, a reativacao e o bloqueio ja tem linha propria no log `acessos`
     * (SuspensaoDeConta, BloqueioDeConta): as colunas tecnicas no diff so duplicariam a historia.
     *
     * @var list<string>
     */
    // `ativo`: inativar e reativar tem linha propria (InativouUsuario/AtivouUsuario, ADR-0038).
    protected array $atividadeIgnorar = ['email_verified_at', 'suspenso_em', 'motivo_suspensao', 'bloqueado_ate', 'senha_alterada_em', 'ativo'];

    /**
     * Toda senha gravada marca `senha_alterada_em` — cadastro, Meu Perfil, redefinicao por e-mail,
     * edicao pelo Admin e a troca obrigatoria passam por aqui, sem que cada caminho precise lembrar.
     * E a referencia do prazo da troca periodica e do pedido de troca do Admin. Fica fora da trilha:
     * a troca ja tem linha propria no log `acessos`. Refazer o hash da mesma senha nao conta (ver
     * `semMarcarTrocaDeSenha` e o `ProvedorDeUsuarios`).
     */
    protected static function booted(): void
    {
        static::saving(function (self $usuario): void {
            if ($usuario->isDirty('password') && ! self::$refazendoHash) {
                $usuario->senha_alterada_em = now();
            }
        });
    }

    /** Ligado so enquanto o hash da MESMA senha e refeito (login com custo novo, logoutOtherDevices). */
    private static bool $refazendoHash = false;

    /**
     * Roda `$gravar` sem marcar `senha_alterada_em`: para regravar o hash de uma senha que nao mudou.
     *
     * @template T
     *
     * @param  callable(): T  $gravar
     * @return T
     */
    public static function semMarcarTrocaDeSenha(callable $gravar): mixed
    {
        $anterior = self::$refazendoHash;
        self::$refazendoHash = true;

        try {
            return $gravar();
        } finally {
            self::$refazendoHash = $anterior;
        }
    }

    /** Suspensa pela resposta ao GuardaBot (ver SuspensaoDeConta); `ativo` e outra coisa. */
    public function estaSuspenso(): bool
    {
        return $this->suspenso_em !== null;
    }

    /** Bloqueada por erros no codigo (ver BloqueioDeConta) ate `bloqueado_ate`; vence sozinha. */
    public function estaBloqueado(): bool
    {
        return $this->bloqueado_ate !== null && $this->bloqueado_ate->isFuture();
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'senha_alterada_em' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_ultimo_passo' => 'integer',
            'suspenso_em' => 'datetime',
            'bloqueado_ate' => 'datetime',
            'ativo' => 'boolean',
            'atende' => 'boolean',
        ];
    }

    /**
     * Envia o email de recuperacao de senha usando a Mailable customizada
     * (Markdown + branding "Meu Negocio") ao inves da notification default
     * do Laravel.
     */
    public function sendPasswordResetNotification($token): void
    {
        Mail::to($this->email)->send(new RecuperacaoSenhaMailable($token, $this->email));
    }

    /**
     * Mesmo motivo do reset: Mailable com branding em vez da notification default.
     * Sincrono — em producao a fila e `sync` de qualquer forma (ADR-0016).
     */
    public function sendEmailVerificationNotification(): void
    {
        $url = URL::temporarySignedRoute(
            'verificacao.verificar',
            now()->addMinutes(60),
            ['id' => $this->getKey(), 'hash' => sha1($this->getEmailForVerification())],
        );

        Mail::to($this->email)->send(new VerificacaoEmailMailable($url, $this->nome));
    }

    /**
     * Troca de e-mail derruba a verificacao e reenvia o link: o endereco novo
     * nunca foi provado. Chamado depois do save (Perfil e edicao pelo Admin).
     */
    public function revalidarEmailSeAlterado(): void
    {
        if (! $this->wasChanged('email')) {
            return;
        }

        $this->forceFill(['email_verified_at' => null])->save();
        $this->enviarVerificacaoSemFalhar();
    }

    /**
     * Envia o link sem deixar uma falha do provedor derrubar o fluxo que o chamou
     * (registro, criacao de usuario). O usuario reenvia pela tela de confirmacao.
     */
    public function enviarVerificacaoSemFalhar(): void
    {
        try {
            $this->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            Log::error('Falha ao enviar o link de verificacao de e-mail', [
                'usuario_id' => $this->getKey(),
                'exception' => $e::class,
                'mensagem' => $e->getMessage(),
            ]);
        }
    }

    // ██████╗ ███████╗██╗      █████╗ ████████╗██╗ ██████╗ ███╗   ██╗███████╗
    // ██╔══██╗██╔════╝██║     ██╔══██╗╚══██╔══╝██║██╔═══██╗████╗  ██║██╔════╝
    // ██████╔╝█████╗  ██║     ███████║   ██║   ██║██║   ██║██╔██╗ ██║███████╗
    // ██╔══██╗██╔══╝  ██║     ██╔══██║   ██║   ██║██║   ██║██║╚██╗██║╚════██║
    // ██║  ██║███████╗███████╗██║  ██║   ██║   ██║╚██████╔╝██║ ╚████║███████║
    // ╚═╝  ╚═╝╚══════╝╚══════╝╚═╝  ╚═╝   ╚═╝   ╚═╝ ╚═════╝ ╚═╝  ╚═══╝╚══════╝

    /**
     * Empresas que este usuario pode acessar (N:N via pivot empresa_usuario).
     *
     * Para Admin, esta relacao normalmente nao e usada para autorizacao
     * (Admin acessa tudo via EmpresaTrait + hasRole('Admin')); para nao-admin
     * e a fonte de verdade do conjunto de empresas acessiveis.
     */
    public function empresas(): BelongsToMany
    {
        return $this->belongsToMany(Empresa::class, 'empresa_usuario')->withTimestamps();
    }

    /**
     * Empresa default do usuario (preferencia ao logar). Mantida por compat —
     * o universo real de acesso vem do pivot `empresas()`. Esta relacao continua
     * existindo para forms e dashboards que mostram a empresa "principal".
     */
    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    // ███████╗ ██████╗ ██████╗ ██████╗ ███████╗███████╗
    // ██╔════╝██╔════╝██╔═══██╗██╔══██╗██╔════╝██╔════╝
    // ███████╗██║     ██║   ██║██████╔╝█████╗  ███████╗
    // ╚════██║██║     ██║   ██║██╔═══╝ ██╔══╝  ╚════██║
    // ███████║╚██████╗╚██████╔╝██║     ███████╗███████║
    // ╚══════╝ ╚═════╝ ╚═════╝ ╚═╝     ╚══════╝╚══════╝

    /**
     * Atendentes que podem operar numa empresa especifica.
     *
     * Inclui: usuarios com `atende=true` cuja pivot `empresa_usuario` contem
     * a empresa OU usuarios com Role 'Admin' (acesso a toda a rede).
     */
    public function scopeAtendentesDaEmpresa(Builder $query, int $empresaId, bool $incluirInativos = false): Builder
    {
        // Inativo (ADR-0038) sai das listas para agendamento e venda NOVOS; as telas que mostram o
        // que ja existe (calendario, filtro de vendas) pedem `incluirInativos`.
        return $query->where('atende', true)
            ->when(! $incluirInativos, fn (Builder $q) => $q->where('ativo', true))
            ->where(function (Builder $q) use ($empresaId) {
                $q->whereHas('empresas', fn (Builder $qq) => $qq->where('empresas.id', $empresaId))
                    ->orWhereHas('roles', fn (Builder $qq) => $qq->whereNull('roles.rede_id')->where('roles.name', PerfilAcesso::ADMIN));
            });
    }

    /**
     * Atendentes da empresa em contexto ou, sem ela, os da rede que atendem. Inativo (ADR-0038) so
     * com `incluirInativos` — para mostrar o que ja existe (calendario, filtro de vendas), nunca para
     * escolher num atendimento novo.
     */
    public function scopeAtendentesDoContexto(Builder $query, ?int $empresaId, bool $incluirInativos = false): Builder
    {
        if ($empresaId) {
            return $this->scopeAtendentesDaEmpresa($query, $empresaId, $incluirInativos);
        }

        return $query->where('atende', true)
            ->when(! $incluirInativos, fn (Builder $q) => $q->where('ativo', true));
    }

    /** Nome para listas que mostram tambem quem saiu: "Ana (inativo)". */
    public function nomeNaLista(): string
    {
        return $this->ativo ? (string) $this->nome : $this->nome.' (inativo)';
    }

    /**
     * Quem tem o Admin de SISTEMA (perfil sem rede, ADR-0025) — mesma definicao do
     * `atendentesDaEmpresa`. Um perfil de rede com o mesmo nome (gravado por fora do model)
     * nunca conta.
     */
    public function scopeAdminsDoSistema(Builder $query): Builder
    {
        return $query->whereHas('roles', fn (Builder $perfil) => $perfil->whereNull('roles.rede_id')->where('roles.name', PerfilAcesso::ADMIN));
    }

    // ███╗   ███╗███████╗████████╗██╗  ██╗ ██████╗ ██████╗ ███████╗
    // ████╗ ████║██╔════╝╚══██╔══╝██║  ██║██╔═══██╗██╔══██╗██╔════╝
    // ██╔████╔██║█████╗     ██║   ███████║██║   ██║██║  ██║███████╗
    // ██║╚██╔╝██║██╔══╝     ██║   ██╔══██║██║   ██║██║  ██║╚════██║
    // ██║ ╚═╝ ██║███████╗   ██║   ██║  ██║╚██████╔╝██████╔╝███████║
    // ╚═╝     ╚═╝╚══════╝   ╚═╝   ╚═╝  ╚═╝ ╚═════╝ ╚═════╝ ╚══════╝

    /**
     * Verifica se este usuario pode acessar uma determinada empresa.
     *
     * Admin acessa tudo dentro da rede; demais usuarios so acessam empresas
     * presentes na pivot empresa_usuario. Usado em Policies para autorizar
     * operacoes sobre entidades transacionais (Agendamento, Venda, Caixa,
     * Pagamento, Despesa).
     */
    /** 2FA so vale depois de confirmado com um codigo do app (ADR-0022). */
    public function temDoisFatoresAtivo(): bool
    {
        // Atributo cru: so conferir presenca, sem descriptografar o segredo a cada linha da listagem.
        return ($this->attributes['two_factor_secret'] ?? null) !== null && $this->two_factor_confirmed_at !== null;
    }

    /** A rede exige o 2FA e esta pessoa ainda nao o ativou: so alcanca o Meu Perfil (`exigir.2fa`). */
    public function precisaConfigurarDoisFatores(): bool
    {
        return (bool) $this->rede?->exigir_2fa && ! $this->temDoisFatoresAtivo();
    }

    /**
     * As unidades que esta pessoa acessa: a rede toda para o Admin; senao, as do pivot. Quem edita
     * usuarios so da ou tira acesso a estas (`SalvarUsuarioRequest`, `UsuarioService`).
     *
     * @return ColecaoSimples<int, Empresa>
     */
    public function unidadesAcessiveis(): ColecaoSimples
    {
        return Empresa::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('rede_id', $this->rede_id)
            ->when(! $this->hasRole(PerfilAcesso::ADMIN), fn (Builder $q) => $q->whereIn('id', $this->empresas()->select('empresas.id')))
            ->orderBy('nome')->get(['id', 'nome'])->toBase();
    }

    /**
     * As unidades desta pessoa que `$quem` nao acessa: ele nao as ve no formulario, e editar o cadastro
     * nao pode tira-las em silencio.
     *
     * @return ColecaoSimples<int, Empresa>
     */
    public function unidadesForaDoAlcanceDe(self $quem): ColecaoSimples
    {
        return Empresa::withoutGlobalScopes()->whereNull('deleted_at')
            ->whereIn('id', $this->empresas()->select('empresas.id'))
            ->whereNotIn('id', $quem->unidadesAcessiveis()->pluck('id'))
            ->orderBy('nome')->get(['id', 'nome'])->toBase();
    }

    public function podeAcessarEmpresa(?int $empresaId): bool
    {
        if ($empresaId === null) {
            return false;
        }

        if ($this->hasRole('Admin')) {
            return true;
        }

        return $this->empresas()->where('empresas.id', $empresaId)->exists();
    }

    /**
     * Tem o Admin de SISTEMA (perfil sem rede)? Ao contrario do `hasRole('Admin')`, que
     * compara so o nome, um perfil de rede homonimo nao passa. Usado onde o engano custa
     * caro: quem nunca e suspenso e quem recebe os avisos de seguranca.
     */
    public function ehAdminDoSistema(): bool
    {
        return $this->roles->contains(
            fn (mixed $perfil): bool => $perfil instanceof PerfilAcesso
                && $perfil->rede_id === null
                && $perfil->name === PerfilAcesso::ADMIN,
        );
    }

    /**
     * Quanto de desconto esta pessoa da sem pedir a ninguem, em % (spec 2026-12-22, secao 9).
     * `null` = sem limite (Admin de sistema). Com mais de um perfil, vale o maior.
     */
    public function limiteDeDesconto(): ?float
    {
        if ($this->ehAdminDoSistema()) {
            return null;
        }

        return (float) ($this->roles->max(fn (mixed $perfil): float => (float) ($perfil->limite_desconto ?? 0)) ?? 0.0);
    }

    /**
     * Ate quanto esta pessoa aprova do desconto que os outros pedem, em % (spec 2026-12-22, secao
     * 9). `null` = sem teto (Admin de sistema); `0.0` = nao aprova nada. So contam os perfis que
     * TEM `desconto.aprovar`: o limite de um perfil que so vende nao aumenta o teto.
     */
    public function tetoDeAprovacaoDeDesconto(): ?float
    {
        if ($this->ehAdminDoSistema()) {
            return null;
        }

        return (float) ($this->roles
            ->filter(fn (mixed $perfil): bool => $perfil instanceof PerfilAcesso && $perfil->aprovaDesconto())
            ->max(fn (mixed $perfil): float => (float) $perfil->limite_desconto) ?? 0.0);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function colecoesArquivo(): array
    {
        return [
            'avatar' => [
                'mimes' => ['jpg', 'jpeg', 'png', 'webp'],
                'max_kb' => 2048,
                'unica' => true,
                'thumb' => true,
            ],
        ];
    }
}
