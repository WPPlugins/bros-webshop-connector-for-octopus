=== B.R.O.S. Webshop Connector for Octopus ===
Contributors: mariobros1
Tags: woocommerce, accounting, invoices, belgium, octopus
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.0.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect your WooCommerce webshop to Octopus Accounting. Paid orders become Octopus sales invoices, for Belgian sales with 21% VAT.

== Description ==

**Less administration. More control.**

B.R.O.S. Webshop Connector for Octopus connects your WooCommerce webshop to a dossier in Octopus, the Belgian accounting software (octopus.be). A setup wizard helps an administrator select the dossier, financial year, sales journal, credit-note journal and the existing Belgian 21% VAT code in Octopus.

After the setup, the connector turns paid WooCommerce orders into Octopus sales invoices and WooCommerce refunds into separate Octopus credit notes. Order status, Octopus references and any required action stay visible in WooCommerce.

Developed by B.R.O.S. Systeemdenker. Until version 1.0.4 this plugin was called B.R.O.S. Connector for Octopus and WooCommerce. This plugin is not affiliated with or endorsed by Octopus or by WooCommerce.

= What the connector processes =

* Orders with a Belgian billing and delivery address.
* Taxable order lines with the Belgian VAT rate of 21%.
* A dossier in which Octopus has one unambiguous 21% sales VAT code with a linked sales account.

Orders with another VAT rate, mixed rates or a non-Belgian address are not processed: the order gets "Action required" and nothing is written to Octopus. The connector never guesses or rewrites the tax data of a paid order.

All features of the plugin work without payment or an account at B.R.O.S. There are no usage limits. Octopus applies its own API limits; the connector bundles its requests to stay within them.

= Requirements =

* WordPress 6.5 or later.
* WooCommerce 8.2 or later.
* PHP 7.4 or later.
* An Octopus account and dossier with access to the Octopus web services.
* HTTPS: the Octopus connection is only possible on a site that uses HTTPS.
* Permalinks set to any option other than **Plain** (Settings > Permalinks): the Octopus sign-in returns to the site through its REST API address.

== Installation ==

1. In WordPress, go to **Plugins > Add New Plugin**, search for **B.R.O.S. Webshop Connector for Octopus** and choose **Install Now**, or upload the ZIP file.
2. Activate the plugin. WooCommerce must be active.
3. Open **B.R.O.S. Webshop Connector** in the WordPress admin menu and complete the setup wizard.
4. Start the Octopus connection from the wizard, sign in on the Octopus authorization page and approve the connection.
5. Select the dossier, financial year, sales journal and credit-note journal.
6. Review the final checks and choose **Finish and activate**.
7. Place one test order and check the invoice in Octopus.

= Moving from an earlier download (1.0.0 to 1.0.4) =

Earlier versions were distributed as a download under the name B.R.O.S. Connector for Octopus and WooCommerce. 1.0.0 and 1.0.1 are installed in the folder `octopus-connector-for-woocommerce-free`; 1.0.2 to 1.0.4 in the folder `bros-connector-for-octopus-and-woocommerce`. From 1.0.5 the plugin is `bros-webshop-connector-for-octopus/bros-webshop-connector-for-octopus.php`. All versions use the same settings, so your Octopus connection, choices and order data are kept.

1. Make a full backup of the site (files and database).
2. Install this version (search for it under **Plugins > Add New Plugin**, or upload the ZIP file). It is installed in its own folder, next to the earlier copy.
3. Activate this version. It deactivates the earlier copy, so only one copy runs and orders are never processed twice. The earlier copy stays visible in the plugin list as inactive. Check the overview screen.
4. Do not delete the earlier copy from the Plugins screen: the uninstall routine of an earlier version can remove the shared settings and the Octopus connection. This version shows a warning with the exact folder of the earlier copy.
5. Check that the folder named in the warning is the earlier copy, and delete only that folder via FTP or the file manager of your hosting. The old uninstall routine then does not run, and your settings and the Octopus connection are kept.

== Frequently Asked Questions ==

= Do I need to pay or create an account at B.R.O.S.? =

No. You only need an Octopus account with access to the Octopus web services.

= Which VAT situations are processed? =

Belgian sales with 21% VAT. For an order with another rate (for example 6%), mixed rates or a non-Belgian address, the order status box shows "Process manually in your accounting" with the reason. No invoice is created in Octopus; you can process that sale through your usual accounting process.

