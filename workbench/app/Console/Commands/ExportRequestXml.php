<?php

declare(strict_types=1);

namespace Workbench\App\Console\Commands;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use NETipar\Szamlazzhu\Client;
use NETipar\Szamlazzhu\CreditNote\InvoiceCreditNote;
use NETipar\Szamlazzhu\CreditNote\ReceiptCreditNote;
use NETipar\Szamlazzhu\Document\CorrectiveInvoice;
use NETipar\Szamlazzhu\Document\DeliveryNote;
use NETipar\Szamlazzhu\Document\FinalInvoice;
use NETipar\Szamlazzhu\Document\Invoice;
use NETipar\Szamlazzhu\Document\PrePaymentInvoice;
use NETipar\Szamlazzhu\Document\Proforma;
use NETipar\Szamlazzhu\Document\Receipt;
use NETipar\Szamlazzhu\Document\ReverseInvoice;
use NETipar\Szamlazzhu\Document\ReverseReceipt;
use NETipar\Szamlazzhu\Entity\Buyer;
use NETipar\Szamlazzhu\Entity\BuyerLedger;
use NETipar\Szamlazzhu\Entity\Seller;
use NETipar\Szamlazzhu\Enums\Currency;
use NETipar\Szamlazzhu\Enums\InvoiceTemplate;
use NETipar\Szamlazzhu\Enums\Language;
use NETipar\Szamlazzhu\Enums\LookupType;
use NETipar\Szamlazzhu\Enums\PaymentMethod;
use NETipar\Szamlazzhu\Enums\VatRate;
use NETipar\Szamlazzhu\Header\ReceiptHeader;
use NETipar\Szamlazzhu\Header\ReverseReceiptHeader;
use NETipar\Szamlazzhu\Item\InvoiceItem;
use NETipar\Szamlazzhu\Item\ReceiptItem;
use NETipar\Szamlazzhu\Ledger\InvoiceItemLedger;
use NETipar\Szamlazzhu\Ledger\ReceiptItemLedger;
use NETipar\Szamlazzhu\Session\Contracts\SessionStore;
use NETipar\Szamlazzhu\Session\SessionManager;
use NETipar\Szamlazzhu\Waybill\MplWaybill;
use NETipar\Szamlazzhu\Waybill\PppWaybill;
use NETipar\Szamlazzhu\Waybill\SprinterWaybill;
use NETipar\Szamlazzhu\Waybill\TransoflexWaybill;
use RuntimeException;

/**
 * Writes the request XML the package sends for a fixed set of reference documents, one file per
 * document.
 *
 * The files show the wire format as it is: validate them against the XSDs szamlazz.hu publishes,
 * compare them before and after a change, or check another client of the same API against them.
 * Keep the names and the documents as they are, and add a document when a request has none yet.
 */
class ExportRequestXml extends Command
{
    /**
     * The prefix of the form field the Számla Agent reads a request document from.
     */
    private const string REQUEST_FIELD_PREFIX = 'action-';

    /**
     * The settings every document is sent with. Nothing is stored and no session is kept.
     *
     * @var array<string, mixed>
     */
    private const array CONFIG = [
        'api_key' => 'test-api-key',
        'download_pdf' => true,
        'response_type' => 1,
        'aggregator' => '',
        'save_pdf' => false,
        'save_request_xml' => false,
        'save_response_xml' => false,
        'session' => ['driver' => 'null'],
        'log_channel' => null,
    ];

    protected $signature = 'szamlazzhu:export-request-xml
        {directory : The directory the XML files are written to}';

    protected $description = 'Write the request XML of the reference documents';

    /**
     * The request document of the request the client sent last.
     */
    private ?string $sentXml = null;

    public function handle(): int
    {
        $directory = rtrim((string) $this->argument('directory'), '/');

        File::ensureDirectoryExists($directory);

        Http::fake(fn (Request $request) => $this->answer($request));

        foreach ($this->documents() as $name => [$send, $config]) {
            File::put("{$directory}/{$name}.xml", $this->requestXml($send, $config));

            $this->line("{$name}.xml");
        }

        return self::SUCCESS;
    }

