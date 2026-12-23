@extends('layouts.app')

@section('titulo', 'Perfis de Acesso - Meu Negócio')
@section('titulo-pagina', 'Perfis de Acesso')
@section('breadcrumb')
    <li class="breadcrumb-item active">Perfis de Acesso</li>
@endsection

@section('content')
    <x-botao-novo :rota="route('perfis-acesso.create')" label="Novo Perfil de Acesso" permissao="papel.criar" />

    <div class="card stretch stretch-full">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover tabela-empilha mb-0">
                    <thead>
                        <tr>
                            <th>Nome</th>
                            <th>Permissões</th>
                            <th>Usuários</th>
                            <th class="text-end">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($perfis as $perfil)
                        <tr>
                            <td data-label="Nome">
                                {{ $perfil->name }}
                                @if($perfil->rede_id === null)
                                <span class="badge bg-primary ms-1">Sistema</span>
                                @else
                                    @if($perfil->temLimiteDeDesconto())
                                    <span class="badge bg-soft-secondary text-dark ms-1">Desconto até {{ $perfil->limiteDeDescontoTexto() }}</span>
                                    @endif
                                    @if($perfil->aprovaDesconto())
                                    <span class="badge bg-soft-secondary text-dark ms-1">Aprova desconto</span>
                                    @endif
                                @endif
                            </td>
                            <td data-label="Permissões">{{ $perfil->permissions->count() }}</td>
                            <td data-label="Usuários">{{ $perfil->users()->count() }}</td>
                            <td>
                                <div class="hstack gap-2 justify-content-end">
                                    <div class="dropdown">
                                        <a href="javascript:void(0)" class="avatar-text avatar-md" data-bs-toggle="dropdown" data-bs-offset="0,21">
                                            <i class="feather-more-horizontal"></i>
                                        </a>
                                        <ul class="dropdown-menu dropdown-menu-end">
                                            @can('view', $perfil)
                                            <li>
                                                <a class="dropdown-item" href="{{ route('perfis-acesso.show', $perfil) }}">
                                                    <i class="feather-eye me-3"></i>
                                                    <span>Ver</span>
                                                </a>
                                            </li>
                                            @endcan
                                            @can('update', $perfil)
                                            <li>
                                                <a class="dropdown-item" href="{{ route('perfis-acesso.edit', $perfil) }}">
                                                    <i class="feather-edit-3 me-3"></i>
                                                    <span>Editar</span>
                                                </a>
                                            </li>
                                            @endcan
                                            @can('delete', $perfil)
                                            <li class="dropdown-divider"></li>
                                            <li>
                                                <form action="{{ route('perfis-acesso.destroy', $perfil) }}" method="POST" data-confirm="Excluir este perfil de acesso?" data-confirmar-identidade="perfis">
                                                    @csrf @method('DELETE')
                                                    <button type="submit" class="dropdown-item text-danger">
                                                        <i class="feather-trash-2 me-3"></i>
                                                        <span>Excluir</span>
                                                    </button>
                                                </form>
                                            </li>
                                            @endcan
                                        </ul>
                                    </div>
                                </div>
                            </td>
                        </tr>
                        @empty
                        <tr class="sem-registros"><td colspan="4" class="text-center text-muted py-4">Nenhum perfil de acesso cadastrado.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection
