<?php

declare(strict_types=1);

namespace App\Modules\Usuario\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Gerar novos codigos de recuperacao ou desligar o 2FA pede o codigo do aplicativo (ADR-0038) — a
 * senha nao: quem tem o 2FA prova que tem o celular. Desligar aceita tambem um codigo de
 * recuperacao (`origem=recuperacao`, quem perdeu o celular); gerar codigos novos, nao.
 *
 * So o formato: o codigo e conferido no controller, que separa errado (conta no bloqueio de 5) de
 * ja usado (nao conta). Cada acao tem o proprio error bag — os forms ficam lado a lado.
 */
class CodigoDoisFatoresRequest extends FormRequest
{
    /** @var array<string, string> rota => error bag */
    private const BAGS = [
        'perfil.dois-fatores.codigos' => 'codigos',
        'perfil.dois-fatores.desativar' => 'desativar',
    ];

    protected function prepareForValidation(): void
    {
        $this->errorBag = $this->bag();

        // O codigo de recuperacao chega no mesmo campo; o erro dele vai para o campo proprio.
        if ($this->porRecuperacao()) {
            $this->merge(['codigo_recuperacao' => $this->input('codigo_2fa')]);
        }
    }

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return $this->porRecuperacao()
            ? ['codigo_recuperacao' => ['required', 'string', 'max:64']]
            : ['codigo_2fa' => ['required', 'string', 'max:20']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'codigo_2fa.required' => 'Digite o código de 6 dígitos do aplicativo.',
            'codigo_recuperacao.required' => 'Digite um código de recuperação.',
        ];
    }

    public function bag(): string
    {
        return self::BAGS[$this->route()?->getName()] ?? 'default';
    }

    /** So o desligar aceita o codigo de recuperacao. */
    public function porRecuperacao(): bool
    {
        return $this->route()?->getName() === 'perfil.dois-fatores.desativar'
            && $this->input('origem') === 'recuperacao';
    }

    public function valor(): string
    {
        return trim((string) $this->input('codigo_2fa'));
    }
}
