# Release Notes

## [Unreleased](https://github.com/NETipar/szamlazzhu/compare/v3.1.1...HEAD)

## [v3.1.1](https://github.com/NETipar/szamlazzhu/compare/v3.1.0...v3.1.1) - 2026-12-26

Two fixes, one of them for the API key in error reports. The config and the migrations are unchanged, and so is the request XML.

### Fixed

- The API key no longer shows in stack traces. Error trackers that collect the arguments of the calls got it in readable form when a request failed, for example when szamlazz.hu could not be reached. The parameters that carry the key are marked with `#[SensitiveParameter]`, and the request XML goes to the HTTP client as a stream. Action: if your error tracker collects arguments, look for the key in its earlier reports of failed szamlazz.hu requests, and replace the key if you find it.
- A valid request is no longer refused with `Az összeállított XML nem érvényes` because of an earlier parse in the same process. The package took every error in the shared libxml buffer for its own, for example the ones that the HTML of an email template left behind in a queue worker.
- A text with a character that XML does not allow, such as a control character in the invoice comment, throws `XmlBuildException`, as documented. Before, the warning of PHP became an `ErrorException`. Action: only if you catch `ErrorException` for this case, catch `XmlBuildException` instead.

## [v3.1.0](https://github.com/NETipar/szamlazzhu/compare/v3.0.2...v3.1.0) - 2026-12-26

Guzzle 8 support, and fixes for cases where an application could lose the number of a document that szamlazz.hu had already issued. The config and the migrations are unchanged, and so is the request XML.

### Added

- Guzzle 8 is supported next to Guzzle 7: the package requires `guzzlehttp/guzzle` `^7.19.1||^8.8.1`. Laravel accepts Guzzle 8 from 13.26 on, Laravel 12 only Guzzle 7.
- PHP 8.6 is tested with Laravel 13.

### Changed

