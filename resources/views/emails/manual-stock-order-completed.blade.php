<p>Hi {{ $creatorName }},</p>

<p>Your manual order for {{ $customerName }} has been successfully recorded in the CMS, and the corresponding inventory deductions have been completed in Shopify.</p>

<p><strong>Order summary</strong></p>
<ul>
    <li>Order reference: {{ $reference }}</li>
    <li>Transaction date: {{ $transactionDate }}</li>
    <li>Total products: {{ $productCount }}</li>
    <li>Total units: {{ $unitCount }}</li>
</ul>

@if ($negativeRows !== [])
    <p><strong>Negative inventory – action required</strong></p>
    <p>As confirmed during order processing, the following products now have negative inventory in Shopify:</p>
    <table cellpadding="8" cellspacing="0" border="1" style="border-collapse: collapse;">
        <thead>
            <tr>
                <th align="left">SKU</th>
                <th align="left">Product</th>
                <th align="right">Previous stock</th>
                <th align="right">Quantity deducted</th>
                <th align="right">Current stock</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($negativeRows as $row)
                <tr>
                    <td>{{ $row['sku'] }}</td>
                    <td>{{ $row['product'] }}</td>
                    <td align="right">{{ $row['previous'] }}</td>
                    <td align="right">{{ $row['deducted'] }}</td>
                    <td align="right">{{ $row['current'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <p>Please review the physical inventory for these products and update the Shopify inventory quantities accordingly if there is stock on hand.</p>
    <p>Ensure that the updated quantities reflect the actual remaining physical stock after fulfilling this order.</p>
@endif

<p><a href="{{ $orderUrl }}">View Manual Order in CMS</a></p>

<p>Kind regards,<br>Leigh Avenue CMS</p>
