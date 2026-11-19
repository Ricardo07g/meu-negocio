{{-- Quem fez o que no dia (so quem agiu logado), de quem mais fez para quem menos fez. Cada chip
     e um link GET que filtra pela pessoa sem perder o dia e os outros filtros. --}}
<div class="card stretch stretch-full">
    <div class="card-header d-flex align-items-center justify-content-between gap-2">
        <h5 class="card-title mb-0 text-nowrap"><i class="feather-users me-2 text-muted"></i>Por pessoa</h5>
        @if($resumo->porPessoa->isNotEmpty())
            <span class="fs-12 text-muted">Clique para filtrar</span>
        @endif
    </div>
    <div class="card-body">
        @if($resumo->porPessoa->isEmpty())
            <p class="fs-13 text-muted mb-0">
                Ninguém da equipe agiu logado neste recorte — só tentativas de entrada ou tarefas automáticas do sistema.
            </p>
        @else
            <div class="aud-chips">
                @foreach($resumo->porPessoa as $quem)
                    <a href="{{ $urlTela(['pessoa' => $quem['id']]) }}"
                       class="aud-chip {{ $filtros->pessoa === $quem['id'] ? 'ativo' : '' }}"
                       title="{{ $quem['operacoes'] }} {{ $quem['operacoes'] === 1 ? 'ação' : 'ações' }} ({{ $quem['atividades'] }} {{ $quem['atividades'] === 1 ? 'registro' : 'registros' }})"
                       @if($filtros->pessoa === $quem['id']) aria-current="true" @endif>
                        @include('auditoria::_avatar', ['pessoaId' => $quem['id'], 'nome' => $quem['nome'], 'tamanho' => 'sm'])
                        <span>{{ $quem['nome'] }}</span>
                        <span class="aud-chip-contagem">{{ $quem['operacoes'] }}</span>
                    </a>
                @endforeach
                @if($filtros->pessoa !== null)
                    <a href="{{ $urlTela(['pessoa' => null]) }}" class="aud-chip aud-chip-limpar">
                        <i class="feather-x"></i>Todas as pessoas
                    </a>
                @endif
            </div>
        @endif
    </div>
</div>
