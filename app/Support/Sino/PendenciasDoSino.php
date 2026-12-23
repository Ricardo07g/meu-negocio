<?php

declare(strict_types=1);

namespace App\Support\Sino;

use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Services\ComputadorAutorizado;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\AprovacaoDeDesconto;
use App\Modules\Venda\Services\AprovacoesDeDesconto;
use Illuminate\Support\Collection;

/**
 * O que espera esta pessoa no sino do cabecalho (ADR-0040): pedidos de computador (so o Admin,
 * ADR-0037) e os descontos que ela pode aprovar. Quem nao decide nada nao tem sino.
 *
 * Num navegador ainda nao liberado e nas telas de identidade, nada: a barreira do computador deixa
 * abrir `identidade.*`, e o layout dela nao pode contar os pedidos; ali a consulta de fundo tambem
 * receberia 423 e a pessoa perderia o codigo que esta digitando. Nem para quem ainda tem de configurar
 * o 2FA que a rede exige: o Meu Perfil, onde ela fica presa, usa o mesmo layout.
 */
class PendenciasDoSino
{
    private const ITENS = 5;

    public function __construct(
        private ComputadorAutorizado $computador,
        private AprovacoesDeDesconto $aprovacoes,
    ) {}

    /**
     * @return array{
     *     total: int,
     *     computadores: array{total: int, itens: Collection<int, AutorizacaoDeComputador>}|null,
     *     descontos: array{total: int, itens: Collection<int, AprovacaoDeDesconto>}|null
     * }|null
     */
    public function para(Usuario $usuario): ?array
    {
        if (request()->routeIs('identidade.*') || $usuario->precisaConfigurarDoisFatores() || ! $this->computador->navegadorLiberado($usuario, request())) {
            return null;
        }

        $computadores = $this->computador->sino($usuario);
        $descontos = $this->descontos($usuario);

        if ($computadores === null && $descontos === null) {
            return null;
        }

        return [
            'total' => ($computadores['total'] ?? 0) + ($descontos['total'] ?? 0),
            'computadores' => $computadores,
            'descontos' => $descontos,
        ];
    }

    /** @return array{total: int, itens: Collection<int, AprovacaoDeDesconto>}|null */
    private function descontos(Usuario $usuario): ?array
    {
        if ($usuario->cannot('viewAny', AprovacaoDeDesconto::class)) {
            return null;
        }

        $pendentes = $this->aprovacoes->pendentesPara($usuario);

        return [
            'total' => (clone $pendentes)->count(),
            // O que vence antes, primeiro.
            'itens' => $pendentes->with('solicitante')->oldest('expira_em')->oldest('id')->limit(self::ITENS)->get()->toBase(),
        ];
    }
}
