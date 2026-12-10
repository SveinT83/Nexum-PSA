@extends('layouts.default_tech')
@section('title', 'Nexum MCP')
@section('pageHeader')
    <h1 class="h3">Nexum MCP-tilkoblinger</h1>
@endsection
@section('sidebar')
    <x-nav.admin-menu group="integrations" />
@endsection
@section('content')
    @if ($errors->any())
        <p role="alert">{{ $errors->first() }}</p>
    @endif
    <form method="post" action="{{ route('tech.admin.system.integrations.api.mcp.connections.store') }}" class="mb-4">
        @csrf
        <label for="connection-name">Navn på tilkoblingen</label>
        <input class="form-control mb-2" id="connection-name" name="name" required maxlength="120">
        <label for="connection-key">Din Nexum API-nøkkel</label>
        <input class="form-control mb-2" type="password" id="connection-key" name="password" autocomplete="off" required>
        <button class="btn btn-primary" type="submit">Lagre tilkobling</button>
    </form>
    @foreach ($connections as $connection)
        <form method="post" action="{{ route('tech.admin.system.integrations.api.mcp.connections.destroy', $connection->id) }}" class="mb-2">
            @csrf
            @method('DELETE')
            <span>{{ $connection->name }}</span>
            <button class="btn btn-outline-danger" type="submit">Fjern tilkobling</button>
        </form>
    @endforeach
@endsection
