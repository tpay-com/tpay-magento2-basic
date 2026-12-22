<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Card;

use InvalidArgumentException;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Model\ApiFacade\CardTransaction\CardOpen;
use Tpay\Magento2\Service\CardDataStore;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Service\TpayTokensService;
use Tpay\OpenApi\Api\TpayApi;
use Tpay\OpenApi\Api\TpayApiFactory;
use Tpay\OpenApi\Api\Transactions\TransactionsApi;
use Tpay\OpenApi\Manager\Manager;
use Tpay\OpenApi\Model\Objects\RequestBody\Transaction;

require_once __DIR__.'/../Fixtures/GeneratedFactories.php';

class CardOpenPayerDataTest extends TestCase
{
    private const ORDER_ID = '000000100';

    /** @dataProvider payerData */
    public function testCardTransactionPayloadPassesSdkValidation(array $orderData, array $expectedMissing): void
    {
        $sent = null;
        $transactions = $this->createMock(TransactionsApi::class);
        $transactions->method('createTransaction')->willReturnCallback(function (array $fields) use (&$sent) {
            (new Manager())->setRequestBody(new Transaction())->setFields($fields);
            $sent = $fields;

            return ['transactionId' => 'ta_1'];
        });

        $result = $this->cardOpen($orderData, $transactions)->makeCardTransaction(self::ORDER_ID);

        $this->assertSame('ta_1', $result['transactionId'] ?? null);
        foreach ($expectedMissing as $field) {
            $this->assertArrayNotHasKey($field, $sent['payer']);
        }
        $this->assertSame(['groupId' => 103], $sent['pay']);
    }

    public function payerData(): array
    {
        return [
            'one-letter address, postcode, city and phone' => [
                ['address' => 't', 'zip' => 't', 'city' => 't', 'phone' => '1'],
                ['address', 'code', 'city', 'phone'],
            ],
            'private IP' => [['ip' => '172.22.0.2'], ['ip']],
            'no IP' => [['ip' => false], ['ip']],
            'empty user agent' => [['userAgent' => ''], ['userAgent']],
            'too long user agent' => [['userAgent' => str_repeat('a', 400)], []],
            'full data' => [[], []],
        ];
    }

    public function testFullPayerDataIsSent(): void
    {
        $sent = null;
        $transactions = $this->createMock(TransactionsApi::class);
        $transactions->method('createTransaction')->willReturnCallback(function (array $fields) use (&$sent) {
            $sent = $fields;

            return ['transactionId' => 'ta_1'];
        });

        $this->cardOpen([], $transactions)->makeCardTransaction(self::ORDER_ID);

        $this->assertSame([
            'email' => 'jan@example.com', 'name' => 'Jan Kowalski', 'phone' => '123456789', 'address' => 'Długa 1',
            'code' => '00-001', 'city' => 'Warszawa', 'country' => 'PL', 'ip' => '8.8.8.8', 'userAgent' => 'Mozilla/5.0',
        ], $sent['payer']);
    }

    public function testRejectedCardPaymentIsLoggedWithoutCardData(): void
    {
        $cryptogram = 'RSA-ENCRYPTED-PAN|EXP|CVC';
        $transactions = $this->createMock(TransactionsApi::class);
        $transactions->method('createPaymentByTransactionId')->willReturn([
            'result' => 'failed',
            'requestId' => 'req_1',
            'errors' => [['errorCode' => 'payment_failed', 'errorMessage' => 'Payment failed']],
        ]);

        $logged = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(function ($message, array $context = []) use (&$logged) {
            $logged[] = [$message, $context];
        });

        $result = $this->cardOpen([], $transactions, $logger)
            ->payTransaction(self::ORDER_ID, [TpayInterface::CARDDATA => $cryptogram], 'ta_1');

        $this->assertSame('magento2basic/tpay/error', $result);
        $this->assertCount(1, $logged);
        $this->assertSame('Tpay card payment failed', $logged[0][0]);
        $this->assertSame('req_1', $logged[0][1]['requestId']);
        $this->assertSame('payment_failed', $logged[0][1]['errors'][0]['errorCode']);
        $this->assertStringNotContainsString($cryptogram, json_encode($logged, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function testTransactionRejectedBySdkValidationIsLogged(): void
    {
        $transactions = $this->createMock(TransactionsApi::class);
        $transactions->method('createTransaction')->willThrowException(new InvalidArgumentException('Value of field Address is too short. Min required 3'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('Value of field Address is too short'));

        $this->assertSame([], $this->cardOpen([], $transactions, $logger)->makeCardTransaction(self::ORDER_ID));
    }

    private function cardOpen(array $orderData, TransactionsApi $transactions, ?LoggerInterface $logger = null): CardOpen
    {
        $tpay = $this->getMockBuilder(TpayInterface::class)->addMethods(['getTpayFormData'])->getMockForAbstractClass();
        $tpay->method('getTpayFormData')->willReturn(array_merge([
            'amount' => '100.00', 'description' => 'Zamówienie '.self::ORDER_ID, 'crc' => base64_encode(self::ORDER_ID),
            'email' => 'jan@example.com', 'name' => 'Jan Kowalski', 'phone' => '123456789', 'address' => 'Długa 1',
            'zip' => '00-001', 'city' => 'Warszawa', 'country' => 'PL', 'ip' => '8.8.8.8', 'userAgent' => 'Mozilla/5.0',
            'result_url' => 'https://shop.example.com/n', 'return_url' => 'https://shop.example.com/s',
            'return_error_url' => 'https://shop.example.com/e', 'currency' => '985', 'language' => 'pl', 'module' => 'Magento',
        ], $orderData));

        $api = $this->createMock(TpayApi::class);
        $api->method('transactions')->willReturn($transactions);
        $factory = $this->createMock(TpayApiFactory::class);
        $factory->method('create')->willReturn($api);

        $store = $this->createMock(CardDataStore::class);
        $store->method('consume')->willReturnCallback(static function ($orderId, array $info) {
            return $info[TpayInterface::CARDDATA] ?? '';
        });

        $service = $this->createMock(TpayService::class);
        $service->method('getPayment')->willReturn($this->createMock(Payment::class));

        return new CardOpen(
            $tpay,
            $this->createMock(TpayConfigInterface::class),
            $this->createMock(TpayTokensService::class),
            $service,
            $factory,
            $store,
            $logger ?? new NullLogger()
        );
    }
}
