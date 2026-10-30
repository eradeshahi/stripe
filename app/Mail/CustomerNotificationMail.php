<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * One mailable for every customer email; `$template` is a template under resources/views/mail/customer.
 * It only carries plain data so it can be queued or rendered without a billing context.
 */
class CustomerNotificationMail extends Mailable
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly string $template,
        public readonly string $mailSubject,
        public readonly string $business,
        public readonly ?string $businessEmail,
        public readonly array $data,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(config('mail.from.address'), $this->business),
            replyTo: $this->businessEmail ? [new Address($this->businessEmail, $this->business)] : [],
            subject: $this->mailSubject,
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.customer.'.$this->template, with: ['business' => $this->business, ...$this->data]);
    }
}
