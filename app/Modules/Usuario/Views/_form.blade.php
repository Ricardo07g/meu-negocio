@php
    $entidade = $entidade ?? null;
    $empresasMarcadas = old('empresas', $empresasSelecionadas ?? []);
    $papelSelecionado = old('papel', $entidade?->getRoleNames()->first());
    $tituloCard = $entidade ? 'Editar Usuário' : 'Cadastrar Usuário';
    // Senha e e-mail de quem da ou aprova desconto: so um Admin troca (UsuarioPolicy::trocarAcesso).
    $inspecaoAcesso = $entidade ? \Illuminate\Support\Facades\Gate::inspect('trocarAcesso', $entidade) : null;
    $acessoTravado = $inspecaoAcesso !== null && $inspecaoAcesso->denied();
@endphp

{{-- Foto --}}
<div class="card stretch stretch-full">
    <div class="card-header">
        <h5 class="card-title">Foto</h5>
    </div>
    <div class="card-body">
        <x-campo-imagem :atual="$entidade?->imagem_thumb_url" label="Foto do usuário" />
    </div>
</div>

<div class="card stretch stretch-full">
    <div class="card-header">
        <h5 class="card-title">{{ $tituloCard }}</h5>
    </div>
    <div class="card-body">
        <div class="row mb-4">
            <div class="col-md-6">
                <label class="form-label">Nome <span class="text-danger">*</span></label>
                <input type="text" name="nome" class="form-control @error('nome') is-invalid @enderror" value="{{ old('nome', $entidade?->nome) }}" required>
                @error('nome') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
            <div class="col-md-6">
                <label class="form-label">Email <span class="text-danger">*</span></label>
                <input type="email" name="email" class="form-control @if($acessoTravado) bg-light @endif @error('email') is-invalid @enderror" value="{{ $acessoTravado ? $entidade->email : old('email', $entidade?->email) }}" @if($acessoTravado) readonly @endif required>
                @error('email') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
        </div>
        <div class="row mb-4">
            <div class="col-md-6">
                @if($acessoTravado)
                    <label class="form-label">Senha e e-mail</label>
                    <small class="text-muted d-block" data-acesso-travado><i class="feather-shield me-1"></i>{{ $inspecaoAcesso->message() }}</small>
                @else
                <label class="form-label">
                    Senha
                    @if($entidade)
                        <small class="text-muted">(deixe em branco para manter a atual)</small>
                    @else
                        <span class="text-danger">*</span>
                    @endif
                </label>
                <input type="password" name="password" class="form-control @error('password') is-invalid @enderror" minlength="10" {{ $entidade ? '' : 'required' }}>
                <small class="text-muted">Mínimo 10 caracteres, com letras e números.</small>
                @error('password') <div class="invalid-feedback">{{ $message }}</div> @enderror
                @endif
            </div>
            <div class="col-md-6">
                <label class="form-label d-flex justify-content-between align-items-center">
                    <span>Perfil de Acesso <span class="text-danger">*</span></span>
                    @can('papel.criar')
                        <a href="{{ route('perfis-acesso.create') }}" class="fs-12 text-primary text-decoration-none">
                            <i class="feather-plus me-1"></i>Novo perfil
                        </a>
                    @endcan
                </label>
                @php
                    // Perfil que quem esta logado nao pode tirar (UsuarioPolicy::alterarPapel): Admin com
                    // 2FA (so o suporte) ou perfil que da ou aprova desconto (so um Admin). O perfil atual
                    // segue no hidden; o motivo e o da propria Policy.
                    $inspecaoPapel = $entidade ? \Illuminate\Support\Facades\Gate::inspect('alterarPapel', [$entidade, '']) : null;
                    $papelTravado = $inspecaoPapel !== null && $inspecaoPapel->denied();
                    $papelAtual = $entidade?->getRoleNames()->first();
                @endphp
                @if($papelTravado)
                    <input type="hidden" name="papel" value="{{ $papelAtual }}">
                    <small class="text-muted d-block mb-2" data-papel-travado><i class="feather-shield me-1"></i>{{ $inspecaoPapel->message() }}</small>
                @endif
                <select name="papel" class="form-select @error('papel') is-invalid @enderror" @if($papelTravado) disabled @else required @endif>
                    <option value="">Selecione...</option>
                    @if($papelTravado && $papelAtual && ! $papeis->contains($papelAtual))
                        <option value="{{ $papelAtual }}" selected>{{ $papelAtual }}</option>
                    @endif
                    @foreach($papeis as $papel)
                        <option value="{{ $papel }}" {{ $papelSelecionado == $papel ? 'selected' : '' }} @if(\App\Modules\PerfilAcesso\Models\PerfilAcesso::nomeReservado((string) $papel)) data-perfil-admin @endif>{{ $papel }}</option>
                    @endforeach
                </select>
                @if (count($papeis) === 1 && $papeis->first() === 'Admin')
                    <small class="text-muted d-block mt-1">
                        <i class="feather-info me-1"></i>
                        Apenas o perfil Admin está disponível.
                        @can('papel.criar')
                            <a href="{{ route('perfis-acesso.index') }}">Crie perfis customizados</a>
                            (Recepção, Financeiro etc.) com permissões específicas.
                        @endcan
                    </small>
                @endif
                @error('papel') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
        </div>
        <div class="row mb-4">
            <div class="col-md-6">
                <div class="form-check">
                    <input type="hidden" name="atende" value="0">
                    <input type="checkbox" name="atende" value="1" class="form-check-input" id="atende" {{ old('atende', $entidade?->atende) ? 'checked' : '' }}>
                    <label class="form-check-label" for="atende">Este usuário realiza atendimentos</label>
                </div>
            </div>
        </div>

        {{-- Empresas com acesso (pivot empresa_usuario). Admin acessa todas automaticamente; nao-admin precisa de >= 1. --}}
        <div class="row" id="bloco-empresas-acesso">
            <div class="col-12">
                <label class="form-label d-block">Empresas com acesso <span class="text-danger" data-papel-required>*</span></label>
                <small class="text-muted d-block mb-2" data-papel-admin-msg style="display:none !important;">Admin acessa todas as empresas da rede automaticamente.</small>
                <div class="row">
                    @foreach($empresas as $empresa)
                        <div class="col-md-4 mb-2">
                            <div class="form-check">
                                <input type="checkbox" name="empresas[]" value="{{ $empresa->id }}" class="form-check-input" id="empresa-{{ $empresa->id }}" {{ in_array($empresa->id, $empresasMarcadas) ? 'checked' : '' }}>
                                <label class="form-check-label" for="empresa-{{ $empresa->id }}">{{ $empresa->nome }}</label>
                            </div>
                        </div>
                    @endforeach
                </div>
                @if(! empty($tambemAcessa))
                    <small class="text-muted d-block mb-1" data-tambem-acessa>Também acessa: {{ implode(', ', $tambemAcessa) }}. Quem muda isso é quem tem acesso a {{ count($tambemAcessa) === 1 ? 'essa unidade' : 'essas unidades' }}.</small>
                @endif
                @error('empresas') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                @error('empresas.*') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
            </div>
        </div>
    </div>
