<?php

declare(strict_types=1);

namespace Tpay\Magento2\Notification\Strategy;

use InvalidArgumentException;
use RuntimeException;
use Tpay\Magento2\Api\Notification\Strategy\NotificationProcessorInterface;
use Tpay\Magento2\Notification\Validator\BlikAlias;
use Tpay\Magento2\Service\TpayAliasServiceInterface;
use Tpay\OpenApi\Model\Objects\NotificationBody\BlikAliasExpired;
use Tpay\OpenApi\Model\Objects\NotificationBody\BlikAliasRegister;
use Tpay\OpenApi\Model\Objects\NotificationBody\BlikAliasUnregister;
use Tpay\OpenApi\Model\Objects\NotificationBody\BlikAliasUpdated;

class BlikAliasNotificationProcessor implements NotificationProcessorInterface
{
    /** @var TpayAliasServiceInterface */
    protected $aliasService;

    /** @var BlikAlias */
    private $blikAlias;

    public function __construct(TpayAliasServiceInterface $aliasService, BlikAlias $blikAlias)
    {
        $this->blikAlias = $blikAlias;
        $this->aliasService = $aliasService;
    }

    public function process($notification)
    {
        if (
            !$notification instanceof BlikAliasRegister
            && !$notification instanceof BlikAliasUnregister
            && !$notification instanceof BlikAliasUpdated
            && !$notification instanceof BlikAliasExpired
        ) {
            throw new RuntimeException('Unsupported BLIK notification type');
        }

        $alias = (string) $notification->value->getValue();

        try {
            $userId = $this->blikAlias->getCustomerId($alias);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException('Unsupported BLIK alias format');
        }

        if ($notification instanceof BlikAliasRegister || $notification instanceof BlikAliasUpdated) {
            $this->aliasService->saveCustomerAlias($userId, $alias);

            return;
        }

        $this->aliasService->removeCustomerAlias($userId, $alias);
    }
}