= Does the plugin change WooCommerce order amounts or tax? =

No. WooCommerce remains the source for order and refund amounts. The connector checks the order and stops when it cannot process it safely.

= Can this plugin run together with the paid Octopus Connector for WooCommerce? =

No. Both use the same settings, so this plugin cannot be activated while the paid plugin is active.

= I moved my site to another address. What now? =

The Octopus connection belongs to the site address on which it was made. After a change of domain, a switch between www and without www, or on a copy of the site (staging, clone), the plugin shows that Octopus is not connected. Open the setup wizard and connect Octopus again on the new address. Your other settings and order data stay. A copy of the site never uses the Octopus connection of the original site.

= Where can I find the manual? =

Under **Help** in the plugin, in Dutch, French, English and German.

= Where can I get support? =

Email `support@bros-systeemdenker.be`. Never send passwords or OAuth tokens in a support request.

== Screenshots ==

1. Setup wizard: welcome screen with what you need before you start.
2. Setup wizard: connect to Octopus. You sign in on the Octopus authorization page itself.
3. A paid order before the Octopus connection is set up: the status box shows what still has to be done; nothing is written to Octopus.
4. Help: how the connector works, FAQ and troubleshooting, with the manual in Dutch, French, English and German.

== External Services ==

The plugin connects to external services only after an administrator starts the Octopus connection in the setup wizard.

= Octopus OAuth and REST API =

Purpose: authorize access to the selected Octopus account and read or write the accounting data of the configured workflow.

Endpoints: the browser sign-in uses the Octopus authorization page; API traffic goes to `https://service.inaras.be/octopus-rest-api/v1`.

Data sent when needed: authorization data, dossier and financial-year identifiers, customer and contact data, order and refund data, invoice and credit-note lines, amounts, VAT data and the chosen journals.

