<?php

namespace Tpay\Magento2\Cron;

use DateInterval;
use DateTime;
use DateTimeZone;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderRepository;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\TpayService;

class CancelOverdue
{
    public const XML_CONFIG_PATH_ENABLE = 'payment/tpaycom_magento2basic/cancel/active';
    public const XML_CONFIG_PATH_DAYS = 'payment/tpaycom_magento2basic/cancel/days';
    private const BATCH_SIZE = 100;

    /** @var CollectionFactory */
    private $collectionFactory;

    /** @var StoreManagerInterface */
    private $storeManager;

    /** @var ScopeConfigInterface */
    private $config;

    /** @var OrderRepository */
    private $orderRepository;

    /** @var LoggerInterface */
    private $logger;

    /** @var TpayService */
    private $tpayService;

    public function __construct(
        CollectionFactory $collectionFactory,
        StoreManagerInterface $storeManager,
        ScopeConfigInterface $config,
        OrderRepository $orderRepository,
        LoggerInterface $logger,
        TpayService $tpayService
    ) {
        $this->logger = $logger;
        $this->orderRepository = $orderRepository;
        $this->config = $config;
        $this->storeManager = $storeManager;
        $this->collectionFactory = $collectionFactory;
        $this->tpayService = $tpayService;
    }

    public function execute()
    {
        foreach ($this->storeManager->getStores() as $store) {
            if (!$this->config->isSetFlag(self::XML_CONFIG_PATH_ENABLE, ScopeInterface::SCOPE_STORE, $store->getId())) {
                continue;
            }

            $days = (int) $this->config->getValue(self::XML_CONFIG_PATH_DAYS, ScopeInterface::SCOPE_STORE, $store->getId());
            if ($days <= 0) {
                continue;
            }

            $date = new DateTime('now', new DateTimeZone('UTC'));
            $date->sub(new DateInterval('P'.$days.'D'));
            $toDate = $date->format('Y-m-d H:i:s');
            $date->sub(new DateInterval('P1D'));
            $fromDate = $date->format('Y-m-d 00:00:00');

            $collection = $this->collectionFactory->create();
            $collection->addFieldToFilter('created_at', ['from' => $fromDate, 'to' => $toDate]);
            $collection->addFieldToFilter('store_id', ['eq' => $store->getId()]);
            $collection->addFieldToFilter('state', ['eq' => Order::STATE_PENDING_PAYMENT]);
            $collection->setOrder('entity_id', 'ASC');
            $collection->setPageSize(self::BATCH_SIZE);
            $collection->setCurPage(1);

            $select = $collection->getSelect();
            $connection = $select->getConnection();
            $methodsCondition = $connection->quoteInto('payment.method IN (?)', [TpayInterface::CODE, PaymentMethod::CARDS_CODE])
                .' OR '.$connection->quoteInto('payment.method LIKE ?', 'generic-%');

            $select->join(
                ['payment' => $collection->getTable('sales_order_payment')],
                'main_table.entity_id = payment.parent_id',
                ['method']
            )
                ->where($methodsCondition);

            /** @var list<Order> $items */
            $items = $collection->getItems();

            foreach ($items as $item) {
                try {
                    $this->tpayService->withOrderLock((string) $item->getIncrementId(), function (?Order $freshOrder) {
                        if (
                            null === $freshOrder
                            || Order::STATE_PENDING_PAYMENT !== $freshOrder->getState()
                            || !$freshOrder->canCancel()
                        ) {
                            return;
                        }
                        $freshPayment = $freshOrder->getPayment();
                        if (null !== $freshPayment) {
                            $freshPayment->unsAdditionalInformation(TpayInterface::BLIK_CODE);
                        }
                        $this->logger->info('Canceling order payment due to lack of payment', ['orderId' => $freshOrder->getId(), 'incrementId' => $freshOrder->getIncrementId()]);
                        $freshOrder->cancel();
                        $freshOrder->addCommentToStatusHistory(__('Cancelled automatically due to lack of payment'));
                        $this->orderRepository->save($freshOrder);
                    });
                } catch (Throwable $e) {
                    $this->logger->error('Unable to cancel overdue order', [
                        'incrementId' => $item->getIncrementId(),
                        'storeId' => $store->getId(),
                        'reason' => $e->getMessage(),
                    ]);
                }
            }
        }
    }
}
