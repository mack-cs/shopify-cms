<p>Hi {{ $creatorName }},</p>

<p>Shopify inventory processing for manual order {{ $reference }} needs your attention. Automatic processing has stopped.</p>

<p><strong>Order summary</strong></p>
<ul>
    <li>Order reference: {{ $reference }}</li>
    <li>Current status: {{ $status }}</li>
    <li>Completed inventory lines: {{ $completedLines }}</li>
    <li>Outstanding inventory lines: {{ $outstandingLines }}</li>
</ul>

<p><strong>Why this needs attention</strong></p>
<p>{{ $reason }}</p>

<p><a href="{{ $orderUrl }}">Review this manual order in the CMS</a></p>

<p>Kind regards,<br>Leigh Avenue CMS</p>
