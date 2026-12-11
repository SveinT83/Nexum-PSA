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
    @if (session('mcp_access_request'))
        <p role="status">Bestilling {{ session('mcp_access_request') }} er registrert. Du kan følge den i tilgangsforvaltningen.</p>
    @endif
    @if ($connections->isNotEmpty())
        @can('integration.mcp.request')
            <form method="post" action="{{ route('tech.admin.system.integrations.api.mcp.connections.customer-access', $connections->first()->id) }}" class="mb-4" id="mcp-access-form">
                @csrf
                <h2 class="h5">Bestill kundetilgang for en registrert agent</h2>
                <p>Velg din personlige MCP-tilkobling. En egen godkjenner og utfører behandler bestillingen.</p>
                <input type="hidden" name="request_id" value="{{ old('request_id', (string) \Illuminate\Support\Str::uuid()) }}">
                <label for="mcp-target">Agentens registrerte UUID</label>
                <input class="form-control mb-2" id="mcp-target" name="target_id" value="{{ old('target_id') }}" required>
                <label for="mcp-client">Kundens ID i PSA</label>
                <input class="form-control mb-2" id="mcp-client" name="client_id" type="number" min="1" value="{{ old('client_id') }}" required>
                <label for="mcp-tool">Verktøy</label>
                <input class="form-control mb-2" id="mcp-tool" name="tool_name" list="mcp-customer-tools" value="{{ old('tool_name') }}" required>
                <datalist id="mcp-customer-tools">
                    @foreach ($customerTools as $tool)
                        <option value="{{ $tool }}"></option>
                    @endforeach
                </datalist>
                <label for="mcp-object">Objekt-ID dersom verktøyet krever det</label>
                <input class="form-control mb-2" id="mcp-object" name="object_id" type="number" min="1" value="{{ old('object_id') }}">
                <label for="mcp-operation">Handling</label>
                <select class="form-select mb-2" id="mcp-operation" name="operation"><option value="grant">Gi tilgang</option><option value="revoke">Fjern tilgang</option></select>
                @foreach ($connections as $connection)
                    <button type="submit" class="btn btn-outline-primary" formaction="{{ route('tech.admin.system.integrations.api.mcp.connections.customer-access', $connection->id) }}">Bestill med {{ $connection->name }}</button>
                @endforeach
            </form>
        @endcan
    @endif
    @foreach ($connections as $connection)
        <form method="post" action="{{ route('tech.admin.system.integrations.api.mcp.connections.destroy', $connection->id) }}" class="mb-2">
            @csrf
            @method('DELETE')
            <span>{{ $connection->name }}</span>
            <button class="btn btn-outline-danger" type="submit">Fjern tilkobling</button>
        </form>
    @endforeach
@endsection
