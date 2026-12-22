<?php

namespace Tpay\Magento2\Model\ApiFacade\CardTransaction;

use Exception;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Service\CardDataStore;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Service\TpayTokensService;
use Tpay\OriginApi\Curl\Curl;
use Tpay\OriginApi\Dictionaries\CardDictionary;
use Tpay\OriginApi\Notifications\CardNotificationHandler;

class CardOrigin extends CardNotificationHandler
{
    /** @var TpayInterface */
    private $tpay;

    /** @var TpayTokensService */
    private $tokensService;

    /** @var TpayService */
    private $tpayService;

    /** @var TpayConfigInterface */
    private $tpayConfig;

    private $tpayPaymentConfig;

    /** @var CardDataStore */
    private $cardDataStore;

    /** @var null|int store of the order being paid */
    private $storeId;

    /** @var bool a request that charges the card may have reached Tpay */
    private $chargeRequestSent = false;

    public function __construct(
        TpayInterface $tpay,
        TpayConfigInterface $tpayConfig,
        TpayTokensService $tokensService,
        TpayService $tpayService,
        CardDataStore $cardDataStore
    ) {
        $this->tpay = $tpay;
        $this->cardDataStore = $cardDataStore;
        $this->tpayConfig = $tpayConfig;
        $this->tokensService = $tokensService;
        $this->tpayService = $tpayService;
        $this->cardApiKey = $tpayConfig->getCardApiKey();
        $this->cardApiPass = $tpayConfig->getCardApiPassword();
        $this->cardVerificationCode = $tpayConfig->getVerificationCode();
        $this->cardKeyRSA = $tpayConfig->getRSAKey();
        $this->cardHashAlg = $tpayConfig->getHashType();
        parent::__construct();
        if ($this->tpayConfig->useSandboxMode()) {
            $this->cardsApiURL = 'https://secure.sandbox.tpay.com/api/cards/';
        }
    }

    public function makeFullCardTransactionProcess(string $orderId, ?array $customerToken = null): string
    {
        $order = $this->tpayService->getOrderById($orderId);
        $orderStoreId = null !== $order->getStoreId() ? (int) $order->getStoreId() : null;
        $this->configureForStore($orderStoreId);

        $payment = $this->tpayService->getPayment($orderId);
        $paymentData = $payment->getData();
        $additionalPaymentInformation = $paymentData['additional_information'];

        $additionalPaymentInformation[TpayInterface::CARDDATA] = $this->cardDataStore->consume($orderId, $additionalPaymentInformation);
        $this->cardDataStore->purgeOrderPayment($orderId);

        $this->tpayService->setOrderStatePendingPayment($orderId, false);

        $this->tpayPaymentConfig = $this->tpay->getTpayFormData($orderId);

        $this
            ->setEnablePowUrl(true)
            ->setReturnUrls($this->tpayPaymentConfig['return_url'], $this->tpayPaymentConfig['return_error_url'])
            ->setAmount($this->tpayPaymentConfig['amount'])
            ->setCurrency($this->tpayPaymentConfig['currency'])
            ->setLanguage(strtoupper(substr((string) ($this->tpayPaymentConfig['language'] ?? 'en'), 0, 2)))
            ->setOrderID($this->tpayPaymentConfig['crc'])
            ->setModuleName($this->tpayPaymentConfig['module']);

        if (isset($additionalPaymentInformation['card_id']) && false !== $additionalPaymentInformation['card_id'] && $this->tpayConfig->getCardSaveEnabled($orderStoreId)) {
            $cardId = (int) $additionalPaymentInformation['card_id'];

            return $this->processSavedCardPayment($orderId, $cardId, $customerToken, $orderStoreId);
        }

        return $this->processNewCardPayment($orderId, $additionalPaymentInformation, $orderStoreId);
    }

    public function getApiUrl(): string
    {
        return $this->cardsApiURL;
    }

