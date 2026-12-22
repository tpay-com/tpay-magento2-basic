<?php

namespace Tpay\Magento2\Controller\Tpay;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Throwable;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Model\ApiFacade\Transaction\TransactionApiFacade;
use Tpay\Magento2\Model\ApiFacade\Transaction\TransactionOriginApi;
use Tpay\Magento2\Provider\ConfigurationProvider;
use Tpay\Magento2\Service\RedirectHandler;
use Tpay\Magento2\Service\TpayAliasServiceInterface;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Validator\AdditionalPaymentInfoValidator;
use Tpay\Magento2\Validator\OrderPaymentState;

class Create implements ActionInterface
{
    /** @var TpayService */
    protected $tpayService;

    /** @var Session */
    protected $checkoutSession;

    /** @var TpayInterface */
    private $tpay;

    /** @var TpayConfigInterface */
    private $tpayConfig;

    /** @var TransactionApiFacade */
    private $transaction;

    /** @var RedirectHandler */
    private $redirectFactory;

    /** @var AdditionalPaymentInfoValidator */
    private $additionalPaymentInfoValidator;

    /** @var \Magento\Customer\Model\Session */
    private $customerSession;

    /** @var TpayAliasServiceInterface */
    private $aliasService;

    /** @var OrderPaymentState */
    private $orderPaymentState;

    /** @var ConfigurationProvider */
    private $configurationProvider;

    public function __construct(
        TpayInterface $tpayModel,
        TpayConfigInterface $tpayConfig,
        TpayService $tpayService,
        Session $checkoutSession,
        TransactionApiFacade $transactionApiFacade,
        RedirectHandler $redirectFactory,
        AdditionalPaymentInfoValidator $additionalPaymentInfoValidator,
        \Magento\Customer\Model\Session $customerSession,
        TpayAliasServiceInterface $aliasService,
        OrderPaymentState $orderPaymentState,
        ConfigurationProvider $configurationProvider
    ) {
        $this->orderPaymentState = $orderPaymentState;
        $this->configurationProvider = $configurationProvider;
        $this->tpay = $tpayModel;
        $this->tpayConfig = $tpayConfig;
        $this->tpayService = $tpayService;
        $this->checkoutSession = $checkoutSession;
        $this->transaction = $transactionApiFacade;
        $this->redirectFactory = $redirectFactory;
        $this->additionalPaymentInfoValidator = $additionalPaymentInfoValidator;
        $this->customerSession = $customerSession;
        $this->aliasService = $aliasService;
    }

    public function execute(): ResultInterface
    {
        $orderId = $this->checkoutSession->getLastRealOrderId();

        if ($orderId) {
            $order = $this->tpayService->getOrderById($orderId);

            if (!$this->orderPaymentState->canStartPayment($order)) {
                return $this->orderPaymentState->isPaid($order)
                    ? $this->redirectFactory->redirectSuccess()
                    : $this->redirectFactory->redirectError();
            }

            try {
                return $this->tpayService->withOrderLock($orderId, function (?Order $freshOrder) use ($orderId): ResultInterface {
                    return $this->createTransaction($orderId, $freshOrder);
                });
            } catch (LocalizedException $e) {
                return $this->redirectFactory->redirectError();
            } catch (Throwable $e) {
                $this->addFailureComment((string) $orderId, $e);

                return $this->redirectFactory->redirectError();
            }
        }

        return $this->redirectFactory->redirectError();
    }

    private function addFailureComment(string $orderId, Throwable $e): void
    {
        try {
            $this->tpayService->addCommentToHistory($orderId, 'Tpay transaction could not be created: '.$e->getMessage());
        } catch (Throwable $commentException) {
        }
    }

