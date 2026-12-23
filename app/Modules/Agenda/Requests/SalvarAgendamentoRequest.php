<?php

declare(strict_types=1);

namespace App\Modules\Agenda\Requests;

use App\Modules\Agenda\Models\Agendamento;
use App\Support\Agenda\RegrasDeVinculo;
use App\Support\ContextoEmpresa;
use Illuminate\Foundation\Http\FormRequest;

class SalvarAgendamentoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can(
            $this->isMethod('post') ? 'agendamento.criar' : 'agendamento.editar'
        );
    }

    public function rules(): array
    {
        $criando = $this->isMethod('post');
        $obrigatorio = $criando ? 'required' : 'nullable';

        // ME-010: empresa_id e obrigatorio na criacao quando ha mais de uma
        // empresa selecionada na sessao; com 1 empresa o EmpresaTrait resolve.
        $empresasAtuais = (array) session('empresas_atuais', []);
        $exigeEmpresa = $criando && count($empresasAtuais) > 1;

        return [
            'empresa_id' => [
                $exigeEmpresa ? 'required' : 'nullable',
                'integer',
                $exigeEmpresa ? 'in:'.implode(',', $empresasAtuais) : 'nullable',
            ],
            'inicio' => [$obrigatorio, 'date'],
            'fim' => ['nullable', 'date', 'after:inicio'],
            'observacoes' => ['nullable', 'string', 'max:1000'],
        ] + RegrasDeVinculo::paraAgendamento(
            (int) $this->user()->rede_id,
            // Na edicao a unidade e a do agendamento (nao muda): com "Todas as empresas" o contexto
            // nao diz qual e, e o atendente cairia na rede inteira.
            $criando ? ContextoEmpresa::resolver() : $this->empresaDoAgendamento(),
            $criando,
            $this->atendenteAtual(),
        );
    }

    private function empresaDoAgendamento(): ?int
    {
        $agendamento = $this->route('agendamento');

        return $agendamento instanceof Agendamento ? (int) $agendamento->empresa_id : ContextoEmpresa::resolver();
    }

    /** Na edicao, quem ja atende o agendamento (vale mesmo inativo — ADR-0038). */
    private function atendenteAtual(): ?int
    {
        $agendamento = $this->route('agendamento');

        return $agendamento instanceof Agendamento ? (int) $agendamento->atendente_id : null;
    }
}