    /**
     * The request document the client sends, through its public API.
     *
     * @param  Closure(Client): mixed  $send
     * @param  array<string, mixed>  $config
     */
    private function requestXml(Closure $send, array $config): string
    {
        config(['szamlazzhu' => array_replace_recursive(
            (array) config('szamlazzhu'),
            self::CONFIG,
            $config,
        )]);

        // The client and its session copy the settings when they are built.
        foreach ([Client::class, SessionManager::class, SessionStore::class] as $service) {
            app()->forgetInstance($service);
        }

        $this->sentXml = null;

        $send(app(Client::class));

        return $this->sentXml ?? throw new RuntimeException('The client sent no request document.');
    }

    /**
     * Keeps the request document, and answers with a body every request accepts: the client
     * reads it as XML where it expects XML, and as the PDF where it expects the PDF. The body
     * reports success the way the receipt requests and the taxpayer query look for it.
     */
    private function answer(Request $request): mixed
    {
        /** @var array<int, array{name: string, contents: string}> $parts */
        $parts = $request->data();

        foreach ($parts as $part) {
            if (str_starts_with($part['name'], self::REQUEST_FIELD_PREFIX)) {
                $this->sentXml = $part['contents'];
            }
        }

        return Http::response(
            '<?xml version="1.0" encoding="UTF-8"?><valasz><sikeres>true</sikeres>'
                .'<result><funcCode>OK</funcCode></result></valasz>',
            200,
            ['szlahu_szamlaszam' => 'E-TESZT-2026-001', 'Content-Type' => 'application/pdf'],
        );
    }

