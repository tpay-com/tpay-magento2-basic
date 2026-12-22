<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Controller;

use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\HTTP\PhpEnvironment\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use Tpay\Magento2\Controller\Tpay\Notification;
use Tpay\Magento2\Notification\NotificationProcessor;

require_once __DIR__.'/../Fixtures/GeneratedFactories.php';

class NotificationTest extends TestCase
{
    private const PAYLOAD = '<img src=x onerror=alert(document.domain)>';

    public function testRejectedNotificationDoesNotReflectExceptionMessage(): void
    {
        $response = $this->render(new RuntimeException('Not recognised or invalid notification type: '.self::PAYLOAD));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('FALSE', $response->getBody());
        $this->assertStringNotContainsString('<img', $response->getBody());
        $this->assertPlainTextHeaders($response);
    }

    public function testExceptionDetailsAreLoggedOnly(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with($this->stringContains('Paid amount mismatch'));

        $response = $this->render(new RuntimeException('Paid amount mismatch'), $logger);

        $this->assertSame('FALSE', $response->getBody());
    }

    public function testAcceptedNotificationIsPlainTextTrue(): void
    {
        $response = $this->render(null);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('TRUE', $response->getBody());
        $this->assertPlainTextHeaders($response);
    }

    private function assertPlainTextHeaders(Response $response): void
    {
        $contentType = $response->getHeader('Content-Type');
        $this->assertNotFalse($contentType, 'Content-Type header must be set explicitly');
        $this->assertSame('text/plain; charset=UTF-8', $contentType->getFieldValue());

        $nosniff = $response->getHeader('X-Content-Type-Options');
        $this->assertNotFalse($nosniff);
        $this->assertSame('nosniff', $nosniff->getFieldValue());
    }

    private function render(?Throwable $exception, ?LoggerInterface $logger = null): Response
    {
        $factory = $this->createMock(RawFactory::class);
        $factory->method('create')->willReturn(new Raw());

        $processor = $this->createMock(NotificationProcessor::class);
        if (null !== $exception) {
            $processor->method('process')->willThrowException($exception);
        }

        $controller = new Notification($factory, $processor, $logger ?: $this->createMock(LoggerInterface::class));
        $result = $controller->execute();

        $response = new Response();
        $result->renderResult($response);

        return $response;
    }
}