Provider: [Octopus](https://www.octopus.be/nl/), [privacy statement](https://www.octopus.be/nl/privacy-verklaring/), [terms](https://www.octopus.be/nl/algemene-voorwaarden/).

= B.R.O.S. OAuth broker =

Purpose: start, complete and renew the Octopus OAuth connection. Octopus registers the connector once, under the B.R.O.S. software house identity with one central callback address; that identity stays on this broker and is never included in the plugin. The broker does not take part in invoice, customer or product traffic.

Endpoint: `https://oauth.bros-systeemdenker.be`.

When it is used: once when an administrator connects Octopus, and each time the short-lived Octopus access token is renewed. Without the broker the connection cannot be made or renewed, and nothing can be sent to Octopus until it is reachable again.

Data sent when needed: a product code, a random installation identifier generated by the plugin, the site URL, and the one-time OAuth handoff and refresh-token data needed to establish or renew the connection. The Octopus tokens pass through the broker encrypted and are not kept there after the handoff (at most two minutes).

Data kept by the broker: the installation identifier with the site URL, its domain, the product code, a status and timestamps, so that a connection can only be renewed for the site it was made for. No licence or payment is involved. Questions about this data: support@bros-systeemdenker.be.

Provider: [B.R.O.S. privacy policy](https://bros-systeemdenker.be/privacybeleid/), [terms](https://bros-systeemdenker.be/algemene-voorwaarden-b2b/).

== Data Processing and Privacy ==

The plugin stores its configuration, the encrypted Octopus connection tokens, local logs and WooCommerce order metadata needed for operation, duplicate prevention and support. Accounting and customer data is sent directly from the site to Octopus. Site administrators remain responsible for an appropriate privacy notice, retention policy and lawful use of WooCommerce and Octopus data.

Invoice and credit-note PDFs received from Octopus are stored encrypted (AES-256-GCM) with random file names in `wp-content/uploads/bros-webshop-connector-for-octopus/`. They are only decrypted for logged-in administrators or shop managers, through a nonce-protected download, and for the invoice e-mail to the customer. The encryption key is stored in the WordPress database. When the plugin is deleted, the stored PDFs and this key are kept on purpose, because they belong to your accounting records; remove the folder and the option `bros_octopus_free_pdf_key` yourself when you no longer need them.

== Changelog ==

= 1.0.6 =

* Invoice PDFs are now stored only in the WordPress uploads folder (`uploads/bros-webshop-connector-for-octopus/`), always encrypted. Earlier versions could use a private folder outside the website folder.
* The encryption key no longer depends on the WordPress security keys (salts), so changing those keys no longer makes stored PDFs unreadable. PDFs stored by earlier versions stay readable.
* PDFs stored by earlier versions are copied into the new storage in the background, and verified. The original files are kept.
* The temporary copy for the invoice e-mail is now created in the protected uploads folder and removed right after sending.
* Scripts are loaded with the standard WordPress functions; security checks run before any submitted value is used.
* No changes to order processing, invoices or credit notes.

= 1.0.5 =

* New name: B.R.O.S. Webshop Connector for Octopus (previously B.R.O.S. Connector for Octopus and WooCommerce). New plugin folder, main file and text domain `bros-webshop-connector-for-octopus`, the slug on WordPress.org.
* Settings, the Octopus connection, product mappings, order data and logs are kept: the internal option names, database table and order metadata do not change.
* Activating this version deactivates an earlier copy (1.0.0 to 1.0.4), so only one copy runs.
* Safety net: if an earlier copy (1.0.2 to 1.0.4) is still deleted from the Plugins screen, its uninstall routine now recognises this version and keeps the shared settings.
* No changes to order processing.

= 1.0.4 =

* Clearer message for paid orders with a VAT situation this plugin does not process: the order status box now shows "Process manually in your accounting", the concrete reason (for example 6% VAT or mixed rates), that no invoice was created in Octopus, and that you can process the sale through your usual accounting process. Processing and support codes are unchanged.
* Earlier copies (1.0.0, 1.0.1, 1.0.2) stay visible in the plugin list as inactive. A warning explains that deleting them from the Plugins screen can remove the shared settings, and how to remove only the confirmed old folder via the file manager after a backup.

= 1.0.3 =

* Plugin identity until 1.0.4: main file `bros-connector-for-octopus-and-woocommerce.php` in the folder `bros-connector-for-octopus-and-woocommerce`.
* Earlier copies (1.0.0, 1.0.1, 1.0.2) are deactivated and hidden once this version is active, so they no longer show up as a separate plugin and cannot run next to it.
* Uninstall keeps the shared settings while an earlier copy is still present.

= 1.0.2 =

* New name: B.R.O.S. Connector for Octopus and WooCommerce. New plugin folder and text domain `bros-connector-for-octopus-and-woocommerce`.
* Setup wizard: clearer welcome text; the final button is now "Finish and activate" at the bottom right; the final screen says "ready to activate" until the setup is finished.
* Clearer, translated explanation of the optional manual handling of the local invoice e-mail.
* Help and manuals describe only what this plugin does; the PDF manual link works again.
* Complete French, English and German translations.
* Uninstall keeps the shared settings while another copy of the connector is still installed.
* The Octopus connection belongs to the site address: after a domain change or on a copy of the site, connect Octopus again in the wizard (a copy never uses the original site's connection).
* On a site without HTTPS the setup wizard now says that the Octopus connection requires HTTPS.
* Fixed: activating this plugin while the paid Octopus Connector for WooCommerce is active caused a PHP fatal error (both used the same autoloader class name) instead of the clear "cannot be active at the same time" message.
* Readme: HTTPS and permalinks requirements, and what the B.R.O.S. OAuth broker does and keeps.

= 1.0.1 =

* Removed daily document limits.

= 1.0.0 =

* First release.

== Upgrade Notice ==

= 1.0.6 =

Invoice PDFs are stored encrypted in the WordPress uploads folder. Existing PDFs are copied there automatically; the originals are kept. No action needed.

= 1.0.5 =

New name and plugin folder. Install this version next to the earlier copy and activate it; the earlier copy is deactivated. Settings and the Octopus connection are kept. Remove the earlier folder via the file manager, not from the Plugins screen.

= 1.0.4 =

Clearer message for orders with an unsupported VAT situation. Earlier copies stay visible; follow the warning to remove them via the file manager, not from the Plugins screen. Settings and the Octopus connection are kept.

= 1.0.3 =

Final plugin file name. After updating from 1.0.2, activate the plugin once more. Settings and the Octopus connection are kept.

= 1.0.2 =

New name and plugin folder. Coming from 1.0.0 or 1.0.1? Follow "Moving from an earlier download" in the installation notes: do not delete the earlier version from the Plugins screen.
