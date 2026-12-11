<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class StoreCustomerResetLink extends Mailable
{
    public function __construct(public string $resetUrl, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Reset your Market Select password');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.store-customer-reset', text: 'mail.store-customer-reset-text');
    }
}
