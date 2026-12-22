# Tpay Payment Module for Magento 2

### [Polish version of README](https://github.com/tpay-com/tpay-magento2-basic/blob/master/README_PL.md)

### Basic information

The official module for quick online payments via Tpay on the Magento 2 platform.

### Functions

- Many payment methods: e-transfer, BLIK, card payments, installments and buy now pay later.
- The highest security standards: PCI DSS Level 1, TLS encryption, KIP status
- Returns made from the admin store panel
- Support for currencies other than PLN via payment cards
- Possibility to use a Sandbox account (from module version: 2.0.0)

### Requirements

- Shop with available currency: Polish Zloty (PLN)
- Composer on the server
- Active account at [Tpay.com](https://tpay.com)
- Account access to Open API enabled

#### Module version from 2.0.0

- Magento version from 2.3.0
- PHP version compliant with the requirements of the sales platform

#### Module version up to 2.0.0

- Magento version from 2.0.0
- PHP version compliant with the requirements of the sales platform

### Module installation via Composer

1. Download the Tpay module. In the main Magento folder, enter the command:

   ```
   composer require tpaycom/magento2basic
   ```

2. Turn on the Tpay module. In the main Magento folder, enter the command:

   ```
   php bin/magento module:enable Tpay_Magento2
   php bin/magento setup:upgrade
   php bin/magento setup:di:compile
   php bin/magento setup:static-content:deploy
   ```

3. Configure module in admin panel: Stores -> Configuration -> Payment Methods -> tpay.com.

### [Payment gateway configuration](https://support.tpay.com/pl/developer/addons/magento/instrukcja-konfiguracji-wtyczki-tpay-dla-magento-2)

### [Configuration of returns from the administration panel](https://support.tpay.com/pl/developer/addons/magento/instrukcja-realizacji-zwrotow-za-pomoca-wtyczki-tpay-dla-magento-2)

### [Configuration of support for currencies other than PLN](https://support.tpay.com/pl/developer/addons/magento/instrukcja-obslugi-wielu-walut-we-wtyczce-tpay-dla-magento-2)

### GraphQL support

It is possible to integrate this solution with our plugin. You can find the repository
[here](https://github.com/tpay-com/tpay-magento2-graphql).


### Hyvä Checkout support

If you are using Hyvä Checkout additional compatybility module is required.
You can find the repository [here](https://github.com/tpay-com/tpay-hyva-checkout)

### Tpay notifications: custom root CA (test and staging environments)

Tpay notifications are signed (JWS). The certificate of the signature is verified against the Tpay CA, which the
Tpay OpenAPI library downloads from the fixed Tpay address (`/x509/tpay-jws-root.pem` on the host of the environment)
and caches for 2 hours, so nothing has to be configured in a production or sandbox shop.

A custom root CA is optional. It is needed only when notifications are signed by another certificate authority (a test
environment with a Tpay mock) or when you deliberately pin the Tpay CA to a local file. Set the absolute path of a PEM
file in `app/etc/env.php`:

```php
'tpay' => [
    'jws_root_ca_file' => '/var/www/certs/tpay-test-root-ca.pem',
],
```

- The file replaces the Tpay CA downloaded from Tpay for all stores, in production and in sandbox mode (nothing is
  downloaded for the CA then). It may contain more than one certificate.
- This is the trust anchor of payment notifications: whoever can change it can confirm payments. It can be set only in
  `app/etc/env.php` (or, in Magento versions that read `MAGENTO_DC_*` variables, the server environment variable
  `MAGENTO_DC_TPAY__JWS_ROOT_CA_FILE`) - never in the admin panel or the database. Keep the file readable by the web server and writable only by the deployment user.
- When the setting points to a file that does not exist, is not readable or contains no certificate, notifications
  are rejected (the reason is written to the Magento log) - the module never falls back to the downloaded Tpay CA.
- Remove the setting to go back to the Tpay CA downloaded from Tpay.

### Technical assistance

If you have additional questions, please contact the Tpay Customer Service Department at this
[link](https://tpay.com/kontakt)

### [Changelog](https://github.com/tpay-com/tpay-magento2-basic/releases)
