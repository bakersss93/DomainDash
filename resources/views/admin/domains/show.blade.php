@extends('layouts.app')

@section('content')
    <div class="dd-page"><h1 class="dd-page-title">
        Domain overview – {{ $domain->name }}
    </h1>

    @php
        // dnsLabel should be passed from the controller (same mapping used on the list)
        $dnsText = $dnsLabel ?? ($domain->dns_config ?? '—');
        $clientsList = $clients;
    @endphp

    <div style="display:grid;grid-template-columns:minmax(0,2fr) minmax(0,1.5fr);gap:16px;margin-bottom:20px;">
        {{-- Left: domain information --}}
        <div style="background:var(--dd-surface);border:1px solid var(--dd-border);border-radius:8px;padding:14px 16px;">
            <div style="font-weight:600;margin-bottom:8px;">Domain information</div>
            <table style="width:100%;font-size:14px;border-collapse:collapse;">
                <tbody>
                <tr>
                    <td style="padding:4px 4px;width:150px;opacity:.8;">Domain name</td>
                    <td style="padding:4px 4px;">{{ $domain->name }}</td>
                </tr>
                <tr>
                    <td style="padding:4px 4px;opacity:.8;">Status</td>
                    <td style="padding:4px 4px;">{{ $domain->status ?? '—' }}</td>
                </tr>
                <tr>
                    <td style="padding:4px 4px;opacity:.8;">Expiry date</td>
                    <td style="padding:4px 4px;">{{ $domain->expiry_date ?? '—' }}</td>
                </tr>
                @if(auth()->user()->can('domains.transfer'))
                <tr id="auth-code">
                    <td style="padding:4px 4px;opacity:.8;">Password / auth code</td>
                    <td style="padding:4px 4px;display:flex;align-items:center;gap:8px;">
                        <span>••••••••••</span>
                        <button type="button" id="dd-auth-btn" class="btn-accent">
                            Get auth code
                        </button>
                    </td>
                </tr>
                @endif
                <tr>
                    <td style="padding:4px 4px;opacity:.8;">Auto renewal</td>
                    <td style="padding:4px 4px;">
                        {{ $domain->auto_renew ? 'Enabled' : 'Disabled' }}
                    </td>
                </tr>
                <tr>
                    <td style="padding:4px 4px;opacity:.8;">DNS configuration</td>
                    <td style="padding:4px 4px;">{{ $dnsText }}</td>
                </tr>
                </tbody>
            </table>
        </div>

        {{-- Right: Nameservers + transactions placeholder --}}
        <div style="display:flex;flex-direction:column;gap:16px;">
            <div style="background:var(--dd-surface);border:1px solid var(--dd-border);border-radius:8px;padding:14px 16px;">
            <div style="font-weight:600;margin-bottom:8px;">Nameserver information</div>
            <div style="font-size:14px;opacity:.8;margin-bottom:4px;">Nameservers</div>
            <div style="font-size:14px;">
                    @php
                        $nameserverList = collect($nameserverDetails ?? [])
                            ->map(function($ns) {
                                $host = $ns['host'] ?? '';
                                $ips = collect($ns['ips'] ?? [])->filter()->values();
                                return [
                                    'host' => $host,
                                    'ips' => $ips,
                                ];
                            })
                            ->filter(fn($ns) => !empty($ns['host']))
                            ->values();

                        if ($nameserverList->isEmpty()) {
                            $nameserverList = collect($nameservers ?? [])->filter()->map(fn($ns) => [
                                'host' => $ns,
                                'ips' => collect(),
                            ]);
                        }
                    @endphp

                    @if($nameserverList->isEmpty())
                        <div style="opacity:.7;">No nameservers available. Sync WHOIS to populate.</div>
                    @else
                        @foreach($nameserverList as $ns)
                            <div>
                                <div>{{ $ns['host'] }}</div>
                                @if($ns['ips']->isNotEmpty())
                                    <div style="font-size:12px;opacity:.7;">{{ $ns['ips']->implode(', ') }}</div>
                                @endif
                            </div>
                        @endforeach
                    @endif
            </div>
        </div>

            <div style="background:var(--dd-surface);border:1px solid var(--dd-border);border-radius:8px;padding:14px 16px;">
                <div style="font-weight:600;margin-bottom:8px;">Transactions</div>
                <div style="font-size:14px;opacity:.8;">
                    Full transaction history integration will be added here. For now this is a placeholder.
                </div>
            </div>
        </div>
    </div>

    {{-- WHOIS details --}}
    <div style="background:var(--dd-surface);border:1px solid var(--dd-border);border-radius:8px;padding:14px 16px;margin-bottom:16px;">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:8px;">
            <div style="font-weight:600;">WHOIS information</div>
            <div style="font-size:12px;color:var(--dd-text-soft);">
                {{ $whoisOverview['synced_at'] ? 'Last synced: '.$whoisOverview['synced_at'] : 'No WHOIS sync recorded yet' }}
            </div>
        </div>

        @if($whoisOverview['has_data'])
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;font-size:14px;">
                <div>
                    <div style="opacity:.75;">Registrar</div>
                    <div>{{ $whoisOverview['registrar'] ?? '—' }}</div>
                </div>
                <div>
                    <div style="opacity:.75;">Domain ID</div>
                    <div>{{ $whoisOverview['domain_id'] ?? '—' }}</div>
                </div>
                <div>
                    <div style="opacity:.75;">Registrant</div>
                    <div>{{ $whoisOverview['registrant'] ?? '—' }}</div>
                </div>
                <div>
                    <div style="opacity:.75;">Registrant email</div>
                    <div>{{ $whoisOverview['registrant_email'] ?? '—' }}</div>
                </div>
                <div>
                    <div style="opacity:.75;">Registrant phone</div>
                    <div>{{ $whoisOverview['registrant_phone'] ?? '—' }}</div>
                </div>
                <div>
                    <div style="opacity:.75;">Registrant location</div>
                    <div>
                        @php
                            $locationParts = array_filter([
                                $whoisOverview['registrant_city'] ?? null,
                                $whoisOverview['registrant_state'] ?? null,
                                $whoisOverview['registrant_postal'] ?? null,
                                $whoisOverview['registrant_country'] ?? null,
                            ]);
                        @endphp
                        {{ $locationParts ? implode(', ', $locationParts) : '—' }}
                    </div>
                </div>
                <div>
                    <div style="opacity:.75;">Created</div>
                    <div>{{ $whoisOverview['created_at'] ?? '—' }}</div>
                </div>
                <div>
                    <div style="opacity:.75;">Last updated</div>
                    <div>{{ $whoisOverview['updated_at'] ?? '—' }}</div>
                </div>
                <div>
                    <div style="opacity:.75;">Expires</div>
                    <div>{{ $whoisOverview['expires_at'] ?? '—' }}</div>
                </div>
                <div>
                    <div style="opacity:.75;">Status</div>
                    <div>{{ $whoisOverview['status'] ?? '—' }}</div>
                </div>
                <div>
                    <div style="opacity:.75;">Registrar URL</div>
                    <div style="word-break:break-all;">{{ $whoisOverview['registrar_url'] ?? '—' }}</div>
                </div>
                <div>
                    <div style="opacity:.75;">Registrar WHOIS</div>
                    <div style="word-break:break-all;">{{ $whoisOverview['registrar_whois'] ?? '—' }}</div>
                </div>
            </div>

            <div style="margin-top:12px;">
                <div style="opacity:.75;font-size:13px;margin-bottom:4px;">WHOIS text</div>
                <div style="background:var(--dd-surface-soft);border:1px solid var(--dd-border);border-radius:8px;padding:10px 12px;font-size:13px;white-space:pre-wrap;overflow:auto;">{!! nl2br(e($whoisText)) !!}</div>
            </div>
        @else
            <div style="font-size:14px;color:var(--dd-text-soft);">No WHOIS data available yet. Run an IP2WHOIS sync to populate these details.</div>
        @endif
    </div>

    {{-- Client assignment box (staff only) --}}
    @can('assignClient', $domain)
    <div style="background:var(--dd-surface);border:1px solid var(--dd-border);border-radius:8px;padding:14px 16px;max-width:720px;">
        <div style="font-weight:600;margin-bottom:8px;">Client / categories</div>

        <form method="POST" action="{{ url('/admin/domains/'.$domain->id.'/assign') }}">
            @csrf

            <label for="dd-overview-client-select" style="font-size:13px;display:block;margin-bottom:4px;">
                Client organisation
            </label>

            {{-- Searchable combobox (uses hidden <select>) --}}
            <div class="dd-combobox" data-source-select="dd-overview-client-select">
                <input
                    type="text"
                    class="dd-combobox-input"
                    placeholder="— No client —"
                    autocomplete="off"
                >
                <div class="dd-combobox-arrow">▾</div>
                <div class="dd-combobox-list"></div>

                <select
                    id="dd-overview-client-select"
                    name="client_id"
                    class="dd-hidden-select"
                >
                    <option value="">— No client —</option>
                    @foreach($clientsList as $client)
                        <option value="{{ $client->id }}"
                            {{ $domain->client_id === $client->id ? 'selected' : '' }}>
                            {{ $client->business_name }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div style="margin-top:10px;">
                <button type="submit" class="btn-accent">
                    Update client
                </button>
            </div>
        </form>
    </div>
    @endcan

    {{-- Auth code popup --}}
    <div id="dd-auth-overlay" style="display:none;position:fixed;inset:0;background:var(--dd-backdrop, rgba(15,23,42,.75));align-items:center;justify-content:center;z-index:70;">
        <div style="background:var(--surface-elevated);border-radius:14px;padding:16px 18px;border:1px solid var(--border-subtle);width:420px;max-width:95%;box-shadow:0 20px 40px rgba(0,0,0,.35);">
            <div style="font-weight:600;margin-bottom:8px;">Auth code for {{ $domain->name }}</div>
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:12px;">
                <input id="dd-auth-value"
                       type="text"
                       readonly
                       style="flex:1;">
                <button type="button" id="dd-auth-copy" class="btn-accent" style="white-space:nowrap;">
                    Copy
                </button>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;">
                <button type="button" id="dd-auth-close" class="btn-accent" style="background:var(--surface-muted);color:var(--text);">
                    Close
                </button>
            </div>
        </div>
    </div>

    <script @nonce>
        document.addEventListener('DOMContentLoaded', function () {
            // Init searchable comboboxes for this page
            initDdComboboxes();

            // Auth code popup
            var authBtn    = document.getElementById('dd-auth-btn');
            var overlay    = document.getElementById('dd-auth-overlay');
            var authValue  = document.getElementById('dd-auth-value');
            var authCopy   = document.getElementById('dd-auth-copy');
            var authClose  = document.getElementById('dd-auth-close');

            if (authBtn && overlay) {
            authBtn.addEventListener('click', function () {
                fetch('{{ route('admin.domains.auth-code', $domain) }}', { headers: { 'Accept': 'application/json' } })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (data.confirm_url) {
                            // Re-confirm the password, then come back to this page.
                            window.location.href = data.confirm_url;
                            return;
                        }
                        if (!data.ok) {
                            alert(data.message || 'Unable to fetch auth code');
                            return;
                        }
                        authValue.value = data.code;
                        overlay.style.display = 'flex';
                        authValue.select();
                    })
                    .catch(function () {
                        alert('Unable to fetch auth code');
                    });
            });

            authCopy.addEventListener('click', function () {
                authValue.select();
                try {
                    document.execCommand('copy');
                } catch (e) {}
            });

            authClose.addEventListener('click', function () {
                overlay.style.display = 'none';
            });

            overlay.addEventListener('click', function (e) {
                if (e.target === overlay) {
                    overlay.style.display = 'none';
                }
            });
            }
        });

        /**
         * Simple “searchable select” widget.
         * Looks for .dd-combobox[data-source-select="<select-id>"].
         */
        function initDdComboboxes() {
            var combos = document.querySelectorAll('.dd-combobox');
            combos.forEach(function (combo) {
                var selectId = combo.dataset.sourceSelect;
                var select   = document.getElementById(selectId);
                if (!select) return;

                var input = combo.querySelector('.dd-combobox-input');
                var list  = combo.querySelector('.dd-combobox-list');

                var options = Array.prototype.map.call(select.options, function (opt) {
                    return {
                        value: opt.value,
                        label: opt.text
                    };
                });

                function render(filterText) {
                    var term = (filterText || '').toLowerCase();
                    list.innerHTML = '';

                    options
                        .filter(function (o) {
                            return !term || o.label.toLowerCase().includes(term);
                        })
                        .forEach(function (opt) {
                            var item = document.createElement('div');
                            item.className = 'dd-combobox-list-item';
                            item.textContent = opt.label;
                            item.dataset.value = opt.value;

                            item.addEventListener('mousedown', function (e) {
                                e.preventDefault(); // avoid blur
                                select.value = opt.value;
                                input.value  = opt.label;
                                closeList();
                            });

                            list.appendChild(item);
                        });
                }

                function openList() {
                    if (combo.classList.contains('open')) return;
                    combo.classList.add('open');
                    render(input.value);
                }

                function closeList() {
                    combo.classList.remove('open');
                }

                // initial text = selected option label (if any)
                var selected = select.options[select.selectedIndex];
                if (selected && selected.value !== '') {
                    input.value = selected.text;
                }

                combo.addEventListener('click', function () {
                    input.focus();
                    openList();
                });

                input.addEventListener('focus', openList);

                input.addEventListener('input', function () {
                    openList();
                    render(input.value);
                });

                input.addEventListener('keydown', function (e) {
                    if (e.key === 'Escape') {
                        closeList();
                        input.blur();
                    }
                });

                document.addEventListener('click', function (e) {
                    if (!combo.contains(e.target)) {
                        closeList();
                    }
                });
            });
        }
    </script>

    <style>
        /* ---------- Searchable combobox styling ---------- */
        /* Themed via CSS variables so it works in both light and dark modes. */
        .dd-combobox {
            position: relative;
            display: flex;
            align-items: center;
            background: var(--bg);
            border-radius: 10px;
            border: 1px solid var(--border-subtle);
            padding: 0 36px 0 14px;
            min-height: 44px;
            cursor: text;
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }

        .dd-combobox:focus-within {
            border-color: var(--accent);
            box-shadow: 0 0 0 3px color-mix(in srgb, var(--accent) 22%, transparent);
        }

        .dd-combobox-input {
            flex: 1;
            background: transparent;
            border: none;
            outline: none;
            color: var(--text);
            font-size: 14px;
        }

        .dd-combobox-arrow {
            position: absolute;
            right: 12px;
            font-size: 12px;
            color: var(--text-muted);
            pointer-events: none;
        }

        .dd-combobox-list {
            position: absolute;
            left: 0;
            right: 0;
            top: calc(100% + 4px);
            background: var(--surface-elevated);
            border-radius: 10px;
            border: 1px solid var(--border-subtle);
            box-shadow: 0 15px 35px rgba(15, 23, 42, 0.18);
            max-height: 260px;
            overflow-y: auto;
            z-index: 80;
            display: none;
        }

        html.dark .dd-combobox-list {
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.55);
        }

        .dd-combobox.open .dd-combobox-list {
            display: block;
        }

        .dd-combobox-list-item {
            padding: 8px 12px;
            font-size: 14px;
            color: var(--text);
            cursor: pointer;
        }

        .dd-combobox-list-item:hover,
        .dd-combobox-list-item.is-highlighted {
            background: var(--surface-muted);
        }

        /* Hide the real select – it still gets submitted */
        .dd-hidden-select {
            display: none;
        }
    </style>
@endsection
