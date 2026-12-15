@extends('layouts.app')

@section('title', 'Orders')

@section('content')
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 mb-6">
        <div>
            <h1 class="font-headline-lg text-headline-lg text-on-surface">Orders</h1>
            <nav class="flex items-center gap-2 text-label-sm text-on-surface-variant mt-1 font-medium">
                <a href="{{ route('dashboard') }}" class="hover:text-primary transition-colors">eCommerce</a>
                <span class="material-symbols-outlined text-[14px]">chevron_right</span>
                <span class="text-on-surface">Orders</span>
            </nav>
        </div>
        <div class="flex items-center gap-2">
            <button type="button" onclick="exportOrders()" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold shadow-sm transition-all cursor-pointer" title="Export Orders ke Excel (.xlsx) sesuai filter aktif">
                <span class="material-symbols-outlined text-[18px]">download</span>
                <span>Export Excel</span>
            </button>
        </div>
    </div>

    @include('layouts.partials.sales-submenu')

    <div class="bg-white rounded-2xl shadow-sm border border-outline-variant/30 overflow-hidden">
        <div class="p-4 border-b border-outline-variant flex flex-col sm:flex-row gap-3 justify-between">
            <div class="flex items-center gap-2 flex-wrap">
                <div class="relative">
                    <span class="absolute left-3 top-1/2 -translate-y-1/2 text-on-surface-variant">
                        <span class="material-symbols-outlined text-[18px]">search</span>
                    </span>
                    <input type="text" id="searchInput" placeholder="Cari nomor order, customer..." class="pl-9 pr-4 py-2 border border-outline-variant rounded-lg text-body-md focus:ring-2 focus:ring-primary/20 focus:outline-none w-64" value="{{ request('search') }}">
                </div>
                @if($canFilterPlatform && count($allowedPlatforms) > 0)
                <select id="platformFilter" class="px-3 py-2 border border-outline-variant rounded-lg text-body-md focus:ring-2 focus:ring-primary/20 focus:outline-none bg-white cursor-pointer">
                    @if(count($allowedPlatforms) > 1)
                        <option value="">All Platforms</option>
                    @endif
                    @if(in_array('web', $allowedPlatforms))
                        <option value="web" {{ request('platform') === 'web' || count($allowedPlatforms) === 1 ? 'selected' : '' }}>Web</option>
                    @endif
                    @if(in_array('mobile', $allowedPlatforms))
                        <option value="mobile" {{ request('platform') === 'mobile' || count($allowedPlatforms) === 1 ? 'selected' : '' }}>Mobile</option>
                    @endif
                    @if(in_array('pos', $allowedPlatforms))
                        <option value="pos" {{ request('platform') === 'pos' || count($allowedPlatforms) === 1 ? 'selected' : '' }}>POS</option>
                    @endif
                </select>
                @endif
                <select id="statusFilter" class="px-3 py-2 border border-outline-variant rounded-lg text-body-md focus:ring-2 focus:ring-primary/20 focus:outline-none bg-white cursor-pointer">
                    <option value="">All Status</option>
                    <option value="1" {{ request('status') === '1' ? 'selected' : '' }} title="Menunggu Pembayaran">Ordered</option>
                    <option value="2" {{ request('status') === '2' ? 'selected' : '' }}>Confirmed</option>
                    <option value="3" {{ request('status') === '3' ? 'selected' : '' }}>Processing</option>
                    <option value="4" {{ request('status') === '4' ? 'selected' : '' }}>Shipped</option>
                    <option value="5" {{ request('status') === '5' ? 'selected' : '' }}>Delivered</option>
                    <option value="6" {{ request('status') === '6' ? 'selected' : '' }}>Cancelled</option>
                    <option value="7" {{ request('status') === '7' ? 'selected' : '' }}>Returned</option>
                </select>
                <select id="jdeStatusFilter" class="px-3 py-2 border border-outline-variant rounded-lg text-body-md focus:ring-2 focus:ring-primary/20 focus:outline-none bg-white cursor-pointer">
                    <option value="">All JDE Status</option>
                    <option value="2" {{ request('jde_status') === '2' ? 'selected' : '' }}>Success</option>
                    <option value="1" {{ request('jde_status') === '1' ? 'selected' : '' }}>Queued</option>
                    <option value="3" {{ request('jde_status') === '3' ? 'selected' : '' }}>Failed</option>
                    <option value="0" {{ request('jde_status') === '0' ? 'selected' : '' }}>Pending</option>
                </select>
            </div>
            <div class="flex items-center gap-2">
                <input type="date" id="startDate" class="px-3 py-2 border border-outline-variant rounded-lg text-body-md focus:ring-2 focus:ring-primary/20 focus:outline-none bg-white cursor-pointer" value="{{ request('start_date') }}" title="Mulai Tanggal">
                <span class="text-on-surface-variant">to</span>
                <input type="date" id="endDate" class="px-3 py-2 border border-outline-variant rounded-lg text-body-md focus:ring-2 focus:ring-primary/20 focus:outline-none bg-white cursor-pointer" value="{{ request('end_date') }}" title="Sampai Tanggal">
                @if(request('start_date') || request('end_date') || request('search') || (request('status') !== null && request('status') !== '') || request('platform') || (request('jde_status') !== null && request('jde_status') !== ''))
                    <button type="button" onclick="resetAllFilters()" class="px-2.5 py-2 text-xs font-medium text-danger hover:bg-danger/10 border border-danger/30 rounded-lg transition-colors flex items-center gap-1 cursor-pointer" title="Reset Semua Filter">
                        <span class="material-symbols-outlined text-[16px]">restart_alt</span>
                        Reset
                    </button>
                @endif
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="bg-surface-gray">
                        <th class="px-gutter py-4 font-label-md text-label-md text-on-surface-variant uppercase tracking-wider">Order ID</th>
                        <th class="px-gutter py-4 font-label-md text-label-md text-on-surface-variant uppercase tracking-wider text-center">Platform</th>
                        <th class="px-gutter py-4 font-label-md text-label-md text-on-surface-variant uppercase tracking-wider">Date</th>
                        <th class="px-gutter py-4 font-label-md text-label-md text-on-surface-variant uppercase tracking-wider">Customer</th>
                        <th class="px-gutter py-4 font-label-md text-label-md text-on-surface-variant uppercase tracking-wider">Payment</th>
                        <th class="px-gutter py-4 font-label-md text-label-md text-on-surface-variant uppercase tracking-wider text-center">Status</th>
                        <th class="px-gutter py-4 font-label-md text-label-md text-on-surface-variant uppercase tracking-wider">Resi</th>
                        <th class="px-gutter py-4 font-label-md text-label-md text-on-surface-variant uppercase tracking-wider text-center">Status JDE</th>
                        <th class="px-gutter py-4 font-label-md text-label-md text-on-surface-variant uppercase tracking-wider">Total</th>
                        <th class="px-gutter py-4 font-label-md text-label-md text-on-surface-variant uppercase tracking-wider text-center">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-outline-variant/20">
                    @forelse($orders as $order)
                        <tr class="hover:bg-surface-container/30 transition-colors">
                            <td class="px-gutter py-4">
                                <a href="{{ route('orders.show', $order->id) }}" class="font-headline-md text-headline-md text-primary font-semibold hover:underline" title="Lihat Detail Pesanan">
                                    #{{ $order->order_number }}
                                </a>
                            </td>
                            <td class="px-gutter py-4 text-center">
                                @if($order->source_platform === 'mobile')
                                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200" title="Platform: Mobile App">
                                        <span class="material-symbols-outlined text-[13px]">smartphone</span>
                                        <span>Mobile</span>
                                    </span>
                                @elseif($order->source_platform === 'pos')
                                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-purple-50 text-purple-700 border border-purple-200" title="Platform: POS Toko">
                                        <span class="material-symbols-outlined text-[13px]">storefront</span>
                                        <span>POS</span>
                                    </span>
                                @else
                                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-blue-50 text-blue-700 border border-blue-200" title="Platform: Web Store">
                                        <span class="material-symbols-outlined text-[13px]">language</span>
                                        <span>Web</span>
                                    </span>
                                @endif
                            </td>
                            <td class="px-gutter py-4 font-body-md text-body-md text-on-surface-variant">{{ $order->created_at->format('d M Y') }}</td>
                            <td class="px-gutter py-4">
                                @if($order->customer)
                                    <div class="flex items-center gap-3">
                                        <div class="w-8 h-8 rounded-full bg-primary flex items-center justify-center text-white text-label-sm font-bold">
                                            {{ strtoupper(substr($order->customer->name, 0, 2)) }}
                                        </div>
                                        <span class="font-body-md text-body-md text-on-surface">{{ $order->customer->name }}</span>
                                    </div>
                                @else
                                    <span class="text-on-surface-variant">Guest</span>
                                @endif
                            </td>
                            <td class="px-gutter py-4 font-body-md text-body-md text-on-surface-variant">
                                <div>{{ $order->payment_method_name }}</div>
                                <div class="mt-1">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium {{ $order->payment_status_badge_class }}">
                                        {{ $order->paymentStatusLabel() }}
                                    </span>
                                </div>
                            </td>
                            <td class="px-gutter py-4 text-center">
                                @php
                                    $statusClass = match($order->status) {
                                        \App\Models\Order\Order::STATUS_DRAFT => 'bg-gray-100 text-gray-600',
                                        \App\Models\Order\Order::STATUS_PENDING_APPROVAL => 'bg-warning/10 text-warning',
                                        \App\Models\Order\Order::STATUS_CONFIRMED => 'bg-blue-100 text-blue-700',
                                        \App\Models\Order\Order::STATUS_PROCESSING => 'bg-indigo-100 text-indigo-700',
                                        \App\Models\Order\Order::STATUS_SHIPPED => 'bg-purple-100 text-purple-700',
                                        \App\Models\Order\Order::STATUS_DELIVERED => 'bg-success/10 text-success',
                                        \App\Models\Order\Order::STATUS_CANCELLED => 'bg-danger/10 text-danger',
                                        \App\Models\Order\Order::STATUS_RETURNED => 'bg-orange-100 text-orange-700',
                                        default => 'bg-gray-100 text-gray-600',
                                    };
                                    $statusLabel = $order->statusLabel();
                                @endphp
                                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-label-sm font-label-sm {{ $statusClass }}">
                                    <span class="w-1.5 h-1.5 rounded-full bg-current"></span> {{ $statusLabel }}
                                </span>
                            </td>
                            <td class="px-gutter py-4">
                                @if($order->resi)
                                    <div class="font-mono text-xs font-semibold text-on-surface">{{ $order->resi }}</div>
                                    <div class="flex items-center gap-1 text-[10px] text-on-surface-variant mt-0.5 flex-wrap">
                                        <span>{{ $order->courier_name ?? 'Kurir' }}</span>
                                        @if($order->delivery_status)
                                            <span>&bull;</span>
                                            <span class="inline-flex items-center px-1.5 py-0.2 rounded text-[9px] font-bold border {{ $order->delivery_status_badge_class }}">
                                                {{ $order->delivery_status_label }}
                                            </span>
                                        @endif
                                    </div>
                                @else
                                    <span class="text-xs text-on-surface-variant">-</span>
                                @endif
                            </td>
                            <td class="px-gutter py-4 text-center">
                                @if((int)$order->jde_push_status === \App\Models\Order\Order::JDE_STATUS_SUCCESS)
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-medium bg-emerald-50 text-emerald-800 border border-emerald-300" title="Pushed to JDE{{ $order->jde_push_date ? ' (' . $order->jde_push_date->format('d/m/Y') : '' }})">
                                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                                        <span>Success</span>
                                    </span>
                                @elseif((int)$order->jde_push_status === \App\Models\Order\Order::JDE_STATUS_PROCESSING)
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-medium bg-blue-50 text-blue-800 border border-blue-300" title="Processing JDE queue">
                                        <span class="w-1.5 h-1.5 rounded-full bg-blue-500 animate-pulse"></span>
                                        <span>Queued</span>
                                    </span>
                                @elseif((int)$order->jde_push_status === \App\Models\Order\Order::JDE_STATUS_FAILED)
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-rose-100 text-rose-800 border border-rose-300 shadow-2xs cursor-pointer hover:bg-rose-200 transition-colors" onclick="showJdeErrorModal('{{ $order->order_number }}', '{{ e(addslashes($order->getJdeErrorMessage() ?? 'Failed to push to JDE')) }}')" title="{{ $order->getJdeErrorMessage() ?? 'Failed to push to JDE' }} (Click to view error detail)">
                                        <span class="w-1.5 h-1.5 rounded-full bg-rose-600 animate-pulse"></span>
                                        <span>Failed</span>
                                    </span>
                                @elseif($order->isPaidOrStarted())
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-medium bg-amber-50 text-amber-800 border border-amber-300" title="JDE Queue">
                                        <span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span>
                                        <span>Queued</span>
                                    </span>
                                @else
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-medium bg-surface-container text-on-surface-variant/70 border border-outline-variant/60">
                                        <span class="w-1.5 h-1.5 rounded-full bg-slate-400"></span>
                                        <span>Pending</span>
                                    </span>
                                @endif
                            </td>
                            <td class="px-gutter py-4 font-body-md text-body-md text-on-surface font-medium">Rp{{ number_format($order->total, 2, ',', '.') }}</td>
                            <td class="px-gutter py-4 text-center">
                                @php
                                    $canPushJde = (int)$order->jde_push_status !== \App\Models\Order\Order::JDE_STATUS_SUCCESS
                                        && (int)$order->jde_push_status !== \App\Models\Order\Order::JDE_STATUS_PROCESSING
                                        && $order->isPaidOrStarted();

                                    $rmVoucherNominal = (float) ($order->product_voucher_discount ?? ($order->voucher_nominal ?? 0));
                                    $rmStatusInt = (int) ($order->jde_rm_status ?? 0);
                                    $canPushRm = (int)$order->jde_push_status === \App\Models\Order\Order::JDE_STATUS_SUCCESS
                                        && $rmStatusInt !== \App\Models\Order\JdeCreditMemo::STATUS_SUCCESS
                                        && (empty($order->jde_invoice_number) || ($rmVoucherNominal > 0 && empty($order->jde_rm_number)));
                                @endphp
                                <div class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap">
                                    @if($canPushJde)
                                        @php $isRetryJde = (int)$order->jde_push_status === \App\Models\Order\Order::JDE_STATUS_FAILED; @endphp
                                        <button type="button" onclick="confirmPushToJdeList(this, '{{ $order->id }}', '{{ $order->order_number }}')" class="inline-flex items-center gap-1 h-8 px-2.5 rounded-lg border text-[11px] font-semibold transition-all shadow-2xs cursor-pointer whitespace-nowrap {{ $isRetryJde ? 'bg-rose-50 text-rose-700 border-rose-200 hover:bg-rose-100 hover:border-rose-300' : 'bg-blue-50 text-blue-700 border-blue-200 hover:bg-blue-100 hover:border-blue-300' }}" title="{{ $isRetryJde ? 'Retry Push Order ke JDE' : 'Push Order ke JDE' }}">
                                            <span class="material-symbols-outlined text-[15px]">{{ $isRetryJde ? 'refresh' : 'cloud_upload' }}</span>
                                            <span>{{ $isRetryJde ? 'Retry JDE' : 'Push JDE' }}</span>
                                        </button>
                                    @endif
                                    @if($canPushRm)
                                        <button type="button" onclick="confirmPushRmToJdeList(this, '{{ $order->id }}', '{{ $order->order_number }}')" class="inline-flex items-center gap-1 h-8 px-2.5 rounded-lg border border-indigo-200 bg-indigo-50 text-indigo-700 hover:bg-indigo-100 hover:border-indigo-300 text-[11px] font-semibold transition-all shadow-2xs cursor-pointer whitespace-nowrap" title="Push Invoice (RX) &amp; RM JDE">
                                            <span class="material-symbols-outlined text-[15px]">receipt_long</span>
                                            <span>Push RM</span>
                                        </button>
                                    @endif
                                    @can('orders.show')
                                        <a href="{{ route('orders.show', $order->id) }}" class="inline-flex items-center gap-1 h-8 px-2.5 rounded-lg border border-outline-variant/80 bg-surface-container-lowest hover:bg-surface-container hover:border-primary/60 text-[11px] font-semibold text-primary transition-all shadow-2xs whitespace-nowrap" title="Lihat Detail Pesanan">
                                            <span class="material-symbols-outlined text-[15px]">visibility</span>
                                            <span>Detail</span>
                                        </a>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="px-gutter py-8 text-center text-on-surface-variant">No orders found</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="px-gutter py-4 border-t border-outline-variant bg-surface-container-low/30 flex justify-between items-center">
            <p class="font-body-md text-body-md text-on-surface-variant">Showing {{ $orders->firstItem() ?? 0 }}-{{ $orders->lastItem() ?? 0 }} of {{ number_format($orders->total()) }} orders</p>
            <div class="flex gap-2">
                {{ $orders->links() }}
            </div>
        </div>
    </div>

    <script>
    function buildUrl() {
        const search = document.getElementById('searchInput').value.trim();
        const platformElem = document.getElementById('platformFilter');
        const platform = platformElem ? platformElem.value : '';
        const status = document.getElementById('statusFilter').value;
        const jdeStatusElem = document.getElementById('jdeStatusFilter');
        const jdeStatus = jdeStatusElem ? jdeStatusElem.value : '';
        const startDate = document.getElementById('startDate').value;
        const endDate = document.getElementById('endDate').value;

        const params = new URLSearchParams();
        if (search) params.set('search', search);
        if (platform) params.set('platform', platform);
        if (status !== '') params.set('status', status);
        if (jdeStatus !== '') params.set('jde_status', jdeStatus);
        if (startDate) params.set('start_date', startDate);
        if (endDate) params.set('end_date', endDate);

        const query = params.toString();
        return query ? '?' + query : window.location.pathname;
    }

    function resetAllFilters() {
        window.location.href = window.location.pathname;
    }

    function exportOrders() {
        const search = document.getElementById('searchInput').value.trim();
        const platformElem = document.getElementById('platformFilter');
        const platform = platformElem ? platformElem.value : '';
        const status = document.getElementById('statusFilter').value;
        const jdeStatusElem = document.getElementById('jdeStatusFilter');
        const jdeStatus = jdeStatusElem ? jdeStatusElem.value : '';
        const startDate = document.getElementById('startDate').value;
        const endDate = document.getElementById('endDate').value;

        const params = new URLSearchParams();
        if (search) params.set('search', search);
        if (platform) params.set('platform', platform);
        if (status !== '') params.set('status', status);
        if (jdeStatus !== '') params.set('jde_status', jdeStatus);
        if (startDate) params.set('start_date', startDate);
        if (endDate) params.set('end_date', endDate);

        const query = params.toString();
        window.location.href = "{{ route('orders.export') }}" + (query ? '?' + query : '');
    }

    function showJdeErrorModal(orderNumber, errorMessage) {
        if (window.Swal) {
            Swal.fire({
                icon: 'error',
                title: 'Gagal Push JDE #' + orderNumber,
                html: '<div class="text-left text-xs bg-rose-50 border border-rose-200 text-rose-800 p-3 rounded-lg max-h-60 overflow-y-auto font-mono whitespace-pre-wrap leading-relaxed">' + errorMessage + '</div>',
                confirmButtonText: 'Tutup',
                confirmButtonColor: '#0B2044',
            });
        } else {
            alert('Gagal Push JDE #' + orderNumber + ':\n' + errorMessage);
        }
    }

    let searchTimeout;
    document.getElementById('searchInput').addEventListener('input', function() {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(function() {
            window.location.href = buildUrl();
        }, 500);
    });

    document.getElementById('searchInput').addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
            clearTimeout(searchTimeout);
            window.location.href = buildUrl();
        }
    });

    const platformFilter = document.getElementById('platformFilter');
    if (platformFilter) {
        platformFilter.addEventListener('change', function() {
            window.location.href = buildUrl();
        });
    }

    const jdeStatusFilter = document.getElementById('jdeStatusFilter');
    if (jdeStatusFilter) {
        jdeStatusFilter.addEventListener('change', function() {
            window.location.href = buildUrl();
        });
    }

    document.getElementById('statusFilter').addEventListener('change', function() {
        window.location.href = buildUrl();
    });

    document.getElementById('startDate').addEventListener('change', function() {
        window.location.href = buildUrl();
    });

    document.getElementById('endDate').addEventListener('change', function() {
        window.location.href = buildUrl();
    });

    async function executeOrderJdeAction({ btn, url, confirmTitle, confirmHtml, confirmBtnText, successTitle, errorTitle, networkErrorText }) {
        const doRequest = async () => {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '{{ csrf_token() }}';
            const originalHtml = btn ? btn.innerHTML : '';
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<div class="inline-block animate-spin w-3 h-3 border-2 border-white border-t-transparent rounded-full mr-1"></div> Memproses...';
            }

            try {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    }
                });
                const data = await response.json();

                if (response.ok && data.success) {
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'success',
                            title: successTitle,
                            text: data.message || successTitle,
                            confirmButtonColor: '#4f46e5'
                        }).then(() => window.location.reload());
                    } else {
                        alert(data.message || successTitle);
                        window.location.reload();
                    }
                } else {
                    const errMsg = data.message || errorTitle;
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({ icon: 'error', title: errorTitle, text: errMsg, confirmButtonColor: '#4f46e5' });
                    } else {
                        alert(errMsg);
                    }
                }
            } catch (err) {
                console.error(err);
                if (typeof Swal !== 'undefined') {
                    Swal.fire({ icon: 'error', title: 'Gangguan Koneksi', text: networkErrorText, confirmButtonColor: '#4f46e5' });
                } else {
                    alert(networkErrorText);
                }
            } finally {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = originalHtml;
                }
            }
        };

        if (typeof Swal !== 'undefined') {
            Swal.fire({
                icon: 'question',
                title: confirmTitle,
                html: confirmHtml,
                showCancelButton: true,
                confirmButtonColor: '#4f46e5',
                cancelButtonColor: '#64748b',
                confirmButtonText: confirmBtnText,
                cancelButtonText: 'Batal'
            }).then((result) => {
                if (result.isConfirmed) {
                    doRequest();
                }
            });
        } else if (confirm(confirmTitle)) {
            doRequest();
        }
    }

    function confirmPushToJdeList(btn, orderId, orderNumber) {
        executeOrderJdeAction({
            btn,
            url: `/orders/${orderId}/push-to-jde`,
            confirmTitle: 'Kirim / Retry ke JDE?',
            confirmHtml: `Jalankan pengiriman manual/retry ke JDE sekarang untuk pesanan <b>#${orderNumber}</b>?`,
            confirmBtnText: 'Ya, Kirim Sekarang',
            successTitle: 'Berhasil Push ke JDE!',
            errorTitle: 'Gagal Push ke JDE',
            networkErrorText: 'Terjadi kesalahan jaringan saat menghubungi endpoint JDE.'
        });
    }

    function confirmPushRmToJdeList(btn, orderId, orderNumber) {
        executeOrderJdeAction({
            btn,
            url: `/orders/${orderId}/push-rm-jde`,
            confirmTitle: 'Push Invoice (RX) & RM JDE?',
            confirmHtml: `Sistem akan mengecek apakah pesanan <b>#${orderNumber}</b> belum memiliki Invoice (RX) di JDE, lalu memproses dokumen RX &amp; RM. Lanjutkan?`,
            confirmBtnText: 'Ya, Push RM JDE',
            successTitle: 'Push RM JDE Berhasil!',
            errorTitle: 'Gagal Push RM JDE',
            networkErrorText: 'Terjadi kesalahan jaringan saat menghubungi endpoint Push RM JDE.'
        });
    }
    </script>
@endsection
