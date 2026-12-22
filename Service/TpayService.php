<?php

declare(strict_types=1);

namespace Tpay\Magento2\Service;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\Service\InvoiceService;
use Psr\Log\LoggerInterface;
use Throwable;
use Tpay\Magento2\Helper\OrderResolver;
use Tpay\Magento2\Model\TpayPayment;
use Tpay\Magento2\Validator\OrderPaymentState;

class TpayService
{
    private const ORDER_LOCK_TIMEOUT = 30;

    /** @var OrderRepositoryInterface */
    protected $orderRepository;

    /** @var OrderPaymentRepositoryInterface */
    protected $orderPaymentRepository;

    /** @var InvoiceService */
    protected $invoiceService;

    /** @var OrderResolver */
    private $orderResolver;

    /** @var LockManagerInterface */
    private $lockManager;

    /** @var SearchCriteriaBuilder */
    private $searchCriteriaBuilder;

    /** @var OrderStatusHistoryRepositoryInterface */
    private $historyRepository;

    /** @var LoggerInterface */
    private $logger;

    /** @var OrderPaymentState */
    private $orderPaymentState;

    /** @var array<string, true> order locks held by this request (withLockedOrder() is re-entrant) */
    private $heldOrderLocks = [];

    public function __construct(
        OrderRepositoryInterface $orderRepository,
        OrderPaymentRepositoryInterface $orderPaymentRepository,
        InvoiceService $invoiceService,
        OrderResolver $orderResolver,
        OrderPaymentState $orderPaymentState,
        LockManagerInterface $lockManager,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        OrderStatusHistoryRepositoryInterface $historyRepository,
        LoggerInterface $logger
    ) {
        $this->orderPaymentState = $orderPaymentState;
        $this->orderRepository = $orderRepository;
        $this->orderPaymentRepository = $orderPaymentRepository;
        $this->invoiceService = $invoiceService;
        $this->orderResolver = $orderResolver;
        $this->lockManager = $lockManager;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->historyRepository = $historyRepository;
        $this->logger = $logger;
    }

    /** @throws LocalizedException when the order is not a fresh, unpaid Tpay order */
    public function setOrderStatePendingPayment(string $orderId, bool $sendEmail): OrderInterface
    {
        $order = $this->orderResolver->getOrderByIncrementId($orderId);

        if (!$this->orderPaymentState->canStartPayment($order)) {
            throw new LocalizedException(__('Payment cannot be started for order %1.', $orderId));
        }

        $freshOrder = $this->withLockedOrder((int) $order->getEntityId(), function (?Order $freshOrder) use ($sendEmail): ?Order {
            if (null === $freshOrder || !$this->orderPaymentState->canStartPayment($freshOrder)) {
                return null;
            }

            $freshOrder
                ->setTotalDue($freshOrder->getGrandTotal())
                ->setTotalPaid(0.00)
                ->setBaseTotalPaid(0.00)
                ->setBaseTotalDue($freshOrder->getBaseGrandTotal())
                ->setState(Order::STATE_PENDING_PAYMENT)
                ->addStatusToHistory(TpayPayment::ORDER_STATUS_PENDING);

            $freshOrder->setSendEmail($sendEmail);
            $this->orderRepository->save($freshOrder);

            return $freshOrder;
        });

        if (null === $freshOrder) {
            throw new LocalizedException(__('Payment cannot be started for order %1.', $orderId));
        }

        return $freshOrder;
    }

    public function addCommentToHistory($orderId, $comment)
    {
        /** @var Order $order */
        $order = $this->orderResolver->getOrderByIncrementId($orderId);
        $history = $order->addCommentToStatusHistory($comment, false, false);
        $history->setIsCustomerNotified(false);
        $history->setParentId($order->getEntityId());
        $this->historyRepository->save($history);
    }

