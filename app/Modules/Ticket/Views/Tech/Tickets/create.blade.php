@extends('layouts.default_tech')

@section('title', 'New ticket')

@section('pageName')
    <h3>Tickets</h3>
@endsection

<!-- -------------------------------------------------------------------------------------------------- -->
<!-- Page header -->
<!-- Contains the create-page title and the shared back button component. -->
<!-- -------------------------------------------------------------------------------------------------- -->
@section('pageHeader')
    <div class="d-flex justify-content-between align-items-center">
        <h1 class="mb-0">New ticket</h1>
        <x-buttons.back :url="$origin->returnUrl">Back</x-buttons.back>
    </div>
@endsection

@section('content')
<div class="container-fluid px-0">

    <!-- -------------------------------------------------------------------------------------------------- -->
    <!-- Create ticket form -->
    <!-- Posts normalized ticket data to the Ticket module store action. -->
    <!-- -------------------------------------------------------------------------------------------------- -->
    <form method="POST" action="{{ route('tech.tickets.store') }}">
        @csrf
        @if ($origin->notice)
            <div class="alert alert-warning" role="status">{{ $origin->notice }}</div>
        @endif

        <!-- ------------------------------------------------- -->
        <!-- Channel -->
        <!-- Manual ticket creation always uses the manual channel; imported/inbound flows set other channels elsewhere. -->
        <!-- ------------------------------------------------- -->
        <input type="hidden" name="channel" value="manual">

        <!-- ------------------------------------------------- -->
        <!-- First row -->
        <!-- Main ticket content. Keep this wide because it is the primary work area for technicians. -->
        <!-- ------------------------------------------------- -->
        <div class="row">
            <div class="col-lg-12">

                <!-- -------------------------------------------------------------------------------------------------- -->
                <!-- Create ticket card -->
                <!-- Captures the human-readable problem statement and optional initial internal note. -->
                <!-- -------------------------------------------------------------------------------------------------- -->
                <x-card.default title="Ticket details">
                    <div class="mb-3">
                        <label for="subject" class="form-label">Subject</label>
                        <input id="subject" name="subject" type="text" class="form-control @error('subject') is-invalid @enderror" value="{{ old('subject') }}" required>
                        @error('subject')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <div class="mb-0">
                        <label for="description" class="form-label">Description</label>
                        <textarea id="description" name="description" rows="11" class="form-control @error('description') is-invalid @enderror">{{ old('description') }}</textarea>
                        <x-content.markdown-help />
                        @error('description')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </x-card.default>
            </div>
        </div>

        <!-- ------------------------------------------------- -->
        <!-- Second row -->
        <!-- Supporting metadata. These cards should stay compact and quick to scan. -->
        <!-- ------------------------------------------------- -->
        <div class="row">

            <!-- ------------------------------------------------- -->
            <!-- Client and contact card -->
            <!-- Visible datalist inputs provide fast lookup; hidden IDs keep POST data stable. -->
            <!-- ------------------------------------------------- -->
            <div class="col-md-4">
                <x-card.default title="Client and contact">
                    <!-- ------------------------------------------------- -->
                    <!-- Client lookup -->
                    <!-- Client changes refresh dependent choices while preserving the technician's draft. -->
                    <!-- ------------------------------------------------- -->
                    <div class="mb-3">
                        @php
                            $selectedClientLabel = $selectedClient
                                ? $selectedClient->name . ($selectedClient->client_number ? ' (' . $selectedClient->client_number . ')' : '')
                                : '';
                        @endphp

                        <label for="client_lookup" class="form-label">Client</label>
                        <input
                            id="client_lookup"
                            type="search"
                            class="form-control @error('client_id') is-invalid @enderror"
                            value="{{ $selectedClientLabel }}"
                            list="client_suggestions"
                            placeholder="Search and select client"
                            autocomplete="off"
                        >
                        <input id="client_id" name="client_id" type="hidden" value="{{ $selectedClient?->id }}">
                        <datalist id="client_suggestions">
                            @foreach ($clients as $client)
                                <option value="{{ $client->name }}@if ($client->client_number) ({{ $client->client_number }})@endif" data-id="{{ $client->id }}"></option>
                            @endforeach
                        </datalist>
                        @error('client_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <!-- ------------------------------------------------- -->
                    <!-- Contact lookup -->
                    <!-- Contacts are loaded only for the selected client and are validated again on submit. -->
                    <!-- ------------------------------------------------- -->
                    <div class="mb-3">
                        @php
                            $selectedContactLabel = $selectedContact
                                ? $selectedContact->name . ($selectedContact->email ? ' - ' . $selectedContact->email : '')
                                : '';
                        @endphp

                        <label for="contact_lookup" class="form-label">Contact</label>
                        <input
                            id="contact_lookup"
                            type="search"
                            class="form-control @error('contact_id') is-invalid @enderror"
                            value="{{ $selectedContactLabel }}"
                            list="contact_suggestions"
                            placeholder="{{ $selectedClient ? 'Search and select contact' : 'Select a client first' }}"
                            autocomplete="off"
                            @disabled(! $selectedClient)
                        >
                        <input id="contact_id" name="contact_id" type="hidden" value="{{ $selectedContact?->id }}">
                        <datalist id="contact_suggestions">
                            @foreach ($contacts as $contact)
                                <option value="{{ $contact->name }}@if ($contact->email) - {{ $contact->email }}@endif" data-id="{{ $contact->id }}"></option>
                            @endforeach
                        </datalist>
                        @error('contact_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <!-- ------------------------------------------------- -->
                    <!-- Site lookup -->
                    <!-- Contact selection owns the site, otherwise technicians can scope the ticket and assets by site. -->
                    <!-- ------------------------------------------------- -->
                    <div class="mb-3">
                        <label for="site_id" class="form-label">Site</label>
                        <select id="site_id" name="site_id" class="form-select @error('site_id') is-invalid @enderror" @disabled(! $selectedClient || filled($selectedContact))>
                            <option value="">No site</option>
                            @foreach ($sites as $site)
                                <option value="{{ $site->id }}" @selected($selectedSite?->id == $site->id)>{{ $site->name }}</option>
                            @endforeach
                        </select>
                        @error('site_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div id="contact_site_hint" class="form-text" @if (! $selectedContact) hidden @endif>Site is set from the selected contact.</div>
                    </div>

                    <!-- ------------------------------------------------- -->
                    <!-- Asset lookup -->
                    <!-- Assets are scoped by client, and when a contact is selected contact assets are listed before site assets. -->
                    <!-- ------------------------------------------------- -->
                    <div class="mb-0 mt-3">
                        <label for="asset_id" class="form-label">Asset</label>
                        <select id="asset_id" name="asset_id" class="form-select @error('asset_id') is-invalid @enderror" @disabled($assetOptions->isEmpty())>
                            <option value="">No asset</option>
                            @foreach ($assetOptions->groupBy('group') as $group => $assets)
                                <optgroup label="{{ $group }}">
                                    @foreach ($assets as $asset)
                                        <option value="{{ $asset['id'] }}" @selected($selectedAssetId == $asset['id'])>{{ $asset['label'] }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        @if ($origin->suggestion)
                            <button type="button" id="use_asset_contact" class="btn btn-sm btn-link px-0"
                                data-contact="{{ $origin->suggestion->id }}" data-asset="{{ $origin->asset->id }}"
                                @if ($selectedContact || (int) $selectedAssetId !== (int) $origin->asset->id) hidden @endif>
                                Use assigned contact: {{ $origin->suggestion->name }}
                            </button>
                        @endif
                        <div id="ticket_context_error" role="alert" class="text-danger small" hidden>
                            Could not load the selection.
                            <button type="button" class="btn btn-sm btn-link" id="retry_ticket_context">Retry</button>
                        </div>
                        @error('asset_id')<div class="invalid-feedback">{{ $message }}</div>@enderror

                    </div>
                </x-card.default>
            </div>

            <!-- ------------------------------------------------- -->
            <!-- Classification card -->
            <!-- Queue, priority, and status use defaults created by EnsureTicketDefaults. -->
            <!-- ------------------------------------------------- -->
            <div class="col-md-4">
                <x-card.default title="Classification">
                    <div class="mb-3">
                        <label for="queue_id" class="form-label">Queue</label>
                        <select id="queue_id" name="queue_id" class="form-select">
                            @foreach ($queues as $queue)
                                <option value="{{ $queue->id }}" @selected(old('queue_id') == $queue->id || (! old('queue_id') && $queue->is_default))>{{ $queue->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="priority_id" class="form-label">Priority</label>
                        <select id="priority_id" name="priority_id" class="form-select">
                            @foreach ($priorities as $priority)
                                <option value="{{ $priority->id }}" @selected(old('priority_id') == $priority->id || (! old('priority_id') && $priority->is_default))>P{{ $priority->level }} {{ $priority->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="status_id" class="form-label">Status</label>
                        <select id="status_id" name="status_id" class="form-select">
                            @foreach ($statuses as $status)
                                <option value="{{ $status->id }}" @selected(old('status_id') == $status->id || (! old('status_id') && $status->is_default))>{{ $status->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="category_id" class="form-label">Category</label>
                        <select id="category_id" name="category_id" class="form-select @error('category_id') is-invalid @enderror">
                            <option value="">No category</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->id }}" @selected(old('category_id') == $category->id)>{{ $category->name }}</option>
                            @endforeach
                        </select>
                        @error('category_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <div class="mb-0">
                        <label class="form-label">Tags</label>
                        <div class="ticket-tag-input form-control d-flex flex-wrap align-items-center gap-1 p-1" data-ticket-tag-input>
                            @foreach(old('tag_names', []) as $tagName)
                                @continue(blank($tagName))
                                <span class="badge text-bg-secondary d-inline-flex align-items-center gap-1" data-tag-chip="{{ $tagName }}">
                                    {{ $tagName }}
                                    <button type="button" class="btn-close btn-close-white" data-remove-tag aria-label="Remove {{ $tagName }}"></button>
                                    <input type="hidden" name="tag_names[]" value="{{ $tagName }}">
                                </span>
                            @endforeach
                            <input type="text" class="ticket-tag-input__field border-0 flex-grow-1 px-1" list="ticketTagSuggestions" placeholder="Add tag">
                        </div>
                        <datalist id="ticketTagSuggestions">
                            @foreach($tags as $tag)
                                <option value="{{ $tag->name }}"></option>
                            @endforeach
                        </datalist>
                        @error('tag_names')<div class="text-danger small">{{ $message }}</div>@enderror
                    </div>
                </x-card.default>
            </div>

            <!-- ------------------------------------------------- -->
            <!-- Assignment card -->
            <!-- Defaults to the authenticated technician but allows immediate reassignment. -->
            <!-- ------------------------------------------------- -->
            <div class="col-md-4">
                <x-card.default title="Assignment">
                    <div class="mb-0">
                        <label for="owner_id" class="form-label">Technician</label>
                        <select id="owner_id" name="owner_id" class="form-select @error('owner_id') is-invalid @enderror">
                            @foreach ($technicians as $technician)
                                <option value="{{ $technician->id }}" @selected(old('owner_id', auth()->id()) == $technician->id)>
                                    {{ $technician->name }}
                                </option>
                            @endforeach
                        </select>
                        @error('owner_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </x-card.default>

                <!-- Customer visibility: manually created client tickets can be kept silent until they are published. -->
                <x-card.default title="Customer Visibility">
                    @php
                        $selectedCustomerVisibility = old('customer_portal_visibility', $defaultCustomerVisibility ?? \App\Modules\Ticket\Support\TicketPortalPolicy::DEFAULT_CUSTOMER_VISIBILITY);
                    @endphp

                    <div class="mb-0">
                        <label for="customer_portal_visibility" class="form-label">Customer portal</label>
                        <select id="customer_portal_visibility" name="customer_portal_visibility" class="form-select @error('customer_portal_visibility') is-invalid @enderror">
                            @foreach(\App\Modules\Ticket\Support\TicketPortalPolicy::visibilityOptions() as $value => $label)
                                @continue($value === 'published' && ! auth()->user()->can('ticket.update'))
                                <option value="{{ $value }}" @selected($selectedCustomerVisibility === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('customer_portal_visibility')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">
                            Published makes a client ticket visible in the customer portal immediately. Unpublished keeps it internal until it is published later.
                            This choice has no portal effect without a selected client.
                        </div>
                    </div>
                </x-card.default>

                <!-- ------------------------------------------------- -->
                <!-- Schedule card -->
                <!-- Allows deferring SLA, marking the ticket for future work, and setting recurrence. -->
                <!-- ------------------------------------------------- -->
                <x-card.default title="Schedule">
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="is_scheduled" name="is_scheduled" value="1" @checked(old('is_scheduled'))>
                        <label class="form-check-label" for="is_scheduled">Schedule for later</label>
                    </div>

                    <div id="schedule_details" class="{{ old('is_scheduled') ? '' : 'd-none' }}">
                        <div class="mb-3">
                            <label for="schedule_type" class="form-label">Schedule type</label>
                            <select id="schedule_type" name="schedule_type" class="form-select">
                                <option value="one_time" @selected(old('schedule_type') == 'one_time')>One-time</option>
                                <option value="recurring" @selected(old('schedule_type') == 'recurring')>Recurring</option>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="planned_start_at" class="form-label">Planned start</label>
                            <input type="datetime-local" id="planned_start_at" name="planned_start_at" class="form-control @error('planned_start_at') is-invalid @enderror" value="{{ old('planned_start_at') }}">
                            @error('planned_start_at')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>

                        <div class="mb-3">
                            <label for="planned_end_at" class="form-label">Planned end</label>
                            <input type="datetime-local" id="planned_end_at" name="planned_end_at" class="form-control @error('planned_end_at') is-invalid @enderror" value="{{ old('planned_end_at') }}">
                            @error('planned_end_at')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>

                        <div id="recurrence_details" class="{{ old('schedule_type') == 'recurring' ? '' : 'd-none' }}">
                            <div class="mb-3">
                                <label for="recurrence_rule" class="form-label">Recurrence rule</label>
                                <select id="recurrence_rule" name="recurrence_rule" class="form-select">
                                    <option value="FREQ=DAILY" @selected(old('recurrence_rule') == 'FREQ=DAILY')>Daily</option>
                                    <option value="FREQ=WEEKLY" @selected(old('recurrence_rule') == 'FREQ=WEEKLY' || !old('recurrence_rule'))>Weekly</option>
                                    <option value="FREQ=MONTHLY" @selected(old('recurrence_rule') == 'FREQ=MONTHLY')>Monthly</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label for="recurrence_ends_at" class="form-label">Ends at (optional)</label>
                                <input type="date" id="recurrence_ends_at" name="recurrence_ends_at" class="form-control @error('recurrence_ends_at') is-invalid @enderror" value="{{ old('recurrence_ends_at') }}">
                                @error('recurrence_ends_at')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="mb-3">
                                <label for="task_template_group_id" class="form-label">Tasks for generated Tickets</label>
                                <select id="task_template_group_id" name="task_template_group_id" class="form-select @error('task_template_group_id') is-invalid @enderror">
                                    <option value="">Do not add predefined Tasks</option>
                                    @foreach($taskTemplates as $taskTemplate)
                                        <option value="{{ $taskTemplate->id }}" @selected(old('task_template_group_id') == $taskTemplate->id)>{{ $taskTemplate->name }}</option>
                                    @endforeach
                                </select>
                                @error('task_template_group_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                <div class="form-text">Each future Ticket occurrence receives a new Task group from the current saved template.</div>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="sla_mode" class="form-label">SLA Deferral</label>
                            <select id="sla_mode" name="sla_mode" class="form-select">
                                <option value="defer_until_planned_start" @selected(old('sla_mode') == 'defer_until_planned_start')>Defer until planned start</option>
                                <option value="non_sla_until_start" @selected(old('sla_mode') == 'non_sla_until_start')>No SLA until start</option>
                                <option value="normal" @selected(old('sla_mode') == 'normal')>Normal (calculate from creation)</option>
                            </select>
                        </div>

                        <div class="border-top pt-3 mt-3">
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" id="link_to_calendar" name="link_to_calendar" value="1" @checked(old('link_to_calendar'))>
                                <label class="form-check-label" for="link_to_calendar">Add to calendar</label>
                            </div>
                            <div id="calendar_selection" class="{{ old('link_to_calendar') ? '' : 'd-none' }}">
                                <select name="calendar_id" class="form-select">
                                    @foreach($calendars as $calendar)
                                        <option value="{{ $calendar->id }}" @selected(old('calendar_id') == $calendar->id || (!old('calendar_id') && $calendar->is_default))>{{ $calendar->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <input type="hidden" name="timezone" value="{{ config('app.timezone') }}">
                    </div>
                </x-card.default>
            </div>
        </div>

        @include('ticket::Tech.Tickets.partials.custom-fields-form')

        <!-- ------------------------------------------------- -->
        <!-- Form actions -->
        <!-- Keep actions outside cards so they apply to the whole create form. -->
        <!-- ------------------------------------------------- -->
        <div class="row">
            <div class="col-12">
                <div class="d-flex justify-content-between mt-3">
                    <x-buttons.cancel :url="$origin->returnUrl">Cancel</x-buttons.cancel>
                    <button type="submit" class="btn btn-primary">Create ticket</button>
                </div>
            </div>
        </div>
    </form>
</div>

<!-- -------------------------------------------------------------------------------------------------- -->
<!-- Client/contact lookup behavior -->
<!-- Keeps lookup fast with native datalist suggestions and stores selected model IDs in hidden inputs. -->
<!-- -------------------------------------------------------------------------------------------------- -->
<script>
    document.addEventListener('DOMContentLoaded', function () {
        // Toggle schedule details
        const isScheduledCheckbox = document.getElementById('is_scheduled');
        const scheduleDetails = document.getElementById('schedule_details');

        if (isScheduledCheckbox && scheduleDetails) {
            isScheduledCheckbox.addEventListener('change', function () {
                if (this.checked) {
                    scheduleDetails.classList.remove('d-none');
                } else {
                    scheduleDetails.classList.add('d-none');
                }
            });
        }

        const clientLookup = document.getElementById('client_lookup');
        const clientId = document.getElementById('client_id');
        const clientSuggestions = document.getElementById('client_suggestions');
        const clientOptions = Array.from(clientSuggestions.options);
        const contactLookup = document.getElementById('contact_lookup');
        const contactId = document.getElementById('contact_id');
        const contactSuggestions = document.getElementById('contact_suggestions');
        const siteId = document.getElementById('site_id');
        const assetId = document.getElementById('asset_id');
        const openClientTickets = document.getElementById('open_client_tickets');
        const suggestion = document.getElementById('use_asset_contact');
        const siteHint = document.getElementById('contact_site_hint');
        const contextError = document.getElementById('ticket_context_error');
        const submit = clientId.form.querySelector('button[type="submit"]');
        let revision = 0;
        const contextUrl = @json(route('tech.tickets.create.context'));

        function selectedOption(options, value) {
            return options.find(function (option) {
                return option.value === value;
            });
        }

        function optionElement(value, text, selected = false) {
            const option = document.createElement('option');
            option.value = value;
            option.textContent = text;
            option.selected = selected;

            return option;
        }

        function datalistOption(value, id) {
            const option = document.createElement('option');
            option.value = value;
            option.dataset.id = id;

            return option;
        }

        function resetDependentFields() {
            contactLookup.value = '';
            contactLookup.disabled = true;
            contactLookup.placeholder = 'Select a client first';
            contactId.value = '';
            contactSuggestions.innerHTML = '';

            siteId.innerHTML = '';
            siteId.append(optionElement('', 'No site'));
            siteId.disabled = true;

            assetId.innerHTML = '';
            assetId.append(optionElement('', 'No asset'));
            assetId.disabled = true;
        }

        function renderSites(sites, selectedSiteId = '') {
            siteId.innerHTML = '';
            siteId.append(optionElement('', 'No site'));

            sites.forEach((site) => {
                siteId.append(optionElement(site.id, site.name, String(site.id) === String(selectedSiteId)));
            });

            siteId.disabled = sites.length === 0 || Boolean(contactId.value);
        }

        function renderContacts(contacts) {
            contactSuggestions.innerHTML = '';

            contacts.forEach((contact) => {
                contactSuggestions.append(datalistOption(contact.label, contact.id));
            });

            contactLookup.disabled = false;
            contactLookup.placeholder = 'Search and select contact';
        }

        function renderAssets(assets, selectedAssetId) {
            assetId.innerHTML = '';
            assetId.append(optionElement('', 'No asset'));

            const assetsByGroup = assets.reduce((groups, asset) => {
                const group = asset.group || 'Assets';

                if (!groups[group]) {
                    groups[group] = [];
                }

                groups[group].push(asset);

                return groups;
            }, {});

            Object.entries(assetsByGroup).forEach(([group, groupedAssets]) => {
                const optgroup = document.createElement('optgroup');
                optgroup.label = group;

                groupedAssets.forEach((asset) => {
                    optgroup.append(optionElement(asset.id, asset.label, String(asset.id) === selectedAssetId));
                });

                assetId.append(optgroup);
            });

            assetId.disabled = assets.length === 0;
        }

        function renderOpenTickets(tickets) {
            if (!openClientTickets) {
                return;
            }

            if (tickets.length === 0) {
                openClientTickets.innerHTML = '<div class="text-muted small">No open tickets for this client.</div>';
                return;
            }

            const list = document.createElement('div');
            list.className = 'list-group list-group-flush';

            tickets.forEach((ticket) => {
                const link = document.createElement('a');
                link.href = ticket.url;
                link.className = 'list-group-item list-group-item-action px-0';

                const meta = [ticket.status, ticket.priority].filter(Boolean).join(' · ');

                link.innerHTML = `
                    <div class="d-flex justify-content-between gap-2">
                        <strong></strong>
                        <span class="text-muted small"></span>
                    </div>
                    <div class="text-truncate"></div>
                    <div class="small text-muted"></div>
                `;

                link.querySelector('strong').textContent = ticket.key;
                link.querySelector('.text-muted.small').textContent = ticket.updated || '';
                link.querySelector('.text-truncate').textContent = ticket.subject || '';
                link.querySelector('.small.text-muted:last-child').textContent = meta;

                list.append(link);
            });

            openClientTickets.innerHTML = '';
            openClientTickets.append(list);
        }

        function updateSuggestion() {
            if (suggestion) {
                suggestion.hidden = Boolean(contactId.value) || assetId.value !== suggestion.dataset.asset;
            }
        }

        async function loadContext() {
            const current = ++revision;
            const selectedAsset = assetId.value;
            const url = new URL(contextUrl);
            url.searchParams.set('client_id', clientId.value);
            url.searchParams.set('contact_id', contactId.value);
            url.searchParams.set('site_id', siteId.value);

            contextError.hidden = true;
            submit.disabled = true;
            try {
                const response = await fetch(url, { headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error();
                const payload = await response.json();
                if (current !== revision) return;

                renderContacts(payload.contacts || []);
                contactLookup.disabled = !clientId.value;
                if (!clientId.value) contactLookup.placeholder = 'Select a client first';
                renderSites(payload.sites || [], payload.selectedSiteId || '');
                renderAssets(payload.assets || [], selectedAsset);
                renderOpenTickets(payload.openTickets || []);
                siteHint.hidden = !contactId.value;
                updateSuggestion();
                submit.disabled = false;
            } catch {
                if (current === revision) contextError.hidden = false;
            }
        }

        // Invalidate dependent fields immediately, before a delayed response or form submit.
        function syncClientInput() {
            const next = selectedOption(clientOptions, clientLookup.value)?.dataset.id || '';
            if (clientId.value !== next) {
                ++revision;
                clientId.value = next;
                resetDependentFields();
                siteHint.hidden = true;
                if (openClientTickets) openClientTickets.replaceChildren();
                updateSuggestion();
                submit.disabled = true;
            }
            clientLookup.setCustomValidity(clientLookup.value && !next ? 'Select a client from the list.' : '');
        }
        clientLookup.addEventListener('input', syncClientInput);
        clientLookup.addEventListener('change', () => {
            syncClientInput();
            contactLookup.setCustomValidity('');
            loadContext();
        });

        function syncContactInput() {
            const next = selectedOption(Array.from(contactSuggestions.options), contactLookup.value)?.dataset.id || '';
            contactLookup.setCustomValidity(contactLookup.value && !next ? 'Select a contact from the list.' : '');
            if (contactId.value !== next) {
                ++revision;
                contactId.value = next;
                siteId.value = '';
                submit.disabled = true;
                updateSuggestion();
            }
        }
        contactLookup.addEventListener('input', syncContactInput);
        contactLookup.addEventListener('change', () => {
            syncContactInput();
            loadContext();
        });
        document.getElementById('retry_ticket_context').addEventListener('click', loadContext);
        siteId.addEventListener('change', loadContext);
        assetId.addEventListener('change', updateSuggestion);
        suggestion?.addEventListener('click', () => {
            const option = Array.from(contactSuggestions.options).find(item => item.dataset.id === suggestion.dataset.contact);
            if (!option) return;
            contactLookup.value = option.value;
            contactLookup.setCustomValidity('');
            contactId.value = option.dataset.id;
            loadContext();
        });

        const normalizeTag = (value) => value.trim().replace(/\s+/g, ' ');

        document.querySelectorAll('[data-ticket-tag-input]').forEach((container) => {
            const input = container.querySelector('.ticket-tag-input__field');

            const existingNames = () => Array.from(container.querySelectorAll('input[name="tag_names[]"]'))
                .map((hidden) => hidden.value.toLowerCase());

            const addTag = (rawName) => {
                const name = normalizeTag(rawName);

                if (!name || existingNames().includes(name.toLowerCase())) {
                    input.value = '';
                    return;
                }

                const chip = document.createElement('span');
                chip.className = 'badge text-bg-secondary d-inline-flex align-items-center gap-1';
                chip.dataset.tagChip = name;
                chip.append(document.createTextNode(name));

                const removeButton = document.createElement('button');
                removeButton.type = 'button';
                removeButton.className = 'btn-close btn-close-white';
                removeButton.dataset.removeTag = '';
                removeButton.setAttribute('aria-label', `Remove ${name}`);

                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'tag_names[]';
                hidden.value = name;

                chip.append(removeButton, hidden);
                container.insertBefore(chip, input);
                input.value = '';
            };

            input.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' || event.key === ',') {
                    event.preventDefault();
                    addTag(input.value);
                }

                if (event.key === 'Backspace' && input.value === '') {
                    const chips = container.querySelectorAll('[data-tag-chip]');
                    chips[chips.length - 1]?.remove();
                }
            });

            input.addEventListener('change', () => addTag(input.value));
            input.closest('form')?.addEventListener('submit', () => addTag(input.value));

            container.addEventListener('click', (event) => {
                if (event.target.matches('[data-remove-tag]')) {
                    event.preventDefault();
                    event.target.closest('[data-tag-chip]')?.remove();
                    return;
                }

                input.focus();
            });
        });
    });
</script>
@endsection

@section('sidebar')
    <x-nav.work-menu />
@endsection

<!-- -------------------------------------------------------------------------------------------------- -->
<!-- Rightbar -->
<!-- Shows existing open tickets for the selected client to reduce accidental duplicate tickets. -->
<!-- -------------------------------------------------------------------------------------------------- -->
@section('rightbar')
    @can('ticket.view')
    <x-card.default title="Open client tickets">
        <div id="open_client_tickets">
            @if ($selectedClient)
                <div class="small text-muted mb-2">{{ $selectedClient->name }}</div>

                <div class="list-group list-group-flush">
                    @forelse ($openClientTickets as $ticket)
                        <a href="{{ route('tech.tickets.show', $ticket) }}" class="list-group-item list-group-item-action px-0">
                            <div class="d-flex justify-content-between gap-2">
                                <strong>{{ $ticket->ticket_key }}</strong>
                                <span class="text-muted small">{{ $ticket->updated_at?->diffForHumans() }}</span>
                            </div>
                            <div class="text-truncate">{{ $ticket->subject }}</div>
                            <div class="small text-muted">
                                {{ $ticket->status?->name }}@if ($ticket->priority) · P{{ $ticket->priority->level }} {{ $ticket->priority->name }}@endif
                            </div>
                        </a>
                    @empty
                        <div class="text-muted small">No open tickets for this client.</div>
                    @endforelse
                </div>
            @else
                <div class="text-muted small">Select a client to see open tickets before creating a new one.</div>
            @endif
        </div>
    </x-card.default>
    @endcan
@endsection

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const isScheduledSwitch = document.getElementById('is_scheduled');
            const scheduleDetails = document.getElementById('schedule_details');
            const scheduleTypeSelect = document.getElementById('schedule_type');
            const recurrenceDetails = document.getElementById('recurrence_details');
            const linkToCalendarCheckbox = document.getElementById('link_to_calendar');
            const calendarSelection = document.getElementById('calendar_selection');

            if (isScheduledSwitch && scheduleDetails) {
                isScheduledSwitch.addEventListener('change', function () {
                    scheduleDetails.classList.toggle('d-none', !this.checked);
                });
            }

            if (scheduleTypeSelect && recurrenceDetails) {
                scheduleTypeSelect.addEventListener('change', function () {
                    recurrenceDetails.classList.toggle('d-none', this.value !== 'recurring');
                });
            }

            if (linkToCalendarCheckbox && calendarSelection) {
                linkToCalendarCheckbox.addEventListener('change', function () {
                    calendarSelection.classList.toggle('d-none', !this.checked);
                });
            }
        });
    </script>
@endpush
