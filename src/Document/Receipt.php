<?php

declare(strict_types=1);

namespace NETipar\Szamlazzhu\Document;

use NETipar\Szamlazzhu\CreditNote\ReceiptCreditNote;
use NETipar\Szamlazzhu\Entity\Buyer;
use NETipar\Szamlazzhu\Entity\Seller;
use NETipar\Szamlazzhu\Header\DocumentHeader;
use NETipar\Szamlazzhu\Header\ReceiptHeader;
use SensitiveParameter;

class Receipt extends Document
{
    public const int CREDIT_NOTES_LIMIT = 5;

    /** @param ReceiptCreditNote[] $creditNotes */
    public function __construct(
        public ReceiptHeader $header = new ReceiptHeader,
        public array $creditNotes = [],
        public ?Seller $seller = null,
        public ?Buyer $buyer = null,
    ) {}

    public function getHeader(): DocumentHeader
    {
        return $this->header;
    }

    public function setHeader(ReceiptHeader $header): static
    {
        $this->header = $header;

        return $this;
    }

    public function addCreditNote(ReceiptCreditNote $creditNote): static
    {
        if (count($this->creditNotes) < self::CREDIT_NOTES_LIMIT) {
            $this->creditNotes[] = $creditNote;
        }

        return $this;
    }

    /** @param ReceiptCreditNote[] $creditNotes */
    public function setCreditNotes(array $creditNotes): static
    {
        $this->creditNotes = $creditNotes;

        return $this;
    }

    public function setSeller(?Seller $seller): static
    {
        $this->seller = $seller;

        return $this;
    }

    public function setBuyer(?Buyer $buyer): static
    {
        $this->buyer = $buyer;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function toXmlArray(#[SensitiveParameter] array $settings): array
    {
        $data = [];

        $data['beallitasok'] = $settings;
        $data['fejlec'] = $this->header->toXmlArray();

        if (! empty($this->items)) {
            $data['tetelek'] = $this->buildXmlItemsData();
        }

        if (! empty($this->creditNotes)) {
            $data['kifizetesek'] = $this->buildCreditsXmlData();
        }

        return $data;
    }

    /**
     * @deprecated Use ReverseReceipt::toXmlArray() instead.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function toReverseXmlArray(#[SensitiveParameter] array $settings): array
    {
        $data = [];

        $data['beallitasok'] = $settings;
        $data['fejlec'] = $this->header->toReverseXmlArray();

        return $data;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function toGetXmlArray(#[SensitiveParameter] array $settings): array
    {
        $data = [];

        $data['beallitasok'] = $settings;
        $data['fejlec'] = $this->header->toGetXmlArray();

        return $data;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function toSendXmlArray(#[SensitiveParameter] array $settings): array
    {
        $data = [];

        $data['beallitasok'] = $settings;
        $data['fejlec'] = $this->header->toSendXmlArray();

        if ($this->buyer !== null || $this->seller !== null) {
            $emailData = $this->buildXmlEmailSendingData();

            if (! empty($emailData)) {
                $data['emailKuldes'] = $emailData;
            }
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildCreditsXmlData(): array
    {
        $data = [];

        foreach ($this->creditNotes as $key => $note) {
            $data["note{$key}"] = $note->toXmlArray();
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildXmlEmailSendingData(): array
    {
        $data = [];

        if ($this->buyer !== null && $this->buyer->email !== null && $this->buyer->email !== '') {
            $data['email'] = $this->buyer->email;
        }

        if ($this->seller !== null) {
            if ($this->seller->emailReplyTo !== null && $this->seller->emailReplyTo !== '') {
                $data['emailReplyto'] = $this->seller->emailReplyTo;
            }

            if ($this->seller->emailSubject !== null && $this->seller->emailSubject !== '') {
                $data['emailTargy'] = $this->seller->emailSubject;
            }

            if ($this->seller->emailContent !== null && $this->seller->emailContent !== '') {
                $data['emailSzoveg'] = $this->seller->emailContent;
            }
        }

        return $data;
    }
}