    /**
     * @param string $url
     * @param array  $params
     *
     * @return array
     */
    public function requests($url, $params)
    {
        $charges = in_array($params[CardDictionary::METHOD] ?? null, [CardDictionary::SECURESALE, CardDictionary::SALE], true);

        if ($charges) {
            $this->chargeRequestSent = true;
        }

        try {
            return parent::requests($url, $params);
        } catch (Exception $e) {
            if ($charges && $this->wasNotDelivered()) {
                $this->chargeRequestSent = false;
            }

            throw $e;
        }
    }

    private function processSavedCardPayment(string $orderId, int $cardId, ?array $customerToken = null, ?int $storeId = null): string
    {
        $customerToken = $customerToken ? $customerToken : $this->tokensService->getTokenById($cardId, $this->tpay->getCustomerId($orderId), false);

        if (!$customerToken) {
            $this->tpayService->addCommentToHistory($orderId, 'Attempt of payment by not owned card has been blocked!');

            return $this->trySaleAgain($orderId, $storeId);
        }

        $token = $customerToken['cli_auth'];
        $this->chargeRequestSent = false;

        try {
            $paymentResult = $this->presale($this->tpayPaymentConfig['description'], $token);

            if (isset($paymentResult['sale_auth'])) {
                $paymentResult = $this->sale($paymentResult['sale_auth'], $token);
            }
        } catch (Exception $e) {
            if ($this->chargeMayHaveReachedTpay()) {
                return $this->awaitNotification($orderId, $e);
            }

            return $this->trySaleAgain($orderId, $storeId);
        }

        if (isset($paymentResult['status']) && 'correct' === $paymentResult['status']) {
            return $this->confirmCardPayment($orderId, $paymentResult, 'Successful payment by saved card');
        }

        if (isset($paymentResult['status']) && 'declined' === $paymentResult['status']) {
            $this->tpayService->addCommentToHistory(
                $orderId,
                'Failed to pay by saved card, Elavon rejection code: '.($paymentResult['reason'] ?? '')
            );
        } else {
            $this->tpayService->addCommentToHistory(
                $orderId,
                'Failed to pay by saved card, error: '.($paymentResult['err_desc'] ?? '')
            );
        }

        return $this->trySaleAgain($orderId, $storeId);
    }

    private function trySaleAgain(string $orderId, ?int $storeId = null): string
    {
        $this->setCardData(null);
        try {
            $result = $this->registerSale($this->tpayPaymentConfig['name'], $this->tpayPaymentConfig['email'], $this->tpayPaymentConfig['description']);
        } catch (Exception $e) {
            return 'magento2basic/tpay/error';
        }

        if (isset($result['sale_auth'])) {
            $baseUrl = 'https://secure.tpay.com/';
            if ($this->tpayConfig->useSandboxMode($storeId)) {
                $baseUrl = 'https://secure.sandbox.tpay.com/';
            }
            $url = $baseUrl.'cards/?sale_auth='.$result['sale_auth'];
            $this->tpayService->addCommentToHistory($orderId, 'Customer has been redirected to tpay.com transaction panel. Transaction link '.$url);
            $this->addToPaymentData($orderId, 'transaction_url', $url);

            return $url;
        }

        return 'magento2basic/tpay/error';
    }

    private function addToPaymentData(string $orderId, string $key, $value)
    {
        $this->tpayService->savePaymentAdditionalInformation($orderId, [$key => $value]);
    }

