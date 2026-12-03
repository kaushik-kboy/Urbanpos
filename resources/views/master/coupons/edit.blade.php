@extends('adminlte::page')

@section('title', 'Edit Coupon')

@section('plugins.Select2', true)

@section('content_header')
    <h1>Edit Coupon: {{ $coupon->name }}</h1>
@stop

@section('content')
    <div style="padding-bottom: 85px;">
        <form action="{{ route('master.coupons.update', $coupon) }}" method="POST">
            @csrf
            @method('PUT')
            @include('master.coupons._form')
        </form>
    </div>
@stop

@section('js')
@stop
