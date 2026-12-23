{{-- Os descontos que a pessoa pode aprovar (ADR-0040). So links: quem decide ve o pedido inteiro antes.
     Tambem e o trecho que a consulta do sino devolve e o mn-admin.js troca na pagina. --}}
@forelse($descontos['itens'] as $pedido)
    @php
        $minutos = (int) $pedido->pedido_em->diffInMinutes(now());
        $cliente = $pedido->foto['nome_cliente'] ?? null;
    @endphp
    <a class="notifications-item d-block text-reset" href="{{ route('aprovacoes-desconto.show', $pedido->id) }}">
        <div class="notifications-desc">
            <div class="fs-13 mb-1"><span class="fw-semibold">{{ $pedido->solicitante?->nome }}</span> pede {{ $pedido->percentualTexto() }} de desconto</div>
            <div class="fs-12 text-muted">{{ $cliente ? $cliente.' · ' : '' }}R$ {{ number_format((float) $pedido->valor_cobrado, 2, ',', '.') }} · {{ $minutos < 1 ? 'agora' : "há {$minutos} min" }}</div>
        </div>
    </a>
@empty
    <div class="notifications-item" style="cursor: default;">
        <div class="notifications-desc fs-13 text-muted">Nenhum desconto esperando você.</div>
    </div>
@endforelse
