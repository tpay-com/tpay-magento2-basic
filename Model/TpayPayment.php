<?php

declare(strict_types=1);

namespace Tpay\Magento2\Model;

use Magento\Checkout\Model\Session;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Escaper;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\HTTP\Header;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Locale\Resolver;
use Magento\Framework\UrlInterface;
use Magento\Framework\Validator\Exception;
use Magento\Payment\Gateway\Command\CommandManagerInterface;
use Magento\Payment\Gateway\Command\CommandPoolInterface;
use Magento\Payment\Gateway\Config\ValueHandlerPoolInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectFactory;
use Magento\Payment\Gateway\Validator\ValidatorPoolInterface;
use Magento\Payment\Model\InfoInterface;
use Magento\Payment\Model\Method\Adapter;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Store\Model\StoreManager;
use Psr\Log\LoggerInterface;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Helper\OrderResolver;
use Tpay\Magento2\Model\ApiFacade\Refund\RefundApiFacade;
use Tpay\Magento2\Provider\ConfigurationProvider;
use Tpay\Magento2\Validator\PaymentRedirectToken;
use Tpay\OriginApi\Validators\FieldsValidator;

class TpayPayment extends Adapter implements TpayInterface
{
    use FieldsValidator;

    public const ORDER_STATUS_PENDING = 'pending_payment_tpay';

    protected $code;
    protected $title;
    protected $_isGateway = true;
    protected $_canCapture = false;
    protected $_canCapturePartial = false;
    protected $_canRefund = true;
    protected $_canRefundInvoicePartial = true;
    protected $redirectURL = 'https://secure.tpay.com';

    /** @var float */
    protected $minAmountBlik = 0.01;

    /** @var UrlInterface */
    protected $urlBuilder;

    /** @var Session */
    protected $checkoutSession;

    /** @var CustomerSession */
    protected $customerSession;

    /** @var Escaper */
    protected $escaper;

    /** @var StoreManager */
    protected $storeManager;

    /** @var ConfigurationProvider */
    protected $configurationProvider;

    /** @var PaymentInterface */
    protected $infoInstance;

    /** @var Resolver */
    protected $resolver;

    /** @var LoggerInterface */
    protected $logger;

    /** @var CacheInterface */
    protected $cache;

    /** @var OrderResolver */
    private $orderResolver;

    private $supportedVendors = [
        'visa',
        'jcb',
        'dinersclub',
        'maestro',
        'amex',
        'mastercard',
    ];

    /** @var RefundApiFacade */
    private $refundApiFacade;

    /** @var RemoteAddress */
    private $remoteAddress;

    /** @var Header */
    private $httpHeaders;

    /** @var PaymentRedirectToken */
    private $paymentRedirectToken;

    public function __construct(
        UrlInterface $urlBuilder,
        Session $checkoutSession,
        CustomerSession $customerSession,
        OrderResolver $orderResolver,
        Escaper $escaper,
        StoreManager $storeManager,
        ConfigurationProvider $configurationProvider,
        PaymentInterface $infoInstance,
        Resolver $resolver,
        ManagerInterface $eventManager,
        ValueHandlerPoolInterface $valueHandlerPool,
        PaymentDataObjectFactory $paymentDataObjectFactory,
        string $code,
        string $formBlockType,
        string $infoBlockType,
        CacheInterface $cache,
        RefundApiFacade $refundApiFacade,
        RemoteAddress $remoteAddress,
        Header $httpHeaders,
        PaymentRedirectToken $paymentRedirectToken,
        ?CommandPoolInterface $commandPool = null,
        ?ValidatorPoolInterface $validatorPool = null,
        ?CommandManagerInterface $commandExecutor = null,
        ?LoggerInterface $logger = null
    ) {
        $this->paymentRedirectToken = $paymentRedirectToken;
        $this->urlBuilder = $urlBuilder;
        $this->escaper = $escaper;
        $this->checkoutSession = $checkoutSession;
        $this->customerSession = $customerSession;
        $this->orderResolver = $orderResolver;
        $this->storeManager = $storeManager;
        $this->configurationProvider = $configurationProvider;
        $this->infoInstance = $infoInstance;
        $this->resolver = $resolver;
        $this->cache = $cache;
        $this->refundApiFacade = $refundApiFacade;
        $this->remoteAddress = $remoteAddress;
        $this->httpHeaders = $httpHeaders;

        parent::__construct(
            $eventManager,
            $valueHandlerPool,
            $paymentDataObjectFactory,
            $code,
            $formBlockType,
            $infoBlockType,
            $commandPool,
            $validatorPool,
            $commandExecutor,
            $logger
        );
    }

    public function isActive($storeId = null): bool
    {
        return (bool) $this->configurationProvider->getConfigData('active', $storeId);
    }

    public function getPaymentRedirectUrl(): string
    {
        return $this->urlBuilder->getUrl('magento2basic/tpay/redirect', ['uid' => $this->paymentRedirectToken->issue($this->checkoutSession)]);
    }

    public function setCode(string $code)
    {
        $this->code = $code;
    }

    public function getCode(): string
    {
        if ($this->code) {
            return $this->code;
        }

        return parent::getCode();
    }

