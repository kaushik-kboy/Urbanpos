@extends('adminlte::page')

@section('title', 'Create Coupon')

@section('plugins.Select2', true)

@section('content_header')
    <h1>Create Coupon Campaign</h1>
@stop

@section('content')
    <div style="padding-bottom: 85px;">
        <form action="{{ route('master.coupons.store') }}" method="POST">
            @csrf
            @include('master.coupons._form')
        </form>
    </div>
@stop

@section('js')
@stop