</div>

@push('js')
    <script @nonce>
        // Esconde/mostra bloco de empresas conforme papel = Admin (Admin nao precisa de pivot).
        (function () {
            const selectPapel = document.querySelector('select[name="papel"]');
            const bloco = document.getElementById('bloco-empresas-acesso');
            if (!selectPapel || !bloco) return;
            const checkboxes = bloco.querySelectorAll('input[name="empresas[]"]');
            const requiredMark = bloco.querySelector('[data-papel-required]');
            const adminMsg = bloco.querySelector('[data-papel-admin-msg]');
            const grid = bloco.querySelector('.row');
            const aplicar = () => {
                const ehAdmin = selectPapel.value === 'Admin';
                if (ehAdmin) {
                    checkboxes.forEach(cb => { cb.disabled = true; });
                    if (requiredMark) requiredMark.style.display = 'none';
                    if (adminMsg) adminMsg.style.display = 'block';
                    if (grid) grid.style.display = 'none';
                } else {
                    checkboxes.forEach(cb => { cb.disabled = false; });
                    if (requiredMark) requiredMark.style.display = '';
                    if (adminMsg) adminMsg.style.display = 'none';
                    if (grid) grid.style.display = '';
                }
            };
            selectPapel.addEventListener('change', aplicar);
            aplicar();
        })();
    </script>
@endpush
