<?php

namespace Tpay\Magento2\Model\ApiFacade\CardTransaction;

use Exception;
use Psr\Log\LoggerInterface;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Service\CardDataStore;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Service\TpayTokensService;
use Tpay\OpenApi\Api\TpayApi;
use Tpay\OpenApi\Api\TpayApiFactory;
use Tpay\OpenApi\Http\CurlClient;
use Tpay\OpenApi\Http\Transport;

class CardOpen
{
    private const PAYER_MIN_LENGTHS = [
        'phone' => 3,
        'address' => 3,
        'code' => 3,
        'city' => 3,
    ];

    /** @var TpayInterface */
    private $tpay;

    /** @var TpayTokensService */
    private $tokensService;

    /** @var TpayService */
    private $tpayService;

    /** @var TpayApi */
    private $tpayApi;

    /** @var TpayApiFactory */
    private $apiFactory;

    /** @var TpayConfigInterface */
    private $tpayConfig;

    private $tpayPaymentConfig;

    /** @var CardDataStore */
    private $cardDataStore;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        TpayInterface $tpay,
        TpayConfigInterface $tpayConfig,
        TpayTokensService $tokensService,
        TpayService $tpayService,
        TpayApiFactory $apiFactory,
        CardDataStore $cardDataStore,
        LoggerInterface $logger
    ) {
        $this->tpay = $tpay;
        $this->logger = $logger;
        $this->cardDataStore = $cardDataStore;
        $this->tpayConfig = $tpayConfig;
        $this->tokensService = $tokensService;
        $this->tpayService = $tpayService;
        $this->apiFactory = $apiFactory;
        $this->tpayApi = $this->buildTpayApi(null);
    }

    public function makeFullCardTransactionProcess(string $orderId, ?array $customerToken = null): string
    {
        $orderStoreId = $this->orderStoreId($orderId);
        $this->tpayApi = $this->buildTpayApi($orderStoreId);

        $additionalPaymentInformation = $this->getAdditionalData($orderId);

        if (!$this->isSavedCardPayment($additionalPaymentInformation, $orderStoreId) && '' === $additionalPaymentInformation[TpayInterface::CARDDATA]) {
            $this->logger->warning('Tpay card payment not started: no card data for the order (already used or never received)', ['order' => $orderId]);

            return 'magento2basic/tpay/error';
        }

        $transaction = $this->makeCardTransaction($orderId);

        return $this->payTransaction($orderId, $additionalPaymentInformation, $transaction['transactionId'] ?? null, $customerToken);
    }

    public function getAdditionalData(string $orderId): array
    {
        $payment = $this->tpayService->getPayment($orderId);
        $paymentData = $payment->getData();
        $additionalPaymentInformation = $paymentData['additional_information'];

        $additionalPaymentInformation[TpayInterface::CARDDATA] = $this->cardDataStore->consume($orderId, $additionalPaymentInformation);
        $this->cardDataStore->purgeOrderPayment($orderId);

        $this->tpayService->setOrderStatePendingPayment($orderId, false);

        return $additionalPaymentInformation;
    }

    public function makeCardTransaction(string $orderId): array
    {
        $this->tpayPaymentConfig = $this->tpay->getTpayFormData($orderId);

        return $this->createTransaction();
    }

    public function createTransaction(): array
    {
        $description = $this->tpayPaymentConfig['description'] ?? null;

        try {
            $transaction = $this->tpayApi->transactions()->createTransaction($this->handleDataStructure());
        } catch (Exception $e) {
            $this->logger->error('Tpay card transaction not created: '.$e->getMessage(), ['description' => $description, 'exception' => $e]);

            return [];
        }

        if (empty($transaction['transactionId'])) {
            $this->logger->error('Tpay card transaction not created', ['description' => $description] + $this->responseSummary($transaction));
        }

        return $transaction;
    }

    public function payTransaction(string $orderId, array $additionalPaymentInformation, ?string $transactionId = null, ?array $customerToken = null): string
    {
        $orderStoreId = $this->orderStoreId($orderId);
        $this->tpayApi = $this->buildTpayApi($orderStoreId);

        $additionalPaymentInformation[TpayInterface::CARDDATA] = $this->cardDataStore->consume($orderId, $additionalPaymentInformation);
        $this->cardDataStore->purgeOrderPayment($orderId);

        if ($transactionId) {
            $this->addToPaymentData($orderId, 'transaction_id', $transactionId);
        }

        if (null === $this->tpayPaymentConfig) {
            $this->tpayPaymentConfig = $this->tpay->getTpayFormData($orderId);
        }

        if ($this->isSavedCardPayment($additionalPaymentInformation, $orderStoreId)) {
            $cardId = (int) $additionalPaymentInformation['card_id'];

            return $this->processSavedCardPayment($orderId, $cardId, $transactionId, $customerToken);
        }

        return $this->processNewCardPayment($orderId, $additionalPaymentInformation, $transactionId, $orderStoreId);
    }

    private function processSavedCardPayment(string $orderId, int $cardId, ?string $transactionId = null, ?array $customerToken = null): string
    {
        if (!$transactionId) {
            $this->logger->error('Tpay saved card payment not started: no transaction', ['order' => $orderId]);

            return 'magento2basic/tpay/error';
        }

        $customerToken = $customerToken ? $customerToken : $this->tokensService->getTokenById($cardId, $this->tpay->getCustomerId($orderId));

        if ($customerToken) {
            try {
                $request = [
                    'groupId' => 103,
                    'cardPaymentData' => [
                        'token' => $customerToken['cli_auth'],
                    ],
                    'method' => 'sale',
                ];

                $result = $this->tpayApi->transactions()->createPaymentByTransactionId($request, $transactionId);

                if ('success' === ($result['result'] ?? null) && isset($result['payments']['status']) && 'correct' === $result['payments']['status']) {
                    $order = $this->tpayService->getOrderById($orderId);
                    $this->tpayService->confirmPayment($order, $result['amount'], (string) ($result['title'] ?? $result['transactionId']), $this->handleValidParams($result));
                    $this->tpayService->addCommentToHistory($orderId, 'Successful payment by saved card');

                    return 'magento2basic/tpay/success';
                }

                $this->logger->error('Tpay saved card payment failed', ['order' => $orderId, 'transactionId' => $transactionId] + $this->responseSummary($result));
                $paymentResult = $result['payments'] ?? [];

                if (isset($paymentResult['status']) && 'declined' === $paymentResult['status']) {
                    $this->tpayService->addCommentToHistory($orderId, 'Failed to pay by saved card, Elavon rejection code: '.($paymentResult['reason'] ?? ''));
                } else {
                    $this->tpayService->addCommentToHistory($orderId, 'Failed to pay by saved card, error: '.($paymentResult['err_desc'] ?? ''));
                }
            } catch (Exception $e) {
                $this->logger->error('Tpay saved card payment failed: '.$e->getMessage(), ['order' => $orderId, 'transactionId' => $transactionId, 'exception' => $e]);

                return 'magento2basic/tpay/error';
            }
        } else {
            $this->tpayService->addCommentToHistory($orderId, 'Attempt of payment by not owned card has been blocked!');
        }

        return 'magento2basic/tpay/error';
    }

    private function isSavedCardPayment(array $additionalPaymentInformation, ?int $storeId = null): bool
    {
        return isset($additionalPaymentInformation['card_id']) && false !== $additionalPaymentInformation['card_id'] && $this->tpayConfig->getCardSaveEnabled($storeId);
    }

    private function addToPaymentData(string $orderId, string $key, $value)
    {
        $payment = $this->tpayService->getPayment($orderId);
        $paymentData = $payment->getData();
        $paymentData['additional_information'][$key] = $value;
        $payment->setData($paymentData);
        $this->tpayService->saveOrderPayment($payment);
    }

    private function processNewCardPayment(string $orderId, array $additionalPaymentInformation, ?string $transactionId = null, ?int $storeId = null): string
    {
        if (!$transactionId || '' === $additionalPaymentInformation[TpayInterface::CARDDATA]) {
            $this->logger->error(
                'Tpay card payment not started: '.($transactionId ? 'no card data for the order' : 'no transaction'),
                ['order' => $orderId, 'transactionId' => $transactionId]
            );

            return 'magento2basic/tpay/error';
        }

        $saveCard = isset($additionalPaymentInformation['card_save']) && $this->tpayConfig->getCardSaveEnabled($storeId) ? (bool) $additionalPaymentInformation['card_save'] : false;

        try {
            $request = [
                'groupId' => 103,
                'cardPaymentData' => [
                    'card' => $additionalPaymentInformation[TpayInterface::CARDDATA],
                    'save' => $saveCard,
                ],
                'method' => 'pay_by_link',
            ];
            $result = $this->tpayApi->transactions()->createPaymentByTransactionId($request, $transactionId);
        } catch (Exception $e) {
            $this->logger->error('Tpay card payment failed: '.$e->getMessage(), ['order' => $orderId, 'transactionId' => $transactionId, 'exception' => $e]);

            return 'magento2basic/tpay/error';
        }

        $paymentStatus = is_array($result['payments'] ?? null) ? ($result['payments']['status'] ?? null) : null;

        if ('success' === ($result['result'] ?? null) && 'correct' === $paymentStatus) {
            try {
                if (!isset($result['amount'])) {
                    throw new Exception('no amount in the response');
                }
                $order = $this->tpayService->getOrderById($orderId);
                $this->tpayService->confirmPayment($order, (float) $result['amount'], (string) ($result['title'] ?? $result['transactionId'] ?? $transactionId), $this->handleValidParams($result));
                $this->tpayService->addCommentToHistory($orderId, 'Successful payment by card');
            } catch (Exception $e) {
                $this->logger->error('Tpay card payment charged, but not confirmed in the order (the Tpay notification confirms it): '.$e->getMessage(), ['order' => $orderId, 'transactionId' => $transactionId, 'exception' => $e]);
            }
            $this->saveCard($orderId, $saveCard, $additionalPaymentInformation);

            return 'magento2basic/tpay/success';
        }

        if (isset($result['transactionPaymentUrl']) && 'pending' === $paymentStatus) {
            $url3ds = $result['transactionPaymentUrl'];
            $this->tpayService->addCommentToHistory($orderId, '3DS Transaction link '.$url3ds);
            $this->addToPaymentData($orderId, 'transaction_url', $url3ds);
            $this->saveCard($orderId, $saveCard, $additionalPaymentInformation);

            return $url3ds;
        }

        $this->logger->error('Tpay card payment failed', ['order' => $orderId, 'transactionId' => $transactionId] + $this->responseSummary($result));

        return 'magento2basic/tpay/error';
    }

    private function responseSummary($response): array
    {
        if (!is_array($response)) {
            return ['response' => is_scalar($response) ? $response : gettype($response)];
        }

        $payments = is_array($response['payments'] ?? null) ? $response['payments'] : [];

        return array_filter([
            'result' => $response['result'] ?? null,
            'requestId' => $response['requestId'] ?? null,
            'errors' => $response['errors'] ?? null,
            'paymentStatus' => $payments['status'] ?? null,
            'reason' => $payments['reason'] ?? null,
            'err_desc' => $payments['err_desc'] ?? null,
        ], static function ($value) {
            return null !== $value;
        });
    }

    private function saveCard(string $orderId, bool $saveCard, array $additionalPaymentInformation)
    {
        if ($saveCard && !$this->tpay->isCustomerGuest($orderId)) {
            $this->tokensService->setCustomerToken(
                $this->tpay->getCustomerId($orderId),
                null,
                $additionalPaymentInformation[TpayInterface::SHORT_CODE],
                $additionalPaymentInformation[TpayInterface::CARD_VENDOR],
                $this->tpayPaymentConfig['crc']
            );
        }
    }

    private function handleDataStructure(): array
    {
        $data = [
            'amount' => (float) $this->tpayPaymentConfig['amount'],
            'description' => $this->tpayPaymentConfig['description'],
            'hiddenDescription' => $this->tpayPaymentConfig['crc'],
            'payer' => [
                'email' => $this->tpayPaymentConfig['email'],
                'name' => $this->tpayPaymentConfig['name'],
                'phone' => $this->tpayPaymentConfig['phone'],
                'address' => $this->tpayPaymentConfig['address'],
                'code' => $this->tpayPaymentConfig['zip'],
                'city' => $this->tpayPaymentConfig['city'],
                'country' => $this->tpayPaymentConfig['country'],
                'ip' => $this->tpayPaymentConfig['ip'],
                'userAgent' => substr((string) $this->tpayPaymentConfig['userAgent'], 0, 255),
            ],
            'lang' => 'pl',
            'pay' => [
                'groupId' => 103,
            ],
            'callbacks' => [
                'notification' => [
                    'url' => $this->tpayPaymentConfig['result_url'],
                ],
                'payerUrls' => [
                    'success' => $this->tpayPaymentConfig['return_url'],
                    'error' => $this->tpayPaymentConfig['return_error_url'],
                ],
            ],
        ];

        $ip = $data['payer']['ip'];

        if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            unset($data['payer']['ip']);
        }

        if ('' === $data['payer']['userAgent']) {
            unset($data['payer']['userAgent']);
        }

        foreach (self::PAYER_MIN_LENGTHS as $fieldName => $minLength) {
            if (isset($data['payer'][$fieldName]) && strlen((string) $data['payer'][$fieldName]) < $minLength) {
                unset($data['payer'][$fieldName]);
            }
        }

        return $data;
    }

    private function orderStoreId(string $orderId): ?int
    {
        $storeId = $this->tpayService->getOrderById($orderId)->getStoreId();

        return null !== $storeId ? (int) $storeId : null;
    }

    private function buildTpayApi(?int $storeId): TpayApi
    {
        return $this->apiFactory->create([
            'clientId' => $this->tpayConfig->getOpenApiClientId($storeId),
            'clientSecret' => $this->tpayConfig->getOpenApiPassword($storeId),
            'productionMode' => !$this->tpayConfig->useSandboxMode($storeId),
            'clientName' => $this->tpayConfig->buildMagentoInfo(),
            'transport' => new Transport(new CurlClient()),
        ]);
    }

    private function handleValidParams(array $response): array
    {
        $response['status'] = $response['payments']['status'];
        $response['sale_auth'] = $response['transactionId'];

        return $response;
    }
}
