@extends('layouts.app')

@section('titulo', 'Auditoria - Meu Negócio')
@section('titulo-pagina', 'Auditoria')
@section('breadcrumb')
    <li class="breadcrumb-item active">Auditoria</li>
@endsection

{{-- Versao minima (consulta, policy e rota). A tela completa — narrador, filtros, resumo
     e timeline — vem na proxima etapa do relatorio. --}}
@section('content')
    <div class="card stretch stretch-full">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h5 class="card-title mb-0">
                {{ \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $dia)->format('d/m/Y') }}
            </h5>
            <span class="text-muted small">
                {{ $resumo->operacoes }} {{ $resumo->operacoes === 1 ? 'ação' : 'ações' }}
                · {{ $resumo->totalPontos }} {{ $resumo->totalPontos === 1 ? 'ponto de atenção' : 'pontos de atenção' }}
            </span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover tabela-empilha mb-0">
                    <thead>
                        <tr>
                            <th>Hora</th>
                            <th>Pessoa</th>
                            <th>O que aconteceu</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($atividades as $atividade)
                            <tr>
                                <td data-label="Hora">{{ $atividade->created_at?->timezone(config('auditoria.fuso'))->format('H:i') }}</td>
                                <td data-label="Pessoa">{{ $atividade->causer_nome ?? 'Sistema' }}</td>
                                <td data-label="O que aconteceu">{{ $atividade->description }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="text-center text-muted py-4">Nenhuma atividade neste dia.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        @if($atividades->hasPages())
            <div class="card-footer">{{ $atividades->links() }}</div>
        @endif
    </div>
@endsection