    public function getTitle(): string
    {
        if ($this->title) {
            return $this->title;
        }

        return $this->configurationProvider->getTitle() ?? parent::getTitle();
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function checkBlikLevel0Settings(): bool
    {
        return $this->configurationProvider->getBlikLevelZeroStatus() && $this->checkBlikAmount();
    }

    public function getTpayFormData(?string $orderId = null): array
    {
        $order = $this->getOrder($orderId);
        $billingAddress = $order->getBillingAddress();
        $amount = number_format((float) $order->getBaseGrandTotal(), 2, '.', '');
        $crc = base64_encode($orderId);
        $name = join(
            ' ',
            [
                $billingAddress->getData('company'),
                $billingAddress->getData('firstname'),
                $billingAddress->getData('lastname')]
        );
        $phone = $billingAddress->getData('telephone');
        $language = $this->validateCardLanguage($this->resolver->getLocale());

        return [
            'email' => $order->getCustomerEmail(),
            'name' => $name,
            'amount' => $amount,
            'description' => 'Zamówienie '.$orderId,
            'crc' => $crc,
            'address' => $billingAddress->getData('street'),
            'city' => $billingAddress->getData('city'),
            'zip' => $billingAddress->getData('postcode'),
            'country' => $billingAddress->getData('country_id'),
            'tax_id' => $billingAddress->getData('vat_id'),
            'return_error_url' => $this->urlBuilder->getUrl('magento2basic/tpay/error'),
            'result_url' => $this->urlBuilder->getUrl('magento2basic/tpay/notification'),
            'return_url' => $this->urlBuilder->getUrl('magento2basic/tpay/success'),
            'phone' => $phone,
            'online' => $this->configurationProvider->onlyOnlineChannels() ? 1 : 0,
            'module' => 'Magento '.$this->configurationProvider->getMagentoVersion(),
            'currency' => $this->getISOCurrencyCode($order->getBaseCurrencyCode()),
            'language' => $language,
            'ip' => $this->remoteAddress->getRemoteAddress(),
            'userAgent' => $this->httpHeaders->getHttpUserAgent(),
        ];
    }

    public function isAvailable(?CartInterface $quote = null)
    {
        if (!$this->configurationProvider->isTpayActive()) {
            return false;
        }

        $minAmount = $this->configurationProvider->getMinOrderTotal();
        $maxAmount = $this->configurationProvider->getMaxOrderTotal();

        if ($quote && ($quote->getBaseGrandTotal() < $minAmount || ($maxAmount && $quote->getBaseGrandTotal() > $maxAmount))) {
            return false;
        }

        if (!$this->configurationProvider->getMerchantId()) {
            return false;
        }

        return parent::isAvailable($quote);
    }

    public function assignData(DataObject $data)
    {
        $info = $this->getInfoInstance();
        $existingInfo = $info->getAdditionalInformation();
        $rawAdditional = $data->getData('additional_data');
        $incomingData = is_array($rawAdditional) ? $rawAdditional : [];
        $additionalData = array_merge(is_array($existingInfo) ? $existingInfo : [], $incomingData);

        $group = isset($additionalData[static::GROUP]) && is_scalar($additionalData[static::GROUP])
            ? (string) $additionalData[static::GROUP]
            : '';
        $blikCode = isset($additionalData[static::BLIK_CODE]) && is_scalar($additionalData[static::BLIK_CODE])
            ? (string) $additionalData[static::BLIK_CODE]
            : '';
        $blikAlias = !empty($additionalData[static::BLIK_ALIAS]) && 'false' !== $additionalData[static::BLIK_ALIAS];

        $rawChannel = $additionalData[static::CHANNEL] ?? null;
        $channel = (is_scalar($rawChannel) && '' !== (string) $rawChannel && ctype_digit((string) $rawChannel) && (int) $rawChannel > 0)
            ? (int) $rawChannel
            : null;

        $cardData = isset($additionalData[static::CARDDATA]) && is_scalar($additionalData[static::CARDDATA])
            ? (string) $additionalData[static::CARDDATA]
            : '';

        $rawCardId = $additionalData[static::CARD_ID] ?? false;
        $cardId = (false !== $rawCardId && is_scalar($rawCardId) && ctype_digit((string) $rawCardId) && (int) $rawCardId > 0)
            ? (int) $rawCardId
            : false;

        $rawShortCode = isset($additionalData[static::SHORT_CODE]) && is_scalar($additionalData[static::SHORT_CODE])
            ? (string) preg_replace('/^\*+/', '', (string) $additionalData[static::SHORT_CODE])
            : '';
        $shortCode = 1 === preg_match('/^\d{4}$/', $rawShortCode) ? '****'.$rawShortCode : false;

        $info->setAdditionalInformation(static::GROUP, $group);
        $info->setAdditionalInformation(static::BLIK_CODE, $blikCode);
        $info->setAdditionalInformation(static::BLIK_ALIAS, $blikAlias);
        $info->setAdditionalInformation(static::CHANNEL, $channel);
        $info->setAdditionalInformation(static::TERMS_ACCEPT, isset($additionalData[static::TERMS_ACCEPT]) ? (bool) $additionalData[static::TERMS_ACCEPT] : false);
        $info->setAdditionalInformation(static::CARDDATA, $cardData);
        $info->setAdditionalInformation(
            static::CARD_VENDOR,
            isset($additionalData[static::CARD_VENDOR]) && is_string($additionalData[static::CARD_VENDOR]) && in_array($additionalData[static::CARD_VENDOR], $this->supportedVendors, true)
                ? $additionalData[static::CARD_VENDOR]
                : 'undefined'
        );
        $info->setAdditionalInformation(static::CARD_SAVE, isset($additionalData[static::CARD_SAVE]) ? (bool) $additionalData[static::CARD_SAVE] : false);
        $info->setAdditionalInformation(static::CARD_ID, $cardId);
        $info->setAdditionalInformation(static::SHORT_CODE, $shortCode);

        return $this;
    }

    /**
     * @param float $amount
     *
     * @throws \Exception
     *
     * @return $this
     */
    public function refund(InfoInterface $payment, $amount)
    {
        $refundResult = $this->refundApiFacade->makeRefund($payment, (float) $amount);

        $isOpenApiSuccess = is_array($refundResult)
            && 'success' === ($refundResult['result'] ?? null)
            && (!isset($refundResult['status']) || in_array($refundResult['status'], ['correct', 'refund', 'pending', 'paid'], true));
        $isOriginCardSuccess = is_array($refundResult)
            && 1 === (int) ($refundResult['result'] ?? 0)
            && 'correct' === ($refundResult['status'] ?? null);

        if (!$isOpenApiSuccess && !$isOriginCardSuccess) {
            throw new Exception(__('Payment refunding error.'));
        }

        $parentTransactionId = (string) ($payment->getParentTransactionId() ?? '');
        $refundTxnId = uniqid(('' !== $parentTransactionId ? $parentTransactionId.'-' : '').Transaction::TYPE_REFUND.'-');
        if (strlen($refundTxnId) > 100) {
            $refundTxnId = substr($refundTxnId, -100);
        }

        $shouldCloseParent = true;
        if (method_exists($payment, 'getCreditmemo') && null !== $payment->getCreditmemo()) {
            $creditmemo = $payment->getCreditmemo();
            $invoice = $creditmemo->getInvoice();
            if (null !== $invoice) {
                if ($invoice->getIsUsedForRefund()) {
                    $shouldCloseParent = !$invoice->canRefund();
                } else {
                    $totalRefunded = (float) $invoice->getBaseTotalRefunded() + (float) $creditmemo->getBaseGrandTotal();
                    $shouldCloseParent = ((float) $invoice->getBaseGrandTotal() - $totalRefunded) < 0.0001;
                }
            }
        }

        $payment
            ->setTransactionId($refundTxnId)
            ->setParentTransactionId($payment->getParentTransactionId())
            ->setIsTransactionClosed(1)
            ->setShouldCloseParentTransaction((int) $shouldCloseParent);

        return $this;
    }

    /** @return float current cart total */
    public function getCheckoutTotal()
    {
        $amount = (float) $this->getCheckout()->getQuote()->getBaseGrandTotal();

        if (!$amount && $this->getCheckout()->getLastRealOrderId()) {
            $order = $this->getCheckout()->getLastRealOrder();
            $amount = $order->getBaseGrandTotal();
        }

        return $amount;
    }

    public function getCheckoutCustomerId(): ?string
    {
        return $this->customerSession->getCustomerId();
    }

    public function isCustomerLoggedIn(): bool
    {
        return $this->customerSession->isLoggedIn();
    }

    /**
     * @param string $orderId
     *
     * @return string
     */
    public function getCustomerId($orderId)
    {
        $order = $this->getOrder($orderId);

        return $order->getCustomerId();
    }

    /**
     * @param string $orderId
     *
     * @return bool
     */
    public function isCustomerGuest($orderId)
    {
        $order = $this->getOrder($orderId);

        return $order->getCustomerIsGuest();
    }

    public function getISOCurrencyCode($orderCurrency)
    {
        return $this->validateCardCurrency($orderCurrency);
    }

    public function isCartValid(?float $grandTotal = null): bool
    {
        $minAmount = $this->configurationProvider->getMinOrderTotal();
        $maxAmount = $this->configurationProvider->getMaxOrderTotal();

        if ($grandTotal && ($grandTotal < $minAmount || ($maxAmount && $grandTotal > $maxAmount))) {
            return false;
        }

        if (!$this->configurationProvider->getMerchantId()) {
            return false;
        }

        return null !== $grandTotal;
    }

    protected function checkBlikAmount(): bool
    {
        return (bool) ($this->getCheckoutTotal() >= $this->minAmountBlik);
    }

    protected function getCheckout(): Session
    {
        return $this->checkoutSession;
    }

    protected function getOrder(?string $orderId = null): OrderInterface
    {
        if (null === $orderId) {
            return $this->getCheckout()->getLastRealOrder();
        }

        return $this->orderResolver->getOrderByIncrementId($orderId);
    }
}
