<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\Descritor;
use App\Modules\Cliente\Models\Cliente as Modelo;

final class Cliente extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'o cliente';
    }

    public function campoNome(): string
    {
        return 'nome';
    }

    public function campos(): array
    {
        return [
            'nome' => 'o nome',
            'telefone' => 'o telefone',
            'telefone_whatsapp' => 'o WhatsApp',
            'email' => 'o e-mail',
            'data_nascimento' => 'a data de nascimento',
            'cpf' => 'o CPF',
            'sexo' => 'o sexo',
            'cep' => 'o CEP',
            'estado' => 'o estado',
            'cidade' => 'a cidade',
            'bairro' => 'o bairro',
            'logradouro' => 'o logradouro',
            'numero' => 'o número',
            'complemento' => 'o complemento',
            'observacoes' => 'as observações',
        ];
    }

    public function peso(): int
    {
        return 50;
    }

    public function verboDaCriacao(): string
    {
        return 'cadastrou';
    }
}