    /**
     * @return array<string, array{Closure(Client): mixed, array<string, mixed>}>
     */
    private function documents(): array
    {
        return [
            'invoice_minimal' => [
                fn (Client $client) => $client->generateInvoice(new Invoice),
                [],
            ],
            'invoice_full' => [
                fn (Client $client) => $client->generateInvoice($this->fullInvoice()),
                [],
            ],
            'invoice_xml_response_settings' => [
                fn (Client $client) => $client->generateInvoice($this->invoiceForXmlResponse()),
                ['download_pdf' => false, 'response_type' => 2, 'aggregator' => 'WooCommerce'],
            ],
            'invoice_empty_parts' => [
                fn (Client $client) => $client->generateInvoice(
                    (new Invoice)->setSeller(new Seller)->setBuyer(new Buyer)->addItem(new InvoiceItem),
                ),
                [],
            ],
            'prepayment_invoice' => [
                fn (Client $client) => $client->generatePrePaymentInvoice($this->prePaymentInvoice()),
                [],
            ],
            'final_invoice' => [
                fn (Client $client) => $client->generateFinalInvoice($this->finalInvoice()),
                [],
            ],
            'corrective_invoice' => [
                fn (Client $client) => $client->generateCorrectiveInvoice($this->correctiveInvoice()),
                [],
            ],
            'proforma' => [
                fn (Client $client) => $client->generateProforma($this->withRequiredParts(new Proforma)),
                [],
            ],
            'delivery_note' => [
                fn (Client $client) => $client->generateDeliveryNote($this->withRequiredParts(new DeliveryNote)),
                [],
            ],
            'invoice_waybill_mpl' => [
                fn (Client $client) => $client->generateInvoice(
                    $this->withRequiredParts(new Invoice)->setWaybill($this->mplWaybill()),
                ),
                [],
            ],
            'invoice_waybill_ppp' => [
                fn (Client $client) => $client->generateInvoice(
                    $this->withRequiredParts(new Invoice)->setWaybill($this->pppWaybill()),
                ),
                [],
            ],
            'invoice_waybill_sprinter' => [
                fn (Client $client) => $client->generateInvoice(
                    $this->withRequiredParts(new Invoice)->setWaybill($this->sprinterWaybill()),
                ),
                [],
            ],
            'invoice_waybill_transoflex' => [
                fn (Client $client) => $client->generateInvoice(
                    $this->withRequiredParts(new Invoice)->setWaybill($this->transoflexWaybill()),
                ),
                [],
            ],
            'invoice_waybill_empty' => [
                fn (Client $client) => $client->generateInvoice(
                    $this->withRequiredParts(new Invoice)->setWaybill(new PppWaybill),
                ),
                [],
            ],
            'reverse_invoice' => [
                fn (Client $client) => $client->generateReverseInvoice($this->reverseInvoice()),
                [],
            ],
            'reverse_invoice_minimal' => [
                fn (Client $client) => $client->generateReverseInvoice(new ReverseInvoice),
                [],
            ],
            'reverse_invoice_xml_response_settings' => [
                fn (Client $client) => $client->generateReverseInvoice($this->reverseInvoice()),
                ['download_pdf' => false, 'response_type' => 2, 'aggregator' => 'WooCommerce'],
            ],
            'pay_invoice' => [
                fn (Client $client) => $client->payInvoice(
                    $this->invoiceNumbered('E-TESZT-2026-001')
                        ->addCreditNote(new InvoiceCreditNote('2026-02-10', 12700.0, description: 'Első részlet'))
                        ->addCreditNote(new InvoiceCreditNote('2026-02-11', 1500.5, PaymentMethod::Cash->value)),
                ),
                [],
            ],
            'pay_invoice_not_additive' => [
                fn (Client $client) => $client->payInvoice(
                    $this->invoiceNumbered('E-TESZT-2026-001')
                        ->setAdditive(false)
                        ->addCreditNote(new InvoiceCreditNote('2026-02-10', 12700.0)),
                ),
                ['aggregator' => 'WooCommerce'],
            ],
            'pay_invoice_without_credit_notes' => [
                fn (Client $client) => $client->payInvoice($this->invoiceNumbered('E-TESZT-2026-001')),
                [],
            ],
            'delete_proforma_by_number' => [
                fn (Client $client) => $client->deleteProforma('D-TESZT-1'),
                [],
            ],
            'delete_proforma_by_order_number' => [
                fn (Client $client) => $client->deleteProforma('ORDER-1', LookupType::OrderNumber),
                [],
            ],
            'invoice_data_by_number' => [
                fn (Client $client) => $client->getInvoiceData('E-TESZT-2026-001'),
                [],
            ],
            'invoice_data_by_order_number' => [
                fn (Client $client) => $client->getInvoiceData('ORDER-1', LookupType::OrderNumber),
                [],
            ],
            'invoice_data_by_external_id' => [
                fn (Client $client) => $client->getInvoiceData('EXT-1', LookupType::ExternalId),
                [],
            ],
            'invoice_data_with_pdf' => [
                fn (Client $client) => $client->getInvoiceData('E-TESZT-2026-001', downloadPdf: true),
                [],
            ],
            'invoice_pdf_by_number' => [
                fn (Client $client) => $client->getInvoicePdf('E-TESZT-2026-001'),
                [],
            ],
            'invoice_pdf_by_order_number' => [
                fn (Client $client) => $client->getInvoicePdf('ORDER-1', LookupType::OrderNumber),
                [],
            ],
            'invoice_pdf_by_external_id' => [
                fn (Client $client) => $client->getInvoicePdf('EXT-1', LookupType::ExternalId),
                [],
            ],
            'invoice_pdf_xml_response' => [
                fn (Client $client) => $client->getInvoicePdf('E-TESZT-2026-001'),
                ['response_type' => 2],
            ],
            'receipt' => [
                fn (Client $client) => $client->generateReceipt($this->receipt()),
                [],
            ],
            'receipt_minimal' => [
                fn (Client $client) => $client->generateReceipt($this->minimalReceipt()),
                [],
            ],
            'receipt_without_pdf' => [
                fn (Client $client) => $client->generateReceipt($this->minimalReceipt()),
                ['download_pdf' => false],
            ],
            'reverse_receipt' => [
                fn (Client $client) => $client->generateReverseReceipt($this->reverseReceipt()),
                [],
            ],
            'reverse_receipt_minimal' => [
                fn (Client $client) => $client->generateReverseReceipt(
                    new ReverseReceipt((new ReverseReceiptHeader)->setReceiptNumber('NYGTA-2026-001')),
                ),
                [],
            ],
            'send_receipt' => [
                fn (Client $client) => $client->sendReceipt($this->receiptToSend()),
                [],
            ],
            'send_receipt_minimal' => [
                fn (Client $client) => $client->sendReceipt(
                    new Receipt((new ReceiptHeader)->setReceiptNumber('NYGTA-2026-001')),
                ),
                [],
            ],
            'receipt_data_by_number' => [
                fn (Client $client) => $client->getReceiptData('NYGTA-2026-001'),
                [],
            ],
            'receipt_data_by_order_number' => [
                fn (Client $client) => $client->getReceiptData('ORDER-1', LookupType::OrderNumber),
                [],
            ],
            'receipt_data_without_pdf' => [
                fn (Client $client) => $client->getReceiptData('NYGTA-2026-001'),
                ['download_pdf' => false],
            ],
            'taxpayer' => [
                fn (Client $client) => $client->getTaxPayer('12345678-1-42'),
                [],
            ],
        ];
    }

