# Changelog

## 1.0.74-beta.6 (2027-01-02)

**Fixes cloud backups to Google Drive and OneDrive that could switch themselves off.**

### Check after updating

- **If you use cloud backups to Google Drive or OneDrive,** go to **System → Settings → System**, open the **Backups** tab and check that they are still on. If they are off, enter and save the settings again, click **Connect**, then **Save & turn on**.

### Fixed

- **Cloud backups.** If the database connection dropped while a copy was being sent, the backup settings could be reset and the backups turned off. The settings now stay as you saved them.

## 1.0.74-beta.5 (2027-01-02)

**Two new features in ClientFence Pro: proof that a client agreed to your terms, and faster ticket replies.** They come with ClientFence Pro 1.0.50.

### Check after updating

- **ClientFence Pro 1.0.50 needs ClientFence 1.0.74-beta.5 or later.** Update ClientFence first, then the Pro modules.

### New in ClientFence Pro

- **Terms agreement on the order.** When a client ticks your Terms of Service box at checkout, the order page shows the date, the IP address and the links to your terms and privacy policy. Useful in a payment dispute. [Guide](https://clientfence.com/docs/pro/terms-agreement/) ([#212](https://github.com/cPFence/clientfence/issues/212))
- **Status and next page after a ticket reply.** Two lists next to **Post**: choose the status the ticket gets with your reply, and where you go next, such as the open tickets, the next open ticket or the client's page. [Guide](https://clientfence.com/docs/support/tickets/#status-and-next-page-after-a-reply)

### Fixed

- **Ordering on a phone.** The **Back to Top** button no longer covers the end of the **Place order** button. When a required field or the Terms of Service box is missed, the page now scrolls to it instead of leaving it hidden behind the bottom bar.

## 1.0.74-beta.4 (2027-01-01)

**Renewal Reminders in ClientFence Pro: clients get an email before a domain expires or a service renews.** You choose the days; it is off until you do. It comes with ClientFence Pro 1.0.49.

### New in ClientFence Pro

- **Renewal Reminders.** Emails to clients before a domain expires, after it has expired, and before a service or add-on renews. Set the days in the invoice settings; an empty field sends nothing. [Guide](https://clientfence.com/docs/pro/renewal-reminders/) ([#158](https://github.com/cPFence/clientfence/issues/158), [#236](https://github.com/cPFence/clientfence/issues/236))

### Fixed

- **Invoice numbers.** Saving the invoice settings while a new invoice was being issued could give two invoices the same number. The next number now only changes when you change it.
- **New email templates.** Templates of a module you switch on are in the **Email Templates** list right away, so you can edit or switch them off before the first email goes out.
- **Invoice PDFs on PHP 8.5.** An SVG logo loaded from another website is left out of the PDF again. Logos uploaded to your portal are not affected.

## 1.0.74-beta.3 (2027-01-01)

**Clients choose how to pay when they order a free trial, your logo is on quotes and account statements, and staff see only the buttons they can use.** A service that is set to end now says so in the client area. ClientFence Pro stays at 1.0.48.

### Check after updating

- **Your own PDF layout for quotes or statements.** If it already has a fixed logo, open one PDF and check that the logo does not show twice.

### Added

- **Payment choice with a free trial.** A client who orders a free trial and has no saved payment method now chooses one when more than one gateway can set up automatic payments. Before, the client always went to the first gateway.
- **Company logo on quotes and account statements.** Their PDFs show the same logo as your invoices. Brands keep their own PDF logos. [Guide](https://clientfence.com/docs/getting-started/company-and-branding/)

### Fixed

- **Services that are set to end.** The client area shows the end date and no longer offers **Renew Now** for them. They are not offered the same cancellation again.
- **Staff with few permissions.** Buttons, menu entries and links that only answered "no permission" are no longer shown. Staff who can manage promotions but not view products can now open orders and invoices. The order page shows the **Invoices** and **Support** tabs only to staff who may view them.
- **SVG logos on PDFs.** Some SVG logos came out black. They now keep their colors.
- **Staff API.** `order/create` and `order/update` accept numbers and true or false in `meta`.

## 1.0.74-beta.2 (2027-01-01)

**Three more integrations in ClientFence Pro: the Pay.nl payment gateway, and the domain registrars mijn.host and Oxxa.** They come with ClientFence Pro 1.0.48, together with a way to stop a scheduled cancellation. This beta also corrects the tax line on invoice PDFs.

### Check after updating

- **ClientFence Pro 1.0.48 needs ClientFence 1.0.74-beta.2 or later.** Update ClientFence first, then the Pro modules.

### New in ClientFence Pro

- **Pay.nl.** Take iDEAL, Wero, cards and the other methods of your Pay.nl account, with refunds from the invoice. [Guide](https://clientfence.com/docs/pro/payment-gateways/#set-up-paynl)
- **mijn.host.** Register and transfer domains from ClientFence, with name servers, contacts, lock and transfer code. mijn.host renews the domains by itself. [Guide](https://clientfence.com/docs/pro/domain-registrars/#mijnhost)
- **Oxxa.** Register, transfer and renew domains, and bring in your Oxxa prices with the price import. [Guide](https://clientfence.com/docs/pro/domain-registrars/#oxxa)
- **Stop a scheduled cancellation.** A client who changes their mind keeps the service with one click until its end date, and staff can stop the cancellation too. [Guide](https://clientfence.com/docs/products-and-orders/cancellation-requests/#keep-a-service-after-the-cancellation-is-accepted)

### Added

- **Scheduled cancellations in view.** **Orders → Cancellation Requests** lists the services that end with their current period, and the order page shows the end date.

### Fixed

- **Tax on invoice PDFs.** The tax line names the tax once, for example **VAT 21%**. Before, it said **VAT 21% Tax**.
- **Accepted Currencies on a payment gateway.** Clear the whole selection to accept every currency again. Before, the old selection stayed.

## 1.0.74-beta.1 (2027-01-01)

**In-depth review of the whole code, two billing fixes to install soon, a Cloudflare proxy switch for your DNS clients, and ticket status right from the ticket.** We went through the code of ClientFence and ClientFence Pro, nearly 2,000 files, and fixed 24 problems. Wallet top-ups are no longer charged to a saved card by themselves, and deleting a Stripe or PayPal subscription now stops it there too.

### Check after updating

- **Subscriptions you deleted earlier.** Before this version, **Delete** removed a subscription only from ClientFence. Look in Stripe and PayPal for subscriptions that should have ended, and cancel them there.
- **Keep Orders Updated on downloadable products.** If you never chose an answer, the page showed **Yes** but nothing was updated. It now works as **Yes**: a new file also goes to the existing orders. Choose **No** on the products where you do not want that; a saved **No** now shows as **No**.
- **ClientFence Pro 1.0.47 needs ClientFence 1.0.74-beta.1 or later.** Update ClientFence first, then the Pro modules.

### New in ClientFence Pro

- **Cloudflare proxy per DNS record.** On DNS hosting products at Cloudflare, clients can turn the proxy (orange cloud) on or off for each A, AAAA and CNAME record, and the list shows which ones use it. You turn this on per product. [Guide](https://clientfence.com/docs/pro/dns-providers/#let-clients-turn-the-cloudflare-proxy-on-or-off) ([#232](https://github.com/cPFence/clientfence/issues/232))

### New in the free version

- **Ticket status from the ticket itself.** Select the status at the top of a ticket and choose another one. A reply you are still typing stays in the box. [Guide](https://clientfence.com/docs/support/tickets/#ticket-statuses) ([#233](https://github.com/cPFence/clientfence/issues/233))

### Fixed

Invoices and payments

- **Wallet top-ups.** An unpaid **Add Funds** invoice is no longer charged to the client's saved card on its due date.
- **Deleting a subscription.** ClientFence first cancels it at Stripe or PayPal, and keeps it when they refuse. [Guide](https://clientfence.com/docs/clients-and-billing/subscriptions/)
- **Part-paid invoices.** The client can pay only what is left. Before, choosing a subscription asked for the full price again.
- **Credit already used for an invoice.** Staff can no longer remove credit that is set aside for an unpaid invoice.
- **Canceled services.** When a service is canceled, its renewal line also goes from an invoice that has other charges on it.
- **Promotions.** A percentage discount follows the new price when the options of an order change, and a promotion that staff add to a domain renewal uses the renewal price.
- **WHMCS import: Payment Pending invoices.** They are not charged to a saved card or PayPal account by themselves, because the first payment may still arrive. [Guide](https://clientfence.com/docs/getting-started/import-from-whmcs/)

Cart and orders

- **Cart and Google sign-in.** A visitor who signs in with Google keeps their cart.
- **Two plans of the same kind in the cart.** Removing one no longer removes the add-ons of the other.
- **Order expiry time.** Saving an order without changing its expiry date keeps the time too.
- **Order form fields.** Form Builder refuses a new field name that orders use themselves. Before, the client's answer was lost.
- **Upload New File for This Order.** The button on downloadable orders works.
- **Company name at the registrar.** A company the client removed from the domain contact is no longer sent.
- **Domains on the Custom registrar.** Renewing or syncing a domain keeps its registration date.

Tickets

- **Automatic replies.** An auto responder or escalation reply no longer sets the ticket to **On Hold**, so it does not close before your team has answered.
- **Email import.** Text after a picture is kept, and links in emails that are HTML only show their address.
- **Quote Reply.** The quote is added below what the client already wrote.
- **Source view.** Text typed in the editor's Source view is sent with the ticket.

Libraries

- **TCPDF.** Updated to the latest version for stronger security.

ClientFence Pro

- **MXroute.** A plan change the account cannot take is refused before the client pays.
- **vCenter.** A second server with a name that is already taken gets a short ending, so it no longer fails.
- **Multi-Brand.** A brand limited to some product categories shows its add-ons again.
- **Removing ClientFence Pro.** While a Pro gateway, registrar or control panel is still in use, nothing is switched off.

## 1.0.73 (2026-12-31)

**15 more control panels and 16 more payment gateways in ClientFence Pro, and your existing DNS zones brought in.** Sell hosting on Virtualmin, ISPConfig, Webuzo, aaPanel, ispmanager and 10 more. Take payments with Checkout.com, Viva.com, Przelewy24, PayTR, CoinPayments and 11 more. In the free version: a start page for visitors, add-ons on staff orders, and a WHMCS import that brings saved cards and PayPal accounts.

### Check after updating

- **ClientFence Pro 1.0.46 needs ClientFence 1.0.73.** Update ClientFence first, then the Pro modules.
- **Servers you imported from WHMCS earlier.** If such a hosting server is still off, ClientFence does not suspend, cancel or change its accounts anymore. If you already run it from ClientFence, switch it on.
- **MXroute accounts you imported earlier (Pro).** If the MXroute account has more domains, the client now sees all of them, with their mailboxes. Check that they all belong to this client.
- **DNS Providers (Pro).** If it shows **Off** on the ClientFence Pro page, switch it on to use existing zones, the import and the cancel setting.
- **Amazon Route 53 (Pro).** For the connection test and existing zones, add two permissions to your IAM policy: `route53:ListHostedZonesByName` and `route53:GetHostedZone`. [Guide](https://clientfence.com/docs/pro/dns-providers/#set-up-an-amazon-route-53-product)
- **Your own copy of the network issue email.** If you changed this template, replace `{{ issue.description }}` with `{{ issue.description|markdown_to_html }}`, or clients see the formatting marks.
- **Email changed: DNS hosting canceled.** It now says the order was canceled, because the zone may be kept. If you customized `mod_servicednshosting_canceled`, open it in Settings > Email > Email Templates and click **Reset** to use the new version.

### New in ClientFence Pro

- **Hosting Panels: 15 more control panels.** Sell hosting on 20i, aaPanel, AdminBolt, ApisCP, Froxlor, InterWorx, ISPConfig, ispmanager, KeyHelp, LiveConfig, PanelAlpha, SolidCP, SPanel, Virtualmin and Webuzo. ClientFence creates, suspends, upgrades and cancels the accounts from the order. [Hosting panels guide](https://clientfence.com/docs/pro/hosting-panels/)
- **Payment Gateways: 16 more.** Barion, Billplz, Blockonomics, Checkout.com, CoinPayments, Duitku, Nexi Checkout, PayMongo, Payrexx, Paysera, PayTR, Pesapal, Przelewy24, Webpay Plus (Transbank), Viva.com and wallee with PostFinance Checkout. [Payment gateways guide](https://clientfence.com/docs/pro/payment-gateways/)
- **Link an existing DNS zone.** On **Add New Order**, use a zone that is already at your DNS provider instead of creating it. Pick it from a list or type its name. Works with all 8 DNS providers. [Guide](https://clientfence.com/docs/pro/dns-providers/#use-zones-that-already-exist)
- **Import DNS zones.** Tick many zones, choose a client for each, and they become active orders, with no invoice for the first period and no message to the client.
- **Keep or delete zones on cancel.** Each DNS product can keep all zones, delete all, or delete only the ones ClientFence created. Your existing products work as before. [Guide](https://clientfence.com/docs/pro/dns-providers/#choose-what-happens-to-zones-on-cancel)
- **Cloudflare account per order.** Choose the account on **Add New Order**, so one product can serve several Cloudflare accounts.
- **MXroute accounts with several domains.** When you import an MXroute account that has more than one domain, the client can choose each of them on the **Email** and **Mail DNS** tabs. [Email hosting guide](https://clientfence.com/docs/pro/email-hosting/#mxroute) ([#220](https://github.com/cPFence/clientfence/issues/220))

### New in the free version

- **Start page for visitors.** A welcome box with **Sign in** and **Register**, small cards for the store, a new ticket, the knowledge base and the network status, and your four latest posts. Each card shows only while that part is open to visitors. To use it, set **Enable Dashboard for Guests** to **Yes** in the theme settings. [Client theme guide](https://clientfence.com/docs/getting-started/client-theme/#the-start-page-for-visitors)
- **Add-ons on Add New Order.** Staff can choose a product's add-ons while they create an order for a client, with the billing cycle and quantity. [Add-ons guide](https://clientfence.com/docs/products-and-orders/addons-and-promotions/#add-ons-on-a-new-order-staff-create)
- **WHMCS import: PayPal Payments and Stripe Dynamic Payments.** Their services, invoices and payments now go to your PayPal and Stripe gateways by themselves. [Import from WHMCS](https://clientfence.com/docs/getting-started/import-from-whmcs/)
- **WHMCS import: saved payment methods.** With the new option **Saved payment methods**, the accounts your clients saved in PayPal Payments and the cards they saved in WHMCS's **Stripe** gateway come over too, so their renewals are paid without saving them again. [Guide](https://clientfence.com/docs/getting-started/import-from-whmcs/#saved-paypal-accounts-and-stripe-cards)
- **Test the DNS connection.** **Update and Test Connection** on a DNS product checks your API access. [Guide](https://clientfence.com/docs/hosting-and-domains/dns-hosting/#create-the-product)
- **Formatting and links in network issues.** The description takes bold text, lists and links, on the status page and in the email. ([#226](https://github.com/cPFence/clientfence/issues/226))
- **News sections.** The **Section** field suggests the sections you already use. ([#225](https://github.com/cPFence/clientfence/issues/225))

### Changed

- **Pro choices in the staff lists.** Without a Pro licence, Super Administrators also see the control panels, payment gateways, registrars, product types and DNS providers of ClientFence Pro, greyed out. Clients and visitors never see them. [ClientFence Pro guide](https://clientfence.com/docs/pro/clientfence-pro/#pro-choices-in-the-usual-lists)
- **WHMCS import plan.** It now names the panels, gateways and registrars you use that need ClientFence Pro.

### Fixed

- **Payment fee in the order summary.** The cart and the checkout show the payment method's fee on its own line, so clients see why the total went up. [Guide](https://clientfence.com/docs/clients-and-billing/gateway-fees/#what-clients-see) ([#227](https://github.com/cPFence/clientfence/issues/227))
- **Tax-exempt clients.** When your prices include tax, the summary shows the amount taken off as **Tax Exempt**. [Guide](https://clientfence.com/docs/clients-and-billing/taxes-and-credit-notes/#set-up-tax)
- **Account credit and unfinished payments.** When a client left the payment page, or the payment was still pending, that attempt could make ClientFence pay the invoice from the client's account credit. An unfinished payment no longer does that.
- **Servers from a WHMCS import.** Until you switch an imported hosting server on, ClientFence no longer creates, suspends, cancels or changes any account on it. Before, overdue services could still be suspended on it, also from a test site.
- **WHMCS import: Authorize.net, 2Checkout and TPP Wholesale.** The import now matches them with the ones in ClientFence Pro, for services, invoices, payments and domains.
- **Import page in other languages.** The warning about existing data and the step names are now translated, and the numbers read correctly in Arabic.
- **Spaceship and clients in India.** Registrations and transfers no longer fail with "Invalid contact data" because of the state. If Spaceship refuses another field, the error names it.
- **Retrying a failed domain order.** A retry now sends the client's current details, so correcting the profile helps.
- **House numbers at Openprovider, and at TransIP in Pro.** Addresses like "324, Main St" or "No.324" now work.
- **Orders without a service.** If staff set an order to Active by hand, its page now says why nothing was set up and what to do. [Guide](https://clientfence.com/docs/products-and-orders/orders/#edit-order)
- **Generated hosting passwords.** They no longer contain a hyphen, which some control panels misread.
- **Addresses with a slash at the end.** Client area pages and your own redirects open with it too, for example `/tos/`. ([#228](https://github.com/cPFence/clientfence/issues/228))
- **Country names.** Visitors see the country names in their own language again, also after staff save the **Countries** tab in the system settings. If yours are in the wrong language now, open that tab in that same language and save it once. ([#222](https://github.com/cPFence/clientfence/issues/222))
- **Ticket, order and transaction lists.** After you click one of the numbers at the top, the status in the filter panel now matches the list.
- **News on the client dashboard.** The preview no longer shows formatting marks such as `**`.
- **Live Chat (Pro).** When you answer from the Live Chat page, a ticket that is **In Progress** stays In Progress.
- **WhatsApp template texts (Pro).** Each suggested text now ends with a full sentence, because Meta refuses a text that ends with a variable or has too many variables for its length. [Guide](https://clientfence.com/docs/pro/sms-whatsapp/)

## 1.0.73-beta.4 (2026-12-31)

**The order summary now explains the whole amount.** Clients see the payment fee and the tax taken off before they place the order.

### Fixed

- **Payment fee in the summary.** The cart and the checkout show the payment method's fee on its own line, so clients see why the total went up. [Guide](https://clientfence.com/docs/clients-and-billing/gateway-fees/#what-clients-see) ([#227](https://github.com/cPFence/clientfence/issues/227))
- **Tax-exempt clients.** When your prices include tax, the summary shows the amount taken off as **Tax Exempt**. [Guide](https://clientfence.com/docs/clients-and-billing/taxes-and-credit-notes/#set-up-tax)
- **Addresses with a slash at the end.** Client area pages and your own redirects open with it too, for example `/tos/`. ([#228](https://github.com/cPFence/clientfence/issues/228))
- **Orders without a service.** If staff set an order to Active by hand, its page now says why nothing was set up and what to do. [Guide](https://clientfence.com/docs/products-and-orders/orders/#edit-order)

## 1.0.73-beta.3 (2026-12-31)

**Bring your existing DNS zones into ClientFence.** ClientFence Pro links them to orders or imports many at once, at all 8 DNS providers.

### New in ClientFence Pro

- **Link an existing DNS zone.** On **Add New Order**, use a zone that is already at your DNS provider instead of creating it. Pick it from a list or type its name. [Guide](https://clientfence.com/docs/pro/dns-providers/#use-zones-that-already-exist)
- **Import DNS zones.** Tick many zones, choose a client for each, and they become active orders, with no invoice for the first period and no message to the client.
- **Keep or delete zones on cancel.** Each DNS product can keep all zones, delete all, or delete only the ones ClientFence created. Your existing products work as before. [Guide](https://clientfence.com/docs/pro/dns-providers/#choose-what-happens-to-zones-on-cancel)
- **Cloudflare account per order.** Choose the account on **Add New Order**, so one product can serve several Cloudflare accounts.

### New

- **Test the DNS connection.** **Update and Test Connection** on a DNS product checks your API access. [Guide](https://clientfence.com/docs/hosting-and-domains/dns-hosting/#create-the-product)
- **Formatting and links in network issues.** The description takes bold text, lists and links, on the status page and in the email. ([#226](https://github.com/cPFence/clientfence/issues/226))
- **News sections.** The **Section** field suggests the sections you already use. ([#225](https://github.com/cPFence/clientfence/issues/225))

### Fixed

- **Spaceship and clients in India.** Registrations and transfers failed with "Invalid contact data", because Spaceship wants the state as a code. ClientFence now sends the code, and the error names the refused field.
- **Retrying a failed domain order.** A retry now sends the client's current details. Before, it sent the old ones, so correcting the profile did not help.
- **House numbers at Openprovider.** Addresses like "324, Main St" or "No.324" are no longer refused.

### Action needed

- **ClientFence Pro 1.0.45 needs ClientFence 1.0.73-beta.3.** Update ClientFence first, then the Pro modules.
- **Your own copy of the network issue email.** If you changed this template, replace `{{ issue.description }}` with `{{ issue.description|markdown_to_html }}`, or clients see the formatting marks.
- **DNS Providers (Pro).** If it shows **Off** on the ClientFence Pro page, switch it on to use existing zones, the import and the cancel setting.
- **Amazon Route 53 (Pro).** For the connection test and existing zones, add two permissions to your IAM policy: `route53:ListHostedZonesByName` and `route53:GetHostedZone`. [Guide](https://clientfence.com/docs/pro/dns-providers/#set-up-an-amazon-route-53-product)

## 1.0.73-beta.2 (2026-12-30)

**A new start page for your visitors.** People who are not signed in get quick links to your store and support, and your latest news.

### New

- **Start page for visitors.** A welcome box with **Sign in** and **Register**, small cards for the store, a new ticket, the knowledge base and the network status, and your four latest posts. Each card shows only while that part is open to visitors. To use it, set **Enable Dashboard for Guests** to **Yes** in the theme settings. [Client theme guide](https://clientfence.com/docs/getting-started/client-theme/#the-start-page-for-visitors)
- **Add-ons on Add New Order.** Staff can choose a product's add-ons while they create an order for a client, with the billing cycle and quantity. [Add-ons guide](https://clientfence.com/docs/products-and-orders/addons-and-promotions/#add-ons-on-a-new-order-staff-create)

### Changed

- **Pro choices in the staff lists.** Without a Pro licence, Super Administrators also see the control panels, payment gateways, registrars, product types and DNS providers of ClientFence Pro, greyed out. Clients and visitors never see them. [ClientFence Pro guide](https://clientfence.com/docs/pro/clientfence-pro/#pro-choices-in-the-usual-lists)
- **WHMCS import.** The plan now names the panels, gateways and registrars you use that need ClientFence Pro. [Import from WHMCS](https://clientfence.com/docs/getting-started/import-from-whmcs/)

### Fixed

- **Servers from a WHMCS import.** Until you switch an imported hosting server on, ClientFence no longer creates, suspends, cancels or changes any account on it. Before, overdue services could still be suspended on it, also from a test site.
- **WHMCS import: Authorize.net, 2Checkout and TPP Wholesale.** WHMCS has other names for them, so the import did not match them with the ones in ClientFence Pro. It now does, for services, invoices, payments and domains.
- **Import page in other languages.** The warning about existing data and the step names are now translated, and the numbers read correctly in Arabic.
- **Country names.** Visitors see the country names in their own language again, also after staff save the **Countries** tab in the system settings. If yours are in the wrong language now, open that tab in that same language and save it once. ([#222](https://github.com/cPFence/clientfence/issues/222))
- **News on the client dashboard.** The preview no longer shows formatting marks such as `**`.

## 1.0.73-beta.1 (2026-12-30)

**15 more control panels and 16 more payment gateways in ClientFence Pro.** Sell hosting on Virtualmin, ISPConfig, Webuzo, aaPanel, ispmanager and 10 more, and take payments with Checkout.com, Viva.com, Przelewy24, PayTR, CoinPayments and 11 more. Your clients can also manage several domains in one MXroute account.

### Check after updating

- **ClientFence Pro 1.0.44 needs ClientFence 1.0.73.** Update ClientFence first, then the Pro modules.
- **MXroute accounts you imported earlier.** If the MXroute account has more domains, the client now sees all of them, with their mailboxes. Check that they all belong to this client.

### New in ClientFence Pro

- **Hosting Panels: 15 more control panels.** Sell hosting on 20i, aaPanel, AdminBolt, ApisCP, Froxlor, InterWorx, ISPConfig, ispmanager, KeyHelp, LiveConfig, PanelAlpha, SolidCP, SPanel, Virtualmin and Webuzo. ClientFence creates, suspends, upgrades and cancels the accounts from the order. [Hosting panels guide](https://clientfence.com/docs/pro/hosting-panels/)
- **Payment Gateways: 16 more.** Barion, Billplz, Blockonomics, Checkout.com, CoinPayments, Duitku, Nexi Checkout, PayMongo, Payrexx, Paysera, PayTR, Pesapal, Przelewy24, Webpay Plus (Transbank), Viva.com and wallee with PostFinance Checkout. [Payment gateways guide](https://clientfence.com/docs/pro/payment-gateways/)
- **MXroute accounts with several domains.** When you import an MXroute account that has more than one domain, the client can choose each of them on the **Email** and **Mail DNS** tabs. [Email hosting guide](https://clientfence.com/docs/pro/email-hosting/#mxroute) ([#220](https://github.com/cPFence/clientfence/issues/220))

### Changed

- **WHMCS import: PayPal Payments and saved payment methods.** Services, invoices and payments of WHMCS's **PayPal Payments** and **Stripe Dynamic Payments** gateways now go to your PayPal and Stripe gateways by themselves. With the new option **Saved payment methods**, the PayPal accounts and Stripe cards your clients saved in WHMCS come over too, so their renewals are paid without saving them again. [Import from WHMCS](https://clientfence.com/docs/getting-started/import-from-whmcs/)

### Fixed

- **Account credit and unfinished payments.** When a client left the payment page, or the payment was still pending, that attempt could make ClientFence pay the invoice from the client's account credit. An unfinished payment no longer does that.
- **Generated hosting passwords.** They no longer contain a hyphen, which some control panels misread.
- **Ticket, order and transaction lists.** After you click one of the numbers at the top, the status in the filter panel now matches the list.
- **Live Chat (Pro).** When you answer from the Live Chat page, a ticket that is **In Progress** stays In Progress.

## 1.0.72 (2026-12-30)

Live Chat, Ideas & Roadmap, a Flarum forum connection, Automatic KYC, Dedicated Server Manager, SMS and WhatsApp messages, License Reseller, six more mail servers and services, VirtFusion, Virtualizor, SolusVM, Netistrar, Kashier and Mercado Pago in ClientFence Pro. In the free version: a purchase limit per client, an In Progress status, picture previews, files and secrets from your staff in tickets, news sections, OpenPanel with plan imports, linked accounts and disk usage, bank debits charged earlier than cards if you want, and a full review of Openprovider.

**Security review and hardening.** Before this release, ClientFence and its Pro modules went through in-depth security reviews, and we strengthened the code where it was needed. 14 of the libraries ClientFence is built on, such as Symfony and Twig, have their security updates.

### Check after updating

- **Canceled domains are not deleted at the registrar anymore.** With some registrars, canceling or deleting a domain order deleted the domain there at once. Now it stays registered until it expires, and ClientFence turns its automatic renewal off where the registrar's API can do that. For the other registrars, and for orders you canceled before this update, check automatic renewal in the registrar's panel. [Registrars guide](https://clientfence.com/docs/hosting-and-domains/registrars/#cancelled-domains)
- **Openprovider: check the due dates of domains you already sold.** For some extensions, Openprovider wants the renewal some days before the domain expires. New registrations are now due on that day. For older orders, compare **Next Due Date** with **Domain Expiry**, or turn on **Sync Next Due Date** on the **Sync** tab of **System → Domain Registration**. That switch counts for the domains of every registrar. [Domains guide](https://clientfence.com/docs/hosting-and-domains/domains/#set-the-next-due-date-from-domain-expiry)
- **Overdue starts one day later.** An invoice is overdue from the day after its due date, not on the due date. The Overdue list, the badges, the dashboard and the aging report follow this. The days of your reminders, suspensions and cancellations do not change.
- **Dates follow your store's time zone.** Due, paid, renewal and expiry dates show the same day to staff and clients in every country. Check **Timezone** on the **Localization** tab of **System → Settings → System**.
- **Write prices with a dot.** A price such as `19,99` is now refused with a message: type `19.99`. Before, a product price or a promotion was cut without a warning, so `19,99` was saved as `19` and `1,234.50` as `1`. In other fields, such as the price of an order or a domain extension, the browser dropped the comma and `15,50` was saved as `1550`. If you type prices with a comma, check your products and promotions once.
- **Your staff can now send secrets in tickets.** The two settings that let clients add server access details and other secrets now also let your staff do it. If they are on, staff who may reply see the new form at once. You find them under **Ticket Secrets** in the support settings. [Ticket secrets guide](https://clientfence.com/docs/support/ticket-secrets/)
- **OpenPanel: older accounts may lack their domain.** Until now, ClientFence made the account in OpenPanel without the domain of the order. If it is still missing there, add it in OpenPanel: **Sync** and the client's **Overview** need it. New accounts get their domain by themselves. Also select **Test Connection** on each OpenPanel server once. A hosting plan you made by hand needs the same name as the plan in OpenPanel. [OpenPanel guide](https://clientfence.com/docs/hosting-and-domains/openpanel/)
- **Stripe subscriptions: look for refused first charges.** Before, a subscription whose first charge was refused stayed in ClientFence, although no money came. If you use Stripe subscriptions, compare **Invoices > Subscriptions** with Stripe. Stores that charge saved cards are not affected.
- **New tickets you open for a client.** They now wait for a staff reply like any other open ticket. They do not close by themselves while they are open, and your escalation rules for open tickets apply to them. The same goes for tickets opened through the API without a status. Tickets that are already On Hold stay On Hold.
- **Clients now see the section of a news post.** It shows on the news page and on the post. If you used the **Section** field for internal notes, open those posts in **Support > Announcements** and change or empty it.
- **Email templates changed: "Invoice #%number% is ready", "Payment reminder: invoice #%number%" and "Automatic payment failed: invoice #%number%".** They leave out the due date when an invoice has none. The reminder of a late invoice no longer says in its preview line that the invoice "is due" on a past day. If you customized one, it keeps your text: open it in Settings > Email > Email Templates and click **Reset** to use the new version.
- **Four ticket emails changed.** They leave out the ticket link for a guest while **Guest Tickets** are off, because the page is closed to them then. In the list they are called "[Ticket #]"; search by action code: `mod_support_ticket_open`, `mod_support_ticket_staff_open`, `mod_support_ticket_staff_reply` and `mod_support_ticket_staff_close`. The staff reply also has the notice that a secret is waiting on the ticket, and the two staff emails (`mod_support_ticket_staff_open` and `mod_support_ticket_staff_reply`) show the new In Progress status. If you customized one, click **Reset** to use the new version.
- **Four domain emails changed: active, suspended, reactivated and transfer completed.** The first three name the domain itself instead of the name of the order. The first one also has a text for a registration that still waits at the registrar, and shows the registration date the registrar reports. The active and the transfer email say what the domain renews at, or that it renews free with its hosting plan. The codes are `mod_servicedomain_activated`, `mod_servicedomain_suspended`, `mod_servicedomain_unsuspended` and `mod_servicedomain_transfer_completed`. If you customized one, it keeps your text: click **Reset** to use the new version.
- **Five "... is ready" emails changed: hosting account, license, API key, download and custom service.** The **Billing** row shows the renewal price with the promotion, when the promotion also counts at renewals. The codes are `mod_servicehosting_activated`, `mod_servicelicense_activated`, `mod_serviceapikey_activated`, `mod_servicedownloadable_activated` and `mod_servicecustom_activated`. If you customized one, it keeps your text: open it in Settings > Email > Email Templates and click **Reset** to use the new version. In ClientFence Pro, the email for a VPS changed in the same way.
- **Emails with a version in another language.** If you added your own version of one of these emails for a language, it also keeps your text, and **Reset** does not change it. Remove it, or add the new parts to it. [Email templates guide](https://clientfence.com/docs/support/email-templates/#send-a-template-in-other-languages)
- **Prepaid usage: one invoice a month.** With Usage billing in ClientFence Pro, clients no longer get an invoice and an email for every day or hour. Credit is still taken daily or hourly, and one invoice for the month comes on the 1st. Unpaid daily invoices from before the update stay open. Clients with little credit get an email from the first day: change or turn it off in the Usage billing settings. Staff who are not super administrators need the **Manage settings** permission of Usage billing for that page.
- **Usage billing: a new price of a usage metric counts from when you save it.** Usage before that keeps the old price, on prepaid and postpaid products. Before, a price change could apply to the whole month. Disk and bandwidth overage does not change: it uses the rates set when the month is read, on its last day.
- **Proxmox and vCenter VPS: some plan changes are now refused.** In ClientFence Pro, a client can no longer pay for a plan whose template has other CPU, memory or disk than their server. Before, they paid and the server kept its old size. Plans with the same resources can still be changed. If you resize servers yourself, do that first, then change the plan. [VPS guide](https://clientfence.com/docs/pro/vps/#upgrades-and-downgrades)
- **Promotions imported from WHMCS that name an add-on.** They now give their discount on that add-on; before, they took nothing off. Check them under **Products → Product Promotions**.
- **Nginx only: three rules changed.** The rule for private files now also refuses `.orig`, `.save` and `.swp` files, and the old addresses `/cart.php` and `/bb-ipn.php` work. Copy them from the guide into your server configuration. [Nginx guide](https://clientfence.com/docs/getting-started/nginx/)
- **ClientFence Pro 1.0.43 needs ClientFence 1.0.72.** Update ClientFence first, then the Pro modules.

### New in ClientFence Pro

ClientFence Pro 1.0.43 is available. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **Ideas & Roadmap.** Clients suggest ideas and vote in your client area. You answer them, see what the voters pay you each month, link a ticket to an idea and show a roadmap of what is planned, in progress and done. [Ideas & Roadmap guide](https://clientfence.com/docs/pro/ideas-roadmap/)
- **Flarum forum.** Clients sign in to your Flarum forum with their client area account, and their active services put them in the forum groups you choose. When no service for a group is active anymore, the group goes. [Flarum guide](https://clientfence.com/docs/pro/flarum-forum/)
- **Live Chat.** Put a chat window on your portal and your own website. Every chat is a support ticket, staff answer on one page, and an answer the visitor did not see goes out by email. You choose who can chat. [Live Chat guide](https://clientfence.com/docs/pro/live-chat/)
- **Automatic KYC.** A client who orders shows an ID at a verification provider before paying. Works with Didit, Stripe Identity, Sumsub, Veriff, iDenfy, ComplyCube, Persona, Onfido and Shufti, for all products or the ones you choose. ([#144](https://github.com/cPFence/clientfence/issues/144)) [Automatic KYC guide](https://clientfence.com/docs/pro/automatic-kyc/)
- **Dedicated Server Manager.** Sell dedicated servers from Hetzner, OVHcloud, Leaseweb or your own rack, with ClientFence Business. Your staff assign a server to the paid order. The client restarts, reinstalls and manages a Hetzner, OVHcloud or Leaseweb server from the client area, and sees the details of a server from your own rack. ([#114](https://github.com/cPFence/clientfence/issues/114)) [Dedicated servers guide](https://clientfence.com/docs/pro/dedicated-servers/)
- **SMS and WhatsApp.** Send clients messages about invoices, services, domains and tickets by SMS and WhatsApp, and tell your staff about new orders, tickets and failed actions. Works with WhatsApp Business and eight SMS providers, such as Twilio, Vonage and Unifonic. Clients agree with a box at sign-up or on their profile. Bulk messages come with ClientFence Business. ([#117](https://github.com/cPFence/clientfence/issues/117)) [SMS and WhatsApp guide](https://clientfence.com/docs/pro/sms-whatsapp/)
- **License Reseller.** Sell Softaculous, Webuzo, Virtualizor, SitePad, Backuply, CloudLinux, Imunify360 and KernelCare licenses. ClientFence buys each license from your own reseller account when the client pays. ClientFence Pro runs up to 10 active licenses, ClientFence Business has no limit. [License Reseller guide](https://clientfence.com/docs/pro/license-reseller/)
- **VirtFusion.** Sell VPS from your own VirtFusion panel, with ClientFence Business. ([#102](https://github.com/cPFence/clientfence/issues/102)) [VPS guide](https://clientfence.com/docs/pro/vps/#virtfusion)
- **Virtualizor.** Sell VPS from your own Virtualizor panel, with ClientFence Business. [VPS guide](https://clientfence.com/docs/pro/vps/#virtualizor)
- **SolusVM.** Sell VPS from your own SolusVM 2 panel, with ClientFence Business. Clients open the panel itself only if you allow it. [VPS guide](https://clientfence.com/docs/pro/vps/#solusvm)
- **VPS: clients buy a dearer system themselves.** A client who wants Windows instead of Linux, for example, buys the system on the page of the server, pays the difference, and reinstalls when it suits them. [VPS guide](https://clientfence.com/docs/pro/vps/#buy-a-dearer-system)
- **Stalwart.** Email-only hosting now also works with Stalwart mail servers, the free edition included. ([#183](https://github.com/cPFence/clientfence/issues/183)) [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/)
- **MXroute.** Email-only hosting now also works with MXroute. ([#178](https://github.com/cPFence/clientfence/issues/178)) [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/)
- **Zimbra.** Email-only hosting now also works with your own Zimbra server. [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/#zimbra)
- **Axigen.** Email-only hosting now also works with your own Axigen server. [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/#axigen)
- **PolarisMail.** Sell PolarisMail mailboxes from your reseller account. [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/#polarismail)
- **OpenSRS Hosted Email.** Sell OpenSRS mailboxes from your reseller account. [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/#opensrs-hosted-email)
- **Netistrar.** Register, transfer and renew domains with Netistrar. [Domain Registrars guide](https://clientfence.com/docs/pro/domain-registrars/#netistrar)
- **Kashier.** Take invoice and order payments with Kashier, and send refunds back from the invoice. [Payment Gateways guide](https://clientfence.com/docs/pro/payment-gateways/#set-up-kashier)
- **Mercado Pago.** Take invoice and order payments with Mercado Pago, and send refunds back from the invoice. [Payment Gateways guide](https://clientfence.com/docs/pro/payment-gateways/#set-up-mercado-pago)
- **AI Reply Drafts: free to start.** A new setup has Cloudflare Workers AI selected, with its free daily allowance. [Cloudflare setup guide](https://clientfence.com/docs/pro/ai-reply-drafts-cloudflare/)
- **Usage billing.** Prepaid clients get one invoice a month for all their services, see how long their credit lasts, get an email before it runs out, and bring a stopped service back with **Pay now**. When a client changes plan, usage before the change keeps the price of the old plan. [Usage billing guide](https://clientfence.com/docs/pro/usage-billing/)
- **Cloud storage: your own usernames.** An extension of yours can choose the username of a new Nextcloud or ownCloud account, for example for single sign-on. ([#185](https://github.com/cPFence/clientfence/issues/185)) [Cloud storage guide](https://clientfence.com/docs/pro/cloud-storage/#choose-the-usernames-with-your-own-extension)

### Added in the free version

- **Limit per client.** Set how many of a product one client may have, such as one free trial, and how many times one service may have an add-on. ([#198](https://github.com/cPFence/clientfence/issues/198)) [Products guide](https://clientfence.com/docs/products-and-orders/products/#limit-how-many-a-client-can-have)
- **Tickets: In Progress.** Choose this status while your team works on a ticket, and the client sees it too. Your replies keep it, a client's reply makes the ticket Open again, and the help desk's automatic closing leaves it alone. [Ticket statuses](https://clientfence.com/docs/support/tickets/#ticket-statuses)
- **Tickets: picture previews.** JPG, PNG and GIF files show as small pictures in the ticket, for staff and clients. Select one to see it large. Other files stay as links.
- **Files on a new ticket.** Staff can attach files when they open a ticket for a client. ([#192](https://github.com/cPFence/clientfence/issues/192)) [Tickets guide](https://clientfence.com/docs/support/tickets/)
- **Secrets from your staff.** Staff can send a client a password or a key in a ticket. The email does not contain it: the client signs in and opens it there. ([#193](https://github.com/cPFence/clientfence/issues/193)) [Ticket secrets guide](https://clientfence.com/docs/support/ticket-secrets/)
- **News: sections.** Clients can show only the news of one section, with a button for each section on the news page. A post with a section shows its name. ([#216](https://github.com/cPFence/clientfence/issues/216), [#217](https://github.com/cPFence/clientfence/pull/217))
- **OpenPanel, complete.** New accounts get their domain, plans are loaded from the server, accounts that already exist can be linked, and clients see the disk space and inodes they use. [OpenPanel guide](https://clientfence.com/docs/hosting-and-domains/openpanel/)
- **Bank debits earlier than cards.** Bank debits take days to arrive. You can now charge them a different number of days before the due date than cards. [How to charge bank debits earlier](https://clientfence.com/docs/clients-and-billing/stripe-and-paypal/#charge-bank-debits-earlier)
- **Marketing email at sign-up.** New clients can refuse news and offers when they make their account, also with Google. Off by default: in the client settings, turn on **Turn on the marketing email opt-out** and **Ask at sign-up**. ([#184](https://github.com/cPFence/clientfence/issues/184))
- **An event for marketing email.** Extensions hear when a client turns marketing email off or on, for example to tell your newsletter tool. ([#186](https://github.com/cPFence/clientfence/issues/186))
- **More for extension developers.** Modules can add their own fields to the sign-up form, also the one inside an order, and a tab to the client's profile, and hear when an order action fails. [Modules guide](https://clientfence.com/docs/developers/modules/)

### Changed

- **Tickets by email: signature pictures.** Small logos and icons inside an email, and pictures the same client already sent by email, no longer become attachments of the ticket. Attached files are kept, and so are normal screenshots pasted into the email. [Email to ticket guide](https://clientfence.com/docs/support/email-to-ticket/)
- **Dashboard on phones.** **Arrange cards** is now a small icon beside the greeting, so your cards start higher on the screen.
- **New Invoice.** The price of a product is filled in in the client's currency, and the currency is shown beside it.
- **New Quote.** A quote for a prospect starts in your default currency.
- **Plan changes of a VPS.** The server keeps its system when the new plan has a **System** option of its own.

### Fixed

- **New Client Ticket.** A ticket staff open for a client starts as **Open**. Before, it started as **On Hold**, and the client saw it as **Answered**.
- **Email history.** Arabic and Hebrew emails now show right to left, as your clients received them.
- **Large emails.** With **Log Sent Emails to Database** on, an email larger than 64 KB, such as a long list of TLD price changes, is sent once. Before, it was sent again each time the cron job ran. One that is still waiting when you update goes out one last time. If you turned the log off because of it, you can turn it on again.
- **Approval email for a deleted order.** When staff deleted an order that waited for an ID document, approving the document no longer sends the client "Your order is approved" with no order in it.
- **News: where the preview ends.** The editor keeps the `<!--more-->` marker, which ends the preview of a post in the list early. Before, the marker was lost when staff switched to another view or saved the post. ([#215](https://github.com/cPFence/clientfence/issues/215))
- **News and custom pages: the source view.** What you write in the source view of the editor is stored when you save there. Before, a new News post written there was stored empty, and a new custom page was not saved.
- **Renewal price in emails.** When a promotion also counts at renewals, the emails about a new service show the price with it, and so does the client's page of a license that is billed per unit. Before, they showed the full price.
- **Percentage promotions at renewal.** When staff change or recalculate the price of a service, move it to another product with a new price or run a bulk price update, a recurring percentage promotion counts on the new price. The same goes for a license that is billed per unit, when its usage changes the price. Before, the promotion took off the old amount. Renewal invoices already issued stay as they are. A service that already has the old amount gets the right one when its price changes next in one of these ways.
- **Domain contacts: the second address line.** A domain contact with an empty second address line goes to the registrar like that. Before, the line from the client's profile was added.
- **"Your domain is active" email.** When the registrar reports the registration date, it shows that date, not the day of the order.
- **Openprovider: first due date.** A new domain is due on Openprovider's own renewal deadline when that is before the end of the paid period. Before, a client who paid on the due date could be too late. [Registrars guide](https://clientfence.com/docs/hosting-and-domains/registrars/)
- **Openprovider: late renewals.** When a client pays for one more year in the free period after the deadline, the domain is restored. Before, the renewal failed. After that period, the failed action says until which date the domain can be restored at Openprovider, which costs extra. ([#205](https://github.com/cPFence/clientfence/issues/205))
- **Openprovider: registrations that wait.** A `.it` domain shows **Registration in progress** until Openprovider reports it as active, and the "domain is active" email is sent then. Before, the domain showed as active and the email was sent before the owner had confirmed the registration. While it waits, the shop does not offer the same name again. ([#200](https://github.com/cPFence/clientfence/issues/200))
- **Openprovider: automatic renewal.** Canceling an order turns it off at Openprovider. A domain sync does too, when the order is due on or before Openprovider's deadline. ([#204](https://github.com/cPFence/clientfence/issues/204))
- **Openprovider: DNSSEC.** When the name servers are changed in ClientFence, the old DNSSEC keys are turned off. Before, they stayed, and the domain could stop working. ([#203](https://github.com/cPFence/clientfence/issues/203))
- **Openprovider: transfer codes.** More extensions give their code, such as `.ch`. If Openprovider emails it to the owner, the domain page says so.
- **Openprovider: `.dk`, `.se`, `.nu`, `.pt` and `.com.pt`.** They need registry details that the order form does not ask, so a new registration is refused before the client pays. Domains you already have there renew as before.
- **Openprovider prices.** The import takes your account's own registration price, such as the one of a membership, not the list price. ([#196](https://github.com/cPFence/clientfence/issues/196))
- **Openprovider registration years.** The shop offers only the years that Openprovider sells, such as one year for `.nl` and `.de`. The years come with the prices: select **Get the price list** once after updating. A list of periods that is already there, typed or imported, stays as it is.
- **Openprovider domains.** Names with accents and in other scripts, such as Arabic or Japanese, can be registered under `.com` and `.net`, managed and renewed. For extensions such as `.org`, `.me` or `.shop`, where Openprovider asks for the language of the name, the shop now refuses them before the client pays. Also, premium names are no longer offered at the normal price, a slow registration no longer stays failed when you try it again, and you read the registry's own reason when it refuses an order. Orders of `.us` names by foreign organizations work.
- **Openprovider searches.** A few domain searches in a row no longer use up Openprovider's limit of sign-ins, which showed every name as unknown.
- **Early renewals at Openprovider.** Openprovider takes the renewal of `.be`, `.ch`, `.de`, `.it` and other extensions only in the last 28 days before the expiry. A renewal paid earlier no longer fails: it waits and goes through by itself, and you and the client see the date on the service page. If one failed as too early before you updated, press **Retry** once: then it waits too. [Domain Registrars guide](https://clientfence.com/docs/hosting-and-domains/registrars/#notes-per-registrar)
- **Openprovider order questions.** The order form asks what the registry needs for `.it`, `.es`, `.ca` and, for owners living outside the EU, `.eu`. Before, these orders were paid and then refused. With every registrar that asks for the `.eu` citizenship, an owner outside the EU, Iceland, Liechtenstein and Norway must now give it before paying. A company there cannot have a `.eu` domain, so its order is refused before payment. ([#122](https://github.com/cPFence/clientfence/issues/122)) [Questions for some extensions](https://clientfence.com/docs/hosting-and-domains/registrars/#questions-for-some-extensions)
- **Openprovider transfer prices.** The import gives no transfer price to extensions that Openprovider does not transfer. New extensions then come without transfers. For one you already sell, turn off **Allow Transfer** yourself.
- **Canceled domains at Pro registrars.** In ClientFence Pro, canceling a domain order turns automatic renewal off where the registrar's API can do that, and lets the domain expire. Before, the domain was deleted at some registrars, and at others the cancellation ended in an error. [Pro registrars guide](https://clientfence.com/docs/pro/domain-registrars/)
- **Accented names at Enom.** Names with accents or in another script are refused before the client pays, because Enom needs a language code for them.
- **Synergy Wholesale premium names.** They are no longer offered at the normal price.
- **Refused domain registrations.** When the registry refuses a paid domain because of its nameservers, correct them under **Domain Data** and select **Retry**.
- **Deleted domain orders.** After a forced deletion of a domain order, its extension and registrar can be deleted too.
- **ClouDNS.** A new DNS zone gets the name servers of your product. ([#202](https://github.com/cPFence/clientfence/issues/202))
- **Mail DNS.** A mail server with two MX records is recognized, a missing record reads **Missing**, and a long value no longer makes the page too wide.
- **Fake payment notices.** Payment notices of Stripe, PayPal, GoCardless and PayU are now checked before they are recorded, so a fake one no longer leaves a failed transaction. In ClientFence Pro, every gateway that signs its notices does the same. If a webhook secret is wrong, staff see it in the bell and in System Health. ([#191](https://github.com/cPFence/clientfence/issues/191))
- **Stripe subscriptions.** A client who uses another language than the store's default no longer risks two subscriptions, and two charges, for one payment. If you use Stripe subscriptions, look in Stripe for clients with two of them for the same order. ([#194](https://github.com/cPFence/clientfence/issues/194))
- **Refused first charge of a Stripe subscription.** The client is told that the payment did not go through, and can pay the invoice again. Before, a subscription was recorded without a payment.
- **PayPal does not answer.** When PayPal cannot confirm a payment notice at that moment, ClientFence asks it to send the notice again, so the payment no longer waits for staff.
- **Declined payments.** The list of transactions shows each declined payment once, not twice. With **Convert to for processing** on PayTabs or PayPal, it shows the amount in the invoice's currency.
- **Held PayTabs payments.** When PayTabs refuses a payment that it had held for review, the invoice no longer stays on **Payment pending** and can be paid again.
- **Refused GoCardless payments.** The next automatic try is on the day named in the client's email. Before, it could come earlier.
- **Bank debits on the way.** Staff no longer see an invoice as overdue while its bank debit is clearing.
- **Second payment notices.** The list of transactions shows them without an amount, not as 0.00.
- **Prices that include tax.** The cart and the order page show a tax-exempt client exactly the invoice's total, and visitors read that prices include tax ([#190](https://github.com/cPFence/clientfence/issues/190)).
- **Invoices below zero.** An unpaid invoice with a total below zero no longer raises the client's credit. A product price below zero and a tax rate outside 0 to 100 are refused.
- **Invoices in the client's language.** When staff or the daily run make an invoice, the lines for a setup fee, a discount, a payment fee and a quote are now in the client's language.
- **Setup fee on invoices.** In German, Dutch, Czech, Uzbek and Chinese, the line no longer reads as settings.
- **Orders whose first invoice was canceled.** **Issue Invoice** no longer makes a new invoice without the setup fee and the discounts of the order. While the order is not set up yet, it asks you to set the first one back to **Unpaid**.
- **Promotions on add-ons.** A promotion can now discount add-ons: choose them under **Applicable Products**, or turn on **Also discount add-ons** for all of them. Your promotions for all products stay as they are. ([#199](https://github.com/cPFence/clientfence/issues/199)) [Promotions guide](https://clientfence.com/docs/products-and-orders/addons-and-promotions/#promotions)
- **Automatic promotions.** When several match, the client gets the one that really saves the most on the whole order.
- **Promotions.** **Apply Promotion** no longer offers used-up promotions, and a refusal says why.
- **Promotions.** When you set a canceled invoice back to **Unpaid** or **Paid**, the use of its promotion is counted again.
- **Change of options.** The price shown for the next renewals includes a recurring promotion of the order.
- **Add-ons with a one-time product.** On the order page, a client can now take an add-on that renews, such as yearly updates, together with a product that is free or charged once. ([#197](https://github.com/cPFence/clientfence/issues/197))
- **Reinstalling a VPS.** In ClientFence Pro, a client can no longer reinstall to an operating system that costs more than the order pays for. The list says so, and staff can still install it.
- **VPS systems with a price.** If the **System** option of a product has a price, clients can reinstall only the systems on it, and the one the server has now. [VPS guide](https://clientfence.com/docs/pro/vps/#systems-and-isos-clients-may-use)
- **VPS without a System option.** For a server sold before its product got a **System** option with a price, a change of its size or plan no longer adds the price of a system.
- **One address for the staff side.** The admin area and the staff sign-in now open only at their own address, so a Cloudflare or firewall rule for that address covers them fully. The guide lists the three addresses to cover. [Proxies guide](https://clientfence.com/docs/accounts-and-security/proxies-and-access/)
- **Hidden files.** On Apache, LiteSpeed and OpenLiteSpeed, hidden files such as `.env` or `.git` in the site folder can no longer be opened by their address. Private files such as `config.php` are now refused by the web server itself, so requests from scanning bots no longer start PHP.
- **Uploaded SVG logos on OpenLiteSpeed.** They now get the same security headers as on Apache. ([#189](https://github.com/cPFence/clientfence/issues/189))
- **Forms with an email address.** Checking the address is faster, and the limits of the password reset forms count sooner.
- **CAPTCHA on phones.** The CAPTCHA box fits the form on small screens. Before, it was wider than the form on the sign-in page and other pages.
- **hCaptcha after an error.** After a wrong password or another error, the hCaptcha box is ready for a new try. Before, the next try was refused until the page was loaded again.
- **Tickets by email: missing files.** Attached files now come first in the limit of 5 files, so signature pictures no longer push them out.
- **Embedded forms on phones.** A form embedded in your own website is no longer wider than its column on a phone. Copy the code again in **Extensions > Embed and Integrate** to use it.
- **Limits for ticket replies.** Replies of guests and of signed-in clients have a limit of their own, and a limit counts a whole IPv6 network as one visitor.
- **Big tables in tickets.** A short message can no longer turn into a huge table that slows down the ticket page.
- **Staff who may only view a brand.** In ClientFence Pro they can open its VPS orders, and its tickets with AI reply drafts on.
- **Staff with limited rights.** **Domain Registration**, promotions, the store settings and other pages no longer end in a raw error when a staff member has no right to another module that the page reads from. A page they may not open says so. The menu shows every page that they may open, such as **Payment Gateways** or **VPS Servers** for staff without rights to **System**.
- **Sign-ups without GitHub.** New clients can sign up also while the list of disposable email domains cannot be reached. Before, every sign-up failed until it answered again.
- **Updates on a slow connection.** From this version on, an update no longer stops after two minutes when the server downloads slowly. The update to 1.0.72 itself still has the old limit. ([#181](https://github.com/cPFence/clientfence/issues/181))
- **Client search.** Searching for a client no longer lists every other account they can sign in to. You find those on the client's **Users** tab. ([#188](https://github.com/cPFence/clientfence/issues/188))
- **Client fields in the admin area.** Fields that ask for a client, such as in **New Order**, also find them by email address.
- **Times after Login as Client.** The admin area keeps showing times in your own time zone, not in the client's.
- **Canned responses.** The first one in the list can be picked in a ticket reply.
- **Help desks with the same email.** When one of them imports its mailbox, ticket emails of the others are sent from that address too, so replies reach their ticket.
- **Email templates.** The versions of a template in other languages stay visible when only one language is turned on.
- **Company address in emails.** Emails sent by the cron job, such as reminders, have your company address in the footer, also while **Hide Some Company Information in the Guest API** is on.
- **"Available again" emails.** A client no longer gets one when the service is suspended again at once.
- **Typed date ranges.** A date range that you type into a filter or a promotion is kept when you leave the field. If a day does not exist, such as February 30, the field says so. Before, a promotion could be saved without its dates.
- **Days left.** Days until a due or renewal date are counted by calendar day.
- **Sales tax report.** **Sales Tax Liability** and its CSV file name a tax of 20% as 20%, not 2%. The amounts were right.
- **System Health.** It warns when ClientFence cannot write the private folders next to the site, which hold ticket attachments, receipts, ID documents and backups.
- **Right-to-left languages.** Long texts in admin tables stay inside the page, and the minus sign of a discount or a payment is on the right side of the amount.

## 1.0.72-beta.9 (2026-12-30)

**Security updates for 14 of the libraries ClientFence is built on, such as Symfony and Twig.**

### Fixed

- **Email history.** Arabic and Hebrew emails now show right to left, as your clients received them.

## 1.0.72-beta.8 (2026-12-29)

**Another round of quality control reviews for ClientFence, plus a new In Progress status for tickets.**

### Check after updating

- **New tickets you open for a client.** They now wait for a staff reply like any other open ticket. They do not close by themselves while they are open, and your escalation rules for open tickets apply to them. The same goes for tickets opened through the API without a status. Tickets that are already On Hold stay On Hold.
- **Two email templates changed: the staff reply to a ticket and the ticket opened by staff** (codes `mod_support_ticket_staff_reply` and `mod_support_ticket_staff_open`). They now show the In Progress status. If you customized one, it keeps your text and shows "in_progress" instead: open it in Settings > Email > Email Templates and click **Reset** to use the new version. If you added a version in another language, update or remove that one yourself.

### Added

- **Tickets: In Progress.** Choose this status while your team works on a ticket, and the client sees it too. Your replies keep it, a client's reply makes the ticket Open again, and the help desk's automatic closing leaves it alone. [Ticket statuses](https://clientfence.com/docs/support/tickets/#ticket-statuses)

### Fixed

- **New Client Ticket.** A ticket staff open for a client starts as **Open**. Before, it started as **On Hold**, and the client saw it as **Answered**.

## 1.0.72-beta.7 (2026-12-29)

**Another round of security reviews, hardening and quality assurance for ClientFence and ClientFence Pro.**

## 1.0.72-beta.6 (2026-12-28)

**Security review and hardening.** Before this release, ClientFence and its Pro modules went through in-depth security reviews, and we strengthened the code where it was needed. Your portal holds your clients' data, so we put a lot of time and money into these reviews and will keep doing so.

News sections for your clients, picture previews in tickets, fewer signature pictures in tickets, and a CAPTCHA box that fits on phones.

### Check after updating

- **Clients now see the section of a news post.** It shows on the news page and on the post. If you used the **Section** field for internal notes, open those posts in **Support > Announcements** and change or empty it.

### Added

- **News: sections.** Clients can show only the news of one section, with a button for each section on the news page. A post with a section shows its name. ([#216](https://github.com/cPFence/clientfence/issues/216), [#217](https://github.com/cPFence/clientfence/pull/217))
- **Tickets: picture previews.** JPG, PNG and GIF files show as small pictures in the ticket, for staff and clients. Select one to see it large. Other files stay as links.

### Changed

- **Tickets by email: signature pictures.** Small logos and icons inside an email, and pictures the same client already sent by email, no longer become attachments of the ticket. Attached files are kept, and so are normal screenshots pasted into the email. [Email to ticket guide](https://clientfence.com/docs/support/email-to-ticket/)
- **Dashboard on phones.** **Arrange cards** is now a small icon beside the greeting, so your cards start higher on the screen.

### Fixed

- **Forms with an email address.** Checking the address is faster, and the limits of the password reset forms count sooner.
- **CAPTCHA on phones.** The CAPTCHA box fits the form on small screens. Before, it was wider than the form on the sign-in page and other pages.
- **hCaptcha after an error.** After a wrong password or another error, the hCaptcha box is ready for a new try. Before, the next try was refused until the page was loaded again.
- **Tickets by email: missing files.** Attached files now come first in the limit of 5 files, so signature pictures no longer push them out.
- **Embedded forms on phones.** A form embedded in your own website is no longer wider than its column on a phone. Copy the code again in **Extensions > Embed and Integrate** to use it.

## 1.0.72-beta.5 (2026-12-28)

Two new features in ClientFence Pro, and small fixes.

### Check after updating

- **Five "... is ready" emails changed: hosting account, license, API key, download and custom service.** The **Billing** row shows the renewal price with the promotion, when the promotion also counts at renewals. The codes are `mod_servicehosting_activated`, `mod_servicelicense_activated`, `mod_serviceapikey_activated`, `mod_servicedownloadable_activated` and `mod_servicecustom_activated`. If you customized one, it keeps your text: open it in Settings > Email > Email Templates and click **Reset** to use the new version. In ClientFence Pro, the emails for a VPS and a dedicated server changed in the same way.
- **Email template changed: the domain is active** (code `mod_servicedomain_activated`). It shows the registration date the registrar reports. If you customized it, it keeps your text: click **Reset** to use the new version.
- **ClientFence Pro 1.0.39 needs this beta.** Update ClientFence first, then the Pro modules.

### New in ClientFence Pro

ClientFence Pro 1.0.39 is available. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **Ideas & Roadmap.** Clients suggest ideas and vote in your client area. You answer them, see what the voters pay you each month, link a ticket to an idea and show a roadmap of what is planned, in progress and done. [Ideas & Roadmap guide](https://clientfence.com/docs/pro/ideas-roadmap/)
- **Flarum forum.** Clients sign in to your Flarum forum with their client area account, and their active services put them in the forum groups you choose. When no service for a group is active anymore, the group goes. [Flarum guide](https://clientfence.com/docs/pro/flarum-forum/)

### Fixed

- **News: where the preview ends.** The editor keeps the `<!--more-->` marker, which ends the preview of a post in the list early. Before, the marker was lost when staff switched to another view or saved the post. ([#215](https://github.com/cPFence/clientfence/issues/215))
- **News and custom pages: the source view.** What you write in the source view of the editor is stored when you save there. Before, a new News post written there was stored empty, and a new custom page was not saved.
- **Renewal price in emails.** When a promotion also counts at renewals, the emails about a new service show the price with it, and so does the client's page of a license that is billed per unit. Before, they showed the full price.
- **Percentage promotions at renewal.** When staff change or recalculate the price of a service, move it to another product with a new price or run a bulk price update, a recurring percentage promotion counts on the new price. The same goes for a license that is billed per unit, when its usage changes the price. Before, the promotion took off the old amount. Renewal invoices already issued stay as they are. A service that already has the old amount gets the right one when its price changes next in one of these ways.
- **Domain contacts: the second address line.** A domain contact with an empty second address line goes to the registrar like that. Before, the line from the client's profile was added.
- **"Your domain is active" email.** It shows the registration date the registrar reports, not the day of the order.
- **PolarisMail: upgrades.** In ClientFence Pro, when a client moves to a plan with bigger mailboxes, full-size mailboxes grow to the new size. Before, they kept the old one.

## 1.0.72-beta.4 (2026-12-27)

Two fixes for emails. ClientFence Pro stays at 1.0.38.

### Fixed

- **Large emails sent again and again.** With **Log Sent Emails to Database** on, an email with more than 64 KB of content, such as a long list of TLD price changes, was sent again each time the cron job ran. This also happens in 1.0.71 and earlier. Now it is sent once, and the email history keeps its copy. An email that is still waiting when you update goes out one last time. If you turned the log off because of it, you can turn it on again.
- **Approval email for a deleted order.** When an order waited for the client's ID document and staff deleted it, approving the document still sent the client "Your order is approved", with no order in it. Now that email is sent only when there is still an order to list.

## 1.0.72-beta.3 (2026-12-27)

**Fixes and security hardening.** This beta has no new features. Openprovider got a full review: due dates, late renewals, waiting registrations, automatic renewal, DNSSEC and transfer codes. With every registrar, a canceled domain is no longer deleted.

### Check after updating

- **Canceled domains are not deleted at the registrar anymore.** With some registrars, canceling or deleting a domain order deleted the domain there at once. Now it stays registered until it expires, and ClientFence turns its automatic renewal off where the registrar's API can do that. For the other registrars, and for orders you canceled before this update, check automatic renewal in the registrar's panel. [Registrars guide](https://clientfence.com/docs/hosting-and-domains/registrars/#cancelled-domains)
- **Openprovider: check the due dates of domains you already sold.** For some extensions, Openprovider wants the renewal some days before the domain expires. New registrations are now due on that day. For older orders, compare **Next Due Date** with **Domain Expiry**, or turn on **Sync Next Due Date** on the **Sync** tab of **System → Domain Registration**. That switch counts for the domains of every registrar. [Domains guide](https://clientfence.com/docs/hosting-and-domains/domains/#set-the-next-due-date-from-domain-expiry)
- **Email template changed: the domain is active** (code `mod_servicedomain_activated`). It now also has a text for a registration that still waits at the registrar. If you customized it, it keeps your text: open it in Settings > Email > Email Templates and click **Reset** to use the new version. If you added a version of it in another language, update or remove that one yourself.

### Fixed in ClientFence Pro

ClientFence Pro 1.0.38 is available. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **Registrars.** Canceling a domain order turns automatic renewal off and lets the domain expire. Before, the domain was deleted at some registrars, and at others the cancellation ended in an error. [Pro registrars guide](https://clientfence.com/docs/pro/domain-registrars/)
- **SMS and WhatsApp.** A message that is still waiting is not sent to a client's old number. Staff of one brand only see and resend the messages of their brand. [SMS and WhatsApp guide](https://clientfence.com/docs/pro/sms-whatsapp/)
- **Live Chat.** An authorized user can no longer read a chat after the account owner has removed them.
- **VPS.** If the **System** option of a product has a price, clients can reinstall only the systems on it, and the one the server has now. [VPS guide](https://clientfence.com/docs/pro/vps/#systems-and-isos-clients-may-use)
- **License Reseller.** When a license provider is slow, the cron job leaves the remaining license changes for its next run.
- **Stalwart.** **New Order** no longer imports a domain that holds an administrator account of the mail server. [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/#1-prepare-the-mail-server-and-add-it)

### Fixed in the free version

- **Openprovider: first due date.** A new domain is due on Openprovider's own renewal deadline when that is before the end of the paid period. Before, a client who paid on the due date could be too late. [Registrars guide](https://clientfence.com/docs/hosting-and-domains/registrars/)
- **Openprovider: late renewals.** When a client pays for one more year in the free period after the deadline, the domain is restored. Before, the renewal failed. ([#205](https://github.com/cPFence/clientfence/issues/205))
- **Openprovider: registrations that wait.** A `.it` domain shows **Registration in progress** until Openprovider reports it as active, and the "domain is active" email is sent then. Before, the domain showed as active and the email was sent before the owner had confirmed the registration. While it waits, the shop does not offer the same name again. ([#200](https://github.com/cPFence/clientfence/issues/200))
- **Openprovider: automatic renewal.** Canceling an order turns it off at Openprovider. A domain sync does too, when the order is due on or before Openprovider's deadline. ([#204](https://github.com/cPFence/clientfence/issues/204))
- **Openprovider: DNSSEC.** When the name servers are changed in ClientFence, the old DNSSEC keys are turned off. Before, they stayed, and the domain could stop working. ([#203](https://github.com/cPFence/clientfence/issues/203))
- **Openprovider: transfer codes.** More extensions give their code, such as `.ch`. If Openprovider emails it to the owner, the domain page says so.
- **Openprovider: `.dk`, `.se`, `.nu`, `.pt` and `.com.pt`.** They need registry details that the order form does not ask, so a new registration is refused before the client pays. Domains you already have there renew as before.
- **ClouDNS.** A new DNS zone gets the name servers of your product. ([#202](https://github.com/cPFence/clientfence/issues/202))
- **VPS without a System option.** For a server sold before its product got a **System** option with a price, a change of its size or plan no longer adds the price of a system.
- **Change of options.** The price shown for the next renewals includes a recurring promotion of the order.
- **Promotions.** When you set a canceled invoice back to **Unpaid** or **Paid**, the use of its promotion is counted again.
- **Email templates.** The versions of a template in other languages stay visible when only one language is turned on.
- **Staff of one brand.** They can no longer list the accounts of a whole OpenPanel server.

## 1.0.72-beta.2 (2026-12-27)

Zimbra, Axigen, PolarisMail and OpenSRS Hosted Email, Mercado Pago, and VPS systems that clients buy themselves in ClientFence Pro. In the free version: a purchase limit per client, tickets with files and secrets from your staff, and OpenPanel with the actions of the other panels.

### Check after updating

- **Your staff can now send secrets in tickets.** The two settings that let clients add server access details and other secrets now also let your staff do it. If they are on, staff who may reply see the new form at once. You find them under **Ticket Secrets** in the support settings. [Ticket secrets guide](https://clientfence.com/docs/support/ticket-secrets/)
- **Email template changed: the staff reply to a ticket** (code `mod_support_ticket_staff_reply`). It now also has the notice that a secret is waiting on the ticket. If you customized it, it keeps your text, and that notice reads like a normal reply: open it in Settings > Email > Email Templates and click **Reset** to use the new version.
- **Four domain emails changed: active, suspended, reactivated and transfer completed.** The first three name the domain itself instead of the name of the order. The active and the transfer email say what the domain renews at, or that it renews free with its hosting plan. The codes are `mod_servicedomain_activated`, `mod_servicedomain_suspended`, `mod_servicedomain_unsuspended` and `mod_servicedomain_transfer_completed`. If you customized one, it keeps your text: click **Reset** to use the new version.
- **Emails with a version in another language.** If you added your own version of one of these five emails for a language, it also keeps your text, and **Reset** does not change it. Remove it, or add the new parts to it. [Email templates guide](https://clientfence.com/docs/support/email-templates/#send-a-template-in-other-languages)
- **OpenPanel: older accounts may lack their domain.** Until now, ClientFence made the account in OpenPanel without the domain of the order. If it is still missing there, add it in OpenPanel: **Sync** and the client's **Overview** need it. New accounts get their domain by themselves. Also select **Test Connection** on each OpenPanel server once. A hosting plan you made by hand needs the same name as the plan in OpenPanel. [OpenPanel guide](https://clientfence.com/docs/hosting-and-domains/openpanel/)
- **Stripe subscriptions: look for refused first charges.** Before, a subscription whose first charge was refused stayed in ClientFence, although no money came. If you use Stripe subscriptions, compare **Invoices > Subscriptions** with Stripe. Stores that charge saved cards are not affected.
- **ClientFence Pro 1.0.37 needs ClientFence 1.0.72-beta.2.** Update ClientFence first, then the Pro modules.

### New in ClientFence Pro

ClientFence Pro 1.0.37 is available. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **Zimbra.** Email-only hosting now also works with your own Zimbra server. [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/#zimbra)
- **Axigen.** Email-only hosting now also works with your own Axigen server. [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/#axigen)
- **PolarisMail.** Sell PolarisMail mailboxes from your reseller account. [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/#polarismail)
- **OpenSRS Hosted Email.** Sell OpenSRS mailboxes from your reseller account. [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/#opensrs-hosted-email)
- **Mercado Pago.** Take invoice and order payments with Mercado Pago, and send refunds back from the invoice. [Payment Gateways guide](https://clientfence.com/docs/pro/payment-gateways/#set-up-mercado-pago)
- **VPS: clients buy a dearer system themselves.** A client who wants Windows instead of Linux, for example, buys the system on the page of the server, pays the difference, and reinstalls when it suits them. [VPS guide](https://clientfence.com/docs/pro/vps/#buy-a-dearer-system)
- **Cloud storage: your own usernames.** An extension of yours can choose the username of a new Nextcloud or ownCloud account, for example for single sign-on. ([#185](https://github.com/cPFence/clientfence/issues/185)) [Cloud storage guide](https://clientfence.com/docs/pro/cloud-storage/#choose-the-usernames-with-your-own-extension)

### Added in the free version

- **Limit per client.** Set how many of a product one client may have, such as one free trial, and how many times one service may have an add-on. ([#198](https://github.com/cPFence/clientfence/issues/198)) [Products guide](https://clientfence.com/docs/products-and-orders/products/#limit-how-many-a-client-can-have)
- **Files on a new ticket.** Staff can attach files when they open a ticket for a client. ([#192](https://github.com/cPFence/clientfence/issues/192)) [Tickets guide](https://clientfence.com/docs/support/tickets/)
- **Secrets from your staff.** Staff can send a client a password or a key in a ticket. The email does not contain it: the client signs in and opens it there. ([#193](https://github.com/cPFence/clientfence/issues/193)) [Ticket secrets guide](https://clientfence.com/docs/support/ticket-secrets/)
- **OpenPanel, complete.** New accounts get their domain, plans are loaded from the server, accounts that already exist can be linked, and clients see the disk space and inodes they use. [OpenPanel guide](https://clientfence.com/docs/hosting-and-domains/openpanel/)

### Changed

- **New Invoice.** The price of a product is filled in in the client's currency, and the currency is shown beside it.
- **New Quote.** A quote for a prospect starts in your default currency.
- **Plan changes of a VPS.** The server keeps its system when the new plan has a **System** option of its own.

### Fixed

- **Refused first charge of a Stripe subscription.** The client is told that the payment did not go through, and can pay the invoice again. Before, a subscription was recorded without a payment.
- **Orders whose first invoice was canceled.** **Issue Invoice** no longer makes a new invoice without the setup fee and the discounts of the order. While the order is not set up yet, it asks you to set the first one back to **Unpaid**.
- **Automatic promotions.** When several match, the client gets the one that really saves the most on the whole order.
- **Company address in emails.** Emails sent by the cron job, such as reminders, have your company address in the footer, also while **Hide Some Company Information in the Guest API** is on.
- **Typed date ranges.** A date range that you type into a filter or a promotion is kept when you leave the field. If a day does not exist, such as February 30, the field says so. Before, a promotion could be saved without its dates.
- **"Available again" emails.** A client no longer gets one when the service is suspended again at once.

## 1.0.72-beta.1 (2026-12-26)

Live Chat, Automatic KYC, Dedicated Server Manager, SMS and WhatsApp messages and License Reseller in ClientFence Pro, bank debits charged earlier than cards, and dates that show the same day to everyone.

### Check after updating

- **Overdue starts one day later.** An invoice is overdue from the day after its due date, not on the due date. The Overdue list, the badges, the dashboard and the aging report follow this. The days of your reminders, suspensions and cancellations do not change.
- **Dates follow your store's time zone.** Due, paid, renewal and expiry dates show the same day to staff and clients in every country. Check **Timezone** on the **Localization** tab of **System → Settings → System**.
- **Email templates changed: "Invoice #%number% is ready", "Payment reminder: invoice #%number%" and "Automatic payment failed: invoice #%number%".** They leave out the due date when an invoice has none. The reminder of a late invoice no longer says in its preview line that the invoice "is due" on a past day. If you customized one, it keeps your text: open it in Settings > Email > Email Templates and click **Reset** to use the new version.
- **Four ticket emails changed.** They leave out the ticket link for a guest while **Guest Tickets** are off, because the page is closed to them then. In the list they are called "[Ticket #]"; search by action code: `mod_support_ticket_open`, `mod_support_ticket_staff_open`, `mod_support_ticket_staff_reply` and `mod_support_ticket_staff_close`. If you customized one, click **Reset** to use the new version.
- **Write prices with a dot.** A price such as `19,99` is now refused with a message: type `19.99`. Before, a product price or a promotion was cut without a warning, so `19,99` was saved as `19` and `1,234.50` as `1`. In other fields, such as the price of an order or a domain extension, the browser dropped the comma and `15,50` was saved as `1550`. If you type prices with a comma, check your products and promotions once.
- **ClientFence Pro 1.0.36 needs ClientFence 1.0.72.** Update ClientFence first, then the Pro modules.
- **Prepaid usage: one invoice a month.** With Usage billing in ClientFence Pro, clients no longer get an invoice and an email for every day or hour. Credit is still taken daily or hourly, and one invoice for the month comes on the 1st. Unpaid daily invoices from before the update stay open. Clients with little credit get an email from the first day: change or turn it off in the Usage billing settings. Staff who are not super administrators need the **Manage settings** permission of Usage billing for that page.
- **Usage billing: a new price of a usage metric counts from when you save it.** Usage before that keeps the old price, on prepaid and postpaid products. Before, a price change could apply to the whole month. Disk and bandwidth overage does not change: it uses the rates set when the month is read, on its last day.
- **Promotions imported from WHMCS that name an add-on.** They now give their discount on that add-on; before, they took nothing off. Check them under **Products → Product Promotions**.
- **Nginx only: three rules changed.** The rule for private files now also refuses `.orig`, `.save` and `.swp` files, and the old addresses `/cart.php` and `/bb-ipn.php` work. Copy them from the guide into your server configuration. [Nginx guide](https://clientfence.com/docs/getting-started/nginx/)

### New in ClientFence Pro

ClientFence Pro 1.0.36 is available. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **Live Chat.** Put a chat window on your portal and your own website. Every chat is a support ticket, staff answer on one page, and an answer the visitor did not see goes out by email. You choose who can chat. [Live Chat guide](https://clientfence.com/docs/pro/live-chat/)
- **Automatic KYC.** A client who orders shows an ID at a verification provider before paying. Works with Didit, Stripe Identity, Sumsub, Veriff, iDenfy, ComplyCube, Persona, Onfido and Shufti, for all products or the ones you choose. ([#144](https://github.com/cPFence/clientfence/issues/144)) [Automatic KYC guide](https://clientfence.com/docs/pro/automatic-kyc/)
- **Dedicated Server Manager.** Sell dedicated servers from Hetzner, OVHcloud, Leaseweb or your own rack, with ClientFence Business. Your staff assign a server to the paid order. The client restarts, reinstalls and manages a Hetzner, OVHcloud or Leaseweb server from the client area, and sees the details of a server from your own rack. ([#114](https://github.com/cPFence/clientfence/issues/114)) [Dedicated servers guide](https://clientfence.com/docs/pro/dedicated-servers/)
- **SMS and WhatsApp.** Send clients messages about invoices, services, domains and tickets by SMS and WhatsApp, and tell your staff about new orders, tickets and failed actions. Works with WhatsApp Business and eight SMS providers, such as Twilio, Vonage and Unifonic. Clients agree with a box at sign-up or on their profile. Bulk messages come with ClientFence Business. ([#117](https://github.com/cPFence/clientfence/issues/117)) [SMS and WhatsApp guide](https://clientfence.com/docs/pro/sms-whatsapp/)
- **License Reseller.** Sell Softaculous, Webuzo, Virtualizor, SitePad, Backuply, CloudLinux, Imunify360 and KernelCare licenses. ClientFence buys each license from your own reseller account when the client pays. ClientFence Pro runs up to 10 active licenses, ClientFence Business has no limit. [License Reseller guide](https://clientfence.com/docs/pro/license-reseller/)
- **VirtFusion.** Sell VPS from your own VirtFusion panel, with ClientFence Business. ([#102](https://github.com/cPFence/clientfence/issues/102)) [VPS guide](https://clientfence.com/docs/pro/vps/#virtfusion)
- **Usage billing.** Prepaid clients get one invoice a month for all their services, see how long their credit lasts, get an email before it runs out, and bring a stopped service back with **Pay now**. When a client changes plan, usage before the change keeps the price of the old plan. [Usage billing guide](https://clientfence.com/docs/pro/usage-billing/)
- **Netistrar.** Register, transfer and renew domains with Netistrar. [Domain Registrars guide](https://clientfence.com/docs/pro/domain-registrars/#netistrar)
- **Kashier.** Take invoice and order payments with Kashier, and send refunds back from the invoice. [Payment Gateways guide](https://clientfence.com/docs/pro/payment-gateways/#set-up-kashier)
- **Stalwart.** Email-only hosting now also works with Stalwart mail servers, the free edition included. ([#183](https://github.com/cPFence/clientfence/issues/183)) [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/)
- **MXroute.** Email-only hosting now also works with MXroute. ([#178](https://github.com/cPFence/clientfence/issues/178)) [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/)

### Added in the free version

- **Bank debits earlier than cards.** Bank debits take days to arrive. You can now charge them a different number of days before the due date than cards. [How to charge bank debits earlier](https://clientfence.com/docs/clients-and-billing/stripe-and-paypal/#charge-bank-debits-earlier)
- **An event for marketing email.** Extensions hear when a client turns marketing email off or on, for example to tell your newsletter tool. ([#186](https://github.com/cPFence/clientfence/issues/186))
- **Marketing email at sign-up.** New clients can refuse news and offers when they make their account, also with Google. Off by default: in the client settings, turn on **Turn on the marketing email opt-out** and **Ask at sign-up**. ([#184](https://github.com/cPFence/clientfence/issues/184))
- **More for extension developers.** Modules can add their own fields to the sign-up form, also the one inside an order, and a tab to the client's profile, and hear when an order action fails. [Modules guide](https://clientfence.com/docs/developers/modules/)

### Fixed

- **Fake payment notices.** Payment notices of Stripe, PayPal, GoCardless and PayU are now checked before they are recorded, so a fake one no longer leaves a failed transaction. In ClientFence Pro, every gateway that signs its notices does the same. If a webhook secret is wrong, staff see it in the bell and in System Health. ([#191](https://github.com/cPFence/clientfence/issues/191))
- **Stripe subscriptions.** A client who uses another language than the store's default no longer risks two subscriptions, and two charges, for one payment. If you use Stripe subscriptions, look in Stripe for clients with two of them for the same order. ([#194](https://github.com/cPFence/clientfence/issues/194))
- **PayPal does not answer.** When PayPal cannot confirm a payment notice at that moment, ClientFence asks it to send the notice again, so the payment no longer waits for staff.
- **One address for the staff side.** The admin area and the staff sign-in now open only at their own address, so a Cloudflare or firewall rule for that address covers them fully. The guide lists the three addresses to cover. [Proxies guide](https://clientfence.com/docs/accounts-and-security/proxies-and-access/)
- **Updates on a slow connection.** From this version on, an update no longer stops after two minutes when the server downloads slowly. The update to 1.0.72 itself still has the old limit. ([#181](https://github.com/cPFence/clientfence/issues/181))
- **Client search.** Searching for a client no longer lists every other account they can sign in to. You find those on the client's **Users** tab. ([#188](https://github.com/cPFence/clientfence/issues/188))
- **Uploaded SVG logos on OpenLiteSpeed.** They now get the same security headers as on Apache. ([#189](https://github.com/cPFence/clientfence/issues/189))
- **Sign-ups without GitHub.** New clients can sign up also while the list of disposable email domains cannot be reached. Before, every sign-up failed until it answered again.
- **Prices that include tax.** The cart and the order page show a tax-exempt client exactly the invoice's total, and visitors read that prices include tax ([#190](https://github.com/cPFence/clientfence/issues/190)).
- **Hidden files.** On Apache, LiteSpeed and OpenLiteSpeed, hidden files such as `.env` or `.git` in the site folder can no longer be opened by their address. Private files such as `config.php` are now refused by the web server itself, so requests from scanning bots no longer start PHP.
- **Limits for ticket replies.** Replies of guests and of signed-in clients have a limit of their own, and a limit counts a whole IPv6 network as one visitor.
- **Big tables in tickets.** A short message can no longer turn into a huge table that slows down the ticket page.
- **Staff who may only view a brand.** In ClientFence Pro they can open its VPS orders, and its tickets with AI reply drafts on.
- **Mail DNS.** A mail server with two MX records is recognized, a missing record reads **Missing**, and a long value no longer makes the page too wide.
- **Declined payments.** The list of transactions shows each declined payment once, not twice. With **Convert to for processing** on PayTabs or PayPal, it shows the amount in the invoice's currency.
- **Held PayTabs payments.** When PayTabs refuses a payment that it had held for review, the invoice no longer stays on **Payment pending** and can be paid again.
- **Openprovider prices.** The import takes your account's own registration price, such as the one of a membership, not the list price. ([#196](https://github.com/cPFence/clientfence/issues/196))
- **Promotions on add-ons.** A promotion can now discount add-ons: choose them under **Applicable Products**, or turn on **Also discount add-ons** for all of them. Your promotions for all products stay as they are. ([#199](https://github.com/cPFence/clientfence/issues/199)) [Promotions guide](https://clientfence.com/docs/products-and-orders/addons-and-promotions/#promotions)
- **Add-ons with a one-time product.** On the order page, a client can now take an add-on that renews, such as yearly updates, together with a product that is free or charged once. ([#197](https://github.com/cPFence/clientfence/issues/197))
- **Openprovider registration years.** The shop offers only the years that Openprovider sells, such as one year for `.nl` and `.de`. The years come with the prices: select **Get the price list** once after updating. A list of periods that is already there, typed or imported, stays as it is.
- **Openprovider domains.** Names with accents and in other scripts, such as Arabic or Japanese, can be registered under `.com` and `.net`, managed and renewed. For extensions such as `.org`, `.me` or `.shop`, where Openprovider asks for the language of the name, the shop now refuses them before the client pays. Also, premium names are no longer offered at the normal price, a slow registration no longer stays failed when you try it again, and you read the registry's own reason when it refuses an order. Orders of `.us` names by foreign organizations work.
- **Openprovider searches.** A few domain searches in a row no longer use up Openprovider's limit of sign-ins, which showed every name as unknown.
- **Accented names at Enom.** Names with accents or in another script are refused before the client pays, because Enom needs a language code for them.
- **Early renewals at Openprovider.** Openprovider takes the renewal of `.be`, `.ch`, `.de`, `.it` and other extensions only in the last 28 days before the expiry. A renewal paid earlier no longer fails: it waits and goes through by itself, and you and the client see the date on the service page. If one failed as too early before you updated, press **Retry** once: then it waits too. [Domain Registrars guide](https://clientfence.com/docs/hosting-and-domains/registrars/#notes-per-registrar)
- **Openprovider order questions.** The order form asks what the registry needs for `.it`, `.es`, `.ca` and, for owners living outside the EU, `.eu`. Before, these orders were paid and then refused. With every registrar that asks for the `.eu` citizenship, an owner outside the EU, Iceland, Liechtenstein and Norway must now give it before paying. A company there cannot have a `.eu` domain, so its order is refused before payment. ([#122](https://github.com/cPFence/clientfence/issues/122)) [Questions for some extensions](https://clientfence.com/docs/hosting-and-domains/registrars/#questions-for-some-extensions)
- **Expired domains at Openprovider.** When a renewal comes too late, the failed action says that the domain must be restored at Openprovider and until which date. ClientFence never restores a domain by itself, as that costs extra.
- **Openprovider transfer prices.** The import gives no transfer price to extensions that Openprovider does not transfer. New extensions then come without transfers. For one you already sell, turn off **Allow Transfer** yourself.
- **Synergy Wholesale premium names.** They are no longer offered at the normal price.
- **Refused GoCardless payments.** The next automatic try is on the day named in the client's email. Before, it could come earlier.
- **Bank debits on the way.** Staff no longer see an invoice as overdue while its bank debit is clearing.
- **Invoices in the client's language.** When staff or the daily run make an invoice, the lines for a setup fee, a discount, a payment fee and a quote are now in the client's language.
- **Canned responses.** The first one in the list can be picked in a ticket reply.
- **Help desks with the same email.** When one of them imports its mailbox, ticket emails of the others are sent from that address too, so replies reach their ticket.
- **Promotions.** **Apply Promotion** no longer offers used-up promotions, and a refusal says why.
- **System Health.** It warns when ClientFence cannot write the private folders next to the site, which hold ticket attachments, receipts, ID documents and backups.
- **Days left.** Days until a due or renewal date are counted by calendar day.
- **Sales tax report.** **Sales Tax Liability** and its CSV file name a tax of 20% as 20%, not 2%. The amounts were right.
- **Client fields in the admin area.** Fields that ask for a client, such as in **New Order**, also find them by email address.
- **Times after Login as Client.** The admin area keeps showing times in your own time zone, not in the client's.
- **Reinstalling a VPS.** In ClientFence Pro, a client can no longer reinstall to an operating system that costs more than the order pays for. The list says so, and staff can still install it.
- **Invoices below zero.** An unpaid invoice with a total below zero no longer raises the client's credit. A product price below zero and a tax rate outside 0 to 100 are refused.
- **Refused domain registrations.** When the registry refuses a paid domain because of its nameservers, correct them under **Domain Data** and select **Retry**.
- **Deleted domain orders.** After a forced deletion of a domain order, its extension and registrar can be deleted too.
- **Staff with limited rights.** **Domain Registration**, promotions, the store settings and other pages no longer end in a raw error when a staff member has no right to another module that the page reads from. A page they may not open says so. The menu shows every page that they may open, such as **Payment Gateways** or **VPS Servers** for staff without rights to **System**.
- **Second payment notices.** The list of transactions shows them without an amount, not as 0.00.
- **Setup fee on invoices.** In German, Dutch, Czech, Uzbek and Chinese, the line no longer reads as settings.
- **Right-to-left languages.** Long texts in admin tables stay inside the page, and the minus sign of a discount or a payment is on the right side of the amount.

## 1.0.71 (2026-12-24)

Website and server monitoring, email marketing and cloud storage in ClientFence Pro, refunds sent back from the invoice, five new languages, and invoices that show how they were paid. [Refunds guide](https://clientfence.com/docs/clients-and-billing/refunds/)

### Check after updating

- **Openprovider prices.** If you import prices from Openprovider, check your renewal prices of TLDs that must be registered for 2 years or more, for example .com.pa, .pa and .as. Since 1.0.70 the import could set some of them to half of the real cost. This update does not change prices that are already saved, and importing again can show the low price again. Compare with the yearly price in your Openprovider control panel. If yours is too low, enter your own price on the TLD's page and turn on **Keep my price**. ([#163](https://github.com/cPFence/clientfence/issues/163))
- **Free domains on monthly plans.** If a hosting product gives a free domain, open its **Configuration** tab and check **Select Free TLDs** and **Select Free Periods**. A ticked monthly period now makes one year of the domain free. Before, it did nothing.
- **Refunds.** To send refunds back from the invoice, **Refunds Logic** in the invoice settings must be **Credit Note** or **Negative Invoice**.
- **Stripe subscriptions in currencies such as HUF, IDR, COP, PKR or ALL** set up before this version: cancel them and have the client subscribe again.
- **Email template changed: "Payment received".** It now shows the payment method and the transaction number. If you customized it, it keeps your text: open it in Settings > Email > Email Templates and click **Reset** to use the new version.

### New in ClientFence Pro

ClientFence Pro 1.0.35 is available. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **Monitoring.** Checks your clients' hosting websites, your own websites and your servers, and tells staff when one stops working and when it works again. You can show your servers on the clients' Network Status page. ClientFence Pro checks up to 50 websites and 5 servers, ClientFence Business has no limit. [Monitoring guide](https://clientfence.com/docs/pro/monitoring/)
- **Email marketing.** Automatic emails for unpaid orders, abandoned carts, a new client's first service, cancellations and former clients, and newsletters to the clients you choose. ClientFence Pro runs 3 automations and sends 2,000 newsletter emails a month, ClientFence Business has no limit. [Email marketing guide](https://clientfence.com/docs/pro/email-marketing/)
- **Cloud storage.** Sell Nextcloud and ownCloud accounts. Clients see their space, set their password and add team users. ClientFence Pro runs up to 25 active services, ClientFence Business has no limit. [Cloud storage guide](https://clientfence.com/docs/pro/cloud-storage/)
- **Mailcow and SmarterMail.** Email-only hosting now also works with these two mail servers, next to Enhance. [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/)
- **Refunds for 25 gateways.** Staff can send a refund back from the invoice through 25 Pro gateways. [Refund a payment](https://clientfence.com/docs/pro/payment-gateways/#refund-a-payment)
- **FastSpring.** Take invoice and order payments with FastSpring, which sells in its own name and handles the sales tax. [Payment Gateways guide](https://clientfence.com/docs/pro/payment-gateways/#set-up-fastspring)
- **VPS order links.** A link to a VPS product can choose the location, system, size and extras.

### Added in the free version

- **Stripe refunds.** Staff can send all or part of a Stripe payment back from the invoice. If a refund fails later, staff get a notice.
- **How an invoice was paid.** A paid invoice lists its payments, with the date, method, transaction number and amount, on the invoice page and in the PDF. ([#175](https://github.com/cPFence/clientfence/issues/175))
- **Edit sent invoices.** Staff can change, add and remove the lines of an unpaid invoice. The invoice stays open to the client and is not emailed again. [Invoices guide](https://clientfence.com/docs/clients-and-billing/invoices/)
- **Five new languages.** Urdu, Japanese, Malay, Filipino and Albanian, in the client area, the admin area, emails and PDFs.
- **Add-ons on free services.** Clients and staff can add renewing add-ons to a service that is free or charged once. ([#170](https://github.com/cPFence/clientfence/issues/170))
- **Order links.** A link to a product can also choose the quantity, configurable options and add-ons. A product's **Links** tab builds it. ([#171](https://github.com/cPFence/clientfence/issues/171))
- **Permission to restore backups.** An account owner can let a user restore hosting backups. Users with full access can do it too. [Client users guide](https://clientfence.com/docs/accounts-and-security/client-users/)
- **Access to other accounts.** The **Users** tab of a client's page shows which other client accounts that client can sign in to. ([#169](https://github.com/cPFence/clientfence/issues/169))
- **Quiet cron.** The cron job prints nothing when all goes well. System Health shows the tasks that failed and emails staff if it happens twice in a row. ([#176](https://github.com/cPFence/clientfence/issues/176))
- **Average per day.** The **Income** chart on the dashboard also shows the average per day.
- **Find an account.** With more than 10 accounts, a search box under **Switch account** finds one by name.

### Changed

- **Passkey offer.** **Not now** hides the offer for 30 days instead of a year. Everyone who chose it before is asked once more. ([#172](https://github.com/cPFence/clientfence/issues/172))
- **Openprovider prices.** The scheduled import no longer applies a new price by itself for TLDs that must be registered for 2 years or more. It waits for staff with the note **Needs your review**. ([#163](https://github.com/cPFence/clientfence/issues/163))
- **Texts.** More than 600 short texts are corrected in 26 languages, numbers use the right plural form, and the text editor follows the page language in most languages. Romanian is improved with corrections from [Eriohost](https://eriohost.ro).

### Fixed

- **Payments.** A payment that is confirmed later marks its invoice paid, and payment links of paid or canceled invoices lead back to the invoice. With two gateways of one kind, the payment goes to the one the client chose. GoCardless works with one gateway per site, the one you installed first.
- **Accepted currencies.** Payment links and **Pay now** with a saved method use a gateway only for the currencies you chose for it.
- **Stripe currencies.** Stripe charges the full invoice amount in currencies such as HUF, IDR, COP, PKR and ALL.
- **Checkout.** The setup fee with a quantity above 1 and the renewal date are the same as on the invoice.
- **Free domains.** The **Configuration** tab of a product with a free domain saves again. A monthly free period counts at checkout, and you can also choose 6 months. **Free Domain Transfer** follows the endings and billing periods selected on the product.
- **Promotions.** A promotion code works through the whole of its end date, and the dates of a promotion can be cleared.
- **Invoices.** The **Tax** column of a sent invoice in the admin area shows the tax of each line. A long email address or company name stays inside its box on the client's invoice page.
- **Right-to-left languages.** Addresses, amounts, phone numbers and emails are shown in the right order and place.
- **Client profile.** Staff can clear a client's date of birth.
- **Very rare cases.** Improved handling of payments interrupted by a server stop ([#179](https://github.com/cPFence/clientfence/issues/179), [#180](https://github.com/cPFence/clientfence/issues/180)), empty due dates and date filters.
- **Speed with many orders.** The cron job, the staff dashboard and the removal of unpaid orders stay fast with tens of thousands of orders.
- **Free orders.** The removal of old unpaid orders no longer deletes a free order that still waits for staff to set it up.
- **Mass mailer.** Invoices and other service emails go out before a large mailing.
- **Hosting.** **Update and Test Connection** tests the key you just entered, a service can be suspended without a reason, and the mail check notices an old MX record that still receives the mail.
- **Tickets.** A link pasted as plain text can be clicked, and the ticket limit message shows the time when the client can open the next ticket.
- **Per-unit licences.** Clients billed per unit are no longer offered their plan in another billing cycle at the fixed price.
- **Account menu.** With many accounts, **Sign Out** and the other links stay on the screen. ([#173](https://github.com/cPFence/clientfence/issues/173))
- **Building from source.** The front-end build works on Windows. ([#177](https://github.com/cPFence/clientfence/issues/177))

## 1.0.71-beta.7 (2026-12-24)

Email marketing, cloud storage and two more mail servers in ClientFence Pro, and a safer price import for Openprovider in the free version. [Email marketing guide](https://clientfence.com/docs/pro/email-marketing/)

### Check after updating

- **Openprovider prices.** If you import prices from Openprovider, check your renewal prices of TLDs that must be registered for 2 years or more, for example .com.pa, .pa and .as. Since 1.0.70 the import could set some of them to half of the real cost. This update does not change prices that are already saved, and importing again can show the low price again. Compare with the yearly price in your Openprovider control panel. If yours is too low, enter your own price on the TLD's page and turn on **Keep my price**. ([#163](https://github.com/cPFence/clientfence/issues/163))
- **Free domains on monthly plans.** If a hosting product gives a free domain, open its **Configuration** tab and check **Select Free TLDs** and **Select Free Periods**. A ticked monthly period now makes one year of the domain free. Before, it did nothing.

### New in ClientFence Pro

- **Email marketing.** Automatic emails for unpaid orders, abandoned carts, a new client's first service, cancellations and former clients, and newsletters to the clients you choose. You see the orders each one brought. Clients can unsubscribe in every email. ClientFence Pro runs 3 automations and sends 2,000 newsletter emails a month, ClientFence Business has no limit. Everything is off until you turn it on. [Email marketing guide](https://clientfence.com/docs/pro/email-marketing/)
- **Cloud storage.** Sell Nextcloud and ownCloud accounts. Clients see their space, set their password and add team users. After a cancellation the files stay for 30 days, or the number of days you set. ClientFence Pro runs up to 25 active services, ClientFence Business has no limit. [Cloud storage guide](https://clientfence.com/docs/pro/cloud-storage/)
- **Mailcow and SmarterMail.** Email-only hosting now also works with these two mail servers, next to Enhance. With these two, a client can have a website and an email order for the same domain. [Email-only hosting guide](https://clientfence.com/docs/pro/email-hosting/)
- **Monitoring.** Staff who may only view a brand can open the Monitoring tab of its orders. The dashboard card and the port list no longer show something as working before its first check.
- **VPS.** The **Unsuspend** button has the right word in Bulgarian, Portuguese, Serbian and Uzbek.

All come with ClientFence Pro 1.0.35. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Added in the free version

- **How an invoice was paid.** A paid invoice now lists its payments, with the date, method, transaction number and amount, on the invoice page and in the PDF. The **Payment received** email shows the method and the transaction number. If you customized this email template, it keeps your text: open it in Settings > Email > Email Templates and click **Reset** to use the new version. ([#175](https://github.com/cPFence/clientfence/issues/175))
- **Quiet cron.** The cron job prints nothing when all goes well, so your server sends no email for every run. System Health shows the tasks that failed and emails staff if it happens twice in a row. ([#176](https://github.com/cPFence/clientfence/issues/176))

### Fixed

- **Openprovider prices.** The scheduled import no longer applies a new price by itself for TLDs that must be registered for 2 years or more. It waits for staff with the note **Needs your review**. ([#163](https://github.com/cPFence/clientfence/issues/163))
- **Two payment gateways of one kind.** With two PayTabs, eWAY, Mollie or PayPal Auto-Pay gateways on one site, a single payment goes to the gateway the client chose. It always went to the first one. GoCardless works with one gateway per site, the one you installed first.
- **Accepted currencies.** Payment links and **Pay now** with a saved method use a gateway only for the currencies you chose for it.
- **Payment links.** The payment link of an invoice that is already paid or canceled leads back to the invoice instead of starting a new payment.
- **Started payments.** A payment that a client has started is recorded even if staff switch that payment method off in the meantime.
- **GoCardless.** With two GoCardless gateways, clients see only the one that can take their payment.
- **Free domains.** The **Configuration** tab of a product with a free domain saves again. A monthly free period counts at checkout, and you can also choose 6 months. **Free Domain Transfer** follows the endings and billing periods selected on the product.
- **Promotion codes.** A promotion code now works through the whole of its end date.
- **Speed with many orders.** The cron job, the staff dashboard and the removal of unpaid orders stay fast with tens of thousands of orders.
- **Free orders.** The removal of old unpaid orders no longer deletes a free order that still waits for staff to set it up.
- **Mass mailer.** Invoices and other service emails go out before a large mailing. The report counts emails that could not be sent as failed.
- **Enhance mail check.** The **Domains** and **Mail DNS** tabs no longer say that mail arrives here while an MX record of the old provider still receives it.
- **Product translations.** A translated product with an empty description uses the default text, also when you change that text later.
- **Hosting servers.** **Update and Test Connection** tests the key you just entered.
- **Suspend without a reason.** An empty reason no longer stops the suspension.
- **Texts.** More texts with a number use the right plural form, and some staff messages that were always in English are translated.
- **Building from source.** The front-end build works on Windows. ([#177](https://github.com/cPFence/clientfence/issues/177))

## 1.0.71-beta.6 (2026-12-23)

Monitoring for your own websites and servers, and the state of your servers on the clients' Network Status page, in ClientFence Pro. [Monitoring guide](https://clientfence.com/docs/pro/monitoring/)

### New in ClientFence Pro

- **Your own websites and servers.** Monitoring also checks websites and servers without an order, for example your company website or a mail server. You see at once if they work.
- **Servers on Network Status.** Clients can see if your servers work and their uptime for the last 30 days. You choose the servers and the names clients see. It is off until you turn it on.
- **Monitoring on the dashboard.** A card shows how many websites and servers work and what does not. You can hide it in the Monitoring settings.
- **New orders are checked sooner.** Monitoring adds a new hosting order or server within 5 minutes instead of an hour.
- **Email-only orders.** Monitoring no longer checks them as websites.
- **Monitoring lists.** Status labels stay on one line, and the websites list fits on phones.

All come with ClientFence Pro 1.0.33. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

## 1.0.71-beta.5 (2026-12-23)

Website and server monitoring in ClientFence Pro, five new languages, and an account menu that stays on the screen with many accounts. [Languages guide](https://clientfence.com/docs/getting-started/languages/)

### New in ClientFence Pro

- **Monitoring.** Checks your clients' hosting websites and your servers, and tells staff when one stops working and when it works again. A stopped server gives one alert, and you can publish it on Network Status for your clients. ClientFence Pro checks up to 50 websites and 5 servers, ClientFence Business has no limit. It is off until you switch it on and add its cron line. [Monitoring guide](https://clientfence.com/docs/pro/monitoring/)
- **Five new languages** in every Pro module.

Both come with ClientFence Pro 1.0.32. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Added in the free version

- **Five new languages.** Urdu, which reads right to left, Japanese, Malay, Filipino and Albanian, in the client area, the admin area, emails and PDFs.
- **Find an account.** With more than 10 accounts, a search box under **Switch account** finds one by name. [Users and accounts guide](https://clientfence.com/docs/accounts-and-security/client-users/)

### Changed

- **Passkey offer.** **Not now** hides the offer for 30 days instead of a year, for clients and staff. Everyone who chose it before is asked once more. ([#172](https://github.com/cPFence/clientfence/issues/172))

### Fixed

- **Account menu.** With many accounts, the list scrolls inside the menu, so **Sign Out** and the other links stay on the screen. ([#173](https://github.com/cPFence/clientfence/issues/173))
- **Text editor.** Its buttons and link box follow the page language in 43 of the 48 languages. They were always in English. A few names stay in English where the editor has no translation. Bosnian, Filipino, Georgian, Kannada and Slovenian keep the English ones.
- **Numbers in 27 languages.** Texts with a number now use the plural form, for example "2 Tage" instead of "2 Tag" in German.
- **Ticket list on phones.** The labels of the three filter boxes are no longer cut off in languages with longer words.

## 1.0.71-beta.4 (2026-12-22)

The average per day on the dashboard, and a better layout in Arabic and other right-to-left languages. [Admin area guide](https://clientfence.com/docs/getting-started/admin-area/)

### New in ClientFence Pro

ClientFence Pro 1.0.31 works with this version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Added in the free version

- **Average per day.** The **Income** chart on the dashboard also shows the average per day for the last 7, 30 or 90 days, for income, clients, orders, invoices and tickets.

### Fixed

- **Tax on invoice lines.** The **Tax** column of a sent invoice in the admin area shows the tax of each line. It always showed 0.00; the totals were right.
- **Right-to-left languages.** Amounts, emails, phone numbers and IP addresses now sit under their labels in the admin and client areas.

## 1.0.71-beta.3 (2026-12-22)

Edit sent invoices in place, and build order links with quantity, options and add-ons. [Invoices guide](https://clientfence.com/docs/clients-and-billing/invoices/)

### New in ClientFence Pro

ClientFence Pro 1.0.31 works with this version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Added in the free version

- **Edit sent invoices.** Staff can change, add and remove the lines of an unpaid invoice with **Edit** on its page. The invoice stays open to the client and is not emailed again.
- **Build a link.** A product's **Links** tab also offers the quantity, configurable options and add-ons. [Store and order form guide](https://clientfence.com/docs/products-and-orders/store-and-order-form/)

### Changed

- **Removing an invoice line.** The line is removed when you select **Update**, together with your other changes.

### Fixed

- **Invoice lines.** Saving again after an invalid price no longer adds a new line twice.
- **Ticket limit.** The message shows the time, not only the date, when the client can open the next ticket.
- **Links in ticket messages.** A link pasted as plain text in a reply can now be clicked by staff and clients.
- **Per-unit licences.** Clients billed per unit are no longer offered their plan in another billing cycle at the fixed price. [Per-unit billing guide](https://clientfence.com/docs/products-and-orders/per-unit-billing/)

## 1.0.71-beta.2 (2026-12-22)

Renewing add-ons for free services, a permission to restore hosting backups, and corrected translations. [Add-ons guide](https://clientfence.com/docs/products-and-orders/addons-and-promotions/)

### New in ClientFence Pro

ClientFence Pro 1.0.31 works with this version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **VPS order links.** A link to a VPS product can choose the location, system, size and extras.
- **Translations.** The VPS buttons are now **Start server** and **Reset server**, with the right meaning in every language, and more Romanian texts are corrected.

### Added in the free version

- **Add-ons on free services.** Clients and staff can add renewing add-ons to a service that is free or charged once. Every billing cycle is listed with its price, and the add-on renews on its own date. ([#170](https://github.com/cPFence/clientfence/issues/170))
- **Permission to restore backups.** An account owner can let a user restore hosting backups with **Restore hosting backups**. It is off until you tick it. [Client users guide](https://clientfence.com/docs/accounts-and-security/client-users/)
- **Access to other accounts.** The **Users** tab of a client's page in the admin area shows which other client accounts that client can sign in to, with the permissions and status. ([#169](https://github.com/cPFence/clientfence/issues/169))
- **Order links.** A link to a product can now also choose the quantity, configurable options and add-ons. ([#171](https://github.com/cPFence/clientfence/issues/171))

### Changed

- **Users with full access** can restore hosting backups, like the account owner.

### Fixed

- **Setup fee at checkout.** With a quantity above 1, the checkout showed the setup fee once per unit, although the invoice charges it once. Both now show the same amount.
- **Renewal date at checkout.** The checkout could show a renewal date a day or more off. It now shows the date the service renews.
- **Translations.** More than 600 short texts are corrected in 26 languages, and Romanian is improved with corrections from [Eriohost](https://eriohost.ro). Ticket statuses in the admin area and the names of user permissions now show in the chosen language.

## 1.0.71-beta.1 (2026-12-22)

Send Stripe refunds back from the invoice. ClientFence Pro adds refunds for 25 more gateways and payments through FastSpring. [Refunds guide](https://clientfence.com/docs/clients-and-billing/refunds/)

### New in ClientFence Pro

ClientFence Pro 1.0.30 works with this version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **FastSpring.** Take invoice and order payments with FastSpring, which sells in its own name and handles the sales tax. [Payment Gateways guide](https://clientfence.com/docs/pro/payment-gateways/#set-up-fastspring)
- **Refunds.** Staff can send a refund back from the invoice through 25 Pro gateways. BitPay, BTCPay Server and CoinGate refunds are made in the provider's dashboard. [Refund a payment](https://clientfence.com/docs/pro/payment-gateways/#refund-a-payment)

### Added in the free version

- **Stripe refunds.** Staff can send all or part of a Stripe payment back from the invoice.
- **Failed refund alerts.** When a gateway reports that a refund it accepted has failed, staff get a notice in the bell and the credit note gets the reason.

### Fixed

- **Stripe currencies.** Stripe charges the full invoice amount in currencies such as HUF, IDR, COP, PKR and ALL.
- **Waiting payments.** A PayU, CCAvenue, PayTabs or PayPal Auto-Pay payment that is confirmed later marks its invoice paid. PayU and CCAvenue payments whose recording was interrupted are tried again.
- **Process Again.** Using it on a refunded payment no longer turns the payment into an error.
- **PayTabs refunds.** A refund that waits for PayTabs is recorded instead of shown as refused.
- **Refund window.** With Refunds Logic set to Manual, it says that nothing is recorded instead of asking for an amount. Refund notes name the gateway that made the refund.

### Check after updating

- **Refunds.** To send refunds back from the invoice, **Refunds Logic** in the invoice settings must be **Credit Note** or **Negative Invoice**.
- **Stripe subscriptions in currencies such as HUF, IDR, COP, PKR or ALL** set up before this version: cancel them and have the client subscribe again.

## 1.0.70 (2026-12-21)

Sell domains with 19 more registrars and take payments with 27 more gateways in ClientFence Pro, move tickets between clients, and share store links in a chosen currency and language. [Domain Registrars guide](https://clientfence.com/docs/pro/domain-registrars/)

### New in ClientFence Pro

ClientFence Pro 1.0.29 is available. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **Domain Registrars.** Sell, renew and transfer domains with GoDaddy, Name.com, Gandi, Netim, Joker.com, OnlineNIC, WebNIC, InterNetX (AutoDNS), DomainNameAPI, EuroDNS, Ascio, ResellerCamp, TransIP, TPP Wholesale, NameISP, METUnic, Crazy Domains, DonDominio and Amazon Route 53 Domains. [Domain Registrars guide](https://clientfence.com/docs/pro/domain-registrars/)
- **Payment Gateways.** Take invoice and order payments with Razorpay, Cashfree, Authorize.net, 2Checkout, Braintree, Square, Paystack, PayFast, PagBank, Paymob, Flutterwave, CoinGate, iyzico, Revolut, SSLCommerz, bKash, MyFatoorah, PayU Latam, Moneris, BitPay, BTCPay Server, Adyen, Omise, Xendit, Midtrans, Skrill and Ifthenpay (Multibanco and MB WAY). [Payment Gateways guide](https://clientfence.com/docs/pro/payment-gateways/) ([#81](https://github.com/cPFence/clientfence/issues/81))
- **Multi-Brand.** Page titles and the logo text show the brand's name on each brand's site. [Multi-Brand guide](https://clientfence.com/docs/pro/multi-brand/) ([#161](https://github.com/cPFence/clientfence/issues/161))

### Added in the free version

- **Move a ticket.** Staff can move a ticket, with its messages and attachments, to another client, or attach a guest ticket to a client. ([#166](https://github.com/cPFence/clientfence/issues/166))
- **Store links.** Product, category and store links can open in a chosen currency and language. A product's **Links** tab builds the link.
- **Pro from the command line.** `php console.php pro:update` installs or updates the ClientFence Pro modules.

### Changed

- **Ticket emails.** The authorized user who opened a ticket also gets its emails and staff replies. ([#166](https://github.com/cPFence/clientfence/issues/166))
- **.us domains.** Internet.bs, Namecheap and ResellerClub ask the client the US nexus and purpose questions on the order form.
- **Domain search.** The client area's domain search matches the client theme, with pinned extensions under **Popular extensions**. ([#164](https://github.com/cPFence/clientfence/issues/164))
- **Command-line update.** Improved `php console.php system:update`: it now finishes the update in one run on more servers.
- **Pro update email.** The "ClientFence Pro X is ready to install" email shows the release notes of the new Pro release.
- **Modules.** Payment gateway modules can show their own icon, take payment notices and have pending payments checked by cron. Registrar modules work with the WHMCS importer.

### Fixed

- **Free services.** Clients can upgrade a free service to a paid plan and order free or one-time add-ons. ([#159](https://github.com/cPFence/clientfence/issues/159))
- **Openprovider.** Prices of TLDs with a multi-year minimum term, such as .ai, are spread over that term, and the expiry date is read from Openprovider's renewal date. ([#163](https://github.com/cPFence/clientfence/issues/163))
- **Stripe in ISK and UGX.** Stripe charges the full invoice amount in Icelandic krona and Ugandan shilling.
- **Payments.** A payment notice that brings no money no longer counts as paid. Clients stay signed in when a provider sends them back to their invoice, and a payment that cannot start shows a short message instead of an error page. Refused transactions show "Error" instead of 0.
- **Registrar questions.** Staff can add or edit a domain without answering registrar questions that were never asked for it.
- **Registrars.** Fixes for Porkbun, WebHosting|4U, Internet.bs and Synergy Wholesale. ([#167](https://github.com/cPFence/clientfence/issues/167))
- **System Health.** After one **Run checks now**, it no longer shows PHP warnings that only belong to the command-line PHP used by cron.
- **Error pages.** When the client area hides "Powered by ClientFence", the error page hides it too. ([#160](https://github.com/cPFence/clientfence/issues/160))

### Check after updating

- **Openprovider prices.** Fetch the Openprovider price list, review and apply the prices of TLDs with a multi-year minimum term, then check their selling prices and registration periods.
- **Stripe subscriptions in ISK or UGX** set up before this version: cancel them and have the client subscribe again.
- **Email template changed: "ClientFence Pro X is ready to install"** (code `mod_staff_clientfence_pro_update`): if you customized it, click **Reset** in Settings > Email > Email Templates to use the new version.

## 1.0.70-beta.6 (2026-12-21)

Improved command-line updates. [Console commands guide](https://clientfence.com/docs/maintenance/console-commands/#systemupdate)

### New in ClientFence Pro

ClientFence Pro 1.0.29 works with this version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Changed

- **Command-line update.** Improved `php console.php system:update`: it now finishes the update in one run on more servers.
- **Pro update email.** The "ClientFence Pro X is ready to install" email shows the release notes of the new Pro release, as the ClientFence update email does.

### Check after updating

- **Email template changed: "ClientFence Pro X is ready to install"** (code `mod_staff_clientfence_pro_update`): adds the release notes. If you customized this template, it keeps your text: open it in Settings > Email > Email Templates and click **Reset** to use the new version.

## 1.0.70-beta.5 (2026-12-21)

Staff can move a ticket to another client, and the authorized user who opened a ticket also gets its staff replies. [Tickets guide](https://clientfence.com/docs/support/tickets/#move-a-ticket-to-another-client)

### New in ClientFence Pro

ClientFence Pro 1.0.29 is available. It needs ClientFence 1.0.70-beta.3 or later. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **Domain Registrars.** Sell, renew and transfer domains with GoDaddy, Name.com, Gandi, Netim, Joker.com, OnlineNIC, WebNIC, InterNetX (AutoDNS), DomainNameAPI, EuroDNS, Ascio, ResellerCamp, TransIP, TPP Wholesale, NameISP, METUnic, Crazy Domains, DonDominio and Amazon Route 53 Domains. [Domain Registrars guide](https://clientfence.com/docs/pro/domain-registrars/)
- **Payment Gateways (Pro 1.0.28).** Take invoice and order payments with MyFatoorah, PayU Latam, Moneris, BitPay, BTCPay Server, Adyen, Omise, Xendit, Midtrans, Skrill and Ifthenpay (Multibanco and MB WAY). [Payment Gateways guide](https://clientfence.com/docs/pro/payment-gateways/)

### Added in the free version

- **Move a ticket.** Staff can move a ticket, with its messages and attachments, to another client, or attach a guest ticket to a client. A guest's address becomes a CC recipient. No email is sent. ([#166](https://github.com/cPFence/clientfence/issues/166))

### Changed

- **Ticket emails.** A ticket opened by an authorized user, in the client area or by email, sends the ticket opened email (when the help desk sends it) and staff replies to that user as well as to the account owner, while the user keeps ticket access on the account. ([#166](https://github.com/cPFence/clientfence/issues/166))

### Fixed

- **System Health.** System Health no longer shows PHP warnings (disabled functions, memory limit, extensions) taken from the command-line PHP that runs cron when the web server's PHP is set up differently. Before, they went away only after **Run checks now**.
- **Transactions.** A payment a gateway refused without an error code shows "Error" as its status instead of a bare 0.
- **Synergy Wholesale.** **Sync Now** and the scheduled checks keep a tracked transfer pending while Synergy Wholesale still reports it pending, instead of marking it done. ([#167](https://github.com/cPFence/clientfence/issues/167))

### Check after updating

- **System Health.** On a server whose command-line PHP is set up differently from the web server's, select **Run checks now** in System Health once after updating. Until a check runs from the browser, the scheduled checks can still show the command-line PHP warnings.

## 1.0.70-beta.4 (2026-12-20)

Stripe payments in ISK and UGX are charged in full, and more registrars ask the .us questions on the order form. [Registrars guide](https://clientfence.com/docs/hosting-and-domains/registrars/#questions-for-some-extensions)

### New in ClientFence Pro

ClientFence Pro 1.0.27 works with this version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Changed

- **.us domains.** Internet.bs, Namecheap and ResellerClub (and Resell.biz, ResellerID, NetEarthOne) ask the client the US nexus and purpose questions on the order form, as the other registrars do, instead of sending fixed answers. Orders placed before this version keep the old answers. [Registrars guide](https://clientfence.com/docs/hosting-and-domains/registrars/#questions-for-some-extensions)

### Fixed

- **Stripe in ISK and UGX.** Stripe payments in Icelandic krona and Ugandan shilling charge the full invoice amount. Before, Stripe took 1/100 of it. Stripe subscriptions in these currencies set up before this version still charge 1/100, and their renewal invoices now stay unpaid: cancel them and have the client subscribe again.
- **Paid amounts.** A payment notice that brings no money no longer counts toward an invoice's paid amount with PayPal, PayPal Auto-Pay, PayTabs, Mollie, GoCardless and eWAY.
- **Registrar questions.** Staff can add an existing domain, and edit a domain's details, without answering registrar questions that were never asked for it. An order placed before its registrar asked new questions is no longer held back by them at payment.
- **Porkbun.** A Porkbun sandbox key (`pk1_sb_`) is refused while test mode is off.
- **Openprovider.** The domain's expiry date is read from Openprovider's renewal date.
- **WebHosting|4U.** A free transfer is no longer imported as "transfers not offered".
- **Internet.bs.** A renewal that Internet.bs reports as pending counts as accepted instead of failed.

## 1.0.70-beta.3 (2026-12-20)

Take payments with 7 more payment gateways in ClientFence Pro, and keep a brand's own name on its pages. [Payment Gateways guide](https://clientfence.com/docs/pro/payment-gateways/)

### New in ClientFence Pro

ClientFence Pro 1.0.27 is available. It needs ClientFence 1.0.70-beta.2 or later. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **Payment Gateways.** Take invoice and order payments with Paymob, Flutterwave, CoinGate, iyzico, Revolut, SSLCommerz and bKash. [Payment Gateways guide](https://clientfence.com/docs/pro/payment-gateways/)
- **Multi-Brand.** With ClientFence 1.0.70-beta.3, page titles and the logo text show the brand's name on each brand's site. [Multi-Brand guide](https://clientfence.com/docs/pro/multi-brand/) ([#161](https://github.com/cPFence/clientfence/issues/161))

### Added in the free version

- **Pro from the command line.** `php console.php pro:update` installs or updates the ClientFence Pro modules, as **Update modules** on the Pro page does. [Console commands](https://clientfence.com/docs/maintenance/console-commands/#proupdate)

### Changed

- **Registrar modules.** Registrars added by modules can be used by the WHMCS importer.

### Fixed

- **Error pages.** When the client area hides "Powered by ClientFence", the error page a visitor sees hides it too. ([#160](https://github.com/cPFence/clientfence/issues/160))
- **Payment page.** When a payment method cannot start a payment, the client sees a short message on the payment page instead of an error page. Staff find the reason in the log.
- **Updates from the command line.** From this version on, `system:update` finishes later updates on servers whose command-line PHP reads no php.ini, such as Enhance.

## 1.0.70-beta.2 (2026-12-19)

Take payments with 9 more payment gateways in ClientFence Pro, and share store links that open in a chosen currency and language. [Store guide](https://clientfence.com/docs/products-and-orders/store-and-order-form/#link-to-a-product-with-a-cycle-currency-language-or-promo-code)

### New in ClientFence Pro

ClientFence Pro 1.0.26 is available. It needs ClientFence 1.0.70-beta.2 or later. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **Payment Gateways.** Take invoice and order payments with Razorpay, Cashfree, Authorize.net, 2Checkout, Braintree, Square, Paystack, PayFast and PagBank. [Payment Gateways guide](https://clientfence.com/docs/pro/payment-gateways/) ([#81](https://github.com/cPFence/clientfence/issues/81))

### Added in the free version

- **Store links.** Product, category and store links can open in an offered currency and an enabled language with `?currency=` and `?language=`. Signed-in clients keep their account currency. A product's **Links** tab builds a link with the billing cycle, currency, language and promo code.

### Changed

- **Domain search.** The client area's domain search form matches the client theme, with pinned extensions under **Popular extensions**. ([#164](https://github.com/cPFence/clientfence/issues/164))
- **Payment gateway modules.** Gateways added by modules can show their own icon, opt in to payment notices at `/ipn/<id>`, take notices without an invoice ID and send their own reply, and have pending payments checked by cron.

### Fixed

- **Openprovider prices.** Prices of TLDs with a multi-year minimum term, such as .ai, are spread over that term. New TLDs start at that minimum term, and applying prices raises a lower one. ([#163](https://github.com/cPFence/clientfence/issues/163))
- **Payment returns.** Clients stay signed in when a payment provider posts them back to their invoice.
- **Gateway descriptions.** The guide link at the end of the PayU and CCAvenue descriptions shows as a link on the admin gateway page.

### Check after updating

- **Openprovider prices.** Fetch the Openprovider price list, review and apply the prices of TLDs with a multi-year minimum term, then check their selling prices and registration periods.

## 1.0.70-beta.1 (2026-12-18)

### Fixed

- **Free services.** Clients can upgrade a free-priced service to a paid recurring plan and order free or one-time add-ons. ([#159](https://github.com/cPFence/clientfence/issues/159))

## 1.0.69 (2026-12-18)

Manage more DNS record types, sell extra servers as add-ons and avoid overlapping ticket replies. Domain synchronization also refreshes registrar contacts and registry details. [Domain guide](https://clientfence.com/docs/hosting-and-domains/domains/)

### New in ClientFence Pro

ClientFence Pro 1.0.25 is available. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **Amazon Route 53.** DNS Providers adds Amazon Route 53 for DNS hosting, plus SRV and CAA records at Route 53 and Bunny DNS. [DNS Providers guide](https://clientfence.com/docs/pro/dns-providers/)
- **App Manager.** On Enhance, App Manager checks the installed WordPress version before reporting a successful update. Plugin and theme actions show their results while the list refreshes. [App Manager guide](https://clientfence.com/docs/pro/app-manager/)

### Added in the free version

- **Ticket replies.** When a new reply arrives while you are writing, **Post** holds your reply and offers **Show the new reply** or **Post anyway**. Your text is kept, and attachments need to be chosen again when showing the new reply.
- **DNS hosting.** Clients can add, edit and delete SRV and CAA records at Cloudflare, PowerDNS, Hetzner DNS, ClouDNS, DigitalOcean and deSEC.
- **Client IP limits.** Staff can set **Servers for this order** for a licence or API key. Add-ons can increase a limited order's IP capacity and add the IP addresses entered by the client when activated. Cancelling an add-on removes its extra places.
- **Guest-only banners.** Set **Showcase → Visibility → Guests** in Palisade to hide the dashboard banner after sign-in.
- **Sign-in help email.** Show, hide or customize the help email on sign-in, closed sign-up and maintenance pages. Brand sites can show their own email. ([#155](https://github.com/cPFence/clientfence/issues/155))
- **Email button text.** Choose Automatic, White or Dark in **Quick setup → Branding** for buttons in built-in emails.

### Changed

- **Domains.** Daily sync refreshes registrar contacts and registry details where available. **Sync Now** also reads Synergy Wholesale .au registrant and eligibility details. If contact data is unavailable or has no email address, the last known contact is kept. ([#157](https://github.com/cPFence/clientfence/issues/157))
- **Admin dashboard.** Needs attention also shows paid orders awaiting manual setup, orders awaiting review, failed setups and failed renewals. The Invoices menu badge counts overdue invoices.
- **Mass Mail.** Messages use the sign-off written in the editor. Delivery reports now have pagination, search and status filters.
- **API.** Mass Mail `recipients` is now a paged list with rows in `recipients.list`. Ticket replies accept optional `last_message_id` and `post_anyway`.

### Fixed

- **Payments.** ClientFence now stores gateway payment IDs up to 255 characters. Reprocessing an affected GoCardless confirmation applies the payment once. ([#152](https://github.com/cPFence/clientfence/issues/152))
- **Invoice emails.** Hosting and domain orders show the associated domain when it appears on the invoice line. Failed automatic payment emails identify the payment provider's reply separately.
- **Support replies.** Pasted Markdown keeps its formatting, canned responses preserve signatures, and the Post button uses the correct verb in 15 languages.
- **Enhance status checks.** Daily checks skip services awaiting a subscription link and continue checking linked services, including those on servers closed to new orders. ([#150](https://github.com/cPFence/clientfence/issues/150))
- **Extensions.** Widgets refresh after activation, deactivation or upgrade. Staff without access to an activated module return to the Extensions list.
- **API keys.** A limited key requires at least one allowed IP address or Bind on first check.
- **Editor line breaks.** Line breaks appear correctly in emails, Mass Mail, news, articles, product descriptions, custom pages and invoice notes.
- **Admin interface.** Tooltips stay within the page, tables remain readable on phones and add-on descriptions appear as plain text.
- Updated admin icon build dependencies to address dependency alerts.

### Check after updating

- **Mass Mail drafts and scheduled messages.** Add your sign-off if the message relied on the previously appended email signature.
- **Custom invoice emails.** Update customized invoice created, paid, reminder, overdue and failed card payment templates to include domain names. Review the failed payment provider message. **Reset** replaces custom edits with the default template.
- **GoCardless.** For an affected unpaid invoice with error 1406 on `rel_id`, confirm the payment at GoCardless and check for a manual payment in ClientFence. If recording is still needed, select **Process** under **Invoices → Transactions** and check the invoice. Do not start a new collection.
- **Extra servers.** Set **Servers for this order** for clients who already bought more servers. Configure the new extra IP addresses setting on add-on products for future activations. Existing active add-ons use the per-order override.
- **Enhance migrations.** Save the Organization ID and Subscription ID to start monitoring an unlinked service. The next daily check dismisses old unlinked-service alerts.
- **Custom themes and API integrations.** Refresh copied templates and admin assets, and update any Mass Mail reporting integration to use the paged response.

## 1.0.69-beta.7 (2026-12-18)

A ticket reply is held when someone else replied while you were writing it. [Tickets guide](https://clientfence.com/docs/support/tickets/#answer-a-ticket)

### New in ClientFence Pro

ClientFence Pro 1.0.25 remains the current version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Added

- **Ticket reply hold.** When staff, a client or a guest press **Post** and the ticket got a new reply after the page was opened, the reply is not saved yet. A box says so and offers **Show the new reply** (the typed text is kept; attached files need to be chosen again) or **Post anyway**.

### Changed

- **Mass Mail sign-off.** Mass emails no longer add the email signature under the message: end the message with the sign-off you want. The unsubscribe line stays.
- **Mass Mail delivery report.** The report lists its recipients 25 a page by default, searches on the server, and filters the list when you click a count (sent, queued, failed or skipped).
- **Invoices badge in the admin menu.** The number next to **Invoices** counts overdue invoices only, the same figure as **Overdue invoices** on the dashboard, instead of every unpaid invoice.
- **Icon buttons.** Icon buttons across the admin area (Mass Mail, News, Custom pages, Notifications, Redirects and others) get the round hover of the Orders list, red for delete.
- **API.** `admin/massmailer/report` returns `recipients` as a paged list (the rows are in `recipients.list`) instead of every recipient at once. `ticket_reply` (admin, client and guest) takes the optional `last_message_id` and `post_anyway`; callers that do not send them work as before.

### Fixed

- **Hover tooltips.** Hovering an icon button no longer makes the page jump sideways, and its tooltip shows next to the button.
- **Line breaks.** A line break typed inside a paragraph in the editor now shows as a new line in emails, Mass Mail previews, news, knowledge base articles, product descriptions, custom pages and invoice notes.
- **Tables on phones.** Narrow table columns, such as the IP address in a licence's recent checks, no longer shrink to one character per line.
- **Post button.** The ticket **Post** button is translated as a verb in 15 languages that showed a noun (for example German, Spanish and Portuguese).

### Check after updating

- **Mass Mail drafts and scheduled messages.** A message written before this update, as a draft or scheduled to send later, that relied on the signature being added under it: add your sign-off at the end of the message.

## 1.0.69-beta.6 (2026-12-17)

Scheduled domain synchronization now refreshes registrar contacts and registry details. [Domain guide](https://clientfence.com/docs/hosting-and-domains/domains/#sync-expiry-dates-and-transfers)

### New in ClientFence Pro

ClientFence Pro 1.0.25 remains the current version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Changed

- **Daily domain sync.** When daily sync is enabled, ClientFence also saves registrar contacts and registry details such as .au eligibility, just as **Sync Now** does. If contact data cannot be retrieved or has no email address, the last known contact is kept. ([#157](https://github.com/cPFence/clientfence/issues/157))

## 1.0.69-beta.5 (2026-12-17)

DNS hosting clients can add SRV and CAA records, and ClientFence Pro adds Amazon Route 53. [DNS hosting guide](https://clientfence.com/docs/hosting-and-domains/dns-hosting/#what-the-client-does)

### New in ClientFence Pro

- **Amazon Route 53.** DNS Providers 1.0.3 adds Amazon Route 53 as a DNS provider for the DNS hosting product, and SRV and CAA records at Route 53 and Bunny DNS. It needs ClientFence 1.0.69-beta.5 or later and comes in ClientFence Pro 1.0.25. [DNS Providers guide](https://clientfence.com/docs/pro/dns-providers/)

### Added

- **SRV and CAA records.** Clients can add, edit and delete SRV records (priority, weight, port and target) and CAA records (flags, tag and value) at Cloudflare, PowerDNS, Hetzner DNS, ClouDNS, DigitalOcean and deSEC.
- **Sign-in help email.** Two Palisade theme settings, **Show Help Email** and **Help Email Address**, hide the help line on the sign-in, closed sign-up and maintenance pages or give it another address than the company email. A brand site with its own email shows that email instead when visitors may see the company details. ([#155](https://github.com/cPFence/clientfence/issues/155))
- **Extra IP addresses add-on.** An add-on product can add IP addresses to the licence or API key it is ordered for (**Extra IP addresses for the licence or API key**). When the add-on is activated, by staff or automatically after payment, the licence or API key can hold that many more, and the IP addresses the client entered with the add-on go on its list. It applies when the licence or API key has a server limit. Cancelling the add-on takes the extra places back. Other add-ons are unchanged. [Server limits guide](https://clientfence.com/docs/products-and-orders/client-ip-limits/#sell-extra-servers-as-an-add-on)
- **Orders in Needs attention.** The admin dashboard's **Needs attention** card shows paid orders waiting for manual setup, orders waiting for review, failed setups and failed renewals, each linking to its list of orders.
- **Email button text.** The **Branding** step of **Quick setup** gets **Email button text** (Automatic, White or Dark), the text color of the buttons in the built-in emails. Automatic keeps the color picked for the brand color; White or Dark apply to them without editing the templates; a template you gave a fixed button color keeps it. [Company and branding guide](https://clientfence.com/docs/getting-started/company-and-branding/)

### Fixed

- **API key allowed IP addresses.** On an API key with a server limit, staff can no longer save an empty allowed list unless **Bind on first check** is on, as an empty list would refuse every check.
- **Synergy Wholesale sync.** **Sync Now** reads a domain's .au registrant and eligibility details and its contacts from Synergy Wholesale, instead of keeping the details entered at order time. If the contacts can't be read, the admin domain page says so and keeps the last known contact. ([#157](https://github.com/cPFence/clientfence/issues/157))
- **Add-ons list.** The admin add-ons list shows descriptions as plain text, without Markdown marks.
- **Failed automatic payment email.** The payment provider's reason (for example PayPal's note to the shop) is quoted and named as the provider's reply, on its own line, so it no longer reads as if you wrote it.

### Check after updating

- **Add-ons that sell extra servers.** To have them add the servers by themselves, open each one and set **Extra IP addresses for the licence or API key** (for example 1), then set its activation to **After Payment is Received** if you like. Add-ons already active before you set it are not changed.
- **Email template changed: "Automatic payment failed"** (code `mod_invoice_card_failed`): the provider's reason is on its own line. If you customized this template, it keeps your text: open it in Settings > Email > Email Templates and click **Reset** to use the new version.

## 1.0.69-beta.4 (2026-12-16)

Staff can give one licence or API key order its own number of servers. [Client IP limits guide](https://clientfence.com/docs/products-and-orders/client-ip-limits/#a-different-number-for-one-order)

### New in ClientFence Pro

ClientFence Pro 1.0.24 remains the current version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Added

- **Client IP limits.** Staff can set **Servers for this order** in an order's **Client IP Addresses** section. It replaces the product's server limit for that order only, for example when a client has bought extra servers. Leave it empty to use the product's limit.

### Check after updating

- **Extra servers.** If a client bought more servers than their product allows, set **Servers for this order** on that order.

## 1.0.69-beta.3 (2026-12-15)

ClientFence now records longer gateway payment IDs. Staff can retry a failed GoCardless confirmation from [Transactions](https://clientfence.com/docs/clients-and-billing/transactions/).

### New in ClientFence Pro

ClientFence Pro 1.0.24 remains the current version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Fixed

- **Payments.** A payment ID longer than 20 characters could leave an invoice unpaid after the gateway collected the money. ClientFence now stores up to 255 characters. Reprocessing an affected GoCardless confirmation applies the payment once. ([#152](https://github.com/cPFence/clientfence/issues/152))
- **Support tickets.** Canned responses appear after your draft and above your signatures.
- **Extensions.** After activating an extension, staff who lack permission to open it return to the Extensions list instead of seeing a 403 error.

### Check after updating

- **GoCardless.** For an unpaid invoice with error 1406 on `rel_id`, confirm the payment in GoCardless and check for a manual payment in ClientFence. If it still needs recording, open the failed confirmation under **Invoices → Transactions**, select **Process** and check the invoice. Do not start a new collection.

## 1.0.69-beta.2 (2026-12-15)

Enhance migrations now generate fewer false alerts, and pasted Markdown keeps its formatting in support replies. [Enhance guide](https://clientfence.com/docs/hosting-and-domains/enhance-servers/#check-services-that-need-attention)

### New in ClientFence Pro

ClientFence Pro 1.0.24 remains the current version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Fixed

- **Enhance status checks.** Daily checks skip services until they’re linked to an Enhance subscription. Linked services are still checked, even on servers closed to new orders. ([#150](https://github.com/cPFence/clientfence/issues/150))
- **Support replies.** Pasting Markdown now preserves bold text, inline code, links and fenced code blocks. Use **Ctrl+Shift+V** to keep the Markdown characters visible.

### Check after updating

- **Enhance migrations.** The next daily check dismisses old “could not be linked” alerts for services still awaiting a link. To start monitoring a service, save its **Organization ID** and **Subscription ID**.

## 1.0.69-beta.1 (2026-12-15)

Show a dashboard banner to guests only and help clients tell which domain each order covers in invoice emails. [Showcase guide](https://clientfence.com/docs/getting-started/client-theme/#show-a-banner-to-guests-only)

### New in ClientFence Pro

ClientFence Pro 1.0.24 is available. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **App Manager.** On Enhance, App Manager checks the installed WordPress version before reporting a successful update. Plugin and theme actions now show their results while the list refreshes. [App Manager guide](https://clientfence.com/docs/pro/app-manager/)

### Added in the free version

- **Guest-only banners.** In Palisade, set **Showcase → Visibility** to **Guests** to hide the banner after sign-in. The default is **Everyone**.

### Fixed

- **Module widgets.** Widgets refresh after you enable, disable or upgrade a module.
- **Invoice emails.** Hosting and domain orders show the domain name when it appears on the invoice line. Other products keep their product names.

### Check after updating

- **Customized invoice emails.** To show domain names, copy the updated order details into your invoice created, payment received, payment reminder, overdue and failed card payment templates. **Reset** replaces your edits with the default text.
- **Custom themes.** If you copied Palisade, update the theme settings and dashboard templates to use the new visibility option.

## 1.0.68 (2026-12-14)

Set a renewal price for one domain, sync billing with domain expiry and let clients switch accounts with one login. [Domain guide](https://clientfence.com/docs/hosting-and-domains/domains/)

### New in ClientFence Pro

ClientFence Pro 1.0.23 is available. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- Business plans can provision VMware vCenter servers. vCenter and Proxmox VE can choose the storage with the most free space. [VPS](https://clientfence.com/docs/pro/vps/)
- Each brand can have its own dark-mode logo. [Multi-Brand](https://clientfence.com/docs/pro/multi-brand/)
- New usage stops accumulating when a licence ends. Recorded usage is still billed. [Usage billing](https://clientfence.com/docs/pro/usage-billing/)

### Added in the free version

- **Domains.** Set an annual renewal price per domain. Domain Expiry and Next Due Date now appear separately. Optional staff and scheduled syncs can set payment due on expiry or earlier. Existing invoices stay unchanged. ([#140](https://github.com/cPFence/clientfence/issues/140))
- **Accounts.** Switch between accounts and find clients by an authorized user’s name or email.
- **Localization.** Choose the portal time zone and date format. ([#93](https://github.com/cPFence/clientfence/issues/93))
- **Support.** Save ticket drafts, insert code blocks, restrict knowledge base access and choose attachment types. ([#111](https://github.com/cPFence/clientfence/issues/111))
- **Store.** Set category order, offer new-client promotions and enable an EU contract withdrawal form.
- Let clients choose an Enhance server group at checkout. ([#106](https://github.com/cPFence/clientfence/issues/106))
- Send staff alerts to Google Chat. ([#115](https://github.com/cPFence/clientfence/issues/115))

### Changed

- Automatic payments try the primary saved method first. **Try other saved methods** is on by default. Manual payments stay manual.
- New draft lines default to taxed when tax applies, unless staff saved a different preference. Staff can untick Tax.
- **Needs attention** lists tickets awaiting staff, overdue invoices and suspended services. Bulk actions report results and skipped items.
- Supported registrars can update the existing owner contact in place. ([#121](https://github.com/cPFence/clientfence/issues/121))
- Staff can customize domain renewal reminders. ([#134](https://github.com/cPFence/clientfence/issues/134))
- Romanian translation corrected by [Eriohost](https://eriohost.ro).

### Fixed

- Income reports count new money once and deduct refunds paid out. WHMCS imports handle credit applied to invoices.
- Slow hosting panels no longer hold up other checkouts. ([#132](https://github.com/cPFence/clientfence/issues/132))
- Custom product actions run again. ([#133](https://github.com/cPFence/clientfence/issues/133))
- Tickets open after an author is deleted. Client and guest error pages hide the installation ID. ([#141](https://github.com/cPFence/clientfence/issues/141))
- Openprovider handles house number ranges, lost registration replies, company VAT numbers for .it domains and transfer codes. ([#118](https://github.com/cPFence/clientfence/issues/118)) ([#119](https://github.com/cPFence/clientfence/issues/119)) ([#120](https://github.com/cPFence/clientfence/issues/120)) ([#124](https://github.com/cPFence/clientfence/issues/124))
- SMTP uses the portal hostname. ([#104](https://github.com/cPFence/clientfence/issues/104))
- Dark-mode links stay readable with dark brand colours. ([#109](https://github.com/cPFence/clientfence/issues/109))
- Apache blocks direct requests to .phar, .phtml and .pht files. ([#136](https://github.com/cPFence/clientfence/pull/136))

### Check after updating

- Review customized invoice, failed card payment, quote and domain activation emails for automatic payment details, right-to-left formatting, quote validity and billing dates. Reset removes edits. Review the new staff renewal and withdrawal templates.
- Refresh custom themes and admin assets. Historical income totals may change.
- Grant Spaceship `contacts:read` for contact checks. For old WHMCS links, see the [Nginx guide](https://clientfence.com/docs/getting-started/nginx/).

## 1.0.68-beta.11 (2026-12-14)

Domain orders now show when the domain expires and when payment is due. You can [sync the billing date with domain expiry](https://clientfence.com/docs/hosting-and-domains/domains/#set-the-next-due-date-from-domain-expiry) or keep your current billing schedule.

### New in ClientFence Pro

ClientFence Pro 1.0.23 remains the current version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Added in the free version

- **Sync Next Due Date.** Under **System → Domain Registration → Sync**, choose how many days before expiry payment is due. Set **0** for the expiry date or **7** for a week earlier. This setting is off by default. When enabled, staff and scheduled syncs can update eligible active orders. Client syncs never move the billing date. Existing invoices keep their dates and amounts. ([#140](https://github.com/cPFence/clientfence/issues/140))

### Changed

- **Admin dashboard.** The smaller greeting uses your first name. **Needs attention** lists only open tickets waiting for staff, overdue invoices and suspended services. **Review** opens the matching overdue invoices.
- **Draft invoices.** New items start with **Tax** checked when tax is enabled, the client is taxable and the invoice has a positive tax rate. Staff can untick it. A saved preference to start unchecked still applies. Turning off tax support hides the Tax column and preserves existing items.

### Fixed

- **Domain dates.** Staff and clients see **Domain Expiry** and **Next Due Date** separately. A past billing date no longer makes a domain look expired. Suspended domains keep their recorded expiry visible. ([#140](https://github.com/cPFence/clientfence/issues/140))
- **Expiry alerts.** Domains expiring today stay under **Expiring soon** through the end of the day. The client dashboard alert opens the matching list.
- **Email history.** Opening a deleted message now shows “Email not found” instead of a server error.

### Check after updating

- **Domain activation email.** If you customized `mod_servicedomain_activated`, change “Expiry date” to “Next due date” beside the order’s billing date. **Reset** restores the default template and removes your custom edits.
- **Custom themes.** Update any copies of the dashboard, invoice, tax, domain, order and hosting templates, along with the admin theme assets.

## 1.0.68-beta.10 (2026-12-13)

Staff can set a renewal price for a single domain. They can also see what bulk actions processed, what was skipped and which renewal invoices were created.

### New in ClientFence Pro

ClientFence Pro 1.0.23 remains the current version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Added in the free version

- **Domain renewal pricing.** In **Edit Order**, set an annual **Renewal Price Override** for one domain. It replaces promotional discounts. Clear it to return to the extension’s normal rate and any applicable discounts. Existing invoices keep their amounts. ([#140](https://github.com/cPFence/clientfence/issues/140))

### Fixed

- **Domain orders.** The order summary now shows the renewal price as the main amount. If an invoice is unpaid, the page explains that the new rate applies to future invoices. ([#140](https://github.com/cPFence/clientfence/issues/140))
- **Bulk actions.** Invoice and ticket actions show how many items were processed. Skipped invoices include a reason. **Block Sender & Delete** shows separate counts for deleted tickets and newly blocked senders.
- **Renewal invoices.** The **Products & Services** tab now lists the new invoice IDs and any skipped service IDs after you issue renewal invoices.
- **Confirmations.** Success messages stay visible after the page reloads when you request a cancellation, sync a domain or add a passkey.
- **Delete Selected.** The list shows “Deleted.” once after a successful deletion. Protected built-in email templates can’t be selected for deletion.
- **Activity history.** The dashboard, System Activity and API log identify deleted staff by their original ID without linking to a missing profile.

### Check after updating

- **Custom admin themes.** If you copied `admin_default`, update your copy with the latest files, including `assets/clientfence/` and `html_custom/partial_clientfence_asset_version.html.twig`, so confirmations work after reload.

## 1.0.68-beta.9 (2026-12-13)

Account owners can now use one login across multiple accounts. This update also changes how income is reported and lets you set the portal [time zone](https://clientfence.com/docs/getting-started/languages/#time-zone) without editing a configuration file.

### New in ClientFence Pro

ClientFence Pro 1.0.23 remains the current version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Added in the free version

- **Account switching.** Client account owners can accept invitations with their existing login and use **Switch account** to access another account with the permissions they were granted.
- **Client search.** Staff can find client accounts by an authorized user’s name or email in the client list and with **Ctrl+K**.
- **Portal time zone.** Choose the time zone in the setup wizard or on the **Localization** tab under **System → Settings → System**. It determines when the dashboard day starts and when scheduled announcements and emails go out.

### Changed

- **Income reporting.** Add Funds payments count as income again. When a client pays an invoice partly or entirely with account credit, only new money received counts as income. Refunds paid out reduce income. Refunds to account credit leave income unchanged.

### Fixed

- **Top 10 Clients by Income** and **Monthly Transactions** now deduct refunds recorded manually. Refunds to account credit leave income unchanged.
- When you enter your country at domain checkout, the cart keeps your selected payment method if it’s still available.
- Code blocks enclosed in triple backticks now work when typed or pasted on a phone.
- The WHMCS 9 importer now records credit used to pay an invoice as **Credit applied**. This prevents duplicate income and incorrect refunds.
- The admin order page now shows the domain’s next renewal amount, including applicable discounts. ([#140](https://github.com/cPFence/clientfence/issues/140))
- Clients can open tickets even when a message’s author has been deleted. ([#141](https://github.com/cPFence/clientfence/issues/141))
- Error pages no longer show the installation’s Instance ID to guests or clients. ([#141](https://github.com/cPFence/clientfence/issues/141))

### Check after updating

- **Review historical income reports.** The update recalculates income for past invoices created in ClientFence, so totals for earlier periods may change. Imported invoices keep their existing figures.

## 1.0.68-beta.8 (2026-12-12)

Automatic payments charge the client's primary saved method first and can try their other saved methods after a refusal, and the gateway switch that hides a gateway from checkout now says so.

### New in ClientFence Pro

ClientFence Pro 1.0.23 stays the current version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Added in the free version

- **Try other saved methods:** when the provider refuses an automatic charge, the client's other saved methods are charged at once, the invoice's own payment method first; the client gets one email only when all of them are refused. On by default, in System → Settings → Invoices. Guide: [Saved cards and PayPal accounts](https://clientfence.com/docs/clients-and-billing/stripe-and-paypal/#saved-cards-and-paypal-accounts).

### Changed

- **Automatic payments:** the client's primary saved method is now the first one charged for the invoices paid automatically, whatever payment method the invoice or its service has (invoices set to bank transfer or another manual method are still not charged). The Payment methods page marks it **Primary**, the other methods have **Set as primary** (were "Pays invoices automatically" and "Use for invoices"), and an info icon by the title explains it.
- **Payment gateways:** the **Allow One Time Payments** switch is now **Show at checkout and on invoices**, which is what it does; automatic charges of saved methods do not depend on it. Guide: [Payment gateways](https://clientfence.com/docs/clients-and-billing/payment-gateways/).

### Fixed

- A renewal invoice was not charged automatically when the service had another payment method than the one the client had saved (for example a service on the card gateway of a client with only PayPal saved).

## 1.0.68-beta.7 (2026-12-12)

An icon for each payment method, with built-in ones for the included gateways, a card security box for PayTabs and eWAY, code blocks in the editor, Dismiss all in the bells, and fixes for service emails, staying signed in, tickets and the WHMCS import. Guide: [Payment gateways](https://clientfence.com/docs/clients-and-billing/payment-gateways/#payment-method-icons).

### New in ClientFence Pro

ClientFence Pro 1.0.23 stays the current version. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

### Added in the free version

- **Payment method icons:** clients see an icon beside each payment method on the invoice page, at checkout and on **Add Funds**, and staff see it in the gateway list. PayPal, Stripe, the bank transfer gateways and the card gateways have built-in icons; upload your own image in the **Icon** box on a gateway's page, and **Remove** brings the built-in one back. A copied gateway keeps its icon. Guide: [Payment gateways](https://clientfence.com/docs/clients-and-billing/payment-gateways/#payment-method-icons).
- **Card security box:** under the PayTabs and eWAY payment button, clients see that the card is typed on the provider's secure page and that only the card type, its last 4 digits and its expiry date are kept. Set the provider's security page link and the card marks (Visa, Mastercard, American Express, Apple Pay) on the gateway's page. Guide: [Payment gateways](https://clientfence.com/docs/clients-and-billing/payment-gateways/#card-security-box).
- **Code blocks:** the staff text editor has a code block button; typing ``` starts a code block, and text pasted between ``` lines becomes one. Code blocks show dark on the ticket page, in knowledge base articles and in emails.
- **Dismiss all** next to **Mark all read** in the staff and client area bells.
- **Import from WHMCS:** brings over the staff's own email templates in the default language. A template switched off in WHMCS comes over switched off, and so does one that needs a look first (a field ClientFence does not fill, or attachments or copy recipients, which are not brought over); the import warns about those. Guide: [Import from WHMCS](https://clientfence.com/docs/getting-started/import-from-whmcs/).

### Changed

- **Emails:** an uploaded logo for dark backgrounds (not an SVG) sits straight on the email's dark top band, without the white card, when no logo for emails is set. Guide: [Company and branding](https://clientfence.com/docs/getting-started/company-and-branding/).
- **Invoices:** a licence renewal line shows the licence's server IPs.
- **Emails to clients:** order and ticket emails are built from what the client sees, so staff notes and staff-only order form fields never reach them.
- **Apache:** requests for `.phar`, `.phtml` and `.pht` files get the 404 page, like `.php` ([#136](https://github.com/cPFence/clientfence/pull/136)). Guide: [Nginx](https://clientfence.com/docs/getting-started/nginx/).

### Fixed

- A client who paid a renewal online got no renewal or reactivation email. A suspended service paid online now sends one reactivation email with the new due date.
- The help desk auto-reply to a client's new ticket was not emailed.
- With a session lifespan longer than 24 minutes, staff and clients were still signed out after about 24 minutes without a page load. The setting now applies, also when the first page after signing in is a file download.
- An old WHMCS knowledge base link follows a redirect added for its article or category ID, whatever form the link has. Guide: [Redirect](https://clientfence.com/docs/extensions/redirect/).
- With another item in the cart, a store link's promo code applies when the client selects **Apply** and confirms emptying the cart; before, Apply stopped at an empty order question.
- An order's Active Support Tickets count opens the order's ticket list, so an on-hold ticket no longer gives an empty list, and is a plain count for staff who may not view tickets.
- A ticket search keeps the order or client the ticket list was opened for.
- The ticket reply box no longer shows a second line above a signature that starts with its own line (signatures brought from WHMCS).
- A client who cancelled on PayTabs', eWAY's or Mollie's page while saving a card got an error page; they now go back to where they started (Payment methods, or the order they were placing) with a message.

## 1.0.68-beta.6 (2026-12-12)

A knowledge base for signed-in clients only, the domain renewal reminder as a staff email, a System Health script check that a single page view cannot trigger, and fixes for checkout, ticket replies, the Pro install and the WHMCS import. Guide: [Knowledge base](https://clientfence.com/docs/support/knowledge-base/).

### New in ClientFence Pro

ClientFence Pro 1.0.23 is out. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **Pro install:** a first install switches on AI reply drafts, To-do tasks and Reminders; the other modules are installed switched off, ready to switch on in the **Modules** list on the Pro page. An update upgrades the modules that are on and leaves the ones you switched off as they are; before, every install and update switched every module on. Guide: [ClientFence Pro](https://clientfence.com/docs/pro/clientfence-pro/).

### Added in the free version

- **Knowledge base for signed-in clients:** turn on **Only signed-in clients can read it** in the Support settings. Visitors are sent to sign in first and then back to the article, and search engines do not list the articles. Guide: [Knowledge base](https://clientfence.com/docs/support/knowledge-base/).

### Changed

- **Domain renewal reminders:** the staff reminder of domains that expire soon or have expired is now a staff email template, sent to each active staff member who may manage orders. Edit it, translate it or switch it off like the other staff emails; before, a fixed English email went to the company address. Guide: [Domains](https://clientfence.com/docs/hosting-and-domains/domains/). ([#134](https://github.com/cPFence/clientfence/issues/134))
- **System Health:** **Script policy** turns into a warning only when browsers reported the same blocked script on three visits at least a minute apart, so a single page view (for example with a browser add-on) no longer causes it, and reports from an add-on's blank frame are ignored. Guide: [Security checks](https://clientfence.com/docs/accounts-and-security/security-checks/).
- **Ticket replies:** the staff reply box (after the greeting) and the new ticket form have an empty line for your message, then a line, then the signature.
- **Invoice page:** a payment gateway's second notice of a payment already recorded is no longer listed on the invoice page; **Invoices > Transactions** still lists it.
- **Import from WHMCS:** brings over help desk mailbox passwords, the mail sending (SMTP) setup and the reCAPTCHA keys (the CAPTCHA stays off), promotion use history, the key prefix and length of licence products, the seller details on invoices, and the display name and currency conversion of PayTabs and PayPal Auto-Pay. Old knowledge base addresses open the imported articles, hidden product groups stay hidden, the domain product is hidden from the store when WHMCS sold no domains, ticket files are kept, names with HTML codes show as plain text, product descriptions become points, payments whose invoice no longer exists show under their client, and Portuguese clients keep Portuguese. Guide: [Import from WHMCS](https://clientfence.com/docs/getting-started/import-from-whmcs/).

### Fixed

- A slow or failing hosting panel during checkout no longer makes other clients' checkouts wait or fail; when the panel fails, the checkout still completes and the order shows the setup error. ([#132](https://github.com/cPFence/clientfence/issues/132))
- Sites that share one database server no longer stop each other's cron runs.
- Staff-only order form fields are no longer sent to the order's client through the client API or the personal data export.
- A promo link on a hosting product shows its discount before the domain is typed.
- Staff can save a payment that has no invoice without attaching one.

## 1.0.68-beta.5 (2026-12-12)

Choose one date format for the whole site, an optional EU contract withdrawal function, corrected Romanian, sell VPS on VMware vCenter with ClientFence Business, let clients pick the Enhance server group in the cart, send staff alerts to Google Chat, choose the ticket attachment types, an automatic payment note in invoice emails, ticket reply drafts that survive a page refresh, domain contact changes that keep the owner, a store order and opening cycle per category, currencies for payments only, promotions for new clients only, old WHMCS links that open the right page, a Saved cards switch for PayTabs, eWAY and PayPal, and fixes for Openprovider, SMTP, Pay all payments, ticket emails and sign-in across brands. Guide: [VPS](https://clientfence.com/docs/pro/vps/#vmware-vcenter).

### New in ClientFence Pro

ClientFence Pro 1.0.22 is out. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **VPS on VMware vCenter and Proxmox VE (Business plan):** a server can list several datastores (vCenter) or storages (Proxmox), and each new VM goes to the one with the most free space; vCenter gets an ISO datastore for the images clients mount; each IP pool can name the network its VMs join; **Load from vCenter**, **Load from Proxmox** and **Load networks** fill the ids from lists. Guide: [VPS](https://clientfence.com/docs/pro/vps/#find-the-ids).
- **VMware vCenter VPS (Business plan only):** sell virtual servers on VMware vCenter; the provider is not in the Pro plan. Each order is cloned from a template, and clients get power actions, usage graphs, snapshots, ISO images, reinstall and the browser console (through the console relay). Guide: [VMware vCenter](https://clientfence.com/docs/pro/vps/#vmware-vcenter).
- **Multi-Brand:** each brand can have a logo for dark backgrounds, shown on the client area's dark sidebar, the dark sign-in panel and in dark mode; without one, the brand's site logo is used there. Only as many brands as your plan includes are served, switched-on brands first, oldest first; the others show **Not served** and their hostnames show the "not available" page. While the licence has lapsed, System > Brands shows a notice; your brands and their settings are kept. **Move to** lists only switched-on brands that are served. Guide: [Multi-Brand](https://clientfence.com/docs/pro/multi-brand/).
- **Usage billing:** after the licence ends, no new usage is recorded; usage already recorded is still billed. Guide: [Usage billing](https://clientfence.com/docs/pro/usage-billing/).
- **VPS:** the Detach VM confirmation names the provider instead of Proxmox. On the Pro plan, staff who test a VMware vCenter or Proxmox VE server or set up a product on one are told these providers need the Business plan, instead of a licence error.

### Added in the free version

- **Date format:** choose one date format for the whole site, such as 31/12/2026, 12/31/2026, 2026-12-31 or 31 Dec 2026, in System > Settings > System, on the Localization tab. Most dates in the admin area, the client area, emails and PDFs follow it; **Language default** keeps each language's own style. Guide: [Languages](https://clientfence.com/docs/getting-started/languages/). ([#93](https://github.com/cPFence/clientfence/issues/93))
- **EU contract withdrawal:** an optional "Withdraw from contract here" link on every client area page opens a short form that works without signing in. After **Confirm withdrawal**, a ticket is opened with the withdrawal and its date and time, and the customer gets a confirmation email with the full text. Off by default. Guide: [EU contract withdrawal](https://clientfence.com/docs/support/contract-withdrawal/).
- **Invoice email:** when a saved card or PayPal account will pay a new invoice automatically, the invoice email says which one and on what day. When the saved card expires before that day, the email asks the client to update it on the Payment methods page or pay another way instead. Guide: [Saved cards and PayPal accounts](https://clientfence.com/docs/clients-and-billing/stripe-and-paypal/#saved-cards-and-paypal-accounts).
- **Ticket reply drafts:** the message of a ticket reply or new ticket that staff or a client typed but did not send comes back after a page refresh, with a Discard link. The draft is cleared when the message is sent or the user signs out.
- **Enhance server groups:** clients can choose the Enhance server group of their website, such as a region, in the cart through a configurable option, and the website is created in that group. The choice is used only once you turn this on for each Enhance server. Guide: [Enhance servers](https://clientfence.com/docs/hosting-and-domains/enhance-servers/#let-clients-pick-the-server-group-region). ([#106](https://github.com/cPFence/clientfence/issues/106))
- **Google Chat alerts:** staff alerts can go to a Google Chat space, next to Slack, Discord and Telegram. Guide: [Chat alerts](https://clientfence.com/docs/support/chat-alerts/). ([#115](https://github.com/cPFence/clientfence/issues/115))
- **Ticket attachment types:** staff choose the file types clients and staff can attach to tickets, in the Support settings. Web pages, JavaScript, PHP, Windows programs and SVG stay blocked. Guide: [Tickets](https://clientfence.com/docs/support/tickets/#choose-the-file-types-clients-can-attach). ([#111](https://github.com/cPFence/clientfence/issues/111))
- **Category order and opening cycle:** each product category has a **Store order** (lowest first in the store tabs and the All products list) and an **Opens on** billing cycle. A category that sells monthly only opens on monthly even when the store opens on yearly, and a cycle the visitor picks stays when they switch categories. Guide: [Store and order form](https://clientfence.com/docs/products-and-orders/store-and-order-form/).
- **Currencies for payments only:** switch off **Offer in the store and client area** on a currency that a payment gateway only converts to. Guests and clients no longer see or choose it; clients and invoices already in it keep it. Guide: [Currencies](https://clientfence.com/docs/clients-and-billing/currencies/).
- **New clients only promotions:** a promotion can be kept for new clients. A client who has paid an invoice or had an order activated cannot use it; a visitor who signs up at checkout can. WHMCS codes marked "New Signups" are imported with it on. Guide: [Add-ons and promotions](https://clientfence.com/docs/products-and-orders/addons-and-promotions/).
- **Old WHMCS links:** after a move from WHMCS, links in old emails such as viewinvoice.php, viewticket.php, clientarea.php, submitticket.php and register.php open the matching page: the client's own invoice, ticket or service after sign-in, else its list. Guide: [Import from WHMCS](https://clientfence.com/docs/getting-started/import-from-whmcs/#old-whmcs-links).
- **Saved cards switch:** PayTabs, eWAY and PayPal Auto-Pay have a **Saved cards** setting (PayPal: **Automatic payments (billing agreements)**), as Mollie already had. Turn it off to take one-time payments only: clients pay each invoice on the gateway's page, and nothing is saved or charged automatically. On by default. Guide: [PayTabs](https://clientfence.com/docs/clients-and-billing/paytabs/).

### Changed

- **Romanian:** corrected by [Eriohost](https://eriohost.ro), a Romanian hosting company, across the client area, the admin area and emails: the correct ș and ț letters, the formal form in messages, and the same words for staff, hosting and the client area everywhere.
- **Domain contact changes:** with Openprovider, INWX, Dynadot, ConnectReseller and Subreg, saving a domain's Contact tab updates the owner contact in place instead of making a new one, which many registries treat as an owner change with a fee or a lock. Spaceship and ResellerClub (and Resell.biz, ResellerID and NetEarthOne) keep the owner contact when its details did not change. A change of the owner's name or company is refused with a message: make it at the registrar. Guide: [Registrars](https://clientfence.com/docs/hosting-and-domains/registrars/#contact-changes-and-the-domain-owner). ([#121](https://github.com/cPFence/clientfence/issues/121))
- **Suspended licences:** the page of a suspended or cancelled licence shows its key and its status, with the suspension reason, instead of nothing.

### Fixed

- Openprovider: addresses whose house number has a slash or a range, such as 29/C or 12-14, are accepted. ([#118](https://github.com/cPFence/clientfence/issues/118))
- Openprovider: a registration whose reply was lost counts as done when the domain is in your Openprovider account, instead of failing. ([#119](https://github.com/cPFence/clientfence/issues/119))
- Openprovider: a `.it` domain whose owner is a company is registered with the client's VAT number. ([#120](https://github.com/cPFence/clientfence/issues/120))
- Openprovider: the transfer auth code is read for extensions that keep none until one is made; when it is empty, a new one is made. ([#124](https://github.com/cPFence/clientfence/issues/124))
- Realtime Register: changes to the owner's address, email or phone on a domain's Contact tab now reach the registrar; they were not sent before. A change of the owner's name or company is refused with a message: make it at the registrar.
- ResellerClub: a domain sync reads the owner's details from the owner contact, and a second address line is sent.
- Staff can save a domain's contact details without a company or a second address line.
- SMTP: ClientFence greets the mail server with the portal's host name instead of `[127.0.0.1]`, which some mail relays refuse. ([#104](https://github.com/cPFence/clientfence/issues/104))
- With a very dark brand color, links in dark mode are readable; the update writes the brand stylesheet again. ([#109](https://github.com/cPFence/clientfence/issues/109))
- Menus on staff detail pages (invoice, order and others) are no longer cut off at the edge of the page card, and long menus such as the invoice PDF language list scroll.
- With ClientFence Pro and Cookie Consent on, client pages no longer fail after an update or a cache clear on sites with PHP's default memory limit (128 MB).
- A part payment on an invoice that pays several invoices at once (Pay all, or invoices the client ticked) stays set aside for it until the rest arrives; another invoice could use it as credit before.
- With Multi-Brand, a client session used on another site of the same install is kept there only when that site lets the account in; otherwise the client is signed out.
- Importing certain HTML-only emails no longer holds up the import of every mailbox.
- A ticket message with tens of thousands of Markdown marks is shown as plain text instead of making the ticket page fail.
- Mail import no longer treats an email as DKIM-verified when the ticket would show different headers from the ones the DKIM signature covers.
- The update and the Pro install name the file the web server cannot write, instead of saying another update is in progress.
- The "no access to the module" message for staff now names the module in Romanian.
- A free first month from a promo code on the product order page now goes on to set up automatic payments when a payment gateway has "Free orders" on, as the cart page already did. Before, the service started without any saved payment method.
- Order form fields kept for staff (such as WHMCS "Admin Only" fields brought over by the importer) are no longer shown to clients on the order page and the service page, and a client can no longer set them.
- A promo code in the order link (`?promo=CODE`) shows its discount as soon as the page opens, before the order questions are answered.
- An email signature on several lines keeps its line breaks in every email.
- "Store opens on" no longer offers 4 and 5 years, which the store cannot show.
- A custom product's plugin is loaded again, so its actions (activate, renew, suspend, cancel and the others) run instead of failing. ([#133](https://github.com/cPFence/clientfence/issues/133))
- PayTabs: an invoice converted to another currency for payment also shows its amount in the invoice's own currency on PayTabs' page, as an approximate figure.
- A licence page shows **Set on the first check** for an IP address, domain, version or path that the first licence check will save, instead of "All IPs" or "All Hosts".

### Check after updating

- **Email template changed: "Quote #..."** (code `mod_invoice_quote`): the "Valid until" date shows the stored day for every time zone. If you customized this template, it keeps your text: open it in Settings > Email > Email Templates and click **Reset** to use the new version.
- **Email template changed: "Invoice #... is ready"** (code `mod_invoice_created`): adds the automatic payment note and the expired card warning. If you customized this template, it keeps your text: open it in Settings > Email > Email Templates and click **Reset** to use the new version, or copy the new part into yours. Language versions of it keep their own text too: copy the new part into each, or remove a version to use the new default.
- **Spaceship:** give your Spaceship API key the `contacts:read` permission (API Manager). Without it, a contact change makes a new owner contact as before, without the name and company check, and a warning goes to the log.
- **Nginx:** to send old WHMCS links to the right page, add the new location rule from the [Nginx guide](https://clientfence.com/docs/getting-started/nginx/). Apache and LiteSpeed need nothing.

## 1.0.67 (2026-12-08)

Sell DNS hosting at Bunny DNS with ClientFence Pro, and a cookie notice with a Reject button. Guide: [DNS Providers](https://clientfence.com/docs/pro/dns-providers/).

### New in ClientFence Pro

ClientFence Pro 1.0.15 comes out with this release. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **DNS Providers:** sell DNS hosting at Bunny DNS. Each activated order creates its zone at Bunny DNS, and clients manage its records and turn DNSSEC on or off. Guide: [DNS Providers](https://clientfence.com/docs/pro/dns-providers/).
- **Multi-Brand:** a brand that offers only its own copy of Stripe or PayPal now saves its clients' payment methods on that copy and charges them there automatically. Guide: [Multi-Brand](https://clientfence.com/docs/pro/multi-brand/#offered-catalogue).
- **Requirements before you install:** the ClientFence Pro page shows whether your website's PHP loads sodium, the ionCube Loader 15.0 or newer and bcmath, each OK or Missing. Guide: [Requirements](https://clientfence.com/docs/pro/clientfence-pro/#requirements).

### Added in the free version

- **Cookie Consent:** the notice has a Reject button next to Accept, and a Cookie settings link in the footer lets visitors change their choice. The built-in notice text no longer says that using the site means consent. While the extension is on, the theme's footer JavaScript runs only after a visitor accepts. Guide: [Cookie Consent](https://clientfence.com/docs/extensions/cookie-consent/).

### Fixed

- The dashboard's "Domains expiring within 30 days" link opens only those domains, not every active domain. ([#101](https://github.com/cPFence/clientfence/issues/101))
- The HostFact import reads clients, products, hosting and domains on every HostFact install; on some it found none and stopped at the invoices.
- The Pro install checks the ionCube Loader version before downloading and names the version needed, instead of failing when the modules are switched on.
- The update settings help text names the bell notification, email and dashboard banner.

## 1.0.66 (2026-12-07)

Update notices in the bell, on the dashboard and by email, for ClientFence and ClientFence Pro releases. Guide: [Update ClientFence](https://clientfence.com/docs/maintenance/update/).

### New in ClientFence Pro

ClientFence Pro 1.0.14 comes out with this release. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **Pro update notices:** Super Administrators get a notification in the bell, a dashboard banner and an email when a new release of the Pro modules is ready to install. Guide: [Update the modules](https://clientfence.com/docs/pro/clientfence-pro/#update-the-modules).
- **Proxmox VPS:** the usage graphs show data on Proxmox servers that keep their usage history in the older format. Guide: [VPS](https://clientfence.com/docs/pro/vps/).

### Added in the free version

- **Update notices:** when a new ClientFence release is out, the staff who may install updates get a notification in the bell, one email, and a dashboard banner until the release is installed. It replaces the Update Available alert.

## 1.0.65 (2026-12-07)

A Domains page for clients, ticket emails per help desk and ticket CC recipients as in WHMCS, and product categories with their own link, texts and payment methods. Guide: [Client Domains page](https://clientfence.com/docs/hosting-and-domains/client-domains/).

### New in ClientFence Pro

ClientFence Pro is out of beta, and these features are added. See the [Pro plans](https://clientfence.com/docs/pro/clientfence-pro/).

- **Client Security Center with cPFence:** clients see the WAF status, malware scans, quarantined files and the LogSpot traffic dashboard of their Enhance websites, and can restore a file or mark it as safe. Guide: [Client Security Center](https://clientfence.com/docs/pro/security-center/).
- **Client App Manager on Enhance:** clients install WordPress or Joomla, manage its users and updates, and open their site's admin area. Guide: [Client App Manager](https://clientfence.com/docs/pro/app-manager/).
- **Email-only hosting on Enhance:** sell mailbox packs with a set mailbox count and size; clients get Email, webmail and the mail DNS checks. Guide: [Email-only hosting](https://clientfence.com/docs/pro/email-hosting/).
- **DigitalOcean and Linode VPS**, next to the other cloud providers and Proxmox. Guide: [VPS](https://clientfence.com/docs/pro/vps/).
- **To-do tasks:** assign work to staff or a group, link a client and see what is open or overdue. Guide: [To-do tasks](https://clientfence.com/docs/pro/to-do-tasks/).
- **Reminders:** one-time or repeating reminders for yourself or your team. Guide: [Reminders](https://clientfence.com/docs/pro/reminders/).
- **Bulk domain editor:** change TLD prices and client domains in bulk, with a preview. Guide: [Bulk domain editor](https://clientfence.com/docs/pro/bulk-domain-editor/).

The Pro tools are in a new Pro Tools admin menu.

### Added in the free version

- **Domains page:** clients get a Domains page with search, filters, the expiry date with days left and the renewal price, and can set up to five default nameservers for new domains. The dashboard's Expiring soon card becomes a Domains card, and domains leave the Services list. The theme setting "Show the Domains page" turns it off.
- **Ticket emails per help desk, as WHMCS:** each help desk has Assigned staff who get its new ticket and client reply emails (all ticked by default), and each staff member has a Ticket emails switch on their profile. A client reply on an assigned ticket goes only to the assigned staff member. A help desk can stop the ticket opened email for tickets that clients and guests open.
- **Ticket CC recipients, as WHMCS:** staff and clients add CC addresses to a client ticket, also on the open ticket forms. CC recipients get the ticket opened email and staff replies, and their email replies are added to the ticket. The WHMCS import brings over the CC lists of client tickets (guest tickets have no CC recipients). Guide: [Tickets](https://clientfence.com/docs/support/tickets/#cc-recipients).
- **Product categories, as WHMCS product groups:** each category has its own link (/order/category/name), a Hidden switch, a headline, a tagline, a features list, and the payment methods its products may be paid with.
- **Custom PDF layouts for quotes and statements**, as for invoices (custom-quote.twig and custom-statement.twig).
- Extensions can add tabs to the client hosting account page and order fields to Orders > Add New Order.

### Changed

- The help desk Email no longer gets the staff ticket emails.
- The client area footer (footer text, footer links and custom pages set to show in the footer) also shows on the sign-in, sign-up and password reset screens, as in WHMCS.
- **Ticket emails from the help desk, as WHMCS:** a help desk that imports a mailbox sends its ticket emails from its own Email, named with your sender name and the help desk name, and clients' replies go back to it. The mailbox sign-in is never shown to clients. Your mail server must allow sending from that address. Help desks that do not import a mailbox keep the sender of the email settings. Guide: [Help desks](https://clientfence.com/docs/support/helpdesks/#the-help-desk-email).
- Staff email history, email details and the email queue show the time, and Date is the first column of Email history and the client's Emails tab.
- The welcome email after sign-up is listed in the client's Emails history, as in WHMCS, and the Emails page says which emails are not listed ([#100](https://github.com/cPFence/clientfence/issues/100)).
- A client made by staff gets the "Please confirm your email address" email when email confirmation is required, as in WHMCS.
- The staff New client form opens on the default currency, and a client made by staff without a currency gets the default one.
- A domain's renewal invoice line says renewal, not registration, and the domain renewed email names the domain.
- **Nominet:** switches to the new .uk platform on 11 May 2027 (Nominet moved the date from 9 February).
- **DNS hosting:** an unpaid order no longer holds the zone name, and a domain ending the store sells (such as co.uk) cannot be ordered as a zone.
- **Openprovider:** TLDs and prices > Get it again asks for 75 TLDs per request instead of 25, so it finishes sooner ([#96](https://github.com/cPFence/clientfence/issues/96)).
- The select all box of admin lists unticks when a row is unticked.
- Button labels that meant something else in Italian, Russian, Arabic, Persian, Hungarian, Thai, Ukrainian and Traditional Chinese are corrected.
- System > Settings > ClientFence Pro: installed modules link to their page, their settings or their guide, and the licence key can be changed while the licence is active.
- For accounts without a control panel sign-in, the hosting activation email leaves out the control panel part, says "account" instead of "hosting account" and points to the client area.
- Staff pages say "Main site" instead of "Primary site".

### Fixed

- HostFact import no longer stops at the subscriptions with "Invalid filter 'sort'" ([#86](https://github.com/cPFence/clientfence/issues/86)).
- **Openprovider:** TLDs and prices > Get it again works again (it stopped at once in 1.0.64) ([#96](https://github.com/cPFence/clientfence/issues/96)).
- The Account Balance card no longer shows "¤0.00" for a client without a currency, and their first wallet top-up works.
- Welcome emails for an order paid from account credit now include the service details, such as the hosting login and the licence or API key, and renewal emails show the new due date.
- An update that stops with a PHP fatal error while its files are applied now rolls back, instead of leaving the site answering 503.
- Staff downloads of client files, ID documents, ticket attachments and receipts check that the staff member may view that record.
- Staff cannot delete an invoice while a bank payment of it is clearing.
- Deleting an order now also closes its waiting cancellation request, so Orders > Cancellation requests no longer lists an order that is gone.
- ResellerClub and Namecheap write their full replies, with transfer codes and contacts, to the activity log only when debug logging is on.
- Sign-in sessions: a session ID the site never issued is replaced.
- Staff whose role allows Products but not Orders can open product pages (they got "You do not have access to the order module").
- In Arabic and other right-to-left languages, long mailbox names on the client Email tab and long domain names on the hosting cards are cut at the end on phones, so the start of the name stays visible.
- When a domain's registrar record no longer exists, the domain actions that need it show "This domain has no registrar. Choose one in the Registrar field of the domain first." instead of a PHP error, and its order can be deleted.
- Search pickers on staff forms (client, staff and affiliate) no longer show their placeholder next to the chosen value.
- **WHMCS import:** authenticator app two-factor sign-in of clients and their users from WHMCS 9.1 is imported when the WHMCS encryption key is entered (it was dropped for every client).
- A nightly backup from cron is no longer refused with "The folder ... is inside the website" when the backups folder is outside the site.
- When a failed update or ClientFence Pro install puts the database back, staff and clients stay signed in, so the Pro page shows why the install failed instead of the sign-in page.

## 1.0.64 (2026-12-01)

Server groups as in WHMCS: one hosting product on several servers, an import from HostFact, and orders from new clients held for review. Guide: [Server groups](https://clientfence.com/docs/hosting-and-domains/server-groups/).

### Added

- **HostFact import:** staff can bring clients, products, hosting services, domains and invoices across from HostFact through its API, on the same import page as WHMCS. HostFact has no currencies, so amounts come in the default currency, and clients set their own password with Forgot password ([#86](https://github.com/cPFence/clientfence/issues/86)).
- **Hold orders from new clients:** a switch in the Orders settings holds every client-area order from a client without an active order under Orders > Waiting for review; its invoice stays a draft until staff approve or refuse it.
- **Server groups:** a hosting product can use a group of servers. New accounts go to the least full server, or fill the servers in the group's order, and skip inactive and full ones. Servers get a maximum number of accounts. The WHMCS import brings its server groups across.
- **Server and username of a hosting service:** staff can set which server and username an existing account uses, saved in ClientFence only (for imported or moved accounts).
- **Orders > Move services by account list:** for panels that cannot look accounts up, paste the server's account list (one "domain username" per line; cPanel's /etc/trueuserdomains as it is). Each listed service is linked to that server and username; nothing is created on the server.
- **Subreg:** WHOIS privacy on and off (Subreg does not offer it for .cz and .eu), and Get EPP Code shows the code or has Subreg email it to the domain contact ([#82](https://github.com/cPFence/clientfence/issues/82)).
- **ClientFence Pro (coming soon):** a card on System > Settings and a Pro page for the paid plans: Cloud and Proxmox VPS, Multi-Brand, usage billing and AI reply drafts. Licences are not on sale yet.
- **Nameserver 5:** a fifth nameserver, as WHMCS: the default nameservers (System > Domain Registration > Nameservers), the staff and client domain pages, the order form, hosting servers and the domain emails.

### Changed

- On a client's page, Invoice Selected Items asks first, and services with the same next due date and payment method go on one invoice, as WHMCS.
- On Invoices, Mark Unpaid and Send Reminder ask first.
- **Nominet:** ready for the new .uk platform. From 9 February 2027 it switches by itself: a new address, transfer codes for transfers and for Get EPP Code, and a .uk transfer adds one paid year, so check your .uk transfer prices. Until then it keeps the current platform; its settings now also take a client certificate.
- The staff ticket list follows WHMCS's column order and shows each ticket's last reply time.
- A new hosting server starts with a maximum of 200 accounts, and the maximum counts only when a server group picks the server, as in WHMCS.
- Send Email from a client's page sends from the Email settings sender (it used the company email).
- NameSilo, OpenSRS and CentralNic Reseller: the domain page says the transfer code was emailed to the domain contact, instead of showing that sentence as the code.
- Upgrades and downgrades keep a yes/no or quantity option the client chose when the new product has its own option with the same code, at the new product's price.
- With Disable New Signups on, new clients can still create their account to place an order: the sign-up page opens once a product is in their cart, and stays closed without one.
- Client area and store pages show a small "Powered by ClientFence" link at the bottom (no version number). It has no setting; ClientFence Pro plans remove it.
- Quotes, the quotes list and the account statement show amounts in the format of the page language, like the rest of the client area ([#93](https://github.com/cPFence/clientfence/issues/93)).
- The Ctrl+K settings search also finds the Domain Registration, Hosting Plans and Servers, Tax Rules, Payment Gateways and Update pages and their tabs (for example "nameserver"), and knows more common words, such as registrar, panel and gateway names.
- Invoice Settings > Tax Number Label has language versions, like Document Title.
- **Openprovider:** uses API v1 (Openprovider switches v1beta off on 30 June 2027).
- Renewal invoice lines show the renewal period counted from the service's due date, for example "example.com (Dec 1, 2026 - Nov 30, 2027)", also when the invoice is made before the due date. The dates are in the client's language. A service without a due date gets no dates, and invoices made before the update keep their text.

### Fixed

- The DNS hosting email templates pass Email Templates > Bulk Actions > Validate All ([#91](https://github.com/cPFence/clientfence/issues/91)).
- Orders > Add New Order asks for the domain of a DNS hosting product, and a blank domain gets a clear message instead of an error (staff could not order DNS hosting there).
- System > Settings and Extensions show a cog for a module without its own icon (the icon was broken).
- With the staff area at /staff, the staff sign-in opens (it showed Page not found).
- Client pages whose address starts with the staff area's address (for example /staff-news with the staff area at /staff) open in the client area.
- WHMCS import: credit notes with offset lines come in with the right amounts, and a rounding line keeps the WHMCS total when needed.
- Imports from Upmind, Blesta, ClientExec, FOSSBilling and Paymenter name their source in what they save, such as the client's credit history and order history (they said WHMCS).
- Quotes no longer link to an invoice that was deleted.
- On a client's page, actions such as Close Client Account no longer open a page that was not found after a Profile sub-tab was used ([#95](https://github.com/cPFence/clientfence/issues/95)).
- Products of a service module switched off in Extensions no longer show in the store, cart, checkout or add-on offers, and their product page opens again (it showed an error).
- Extensions no longer uninstalls a service module while orders of it exist (after a new install, an old order could open another client's service).
- TLDs and prices > Get it again no longer fetches Openprovider's whole price list in one long request (it could fail with "MySQL server has gone away"): Openprovider, Enom and OpenSRS prices are fetched in short steps ([#96](https://github.com/cPFence/clientfence/issues/96)).
- Recording payments is safer against a database error in the middle: staff Mark as Paid saves the receipt, the account credit and the paid status together, a part payment saves its receipt and credit together (retried with the same reference, it is not credited twice), and Apply Credit that covers the invoice sets the credit aside and pays it together ([#97](https://github.com/cPFence/clientfence/issues/97)).
- TLDs and prices > Get it again with a wrong OpenSRS username or API key stops at once with OpenSRS's message (it went through every TLD for about an hour).
- Updating a domain's nameservers at the registrar needs at least two filled-in nameservers: a blank Nameserver 1 or 2 sent through the API was saved.

## 1.0.63 (2026-11-25)

### Added

- **DNS hosting product:** a built-in product type that creates the client's zone at Cloudflare, PowerDNS, Hetzner DNS, ClouDNS, DigitalOcean or deSEC, with a records page, the nameservers to use and DNSSEC where the provider offers it ([#73](https://github.com/cPFence/clientfence/issues/73)).
- **More hosting panels:** Dashmox, NovaPanel, CyberPanel and OpenPanel ([#72](https://github.com/cPFence/clientfence/issues/72)).
- **SVG logos**, and a Restore default button on each brand image ([#65](https://github.com/cPFence/clientfence/issues/65)).
- **Products and services on the ticket page:** the client's services at the top of an admin ticket, as in WHMCS (amount, billing cycle, signup date, next due date, status); each opens in a new tab.
- **Edit a client's reply** on a ticket, as in WHMCS, for example to remove a password the client posted. The edit history keeps the old text and who made each edit.
- The staff "New reply from client" email shows the client's reply.
- **Language versions of the texts clients see:** invoice notes, company signature and legal texts, the email signature, store title, maintenance message, bank transfer instructions, suspension and cancellation reasons, and escalation replies.
- **Import Products step:** before an import from Upmind, Blesta, Clientexec, Paymenter or FOSSBilling, choose for each source product whether it stays custom or becomes a hosting product on a chosen server and plan.
- **Orders > Move services:** move the services of one product to another product in bulk.
- **Failed staff sign-in email:** the Super Administrators get an email at once when a staff sign-in fails, as WHMCS.
- The domain checker, contact and sign-in embeds take the client area's look: brand colours, font, buttons and fields, in light and dark mode.
- **Registrars:** Update and Test Connection on the registrar settings page, showing how long the registrar took or its error.

### Changed

- Admin and client forms wait up to 130 seconds for a slow panel or registrar before showing a time-out (was 30).
- Product and add-on descriptions keep their formatting (paragraphs, headings, bold, links) on the store card and at checkout, and their translations get the same editor.
- Domain actions a registrar does not support are disabled with the reason, and clients no longer see the registrar's name in errors; an empty transfer code from a registrar now tells the client to contact support ([#79](https://github.com/cPFence/clientfence/issues/79)).
- Changing an order's billing cycle in Edit Order stops its gateway subscription, as Recalculate on Save does.
- Email templates a release adds are listed under Email Templates right after the update.
- Staff ticket emails go only to staff who may view tickets.
- Country and network lookups (sign-in history, the staff sign-in country rule, IP Lookup and Antispam hosting networks) use current data again; installs still refresh it every week, and the earlier source had stopped updating.
- Security updates: Symfony 7.4.23 and Twig 3.31.1.

### Fixed

- Ticket replies and notes keep their line breaks, on the ticket pages and in the ticket emails.
- The client's name on a ticket reply links to the client's account.
- The admin reply editor is tall again.
- Gateways that take only recurring payments were hidden on the order and cart pages; an invoice that cannot become a subscription now opens the invoice page instead of an error ([#83](https://github.com/cPFence/clientfence/issues/83)).
- A registrar's price list fetch no longer stops after 30 seconds on a slow registrar such as Openprovider.
- Login to Control Panel (Enhance) works after the client deletes their website in Enhance.
- WHMCS import: products without a server group import as hosting when a server of their module was imported, and existing staff get their WHMCS signature.
- Saving settings no longer leaves config.old.php in the web root ([#80](https://github.com/cPFence/clientfence/issues/80)).
- Registrar and payment gateway settings forms mark required fields before saving.
- With Quantity Selection on, the order page of a domain or DNS hosting product no longer fails for clients and guests.
- In Arabic emails, summary labels no longer touch their values, and the invoice number in the email body keeps its # in front.
- Network issue emails give the status, priority and built-in labels such as All services in each client's language.
- The hosting server edit form shows a saved login the panel does not keep hidden, such as Enhance's Organization ID, so a change saves without typing it again.
- The support ticket a payment receipt upload opens is in the language the client is using.
- A failed activation or renewal no longer writes a double full stop in the order history.
- Domain name placeholders are no longer cut off in right-to-left languages.
- Opening and saving a description or article no longer drops text that looks like a tag, such as <domain>.

## 1.0.62 (2026-11-22)

### Added

- **Email layout:** one header, footer and CSS around every email, in Email Settings > Email Layout, as WHMCS's global email header and footer. Built-in templates now hold only their message; a template you edited before keeps its own design until you reset it.
- **Subreg and Spaceship registrars** built in ([#56](https://github.com/cPFence/clientfence/issues/56)).
- **Default domain contact:** Settings > Domain registration > Contacts sends one company contact as the admin, tech and billing contact of every domain, as WHMCS; the registrant is always the client, and the client's Contact tab says its form updates the registrant. "Use the client's details" stays the default.
- **Change a domain's registrar** from its admin page, for a domain moved to another registrar ([#58](https://github.com/cPFence/clientfence/issues/58)).
- The checkout summary shows what the domain renews at, next to the plan's renewal, and the client's domain page shows what its next renewal costs, tax included.
- **Tax rule names per language:** a tax rule (Settings > Tax) has a name for each language, shown on the client's invoices, quotes and checkout.
- **Hide Birthday and Gender:** one switch in Clients > Settings > General takes both fields off the client's sign-up, checkout and profile pages.

### Changed

- System Health's Release files unchanged check no longer counts the root .htaccess, where you add your own rules; Pack .htaccess rules still checks ClientFence's own blocks.
- A domain registration or transfer asks for the client's address, city, postal code, phone and country before payment, so the registrar can register it; a staff order or quote for a client whose profile lacks them is refused until they are added.

### Fixed

- Enhance plans imported a limit left at 0 in Enhance, such as Addon domains, as Unlimited.
- On an Enhance plan without mailboxes, the client area showed no mailbox limit instead of none.
- Staff sign-in limit: saving the countries together with an IP list that is switched off but holds your address is no longer refused as a lock-out.
- An email template language version or the email layout using a tag emails can't run, such as include, is refused when you save it, instead of failing when the email is sent.
- A PayPal subscription can be tried again on the same invoice after an abandoned try; an invoice whose PayPal subscription is already set up says so instead of offering a second one ([#63](https://github.com/cPFence/clientfence/issues/63)).
- A wide logo no longer runs over the Admin tag in the admin menu.
- An email template or layout that can't be saved no longer shows an internal template name in the error.
- A help desk's Close Tickets After set to 0 closed every answered ticket at the next cron; 0 now turns automatic closing off, as WHMCS.
- A long Upgrade / Downgrade or Change options list in the client area scrolls, so its Continue button can be reached.
- The checkout's domain box has room for longer domain extensions, which were cut off.
- The email template list shows one subject for a template with two, such as IP address change approved or refused.
- Code boxes (email templates and layout, embed code, blocked IPs) stay left to right in right-to-left languages, and email and ticket subjects, domain names and extensions (.com) show the right way round.
- Saving a built-in email template without changes, or only adding a language version, marked it Customized, so it stopped following built-in updates and the email layout; templates saved this way follow the built-in again after the update.
- An email layout that can't be saved names the box (Header, Footer or CSS) and its line.
- The email template and layout editors no longer show internal notes in the built-in text.

## 1.0.61 (2026-11-20)

The WebHosting|4U registrar built in, domains for up to 10 years, and payment gateway and registrar keys stored encrypted. Guide: [Registrars](https://clientfence.com/docs/hosting-and-domains/registrars/).

Several fixes in this release build on the work of [FOSSBilling](https://github.com/FOSSBilling/FOSSBilling), with thanks to its team and [@admdly](https://github.com/admdly): the PDF download sign-out, Add Funds income, the activity log index, encrypted gateway and registrar keys, currencylayer rates, Plesk sign-in, the client-area error messages and the breadcrumb link. Some were adapted for ClientFence.

### Added

- WebHosting|4U registrar: sells .gr, .ελ and about 295 other extensions through a WebHosting|4U reseller account. Thanks to [scool](https://community.cpfence.app/u/scool). A registrar set up from their module keeps its settings.
- Domains can be registered for up to 10 years (Allowed Registration Periods per TLD); without a list a TLD offers five years from its minimum. A 10-year term renews for 9 years. Reported by [scool](https://community.cpfence.app/u/scool).

### Changed

- System Health checks every release file for changes, not only ClientFence's own files.
- A domain transfer takes the extension's shortest period (for example 2 years for .gr) instead of always 1 year.
- Payment gateway and registrar keys and passwords are stored encrypted. The update encrypts the saved ones.
- The daily activity log clean-up is faster on large installs.

### Fixed

- Staff and clients were signed out when downloading an invoice PDF in Chrome.
- A registrar's Prices tab shows the new extensions after a first price fetch instead of "Nothing to show".
- Domains imported from WHMCS with 6 to 10-year terms now renew.
- Renew Now tells the client from which date a domain can be renewed when the registry's 10-year limit is reached.
- Add Funds was counted as income twice (the Add Funds invoice and the invoice its credit paid) in Stats, the dashboard and TrustScore. Saved figures are corrected; imported ones are kept.
- After an update signed staff out, signing in could open a client-area address and show "Page not found".
- Maintenance mode blocked the staff passkey sign-in and password reset. ([#54](https://github.com/cPFence/clientfence/issues/54))
- currencylayer exchange rates failed to update.
- Plesk sign-in behind Cloudflare or another proxy used the proxy's IP.
- Client-area pages showed red error messages from other scripts such as the captcha or Stripe.js.
- The home icon in the breadcrumbs of the admin client, custom page and mass mail pages was not a link.
- PDF invoices print the client's full country name instead of its code. ([#53](https://github.com/cPFence/clientfence/issues/53))
- On iPhone, the client and staff sign-in pages opened a passkey sheet on load that did nothing. ([#55](https://github.com/cPFence/clientfence/issues/55))

## 1.0.60 (2026-11-19)

Custom client fields like WHMCS, and the service page in WHMCS's terms. Guide: [Custom client fields](https://clientfence.com/docs/clients-and-billing/custom-client-fields/).

### Added

- Custom client fields as in WHMCS (System → Settings → Client, Custom Fields): Text Box, Link/URL, Password, Drop Down, Checkbox and Text Area, with select options, description, validation, display order, Admin Only, Required, Show on Order Form, Show on Invoice and translations. Password answers are stored encrypted. The WHMCS import brings the fields with these settings.
- Show on Invoice: the answer prints on invoices made from then on (invoice page, print view and PDF).
- Module Commands row on the admin service page's Details tab, as in WHMCS: Create, Suspend, Unsuspend, Terminate, Renew and the product's main commands, with a More menu for the rest.
- Payment Method per service on Edit Order: renewal invoices preselect it, and services with different methods renew on separate invoices. The WHMCS import brings each service's payment method.
- Edit Order: Recalculate on Save reprices a service from its product, and First Payment Amount shows the first invoice.
- Wallet amount buttons per currency (System → Settings → Currency, Add Funds preset amounts). Left blank, the usual amounts are converted with the currency's rate.
- Imports: download the import plan and, after the import, an audit file as CSV.

### Changed

- Services are named as in WHMCS: Products & Services tab on the admin client page with links on its Overview, the Addons tab on every main service, and services instead of orders in the client area.
- Edit Order: Price is now Recurring Amount.

### Fixed

- Invoices show your company number with your company details on the invoice page, the print view and the PDF. ([#53](https://github.com/cPFence/clientfence/issues/53))
- Invoices show your company address on separate lines, as in your settings. ([#53](https://github.com/cPFence/clientfence/issues/53))
- The invoice page and print view show your bank details only when Display Bank Account Information on Documents is on, as the PDF does. ([#53](https://github.com/cPFence/clientfence/issues/53))
- Ending a service without a reason writes "Order canceled" in its history, not "Canceled order for "; with a reason it reads "Order canceled: <reason>".

## 1.0.59 (2026-11-19)

Client options from WHMCS: per-client switches and an Inactive client status. Guide: [Client options and the Inactive status](https://clientfence.com/docs/clients-and-billing/client-options/).

### Added

- Client options on the client's Profile, as in WHMCS: Overdue Notices, Separate Invoices, Disable CC Processing, Marketing Emails Opt-in, Status Update and Allow Single Sign-On, next to Tax Exempt. Each change is logged.
- Inactive client status: an Inactive client signs in, orders, pays and opens tickets as an Active one. An optional automatic status update (System → Settings → Clients) sets clients without services Inactive once a day, and Active again when they have one; a new order sets them Active at once.
- Mass Mail: a Marketing email switch per message. Clients who opted out are skipped only for marketing messages; service notices reach every client in the filter.

### Changed

- The WHMCS import brings these client options, except Allow Single Sign-On (in WHMCS it covers sign-in from other apps, not Google), and keeps Inactive clients.

### Fixed

- Clients imported from Blesta, ClientExec, Upmind, FOSSBilling or Paymenter were saved as opted out of marketing email; the update opts them in again.
- Getting TLD prices from a registrar no longer turns off transfers for TLDs with a free transfer, such as .uk: the transfer is priced with your transfer markup and rounding (a percent markup keeps it free), and a new .uk TLD with a free transfer does not require a transfer code. For TLDs imported before this fix whose price list now shows a transfer cost of 0, turn Allow Transfer on, and for .uk set Require Transfer Code to No. ([#52](https://github.com/cPFence/clientfence/issues/52))

## 1.0.58 (2026-11-19)

A fixes release from the QA rounds: renewal invoices use part of the account credit, view-only staff see fewer controls they cannot use, and many billing, ticket, date and language fixes.

### Added

- Company name and address per language: in System → Settings → Company Details, choose a language and enter the name and address as they read in it (for example Cyrillic or Arabic script). Emails, the client area, and new invoices, quotes and statements use the client's language; an empty field shows the default. ([#51](https://github.com/cPFence/clientfence/issues/51))
- PayU India payment gateway: clients pay in rupees on PayU's page (cards, UPI, net banking, wallets), with refunds. Not yet tested with a real PayU account.
- CCAvenue payment gateway: clients pay on CCAvenue's page, with refunds. Not yet tested with a real CCAvenue account.
- Porkbun domain registrar: register, renew and transfer domains, name servers, contacts and a TLD price import. Not yet tested with a real Porkbun account.
- A "Support ClientFence" button on System → Update opens clientfence.com/sponsor in a new tab.

### Changed

- System Health has two backup checks, Database backup and Site files backup, that look at every source (the daily database backup and cloud copies) instead of one fixed backup folder.
- When an update finishes, a welcome screen shows the new version; Continue opens the sign-in page.
- Check for Updates and other actions that reload the page keep the loading animation until the next page shows.
- With several Enhance servers, an order's Change Hosting Plan list leaves out plans imported from another server. Plans made by hand, and plans imported before 1.0.58 while several Enhance servers were set up, are still listed for every account.
- Renewal invoices take part of the account credit: when the credit does not cover a renewal invoice (from the cron, a staff renewal or the client's Renew Now), it is applied and only the rest is due. Checkout is unchanged.
- An add-on bought for a service that is already paid ahead is charged up to the service's due date; the recurring price stays one period.
- The cron no longer suspends an expired service while its renewal invoice is still a draft, which the client cannot see or pay; it waits until the invoice is approved.
- Console commands refuse to run as root when the site's data folder belongs to another user, and `system:update` always refuses root. `cron.php` and `cron:run` started as root switch to the site's user, and stop with a message when they cannot.
- Updating removes unused keys from `config.php` (`debug`, `log_stacktrace`, `stacktrace_length`, `disable_auto_cron`, `report_errors`); the stack trace settings move under `debug_and_monitoring`. New installs no longer write `disable_auto_cron`.
- Staff change their own sign-in email and password only on the Profile page, and a new email needs the current password. Saving your own row on the Staff page keeps your email.
- View-only staff no longer see controls they cannot use on these pages: order and ticket actions, the reply box, the save, delete and switch buttons of the product and promotion edit pages and of the knowledge base, extension, language and System → Update pages, and New Invoice and New Support Ticket.
- Draft invoices: a draft is "not found" for clients and guests by its link (invoice page, PDF and pay pages); staff with invoice access still see it. The admin pages, the client's invoice lists and the dashboard show it as Draft, not Unpaid.
- Only a Super Administrator can change the text of the emails that carry a sign-in link, password reset link, invitation, email confirmation or sign-in PIN. Staff with the template right can still reset them and switch them on or off.
- Staff cannot remove more credit than the client can spend (the credit the client page shows); part payments kept for an invoice cannot be removed as credit. The credit form says "Credit balance updated".
- The client's emails for a staff reply and for a ticket opened by staff show the message formatted as on the ticket page, and the reply email shows the reply itself. Built-in emails you never edited get this on their own. If you edited one of these two emails, Reset on its page (System → Settings → Email) brings the new version and replaces your text.
- A domain ordered together with a hosting plan is registered with the nameservers of the plan's server, as in WHMCS.
- Staff password, username, domain and IP changes on a suspended or expired hosting account now reach the control panel too.
- Deleting or anonymizing a client also removes the bank transfer receipts they uploaded. Deleting a ticket also removes its ratings, feedback, assignment, pin and the other records ClientFence keeps about it.
- The CAPTCHA secret keys are shown only to staff who may change the settings.
- The API's per-address limit applies only to requests without a signed-in session, and only failed sign-ins count against the sign-in limit, so a team behind one office address is no longer locked out.
- The installer advises `config.php` mode 600 and names the System Health page.
- Console: `system:version` shows the ClientFence version, and `system:releasenotes` says when the site is on the latest version or the update check failed.
- Enhance: when a hosting plan holds several websites, the client's Email and Domains tabs let them pick the website.

### Fixed

- System → Update: after a successful update the page could show "HTTP error 503" instead of the welcome screen; the update and patch buttons now send their request only once.
- Admin on phones: card buttons such as Quick setup on the Settings page now sit on the right of the card title.
- Sync with server shows only for the panels that can read the account (cPanel/WHM, CWP and Enhance): DirectAdmin and Plesk orders no longer show an error, and HestiaCP orders no longer show a button that changed nothing.
- The price change email template can be previewed and saved before the first price change email is sent. ([#50](https://github.com/cPFence/clientfence/issues/50))
- Bank transfer instructions with currency conversion: `converted.total` on an unpaid invoice is now what is left to pay (after part payments and credit), as the invoice page shows. ([#49](https://github.com/cPFence/clientfence/issues/49))
- Several Enhance servers: hosting plans now remember the Enhance server they were imported from, so importing from a second server no longer matches the first server's plans. A plan whose name is already taken gets the server name in brackets. With several Enhance servers set up before this update, plans imported earlier still match by name.
- Bank transfer payments that staff record show on the account statement as payments for the invoice, not as account credit added.
- Pages in Urdu and Yiddish read right to left, as their emails and PDFs already did.
- Dates: an unreadable date in a search filter, a list, a statistics chart, an order, an invoice or a promotion is refused with "Enter a valid date." instead of an error.
- Lists: the "to" date includes that whole day on the order, invoice, transaction, client and credit lists, and the client credit list's date filter works. The order list's filter by several order ids matches all of them, and a search keeps the title filter.
- Statistics charts show every day of the chosen range and count the whole last day.
- A gateway payment is credited only once when its notice comes again (Stripe, Mollie, eWAY, GoCardless, PayTabs, PayPal Auto-Pay and PayPal Email), so a retried notice no longer leaves free credit.
- Stripe: Process on a failed payment row no longer deletes the row that holds the credit, or shows the payment twice on the invoice.
- A card payment pays its invoice when the client's balance was already below zero.
- Deleting an invoice line works out the gateway fee again on the new amount.
- An invoice that staff lower to what was already paid on it is marked paid, and the rest stays the client's credit.
- Refunds: a part refund of a taxed invoice counts without its tax in income figures, credit notes use the invoice number as the invoice shows it, and the WHMCS import keeps the refund amount WHMCS recorded.
- The account statement lists a paid Mass Pay invoice by its fee only, so its totals no longer count the money twice.
- Saving a product's Configuration tab no longer clears the Prorata Billing days and the affiliate commission set on its General tab.
- Failed actions: two Retry clicks at once no longer set up the account twice; the second is refused with a message.
- Suspending, cancelling or deleting a domain ordered with hosting no longer does the same to the hosting's add-on.
- Add New Order: the start date defaults to the server's today, so orders are no longer refused when the staff browser's day is ahead of the server's.
- Emails to a recipient without a time zone use the system time zone, so dates match the client area and the PDF.
- Emails in the reader's language: ticket status and priority, the mail import "not added" notice and the mass mail unsubscribe line.
- Admin labels in the staff member's language: escalation rule statuses, failed actions on the order page, staff status, staff group permission headings and the System Health email check.
- Arabic: a percentage promotion line keeps its "%".
- The sign-in PIN email's link to the sign-in page carries the email address.
- Pages that failed for staff with fewer rights now open: product and add-on pages without the Currency, server or licence rights, the email template page without Staff access, and the staff group page (a script error from an empty tooltip).
- Account users without access get the usual no-access page on Payment methods, services and emails, and the invoice list opens for users without quotes access.
- Control panels: Plesk reseller accounts can be suspended, unsuspended and changed, Plesk unlimited limits are sent as unlimited and empty ones are left out, the CWP package change works, and cPanel, HestiaCP, DirectAdmin and CWP errors say clearly whether the panel answered an error or could not be reached. A new hosting plan keeps the settings given when it is created.
- Form builder: product and order counts are right, a copied form keeps its choices, style and texts, and saving a field without options keeps its choices.
- Products: the delete message is right, deleting an add-on can no longer delete a main product, staff with the view right can read categories, the store pairs only enabled and visible products, and an option group with one option reads "1 option".
- Tickets: an unknown help desk or status is refused, staff cannot open a ticket for a client who does not exist, an escalation rule whose help desk was deleted still applies its other changes, and a canned reply's title cannot be cleared.
- Domains: installed registrars are no longer offered as available, and a contact's company and second address line are optional.
- Email templates: your own templates can use the client and staff variables (for example `{{ c.first_name }}`), and a bulk delete also removes their staff group links.
- System Health: a failed backup shows the time of its own run.
- Security → Settings offers the Traefik proxy header and keeps it on save. A sign-in security save without the country fields keeps the staff country rule.
- Themes: a theme is only a folder name, a theme that is not installed answers "not found", and the client area falls back to the default theme when its folder is missing.
- Confirm boxes in the admin area show their texts as plain text, so a client's sign-up email cannot add HTML to them.
- Custom pages keep their description and keywords when an update leaves them out.
- The staff groups table scrolls inside its card on a phone, and the knowledge base category filter's label works.
- API: calls with numbers or lists where text is expected answer a clear message instead of a PHP error; methods starting with `_` are not calls; `template_send` takes 1 and 0; only an enabled language can be the default; an unknown staff status or passkey is refused; `user_create` needs the same rights as inviting a user; the core update checks the right before asking the update feed.
- A hosting order can use a subdomain such as shop.example.com as its domain; the staff order form no longer says "TLD is invalid".
- An action that returns to another tab of the same page now reloads it, so the list is up to date.

## 1.0.57 (2026-11-17)

Mass Pay, moving a service to another client, part payments, draft invoices and 16 more languages.

### Added

- **Mass Pay:** clients tick unpaid invoices (or Pay all) and pay them in one payment with any payment method. One invoice lists them, and each one is marked paid when it is paid. One gateway fee for the one payment.
- **Move a service to another client:** staff move a service and its add-ons to another client from its order page. Invoices, payments and credit stay with the old client, and renewals invoice the new one. A service with an unpaid invoice or a gateway subscription is refused until that is settled. Nothing changes on servers or registrars.
- **Part payments:** Mark as Paid has an Amount field, so staff record part of a payment on any payment method and the rest stays due. A part payment recorded by mistake can be reversed. ([#46](https://github.com/cPFence/clientfence/issues/46))
- **Draft invoices:** Add New Order can leave the new invoice as a draft for staff to check; Approve sends it to the client. An invoice whose email was not sent shows Send invoice, and the invoice list has a Not sent filter. ([#48](https://github.com/cPFence/clientfence/issues/48))
- **Enhance Link:** link a hosting order to an existing Enhance organization and subscription by hand, on its Service Management tab. ([#47](https://github.com/cPFence/clientfence/issues/47))
- **16 new languages:** Swedish, Danish, Norwegian Bokmål, Estonian, Slovak, Slovenian, Croatian, Bosnian, Serbian in Cyrillic, Georgian, Azerbaijani, Korean, Chinese (Hong Kong), Hindi, Bengali and Kannada. Invoice, quote and statement PDFs in Hindi, Bengali and Kannada are in English.
- **Import from FOSSBilling and Paymenter:** two new importers on the Migration page. ([#40](https://github.com/cPFence/clientfence/issues/40))
- The converting bank transfer gateway is now called CustomConvert and works with all currencies: it shows the invoice total in the currency you set on it. Set the currency after updating: with none set it shows euros.

### Changed

- Mark as Paid records the payment on every payment method, without charging the gateway. A draft invoice cannot be marked as paid.
- When an Enhance panel cannot be reached, the error says why: host name not found, connection refused, timed out or a certificate problem.
- The store's billing cycles fit on a phone screen.
- Korean, Chinese and Thai invoice, quote and statement PDFs show their letters instead of empty boxes.
- Browsers set to Chinese for Hong Kong or Taiwan get Traditional Chinese.
- The language menu shows a scroll bar when more languages are below.

### Fixed

- Passkey sign-in from the email field's autofill works on iPhone. ([#45](https://github.com/cPFence/clientfence/issues/45))

## 1.0.56 (2026-11-16)

A new look for the admin and client areas, and new billing features.

### Added

- **Reverse payment:** undo a payment staff recorded by mistake on a paid invoice (for example a bank transfer that never arrived). The invoice is unpaid again, credit it used comes back, renewals move back and a service it set up is suspended. Gateway payments still use Refund. ([#38](https://github.com/cPFence/clientfence/issues/38))
- **Prorata billing:** a product can renew all its services on one day of the month (Prorata Date), with a Charge Next Month day. The first invoice charges the days up to that date; add-ons follow their service's date. The WHMCS import brings over a product's Prorata Billing settings. ([#33](https://github.com/cPFence/clientfence/issues/33))
- **Bulk domain check:** clients check one name across up to 20 extensions at once and add several domains to the cart. Staff can pin up to 8 extensions that are ticked first. The embedded domain checker does the same. ([#29](https://github.com/cPFence/clientfence/issues/29))
- **Logo for emails:** a separate logo for emails, for example one with its own background so it stays clear in dark mode.
- **Taxed lines on staff invoices:** a new Tax setting, "Tax lines staff add to invoices", starts new invoice lines as taxed when the client pays tax.
- **CAPTCHA off from the console:** `php console.php clientfence:signin-security-off --captcha` turns CAPTCHA Protection off when a wrong key locks staff out.
- **Client Overview:** the admin client page opens on an Overview with key figures, billing, a trust score for staff, services, support, recent services and invoices, notes, files and emails.
- Suspend all, Unsuspend all and Cancel all services of a client from its Overview; each service goes through its own action, as on its order page.
- Send a client the welcome email or one of your own templates from its Overview.
- **Database tab:** System → Settings → System lists the database tables by size. Optimize tables gives back the space of deleted rows, and Run clean-up now removes old logs and ticket files at once, following your retention settings. Super Administrators only.
- **Payment method order:** arrows on System → Payment Gateways set the order clients see the payment methods in. The first one a client can use is picked at checkout and on Add Funds; an invoice keeps its own method. ([#43](https://github.com/cPFence/clientfence/issues/43))
- **PO numbers:** a purchase order number per client, used on their new invoices, which staff can change on one invoice. Clients can set their own on their profile. It shows on the invoice, the print view, the PDF and the invoice emails, and invoice search finds it. ([#31](https://github.com/cPFence/clientfence/issues/31))

### Changed

- **New look:** the admin area, the client area, the emails, the invoice PDF and the print view have a modern redesign, with dark mode, right-to-left languages and phones covered. Built-in emails you never edited get the new look on their own. Built-in emails you edited keep your text: Regenerate Built-in Templates (System → Settings → Email, Bulk Actions) replaces them with the new look. Language versions you added and your own templates stay as they are.
- Hosting plans go from the store straight to the checkout page, where the client chooses the domain. Domains on their own still go through the cart.
- A promo code never takes away a free domain: each line gets the larger of the code's discount and the free domain.
- The checkout places an order only at the total it shows: when an automatic promotion changes the total, it shows the new total first.
- With "Prices include tax" on, a price staff type on a taxed invoice line includes the tax, as order and renewal lines do.
- The import plan lists the clients with the most credit first, so a wrong imported balance is easy to spot.
- Profile and Edit on the client page are one Profile tab with General, Security, Cards and Custom fields.
- Every client page tab has paging and a records selector, including Users, Contacts, ID documents and Affiliate.
- Admin lists show the records selector at the start and the page numbers at the end, on every list.
- **Icons:** the admin and client areas use Bootstrap Icons, and the edit and delete buttons in admin lists are plain icons without a box.
- **Side menus:** both areas use a rail like WiseCP's, dark glass in dark mode and a solid deep rail in light mode, without scrollbars. A collapsed client menu opens over the page on hover.
- Services and Support tickets in the client area have small status cards that filter the list, and active services come first (also on the admin client page).
- Client pages for a service, ticket, email, quote, statement, knowledge base article and hosting account have a Back link to their list.
- Wallet, payment and public pages have smaller page heads.
- Users, Contacts and Support tickets show the list first; the add form opens from its button.
- Table rows hover with one flat tint, secondary buttons hover in soft teal, and admin primary buttons in dark mode use the client area's brand colour.
- On the admin client page, the Credit Balance tab shows the balance in key figure cards and the Tickets tab counts filter the list.
- **Brand color:** the default brand color is now the theme's own navy and teal. The quick setup wizard keeps the admin's colors and buttons, and its preview shows the new client area. Emails use the brand color when it is the default too.
- On the admin client page, New Order only shows to staff who may create orders. The invoice page shows each action only to staff who have the right to use it.
- New Order in the New menu and on the Orders list, and the invoice editing tabs, also show only to staff who may use them.
- An invoice link opened without signing in shows the bank transfer and other manual payment details. Sending the transfer receipt still needs signing in. ([#41](https://github.com/cPFence/clientfence/issues/41))
- Deleting a client also removes its quotes, service and order records, ticket messages and saved payment links. Payment history is kept.
- The store's domain search runs straight away, with the chosen extension ticked first.
- The client page's trust score counts unpaid invoices past their due date as paid late.

### Fixed

- Add New Order no longer adds the first product on its own. ([#35](https://github.com/cPFence/clientfence/issues/35))
- The admin back-to-top button no longer covers the version number. ([#36](https://github.com/cPFence/clientfence/issues/36))
- Email history shows emails with their styling. ([#39](https://github.com/cPFence/clientfence/issues/39))
- A payment fee no longer stays on an invoice when the client picks another payment method: the fee follows the chosen method on the invoice, the store checkout and the cart page, and Due today and the pay button show it. ([#42](https://github.com/cPFence/clientfence/issues/42))
- The store no longer shows a free billing cycle as a saving.
- System Health no longer says the database backup is kept only on this server when cloud storage keeps a copy.
- The empty-list icon no longer covers its text, and the Security sign-in summary rows line up.
- Behind Cloudflare, email addresses on pages no longer show as "[email protected]".
- In client area dark mode, the language, notification and account menus are readable.
- The account statement shows the payment for an invoice paid partly from account credit and partly by a payment that staff recorded.
- A draft invoice can no longer be charged to a saved card.
- Add Funds on the admin client page's Credit Balance tab no longer opens an error page.
- The quote page of a deleted client opens again, showing "Deleted client".
- In client area dark mode, outline buttons are readable.
- The checkout no longer shows a "Discount −$0" line after an automatic promotion ends.
- An invoice link opened while signed out returns to that invoice after sign-in.
- Opening another client's email shows "not found" instead of an error page.
- The ticket feedback page has a Back link, and the admin side menu arrows are smaller.
- Service types and "MRR" are translated, and the email template list shows readable subjects.
- Enhance: the client area shows this month's real bandwidth instead of 0 MB. ([#44](https://github.com/cPFence/clientfence/issues/44))
- After a part payment, the payment fee is worked out on what is left, so the amount the invoice page asks for pays the invoice.
- The Orders list no longer opens an error page for staff who may manage orders but not view products.
- The checkout accepts only a payment method it offers.

## 1.0.55 (2026-11-16)

A security release. Every new feature is off until you turn it on, and does no extra work while it is off. A new security page explains each feature: https://clientfence.com/security/

### Added

- **Passkeys:** clients and staff can sign in with a fingerprint, face or device PIN instead of a password. A passkey also counts as the second sign-in step.
- **Required two-factor sign-in:** require it of every client or of chosen client groups; they set it up at their next sign-in.
- **Sign-in history:** clients and staff see their recent sign-ins with country, network and browser, and can sign out their other sessions.
- **Email PIN only from a new place:** the sign-in PIN can be asked only when the country or network is new for that login.
- **Fraud check on new orders:** MaxMind minFraud or FraudLabs Pro scores each new order, and orders above your limit wait for staff review in Orders → Waiting for review.
- **ID documents:** ask new clients, chosen client groups or clients with a held order to upload an ID document; their orders wait until staff approve it.
- **Banned emails and phone numbers:** banned addresses, email domains and phone numbers are refused at sign-up, at checkout and on profile changes.
- **Hosting and VPN network check:** sign-ups and orders from hosting, data-centre and VPN networks can be held for review or blocked, with exceptions per client.
- **Cloud backups:** scheduled copies of the database, and of the site's files if you choose, to S3-compatible storage, Bunny Storage, Google Drive or OneDrive, with optional encryption, keeping the last copies.
- **API request log:** staff API calls, payment gateway notices, staff sessions and client changes can be logged with secrets hidden, kept for the days you choose.
- **Low balance alert:** clients can ask for an email when their account credit falls below an amount they choose.

### Changed

- The Database Backups tab is now called Backups (System → Settings → System): an overview of every destination with its last result, Back up now with a choice of destinations, one tab per destination with setup steps for each service, and the cloud storage settings.
- The Blocked IP List accepts IP ranges and wildcards, and also applies at checkout.
- Clients get an email when two-factor sign-in is switched on for their account.
- Stored payment gateway notices keep only the request headers and basic details, not the server's settings.
- The client's data download also lists their passkeys, ID document records, low balance alert and logged API requests.

## 1.0.54 (2026-11-15)

Updating from 1.0.52 or older? 1.0.53 came out earlier today with the Mollie and GoCardless payment gateways, automatic promotions, several client groups and Slack, Discord and Telegram notifications: read its [release notes](https://github.com/cPFence/clientfence/releases/tag/v1.0.53).

### Fixed

- Upmind import: the read no longer stops with a "UNIQUE constraint failed" error on tickets, and no records are skipped on larger accounts ([#28](https://github.com/cPFence/clientfence/issues/28)).

## 1.0.53 (2026-11-15)

### Added

- **Mollie payment gateway:** clients pay on Mollie's page (cards, iDEAL, Bancontact, SEPA, PayPal and more) and can save a card or bank account for automatic renewals, which you can turn off. Refunds go back through Mollie, and chargebacks are taken off the invoice. Not tested on real accounts yet.
- **GoCardless payment gateway:** clients set up a Direct Debit once (Bacs, SEPA, BECS, ACH, PAD and other schemes) and their invoices are collected from their bank account, with failed payments retried, chargebacks and refunds. Not tested on real accounts yet.
- **Automatic promotions:** a promotion can apply without a code, to every client or only to chosen client groups, at checkout and on renewals, and staff can apply a promotion to an unpaid invoice or set the promotion an order renews with. ([#22](https://github.com/cPFence/clientfence/issues/22))
- **Several client groups:** a client can belong to more than one client group. ([#22](https://github.com/cPFence/clientfence/issues/22))
- **Slack, Discord and Telegram notifications:** staff alerts, such as new orders, payments, tickets and failures, can be sent to your Slack, Discord or Telegram channels, each channel with the alerts you choose.

### Changed

- A promotion you disable no longer comes off renewals, also for services that already have it; turn it back on to resume. Its end date and last use still do not stop it, as before.

### Fixed

- With several automatic promotions, the one that saves the client most is now chosen when products have configurable options with setup fees.
- Staff can apply a Free Setup promotion to an unpaid invoice, and deleting a promotion's discount line gives its use back.
- The automatic promotion's name now shows on the cart, the first invoice and the service page.
- The admin search box no longer makes pages wider than the screen on phones.
- The theme icon in the admin header has less space around it, like the icons next to it.

## 1.0.52 (2026-11-14)

### Added

- Start date on staff Add New Order: a service can start on a past day and its first period counts from it, while the invoice is dated today. "Already set up" now works for every product type, a domain can be added as an existing domain with no registrar action, and the activation date can be edited on the order page. ([#19](https://github.com/cPFence/clientfence/issues/19))
- Support PIN lookup: an 8-digit Support PIN typed into the admin client search finds that client, and each match is logged. ([#20](https://github.com/cPFence/clientfence/issues/20))
- Upgrades to every product in a category, including products added to it later. ([#24](https://github.com/cPFence/clientfence/issues/24))
- Receipt upload can be turned on or off for each offline payment method. ([#26](https://github.com/cPFence/clientfence/issues/26))
- Update from the server: `php console.php system:update` runs the same checks, backup and rollback as System > Update; `--check` only shows the versions.

### Changed

- The New menu opens New Client, New Invoice and New Client Ticket as popups on the page you are on, New Order opens Add New Order, and on a client's page they fill in that client. ([#21](https://github.com/cPFence/clientfence/issues/21))
- The logo, dark logo and icon on Settings > System are upload boxes, as in the setup wizard. ([#23](https://github.com/cPFence/clientfence/issues/23))
- The Email registrar opens one support ticket per domain for its requests and changes the domain only when staff mark them done. It no longer emails staff and shows the change as made. With support tickets off, orders and renewals go through with a warning in the activity log, and clients are asked to contact you for other domain changes. ([#25](https://github.com/cPFence/clientfence/issues/25))
- Support PINs are unique, and the client dashboard shows the PIN only after a click.

### Fixed

- A staff email entered in the client area's password reset form is now named as such in the security log, which points to the reset on the admin sign-in page.
- A product added in the New Invoice form gets its first available price instead of 0.
- The Openprovider registrar in test mode reaches the Openprovider sandbox again; every test-mode call timed out before. ([#27](https://github.com/cPFence/clientfence/issues/27))

## 1.0.51 (2026-11-14)

### Added

- Affiliate program: clients share a link and earn a commission on the services their visitors order, as a percentage or a fixed amount, once or on every renewal, set per product and per affiliate. Commissions clear after the clearing days, and refunds, chargebacks and downgrade credit take them back. Affiliates ask for a payout in the client area and get a monthly report email; staff pay it as account credit or outside ClientFence.
- Custom CSS for the client area: super admins add their own stylesheet in the Palisade theme settings, loaded after the theme on every client page.

### Changed

- The WHMCS and Blesta importers bring affiliates with their referred services, commissions, payouts and balances, and their old affiliate links keep working.

## 1.0.50 (2026-11-14)

### Added

- Add-ons for a service a client already has: the client orders one from the service page through the cart, and staff add one from the order's Addons tab. The first invoice covers the days left to the service's due date, then the add-on renews with the service.
- Bulk invoice actions on the invoice list: Mark Paid, Mark Unpaid, Mark Cancelled, Send Reminder and Delete for the selected invoices, with a list of the ones skipped and why.

### Changed

- A service started on the 29th, 30th or 31st now renews on the last day of shorter months and goes back to its own day after them (31 Jan, 28 Feb, 31 Mar). The new Renewal Day setting in Orders settings can add calendar months instead, as WHMCS does.
- The Blesta and ClientExec importers bring clients' add-ons, linked to their service.

### Fixed

- Deleting an order that is still pending setup now cancels its unpaid invoice instead of leaving it empty. If the invoice also bills another order, only the deleted order's lines are removed.

## 1.0.49 (2026-11-13)

### Added

- Accounting sync to Xero, FreeAgent and QuickBooks Online: approved invoices with their clients, payments and refunds go to your books on their own, one way. You choose the bank account for each payment method and the matching tax rates, and a sync log shows what was sent. FreeAgent and QuickBooks can connect to their test company first.
- Six new domain registrars: OpenSRS, Realtime Register, ConnectReseller, CentralNic Reseller, OVHcloud and Nominet (.uk), each with a TLD price import (not yet tested with live registrar accounts).

## 1.0.48 (2026-11-12)

### Added

- Chargebacks: a Stripe dispute or a PayPal reversal refunds the payment on its invoice and moves the renewed services' due dates back. A dispute you win, or one that takes back only part of the invoice, leaves a note on the invoice for you.

### Changed

- A client's services due on the same day renew on one invoice, as in WHMCS. A service paid by a gateway subscription keeps its own invoice.

### Fixed

- DirectAdmin: creating accounts, suspend, unsuspend and package changes work again.
- A client cannot order a domain again while their earlier order for it waits for setup.
- System Activity shows "System" instead of "Guest" for entries the server writes, such as cron.

## 1.0.47 (2026-11-12)

### Added

- eWAY payment gateway: payments on eWAY's secure page, saved cards for renewals and pay-now, and refunds (not yet tested with a live eWAY account).
- Payment method fees: per gateway a percentage and a fixed amount, an option to tax the fee, and client groups that pay none. The fee follows the payment method the invoice is paid with, and checkout and the staff Order Summary show it before paying.
- `php console.php clientfence:staff-password` sets a staff member's password from the server, for an owner locked out of the admin area.
- "Show Client Balance" has a third choice, "Only when not zero" ([#17](https://github.com/cPFence/clientfence/issues/17)).

### Changed

- Staff cancelling or deleting an order also cancels its unpaid first invoice, as in WHMCS, and frees the credit applied to it.

### Fixed

- New customers return to the checkout after signing up and after confirming their email ([#16](https://github.com/cPFence/clientfence/issues/16)).
- The count badges on the client Invoices tabs sit in the middle of their labels ([#15](https://github.com/cPFence/clientfence/issues/15)).

## 1.0.46 (2026-11-12)

### Added

- TLD prices from your registrar: get its price list, set a markup and rounding, preview the new prices and apply the TLDs you tick. For Enom, ResellerClub, Namecheap, NameSilo, Dynadot, Internet.bs, INWX, Openprovider and Synergy Wholesale (not yet fully tested with each registrar).
- Scheduled TLD price sync per registrar: off, email the changes, or apply them. "Keep my price" leaves a TLD's price as you set it.
- Daily domain expiry sync: a share of the domains each day instead of one big monthly run (a switch, off by default).
- Domain transfer tracking: a transfer stays "in progress" until the registrar completes it, then the client is emailed; a failed or stuck transfer goes to Failed actions (a switch, off by default; not yet fully tested with each registrar).
- Licences answer the checks of software sold with the WHMCS Licensing Addon, so installed software keeps working after a move from WHMCS.
- Per-unit billing of licences: the licence reports its usage and the monthly price follows the count, with switches to hold big drops, warn and suspend.
- Maintenance mode in System > Settings, as in WHMCS: a switch, your own message to visitors, an optional redirect address and IP addresses that still see the site. Signed-in staff keep the client area, and every admin page shows a banner while it is on.

### Changed

- The WHMCS import keeps each licence's WHMCS service and product numbers.
- The TLD list has a search, pages and an Active switch.

### Fixed

- When the store is closed, or open to testers only, staff can add domains in Add New Order, and a hosting product's free domain list shows its TLDs.
- Domain and hosting activation emails leave out the Nameservers, Account details and Control panel sections when they have nothing to show.
- System Health shows "Last run 0 seconds ago" right after you run the checks, instead of "Last run ago".

## 1.0.45 (2026-11-11)

### Added

- Licences and API keys for a set number of servers: clients add and remove their own IP addresses, with a limit of changes per 30 days and optional staff approval (product Configuration, Client IP Addresses).
- The licence page shows the allowed IPs and domains, the recent checks and how to check a licence.

### Changed

- A new client service page: the main facts at the top, a Manage panel with the actions, and the service in tabs, for every service type.
- A licence is not offered a plan with fewer servers than its IP addresses.
- Cookie Consent settings take a message and button text per language; left blank, visitors see the built-in text in their own language.

### Fixed

- Deleting a ticket also removes its notifications.
- The admin invoice page's "Subtotal" is translated, and the admin dashboard tabs fit on a phone in right-to-left languages.
- Two addresses no longer give a server error: the old admin client create page and the download of an order without a file.
- System Health also checks the files of the newer registrars, payment gateways and email templates.

## 1.0.44 (2026-11-11)

### Added

- Add New Order works as in WHMCS: staff order several products and domains on one invoice, with a promo code, a payment method and a live order summary.
- Email templates, products, help desks and order form questions in each language; a new language starts from the default text (an email template already in that language), and emails go out in the recipient's language.
- Support PIN for every client, shown on the client dashboard and the staff client page.
- Ticket limit per client: how many tickets a client may open in a period (Support settings).
- Your own links at the end of the client menu (Palisade theme settings).
- Store links that open a product with a billing cycle and a promo code already applied.
- "Store opens on" in the Orders settings: the billing cycle the store shows first, for example yearly.
- A store category's description shows as a note on its tab.
- Clients see cancelled and refunded invoices in a third tab ([#12](https://github.com/cPFence/clientfence/issues/12)).
- "Use this card for automatic payments" when a client saves a new card and already has an automatic one ([#11](https://github.com/cPFence/clientfence/issues/11)).

### Changed

- With email confirmation required, a new client can still order and pay, as in WHMCS; a banner asks them to confirm ([#12](https://github.com/cPFence/clientfence/issues/12)).
- Creating an account from the checkout returns to the cart ([#12](https://github.com/cPFence/clientfence/issues/12)).
- The card payment page is headed "Pay invoice" with the amount due, and the save boxes show only for a new card ([#11](https://github.com/cPFence/clientfence/issues/11)).
- With a renewal invoice open, the service page shows "Pay invoice" instead of "Renew Now" ([#14](https://github.com/cPFence/clientfence/issues/14)).
- The hosting page hides the Email tab when the plan allows no email accounts ([#14](https://github.com/cPFence/clientfence/issues/14)).
- Quick setup gives your business email to the help desk that still has the installer's address, and System Health warns about one ([#14](https://github.com/cPFence/clientfence/issues/14)).
- Clearer bank transfer texts: the client uploads their own transfer receipt ([#13](https://github.com/cPFence/clientfence/issues/13)).
- Imports from Blesta, Upmind and ClientExec keep each client's language, and the WHMCS, Blesta and Upmind imports bring their translated product, help desk and order form texts along.
- Dropdown lists open as a modern menu in the theme's colours, in the admin and client areas (Chrome and Edge; other browsers keep their own list).
- The text editor follows the dark theme in the admin and client areas.

### Fixed

- The hosting activation email gives the website's own IP on an Enhance cluster, not the control panel's ([#14](https://github.com/cPFence/clientfence/issues/14)).
- A Stripe payment no longer leaves an error transaction when order setup takes longer than 10 seconds ([#14](https://github.com/cPFence/clientfence/issues/14)).
- Radio buttons no longer look dark on the light theme when the device is in dark mode ([#13](https://github.com/cPFence/clientfence/issues/13)).
- Security review fixes: plan change credit with recurring promotions, adding funds, payment notices and domain registration years.
- The Blesta import copies ticket attachments only from Blesta's support folder.

## 1.0.43 (2026-11-10)

### Changed

- Stripe card payments have a "Save this card for future invoices" box, ticked by default as in WHMCS. A saved card pays renewals automatically, and the client can untick the box or remove the card later on Payment methods ([#7](https://github.com/cPFence/clientfence/issues/7)).
- A newly installed Stripe gateway starts with subscriptions off: Stripe renews with the saved card, as WHMCS and Blesta do. Stripe subscriptions that clients already have keep running ([#7](https://github.com/cPFence/clientfence/issues/7)).

## 1.0.42 (2026-11-10)

### Added

- Invoice settings: Document Title and Tax Number Label, for example "Tax Invoice" and "ABN" for Australian GST invoices ([#9](https://github.com/cPFence/clientfence/issues/9)).
- Pay an invoice at once with your saved PayPal account ("Pay now with").
- Payment methods link in the client area sidebar ([#7](https://github.com/cPFence/clientfence/issues/7)).

### Changed

- Emails use your brand color for their buttons, top line and links ([#10](https://github.com/cPFence/clientfence/issues/10)).
- The service page says why Upgrade / Downgrade is not available right now ([#8](https://github.com/cPFence/clientfence/issues/8)).
- The "automatic payment stopped" email links the Payment methods page when no payment method is saved ([#7](https://github.com/cPFence/clientfence/issues/7)).

### Fixed

- The Stripe payment form lists the client's saved cards, also those saved on the Payment methods page ([#6](https://github.com/cPFence/clientfence/issues/6)).

## 1.0.41 (2026-11-10)

### Fixed

- When an upgrade, downgrade or staff move changes a service's price or billing cycle, its subscription at the old price is still cancelled, but the client now gets an email about it saying whether their credit or saved payment method pays the next renewal, and the order history notes it ([#5](https://github.com/cPFence/clientfence/issues/5)).

## 1.0.40 (2026-11-10)

### Added

- Import from Blesta: clients with their passwords (when Blesta's system key is entered), packages, services, domains, invoices, payments, tickets with attachments and tax rates, read from Blesta's database.
- Import from ClientExec: clients, packages, services, domains, invoices, payments, tickets and tax rules, read from ClientExec's database.
- Staff choose whether a client's credit pays a new order, as in WHMCS: Create New Order shows the client's credit and applies it up to the order total, or not at all. With "Do not apply credit", the cron no longer pays that invoice from credit.

### Changed

- The Migration tab starts with "Move from": pick WHMCS, Upmind, Blesta or ClientExec. Switching to another system deletes an unfinished plan after you confirm.
- Import checks and console messages name the system you import from.
- Marking a new order's first invoice as paid no longer takes the client's credit first.

### Fixed

- The admin area now reads right to left on every page in Arabic, Hebrew and Persian, not only the dashboard, and the text editor types right to left too.

## 1.0.39 (2026-11-09)

### Added

- [PayTabs](https://paytabs.com/en/) payment gateway, with saved cards for renewals. PayTabs is the number 1 payment gateway in the MENA region.
- Import from Upmind: clients, products, services, invoices, payments, tickets and tax rates, read through Upmind's API ([#3](https://github.com/cPFence/clientfence/issues/3)).

### Changed

- System Health's private paths check also tests the data folder, theme templates and library files, so a server without .htaccess support (Nginx) is caught.

### Fixed

- An empty Paid Invoice Prefix means no prefix again: paid invoices no longer keep the unpaid prefix. The update fills an empty paid prefix with the invoice prefix, so your numbers do not change ([#4](https://github.com/cPFence/clientfence/issues/4)).

## 1.0.38 (2026-11-09)

### Added

- PayPal Auto-Pay: a new PayPal gateway with billing agreements, for PayPal accounts without saved PayPal accounts (the Vault). Clients agree once at PayPal; renewals are then charged automatically, staff can charge now, and clients can pay at once with the saved agreement.
- PayPal Auto-Pay follows PayPal's notices: an agreement cancelled at PayPal is removed, a payment PayPal held is marked paid when it completes, and a chargeback refunds the invoice and moves the renewed services' due dates back.
- "Convert to for processing" in PayPal Auto-Pay charges invoices in other currencies in one PayPal currency, as WHMCS does.
- The WHMCS import can bring clients' PayPal billing agreements over, so they do not agree again (an import setting, off by default).
- A PayPal balance card on the admin dashboard for PayPal Auto-Pay and for PayPal with REST API keys, in your main currency. You can move it with Arrange cards (under Billing by default) and turn it off per gateway.
- Saved bank accounts for Stripe (a new Stripe setting, off by default; turn the method on in your Stripe dashboard too): clients can save a BECS (AUD), SEPA (EUR) or Bacs (GBP) Direct Debit account that pays renewals automatically. A debit still clearing shows "Payment pending" and is not charged again, reminded or suspended meanwhile.
- Support settings can turn tickets off, as Blesta can, for companies that use another help desk: clients and visitors then cannot open or reply to tickets, emails no longer become tickets, and ticket pages, menus and boxes are hidden. Tickets are kept for when tickets are turned on again. The knowledge base and network status keep their own switches.
- An optional outside help desk address (for example FreeScout): while tickets are off, the Support menu, the receipt upload on invoices and Request Account Deletion link to it.

### Changed

- Turning off or deleting a payment gateway works as in WHMCS: its unpaid invoices move to the gateway you choose. A gateway with active subscriptions or saved payment methods cannot be deleted (turn it off instead).
- A newly installed gateway takes its proper name and allows only the payment kinds it supports.
- Gateway settings always show On before Off. PayPal Auto-Pay settings are all on by default, and PayPal's pages show your company logo when no logo is set.
- The payment gateway list no longer shows "Allow subscriptions". On the gateway page the switch is now "Offer subscriptions for renewing services", with a note that renewal invoices can always be paid with every gateway.
- Every setting of the payment gateways, registrars and server panels, the "missing field" errors and the admin pop-ups and alerts are now in your language, in all 27 languages: about 380 texts per language, including ones FOSSBilling had left in English.

### Fixed

- After saving a payment gateway, its page shows the new name at once.
- The Add New Domain Registrar and payment gateway dialogs show the right adapter folder.
- Arabic: "Registration" is translated.

## 1.0.37 (2026-11-08)

### Added

- Five new domain registrars: Enom, INWX, NameSilo, Openprovider and Synergy Wholesale, for registrations, transfers, renewals, name servers, contacts, the transfer lock and the transfer code.
- Domain extensions that need registrant details ask for them on the order forms: the .us nexus questions, the .au eligibility details (Synergy Wholesale) and the .eu citizenship (NameSilo, INWX).
- Staff can correct those answers on the order before retrying a refused registration.

### Changed

- ClientFence renews domains when the invoice is paid: the registrar's own auto-renewal stays off with Enom, INWX and Openprovider, and is off by default with NameSilo. With all five new registrars, a cancelled domain is left to expire. Enom, INWX, NameSilo and Openprovider refuse premium names.

### Fixed

- Bell notifications of a deleted order or invoice are removed (they led to a missing page).
- A domain sync no longer clears the stored registration date when the registrar returns none.
- Translations of the premium-domain message (Indonesian, Traditional Chinese, Brazilian Portuguese) and of "Registrar" (Arabic, Brazilian Portuguese).

## 1.0.36 (2026-11-08)

### Added

- EU VAT: ClientFence checks a client's EU VAT number with the EU VIES service and refuses a wrong one.
- An EU business with a valid VAT number in another EU country than yours becomes tax exempt automatically, and its invoices carry a reverse-charge note.
- The exemption ends when a later save of the client's profile finds the number no longer valid, when the number is removed, or when the client moves out of the EU.
- When VIES does not answer, the number is saved, VAT is charged and the number is checked again the next day.
- Sign-up and the order page ask for an optional company VAT number while EU VAT checks are on; sign-up then also asks for the country.

### Removed

- The Client Balance payment gateway: account credit is applied with Apply credit on the invoice. If you added this gateway, delete it in Payment Gateways before you update.
- The unused option to send error reports to Sentry, and the libraries it needed (sentry/sentry and guzzlehttp/psr7).
- Logos of six payment gateways ClientFence does not have: Client Balance, Alipay, Interkassa, Onebip, 2Checkout and WebMoney.

### Fixed

- Brazilian Portuguese showed "ICMS" for the company VAT number.

## 1.0.35 (2026-11-07)

### Added

- Saved PayPal accounts: clients save their PayPal account on the Payment methods page or with "Pay and save my PayPal account", and their invoices are paid with it automatically.
- When a client saves their PayPal account, their old PayPal subscriptions are cancelled and the saved account pays the renewals.
- PayPal settings take optional REST API keys: staff send refunds back through PayPal, and ClientFence cancels PayPal subscriptions itself.
- Automatic payments settings: days between retries and how many retries after a failed charge.

### Changed

- The method marked "Pays invoices automatically" pays a client's invoices: their first saved card, a PayPal account when they save it, or the method they last chose with Use for invoices.
- The refund window asks whether to send the money back through PayPal, only record the refund, or add it as account credit.
- An invoice is not charged automatically again after a payment was taken for it or the payment service did not answer.
- "Charge saved card" on the invoice page is now "Charge saved method" and also charges a saved PayPal account.

### Fixed

- A saved card is no longer charged for an invoice the client already paid by bank transfer and sent the receipt for.

## 1.0.34 (2026-11-07)

### Added

- Modules can carry their own payment gateways, registrars, control panels and translations.
- Modules can add links to the client area menu.
- A module with a newer version in its manifest is upgraded on the next cron run.
- A module can name the oldest ClientFence version it needs; older sites refuse to activate it.

### Changed

- A module cannot be deactivated while one of its payment gateways, registrars or control panels is still installed.

### Fixed

- Extensions that name a minimum version in their manifest can be installed again (the check used a placeholder version).

## 1.0.33 (2026-11-06)

### Added

- Staff two-factor sign-in: staff turn on an authenticator app on their Profile page; the app code or the email PIN signs them in.
- Saved cards with Stripe: clients save a card when they pay or on the new Payment methods page (shown while Stripe is on).
- Invoices are paid with the saved card on the due date, with retries 7 and 14 days later and an email when a payment fails.
- Staff can charge a saved card from the invoice page and set the charge days and retries in Invoices settings.
- Find saved cards in Stripe links the cards of clients moved from WHMCS, matched by email.
- With the CAPTCHA on, guests answer it on their first domain search, then search without it for an hour.

### Changed

- System Health: Run checks now clears the script policy warnings the previous check already showed; only scripts blocked since then warn again.

### Fixed

- System Health no longer reports the scripts Cloudflare adds itself as script policy problems.

## 1.0.32 (2026-11-06)

### Added

- Security > Settings: every security setting on one page (sign-in rules, proxies, access lists, sessions), for Super Administrators.
- Trusted proxies such as Cloudflare, with the Cloudflare ranges built in, so sign-in rules, rate limits and logs see the visitor's real address.
- System Health warns when the portal sits behind a proxy that is not trusted.

### Changed

- Sign-in security moved from System > Settings, and the staff password reset switch from Staff settings, to Security > Settings.
- The API allowed addresses apply to API key sign-ins only and accept ranges.

### Fixed

- Turning the same browser check back on no longer signs everyone out.
- The same browser check reads the visitor's address through trusted proxies only.
- System Health no longer warns about an untrusted proxy when the web server already reads the visitor's address itself, as LiteSpeed does behind Cloudflare.

## 1.0.31 (2026-11-06, beta only)

### Added

- Security > Settings: every security setting on one page (sign-in rules, proxies, access lists, sessions), for Super Administrators.
- Trusted proxies such as Cloudflare, with the Cloudflare ranges built in, so sign-in rules, rate limits and logs see the visitor's real address.
- System Health warns when the portal sits behind a proxy that is not trusted.

### Changed

- Sign-in security moved from System > Settings, and the staff password reset switch from Staff settings, to Security > Settings.
- The API allowed addresses apply to API key sign-ins only and accept ranges.

### Fixed

- Turning the same browser check back on no longer signs everyone out.
- The same browser check reads the visitor's address through trusted proxies only.

## 1.0.30 (2026-11-04)

### Added

- Clients can add server access or other secrets to a ticket: encrypted, opened only by staff with the new "Open ticket secrets" permission (each opening is shown to the client), and deleted when the ticket closes. Turn it on under Settings > Support.

### Changed

- The staff IP address rule moved to Sign-in security and refuses a list that would lock you out.
- The sign-in country list starts with your current country.
- The client page tab "Payments" is now "Credit Balance".
- Admin help and documentation links point to ClientFence.

### Fixed

- Emails from staff actions (Mark as Paid, ticket replies, renewals, order activation) are sent at once instead of waiting for the cron.
- System Health sends a registrar or server alert only after two failed runs in a row.

## 1.0.29 (2026-11-03)

### Added

- Hebrew translations for the client and admin areas, with right-to-left client pages, sign-in screens, admin navigation and dashboard.

### Changed

- Importing clients from WHMCS preserves their Hebrew language preference.

### Fixed

- Persian (Farsi) now uses right-to-left layouts in the client area, sign-in screens, admin navigation and dashboard.
- Staff can choose their language before signing in.

## 1.0.28 (2026-11-03)

### Fixed

- A release whose database update fails is rolled back on its own: the database and the files go back to the backup made before the update, and the site keeps running the version it had.
- Database backups sent over SFTP are stored readable by their owner only.
- System Health no longer warns "Newest billing backup" on every install, and every check is shown in the staff member's language.

## 1.0.27 (2026-11-02)

### Changed

- Professional email templates: one clean layout for all 65 emails (logo, details box, button, footer) with new wording.

### Fixed

- Domain emails show the domain's nameservers; reminders for invoices already due no longer say "due in -N days".
- Removing a client also removes its subscriptions, cancelled at the payment gateway first.
- A module's "Manage settings" permission works without Extensions access.
- Pages a view-only role may not read show a 403 page instead of an error; Mass Mail and Hosting hide the tabs the role cannot use.
- Menu entries, the New menu, Settings and Export buttons show only to staff who have the permission.
- Staff password reset: the setting shows as on until it is saved, matching the sign-in page.
- More admin texts translated: module names, product types, promotion periods.

## 1.0.26 (2026-11-02)

### Fixed

- Invoices: a signed-in client can open, print and download their own invoices as often as needed; the invoice page no longer stops after 10 views an hour for everyone behind one address.
- Hosting: a retry of a failed Enhance setup reuses the panel login the first try made, so the order can be set up without first confirming the client's email.
- Sign-up: a used or expired email confirmation link shows its reason instead of an error page.
- Checkout: the renewal shown after a recurring promo code includes the discount.
- Language: the account owner's language choice is saved on the account.
- Invoices: the print view reads right to left in Arabic and fits a phone screen.
- Downloads: another client's download link shows the not-found page.
- Client area: confirmation dialogs show their question; tickets answered by staff show "Answered", also in the emails; a discount without a code is labelled "Discount"; US phone numbers show the United States; an empty gender stays empty; an authorized user without invoice access no longer sees the balance; no notifications bell before the email is confirmed.

## 1.0.25 (2026-11-02)

### Fixed

- PayPal: a failed subscription payment is logged as a failed payment; it no longer counts as money received.
- Payments: a Stripe or PayPal payment smaller than the balance due is recorded as a part payment, as in WHMCS, instead of being refused.
- Cancellations: a service paid by a PayPal subscription can be cancelled at the end of its billing period; a payment PayPal still takes for it goes to the client's credit. Staff cancel the subscription in PayPal.
- PayPal: a refund of a payment that account credit topped up is left to staff instead of refunding the whole invoice.
- Subscriptions: a renewal paid by the gateway no longer sends "Invoice Created" twice.
- Stripe: failed payments keep Stripe's reason, and failed subscription renewals are kept in the transactions list.

### Added

- Emails: the client gets a confirmation when they ask to cancel a service, and a refund email for each refund, as WHMCS sends.

## 1.0.24 (2026-11-02)

### Fixed

- Tax: with "Prices include tax", an invoice totals exactly the price the client was shown; the tax is the total less the net, as in WHMCS. Some prices were a cent off.
- Refunds: the credit note of a part refund totals exactly the amount refunded.

## 1.0.23 (2026-11-02)

### Changed

- Cancellation requests: they have their own list (Orders > Cancellation Requests) instead of a support ticket. The client gives a reason, chooses Immediate or End of billing period, and can withdraw the request while it waits. Staff get an email and accept or stop the request; with the automatic setting on, the daily cron processes waiting requests once a day. No renewal invoice is made while a request waits. Requests from 1.0.21 tickets move to the list.
- WHMCS import: open cancellation requests are imported into the list with their date, type and reason.

## 1.0.22 (2026-11-02)

### Fixed

- Invoices: the Remove credit link on the staff invoice page removes the applied credit.

## 1.0.21 (2026-11-02)

### Added

- Invoices: part payments stay on their invoice, which shows the amount paid and the balance due; Stripe and PayPal charge only the balance due.
- Invoices: staff and clients can apply credit to an invoice, in full or in part; staff can remove it.
- Refunds: part of a paid invoice can be refunded, and a refund can go to the client's credit.
- Cancellation requests: clients choose Immediate or End of billing period; staff accept or deny the request on the ticket, and the ticket list filters pending requests. A new Orders setting processes requests automatically by the cron.
- Hosting products: a new Free Domain Renewals setting renews a free domain at 0.00 while its hosting is active or suspended.
- Tax: a new "Prices include tax" setting: catalog prices are what the client pays, invoices show the net price and the tax in it, and a client exempt from tax pays the net price.
- Orders: staff can move a service to another product (Change Product), with the price recalculated and Change Package for hosting.

### Changed

- Invoices: Mark as Paid records only what is still due after payments and applied credit.
- Cancellation at the end of the period: staff can schedule it for any service billed by period, also without a gateway subscription.
- WHMCS import: free domain renewals and Inclusive Tax are kept as settings.
- Invoice emails: the amount due is the balance due (reset the invoice email templates to the default to use it).

## 1.0.20 (2026-11-01)

### Changed

- Plan changes: clients can change the plan of any active service; the days left are credited at its recurring price, also when it is paid ahead or has a discount.
- Invoices: Mark as Paid works on a partly paid invoice: the payments already recorded count, and only the rest is recorded.
- Hosting: staff can change the plan of a suspended or expired service.
- Hosting: a hosting plan on a full or disabled server can be ordered; its account waits in Failed actions for staff.

### Fixed

- Renewals: paying a renewal invoice always lifts the service's suspension.

## 1.0.19 (2026-11-01)

### Changed

- Hosting: a hosting plan on a full or disabled server can no longer be added to the cart.
- Cancellation at the end of the period: the service's open renewal invoice and its add-ons are cancelled with it, and its plan can no longer be changed.

### Fixed

- Updates: clearing the cache no longer lets a second update start, and two patch runs no longer overlap.
- Stripe: subscription checkout no longer charges an invoice that was already paid; a first charge that arrives late goes to the account balance.
- Stripe and PayPal: a failed renewal payment no longer marks the subscription cancelled while the gateway retries it.
- PayPal: refunds of duplicate payments and overpayments are left for staff, also when another gateway or account credit paid the invoice.
- Invoices: an invoice with a recorded transfer can no longer be set to Paid on its Manage tab.
- Renew Now is refused for a service whose cancellation at the end of its period is scheduled.
- Cancellation at the end of the period: a service paid beyond the gateway's end keeps its paid time.
- Sign-up: the verify link in the welcome email works.
- Sign-in: email PINs typed with Arabic or Persian digits are accepted.
- Orders: a staff-created order paid from the client's credit is activated once.

## 1.0.18 (2026-11-01)

### Changed

- Settings: only Super Administrators can change the cache settings and call hooks by hand.
- Email settings: staff who are not Super Administrators no longer see the SMTP password, SendGrid key or custom DSN.

### Fixed

- Email: password reset and sign-in emails are no longer copied to the Bcc address.
- Staff: "Allow Staff Reset Passwords" can be turned off.
- Checkout: the account balance pays the order whenever it covers the invoice in the client's currency.
- Support: a guest can reply to a closed ticket when its help desk allows reopening.

## 1.0.17 (2026-11-01)

### Changed

- Page loading: one modern, centered loading indicator in the admin and client areas.
- System Health: bz2 is no longer a suggested PHP extension.
- Network issues: staff with ticket management can post and remove them.

### Fixed

- Orders: marking a new order's invoice paid needs the invoice management permission.
- Orders: account users no longer see the hosting password set on the staff order form.
- Support: downloading ticket attachments and receipts needs the ticket view permission.
- Account users: saving an API key's allowed IPs and the options-change quote work again.
- Email: saved template previews hide API keys, licence keys, passwords and access links.
- Email: guest and staff emails can be resent from the email history.
- Domains: a registration, transfer or renewal the registrar refuses no longer activates or renews the order.
- Domains: a renewal retry no longer renews twice when the expiry lookup fails.
- Namecheap: errors are detected, unlocking works, and HTTP errors no longer log the API key.
- Internet.bs: renewals use the paid number of years, and pending transfers are accepted.
- Invoices: Mark as Paid is refused when a transfer is already recorded; record the rest as a transaction.
- PayPal: a refunded duplicate payment is left for staff instead of refunding the paid invoice.
- Account users: paying from the account balance needs the invoices permission.
- Licences: the licence check accepts only text for host, path and version.
- Downloads: replacing a file keeps the old one while a shopping cart still holds it.
- System Health: the checks fit on phone screens.

## 1.0.16 (2026-11-01)

### Changed

- Settings: only Super Administrators can change how email is sent and the client area footer JavaScript.
- Plan changes: a service paid by a PayPal subscription can change its plan once the subscription is cancelled in PayPal.
- Domains: a domain whose registration price differs from its renewal price is paid by invoice instead of a subscription.

### Removed

- The Order Button extension.

### Fixed

- Invoices: settling an invoice no longer takes the client's credit twice, and paying debits exactly the invoice total.
- Invoices: Mark as Paid after a partial transfer credits only the amount still due; an Add Funds invoice is paid only with Mark as Paid.
- Invoices: refund invoices get their own number, an accepted quote's invoice keeps the quote's tax, and the sales tax report shows refunds in their own period.
- Currencies: changing the default currency recalculates every exchange rate.
- Payments: a second card payment for a paid invoice goes to the account balance, and a retried payment is credited once.
- Payments: a renewal no longer starts a second gateway subscription, and a plan change or order deletion cancels the old one.
- PayPal: a subscription stays active until PayPal reports it cancelled; partial or unknown refunds are left for staff.
- Account balance: paying from the balance needs the page's security token.
- Automation: a service paid while the daily suspension or cancellation runs is no longer suspended or cancelled.
- Automation: cancelling a service cancels its unpaid renewal invoice also when it has a recurring discount.
- Automation: the web cron URL sends the suspension, renewal and ticket reply emails.
- Hosting: a Plesk plan change no longer changes the customer's password, and staff cannot change the plan of a suspended or expired service.
- API keys and licenses: a paid renewal keeps the key working, a plan change applies the new license checks, and keys get at least 16 random characters.
- Downloads: files with non-English names can be downloaded, and a file can be replaced while an order for it is pending.
- Sign-in: sign-up answers the same for registered and new email addresses; a sign-in waiting for its PIN or two-factor code is refused after a password change; an email change cancels older password reset links.
- Checkout: sign-up works with Turnstile and hCaptcha, and asks for the store's required client fields.
- Settings: changing the Redis host or port no longer sends the saved password to the new server; the invoice hash access and auto approval switches can be turned off.
- Support: a guest reply no longer reopens a closed ticket of a help desk that does not allow it.
- WHMCS import: two imports at once no longer undo each other, long names and messages are imported in full, the auto-suspend override carries over, and a fresh install can import.
- Translations: the plan change messages are translated.

## 1.0.15 (2026-11-01)

### Changed

- Staff permissions: changing a client's sign-in email, inviting an account user, making a user an owner or turning off a client's two-factor now needs "Change client passwords" as well as "Edit client profiles".

### Fixed

- Domains: a domain product can no longer be ordered as "use my own domain"; a client could take registrar control of another client's domain.
- Domains: a transfer renews at the registrar for the years it is billed for.
- Domains: a renewal is no longer sent to the registrar again when its first reply was lost.
- Domains: domain orders created by staff get a billing period, so they renew.
- Domains: nameservers are synced from the registrar.
- Staff permissions: staff without invoice access can no longer open invoices or invoice PDFs through invoice links, and each report needs the view permission of its group (billing, clients or support).
- Account users: quotes need the quotes permission, and order data no longer shows the owner's email, phone or address.
- Support: closing a ticket that is already closed no longer sends the feedback email again.
- Support: guest tickets from imported email are no longer refused by the CAPTCHA.
- Email: saved template previews no longer keep domain transfer codes.

## 1.0.14 (2026-10-31)

### Fixed

- Translations: the hosting texts added in 1.0.12 and 1.0.13 (Backups tab, backup restore, panel messages) are now translated in all languages.
- Enhance hosting: backups show their real size (files, databases and email); every backup showed 10 KB.
- Automation: an overdue suspended order the client pays while the daily cancellation runs is no longer cancelled.
- Automation: a client who renews while renewal invoices are being made is no longer charged a second renewal from credit.
- Domains: a renewal is no longer sent to the registrar again when reading the domain details afterwards fails.
- Invoices: with "remove unpaid invoices" on, the renewal invoice of an active or suspended order is kept; it was deleted and made again on every cron run, with an email each time.

## 1.0.13 (2026-10-31)

### Added

- Enhance hosting: a daily status check compares each hosting service with its Enhance subscription. A service suspended in Enhance but active in billing (or the reverse), a subscription deleted in Enhance, or a service that cannot be linked is listed in Orders > Failed actions. The check never changes billing or Enhance. Retry checks the service again and closes the entry once it matches.
- Enhance hosting: a Backups tab on the client's hosting account lists the last ten Enhance backups of each website. Staff can let clients restore them per product (Clients can restore backups, on the product's Configuration tab). Only the account owner can restore, with a confirmation, and email is optional. Each restore is written to the client's activity log.

## 1.0.12 (2026-10-30)

### Changed

- Enhance hosting: each service now keeps its Enhance organization and subscription, and every action (suspend, unsuspend, cancel, plan change, sign-in, mailboxes, DNS) uses them. A changed client email or domain, a website moved to another server, or a plan change in Enhance no longer breaks a service.
- Enhance hosting: services created before this version are linked to their subscription the first time they are used. A service that is not linked yet must be synced (Sync on the service) before it can be cancelled.

### Fixed

- Enhance hosting: making another domain the main one in the Enhance panel no longer stops the overdue suspension of the service.
- Enhance hosting: a new order no longer takes over a website the client made in the panel under another service, which let cancelling the new order delete the other service's websites.
- Enhance hosting: cancelling a service whose subscription is already gone from Enhance now completes.
- Cancellations: the payment subscription is cancelled before the hosting is removed, so a payment gateway error no longer leaves a deleted account on an open order.
- Upgrades: an upgrade paid after the service expired is no longer applied in billing without changing the server; staff settle it.
- Hosting servers: a server that is turned off, or has reached its maximum number of accounts, no longer gets new accounts.

## 1.0.11 (2026-10-30)

### Fixed

- Orders: deleting an unpaid hosting order also deletes the free domain that came with it, so the domain is no longer registered for free.
- Orders: an add-on set to activate after payment, or by staff, is no longer activated with its main service before it is paid.
- Orders: an add-on is no longer activated a second time when an order includes hosting and a domain, which gave it an extra billing period.
- Orders: deleting an unpaid order also removes its setup fee from the invoice.
- Promo codes: a code limited to certain billing periods no longer discounts one-time products.
- Upgrades: a sold-out product is no longer offered as an upgrade, and an upgrade now takes one from its stock.
- Upgrades: changing a downloadable product now gives access to the new product's file.
- Renewals: a renewal invoice made while an upgrade is being applied now uses the new price.

## 1.0.10 (2026-10-30)

### Security

- Password reset, sign-in code, invite and email confirmation emails are no longer kept in email template previews, the email queue or the email history, where staff with email access could read the link. They are sent at once; if one fails, ask for a new link.
- Staff password reset: the response time no longer shows whether an email belongs to a staff account.
- Login as client: the link now needs the page's security token, so another site cannot switch your client session.

### Fixed

- Changing a client's password, or signing out their other sessions, while signed in as that client from the admin now signs out the client's other sessions instead of the staff member's.

## 1.0.9 (2026-10-30)

### Security

- Ticket merge: an old guest link no longer opens the merged ticket; the ticket gets a new guest link, sent with the next staff reply.
- System → Update: the backup made before an update is never saved inside the website.

### Changed

- Backups kept on this server go into a folder per install, `.clientfence-backups/<site folder name>`; move older backups there by hand to keep them listed.

### Fixed

- PayPal: a payment that is Pending first is credited when PayPal completes it.
- Stripe: 3-month, 6-month, 2-year and 3-year subscriptions are billed once per period, not every month or year. Subscriptions made before keep their old schedule: cancel them and subscribe again.
- Stripe and PayPal: an invoice with a one-time discount is paid once instead of starting a subscription at the discounted price.
- Paying an invoice from the account balance works when the invoice was set to another payment method.
- Account deletion requests work when the first help desk is hidden from clients.
- Staff ticket replies: no attach button on guest tickets, where uploads always failed.
- System → Update: two updates started together no longer remove each other's backup; a failed update frees disk space before putting the old files back and names any file it could not restore.
- WHMCS import: an archive batch that could not be written in full (full disk) stops the import instead of being skipped.

## 1.0.8 (2026-10-29)

### Changed

- Sign-in pages: the language button is an icon.

### Fixed

- Sign-in pages no longer slide sideways on phones when the logo is wide.
- Staff ticket reply: the canned responses list fits the card on phones and looks like the other fields.
- Staff reports, News, Notifications and Mass Mail: buttons and search move under the title on phones.
- Staff transaction and subscription pages: the details table scrolls on phones instead of running off the card.
- Client email view: the sender row wraps on phones.
- Staff client page: long subjects in Recent Emails wrap.

## 1.0.7 (2026-10-29)

### Security

- Email: symfony/mime 7.4.22 fixes CVE-2026-45070 (header injection through MIME parameter names).
- Staff editor: CKEditor 48.5.3 fixes two cross-site scripting issues (GHSA-v6mg-96c6-gmpq, GHSA-rh54-vffm-5fvp).

### Added

- Staff client page: an Add Funds shortcut next to the balance.
- Staff client page: paging on every list tab.

### Fixed

- Client area: long page lists no longer overflow the Wallet side card; they show at most 7 page numbers and wrap.

## 1.0.6 (2026-10-28)

### Added

- A cart page with the promo code, a summary and checkout; hosting and domain plans go to it with Add to cart.
- A cart icon in the header with the number of items.
- Add to cart on the one-page checkout.
- Staff client page: tickets opened this month, last month, this year and last year, and a search over the client's tickets.
- Staff client page: total in, total out and balance of the client's transactions.

### Changed

- Smaller, lighter headings across the client area; news posts and knowledge base articles get a clear page title.

### Fixed

- An empty domain field on a hosting order now says "Domain name is required." instead of a technical message.

## 1.0.5 (2026-10-28)

### Added

- An Add credit button next to the account balance in the client area.
- Clients can dismiss the network status notice on their dashboard; it shows again when an issue changes.

### Changed

- A new Network Status page: a status summary, tabs for open, scheduled and resolved issues, and clearer issue cards.

## 1.0.4 (2026-10-28)

### Added

- Client page summary: invoice totals per status, revenue, credit, services and quick actions (add funds invoice, due invoices, statement, send email, close account).
- Product, domain and addon lists on the client page, with renewal invoices and delete for the selected orders.
- Staff notes and private files on each client.
- The client profile shows whether the email is verified, how long the client has been a customer, and the last login IP.

### Fixed

- The payment email and the renewal run as soon as an invoice is paid, by staff or by the client.
- Arabic invoice PDFs keep addresses that mix Arabic and Latin text in the right order.

## 1.0.3 (2026-10-28)

### Security

- Visitors and clients no longer see database or server details on error pages; staff still do.

### Added

- Staff can download an invoice PDF in any installed language from the invoice page.

### Fixed

- Arabic and Hebrew text in invoice PDFs is joined and reads right to left. Invoice PDFs are in the client's language again, not always English.
- Phone layouts: the client header, hosting page, email history and admin invoice items fit narrow screens.

## 1.0.2 (2026-10-27)

### Security

- Payment return links no longer contain the session ID.
- A password reset link works once, and every open link stops working when the password changes.
- Guest sign-in, sign-up and cart changes need a form token from the same site.
- Invoice PDF logos can no longer be loaded from private network addresses.
- Smaller hardening from FOSSBilling 0.8.9 (DirectAdmin, theme settings, payment callbacks, installer).

### Fixed

- Stripe subscription renewals are recorded on the renewal invoice.
- Saving an order's form answers no longer clears the order's other settings.
- PayPal payments are no longer rejected when PayPal sends back an old item number.
- Bug fixes from FOSSBilling 0.8.9 for WHM, CWP, Hestia, Internet.bs, products, order lists and email language.

## 1.0.1 (2026-10-26)

### Fixed

- Account statements and billing reports now show the same tax as the invoice (they could be one cent lower).

## 1.0.0 (2026-10-26)

This is the first stable release of ClientFence.
