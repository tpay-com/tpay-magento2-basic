<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Notification\Strategy;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tpay\Magento2\Notification\Strategy\BlikAliasNotificationProcessor;
use Tpay\Magento2\Notification\Validator\BlikAlias;
use Tpay\Magento2\Service\TpayAliasServiceInterface;
use Tpay\OpenApi\Model\Objects\NotificationBody\AbstractBlikAlias;
use Tpay\OpenApi\Model\Objects\NotificationBody\BlikAliasExpired;
use Tpay\OpenApi\Model\Objects\NotificationBody\BlikAliasRegister;
use Tpay\OpenApi\Model\Objects\NotificationBody\BlikAliasUnregister;
use Tpay\OpenApi\Model\Objects\NotificationBody\BlikAliasUpdated;

class BlikAliasNotificationProcessorTest extends TestCase
{
    /** @var MockObject|TpayAliasServiceInterface */
    private $aliasService;

    protected function setUp(): void
    {
        $this->aliasService = $this->createMock(TpayAliasServiceInterface::class);
    }

    public function testUnregisterRemovesOnlyTheGivenAlias(): void
    {
        $this->aliasService->expects($this->once())->method('removeCustomerAlias')->with(42, 'OldAlias12-42');
        $this->aliasService->expects($this->never())->method('saveCustomerAlias');

        $this->processor()->process($this->notification(new BlikAliasUnregister(), 'OldAlias12-42'));
    }

    public function testRegisterSavesAlias(): void
    {
        $this->aliasService->expects($this->once())->method('saveCustomerAlias')->with(42, 'NewAlias12-42');

        $this->processor()->process($this->notification(new BlikAliasRegister(), 'NewAlias12-42'));
    }

    public function testUpdatedSavesAlias(): void
    {
        $this->aliasService->expects($this->once())->method('saveCustomerAlias')->with(42, 'NewAlias12-42');

        $this->processor()->process($this->notification(new BlikAliasUpdated(), 'NewAlias12-42'));
    }

    public function testExpiredRemovesOnlyTheGivenAlias(): void
    {
        $this->aliasService->expects($this->once())->method('removeCustomerAlias')->with(42, 'OldAlias12-42');
        $this->aliasService->expects($this->never())->method('saveCustomerAlias');

        $this->processor()->process($this->notification(new BlikAliasExpired(), 'OldAlias12-42'));
    }

    /** @dataProvider invalidAliases */
    public function testInvalidAliasFormatIsRejected(string $alias): void
    {
        $this->aliasService->expects($this->never())->method('removeCustomerAlias');
        $this->expectException(RuntimeException::class);

        $this->processor()->process($this->notification(new BlikAliasUnregister(), $alias));
    }

    public function invalidAliases(): array
    {
        return [['no-customer-id-x'], ['NoDash'], ['Alias-0'], ['Alias--42'], ['Alias-42-1'], ['Alias-4a']];
    }

    private function processor(): BlikAliasNotificationProcessor
    {
        return new BlikAliasNotificationProcessor($this->aliasService, new BlikAlias());
    }

    private function notification(AbstractBlikAlias $notification, string $alias): AbstractBlikAlias
    {
        $notification->value->setValue($alias);
        $notification->type->setValue('UID');

        return $notification;
    }
}