    /**
     * Fills in every part the agent XSD requires, so that the document validates against it.
     *
     * @template TInvoice of Invoice
     *
     * @param  TInvoice  $invoice
     * @return TInvoice
     */
    private function withRequiredParts(Invoice $invoice): Invoice
    {
        $invoice->header
            ->setIssueDate('2026-02-09')
            ->setFulfillment('2026-02-09')
            ->setPaymentDue('2026-02-17')
            ->setPaymentMethod(PaymentMethod::BankTransfer)
            ->setCurrency(Currency::HUF)
            ->setLanguage(Language::Hungarian);

        return $invoice
            ->setSeller(new Seller)
            ->setBuyer(new Buyer(
                name: 'Vevő Kft.',
                zipCode: '1011',
                city: 'Budapest',
                address: 'Fő utca 1.',
            ))
            ->addItem(
                (new InvoiceItem)
                    ->setName('Tanácsadás')
                    ->setQuantity(1.0)
                    ->setQuantityUnit('óra')
                    ->setNetUnitPrice(10000.0)
                    ->setVat(VatRate::Percent27->value)
                    ->setNetPrice(10000.0)
                    ->setVatAmount(2700.0)
                    ->setGrossAmount(12700.0),
            );
    }

    private function fullInvoice(): Invoice
    {
        $invoice = new Invoice;

        $invoice->header
            ->setIssueDate('2026-02-09')
            ->setFulfillment('2026-02-10')
            ->setPaymentDue('2026-02-17')
            ->setPaymentMethod(PaymentMethod::BankTransfer)
            ->setCurrency(Currency::EUR)
            ->setLanguage(Language::English)
            ->setComment('Megjegyzés & <jel> "idézet"')
            ->setExchangeBank('MNB')
            ->setExchangeRate(385.5)
            ->setOrderNumber('ORDER-1')
            ->setProformaNumber('D-TESZT-1')
            ->setExtraLogo('logo.png')
            ->setPrefix('TESZT')
            ->setCorrectionToPay(-5.0)
            ->setPaid(true)
            ->setEuVat(true)
            ->setInvoiceTemplate(InvoiceTemplate::Traditional)
            ->setPreviewPdf(true)
            ->setSimpleItems(true);

        $invoice->setSeller(new Seller(
            bankName: 'OTP Bank',
            bankAccountNumber: '11111111-22222222-33333333',
            emailReplyTo: 'szamla@example.com',
            emailSubject: 'Számla értesítő',
            emailContent: 'Köszönjük a vásárlást!',
            signatoryName: 'Eladó Elek',
        ));

        $invoice->setBuyer(new Buyer(
            name: 'Vevő Kft.',
            country: 'Magyarország',
            zipCode: '1011',
            city: 'Budapest',
            address: 'Fő utca 1.',
            email: 'vevo@example.com',
            sendEmail: true,
            taxNumber: '12345678-1-42',
            groupId: '17780000-5-44',
            taxNumberEu: 'HU12345678',
            postalName: 'Vevő Kft. iroda',
            postalCountry: 'Magyarország',
            postalZipCode: '1022',
            postalCity: 'Budapest',
            postalAddress: 'Posta utca 2.',
            signatoryName: 'Vevő Vilma',
            phoneNumber: '+36 1 234 5678',
            comment: 'Vevő megjegyzés',
            ledgerData: new BuyerLedger(
                bookingDate: '2026-02-09',
                buyerId: 'B-1',
                buyerLedgerNumber: '311',
                continuedFulfillment: true,
                settlementPeriodStart: '2026-02-01',
                settlementPeriodEnd: '2026-02-28',
            ),
            taxPayer: 1,
            id: 'CUST-1',
        ));

        $ledger = new InvoiceItemLedger('ESEMENY', 'AFA-ESEMENY', '911', '467');
        $ledger->settlementPeriodStart = '2026-02-01';
        $ledger->settlementPeriodEnd = '2026-02-28';

        $product = (new InvoiceItem)
            ->setName('Termék')
            ->setId('SKU-1')
            ->setQuantity(2.0)
            ->setQuantityUnit('db')
            ->setNetUnitPrice(10000.0)
            ->setVat(VatRate::Percent27->value)
            ->setNetPrice(20000.0)
            ->setVatAmount(5400.0)
            ->setGrossAmount(25400.0)
            ->setComment('Tétel megjegyzés')
            ->setDataDeletionCode(3);
        $product->ledgerData = $ledger;

        $service = (new InvoiceItem)
            ->setName('Szolgáltatás')
            ->setQuantity(1.5)
            ->setQuantityUnit('óra')
            ->setNetUnitPrice(99.99)
            ->setVat(VatRate::AAM->value)
            ->setNetPrice(149.99)
            ->setVatAmount(0.0)
            ->setGrossAmount(149.99);

        return $invoice->addItem($product)->addItem($service);
    }