    /**
     * @param array<string, mixed> $values
     * @param null|string          $onlyIfEmptyKey store only when this key of the fresh payment is still empty
     *
     * @return bool false when nothing was stored (order paid / cancelled / not Tpay, or the key was already set)
     */
    public function savePaymentAdditionalInformation(string $orderId, array $values, ?string $onlyIfEmptyKey = null): bool
    {
        $order = $this->orderResolver->getOrderByIncrementId($orderId);

        $saved = $this->withLockedOrder((int) $order->getEntityId(), function (?Order $freshOrder) use ($values, $onlyIfEmptyKey): bool {
            $freshPayment = null === $freshOrder ? null : $freshOrder->getPayment();

            if (null === $freshOrder || null === $freshPayment || !$this->orderPaymentState->canStartPayment($freshOrder)) {
                return false;
            }

            if (null !== $onlyIfEmptyKey && !empty($freshPayment->getAdditionalInformation($onlyIfEmptyKey))) {
                return false;
            }

            foreach ($values as $key => $value) {
                $freshPayment->setAdditionalInformation($key, $value);
            }
            $this->orderPaymentRepository->save($freshPayment);

            return true;
        });

        $payment = $order->getPayment();

        if ($saved && null !== $payment) {
            foreach ($values as $key => $value) {
                $payment->setAdditionalInformation($key, $value);
            }
        }

        return $saved;
    }

    public function getPayment(string $orderId): OrderPaymentInterface
    {
        /** @var Order $order */
        $order = $this->orderResolver->getOrderByIncrementId($orderId);

        return $order->getPayment();
    }

    public function getOrderById(string $orderId): OrderInterface
    {
        return $this->orderResolver->getOrderByIncrementId($orderId);
    }

    public function saveOrderPayment(OrderPaymentInterface $payment): OrderPaymentInterface
    {
        return $this->orderPaymentRepository->save($payment);
    }

    public function confirmPayment(OrderInterface $order, float $amount, string $transactionId, array $params): void
    {
        if (!$order->canInvoice()) {
            $this->logNotInvoiceable($order, $amount, $transactionId);

            return;
        }

        $captured = $this->withLockedOrder((int) $order->getEntityId(), function (?Order $freshOrder) use ($amount, $transactionId, $params): bool {
            if (null === $freshOrder || !$freshOrder->canInvoice() || null === $freshOrder->getPayment()) {
                return false;
            }

            $payment = $freshOrder->getPayment();
            $payment->setTransactionId($transactionId);
            $payment->setTransactionAdditionalInfo(Transaction::RAW_DETAILS, $params);
            $payment->registerCaptureNotification($amount);
            $this->orderRepository->save($freshOrder);

            return true;
        });

        if (!$captured) {
            $this->logNotInvoiceable($order, $amount, $transactionId);
        }
    }

    /**
     * Idempotent: a full refund is registered as a credit memo when the order is invoiced, otherwise the order is held
     * for review.
     */
    public function handleChargeback(string $orderId, string $transactionId, ?float $refundedAmount = null): void
    {
        $order = $this->orderResolver->getOrderByIncrementId($orderId);

        $this->withLockedOrder((int) $order->getEntityId(), function (?Order $freshOrder) use ($transactionId, $refundedAmount): void {
            if (null === $freshOrder) {
                return;
            }

            $freshPayment = $freshOrder->getPayment();
            $baseGrandTotal = (float) $freshOrder->getBaseGrandTotal();
            $baseTotalRefunded = (float) $freshOrder->getBaseTotalRefunded();
            $baseTotalInvoiced = (float) $freshOrder->getBaseTotalInvoiced();
            $effectiveRefund = null !== $refundedAmount && $refundedAmount > 0.0 ? $refundedAmount : $baseGrandTotal;

            $markerKey = 'tpay_last_chargeback';
            $markerValue = sprintf('%s:%.2f', $transactionId, $effectiveRefund);
            if (null !== $freshPayment && $markerValue === $freshPayment->getAdditionalInformation($markerKey)) {
                return;
            }

            if ($baseTotalRefunded >= $effectiveRefund - 0.0001 && $baseTotalRefunded > 0.0) {
                if (null !== $freshPayment) {
                    $freshPayment->setAdditionalInformation($markerKey, $markerValue);
                    $this->orderPaymentRepository->save($freshPayment);
                }
                $history = $freshOrder->addCommentToStatusHistory(
                    (string) __('Transaction has been refunded via Tpay Transaction Panel'),
                    false,
                    false
                );
                $history->setIsCustomerNotified(false);
                $history->setParentId($freshOrder->getEntityId());
                $this->historyRepository->save($history);

                return;
            }

            $isFullRefund = abs($baseGrandTotal - $effectiveRefund) < 0.0001 || $effectiveRefund >= $baseGrandTotal;
            if (
                $isFullRefund
                && $baseTotalInvoiced > 0.0
                && $baseTotalRefunded < 0.0001
                && null !== $freshPayment
                && method_exists($freshPayment, 'registerRefundNotification')
            ) {
                try {
                    $freshPayment->setAdditionalInformation($markerKey, $markerValue);
                    $freshPayment->setParentTransactionId($transactionId);
                    $freshPayment->registerRefundNotification($baseGrandTotal);
                    if (Order::STATE_CLOSED === $freshOrder->getState() || (float) $freshOrder->getBaseTotalRefunded() >= $baseGrandTotal - 0.0001) {
                        $freshOrder->addCommentToStatusHistory(
                            (string) __('Transaction has been refunded via Tpay Transaction Panel'),
                            false,
                            false
                        );
                        $this->orderRepository->save($freshOrder);

                        return;
                    }
                } catch (Throwable $e) {
                    $this->logger->warning('Unable to auto-create credit memo for Tpay CHARGEBACK; holding order for review', [
                        'order' => $freshOrder->getIncrementId(),
                        'transaction' => $transactionId,
                        'reason' => $e->getMessage(),
                    ]);

                    // CreditmemoService::refund() rolls back the DB transaction, but RefundOperation has already
                    // updated refund totals on this in-memory order; reload it so they are not persisted below.
                    $freshOrder = $this->loadFreshOrder((int) $freshOrder->getEntityId());
                    if (null === $freshOrder) {
                        return;
                    }
                    $freshPayment = $freshOrder->getPayment();
                }
            }

            if (null !== $freshPayment) {
                $freshPayment->setAdditionalInformation($markerKey, $markerValue);
            }

            $comment = (string) __('Transaction has been refunded via Tpay Transaction Panel');
            if ($freshOrder->canHold()) {
                $freshOrder->hold();
                $comment .= ' - '.(string) __('The order has been holded');
                $freshOrder->addCommentToStatusHistory($comment, $freshOrder->getStatus(), false);
                $this->orderRepository->save($freshOrder);

                return;
            }

            if (null !== $freshPayment) {
                $this->orderPaymentRepository->save($freshPayment);
            }
            $history = $freshOrder->addCommentToStatusHistory($comment, false, false);
            $history->setIsCustomerNotified(false);
            $history->setParentId($freshOrder->getEntityId());
            $this->historyRepository->save($history);
        });
    }

