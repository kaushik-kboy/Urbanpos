@extends('adminlte::page')

@section('title', 'Car Models')

@section('content_header')
    <h1>Car Models</h1>
@stop

@section('content')
    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    @include('master.partials.import-result')

    <div class="card card-primary card-outline">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h3 class="card-title font-weight-bold mb-0"><i class="fas fa-car-side mr-1"></i> Car Model List</h3>
            <div class="card-tools d-flex align-items-center ml-auto">
                <a href="{{ route('master.breeds.create') }}" class="btn btn-primary btn-sm mr-2">
                    <i class="fas fa-plus mr-1"></i> Add Car Model
                </a>
                <x-table-column-customizer table-key="master.breeds" table-id="breeds-table" button-class="btn btn-sm btn-outline-secondary mr-2" />
                <x-import-button :import-route="route('master.breeds.import')" :sample-route="route('master.breeds.import-sample')" title="Car Model" />
            </div>
        </div>
        <div class="card-body p-0">
            <table id="breeds-table" class="table table-striped mb-0">
                <thead>
                    <tr>
                        <th>Car Model</th>
                        <th>Car Make</th>
                        <th>Status</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($breeds as $breed)
                        <tr>
                            <td>{{ $breed->name }}</td>
                            <td>{{ $breed->petType?->name }}</td>
                            <td><x-status-badge :active="$breed->status" /></td>
                            <td class="text-right">
                                <a href="{{ route('master.breeds.edit', $breed) }}" class="btn btn-xs btn-outline-secondary"><i class="fas fa-pen"></i></a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-center text-muted py-3">No car models yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer d-flex justify-content-between align-items-center flex-wrap">
            <x-per-page-select :current="$breeds->perPage()" />
            {{ $breeds->appends(request()->query())->links() }}
        </div>
    </div>
@stop
