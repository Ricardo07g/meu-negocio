<?php

declare(strict_types=1);

namespace App\Traits;

use App\Exceptions\NegocioException;
use App\Support\CamposSecretos;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\{JsonResponse, RedirectResponse};
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

trait TratamentoErros
{
    /**
     * Segredos nunca voltam no withInput(): senha e codigo iriam parar no payload
     * da sessao (tabela `sessions`) so para repreencher um campo que nem usa old().
     * A mesma lista do `dontFlash` da validacao (`App\Support\CamposSecretos`).
     *
     * @return list<string>
     */
    protected static function camposQueNaoVoltam(): array
    {
        return CamposSecretos::CAMPOS;
    }

    protected function tratarErro(\Throwable $e, string $contexto): RedirectResponse|JsonResponse
    {
        // Registro inexistente (ou de outra rede/unidade: o escopo nao o acha) e "pagina nao
        // encontrada" (404), nao "erro inesperado" com log de erro — igual ao id da rota.
        if ($e instanceof ValidationException || $e instanceof AuthorizationException || $e instanceof ModelNotFoundException) {
            throw $e;
        }

        if ($e instanceof NegocioException) {
            Log::warning($contexto, [
                'mensagem' => $e->getMessage(),
                'usuario_id' => auth()->id(),
                'exception' => $e::class,
            ]);
            $mensagem = $e->getMessage();
        } else {
            Log::error($contexto, [
                'mensagem' => $e->getMessage(),
                'usuario_id' => auth()->id(),
                'exception' => $e::class,
                'arquivo' => $e->getFile().':'.$e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            $mensagem = 'Ocorreu um erro inesperado. Tente novamente.';
        }

        if (request()->ajax() || request()->wantsJson()) {
            return response()->json(['erro' => $mensagem], 500);
        }

        return redirect()->back()->withInput(request()->except(self::camposQueNaoVoltam()))->with('erro', $mensagem);
    }
}