    private function invoiceForXmlResponse(): Invoice
    {
        $invoice = new Invoice;

        $invoice->header
            ->setIssueDate('2026-02-09')
            ->setPaymentMethod('Stripe')
            ->setCurrency(Currency::HUF);

        return $invoice;
    }

    private function prePaymentInvoice(): PrePaymentInvoice
    {
        $invoice = $this->withRequiredParts(new PrePaymentInvoice);

        $invoice->header->setOrderNumber('ORDER-1');

        return $invoice;
    }

    private function finalInvoice(): FinalInvoice
    {
        $invoice = $this->withRequiredParts(new FinalInvoice);

        $invoice->header
            ->setOrderNumber('ORDER-1')
            ->setPrePaymentInvoiceNumber('E-TESZT-2026-1');

        return $invoice;
    }

    private function correctiveInvoice(): CorrectiveInvoice
    {
        $invoice = $this->withRequiredParts(new CorrectiveInvoice);

        $invoice->header->setCorrectivedNumber('E-TESZT-2026-2');

        return $invoice;
    }

    private function reverseInvoice(): ReverseInvoice
    {
        $invoice = new ReverseInvoice;

        $invoice->header
            ->setInvoiceNumber('E-TESZT-2026-001')
            ->setIssueDate('2026-02-09')
            ->setFulfillment('2026-02-09')
            ->setComment('Sztornó megjegyzés')
            ->setInvoiceTemplate(InvoiceTemplate::Traditional);

        return $invoice;
    }

    private function invoiceNumbered(string $invoiceNumber): Invoice
    {
        $invoice = new Invoice;

        $invoice->header->setInvoiceNumber($invoiceNumber);

        return $invoice;
    }

