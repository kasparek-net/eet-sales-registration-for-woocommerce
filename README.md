# EET 2.0 Sales Registration for WooCommerce

Registers WooCommerce orders paid in person with the Czech tax authority under EET 2.0 (Act No. 180/2026 Sb., in force from 1 January 2027). See [readme.txt](readme.txt) for the feature list.

## How it works

1. An order paid by one of the selected payment methods reaches the chosen status (or the admin presses the button in the order).
2. `EETSR_Registrar` stores a row in `{prefix}eetsr_sales` and `EETSR_Message` builds the SOAP message (interface 4.1) and signs its body: exclusive C14N, SHA-256 digest, RSA-SHA256, WS-Security.
3. `EETSR_Client` posts it to `https://trzbyeet.gov.cz/eet/services/EETServiceSOAP/v4`. A confirmation code (POK) marks the row as registered.
4. No answer, or a temporary error, leaves the row waiting. Action Scheduler retries after 5 minutes and then at doubling intervals up to an hour, with `prvni_zaslani="false"` and the original sale time.
5. Refunds of registered orders are sent as negative sales.

The certificate arrives from the MOJE daně portal as a legacy PKCS#12 file (certificates encrypted with 40-bit RC2). OpenSSL 3 cannot open it without the legacy provider, so `EETSR_Pkcs12` falls back to its own reader: BER/DER parser, PKCS#12 key derivation, RC2-CBC in PHP and 3DES through OpenSSL.

## Development

- Core tests (no WordPress): `php tests/core.php <dir> [--live]`, where `<dir>` holds the playground certificates from [CAEET_Playground_2026_v1.zip](https://eet.gov.cz/cs/o-eet/dokumenty-k-eet-2-0) and, one level up, `EETXMLSchema.xsd`. `--live` also sends messages to the playground.
- Integration tests: `wp eval-file tests/wp.php <dir>` on a site with WooCommerce and `define( 'EETSR_PLAYGROUND', true );`.
- Admin walk-through with screenshots: `PW=… WP=… node tests/shots.mjs <baseUrl> <outDir> <dir>`.
- Translations: `wp i18n make-pot . languages/eet-sales-registration-for-woocommerce.pot --exclude=tests`, add new strings to `languages/build-cs.py`, run it, then `msgfmt` and `wp i18n make-php languages`.
- `tests/` is not part of the release ZIP.

License: GPLv2 or later.