    private function createTransaction(string $orderId, ?Order $order): ResultInterface
    {
        if (null === $order || !$this->orderPaymentState->canStartPayment($order)) {
            return null !== $order && $this->orderPaymentState->isPaid($order)
                ? $this->redirectFactory->redirectSuccess()
                : $this->redirectFactory->redirectError();
        }

        $payment = $order->getPayment();
        $paymentData = $payment->getData();

        if ($this->orderPaymentState->hasTransaction($order)) {
            $existingUrl = (string) ($paymentData['additional_information']['transaction_url'] ?? '');

            return '' !== $existingUrl
                ? $this->redirectFactory->redirectTransaction($existingUrl)
                : $this->redirectFactory->redirectSuccess();
        }

        $additionalPaymentInformation = $paymentData['additional_information'];

        if (empty($additionalPaymentInformation[TpayInterface::TERMS_ACCEPT])) {
            return $this->redirectFactory->redirectError();
        }

        $transaction = $this->prepareTransaction($orderId, $additionalPaymentInformation);

        if (!isset($transaction['title'])) {
            return $this->redirectFactory->redirectError();
        }

        $transactionUrl = $transaction['transactionPaymentUrl'] ?? '';

        if (true === $this->tpayConfig->redirectToChannel()) {
            $transactionUrl = str_replace('gtitle', 'title', $transactionUrl);
        }

        $values = ['transaction_url' => $transactionUrl];

        if (isset($transaction['transactionId'])) {
            $values['transaction_id'] = $transaction['transactionId'];
        }

        if (!$this->tpayService->savePaymentAdditionalInformation($orderId, $values, 'transaction_id')) {
            return $this->redirectFactory->redirectSuccess();
        }

        $this->tpayService->addCommentToHistory($orderId, 'Transaction title '.$transaction['title']);

        if (!empty($transactionUrl)) {
            $this->tpayService->addCommentToHistory($orderId, 'Transaction link '.$transactionUrl);

            return $this->redirectFactory->redirectTransaction($transactionUrl);
        }

        return $this->redirectFactory->redirectSuccess();
    }

    private function prepareTransaction($orderId, array $additionalPaymentInformation)
    {
        $data = $this->tpay->getTpayFormData($orderId);

        if ($this->additionalPaymentInfoValidator->validateBlikIfPresent($additionalPaymentInformation)) {
            $data['group'] = TransactionOriginApi::BLIK_CHANNEL;
            $data['channel'] = null;
            $this->handleBlikData($data, $additionalPaymentInformation['blik_code'] ?? '', $additionalPaymentInformation['blik_alias'] ?? false);
        } else {
            $data['group'] = (int) ($additionalPaymentInformation['group'] ?? null);
            $data['channel'] = (int) ($additionalPaymentInformation['channel'] ?? null);

            if ($this->tpayConfig->redirectToChannel()) {
                $data['direct'] = 1;
            }
        }

        $data = $this->transaction->originApiFieldCorrect($data);
        $data = $this->transaction->translateGroupToChannel($data, $this->tpayConfig->redirectToChannel());

        if (isset($data['channel']) && $data['channel']) {
            return $this->transaction->createWithInstantRedirection($data);
        }

        return $this->transaction->create($data);
    }

    private function handleBlikData(array &$data, string $blikCode, bool $blikAlias)
    {
        if ($this->transaction->isOpenApiUse() && $this->tpay->checkBlikLevel0Settings()) {
            if ($blikCode) {
                $data['blikPaymentData']['blikToken'] = $blikCode;
            }

            $customerId = $this->customerSession->getCustomerId();

            if ($customerId) {
                $alias = $blikAlias
                    ? $this->aliasService->getCustomerAlias($customerId)
                    : $this->buildBlikAlias($customerId);

                $data['blikPaymentData']['aliases'] = [
                    'type' => 'UID',
                    'value' => $alias,
                    'label' => 'tpay-magento2',
                ];
            }
        }

        if (!$this->transaction->isOpenApiUse()) {
            unset($data['channel']);
            unset($data['currency']);
            unset($data['language']);
        }
    }

    private function buildBlikAlias(string $customerId): string
    {
        return sprintf('%s-%s', $this->configurationProvider->generateRandomString(10), $customerId);
    }
}
