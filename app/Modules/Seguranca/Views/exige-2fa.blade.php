@extends('layouts.app')

@section('titulo', 'Código do celular - Meu Negócio')
@section('titulo-pagina', 'Código do celular')
@section('breadcrumb')
    <li class="breadcrumb-item active">Código do celular</li>
@endsection

{{-- Nao marca o menu: quem chega aqui pode nao ser Admin (spec 8.7). --}}
@section('content')
    <div class="row justify-content-center">
        <div class="col-xxl-5 col-xl-6 col-lg-8">
            <div class="card">
                <div class="card-body p-4 text-center">
                    <div class="avatar-text avatar-xl rounded-circle bg-soft-warning text-warning mx-auto mb-3">
                        <i class="feather-shield" aria-hidden="true"></i>
                    </div>
                    <h5 class="fw-bold mb-2">Sua rede pede o código do celular para esta ação</h5>
                    <p class="fs-13 text-muted mb-4">
                        Para continuar, configure a verificação em duas etapas na sua conta. Leva uns 2 minutos:
                        você precisa do celular com um aplicativo autenticador.
                    </p>

                    <div class="d-flex flex-column flex-sm-row justify-content-center gap-2">
                        <a href="{{ route('perfil.index', ['aba' => 'seguranca']) }}" class="btn btn-primary">
                            <i class="feather-shield me-2" aria-hidden="true"></i>Configurar agora
                        </a>
                        <a href="{{ $voltar }}" class="btn btn-light">
                            <i class="feather-arrow-left me-2" aria-hidden="true"></i>Voltar
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
