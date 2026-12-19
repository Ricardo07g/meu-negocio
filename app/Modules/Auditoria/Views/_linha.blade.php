{{-- Uma operacao na linha do tempo. O resumo (hora, quem, frase, selos) abre o detalhe com
     <details> nativo — sem JS, funciona com teclado e na CSP com nonce. O detalhe traz o antes
     e depois, os outros registros da mesma operacao e a origem (IP, navegador, requisicao).
     Parametro: $linha (LinhaAuditoria). --}}
@php
    $tiposDaLinha = $linha->tiposDaOperacao();
    $continuaNaProxima = $linha->operacao !== null && in_array($linha->operacao, $partidas['proxima'], true);
    $comecouNaAnterior = $linha->operacao !== null && in_array($linha->operacao, $partidas['anterior'], true);
    $navegadorResumido = \App\Modules\Auditoria\Support\Navegador::resumir($linha->navegador);
    $ehAcesso = $linha->categoria === \App\Modules\Auditoria\Enums\CategoriaAuditoria::Acessos;
    $totalSubItens = count($linha->subItens);
@endphp
<li class="aud-item {{ $tiposDaLinha !== [] ? 'aud-item-atencao' : '' }}" id="atividade-{{ $linha->id }}">
    <details>
        <summary>
            <span class="aud-hora d-none d-md-block">{{ $linha->hora }}</span>
            @include('auditoria::_avatar', ['pessoaId' => $linha->pessoaId, 'nome' => $linha->pessoa, 'tipoAtor' => $linha->tipoAtor])
            <span style="min-width: 0;">
                <span class="aud-quem"><span class="d-md-none">{{ $linha->hora }} · </span>{{ $linha->pessoa }}</span>
                <span class="aud-frase">{{ $linha->frase }}</span>
                <span class="aud-selos">
                    @if($ehAcesso)
                        <span class="badge bg-soft-secondary text-secondary"><i class="feather-log-in me-1"></i>Acesso</span>
                    @elseif($linha->modulo !== null)
                        <span class="badge bg-soft-primary text-primary"><i class="{{ $linha->modulo->icone() }} me-1"></i>{{ $linha->modulo->label() }}</span>
                    @endif
                    @if($variasUnidades && $linha->unidade !== null)
                        <span class="badge bg-soft-secondary text-secondary"><i class="feather-home me-1"></i>{{ $linha->unidade }}</span>
                    @endif
                    @foreach($tiposDaLinha as $tipo)
                        <span class="badge bg-soft-{{ $tipo->cor() }} text-{{ $tipo->cor() }}"><i class="{{ $tipo->icone() }} me-1"></i>{{ $tipo->label() }}</span>
                    @endforeach
                    @if($totalSubItens > 0)
                        <span class="badge bg-light text-muted">+{{ $totalSubItens }} {{ $totalSubItens === 1 ? 'registro' : 'registros' }} nesta operação</span>
                    @endif
                    @if($comecouNaAnterior)
                        <span class="aud-partida"><i class="feather-corner-left-up"></i>começou na página anterior</span>
                    @endif
                    @if($continuaNaProxima)
                        <span class="aud-partida"><i class="feather-corner-right-down"></i>continua na próxima página</span>
                    @endif
                </span>
            </span>
            <i class="feather-chevron-right aud-chevron" aria-hidden="true"></i>
        </summary>

        <div class="aud-detalhe">
            @if($linha->mudancas !== [])
                <div class="aud-detalhe-titulo">O que mudou</div>
                <div class="aud-bloco mb-3">
                    @include('auditoria::_mudancas', ['mudancas' => $linha->mudancas])
                </div>
            @endif

            @if($totalSubItens > 0)
                <div class="aud-detalhe-titulo">Nesta mesma operação</div>
                <div class="aud-bloco mb-3">
                    <ul class="aud-subitens">
                        @foreach($linha->subItens as $item)
                            <li class="aud-subitem">
                                <div class="d-flex flex-wrap align-items-baseline gap-2">
                                    <span class="fs-12 text-muted">{{ $item->hora }}</span>
                                    <span class="fs-13">{{ $item->frase }}</span>
                                    @foreach($item->tiposDeAtencao as $tipo)
                                        <span class="badge bg-soft-{{ $tipo->cor() }} text-{{ $tipo->cor() }}">{{ $tipo->label() }}</span>
                                    @endforeach
                                </div>
                                @if($item->mudancas !== [])
                                    <div class="mt-2">
                                        @include('auditoria::_mudancas', ['mudancas' => $item->mudancas])
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="aud-detalhe-titulo">De onde veio</div>
            <div class="aud-bloco">
                <dl class="aud-meta">
                    <div>
                        <dt>Quando</dt>
                        <dd>{{ $linha->momento->format('d/m/Y') }} às {{ $linha->momento->format('H:i:s') }}</dd>
                    </div>
                    <div>
                        <dt>Categoria</dt>
                        <dd>{{ $linha->categoria?->label() ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt>IP</dt>
                        <dd>{{ $linha->ip ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt>Navegador</dt>
                        <dd @if($linha->navegador) title="{{ $linha->navegador }}" @endif>{{ $navegadorResumido ?? '—' }}</dd>
                    </div>
                    <div class="aud-meta-largo">
                        <dt>Requisição</dt>
                        <dd>@if($linha->requestId)<code>{{ $linha->requestId }}</code>@else — @endif</dd>
                    </div>
                </dl>
                @if($linha->ip === null && $linha->navegador === null)
                    <p class="fs-12 text-muted mb-0 mt-2">Sem IP e navegador: a ação não veio de uma tela (tarefa automática ou comando do suporte).</p>
                @endif
            </div>
        </div>
    </details>
</li>
