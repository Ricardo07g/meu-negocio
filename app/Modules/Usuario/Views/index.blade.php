@extends('layouts.app')

@section('titulo', 'Usuários - Meu Negócio')
@section('titulo-pagina', 'Usuários')
@section('breadcrumb')
    <li class="breadcrumb-item active">Usuários</li>
@endsection

@section('content')
    @include('partials.aviso-limite-plano', [
        'recurso' => 'usuários',
        'atual' => $limite['atual'],
        'maximo' => $limite['maximo'],
        'atingido' => $limite['atingido'],
        'rotaCriar' => route('usuarios.create'),
        'labelBotao' => 'Novo Usuário',
        'permissaoBlade' => 'usuario.criar',
    ])

    {{-- Recomendacao de 2FA (ADR-0022): so o Admin ve; a configuracao mora em Seguranca > Configuracoes --}}
    @isset($resumoDoisFatores)
        @if(auth()->user()->rede->exigir_2fa)
            <div class="alert alert-success d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
                <span class="fs-13"><i class="feather-shield me-2" aria-hidden="true"></i>A verificação em duas etapas é <strong>obrigatória</strong> na sua rede. Quem ainda não configurou é levado a configurar no próximo acesso.</span>
                <a href="{{ route('seguranca.configuracoes') }}" class="btn btn-sm btn-light"><i class="feather-shield me-1" aria-hidden="true"></i>Configurar</a>
            </div>
        @else
            <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
                @if($resumoDoisFatores['sem'] === 0)
                    <span class="fs-13"><i class="feather-shield me-2" aria-hidden="true"></i><strong>Recomendação:</strong> exija a verificação em duas etapas de toda a equipe. Hoje todos já configuraram, e exigir garante o mesmo para quem entrar depois.</span>
                @else
                    <span class="fs-13"><i class="feather-shield me-2" aria-hidden="true"></i><strong>Recomendação:</strong> exija a verificação em duas etapas de toda a equipe. Hoje cada pessoa decide se usa, e {{ $resumoDoisFatores['sem'] }} de {{ $resumoDoisFatores['total'] }} ainda não configuraram.</span>
                @endif
                <a href="{{ route('seguranca.configuracoes') }}" class="btn btn-sm btn-primary"><i class="feather-shield me-1" aria-hidden="true"></i>Configurar</a>
            </div>
        @endif
    @endisset

    {{-- Card with table --}}
    <div class="card stretch stretch-full">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover tabela-empilha mb-0">
                    {{-- Toda acao da linha depende de permissao: sem nenhuma, a coluna "Ações" some. --}}
                    @php $podeAgir = auth()->user()->canAny(['usuario.editar', 'usuario.excluir']); @endphp
                    <thead>
                        <tr>
                            <th style="width:56px"></th>
                            <th>Nome</th>
                            <th>Email</th>
                            <th>Status</th>
                            <th>Perfil de Acesso</th>
                            <th>2FA</th>
                            @if($podeAgir)<th class="text-end">Ações</th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($usuarios as $usuario)
                        <tr>
                            <td><x-thumb :url="$usuario->imagem_thumb_url" :nome="$usuario->nome" /></td>
                            <td data-label="Nome">{{ $usuario->nome }}</td>
                            <td data-label="Email">{{ $usuario->email }}</td>
                            <td data-label="Status">
                                @if($usuario->estaSuspenso())
                                    <span class="badge bg-soft-danger text-danger">Suspenso</span>
                                @elseif($usuario->ativo)
                                    <span class="badge bg-soft-success text-success">Ativo</span>
                                @else
                                    <span class="badge bg-soft-secondary text-secondary">Inativo</span>
                                @endif
                            </td>
                            <td data-label="Perfil de Acesso">{{ $usuario->getRoleNames()->first() ?? '-' }}</td>
                            <td data-label="2FA">
                                @if($usuario->temDoisFatoresAtivo())
                                    <span class="badge bg-soft-success text-success">Ativo</span>
                                @else
                                    <span class="badge bg-soft-secondary text-secondary">Desligado</span>
                                @endif
                            </td>
                            @if($podeAgir)
                            <td>
                                <x-acoes-linha :editar="route('usuarios.edit', $usuario)"
                                               permissaoEditar="usuario.editar"
                                               :excluir="route('usuarios.destroy', $usuario)"
                                               permissaoExcluir="usuario.excluir"
                                               confirmacao="Excluir este usuário?"
                                               :confirmarIdentidade="$usuario->ehAdminDoSistema() ? 'contas_admin' : 'usuarios'" />
                            </td>
                            @endif
                        </tr>
                        @empty
                        <tr class="sem-registros"><td colspan="{{ $podeAgir ? 7 : 6 }}" class="text-center text-muted py-4">Nenhum usuário cadastrado.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <x-paginacao :paginator="$usuarios" />
    </div>
@endsection