- The minimum Guzzle 7 version is 7.19.1 instead of 7.5, so the package is not installed next to a Guzzle affected by [GHSA-jxpx-53gf-mvvw](https://github.com/guzzle/guzzle/security/advisories/GHSA-jxpx-53gf-mvvw). Action: update with `composer update netipar/szamlazzhu --with-all-dependencies`. If your lock file holds an older Guzzle, the command without the flag keeps the current version of the package and reports no error. On Laravel 13 the flag may also move your application to Guzzle 8.
- A session or a file that cannot be stored is logged as a warning, to the default log channel of the application when `SZAMLAZZHU_LOG_CHANNEL` is not set. Before, nothing was logged without that setting. Everything else is still logged only to the configured channel.

### Fixed

- A PDF that cannot be saved (`SZAMLAZZHU_SAVE_PDF`, on by default) no longer fails the request. The document exists at szamlazz.hu by then, but the exception hid its number, and a retry could issue a second one. The result now holds the document number and the PDF. The same holds for the saved answer (`SZAMLAZZHU_SAVE_RESPONSE_XML`). Action: if you noticed a failed save by the exception, watch for the warning in the log, or store the content of `toPdf()` yourself.
- A session store that fails, such as an unreachable Redis, no longer fails the request, for the same reason. szamlazz.hu starts a new session with the next request.
- An answer that is not from szamlazz.hu, such as the error page of a proxy, no longer counts as a success in `deleteProforma()` and in the invoice requests answered in XML (`getInvoiceData()`, `SZAMLAZZHU_RESPONSE_TYPE=2`). It throws `ResponseException`. Action: if your tests fake these answers, give them a `szlahu_*` header, a `sikeres` element or a `szamla` document.
- `deleteProforma()` throws `ResponseException` with the szamlazz.hu error code and message when the refusal is only in the XML body. Before, it returned a successful response.

## [v3.0.2](https://github.com/NETipar/szamlazzhu/compare/v3.0.1...v3.0.2) - 2026-12-03

Two fixes for cases where the live Számla Agent answers differently from what the package expected.

### Fixed

- An invoice without a `Seller` is no longer refused. The agent schema requires the `elado` element, so the request now carries it empty when the invoice has no seller. Before, szamlazz.hu answered `Agent hiba: [57], XML beolvasási hiba` unless the invoice had a `Seller`.
- A failed invoice query now throws `ResponseException` instead of returning a successful response. szamlazz.hu answers a failed `getInvoiceData()`, for example for an unknown invoice number, with an error document in the XML body and no error header, and the package read the headers only. `$e->getCode()` is the szamlazz.hu error code, `7` for an unknown invoice. The same holds for every invoice request answered in XML (`SZAMLAZZHU_RESPONSE_TYPE=2`). Action: if you call `getInvoiceData()` for invoices that may not exist, catch `ResponseException` instead of checking `isSuccess()`.

## [v3.0.1](https://github.com/NETipar/szamlazzhu/compare/v3.0.0...v3.0.1) - 2026-12-03

Ported the official szamlazz.hu PHP SDK changes v2.12.5 → v2.12.7. Both fix how responses are read; the request XML is unchanged.

### Fixed

- Response XML is parsed with `LIBXML_NOCDATA` (SDK 2.12.6). Error codes and messages sent in CDATA were dropped, so a failed receipt threw `Agent hiba: [], ` without the code and the message.
- A failed taxpayer query with a CDATA message now throws `ResponseException` instead of a PHP `TypeError`.
- On an Agent error the `ResponseException` code is now the szamlazz.hu error code instead of 0, for example `$e->getCode() === 338` for a duplicate receipt call ID (SDK 2.12.7). A non-numeric code (NAV taxpayer query) gives 0.
- The exception message shows the original error code: a non-numeric taxpayer error code appears as, for example, `[INVALID_REQUEST]` instead of `[0]`. Action: only if you parse the message for the code, use `$e->getCode()` instead.

## [v3.0.0](https://github.com/NETipar/szamlazzhu/compare/v2.0.1...v3.0.0) - 2026-10-18

Ported the official szamlazz.hu PHP SDK changes v2.12.3 → v2.12.5 and rebuilt the package tooling on the `laravel package` skeleton.

### Changed (breaking)

- Laravel 10 and 11 are no longer supported; the package requires Laravel 12 or 13 (PHP 8.3+ is unchanged). Action: on Laravel 10/11 stay on `^2.0`, or upgrade Laravel first.
- Class constants are typed (for example `public const string SYSTEM_DOWN`). Action: only if you extend a package class and override one of its constants, give your constant the same type.
- The cached szamlazz.hu session is keyed by the sha256 hash of the API key instead of md5. Action: none; the first request after the upgrade opens a new session. With the `database` session driver the old rows stay in the sessions table and can be deleted.

### Added

- `InvoiceHeader::setSimpleItems()`: simplified items on the invoice image (`simpleItems`, SDK 2.12.4). Delivery notes and corrective invoices throw a `ValidationException` before the request is sent.
- `php artisan vendor:publish --tag=szamlazzhu` publishes the config and the sessions migration together; the migration is published with a fresh timestamp and has a `down()` method.

### Deprecated

- `InvoiceHeader::setProfitVat()` (`arresAfa`) and `Item::setPriceGapVatBase()` (`arresAfaAlap`): the official SDK removes them after 2027-02-15 (SDK 2.12.5). They still work; on PHP 8.4+ calling them triggers a deprecation notice.

### Fixed

- A response that cannot be converted to JSON now throws `ResponseException` instead of a PHP `TypeError`.

## [v2.0.1](https://github.com/NETipar/szamlazzhu/compare/v2.0.0...v2.0.1) - 2026-07-06

### Fixed

- `DatabaseSessionStoreTest` now forces the in-memory sqlite connection so the suite runs on Testbench 8 / Laravel 10 (its mysql default broke the CI leg); no runtime code changes

## [v2.0.0](https://github.com/NETipar/szamlazzhu/compare/v1.0.2...v2.0.0) - 2026-07-06

Ported the official szamlazz.hu PHP SDK changes v2.10.23 → v2.12.3 and added Laravel 13 support.

### Changed (breaking)

- Minimum PHP version raised from 8.2 to **8.3**
- Receipt header XML now emits `devizaarf` before `devizabank` (matches the `xmlnyugtacreate` XSD sequence; previous order violated the schema when both fields were set)

### Added

- **Laravel 13 support** (`illuminate/http`/`illuminate/support` `^13.0`, Orchestra Testbench 11, Pest 4); CI matrix now covers PHP 8.3–8.4 × Laravel 10–13
- `Language` enum: `Bulgarian` (`bg`), `Dutch` (`nl`), `Russian` (`ru`), `Slovenian` (`si`) — SDK 2.11.00
- Receipt creation with order number: `ReceiptHeader::setOrderNumber()` emits `rendelesSzam` — SDK 2.12.1
- Receipt lookup by order number: `getReceiptData()`/`getReceiptPdf()` accept a `LookupType` parameter — SDK 2.12.2
- Invoice data/PDF lookup by external invoice id: `LookupType::ExternalId` now sends `szamlaKulsoAzon`; blank external id throws `ValidationException` — SDK 2.12.3
- `LookupType::DocumentNumber` constant as a readable alias of `InvoiceNumber` for receipt lookups
- Publishable migration for the `database` session driver (`php artisan vendor:publish --tag=szamlazzhu-migrations`)
- `SZAMLAZZHU_SESSION_DISK` and `SZAMLAZZHU_SESSION_TABLE` env variables
- `composer test` and `composer lint` scripts

### Fixed

- Session config keys `session.cache_store`/`session.cache_prefix` were silently ignored by `SessionManager` (it read undocumented `store`/`prefix` keys); documented keys now win with legacy fallback
- The `SessionStore` container binding used a divergent driver factory; it now delegates to `SessionManager`
- Custom headers added via `Client::addCustomHeader()` were never sent with requests
- Malformed response bodies threw a raw `Exception` from `SimpleXMLElement`; they now throw `ResponseException`
- Namespace stripping in taxpayer responses no longer collapses whitespace inside text values
- `XmlBuilder` element renaming now only matches generated `item{N}`/`note{N}` collection keys instead of any key containing `item`/`note`
- Missing `declare(strict_types=1)` in the `Szamlazzhu` facade

### Internal

- `Client::buildSettings()` split into per-request-type builders (XSD-mandated element order documented in code)
- Unreachable reverse-document branches removed from `Client::buildXmlData()`; `Invoice::toReverseXmlArray()` and `Receipt::toReverseXmlArray()` are deprecated
- `ApiRequest` is now created via the injectable `ApiRequestFactory`
- Wire-format regression tests guard the settings element order

## [v1.0.2](https://github.com/NETipar/szamlazzhu/compare/v1.0.1...v1.0.2) - 2026-02-10

### Fixed

- Added `guzzlehttp/guzzle` as explicit dependency (required for Laravel 10 where `illuminate/http` only suggests it)
- Added `phpunit.xml.dist` for proper PHPUnit/Pest configuration in CI
- Fixed CI workflow: dropped PHP 8.1 from test matrix (Pint and Pest require 8.2+), separated Pint into dedicated job

## [v1.0.1](https://github.com/NETipar/szamlazzhu/compare/v1.0.0...v1.0.1) - 2026-02-10

### Added

- GitHub Actions CI workflow for automated testing (PHP 8.1–8.4, Laravel 10–12)
- Laravel Pint code style enforcement with Laravel framework preset
- Tests badge in README

## [v1.0.0](https://github.com/NETipar/szamlazzhu/releases/tag/v1.0.0) - 2026-02-10

Initial release based on the official szamlazz.hu PHP SDK v2.10.23.

### Features

- Generate invoices, pre-payment invoices, final invoices, and corrective invoices
- Generate receipts
- Generate proforma invoices and delivery notes
- Reverse (storno) invoices and receipts
- Record payments on invoices
- Query invoice and receipt data
- Download invoice and receipt PDFs
- Query taxpayer data (NAV)
- Delete proforma invoices

### Architecture

- PHP 8.1+ typed properties, enums, constructor promotion
- Laravel HTTP Client (replaces cURL)
- Laravel Storage facade for PDF/XML persistence
- Laravel Log facade for logging
- Driver-based session management (cache, file, database, null)
- Service Container singleton binding
- Full enum support: `PaymentMethod`, `Currency`, `Language`, `VatRate`, `LookupType`, `DocumentType`
- Structured exception hierarchy
- 84 tests, 242 assertions
