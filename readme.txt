=== EET 2.0 Sales Registration for WooCommerce ===
Contributors: jakubkasparek
Tags: woocommerce, eet, evidence trzeb, czech, sales registration
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Registers WooCommerce orders paid in person with the Czech tax authority under EET 2.0 (evidence tržeb), in force from 1 January 2027.

== Description ==

From 1 January 2027 Czech businesses must report every payment taken in person to the tax authority (Act No. 180/2026 Sb., "EET 2.0"). Cash is always reported; card and QR payments are reported when they are made face to face or in your shop.

Most e-shop payments are **not** reported: online card payments through a payment gateway, bank transfers, and cash on delivery collected by a postal service and transferred to your account. What an e-shop typically has to report are orders the customer pays when picking them up, or pays to the shop's own driver.

This plugin sends exactly those orders. You choose the payment methods (and optionally shipping methods) that mean "paid in person", and the order status you set when the customer pays. At that moment the plugin signs the sale with your certificate and sends it.

= Features =

* **Automatic registration** when an order paid by a selected payment method reaches the status you chose, or manually with a button in the order.
* **Reads the certificate as issued.** The .p12 file from the MOJE daně portal uses a legacy encryption that OpenSSL 3 refuses to open on many hostings. The plugin reads it anyway, with no conversion on your side.
* **Retries on its own.** If the tax authority does not answer, the order is saved normally and the sale is sent again within minutes. You are warned by e-mail and in the admin if a sale is still undelivered – the law allows 48 hours.
* **Refunds** of registered orders are sent as negative sales.
* **Verification mode** – send orders only as a test before going live; nothing is registered.
* **Connection check** with one click.
* **Overview of all sales** with status, confirmation code (POK), filters and CSV export.
* **EET column in the orders list** and a box in every order.
* **Setup checklist** that shows what is left before going live.
* **Certificate expiry warning** 30 days ahead.
* Private key stored encrypted in the database, never in the uploads folder.
* Compatible with High-Performance Order Storage (HPOS).
* Czech translation included.

= What is sent =

Only what the law requires: your taxpayer number (EIČ, taken from the certificate), the registration unit number, the cash register name, the receipt number (the order number), date and time, and the total amount. No customer data, no order items, no VAT breakdown.

= External service =

The plugin sends data to the Czech Financial Administration's sales registration service at `https://trzbyeet.gov.cz` – that is its purpose. A message is sent when an order qualifies for registration, when a registered order is refunded, and when you press the connection check. It contains the fields listed above. Service information: [eet.gov.cz](https://eet.gov.cz/). Privacy: [Financial Administration – personal data protection](https://financnisprava.gov.cz/cs/financni-sprava/gdpr).

Developers can switch to the authority's public playground (`https://pg.trzbyeet.gov.cz`) with `define( 'EETSR_PLAYGROUND', true );` or the `eetsr_endpoint` filter.

= Not legal or tax advice =

The plugin sends what you configure. Whether a particular payment falls under registration is for you and your accountant to decide.

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. In the MOJE daně portal report your registration units and create a cash-register certificate. Download the .p12 file and its password.
3. Go to **WooCommerce → EET 2.0 → Settings**, upload the certificate, fill in the unit number and choose the payment methods to register.
4. Press **Send a verification message**. When it succeeds, switch the mode to Live.

== Frequently Asked Questions ==

= Do I need this if customers only pay online? =

No. Payments made remotely – online card payments, bank transfers – are not registered.

= What about cash on delivery? =

Cash on delivery collected by a postal service and transferred to your account is not registered by you, according to the Financial Administration. If you deliver with your own driver, or the customer pays at your pick-up point, it is. Use the shipping method filter to separate the two.

= The certificate file cannot be opened elsewhere. Will it work here? =

Yes. The plugin has its own reader for the legacy format the tax authority uses.

= What happens when the tax authority is unreachable? =

The order is saved as usual. The sale waits in the overview and is sent again automatically, first after 5 minutes, then at growing intervals. The message keeps the original date and time of the sale.

= Does the customer get a receipt? =

EET 2.0 has no receipt duty. You can optionally show the confirmation code in order e-mails and in the customer account.

= Other currencies? =

Only orders in Czech crowns are registered in this version.

== Screenshots ==

1. Overview of registered sales with confirmation codes, filters and CSV export.
2. Settings: certificate, registration unit, payment and shipping methods, order status.
3. EET box in the order with the state of the sale and its confirmation code.
4. EET column in the orders list.

== Changelog ==

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.0.0 =
Initial release.
