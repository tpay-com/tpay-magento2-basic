# Upgrade guide: Tpay Payment Module for Magento 2 2.9.2 → 3.0.0

[English](#english) · [Polski](#polski)

## English

This guide covers the upgrade of the `Tpay_Magento2` module (Composer package `tpay/magento2`, also published as
`tpaycom/magento2basic`) from version `2.9.2` to version `3.0.0`. This is a new major version because of the
backward-incompatible changes listed below. The changes of this release are listed in the `[Unreleased]` section of
`CHANGELOG.MD`.

### Summary

- **Breaking:** the module requires Tpay OpenAPI SDK `tpay-com/tpay-openapi-php` `^3.0` and `tpay-com/tpay-php`
  `^3.0`. The module code no longer works with the 2.x versions of these packages.
- **Breaking:** `3.0.0` is a new major version. A Composer constraint such as `^2.9` or `~2.9` on `tpay/magento2` or
  `tpaycom/magento2basic` in your project does not install it; you have to change the constraint to `^3.0`.
- **Breaking:** Tpay API secrets are stored encrypted. `bin/magento setup:upgrade` encrypts the existing values, so
  version `2.9.2` cannot read them after a rollback.
- **Breaking:** notification handling is stricter. An order is marked as paid only when the paid amount is exactly
  the order amount, the currency matches and the notification belongs to the configured **Merchant ID**. A rejected
  notification is answered with HTTP 400 and the constant body `FALSE`.
- **Breaking for integrators:** the `CardPayment` controller accepts only `POST` with a form key, the BLIK
  `status` / `retry` endpoints answer only to the owner of the order, the card cryptogram (`card_data`) is no longer
  stored in the database, and several constructors and public methods changed.
- The Composer package declares `"replace": {"tpaycom/magento2basic": "self.version"}`. The names `tpay/magento2`
  and `tpaycom/magento2basic` can no longer be installed side by side.
- New, optional: a custom root CA for the verification of Tpay notifications can be set in `app/etc/env.php`.

### Requirements

| Item | 2.9.2 | 3.0.0 |
| --- | --- | --- |
| `php` (in `composer.json`) | `>=7.1` | `>=7.1` (unchanged) |
| `tpay-com/tpay-openapi-php` | `^2.6.0` | `^3.0` |
| `tpay-com/tpay-php` | `^2.4.7` | `^3.0` |
| `psr/simple-cache` | `^1` | `^1` (unchanged) |
| `composer-runtime-api` | `^2.0` | `^2.0` (unchanged) |
| HTTP client for the Tpay API | could be the Guzzle version installed with Magento | always the client built into the SDK (cURL) |

Additional notes:

- The continuous integration of the module checks the PHP syntax on PHP 8.1, 8.2, 8.3 and 8.4 and runs the unit
  tests on PHP 8.1, 8.3 and 8.4. PHP 7.1 - 8.0 are no longer part of that check.
- The module uses `Magento\Csp\Helper\CspNonceProvider` (already used in `2.9.2`, now also in the card payment
  redirect). Your Magento installation must provide this class.
- Requests to the Tpay API and the download of the notification signing certificate use cURL with TLS verification,
  no redirects and a 5 second timeout. The server must be able to open outgoing HTTPS connections to Tpay.

### Before you start

1. Make a backup of the database. At minimum keep a copy of the tables `core_config_data`, `sales_order_payment`
   and `quote_payment`: the upgrade changes rows in all three.
2. Make a backup of the project files, including `composer.json` and `composer.lock`.
3. Check which package name your project uses. Run `composer show | grep -i tpay` and note whether the list
   contains `tpay/magento2` or `tpaycom/magento2basic`. Also note the version constraint of that package and of
   `tpay-com/tpay-openapi-php` / `tpay-com/tpay-php` in the `require` section of your project `composer.json`.
   Constraints such as `^2.9`, `~2.9`, `^2.6` or `^2.4` do not allow the new major versions: `composer update` keeps
   the 2.x versions until you change the constraints explicitly (see step 3 of the upgrade).
4. Have the following data from the Tpay Merchant panel at hand. You will compare it with the module configuration
   after the upgrade:
   - your Tpay merchant ID (the login for the Merchant panel) for the **Merchant ID** field,
   - the **Security code** (Merchant panel: Settings -> Notifications),
   - the Open API **Client ID** and **Secret** (Integration -> API -> Open API Keys),
   - if you use the Origin API sections: **Key**, **Password**, **Card API key**, **Card API password**,
     **Verification code**, **Digest algorithm** and **RSA key** (Credit cards payment -> API).
5. Plan the upgrade for a period of low traffic. Customers who are in the middle of a card payment when the upgrade
   runs have to enter their card data again.
6. Test the upgrade on a staging copy of the shop first, preferably with **Use sandbox mode (avoid using it in real production store)** enabled.

### Upgrade steps for shop owners and administrators

1. Enable maintenance mode:

   ```
   php bin/magento maintenance:enable
   ```

2. If both `tpay/magento2` and `tpaycom/magento2basic` are listed in the `require` section of your project
   `composer.json`, remove one of them. Keep only one name:

   ```
   composer remove --no-update tpaycom/magento2basic
   ```

3. Update the module together with its dependencies. Replace `<package>` with the name you keep. The command
   changes the constraint in your `composer.json` to `^3.0`; a plain `composer update` does not move from `2.x` to
   `3.0.0`:

   ```
   composer require <package>:^3.0 --with-all-dependencies
   ```

   The `--with-all-dependencies` option is needed because `tpay-com/tpay-openapi-php` and `tpay-com/tpay-php` move
   to a new major version. If your project `composer.json` also requires one of these two packages directly with
   a 2.x constraint, change that constraint to `^3.0` (or remove the entry) first.

4. Confirm that Composer installed `tpay-com/tpay-openapi-php` and `tpay-com/tpay-php` in version `3.x`:

   ```
   composer show tpay-com/tpay-openapi-php tpay-com/tpay-php
   ```

5. Run the Magento upgrade. This step executes two data patches:
   `Tpay\Magento2\Setup\Patch\Data\EncryptApiSecrets` encrypts the Tpay secrets stored in `core_config_data`, and
   `Tpay\Magento2\Setup\Patch\Data\RemoveStoredCardData` removes the `card_data` key from `additional_information`
   in `sales_order_payment` and `quote_payment`. On a shop with a long order history the second patch can take a
   while, because it processes the rows in batches of 500.

   ```
   php bin/magento setup:upgrade
   ```

6. Compile the dependency injection configuration. This step is mandatory because many constructors changed:

   ```
   php bin/magento setup:di:compile
   ```

7. Deploy the static content (the card form template changed):

   ```
   php bin/magento setup:static-content:deploy
   ```

8. Flush the cache:

   ```
   php bin/magento cache:flush
   ```

9. Disable maintenance mode:

   ```
   php bin/magento maintenance:disable
   ```

10. Open the Magento admin panel and go to the payment methods configuration, group **Tpay**.
11. In **General settings**, fill in **Merchant ID** with exactly your Tpay merchant ID. Tpay notifications issued
    for a different merchant ID are rejected, and BLIK One-Click alias notifications are rejected when this field is
    empty. Do this for every website and store view that has its own Tpay configuration.
12. Check the fields **Security code**, **Secret** (section **Standard payments (Open API)**), **Password**
    (section **Configuration Origin API**), **Verification code** and **Card API password** (section **Cards
    payments Origin API settings**). They are now masked. A masked, non-empty field means that the value was kept.
    If you are not sure that a value is correct, type it in again and save.
13. If you use card payments through the Origin API, make sure that **Verification code** and **Digest algorithm**
    are identical to the values in the Merchant panel. Card notifications are now verified with these two values.
    They are handled only when **Cards payments On-site settings** is active and **Verification code** is not empty.
14. If you use on-site card payments, open the **RSA key** field and save the configuration once. The key must be
    the Base64-encoded public key from the Merchant panel. If the save fails with the message "The RSA key must be
    the Base64-encoded public key from the Merchant panel (Credit cards payment -> API).", copy the key again from
    the Merchant panel.
15. Save the configuration and flush the cache again.

Behaviour changes you should know as the shop operator:

- A transfer notification marks the order as paid only when `tr_error` is `none` and the paid amount (`tr_paid`)
  equals the order base grand total exactly. Underpayments, overpayments and notifications flagged `surcharge` or
  `overpay` are rejected and the order is not changed. Such payments must be handled manually.
- A transfer notification with a currency other than the order base currency is rejected. A notification without
  `tr_currency` is treated as `PLN` and is accepted only for orders in `PLN`.
- Notifications for orders placed with a payment method other than Tpay are rejected.
- A paid, invoiced, cancelled or closed order can no longer be sent to payment again. A repeated visit to the
  payment link reuses the existing Tpay transaction.
- A card payment cannot be repeated with the same card data. After a failed attempt the customer enters the card
  again.
- An on-site card payment stores its Tpay transaction ID in the order payment (`transaction_id` in
  `additional_information`), as transfer and BLIK payments already did. A refund issued with a credit memo for such
  an order is sent through the Open API.
- An on-site card payment sends the customer's IP address only when it is a public address, cuts the browser user
  agent to 255 characters, and leaves out a phone number, street, postal code or city shorter than 3 characters.
  Such data no longer stops the card payment.
- A failed on-site card payment writes the reason to the Magento log (entries starting with `Tpay card payment`,
  `Tpay card transaction not created` or `Tpay saved card payment`).
- When a payment arrives for an order that cannot be invoiced any more, the module writes the warning
  `Tpay payment received for an order that cannot be invoiced, verify it and refund if needed` to the Magento log.
  Review these entries and refund the payment in the Merchant panel when needed.

Optional: custom root CA for notifications. Nothing has to be configured in a production or sandbox shop. Only if
notifications are signed by another certificate authority (a test environment), or if you deliberately pin the Tpay
CA to a local file, add the absolute path of a PEM file to `app/etc/env.php`:

```php
'tpay' => [
    'jws_root_ca_file' => '/var/www/certs/tpay-test-root-ca.pem',
],
```

This setting cannot be made in the admin panel or in the database. When it points to a file that does not exist, is
not readable or contains no certificate, all notifications are rejected. Remove the setting to go back to the Tpay CA
downloaded from Tpay.

### Upgrade steps for developers and integrators

1. **Tpay SDK versions.**
   - What changed: `tpay-com/tpay-openapi-php` is required in version `^3.0` and `tpay-com/tpay-php` in version
     `^3.0`. The module always passes the HTTP client built into the SDK.
   - Who is affected: projects that pin either SDK to 2.x in their own `composer.json`, and custom code that uses
     `Tpay\OpenApi\...` classes directly.
   - Before / after (how the module builds the API client):

     ```php
     // 2.9.2
     $tpayApi = $apiFactory->create([
         'clientId' => $clientId,
         'clientSecret' => $clientSecret,
         'productionMode' => $productionMode,
         'clientName' => $clientName,
     ]);

     // 3.0.0
     use Tpay\OpenApi\Http\CurlClient;
     use Tpay\OpenApi\Http\Transport;

     $tpayApi = $apiFactory->create([
         'clientId' => $clientId,
         'clientSecret' => $clientSecret,
         'productionMode' => $productionMode,
         'clientName' => $clientName,
         'transport' => new Transport(new CurlClient()),
     ]);
     ```

   - What to do: remove any 2.x constraint on `tpay-com/tpay-openapi-php` and `tpay-com/tpay-php` from your project
     (or change it to `^3.0`), and review your own SDK calls against the upgrade notes of both SDKs `3.0.0`. A request that cannot be sent (timeout, DNS, TLS) is now
     reported as `HTTP request failed: ...` instead of `Unknown error response code 0`; update code that matches
     on the old message.

2. **Composer package name.**
   - What changed: `composer.json` declares `"replace": {"tpaycom/magento2basic": "self.version"}`.
   - Who is affected: projects and modules that require both `tpay/magento2` and `tpaycom/magento2basic`.
   - What to do: require only one of the two names. A dependency on either name is satisfied by this package.

3. **Secrets are encrypted in the configuration.**
   - What changed: the following paths use the backend model `Magento\Config\Model\Config\Backend\Encrypted` and are
     declared as encrypted in `etc/config.xml`:
     - `payment/tpaycom_magento2basic/general_settings/security_code`
     - `payment/tpaycom_magento2basic/openapi_settings/open_api_password`
     - `payment/tpaycom_magento2basic/originapi_settings/api_password`
     - `payment/tpaycom_magento2basic/cardpayment_settings/cardpayment_originapi_settings/verification_code`
     - `payment/tpaycom_magento2basic/cardpayment_settings/cardpayment_originapi_settings/card_api_password`
   - Who is affected: code and deployment scripts that read or write these rows of `core_config_data` directly.
   - Before / after:

     ```php
     // before: a direct SQL read returned the plain value
     // SELECT value FROM core_config_data WHERE path = 'payment/tpaycom_magento2basic/general_settings/security_code'

     // after: read the value through the module configuration API
     /** @var \Tpay\Magento2\Api\TpayConfigInterface $tpayConfig */
     $securityCode = $tpayConfig->getSecurityCode($storeId);
     ```

   - What to do: read the secrets through `Tpay\Magento2\Api\TpayConfigInterface`. Write them through the admin
     panel or `bin/magento config:set`, not with plain SQL. The data patch encrypts only rows of `core_config_data`;
     if you provide these values from another source, verify after the upgrade that the module still authenticates.

4. **Card RSA key.**
   - What changed: the field **RSA key** has the backend model `Tpay\Magento2\Model\Config\Backend\RsaKey`.
     Whitespace is removed on save and a value that is not Base64 is refused.
     `ConfigurationProvider::getRSAKey()` returns `null` for a stored value that is not a valid Base64 key. The
     checkout template `view/frontend/web/template/payment/card-tpay-form.html` renders the key with the `text`
     binding instead of `html`.
   - Who is affected: themes that override `card-tpay-form.html`, and scripts that set the key.
   - What to do: in an overridden template change the binding to
     `<p id="tpayRSA" style="display: none" data-bind="text: cardGetRSAkey()"></p>`.

5. **`CardPayment` accepts only `POST` with a form key.**
   - What changed: `Tpay\Magento2\Controller\Tpay\CardPayment` implements `HttpPostActionInterface`, validates the
     form key and starts at most one card transaction per order (flag `CardPayment::ATTEMPT_FLAG`). The `Redirect`
     controller no longer redirects to it; it returns a page with a form that posts to it.
     `RedirectHandler::redirectCardPayment()` is deprecated.
   - Who is affected: custom code that sends the customer to `magento2basic/tpay/CardPayment` with a link or a
     `GET` redirect, and code that calls `RedirectHandler::redirectCardPayment()`.
   - Before / after:

     ```php
     // 2.9.2
     return $this->redirectHandler->redirectCardPayment();

     // 3.0.0: $autoSubmit = true submits the form automatically,
     // false shows the "Continue to payment" button
     return $this->redirectHandler->postToCardPayment($autoSubmit);
     ```

   - What to do: use `postToCardPayment()`, or submit your own `POST` form with a valid `form_key` field.

6. **Payment redirect URL token.**
   - What changed: the `uid` parameter of `TpayInterface::getPaymentRedirectUrl()` is a random token issued by
     `Tpay\Magento2\Validator\PaymentRedirectToken` and stored in the checkout session. The card payment form is
     submitted automatically only when `uid` is a token issued to the current checkout session.
   - Who is affected: code that builds the `magento2basic/tpay/redirect` URL by hand.
   - What to do: always take the URL from `getPaymentRedirectUrl()` in the same customer session. With a
     hand-built URL the customer has to click **Continue to payment**.

7. **The card cryptogram is not stored in the database.**
   - What changed: `card_data` (`TpayInterface::CARDDATA`) is moved from the payment to the checkout session when the
     order is placed (observer `Tpay\Magento2\Observer\CardDataQuoteSubmit`), encrypted, and removed when it is read.
     The order payment keeps only the flag `CardDataStore::CARD_FLOW_FLAG`. The new service is
     `Tpay\Magento2\Service\CardDataStore`.
   - Who is affected: modules that collect card data themselves (custom checkouts, GraphQL or headless
     integrations) and code that reads `card_data` from `additional_information` of an order or quote payment.
   - Before / after:

     ```php
     // 2.9.2
     $payment->setAdditionalInformation(\Tpay\Magento2\Api\TpayInterface::CARDDATA, $cryptogram);
     $this->orderPaymentRepository->save($payment);
     $redirectUrl = $this->cardApiFacade->makeCardTransaction($orderIncrementId);

     // 3.0.0 (preferred)
     /** @var \Tpay\Magento2\Service\CardDataStore $cardDataStore */
     $cardDataStore->put($orderIncrementId, $cryptogram);
     $redirectUrl = $this->cardApiFacade->makeCardTransaction($orderIncrementId);
     ```

   - What to do: prefer `CardDataStore::put()`. Writing `TpayInterface::CARDDATA` to the quote payment, or to the
     order payment right before calling `CardApiFacade`, is still supported, but the value is read once and deleted
     from the database before Tpay is called. Do not rely on `card_data` being present later. A second attempt for
     the same order needs the card data again.

8. **BLIK `status` and `retry` endpoints.**
   - What changed: `magento2basic/tpay/status` and `magento2basic/tpay/retry` act only when the order is the last
     order of the current checkout session or belongs to the logged-in customer, and when `transaction_id` is the
     current, non-empty transaction of the order. `order_id` must consist of digits only. Otherwise the answer is
     HTTP 400 with the JSON body `{"error": true}`; version `2.9.2` threw `InvalidRequestException`. An SDK error
     results in `{"status": "error"}`.
   - Who is affected: custom frontends that poll these endpoints from another session or without cookies.
   - What to do: call the endpoints from the customer's browser session and handle HTTP 400.

9. **Notification endpoint response.**
   - What changed: `magento2basic/tpay/notification` always answers with
     `Content-Type: text/plain; charset=UTF-8` and `X-Content-Type-Options: nosniff`. A rejected notification
     returns HTTP 400 with the body `FALSE`. The reason is written to the log only.
   - Who is affected: monitoring or tests that parse the response body.
   - Before / after:

     ```
     2.9.2:        HTTP 400   FALSE - <exception message>
     3.0.0:        HTTP 400   FALSE
     ```

   - What to do: read the reason from the Magento log entry that starts with
     `Failed to process Tpay notification:`.

10. **Notification verification rules.**
    - What changed: the Origin API card path is used only when card payments are enabled and a verification code is
      configured; the card notification is verified with the verification code and the hash algorithm, not with the
      API password. Card notifications confirm a payment only for `type=sale`, `status=correct`, non-test
      notifications with matching currency and amount, and the `sign` fields must have strict formats. Amounts are
      compared in the order base currency in minor units. The Merchant ID is passed to the SDK.
    - Who is affected: test suites and tools that send hand-made notifications to the shop.
    - What to do: sign test notifications exactly as Tpay does and use the exact order amount and currency.

11. **`TpayService` changes.**
    - What changed: `setOrderStatePendingPayment()` throws `Magento\Framework\Exception\LocalizedException` when the
      order is paid, invoiced, cancelled, closed or placed with another payment method. `addCommentToHistory()`
      saves only the comment row, not the whole order. `confirmPayment()` runs under a per-order lock from
      `Magento\Framework\Lock\LockManagerInterface` (lock name `tpay_order_<entity id>`, 30 second wait). The new
      method `savePaymentAdditionalInformation()` stores payment data under the same lock.
    - Who is affected: code that calls these methods or saves the order payment after a Tpay API call.
    - Before / after:

      ```php
      // 2.9.2
      $payment->setAdditionalInformation('transaction_id', $transaction['transactionId']);
      $this->tpayService->saveOrderPayment($payment);

      // 3.0.0: returns false when the order was paid or cancelled in the meantime
      $saved = $this->tpayService->savePaymentAdditionalInformation(
          $order->getIncrementId(),
          ['transaction_id' => $transaction['transactionId']]
      );
      ```

    - What to do: catch `LocalizedException` around `setOrderStatePendingPayment()`, use
      `savePaymentAdditionalInformation()` for transaction data, and do not expect `addCommentToHistory()` to
      persist other changes of the order object.

12. **Changed constructors.**
    - What changed: the constructors of these classes have new parameters:
      `Controller\Tpay\CardPayment`, `Controller\Tpay\Create`, `Controller\Tpay\Redirect`, `Controller\Tpay\Retry`,
      `Controller\Tpay\Status`, `Model\TpayPayment`, `Model\ApiFacade\CardTransaction\CardOpen`,
      `Model\ApiFacade\CardTransaction\CardOrigin`, `Notification\NotificationProcessor`,
      `Notification\Strategy\BlikAliasNotificationProcessor`, `Notification\Strategy\CardNotificationProcessor`,
      `Notification\Strategy\DefaultNotificationProcessor`, `Provider\ConfigurationProvider`,
      `Service\RedirectHandler`, `Service\TpayService` (all in the `Tpay\Magento2` namespace).
    - Who is affected: classes that extend one of them and call `parent::__construct()`, and code that creates
      them with `new`.
    - What to do: update the subclass constructor to the new signature, then run
      `php bin/magento setup:di:compile`.

13. **Removed or changed public methods.**
    - `ConfigurationProvider::generateRandomString()` is no longer static:

      ```php
      // 2.9.2
      $value = \Tpay\Magento2\Provider\ConfigurationProvider::generateRandomString(10);

      // 3.0.0
      /** @var \Tpay\Magento2\Provider\ConfigurationProvider $configurationProvider */
      $value = $configurationProvider->generateRandomString(10);
      ```

    - `OpenApiException::channelAndGroupCollision()` was removed. Create the exception directly:
      `new OpenApiException('Channel and Group should not be declared at the same time', 400)`.
    - `CacheProvider::serialize()` and `CacheProvider::unserialize()` were removed. `Tpay\Magento2\Model\CacheProvider`
      stores every value as JSON; an entry that is not JSON is treated as a cache miss.
    - `Tpay\Magento2\Api\Data\AliasInterface` has the new method `getAlias(): ?string`. Add it to your own
      implementations of this interface.
    - `TpayAliasService::removeCustomerAlias()` throws `Magento\Framework\Exception\NoSuchEntityException` instead
      of `Exception` when the customer has no alias, and removes the alias only when it equals the alias passed in.

### Verify the upgrade

- [ ] `composer show tpay/magento2` (or `tpaycom/magento2basic`) reports `3.0.0`, and
      `composer show tpay-com/tpay-openapi-php` and `composer show tpay-com/tpay-php` report a `3.x` version.
- [ ] `php bin/magento module:status Tpay_Magento2` reports the module as enabled.
- [ ] `php bin/magento setup:db:status` reports that the database is up to date.
- [ ] In the admin panel the fields **Security code**, **Secret**, **Password**, **Verification code** and
      **Card API password** are masked and **Merchant ID** is filled in.
- [ ] In `core_config_data` the value of `payment/tpaycom_magento2basic/general_settings/security_code` is no longer
      readable plain text.
- [ ] The Tpay payment methods are visible on the checkout.
- [ ] A test bank transfer or BLIK payment is completed, Tpay receives the answer `TRUE` for its notification, and
      the order gets an invoice.
- [ ] A test on-site card payment is completed (if you use card payments). The browser passes through the
      intermediate page and reaches the payment result.
- [ ] After the card payment, the `additional_information` column of the order row in `sales_order_payment` does
      not contain `card_data`.
- [ ] A BLIK payment with a saved alias works for a logged-in customer (if **BLIK level zero** is enabled).
- [ ] A refund issued with a credit memo from the admin panel is accepted by Tpay.
- [ ] The Magento log contains no new entries starting with `Failed to process Tpay notification:`.

### Rollback

1. Enable maintenance mode with `php bin/magento maintenance:enable`.
2. Restore the previous `composer.json` and `composer.lock` and run `composer install`. Alternatively run
   `composer require <package>:2.9.2 --with-all-dependencies`. Composer then also returns
   `tpay-com/tpay-openapi-php` and `tpay-com/tpay-php` to `2.x`, unless your project requires them with `^3.0`; in
   that case change those constraints back first.
3. Restore the Tpay rows of `core_config_data` from the backup made before the upgrade. Version `2.9.2` reads the
   secrets as plain text and cannot use the encrypted values. If you have no backup, enter the five secrets again in
   the admin panel after step 5.
4. Remove the rows of the two data patches (`Tpay\Magento2\Setup\Patch\Data\EncryptApiSecrets` and
   `Tpay\Magento2\Setup\Patch\Data\RemoveStoredCardData`) from the Magento `patch_list` table. Without this step the
   patches do not run again during the next upgrade and the secrets would stay in plain text.
5. Run `php bin/magento setup:upgrade`, `php bin/magento setup:di:compile`,
   `php bin/magento setup:static-content:deploy` and `php bin/magento cache:flush`.
6. Disable maintenance mode with `php bin/magento maintenance:disable`.

The removal of `card_data` from `sales_order_payment` and `quote_payment` is not reverted, and it does not need to
be: version `2.9.2` does not need the old values for orders that are already placed.

### Troubleshooting

| Symptom | Cause | Fix |
| --- | --- | --- |
| `composer update` finishes, but the module stays on `2.9.x`. | The constraint on `tpay/magento2` / `tpaycom/magento2basic` in the project `composer.json` is `^2.x` or `~2.x`, which does not allow the new major version. | Run `composer require <package>:^3.0 --with-all-dependencies`. |
| Composer refuses the update with a conflict on `tpay-com/tpay-openapi-php` or `tpay-com/tpay-php`. | The project or another package pins the SDK to 2.x, or the update ran without `--with-all-dependencies`. | Remove the 2.x constraint (or change it to `^3.0`) and repeat the command with `--with-all-dependencies`. |
| Composer reports a conflict between `tpay/magento2` and `tpaycom/magento2basic`. | Both names are required; the package now replaces `tpaycom/magento2basic`. | Keep only one of the two names in `composer.json`. |
| Errors about wrong constructor arguments in Tpay classes after the upgrade. | Generated code is outdated, or a custom class extends a Tpay class with the old constructor. | Run `php bin/magento setup:di:compile`; update custom subclasses (see step 12 for developers). |
| Tpay API calls fail with an authorization error after the upgrade. | A secret is not stored in the expected encrypted form (for example it was written with plain SQL after the upgrade). | Enter **Secret**, **Security code** and the other secrets again in the admin panel and save. |
| BLIK One-Click aliases are not saved; the log shows `Merchant id must be configured in JWSVerifiedPaymentNotification to verify BLIK alias notifications` or `Notification merchant id does not match the configured merchant id`. | **Merchant ID** is empty or different from the Tpay merchant ID. | Fill in **Merchant ID** with the exact Tpay merchant ID. |
| Notifications are answered with HTTP 400 `FALSE`; the log shows `Paid amount mismatch`. | The paid amount differs from the order amount, or Tpay reported `surcharge` / `overpay`. | Handle the payment manually (refund or settle with the customer). The order stays unpaid by design. |
| Notifications are rejected with `Order was not placed with Tpay payment method`. | The notification refers to an order placed with another payment method. | No action in the shop; check the transaction in the Merchant panel. |
| Card notifications (Origin API) are rejected with `Card sign checksum is invalid`. | **Verification code** or **Digest algorithm** differs from the Merchant panel. | Correct both fields in **Cards payments Origin API settings**. |
| Card notifications (Origin API) are rejected with `Invalid card field: ...` or `Missing card field: ...`. | A field covered by `sign` has a format other than the strict one, or a required field is missing (usually a hand-made test notification). | Send test notifications exactly as Tpay does (see step 10 for developers). |
| An on-site card payment ends on the error page. | The card data was already used, the transaction could not be created, or Tpay refused the payment. | Read the reason from the Magento log entries starting with `Tpay card payment`, `Tpay card transaction not created` or `Tpay saved card payment`. |
| All notifications are rejected and the log mentions `Tpay JWS root CA file set in env.php`. | `tpay/jws_root_ca_file` in `app/etc/env.php` points to a missing, unreadable or non-PEM file. | Fix the path and file permissions, or remove the setting. |
| Tpay API errors read `HTTP request failed: ...`. | The server cannot reach Tpay (timeout, DNS, TLS). | Check outgoing HTTPS connectivity and the CA bundle of the server. |
| The card form on the checkout does not accept cards; the **RSA key** field cannot be saved. | The stored key is not a Base64 key and is no longer used. | Copy the key again from the Merchant panel (Credit cards payment -> API) and save. |
| The customer sees a page with only the **Continue to payment** button. | The payment link was not issued to the current checkout session (for example it was opened in another browser). | The customer clicks the button. Integrators: use `getPaymentRedirectUrl()` in the customer session. |
| After reloading the card payment the customer lands on the transaction already started or on the error page. | Card data is used once; `CardPayment` starts one transaction per order. | If the payment was not completed, the customer pays again and re-enters the card. |
| The status / retry request on the success page returns HTTP 400 `{"error": true}`. | The request does not come from the session that owns the order, or `transaction_id` is missing or outdated. | Reload the page in the session that placed the order; in custom frontends send the session cookies. |
| An error says `Order %1 is being processed, please try again later.` | Another Tpay operation holds the lock on the same order for more than 30 seconds. | Repeat the action; if it persists, check for stuck PHP processes and the Magento lock provider. |

## Polski

Ten przewodnik opisuje aktualizację modułu `Tpay_Magento2` (pakiet Composera `tpay/magento2`, publikowany także jako
`tpaycom/magento2basic`) z wersji `2.9.2` do wersji `3.0.0`. To nowa wersja główna ze względu na opisane niżej
zmiany niekompatybilne wstecz. Zmiany tego wydania są opisane w sekcji `[Unreleased]` pliku `CHANGELOG.MD`.

### Podsumowanie

- **Zmiana niekompatybilna:** moduł wymaga Tpay OpenAPI SDK `tpay-com/tpay-openapi-php` `^3.0` oraz
  `tpay-com/tpay-php` `^3.0`. Kod modułu nie działa już z wersjami 2.x tych pakietów.
- **Zmiana niekompatybilna:** `3.0.0` to nowa wersja główna. Ograniczenie Composera w rodzaju `^2.9` lub `~2.9` dla
  `tpay/magento2` albo `tpaycom/magento2basic` w Twoim projekcie jej nie zainstaluje; musisz zmienić je na `^3.0`.
- **Zmiana niekompatybilna:** sekrety API Tpay są przechowywane w postaci zaszyfrowanej. Polecenie
  `bin/magento setup:upgrade` szyfruje istniejące wartości, więc po wycofaniu zmian wersja `2.9.2` ich nie odczyta.
- **Zmiana niekompatybilna:** obsługa powiadomień jest bardziej rygorystyczna. Zamówienie zostaje oznaczone jako
  opłacone tylko wtedy, gdy wpłacona kwota jest dokładnie równa kwocie zamówienia, zgadza się waluta, a powiadomienie
  dotyczy skonfigurowanego **ID Sprzedawcy**. Odrzucone powiadomienie dostaje odpowiedź HTTP 400 ze stałą treścią
  `FALSE`.
- **Zmiana niekompatybilna dla integratorów:** kontroler `CardPayment` przyjmuje wyłącznie `POST` z kluczem
  formularza, punkty końcowe BLIK `status` / `retry` odpowiadają tylko właścicielowi zamówienia, kryptogram karty
  (`card_data`) nie jest już zapisywany w bazie danych, a część konstruktorów i metod publicznych się zmieniła.
- Pakiet Composera deklaruje `"replace": {"tpaycom/magento2basic": "self.version"}`. Nazw `tpay/magento2`
  i `tpaycom/magento2basic` nie da się już zainstalować obok siebie.
- Nowość, opcjonalnie: własny root CA do weryfikacji powiadomień Tpay można ustawić w `app/etc/env.php`.

### Wymagania

| Element | 2.9.2 | 3.0.0 |
| --- | --- | --- |
| `php` (w `composer.json`) | `>=7.1` | `>=7.1` (bez zmian) |
| `tpay-com/tpay-openapi-php` | `^2.6.0` | `^3.0` |
| `tpay-com/tpay-php` | `^2.4.7` | `^3.0` |
| `psr/simple-cache` | `^1` | `^1` (bez zmian) |
| `composer-runtime-api` | `^2.0` | `^2.0` (bez zmian) |
| Klient HTTP do API Tpay | mógł to być Guzzle zainstalowany z Magento | zawsze klient wbudowany w SDK (cURL) |

Dodatkowe uwagi:

- Ciągła integracja modułu sprawdza składnię PHP na wersjach 8.1, 8.2, 8.3 i 8.4, a testy jednostkowe uruchamia na
  PHP 8.1, 8.3 i 8.4. Wersje PHP 7.1 - 8.0 nie są już objęte tym sprawdzeniem.
- Moduł korzysta z klasy `Magento\Csp\Helper\CspNonceProvider` (używanej już w `2.9.2`, teraz także przy
  przekierowaniu do płatności kartą). Twoja instalacja Magento musi tę klasę udostępniać.
- Żądania do API Tpay oraz pobieranie certyfikatu podpisującego powiadomienia korzystają z cURL z weryfikacją TLS,
  bez przekierowań i z limitem czasu 5 sekund. Serwer musi móc nawiązywać wychodzące połączenia HTTPS z Tpay.

### Zanim zaczniesz

1. Wykonaj kopię zapasową bazy danych. Zachowaj co najmniej kopię tabel `core_config_data`, `sales_order_payment`
   i `quote_payment`: aktualizacja zmienia wiersze we wszystkich trzech.
2. Wykonaj kopię plików projektu, w tym `composer.json` i `composer.lock`.
3. Sprawdź, której nazwy pakietu używa Twój projekt. Uruchom `composer show | grep -i tpay` i zanotuj, czy na
   liście jest `tpay/magento2`, czy `tpaycom/magento2basic`. Zanotuj też ograniczenie wersji tego pakietu oraz
   `tpay-com/tpay-openapi-php` / `tpay-com/tpay-php` w sekcji `require` pliku `composer.json` projektu. Ograniczenia
   w rodzaju `^2.9`, `~2.9`, `^2.6` czy `^2.4` nie dopuszczają nowych wersji głównych: `composer update` zostawi
   wersje 2.x, dopóki jawnie nie zmienisz ograniczeń (zobacz krok 3 aktualizacji).
4. Przygotuj dane z Panelu Akceptanta Tpay. Po aktualizacji porównasz je z konfiguracją modułu:
   - ID sprzedawcy w Tpay (login do Panelu Akceptanta) do pola **ID Sprzedawcy**,
   - **Kod bezpieczeństwa** (Panel Akceptanta: Ustawienia -> Powiadomienia),
   - **Client ID** i **Secret** do Open API (Integracje -> API -> Klucze do nowego Open API),
   - jeśli korzystasz z sekcji Origin API: **Klucz**, **Hasło**, **Klucz API**, **Hasło API**,
     **Kod weryfikacyjny**, **Algorytm podpisu** i **Klucz RSA** (Płatności kartami -> API).
5. Zaplanuj aktualizację na czas małego ruchu. Klienci, którzy w chwili aktualizacji są w trakcie płatności kartą,
   będą musieli podać dane karty ponownie.
6. Najpierw przetestuj aktualizację na kopii testowej sklepu, najlepiej z włączoną opcją **Użyj trybu sandox (nie używaj tego na produkcyjnym sklepie)**.

### Kroki dla właścicieli sklepów i administratorów

1. Włącz tryb konserwacji:

   ```
   php bin/magento maintenance:enable
   ```

2. Jeśli w sekcji `require` pliku `composer.json` projektu są wymienione zarówno `tpay/magento2`, jak
   i `tpaycom/magento2basic`, usuń jedną z nazw. Zostaw tylko jedną:

   ```
   composer remove --no-update tpaycom/magento2basic
   ```

3. Zaktualizuj moduł razem z zależnościami. W miejsce `<package>` wstaw nazwę, którą zostawiasz. Polecenie
   zmienia ograniczenie w Twoim `composer.json` na `^3.0`; samo `composer update` nie przejdzie z `2.x` na `3.0.0`:

   ```
   composer require <package>:^3.0 --with-all-dependencies
   ```

   Opcja `--with-all-dependencies` jest potrzebna, ponieważ `tpay-com/tpay-openapi-php` i `tpay-com/tpay-php`
   przechodzą na nową główną wersję. Jeśli `composer.json` projektu wymaga też bezpośrednio jednego z tych pakietów
   z ograniczeniem 2.x, najpierw zmień to ograniczenie na `^3.0` (albo usuń wpis).

4. Upewnij się, że Composer zainstalował `tpay-com/tpay-openapi-php` i `tpay-com/tpay-php` w wersji `3.x`:

   ```
   composer show tpay-com/tpay-openapi-php tpay-com/tpay-php
   ```

5. Uruchom aktualizację Magento. Ten krok wykonuje dwie poprawki danych:
   `Tpay\Magento2\Setup\Patch\Data\EncryptApiSecrets` szyfruje sekrety Tpay zapisane w `core_config_data`, a
   `Tpay\Magento2\Setup\Patch\Data\RemoveStoredCardData` usuwa klucz `card_data` z kolumny `additional_information`
   w tabelach `sales_order_payment` i `quote_payment`. W sklepie z długą historią zamówień druga poprawka może
   potrwać, bo przetwarza wiersze partiami po 500.

   ```
   php bin/magento setup:upgrade
   ```

6. Skompiluj konfigurację wstrzykiwania zależności. Ten krok jest obowiązkowy, bo zmieniło się wiele konstruktorów:

   ```
   php bin/magento setup:di:compile
   ```

7. Wdróż zasoby statyczne (zmienił się szablon formularza karty):

   ```
   php bin/magento setup:static-content:deploy
   ```

8. Wyczyść cache:

   ```
   php bin/magento cache:flush
   ```

9. Wyłącz tryb konserwacji:

   ```
   php bin/magento maintenance:disable
   ```

10. Otwórz panel administracyjny Magento i przejdź do konfiguracji metod płatności, grupa **Tpay**.
11. W sekcji **Ustawienia główne** wpisz w polu **ID Sprzedawcy** dokładnie swoje ID sprzedawcy w Tpay.
    Powiadomienia Tpay wystawione dla innego ID sprzedawcy są odrzucane, a przy pustym polu odrzucane są
    powiadomienia o aliasach BLIK One-Click. Zrób to dla każdej witryny i każdego widoku sklepu, który ma własną
    konfigurację Tpay.
12. Sprawdź pola **Kod bezpieczeństwa**, **Secret** (sekcja **Płatności standardowe (Open API)**), **Hasło** (sekcja
    **Konfiguracja Origin API**), **Kod weryfikacyjny** i **Hasło API** (sekcja **Konfiguracja kart płatniczych
    Origin API**). Są teraz maskowane. Zamaskowane, niepuste pole oznacza, że wartość została zachowana. Jeśli nie
    masz pewności, że wartość jest poprawna, wpisz ją ponownie i zapisz.
13. Jeśli obsługujesz płatności kartą przez Origin API, upewnij się, że **Kod weryfikacyjny** i **Algorytm podpisu**
    są identyczne z wartościami w Panelu Akceptanta. Powiadomienia kartowe są teraz weryfikowane tymi dwiema
    wartościami. Są obsługiwane tylko wtedy, gdy sekcja **Konfiguracja kart płatniczych On-site** jest aktywna,
    a **Kod weryfikacyjny** nie jest pusty.
14. Jeśli korzystasz z płatności kartą on-site, otwórz pole **Klucz RSA** i zapisz konfigurację. Klucz musi być
    kluczem publicznym zakodowanym w Base64 z Panelu Akceptanta. Jeśli zapis kończy się komunikatem „Klucz RSA musi
    być kluczem publicznym zakodowanym w Base64 z Panelu Akceptanta (Płatności kartami -> API).”, skopiuj klucz
    z Panelu Akceptanta jeszcze raz.
15. Zapisz konfigurację i ponownie wyczyść cache.

Zmiany w działaniu, o których powinna wiedzieć obsługa sklepu:

- Powiadomienie o przelewie oznacza zamówienie jako opłacone tylko wtedy, gdy `tr_error` ma wartość `none`,
  a wpłacona kwota (`tr_paid`) jest dokładnie równa kwocie bazowej zamówienia. Niedopłaty, nadpłaty i powiadomienia
  z flagą `surcharge` lub `overpay` są odrzucane, a zamówienie pozostaje bez zmian. Takie wpłaty trzeba obsłużyć
  ręcznie.
- Powiadomienie o przelewie w walucie innej niż waluta bazowa zamówienia jest odrzucane. Powiadomienie bez pola
  `tr_currency` jest traktowane jako `PLN` i przyjmowane tylko dla zamówień w `PLN`.
- Powiadomienia dotyczące zamówień złożonych z inną metodą płatności niż Tpay są odrzucane.
- Zamówienia opłaconego, zafakturowanego, anulowanego ani zamkniętego nie da się ponownie skierować do płatności.
  Ponowne wejście na link płatności korzysta z istniejącej transakcji Tpay.
- Płatności kartą nie da się powtórzyć z tymi samymi danymi karty. Po nieudanej próbie klient podaje kartę ponownie.
- Płatność kartą on-site zapisuje ID transakcji Tpay w płatności zamówienia (`transaction_id`
  w `additional_information`), tak jak wcześniej płatności przelewem i BLIK-iem. Zwrot wystawiony fakturą korygującą
  dla takiego zamówienia jest wysyłany przez Open API.
- Płatność kartą on-site wysyła adres IP klienta tylko wtedy, gdy jest to adres publiczny, skraca identyfikator
  przeglądarki (user agent) do 255 znaków i pomija numer telefonu, ulicę, kod pocztowy lub miasto krótsze niż
  3 znaki. Takie dane nie zatrzymują już płatności kartą.
- Nieudana płatność kartą on-site zapisuje przyczynę w logu Magento (wpisy zaczynające się od `Tpay card payment`,
  `Tpay card transaction not created` lub `Tpay saved card payment`).
- Gdy wpłata dotyczy zamówienia, którego nie da się już zafakturować, moduł zapisuje w logu Magento ostrzeżenie
  `Tpay payment received for an order that cannot be invoiced, verify it and refund if needed`. Przeglądaj te wpisy
  i w razie potrzeby zwróć wpłatę w Panelu Akceptanta.

Opcjonalnie: własny root CA dla powiadomień. W sklepie produkcyjnym i w trybie sandbox nie trzeba niczego
konfigurować. Tylko jeśli powiadomienia podpisuje inny urząd certyfikacji (środowisko testowe) albo celowo
przypinasz CA Tpay do lokalnego pliku, dodaj bezwzględną ścieżkę pliku PEM w `app/etc/env.php`:

```php
'tpay' => [
    'jws_root_ca_file' => '/var/www/certs/tpay-test-root-ca.pem',
],
```

Tego ustawienia nie da się wprowadzić w panelu administracyjnym ani w bazie danych. Jeśli wskazuje plik, który nie
istnieje, nie daje się odczytać albo nie zawiera certyfikatu, wszystkie powiadomienia są odrzucane. Usuń
ustawienie, aby wrócić do CA Tpay pobieranego z Tpay.

### Kroki dla programistów i integratorów

1. **Wersje SDK Tpay.**
   - Co się zmieniło: wymagane są `tpay-com/tpay-openapi-php` w wersji `^3.0` i `tpay-com/tpay-php` w wersji
     `^3.0`. Moduł zawsze przekazuje klienta HTTP wbudowanego w SDK.
   - Kogo dotyczy: projektów, które we własnym `composer.json` przypinają któreś z SDK do 2.x, oraz własnego kodu, który
     bezpośrednio używa klas `Tpay\OpenApi\...`.
   - Przed / po (tak moduł tworzy klienta API):

     ```php
     // 2.9.2
     $tpayApi = $apiFactory->create([
         'clientId' => $clientId,
         'clientSecret' => $clientSecret,
         'productionMode' => $productionMode,
         'clientName' => $clientName,
     ]);

     // 3.0.0
     use Tpay\OpenApi\Http\CurlClient;
     use Tpay\OpenApi\Http\Transport;

     $tpayApi = $apiFactory->create([
         'clientId' => $clientId,
         'clientSecret' => $clientSecret,
         'productionMode' => $productionMode,
         'clientName' => $clientName,
         'transport' => new Transport(new CurlClient()),
     ]);
     ```

   - Co zrobić: usuń z projektu ograniczenie `tpay-com/tpay-openapi-php` i `tpay-com/tpay-php` do 2.x (albo zmień
     je na `^3.0`) i sprawdź własne wywołania SDK z notatkami aktualizacyjnymi obu SDK `3.0.0`. Żądanie, którego nie udało się wysłać (limit czasu, DNS, TLS), jest
     teraz zgłaszane jako `HTTP request failed: ...` zamiast `Unknown error response code 0`; popraw kod, który
     dopasowuje stary komunikat.

2. **Nazwa pakietu Composera.**
   - Co się zmieniło: `composer.json` deklaruje `"replace": {"tpaycom/magento2basic": "self.version"}`.
   - Kogo dotyczy: projektów i modułów, które wymagają jednocześnie `tpay/magento2` i `tpaycom/magento2basic`.
   - Co zrobić: wymagaj tylko jednej z tych nazw. Zależność od którejkolwiek z nich jest spełniana przez ten pakiet.

3. **Sekrety w konfiguracji są szyfrowane.**
   - Co się zmieniło: poniższe ścieżki mają model `Magento\Config\Model\Config\Backend\Encrypted` i są oznaczone
     jako szyfrowane w `etc/config.xml`:
     - `payment/tpaycom_magento2basic/general_settings/security_code`
     - `payment/tpaycom_magento2basic/openapi_settings/open_api_password`
     - `payment/tpaycom_magento2basic/originapi_settings/api_password`
     - `payment/tpaycom_magento2basic/cardpayment_settings/cardpayment_originapi_settings/verification_code`
     - `payment/tpaycom_magento2basic/cardpayment_settings/cardpayment_originapi_settings/card_api_password`
   - Kogo dotyczy: kodu i skryptów wdrożeniowych, które bezpośrednio czytają lub zapisują te wiersze
     `core_config_data`.
   - Przed / po:

     ```php
     // przed: bezpośredni odczyt SQL zwracał jawną wartość
     // SELECT value FROM core_config_data WHERE path = 'payment/tpaycom_magento2basic/general_settings/security_code'

     // po: odczytaj wartość przez API konfiguracji modułu
     /** @var \Tpay\Magento2\Api\TpayConfigInterface $tpayConfig */
     $securityCode = $tpayConfig->getSecurityCode($storeId);
     ```

   - Co zrobić: czytaj sekrety przez `Tpay\Magento2\Api\TpayConfigInterface`. Zapisuj je przez panel administracyjny
     albo `bin/magento config:set`, a nie zwykłym SQL-em. Poprawka danych szyfruje wyłącznie wiersze
     `core_config_data`; jeśli dostarczasz te wartości z innego źródła, sprawdź po aktualizacji, czy moduł nadal
     się uwierzytelnia.

4. **Klucz RSA kart.**
   - Co się zmieniło: pole **Klucz RSA** ma model `Tpay\Magento2\Model\Config\Backend\RsaKey`. Przy zapisie usuwane
     są białe znaki, a wartość, która nie jest Base64, jest odrzucana. `ConfigurationProvider::getRSAKey()` zwraca
     `null` dla zapisanej wartości, która nie jest poprawnym kluczem Base64. Szablon
     `view/frontend/web/template/payment/card-tpay-form.html` wyświetla klucz wiązaniem `text` zamiast `html`.
   - Kogo dotyczy: motywów, które nadpisują `card-tpay-form.html`, oraz skryptów ustawiających klucz.
   - Co zrobić: w nadpisanym szablonie zmień wiązanie na
     `<p id="tpayRSA" style="display: none" data-bind="text: cardGetRSAkey()"></p>`.

5. **`CardPayment` przyjmuje wyłącznie `POST` z kluczem formularza.**
   - Co się zmieniło: `Tpay\Magento2\Controller\Tpay\CardPayment` implementuje `HttpPostActionInterface`, sprawdza
     klucz formularza i rozpoczyna najwyżej jedną transakcję kartową na zamówienie (flaga
     `CardPayment::ATTEMPT_FLAG`). Kontroler `Redirect` już do niego nie przekierowuje; zwraca stronę z formularzem,
     który wysyła do niego `POST`. Metoda `RedirectHandler::redirectCardPayment()` jest przestarzała.
   - Kogo dotyczy: własnego kodu, który kieruje klienta na `magento2basic/tpay/CardPayment` linkiem lub
     przekierowaniem `GET`, oraz kodu wywołującego `RedirectHandler::redirectCardPayment()`.
   - Przed / po:

     ```php
     // 2.9.2
     return $this->redirectHandler->redirectCardPayment();

     // 3.0.0: $autoSubmit = true wysyła formularz automatycznie,
     // false pokazuje przycisk „Przejdź do płatności”
     return $this->redirectHandler->postToCardPayment($autoSubmit);
     ```

   - Co zrobić: użyj `postToCardPayment()` albo wyślij własny formularz `POST` z poprawnym polem `form_key`.

6. **Token w adresie przekierowania do płatności.**
   - Co się zmieniło: parametr `uid` z `TpayInterface::getPaymentRedirectUrl()` jest losowym tokenem wydawanym przez
     `Tpay\Magento2\Validator\PaymentRedirectToken` i zapisywanym w sesji koszyka. Formularz płatności kartą jest
     wysyłany automatycznie tylko wtedy, gdy `uid` jest tokenem wydanym dla bieżącej sesji koszyka.
   - Kogo dotyczy: kodu, który ręcznie buduje adres `magento2basic/tpay/redirect`.
   - Co zrobić: zawsze pobieraj adres z `getPaymentRedirectUrl()` w tej samej sesji klienta. Przy ręcznie zbudowanym
     adresie klient musi kliknąć **Przejdź do płatności**.

7. **Kryptogram karty nie jest zapisywany w bazie danych.**
   - Co się zmieniło: `card_data` (`TpayInterface::CARDDATA`) jest przy składaniu zamówienia przenoszony z płatności
     do sesji koszyka (obserwator `Tpay\Magento2\Observer\CardDataQuoteSubmit`), szyfrowany i usuwany przy
     odczycie. W płatności zamówienia zostaje tylko flaga `CardDataStore::CARD_FLOW_FLAG`. Nowy serwis to
     `Tpay\Magento2\Service\CardDataStore`.
   - Kogo dotyczy: modułów, które same zbierają dane karty (własne koszyki, integracje GraphQL lub headless), oraz
     kodu czytającego `card_data` z `additional_information` płatności zamówienia lub koszyka.
   - Przed / po:

     ```php
     // 2.9.2
     $payment->setAdditionalInformation(\Tpay\Magento2\Api\TpayInterface::CARDDATA, $cryptogram);
     $this->orderPaymentRepository->save($payment);
     $redirectUrl = $this->cardApiFacade->makeCardTransaction($orderIncrementId);

     // 3.0.0 (zalecane)
     /** @var \Tpay\Magento2\Service\CardDataStore $cardDataStore */
     $cardDataStore->put($orderIncrementId, $cryptogram);
     $redirectUrl = $this->cardApiFacade->makeCardTransaction($orderIncrementId);
     ```

   - Co zrobić: preferuj `CardDataStore::put()`. Zapis `TpayInterface::CARDDATA` do płatności koszyka albo do
     płatności zamówienia tuż przed wywołaniem `CardApiFacade` nadal działa, ale wartość jest czytana raz i usuwana
     z bazy danych przed wywołaniem Tpay. Nie zakładaj, że `card_data` będzie dostępne później. Druga próba dla tego
     samego zamówienia wymaga ponownego podania danych karty.

8. **Punkty końcowe BLIK `status` i `retry`.**
   - Co się zmieniło: `magento2basic/tpay/status` i `magento2basic/tpay/retry` działają tylko wtedy, gdy zamówienie
     jest ostatnim zamówieniem bieżącej sesji koszyka albo należy do zalogowanego klienta, a `transaction_id` jest
     bieżącą, niepustą transakcją zamówienia. `order_id` musi składać się wyłącznie z cyfr. W przeciwnym razie
     odpowiedzią jest HTTP 400 z treścią JSON `{"error": true}`; wersja `2.9.2` rzucała `InvalidRequestException`.
     Błąd SDK daje odpowiedź `{"status": "error"}`.
   - Kogo dotyczy: własnych frontendów, które odpytują te adresy z innej sesji lub bez ciasteczek.
   - Co zrobić: wywołuj te adresy z sesji przeglądarki klienta i obsłuż HTTP 400.

9. **Odpowiedź punktu końcowego powiadomień.**
   - Co się zmieniło: `magento2basic/tpay/notification` zawsze odpowiada z nagłówkami
     `Content-Type: text/plain; charset=UTF-8` i `X-Content-Type-Options: nosniff`. Odrzucone powiadomienie zwraca
     HTTP 400 z treścią `FALSE`. Przyczyna trafia wyłącznie do logu.
   - Kogo dotyczy: monitoringu i testów, które analizują treść odpowiedzi.
   - Przed / po:

     ```
     2.9.2:         HTTP 400   FALSE - <komunikat wyjątku>
     3.0.0:         HTTP 400   FALSE
     ```

   - Co zrobić: przyczynę odczytaj z wpisu w logu Magento zaczynającego się od
     `Failed to process Tpay notification:`.

10. **Reguły weryfikacji powiadomień.**
    - Co się zmieniło: ścieżka kart Origin API jest używana tylko wtedy, gdy płatności kartą są włączone
      i skonfigurowano kod weryfikacyjny; powiadomienie kartowe jest weryfikowane kodem weryfikacyjnym i algorytmem
      skrótu, a nie hasłem API. Powiadomienia kartowe potwierdzają płatność tylko dla `type=sale`, `status=correct`,
      poza trybem testowym, przy zgodnej walucie i kwocie, a pola objęte `sign` muszą mieć ścisłe formaty. Kwoty są
      porównywane w walucie bazowej zamówienia, w najmniejszych jednostkach. ID Sprzedawcy jest przekazywane do SDK.
    - Kogo dotyczy: zestawów testów i narzędzi, które wysyłają do sklepu ręcznie przygotowane powiadomienia.
    - Co zrobić: podpisuj testowe powiadomienia dokładnie tak jak Tpay i używaj dokładnej kwoty i waluty zamówienia.

11. **Zmiany w `TpayService`.**
    - Co się zmieniło: `setOrderStatePendingPayment()` rzuca `Magento\Framework\Exception\LocalizedException`, gdy
      zamówienie jest opłacone, zafakturowane, anulowane, zamknięte albo złożone z inną metodą płatności.
      `addCommentToHistory()` zapisuje tylko wiersz komentarza, a nie całe zamówienie. `confirmPayment()` działa pod
      blokadą zamówienia z `Magento\Framework\Lock\LockManagerInterface` (nazwa blokady `tpay_order_<entity id>`,
      oczekiwanie 30 sekund). Nowa metoda `savePaymentAdditionalInformation()` zapisuje dane płatności pod tą samą
      blokadą.
    - Kogo dotyczy: kodu, który wywołuje te metody albo zapisuje płatność zamówienia po wywołaniu API Tpay.
    - Przed / po:

      ```php
      // 2.9.2
      $payment->setAdditionalInformation('transaction_id', $transaction['transactionId']);
      $this->tpayService->saveOrderPayment($payment);

      // 3.0.0: zwraca false, gdy zamówienie zostało w międzyczasie opłacone lub anulowane
      $saved = $this->tpayService->savePaymentAdditionalInformation(
          $order->getIncrementId(),
          ['transaction_id' => $transaction['transactionId']]
      );
      ```

    - Co zrobić: przechwytuj `LocalizedException` wokół `setOrderStatePendingPayment()`, do danych transakcji używaj
      `savePaymentAdditionalInformation()` i nie zakładaj, że `addCommentToHistory()` utrwali inne zmiany obiektu
      zamówienia.

12. **Zmienione konstruktory.**
    - Co się zmieniło: konstruktory tych klas mają nowe parametry:
      `Controller\Tpay\CardPayment`, `Controller\Tpay\Create`, `Controller\Tpay\Redirect`, `Controller\Tpay\Retry`,
      `Controller\Tpay\Status`, `Model\TpayPayment`, `Model\ApiFacade\CardTransaction\CardOpen`,
      `Model\ApiFacade\CardTransaction\CardOrigin`, `Notification\NotificationProcessor`,
      `Notification\Strategy\BlikAliasNotificationProcessor`, `Notification\Strategy\CardNotificationProcessor`,
      `Notification\Strategy\DefaultNotificationProcessor`, `Provider\ConfigurationProvider`,
      `Service\RedirectHandler`, `Service\TpayService` (wszystkie w przestrzeni nazw `Tpay\Magento2`).
    - Kogo dotyczy: klas, które dziedziczą po którejś z nich i wywołują `parent::__construct()`, oraz kodu, który
      tworzy je przez `new`.
    - Co zrobić: dostosuj konstruktor klasy potomnej do nowej sygnatury, a potem uruchom
      `php bin/magento setup:di:compile`.

13. **Usunięte lub zmienione metody publiczne.**
    - `ConfigurationProvider::generateRandomString()` nie jest już metodą statyczną:

      ```php
      // 2.9.2
      $value = \Tpay\Magento2\Provider\ConfigurationProvider::generateRandomString(10);

      // 3.0.0
      /** @var \Tpay\Magento2\Provider\ConfigurationProvider $configurationProvider */
      $value = $configurationProvider->generateRandomString(10);
      ```

    - Metoda `OpenApiException::channelAndGroupCollision()` została usunięta. Utwórz wyjątek bezpośrednio:
      `new OpenApiException('Channel and Group should not be declared at the same time', 400)`.
    - Metody `CacheProvider::serialize()` i `CacheProvider::unserialize()` zostały usunięte.
      `Tpay\Magento2\Model\CacheProvider` zapisuje każdą wartość jako JSON; wpis, który nie jest JSON-em, jest
      traktowany jak brak wpisu w cache.
    - Interfejs `Tpay\Magento2\Api\Data\AliasInterface` ma nową metodę `getAlias(): ?string`. Dodaj ją do własnych
      implementacji tego interfejsu.
    - `TpayAliasService::removeCustomerAlias()` rzuca `Magento\Framework\Exception\NoSuchEntityException` zamiast
      `Exception`, gdy klient nie ma aliasu, i usuwa alias tylko wtedy, gdy jest on równy przekazanemu aliasowi.

### Sprawdzenie aktualizacji

- [ ] `composer show tpay/magento2` (lub `tpaycom/magento2basic`) pokazuje `3.0.0`, a
      `composer show tpay-com/tpay-openapi-php` i `composer show tpay-com/tpay-php` pokazują wersję `3.x`.
- [ ] `php bin/magento module:status Tpay_Magento2` pokazuje moduł jako włączony.
- [ ] `php bin/magento setup:db:status` informuje, że baza danych jest aktualna.
- [ ] W panelu administracyjnym pola **Kod bezpieczeństwa**, **Secret**, **Hasło**, **Kod weryfikacyjny** i **Hasło
      API** są zamaskowane, a pole **ID Sprzedawcy** jest wypełnione.
- [ ] W tabeli `core_config_data` wartość ścieżki `payment/tpaycom_magento2basic/general_settings/security_code` nie
      jest już czytelnym, jawnym tekstem.
- [ ] Metody płatności Tpay są widoczne w koszyku.
- [ ] Testowa płatność przelewem lub BLIK-iem kończy się powodzeniem, Tpay dostaje na powiadomienie odpowiedź
      `TRUE`, a zamówienie otrzymuje fakturę.
- [ ] Testowa płatność kartą on-site kończy się powodzeniem (jeśli korzystasz z płatności kartą). Przeglądarka
      przechodzi przez stronę pośrednią i dociera do wyniku płatności.
- [ ] Po płatności kartą kolumna `additional_information` wiersza zamówienia w `sales_order_payment` nie zawiera
      `card_data`.
- [ ] Płatność BLIK z zapisanym aliasem działa dla zalogowanego klienta (jeśli opcja **BLIK poziom zero** jest włączona).
- [ ] Zwrot wystawiony fakturą korygującą z panelu administracyjnego jest przyjmowany przez Tpay.
- [ ] W logu Magento nie ma nowych wpisów zaczynających się od `Failed to process Tpay notification:`.

### Wycofanie zmian

1. Włącz tryb konserwacji poleceniem `php bin/magento maintenance:enable`.
2. Przywróć poprzednie pliki `composer.json` i `composer.lock` i uruchom `composer install`. Możesz też uruchomić
   `composer require <package>:2.9.2 --with-all-dependencies`. Composer przywróci wtedy także
   `tpay-com/tpay-openapi-php` i `tpay-com/tpay-php` do `2.x`, chyba że projekt wymaga ich z ograniczeniem `^3.0`;
   w takim razie najpierw cofnij te ograniczenia.
3. Przywróć wiersze Tpay w `core_config_data` z kopii wykonanej przed aktualizacją. Wersja `2.9.2` czyta sekrety jako
   jawny tekst i nie potrafi użyć wartości zaszyfrowanych. Jeśli nie masz kopii, po kroku 5 wpisz pięć sekretów
   ponownie w panelu administracyjnym.
4. Usuń z tabeli `patch_list` Magento wiersze obu poprawek danych
   (`Tpay\Magento2\Setup\Patch\Data\EncryptApiSecrets` i `Tpay\Magento2\Setup\Patch\Data\RemoveStoredCardData`).
   Bez tego kroku poprawki nie uruchomią się ponownie przy kolejnej aktualizacji, a sekrety zostałyby w jawnym
   tekście.
5. Uruchom `php bin/magento setup:upgrade`, `php bin/magento setup:di:compile`,
   `php bin/magento setup:static-content:deploy` i `php bin/magento cache:flush`.
6. Wyłącz tryb konserwacji poleceniem `php bin/magento maintenance:disable`.

Usunięcie `card_data` z tabel `sales_order_payment` i `quote_payment` nie jest cofane i nie musi być: wersja `2.9.2`
nie potrzebuje starych wartości dla zamówień, które zostały już złożone.

### Rozwiązywanie problemów

| Objaw | Przyczyna | Rozwiązanie |
| --- | --- | --- |
| `composer update` kończy się bez błędów, ale moduł zostaje w wersji `2.9.x`. | Ograniczenie `tpay/magento2` / `tpaycom/magento2basic` w `composer.json` projektu to `^2.x` lub `~2.x`, które nie dopuszcza nowej wersji głównej. | Uruchom `composer require <package>:^3.0 --with-all-dependencies`. |
| Composer odmawia aktualizacji z powodu konfliktu `tpay-com/tpay-openapi-php` lub `tpay-com/tpay-php`. | Projekt lub inny pakiet przypina SDK do 2.x albo aktualizację uruchomiono bez `--with-all-dependencies`. | Usuń ograniczenie do 2.x (albo zmień je na `^3.0`) i powtórz polecenie z `--with-all-dependencies`. |
| Composer zgłasza konflikt między `tpay/magento2` a `tpaycom/magento2basic`. | Wymagane są obie nazwy; pakiet zastępuje teraz `tpaycom/magento2basic`. | Zostaw w `composer.json` tylko jedną z nazw. |
| Po aktualizacji pojawiają się błędy o niewłaściwych argumentach konstruktora w klasach Tpay. | Wygenerowany kod jest nieaktualny albo własna klasa dziedziczy po klasie Tpay ze starym konstruktorem. | Uruchom `php bin/magento setup:di:compile`; popraw własne klasy potomne (krok 12 dla programistów). |
| Po aktualizacji wywołania API Tpay kończą się błędem autoryzacji. | Sekret nie jest zapisany w oczekiwanej, zaszyfrowanej postaci (na przykład wpisano go zwykłym SQL-em po aktualizacji). | Wpisz ponownie **Secret**, **Kod bezpieczeństwa** i pozostałe sekrety w panelu administracyjnym i zapisz. |
| Aliasy BLIK One-Click nie są zapisywane; w logu jest `Merchant id must be configured in JWSVerifiedPaymentNotification to verify BLIK alias notifications` albo `Notification merchant id does not match the configured merchant id`. | Pole **ID Sprzedawcy** jest puste albo inne niż ID sprzedawcy w Tpay. | Wpisz w polu **ID Sprzedawcy** dokładne ID sprzedawcy w Tpay. |
| Powiadomienia dostają odpowiedź HTTP 400 `FALSE`; w logu jest `Paid amount mismatch`. | Wpłacona kwota różni się od kwoty zamówienia albo Tpay zgłosił `surcharge` / `overpay`. | Obsłuż wpłatę ręcznie (zwrot albo rozliczenie z klientem). Zamówienie celowo pozostaje nieopłacone. |
| Powiadomienia są odrzucane z komunikatem `Order was not placed with Tpay payment method`. | Powiadomienie dotyczy zamówienia złożonego z inną metodą płatności. | W sklepie nic nie trzeba robić; sprawdź transakcję w Panelu Akceptanta. |
| Powiadomienia kartowe (Origin API) są odrzucane z komunikatem `Card sign checksum is invalid`. | **Kod weryfikacyjny** lub **Algorytm podpisu** różni się od wartości w Panelu Akceptanta. | Popraw oba pola w sekcji **Konfiguracja kart płatniczych Origin API**. |
| Powiadomienia kartowe (Origin API) są odrzucane z komunikatem `Invalid card field: ...` albo `Missing card field: ...`. | Pole objęte `sign` ma format inny niż ścisły albo brakuje wymaganego pola (zwykle w ręcznie przygotowanym powiadomieniu testowym). | Wysyłaj testowe powiadomienia dokładnie tak jak Tpay (krok 10 dla programistów). |
| Płatność kartą on-site kończy się na stronie błędu. | Dane karty zostały już użyte, nie udało się utworzyć transakcji albo Tpay odrzucił płatność. | Przyczynę odczytaj z wpisów w logu Magento zaczynających się od `Tpay card payment`, `Tpay card transaction not created` lub `Tpay saved card payment`. |
| Wszystkie powiadomienia są odrzucane, a log wspomina `Tpay JWS root CA file set in env.php`. | `tpay/jws_root_ca_file` w `app/etc/env.php` wskazuje plik, który nie istnieje, jest nieczytelny albo nie jest plikiem PEM. | Popraw ścieżkę i uprawnienia pliku albo usuń ustawienie. |
| Błędy API Tpay mają postać `HTTP request failed: ...`. | Serwer nie może połączyć się z Tpay (limit czasu, DNS, TLS). | Sprawdź wychodzące połączenia HTTPS i zestaw certyfikatów CA serwera. |
| Formularz karty w koszyku nie przyjmuje kart; pola **Klucz RSA** nie da się zapisać. | Zapisany klucz nie jest kluczem Base64 i nie jest już używany. | Skopiuj klucz ponownie z Panelu Akceptanta (Płatności kartami -> API) i zapisz. |
| Klient widzi stronę z samym przyciskiem **Przejdź do płatności**. | Link płatności nie został wydany dla bieżącej sesji koszyka (na przykład otwarto go w innej przeglądarce). | Klient klika przycisk. Integratorzy: używaj `getPaymentRedirectUrl()` w sesji klienta. |
| Po odświeżeniu płatności kartą klient trafia do już rozpoczętej transakcji albo na stronę błędu. | Dane karty są używane jeden raz; `CardPayment` rozpoczyna jedną transakcję na zamówienie. | Jeśli płatność nie została dokończona, klient płaci ponownie i podaje kartę jeszcze raz. |
| Żądanie status / retry na stronie podziękowania zwraca HTTP 400 `{"error": true}`. | Żądanie nie pochodzi z sesji, do której należy zamówienie, albo `transaction_id` jest pusty lub nieaktualny. | Odśwież stronę w sesji, w której złożono zamówienie; we własnych frontendach wysyłaj ciasteczka sesji. |
| Pojawia się błąd `Order %1 is being processed, please try again later.` | Inna operacja Tpay trzyma blokadę tego samego zamówienia dłużej niż 30 sekund. | Powtórz operację; jeśli problem się utrzymuje, sprawdź zawieszone procesy PHP i dostawcę blokad Magento. |
