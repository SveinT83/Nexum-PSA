@extends('layouts.default_tech')

@section('pageHeader')
    <h1>New Ticket</h1>
@endsection

@section('content')
    <!-- Disambiguate the contact before the technician starts entering ticket details. -->
    <x-card.default title="Choose the client and site for this contact">
        <div class="list-group mb-3">
            @foreach ($origin->choices as $choice)
                <a class="list-group-item list-group-item-action" href="{{ request()->fullUrlWithQuery(['contact_id' => $choice->id]) }}">
                    {{ $choice->site->client->name }} · {{ $choice->site->name }} · {{ $choice->name }}
                </a>
            @endforeach
        </div>
        <x-buttons.cancel :url="$origin->returnUrl">Cancel</x-buttons.cancel>
    </x-card.default>
@endsection
