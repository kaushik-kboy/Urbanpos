@extends('adminlte::page')

@section('title', 'Edit Coupon')

@section('plugins.Select2', true)

@section('content_header')
    <h1>Edit Coupon: {{ $coupon->name }}</h1>
@stop

@section('content')
    <div class="card card-primary card-outline">
        <div class="card-body">
            <form action="{{ route('master.coupons.update', $coupon) }}" method="POST">
                @csrf
                @method('PUT')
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
