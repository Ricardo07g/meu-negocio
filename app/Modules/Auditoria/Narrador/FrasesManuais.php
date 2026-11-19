<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador;

use App\Enums\FormatoExportacao;
use App\Modules\Auditoria\DTOs\Mudanca;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Conta\Models\Conta;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Frases dos registros manuais (acessos, 2FA, caixa reaberto, perfis, exportacoes),
 * reconhecidos pela DescricaoAtividade — a mesma constante que quem grava usa. O detalhe
 * vem das propriedades que cada registro guarda.
 */
final class FrasesManuais
{
    /**
     * Registros que a frase cita alem do afetado (para a busca em lote).
     *
     * @return array<class-string<Model>, mixed>
     */
    public function citados(Atividade $atividade): array
    {
        return match (DescricaoAtividade::tryFrom((string) $atividade->description)) {
            DescricaoAtividade::ExportouExtrato, DescricaoAtividade::BaixouExtrato => [Conta::class => $this->propriedades($atividade)['conta_id'] ?? null],
            default => [],
        };
    }

    /** @return array{0: string, 1: list<Mudanca>} [frase, mudancas] */
    public function narrar(DescricaoAtividade $descricao, string $quem, Atividade $atividade, Registro $registro, Referencias $referencias): array
    {
        $p = $this->propriedades($atividade);
        $alvo = $registro->texto('nome') ?? $registro->numero();

        return match ($descricao) {
            DescricaoAtividade::Entrou => $this->entrou($quem, $p),
            DescricaoAtividade::Saiu => ["{$quem} saiu do sistema", []],
            DescricaoAtividade::RedefiniuASenha => ["{$quem} redefiniu a senha", []],
            DescricaoAtividade::ConfirmouOEmail => ["{$quem} confirmou o e-mail", []],
            DescricaoAtividade::SenhaIncorreta => ["Tentativa de entrada com senha incorreta na conta {$this->de($alvo)}", []],
            DescricaoAtividade::ContaInativa => ["Tentativa de entrada na conta desativada {$this->de($alvo)}", []],
            DescricaoAtividade::CodigoIncorreto => ["Tentativa de entrada com código de verificação incorreto na conta {$this->de($alvo)}", []],
            DescricaoAtividade::DoisFatoresAtivado => ["{$quem} ativou a verificação em duas etapas", []],
            DescricaoAtividade::DoisFatoresDesativado => ["{$quem} desativou a verificação em duas etapas", []],
            DescricaoAtividade::DoisFatoresRedefinidoPeloAdministrador => ["{$quem} redefiniu a verificação em duas etapas {$this->de($alvo)}", []],
            DescricaoAtividade::DoisFatoresRedefinidoPeloSuporte => [
                "{$quem} redefiniu a verificação em duas etapas {$this->de($alvo)}",
                $this->so('Motivo', $p['motivo'] ?? null),
            ],
            DescricaoAtividade::CodigoDeRecuperacaoUsado => ["{$quem} entrou com um código de recuperação", []],
            DescricaoAtividade::CodigosDeRecuperacaoRegenerados => ["{$quem} gerou novos códigos de recuperação", []],
            DescricaoAtividade::RedePassouAExigirDoisFatores => ["{$quem} passou a exigir verificação em duas etapas na rede", []],
            DescricaoAtividade::RedeDeixouDeExigirDoisFatores => ["{$quem} deixou de exigir verificação em duas etapas na rede", []],
            DescricaoAtividade::CaixaReaberto => [
                trim("{$quem} reabriu o caixa ".(($data = $registro->texto('data')) !== null ? "de {$data}" : '')),
                $this->so('Motivo', $p['motivo'] ?? null),
            ],
            DescricaoAtividade::CriouPerfilDeAcesso, DescricaoAtividade::ExcluiuPerfilDeAcesso => $this->perfilCriadoOuExcluido($descricao, $quem, $p, $registro),
            DescricaoAtividade::AlterouPerfilDeAcesso => $this->perfilAlterado($quem, $p, $registro),
            DescricaoAtividade::AtribuiuPerfilAoUsuario => [
                "{$quem} criou o usuário '{$alvo}' com o perfil ".($this->texto($p['perfil']['depois'] ?? null) ?? '—'),
                [new Mudanca('Perfil', null, $this->texto($p['perfil']['depois'] ?? null))],
            ],
            DescricaoAtividade::AlterouPerfilDoUsuario => [
                "{$quem} trocou o perfil de '{$alvo}' de ".($this->texto($p['perfil']['antes'] ?? null) ?? '(nenhum)')
                    .' para '.($this->texto($p['perfil']['depois'] ?? null) ?? '(nenhum)'),
                [new Mudanca('Perfil', $this->texto($p['perfil']['antes'] ?? null), $this->texto($p['perfil']['depois'] ?? null))],
            ],
            DescricaoAtividade::ExportouExtrato => $this->extrato('exportou', $quem, $p, $referencias),
            DescricaoAtividade::BaixouExtrato => $this->extrato('baixou', $quem, $p, $referencias),
        };
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{0: string, 1: list<Mudanca>}
     */
    private function entrou(string $quem, array $p): array
    {
        $comDoisFatores = ($p['via'] ?? null) === 'senha+2fa';
        $mudancas = [new Mudanca('Forma de entrada', null, $comDoisFatores ? 'Senha e verificação em duas etapas' : 'Senha')];

        if (array_key_exists('lembrar_me', $p)) {
            $mudancas[] = new Mudanca('Manter conectado', null, $p['lembrar_me'] ? 'Sim' : 'Não');
        }

        return ["{$quem} entrou no sistema".($comDoisFatores ? ' com verificação em duas etapas' : ''), $mudancas];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{0: string, 1: list<Mudanca>}
     */
    private function perfilCriadoOuExcluido(DescricaoAtividade $descricao, string $quem, array $p, Registro $registro): array
    {
        $nome = $this->texto($p['nome'] ?? null) ?? $registro->texto('name') ?? $registro->numero();
        $verbo = $descricao === DescricaoAtividade::CriouPerfilDeAcesso ? 'criou' : 'excluiu';
        $antes = $verbo === 'excluiu';
        $permissoes = $this->texto($p['permissoes'] ?? null);

        $mudancas = [new Mudanca('Nome', $antes ? $nome : null, $antes ? null : $nome)];
        if ($permissoes !== null) {
            $mudancas[] = new Mudanca('Permissões', $antes ? $permissoes : null, $antes ? null : $permissoes);
        }

        return ["{$quem} {$verbo} o perfil de acesso '{$nome}'", $mudancas];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{0: string, 1: list<Mudanca>}
     */
    private function perfilAlterado(string $quem, array $p, Registro $registro): array
    {
        $nome = is_array($p['nome'] ?? null) ? $p['nome'] : null;
        $atual = $this->texto($nome['depois'] ?? null) ?? $registro->texto('name') ?? $registro->numero();

        return ["{$quem} alterou o perfil de acesso '{$atual}'", array_values(array_filter([
            $nome !== null ? new Mudanca('Nome', $this->texto($nome['antes'] ?? null), $this->texto($nome['depois'] ?? null)) : null,
            ...$this->so('Permissões adicionadas', $p['permissoes_adicionadas'] ?? null),
            ...$this->so('Permissões removidas', $p['permissoes_removidas'] ?? null),
        ]))];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{0: string, 1: list<Mudanca>}
     */
    private function extrato(string $verbo, string $quem, array $p, Referencias $referencias): array
    {
        $contaId = is_numeric($p['conta_id'] ?? null) ? (int) $p['conta_id'] : null;
        $conta = $contaId !== null ? ($referencias->nome(Conta::class, $contaId) ?? "#{$contaId}") : null;
        $de = $this->texto($p['periodo_inicio'] ?? null);
        $ate = $this->texto($p['periodo_fim'] ?? null);
        $periodo = $de !== null && $ate !== null ? "{$de} a {$ate}" : null;
        $formato = FormatoExportacao::tryFrom((string) ($p['formato'] ?? ''))?->label() ?? $this->texto($p['formato'] ?? null);

        $frase = "{$quem} {$verbo} o extrato"
            .($conta !== null ? " da conta '{$conta}'" : '')
            .($periodo !== null ? " de {$periodo}" : '')
            .($formato !== null ? " em {$formato}" : '');

        return [$frase, array_values(array_filter([
            $conta !== null ? new Mudanca('Conta', null, $conta) : null,
            $periodo !== null ? new Mudanca('Período', null, $periodo) : null,
            $formato !== null ? new Mudanca('Formato', null, $formato) : null,
        ]))];
    }

    /** "de Joana", ou "#12" sem o "de" quando o nome nao e da rede. */
    private function de(string $alvo): string
    {
        return str_starts_with($alvo, '#') ? $alvo : "de {$alvo}";
    }

    /** @return list<Mudanca> uma linha so, quando o valor existe */
    private function so(string $campo, mixed $valor): array
    {
        $texto = $this->texto($valor);

        return $texto !== null ? [new Mudanca($campo, null, $texto)] : [];
    }

    private function texto(mixed $valor): ?string
    {
        if (is_array($valor)) {
            $valor = implode(', ', array_filter($valor, 'is_scalar'));
        }

        return is_scalar($valor) && (string) $valor !== '' ? (string) $valor : null;
    }

    /** @return array<string, mixed> */
    private function propriedades(Atividade $atividade): array
    {
        return $atividade->properties instanceof Collection ? $atividade->properties->all() : [];
    }
}
