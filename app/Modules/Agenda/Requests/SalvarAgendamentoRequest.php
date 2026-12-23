<?php

declare(strict_types=1);

namespace App\Modules\Agenda\Requests;

use App\Modules\Agenda\Models\Agendamento;
use App\Support\Agenda\RegrasDeVinculo;
use App\Support\ContextoEmpresa;
use Carbon\Carbon;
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
            ContextoEmpresa::resolver(),
            $criando,
            $this->atendenteAtual(),
        );
    }

    /**
     * Na edicao, o termino que volta igual ao gravado nao foi escolha da pessoa: o formulario so o
     * devolveu preenchido. Sai antes da validacao, para que mudar o inicio nao esbarre no
     * `after:inicio` do termino antigo e o salvar recalcule pela duracao do servico.
     */
    protected function prepareForValidation(): void
    {
        $agendamento = $this->route('agendamento');
        $fim = $this->input('fim');

        if (! $agendamento instanceof Agendamento || ! is_string($fim) || $fim === '') {
            return;
        }

        try {
            $igual = Carbon::parse($fim)->format('Y-m-d H:i') === $agendamento->fim->format('Y-m-d H:i');
        } catch (\Throwable) {
            return; // texto que nao e data: a regra `date` responde
        }

        if ($igual) {
            $this->merge(['fim' => null]);
        }
    }

    /** Na edicao, quem ja atende o agendamento (vale mesmo inativo — ADR-0038). */
    private function atendenteAtual(): ?int
    {
        $agendamento = $this->route('agendamento');

        return $agendamento instanceof Agendamento ? (int) $agendamento->atendente_id : null;
    }
}
