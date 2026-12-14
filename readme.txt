=== Zendry Pagamentos ===
Contributors: zendry
Tags: pix, credit card, woocommerce, payments, brazil
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Receive Pix and credit card payments in your WooCommerce store, straight into your Zendry account.

== Description ==

Zendry Pagamentos adds Pix and credit card to your WooCommerce checkout. The money goes to your Zendry account.

Pix:

* The customer chooses Pix, places the order and sees the QR Code and the Pix copy-and-paste code right away.
* The order page updates by itself when the payment is confirmed, and the order moves to "Processing".
* The QR Code has a validity you choose; without payment, the order is cancelled and the stock returns.
* Works with the block-based checkout and with the classic checkout, and with WooCommerce order tables (HPOS).
* A test key lets you place test orders and simulate the payment, with no real money.

Credit card:

* The customer chooses the credit card, places the order and pays on the secure Zendry payment page, in installments,
  with the bank's verification (3DS). The card number never passes through your store.
* Right after paying, the customer is sent back to the order page in your store, and the order moves to "Processing".
* You choose the maximum number of installments and who pays the installment interest.
* Your Zendry account must be enabled for card payments. The card uses the same API key as Pix.

How the payment is confirmed: when the plugin registers the payment notice, Zendry gives it a signing secret of its
own. A "Pix received" or "card approved" notice signed with that secret confirms the order at once. Any other notice,
the order page and the automatic check (every five minutes) make the plugin read the payment from the Zendry API with
your key, and only then mark the order as paid.

== Installation ==

1. You need an approved Zendry account. In the Zendry panel, menu Integrations, create an API key.
2. In WordPress, go to Plugins › Add New, search for "Zendry" and click Install and Activate.
3. Go to WooCommerce › Settings › Payments › Zendry – Pix, enable it and paste your API key.
4. Save. The plugin checks the key and registers the payment notice on your Zendry account.
5. For the credit card, go to WooCommerce › Settings › Payments › Zendry – Credit card, enable it and save.

The store currency must be Brazilian reais (BRL).

== Frequently Asked Questions ==

= Can I test without real money? =

Yes. Create a test key in the Zendry panel and paste it in the settings. Place an order with Pix and, on the order
screen in the admin, use the action "Simulate Pix payment (test key only)".

= Can I test the credit card without real money? =

Yes. With a test key, the Zendry payment page approves the card in a simulator, with no real charge.

= My store is not on the internet yet (localhost). Does it work? =

Yes. Zendry cannot send notices to a local store, so the payment is confirmed by the order page and by the automatic
check every five minutes.

= Where do I see what happened with an order? =

In the order notes. To see the communication with Zendry, turn on the debug log and open WooCommerce › Status › Logs
(source "zendry-pagamentos"). The API key is never written to the log.

== External services ==

This plugin connects to the Zendry API (https://finance.zendry.co/api/public/v1), the payment service of the Zendry
account that the store owner configures. It is needed to create and confirm Pix payments.

What is sent and when:

* When a customer places an order with Pix: the order total, a description with the order number and the store name,
  the order key (as reference) and the QR Code validity. No customer personal data is sent.
* When a customer places an order with credit card: the order total, a description with the order number and the
  store name, the order key (as reference), the maximum installments, who pays the installment interest, the payment
  page validity and the address of the order page in the store (where the customer comes back after paying). No
  customer personal data is sent by the store; the customer types the card and their details on the Zendry page.
* When the payment status is checked (order page, automatic check, notice from Zendry, admin actions): the charge id
  (Pix) or the payment link id (credit card).
* When the store owner saves the settings: the API key is checked and the store address that receives the payment
  notice (https://your-store/wp-json/zendry/v1/webhook) is registered on the owner's Zendry account.

Zendry: https://zendry.com — Terms of use: https://zendry.com/termos-de-uso/ — Privacy policy:
https://zendry.com/politica-de-privacidade/

== Third-party libraries ==

* qrcode 1.5.4 (MIT License, https://github.com/soldair/node-qrcode), bundled in assets/js/vendor/qrcode.js to draw the
  QR Code in the browser. The bundle is not minified; it is rebuilt by scripts/build-qrcode.sh in the source
  repository.

== Changelog ==

= 0.3.1 =
* Translations now come from translate.wordpress.org; the plugin no longer ships its own translation files.

= 0.3.0 =
* New: credit card, paid on the secure Zendry payment page, in installments, with the bank's verification (3DS). The customer comes back to the store right after paying, and the order is confirmed by the signed "card approved" notice.
* The payment notice also carries the card approvals. Stores already connected get it automatically the next time an administrator opens the dashboard.

= 0.2.0 =
* The payment notice is signed with a secret of this store's own, which Zendry gives the plugin when it registers the notice: a signed "Pix received" confirms the order at once, without reading the charge on the API.
* Stores connected with an earlier version get the new signed notice automatically (the old registration is replaced the next time an administrator opens the dashboard).
* Notices without a valid signature still only make the store read the charge on the API, as before.

= 0.1.4 =
* Reads the charge state from `state` (always in English); `status` comes in Portuguese for keys of the old contract.
* "Simulate Pix payment" no longer checks the order itself: the "Pix received" notice confirms it, as with a real payment.
* Debug log of every step of the notice.

= 0.1.3 =
* The "Pix received" notice arrives the moment the Pix is paid, which can be a moment before Zendry shows the charge as paid: the plugin looks again two seconds later and, if needed, once more a minute later.

= 0.1.2 =
* Follows Zendry's limit of one read per minute for the same charge: the payment is confirmed by the "Pix received" notice, and a charge read less than a minute ago is looked for in the list of paid charges.
* The order page checks the order itself every few seconds and reads Zendry at most every 30 seconds.

= 0.1.1 =
* Fix: the "Pix received" notice is now matched by its charge_id, so orders are confirmed the moment Zendry sends it.
* Tested with WooCommerce 11.3.

= 0.1.0 =
* First version: Pix with dynamic QR Code, automatic confirmation, test mode with simulated payment.
