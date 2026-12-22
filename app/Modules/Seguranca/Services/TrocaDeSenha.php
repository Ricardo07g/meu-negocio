<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Services;

use App\Modules\Seguranca\Enums\{MotivoTrocaDeSenha, QuandoTrocarSenha};
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * A regra da troca de senha (spec 2026-12-21, 8.2): quem precisa criar uma senha nova, quando a
 * faixa avisa antes e quantos ja trocaram depois de um pedido do Admin.
 *
 * - Pedido do Admin: precisa trocar quem tem a senha de ANTES do pedido (`senha_alterada_em` nula
 *   ou anterior a `troca_senha_pedida_em`), a partir de `troca_senha_vale_a_partir`.
 * - Periodica: com o item ligado, a senha vence em max(ultima troca, `troca_senha_desde`) + dias.
 *   Ligar ou mudar o periodo regrava o `desde`: ninguem e barrado pela propria mudanca.
 *
 * So le e grava estado; trilha e avisos ficam com quem chama. Datas comparadas em PHP (sem SQL de
 * data: o mesmo codigo roda em SQLite e Postgres).
 */
class TrocaDeSenha
{
    /** A faixa de aviso aparece quando faltam ate estes dias para a senha vencer. */
    public const DIAS_DE_AVISO = 7;

    /** Quantos nomes o cartao de progresso lista; o resto vira "e mais N". */
    public const MAX_NOMES = 10;

    public function motivo(Usuario $usuario): ?MotivoTrocaDeSenha
    {
        $rede = $usuario->rede;

        if ($rede === null) {
            return null;
        }

        $vale = $rede->troca_senha_vale_a_partir;
        if ($this->temSenhaDeAntesDoPedido($rede, $usuario) && $vale !== null && ! now()->lt($vale)) {
            return MotivoTrocaDeSenha::PedidoDoAdmin;
        }

        $vence = $this->venceEm($usuario);

        return $vence !== null && ! now()->lt($vence) ? MotivoTrocaDeSenha::Periodica : null;
    }

    /** Quando a senha vence pela troca periodica (null com o item desligado). */
    public function venceEm(Usuario $usuario): ?CarbonImmutable
    {
        $rede = $usuario->rede;

        if ($rede === null || ! $rede->troca_senha_periodica) {
            return null;
        }

        $referencias = array_filter([$usuario->senha_alterada_em, $rede->troca_senha_desde]);
        // Item ligado sem `desde` (dado anterior a regra): o prazo comeca agora, nunca no passado.
        $base = $referencias === [] ? CarbonImmutable::now() : CarbonImmutable::instance(max($referencias));

        return $base->addDays(max(1, (int) $rede->troca_senha_dias));
    }

    /**
     * O texto da faixa no topo do sistema, ou null. So antes de a troca ser exigida: um pedido
     * agendado que a pessoa ainda nao cumpriu, ou a senha a ate 7 dias de vencer.
     */
    public function aviso(Usuario $usuario): ?string
    {
        $rede = $usuario->rede;

        if ($rede === null || $this->motivo($usuario) !== null) {
            return null;
        }

        $vale = $rede->troca_senha_vale_a_partir;
        if ($vale !== null && $this->temSenhaDeAntesDoPedido($rede, $usuario)) {
            return sprintf(
                'O administrador pediu que toda a equipe crie uma senha nova. A partir de %s, o sistema vai pedir a senha nova assim que você entrar.',
                CarbonImmutable::instance($vale)->setTimezone($this->fuso())->format('d/m'),
            );
        }

        $vence = $this->venceEm($usuario);
        if ($vence === null) {
            return null;
        }

        $dias = (int) ceil(now()->diffInSeconds($vence) / 86_400);
        if ($dias > self::DIAS_DE_AVISO) {
            return null;
        }

        return sprintf(
            'Sua senha vence em %d %s. Depois disso, o sistema vai pedir uma senha nova assim que você entrar.',
            $dias,
            $dias === 1 ? 'dia' : 'dias',
        );
    }

    /** A tela de troca so abre para quem precisa trocar ou ja foi avisado. */
    public function podeTrocar(Usuario $usuario): bool
    {
        return $this->motivo($usuario) !== null || $this->aviso($usuario) !== null;
    }

    /**
     * Grava o pedido a toda a equipe e devolve quando ele passa a valer: agora, ou a meia-noite de
     * amanha no fuso da auditoria (o app roda em UTC). Pedir de novo substitui o pedido anterior.
     */
    public function pedir(Rede $rede, QuandoTrocarSenha $quando): CarbonImmutable
    {
        $agora = CarbonImmutable::now();
        $vale = $quando === QuandoTrocarSenha::Agora
            ? $agora
            : $agora->setTimezone($this->fuso())->addDay()->startOfDay()->utc();

        // Fora do $fillable da Rede de proposito, como as outras politicas de seguranca.
        $rede->forceFill(['troca_senha_pedida_em' => $agora, 'troca_senha_vale_a_partir' => $vale])->save();

        return $vale;
    }

    /** Pessoas ativas da rede: as que um pedido de troca alcanca. */
    public function totalDaEquipe(Rede $rede): int
    {
        return $this->equipe($rede)->count();
    }

    /**
     * O andamento do ultimo pedido: pessoas ativas da rede, quantas ja trocaram e quem falta (ate
     * 10 nomes, em ordem alfabetica). Null sem pedido. A rede e filtrada explicitamente (vale fora
     * de uma requisicao).
     *
     * @return array{pedida_em: CarbonImmutable, vale_a_partir: CarbonImmutable, trocaram: int, total: int, faltam: list<string>, mais: int}|null
     */
    public function progresso(Rede $rede): ?array
    {
        $pedida = $rede->troca_senha_pedida_em;
        $vale = $rede->troca_senha_vale_a_partir;

        if ($pedida === null || $vale === null) {
            return null;
        }

        $equipe = fn (): Builder => $this->equipe($rede);

        $faltando = fn (): Builder => $equipe()->where(
            fn (Builder $q) => $q->whereNull('senha_alterada_em')->orWhere('senha_alterada_em', '<', $pedida),
        );

        $total = $equipe()->count();
        $faltam = $faltando()->count();

        /** @var list<string> $nomes */
        $nomes = $faltando()->orderBy('nome')->limit(self::MAX_NOMES)->pluck('nome')->map(fn (mixed $n): string => (string) $n)->values()->all();

        return [
            'pedida_em' => CarbonImmutable::instance($pedida),
            'vale_a_partir' => CarbonImmutable::instance($vale),
            'trocaram' => $total - $faltam,
            'total' => $total,
            'faltam' => $nomes,
            'mais' => max(0, $faltam - self::MAX_NOMES),
        ];
    }

    /**
     * Rede filtrada explicitamente (vale fora de uma requisicao, sem usuario logado). So o escopo
     * `rede` sai; o do SoftDeletes continua e deixa os excluidos de fora.
     *
     * @return Builder<Usuario>
     */
    private function equipe(Rede $rede): Builder
    {
        return Usuario::withoutGlobalScope('rede')
            ->where('usuarios.rede_id', $rede->getKey())
            ->where('ativo', true);
    }

    private function temSenhaDeAntesDoPedido(Rede $rede, Usuario $usuario): bool
    {
        $pedida = $rede->troca_senha_pedida_em;

        if ($pedida === null) {
            return false;
        }

        $alterada = $usuario->senha_alterada_em;

        return $alterada === null || $alterada->lt($pedida);
    }

    private function fuso(): string
    {
        return (string) config('auditoria.fuso', 'America/Sao_Paulo');
    }
}