    /**
     * @template T
     *
     * @param callable(null|Order): T $callback receives null when the order does not exist
     *
     * @throws LocalizedException when the lock cannot be acquired in ORDER_LOCK_TIMEOUT seconds
     *
     * @return T
     */
    public function withOrderLock(string $orderId, callable $callback)
    {
        $order = $this->orderResolver->getOrderByIncrementId($orderId);

        return $this->withLockedOrder((int) $order->getEntityId(), $callback);
    }

    /**
     * @template T
     *
     * @param callable(null|Order): T $callback receives null when the order does not exist
     *
     * @throws LocalizedException when the lock cannot be acquired in ORDER_LOCK_TIMEOUT seconds
     *
     * @return T
     */
    private function withLockedOrder(int $entityId, callable $callback)
    {
        $lockName = 'tpay_order_'.$entityId;

        if (isset($this->heldOrderLocks[$lockName])) {
            return $callback($this->loadFreshOrder($entityId));
        }

        if (!$this->lockManager->lock($lockName, self::ORDER_LOCK_TIMEOUT)) {
            throw new LocalizedException(__('Order %1 is being processed, please try again later.', $entityId));
        }

        $this->heldOrderLocks[$lockName] = true;

        try {
            return $callback($this->loadFreshOrder($entityId));
        } finally {
            unset($this->heldOrderLocks[$lockName]);
            $this->lockManager->unlock($lockName);
        }
    }

    private function loadFreshOrder(int $entityId): ?Order
    {
        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilter('entity_id', $entityId)
            ->setPageSize(1)
            ->create();

        foreach ($this->orderRepository->getList($searchCriteria)->getItems() as $order) {
            return $order instanceof Order ? $order : null;
        }

        return null;
    }

    private function logNotInvoiceable(OrderInterface $order, float $amount, string $transactionId): void
    {
        $payment = $order->getPayment();

        if (null !== $payment && $transactionId === (string) $payment->getLastTransId()) {
            return;
        }

        $this->logger->warning('Tpay payment received for an order that cannot be invoiced, verify it and refund if needed', [
            'order' => $order->getIncrementId(),
            'transaction' => $transactionId,
            'amount' => $amount,
        ]);
    }
}
