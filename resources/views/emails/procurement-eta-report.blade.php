@php
    $summary = $report['summary'];
    $inStockProducts = collect($report['in_stock_overdue'] ?? [])->pluck('product_id')->filter()->unique()->count();
    $orders = collect($report['by_order'] ?? [])->map(function (array $order): array {
        $lines = collect($order['lines']);

        return [
            'order_number' => $order['order_number'],
            'lines' => $lines->count(),
            'outstanding' => (int) $lines->sum('outstanding'),
            'earliest' => $lines->sortBy('eta')->first()['eta_display'] ?? '—',
            'overdue' => $lines->where('category', 'overdue')->count(),
        ];
    });
@endphp
<p>Hi {{ $recipientName }},</p>

<p>The following active products have incoming purchase orders that need attention this week.</p>

<ul>
    <li>Overdue: {{ $summary['overdue']['products'] }} product(s), {{ $summary['overdue']['lines'] }} order line(s)</li>
    <li>Due today: {{ $summary['due_today']['products'] }} product(s), {{ $summary['due_today']['lines'] }} order line(s)</li>
    <li>Upcoming seven days: {{ $summary['upcoming']['products'] }} product(s), {{ $summary['upcoming']['lines'] }} order line(s)</li>
    <li>In stock with an overdue outstanding order: {{ $inStockProducts }} product(s)</li>
</ul>

<p>Please review the outstanding purchase orders, update the expected arrival dates for stock that is still coming, and cancel outstanding quantities or close orders where no further stock is expected.</p>

<table cellpadding="6" cellspacing="0" border="1" style="border-collapse: collapse; margin-bottom: 12px;">
    <thead>
        <tr>
            <th align="left">Purchase order</th>
            <th align="right">Lines</th>
            <th align="right">Outstanding</th>
            <th align="left">Earliest ETA</th>
            <th align="right">Overdue lines</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($orders as $order)
            <tr>
                <td>{{ $order['order_number'] }}</td>
                <td align="right">{{ $order['lines'] }}</td>
                <td align="right">{{ $order['outstanding'] }}</td>
                <td>{{ $order['earliest'] }}</td>
                <td align="right">{{ $order['overdue'] }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<p>
    <a href="{{ $reviewUrl }}" style="display: inline-block; background: #b45309; color: #ffffff; padding: 10px 16px; text-decoration: none; border-radius: 4px;">Review and Update ETAs</a>
</p>

<p>These dates are used by our website's back-in-stock notifications and Personal Stylist, so please ensure they remain accurate. The full line list is on the ETA Management page.</p>

<p>Kind regards,<br>Leigh Avenue CMS</p>
