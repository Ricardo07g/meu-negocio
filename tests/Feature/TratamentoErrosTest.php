<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\NegocioException;
use App\Traits\TratamentoErros;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PDOException;
use Tests\TestCase;

/**
 * tratarErro devolvia TODO o input com withInput(): senha e codigo iam parar no
 * payload da sessao (tabela `sessions`) so para repreencher um campo.
 */
class TratamentoErrosTest extends TestCase
{
    /** A mensagem do banco repete os valores gravados (nome, telefone, motivo): o log fica so com o comando. */
    public function test_erro_de_banco_vai_ao_log_sem_os_valores(): void
    {
        Log::spy();
        $doBanco = new PDOException('SQLSTATE[22001]: value too long DETAIL: Failing row contains (Maria Souza, 11999990000)');
        $doBanco->errorInfo = ['22001', 7, 'value too long'];
        $erro = new QueryException('pgsql', 'insert into "clientes" ("nome") values (?)', ['Maria Souza'], $doBanco);
        $controller = new class
        {
            use TratamentoErros;

            public function falhar(\Throwable $e): mixed
            {
                return $this->tratarErro($e, 'Erro ao criar cliente');
            }
        };

        $controller->falhar($erro);

        Log::shouldHaveReceived('error')->once()->withArgs(function (string $contexto, array $dados): bool {
            $tudo = (string) json_encode($dados);

            return $contexto === 'Erro ao criar cliente'
                && ! str_contains($tudo, 'Maria') && ! str_contains($tudo, '11999990000')
                && str_contains($dados['mensagem'], '22001') && str_contains($dados['mensagem'], 'insert into "clientes" ("nome") values (?)');
        });
    }

    public function test_segredos_nao_voltam_no_input_e_o_resto_volta(): void
    {
        $request = Request::create('/qualquer', 'POST', [
            'nome' => 'Maria',
            'codigo' => 'SKU-123',
            'password' => 'segredo-1',
            'password_confirmation' => 'segredo-1',
            'senha_atual' => 'segredo-2',
        ]);
        $request->setLaravelSession($this->app['session.store']);
        $this->app->instance('request', $request);

        $controller = new class
        {
            use TratamentoErros;

            public function falhar(): mixed
            {
                return $this->tratarErro(new NegocioException('recusado'), 'teste');
            }
        };

        $controller->falhar();

        $devolvido = $this->app['session.store']->get('_old_input');
        $this->assertSame('Maria', $devolvido['nome'] ?? null);
        // `codigo` e o SKU do form de Produto: precisa voltar (regressao da 1a versao).
        $this->assertSame('SKU-123', $devolvido['codigo'] ?? null);
        $this->assertArrayNotHasKey('password', $devolvido);
        $this->assertArrayNotHasKey('password_confirmation', $devolvido);
        $this->assertArrayNotHasKey('senha_atual', $devolvido);
    }
}
