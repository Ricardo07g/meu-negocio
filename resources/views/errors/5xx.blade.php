{{-- Erro do servidor sem pagina propria (502, 504...): mesma pagina, em portugues e com saida. --}}
@extends('errors::minimal')

@section('title', __('Server Error'))
@section('code', $exception->getStatusCode())
@section('message', __('Server Error'))
