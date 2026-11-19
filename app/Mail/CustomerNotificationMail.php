<?php

namespace App\Mail;

use App\Billing\Support\BillingContext;
use App\Billing\Support\Branding;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\View;

/**
 * One mailable for every customer email; `$template` is a template under resources/views/mail/customer.
 * It only carries plain data so it can be queued or rendered without a billing context. The account's branding
 * is taken from the context it is built in, unless given.
 */
class CustomerNotificationMail extends Mailable
{
    /** @var array<string, mixed>|null see Branding::forMail() */
    public readonly ?array $branding;

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $branding
     */
    public function __construct(
        public readonly string $template,
        public readonly string $mailSubject,
        public readonly string $business,
        public readonly ?string $businessEmail,
        public readonly array $data,
        ?array $branding = null,
    ) {
        $context = app(BillingContext::class);
        $this->branding = $branding ?? ($context->active() ? Branding::of($context->account())->forMail() : null);
    }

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
        $data = $this->data;

        // The customer's name is typed by the customer (checkout, portal): on one line it cannot start a markdown block.
        if (is_string($data['name'] ?? null)) {
            $data['name'] = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $data['name']));
        }

        return new Content(markdown: 'mail.customer.'.$this->template, with: ['business' => $this->business, ...$data]);
    }

    /** The layout components cannot see the template's data, so the branding is shared for this render only. */
    protected function buildMarkdownHtml($viewData)
    {
        $render = parent::buildMarkdownHtml($viewData);

        return function ($data) use ($render) {
            $previous = View::shared('mailBranding');
            View::share('mailBranding', $this->branding);

            try {
                return $render($data);
            } finally {
                View::share('mailBranding', $previous);
            }
        };
    }
}
