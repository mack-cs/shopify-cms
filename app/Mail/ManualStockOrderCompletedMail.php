<?php

namespace App\Mail;

use App\Models\ManualStockTransaction;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

final class ManualStockOrderCompletedMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  list<array{sku: string, product: string, previous: int, deducted: int, current: int}>  $negativeRows
     */
    public function __construct(
        public readonly ManualStockTransaction $transaction,
        public readonly User $creator,
        public readonly array $negativeRows,
        public readonly string $orderUrl,
        public readonly int $productCount,
        public readonly int $unitCount,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Manual Order '.$this->reference().' – Shopify Inventory Updated',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.manual-stock-order-completed',
            with: [
                'reference' => $this->reference(),
                'customerName' => (string) $this->transaction->recipient_name,
                'creatorName' => (string) $this->creator->name,
                'transactionDate' => $this->transaction->transaction_date?->timezone(config('app.timezone'))->format('j M Y') ?? '',
                'productCount' => $this->productCount,
                'unitCount' => $this->unitCount,
                'negativeRows' => $this->negativeRows,
                'orderUrl' => $this->orderUrl,
            ],
        );
    }

    public function reference(): string
    {
        $reference = trim((string) $this->transaction->reference_number);

        return $reference !== '' ? $reference : (string) $this->transaction->id;
    }
}
