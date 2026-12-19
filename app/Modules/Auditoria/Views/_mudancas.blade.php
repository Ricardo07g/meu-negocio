{{-- Campos que mudaram numa atividade: rotulo, antes e depois ja formatados pelo Narrador
     (dinheiro, data, nome da referencia). Vazio aparece como "—" (na criacao nao ha antes; na
     exclusao, nao ha depois). Parametro: $mudancas (list<Mudanca>). --}}
<div class="table-responsive">
    <table class="aud-mudancas">
        <thead>
            <tr>
                <th>Campo</th>
                <th>Antes</th>
                <th>Depois</th>
            </tr>
        </thead>
        <tbody>
            @foreach($mudancas as $mudanca)
                <tr>
                    <td>{{ $mudanca->campo }}</td>
                    <td class="aud-antes">{{ $mudanca->antes ?? '—' }}</td>
                    <td class="aud-depois">{{ $mudanca->depois ?? '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
