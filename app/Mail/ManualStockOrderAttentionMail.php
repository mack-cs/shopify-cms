<?php

namespace App\Mail;

use App\Models\ManualStockTransaction;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

final class ManualStockOrderAttentionMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly ManualStockTransaction $transaction,
        public readonly User $creator,
        public readonly string $orderUrl,
        public readonly int $completedLines,
        public readonly int $outstandingLines,
        public readonly string $reason,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Manual Order '.$this->reference().' – Shopify inventory needs attention',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.manual-stock-order-attention',
            with: [
                'reference' => $this->reference(),
                'creatorName' => (string) $this->creator->name,
                'status' => $this->transaction->workflowLabel(),
                'completedLines' => $this->completedLines,
                'outstandingLines' => $this->outstandingLines,
                'reason' => $this->reason,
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