    private function processNewCardPayment(string $orderId, array $additionalPaymentInformation, ?int $storeId = null): string
    {
        if ('' === (string) ($additionalPaymentInformation[TpayInterface::CARDDATA] ?? '')) {
            return $this->trySaleAgain($orderId, $storeId);
        }

        $saveCard = isset($additionalPaymentInformation['card_save']) && $this->tpayConfig->getCardSaveEnabled($storeId) ? (bool) $additionalPaymentInformation['card_save'] : false;
        if (true === $saveCard) {
            $this->setOneTimer(false);
        }

        $this->chargeRequestSent = false;

        try {
            $result = $this->createNewCardPayment($additionalPaymentInformation);
        } catch (Exception $e) {
            if ($this->chargeMayHaveReachedTpay()) {
                return $this->awaitNotification($orderId, $e);
            }

            return $this->trySaleAgain($orderId, $storeId);
        }

        if (isset($result['3ds_url'])) {
            $url3ds = $result['3ds_url'];
            $this->tpayService->addCommentToHistory($orderId, '3DS Transaction link '.$url3ds);
            $this->addToPaymentData($orderId, 'transaction_url', $url3ds);

            return $url3ds;
        }

        if (!isset($result['status']) || 'correct' !== $result['status']) {
            return $this->trySaleAgain($orderId, $storeId);
        }

        $redirect = $this->confirmCardPayment($orderId, $result, 'Successful payment by card');

        if ($saveCard && 'magento2basic/tpay/success' === $redirect && isset($result['cli_auth'], $result['card']) && '' !== (string) $result['cli_auth'] && !$this->isTestModeOnProduction($result) && !$this->tpay->isCustomerGuest($orderId)) {
            $this->tokensService
                ->setCustomerToken(
                    $this->tpay->getCustomerId($orderId),
                    $result['cli_auth'],
                    $result['card'],
                    $additionalPaymentInformation['card_vendor'] ?? ''
                );
        }

        return $redirect;
    }

    private function createNewCardPayment(array $additionalPaymentInformation): array
    {
        $cardData = str_replace(' ', '+', $additionalPaymentInformation[TpayInterface::CARDDATA]);

        return $this->registerSale(
            $this->tpayPaymentConfig['name'],
            $this->tpayPaymentConfig['email'],
            $this->tpayPaymentConfig['description'],
            $cardData
        );
    }

    private function confirmCardPayment(string $orderId, array $result, string $comment): string
    {
        if ($this->isTestModeOnProduction($result)) {
            $this->tpayService->addCommentToHistory(
                $orderId,
                __('Received test mode payment confirmation notification. No funds have been collected form customer.')
            );

            return 'magento2basic/tpay/error';
        }

        try {
            $order = $this->tpayService->getOrderById($orderId);
            $this->tpayService->confirmPayment($order, (float) $result['amount'], (string) $result['sale_auth'], $result);
            $this->tpayService->addCommentToHistory($orderId, $comment);
        } catch (Exception $e) {
            return $this->awaitNotification($orderId, $e);
        }

        return 'magento2basic/tpay/success';
    }

    private function isTestModeOnProduction(array $result): bool
    {
        return 1 === (int) ($result['test_mode'] ?? 0) && !$this->tpayConfig->useSandboxMode($this->storeId);
    }

    private function awaitNotification(string $orderId, Exception $e): string
    {
        try {
            $this->tpayService->addCommentToHistory(
                $orderId,
                'Card payment sent to Tpay, but its result could not be confirmed ('.$e->getMessage().'). '
                .'The order stays pending payment until the Tpay card notification. Do not ask the customer to pay again.'
            );
        } catch (Exception $commentException) {
        }

        return 'magento2basic/tpay/success';
    }

    private function chargeMayHaveReachedTpay(): bool
    {
        return $this->chargeRequestSent;
    }

    private function configureForStore(?int $storeId): void
    {
        $this->storeId = $storeId;

        if (null === $storeId) {
            return;
        }

        $this->cardApiKey = $this->tpayConfig->getCardApiKey($storeId);
        $this->cardApiPass = $this->tpayConfig->getCardApiPassword($storeId);
        $this->cardVerificationCode = $this->tpayConfig->getVerificationCode($storeId);
        $this->cardKeyRSA = $this->tpayConfig->getRSAKey($storeId);
        $this->cardHashAlg = $this->tpayConfig->getHashType($storeId) ?: 'sha1';
        $this->cardsApiURL = $this->tpayConfig->useSandboxMode($storeId)
            ? 'https://secure.sandbox.tpay.com/api/cards/'
            : 'https://secure.tpay.com/api/cards/';
    }

    private function wasNotDelivered(): bool
    {
        $errorNumber = $this->curl instanceof Curl ? (int) $this->curl->getCurlLastErrorNo() : 0;

        return in_array($errorNumber, [1, 3, 5, 6, 7, 35, 60], true);
    }
}