    private function receipt(): Receipt
    {
        $receipt = new Receipt;

        $receipt->header
            ->setCallId('CALL-1')
            ->setPrefix('NYGTA')
            ->setPaymentMethod(PaymentMethod::Cash)
            ->setCurrency(Currency::EUR)
            ->setExchangeBank('MNB')
            ->setExchangeRate(385.5)
            ->setComment('Nyugta megjegyzés')
            ->setPdfTemplate('A')
            ->setBuyerLedgerId('B-1')
            ->setOrderNumber('ORDER-1');

        $product = (new ReceiptItem)
            ->setName('Termék')
            ->setId('SKU-1')
            ->setQuantity(2.0)
            ->setQuantityUnit('db')
            ->setNetUnitPrice(10000.0)
            ->setVat(VatRate::Percent27->value)
            ->setNetPrice(20000.0)
            ->setVatAmount(5400.0)
            ->setGrossAmount(25400.0)
            ->setComment('Tétel megjegyzés')
            ->setDataDeletionCode(3);
        $product->ledgerData = new ReceiptItemLedger('911', '467');

        $service = (new ReceiptItem)
            ->setName('Szolgáltatás')
            ->setQuantity(1.5)
            ->setQuantityUnit('óra')
            ->setNetUnitPrice(99.99)
            ->setVat(VatRate::AAM->value)
            ->setNetPrice(149.99)
            ->setVatAmount(0.0)
            ->setGrossAmount(149.99);

        $receipt->addItem($product)->addItem($service);

        return $receipt
            ->addCreditNote(new ReceiptCreditNote(amount: 20000.0, description: 'Készpénzben'))
            ->addCreditNote(new ReceiptCreditNote(PaymentMethod::CreditCard->value, 5549.99));
    }

    private function minimalReceipt(): Receipt
    {
        $receipt = new Receipt;

        $receipt->header
            ->setPrefix('NYGTA')
            ->setPaymentMethod(PaymentMethod::Cash)
            ->setCurrency(Currency::HUF);

        $receipt->addItem(
            (new ReceiptItem)
                ->setName('Tanácsadás')
                ->setQuantity(1.0)
                ->setQuantityUnit('óra')
                ->setNetUnitPrice(10000.0)
                ->setVat(VatRate::Percent27->value)
                ->setNetPrice(10000.0)
                ->setVatAmount(2700.0)
                ->setGrossAmount(12700.0),
        );

        return $receipt;
    }

    private function reverseReceipt(): ReverseReceipt
    {
        $receipt = new ReverseReceipt;

        $receipt->header
            ->setReceiptNumber('NYGTA-2026-001')
            ->setPdfTemplate('A')
            ->setCallId('CALL-2');

        return $receipt;
    }

    private function receiptToSend(): Receipt
    {
        $receipt = new Receipt;

        $receipt->header->setReceiptNumber('NYGTA-2026-001');

        return $receipt
            ->setBuyer(new Buyer(email: 'vevo@example.com'))
            ->setSeller(new Seller(
                emailReplyTo: 'szamla@example.com',
                emailSubject: 'Nyugta értesítő',
                emailContent: 'Köszönjük a vásárlást!',
            ));
    }

    private function mplWaybill(): MplWaybill
    {
        $waybill = new MplWaybill('Budapest', '1234567890', 'Törékeny');
        $waybill->buyerCode = 'VEVO-1';
        $waybill->weight = '2.5';
        $waybill->service = 'K-TEL';
        $waybill->insuredValue = 1500.5;

        return $waybill;
    }

    private function pppWaybill(): PppWaybill
    {
        $waybill = new PppWaybill('Szeged', '2345678901', 'Csomagpont');
        $waybill->barcodePrefix = 'PPP';
        $waybill->barcodePostfix = '001';

        return $waybill;
    }

    private function sprinterWaybill(): SprinterWaybill
    {
        $waybill = new SprinterWaybill('Debrecen', '3456789012', 'Reggel');
        $waybill->id = 'SPR-1';
        $waybill->senderId = 'FELADO-1';
        $waybill->shipmentZip = '4000';
        $waybill->packetNumber = 2;
        $waybill->barcodePostfix = '002';
        $waybill->shippingTime = '1 nap';

        return $waybill;
    }

    private function transoflexWaybill(): TransoflexWaybill
    {
        $waybill = new TransoflexWaybill('Győr', '4567890123', 'Raklap');
        $waybill->id = 'TOF-1';
        $waybill->shippingId = 'SHIP-1';
        $waybill->packetNumber = 3;
        $waybill->countryCode = 'HU';
        $waybill->zip = '9000';
        $waybill->service = 'EXPRESS';

        return $waybill;
    }
}
