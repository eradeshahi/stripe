<?php

namespace App\Billing\Payments\Gateways;

/** One credential a merchant enters for a connection. Secret values are only ever shown as a masked hint. */
final readonly class CredentialField
{
    public function __construct(
        public string $name,
        public string $label,
        public bool $secret = true,
        public bool $required = true,
        public ?string $help = null,
        /** Filled by webhook registration when the merchant leaves it empty; a value typed by hand means "manual". */
        public bool $fromRegistration = false,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['name' => $this->name, 'label' => $this->label, 'secret' => $this->secret, 'required' => $this->required, 'help' => $this->help];
    }
}
