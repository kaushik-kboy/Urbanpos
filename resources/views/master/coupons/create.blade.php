@extends('adminlte::page')

@section('title', 'Create Coupon')

@section('plugins.Select2', true)

@section('content_header')
    <h1>Create Coupon Campaign</h1>
@stop

@section('content')
    <div class="card card-primary card-outline">
        <div class="card-body">
            <form action="{{ route('master.coupons.store') }}" method="POST">
                @csrf
                @include('master.coupons._form')
            </form>
        </div>
    </div>
@stop

@section('js')
<script>
    $(function () { $('.select2').select2({ width: '100%' }); });
</script>
@stop
