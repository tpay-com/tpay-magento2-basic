<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Card;

use Magento\Checkout\Model\Session;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Payment as QuotePayment;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Model\ApiFacade\CardTransaction\CardOpen;
use Tpay\Magento2\Model\ApiFacade\CardTransaction\CardOrigin;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Observer\CardDataQuoteSubmit;
use Tpay\Magento2\Service\CardDataStore;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Service\TpayTokensService;
use Tpay\Magento2\Setup\Patch\Data\RemoveStoredCardData;
use Tpay\Magento2\Validator\AdditionalPaymentInfoValidator;
use Tpay\OpenApi\Api\TpayApi;
use Tpay\OpenApi\Api\TpayApiFactory;
use Tpay\OpenApi\Api\Transactions\TransactionsApi;

require_once __DIR__.'/../Fixtures/GeneratedFactories.php';

class CardDataNotStoredTest extends TestCase
{
    private const ORDER_ID = '000000100';
    private const CRYPTOGRAM = 'RSA-ENCRYPTED-PAN|EXP|CVC';

    /** @var array<string, mixed> */
    private $sessionData = [];

    /** @var array<int, array<string, mixed>> additional_information of every saved order payment */
    private $savedPayments = [];

    protected function setUp(): void
    {
        $this->sessionData = [];
        $this->savedPayments = [];
    }

    public function testPlacingOrderMovesCardDataFromOrderPaymentToSession(): void
    {
        $orderPayment = $this->payment(['accept_tos' => true, 'card_data' => self::CRYPTOGRAM, 'card_vendor' => 'visa']);
        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($orderPayment);
        $order->method('getIncrementId')->willReturn(self::ORDER_ID);

        $store = $this->store($this->createMock(TpayService::class));
        (new CardDataQuoteSubmit($store, new PaymentMethod()))->execute($this->event('sales_model_service_quote_submit_before', ['order' => $order]));

        $info = $orderPayment->getAdditionalInformation();
        $this->assertArrayNotHasKey(TpayInterface::CARDDATA, $info);
        $this->assertTrue($info[CardDataStore::CARD_FLOW_FLAG]);
        $this->assertSame('visa', $info['card_vendor']);
        $this->assertStringNotContainsString(self::CRYPTOGRAM, json_encode($this->sessionData, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'kept encrypted in the session');
        $this->assertTrue((new AdditionalPaymentInfoValidator())->validateCardData($info), 'Redirect still takes the card path');

        $this->assertSame(self::CRYPTOGRAM, $store->take(self::ORDER_ID));
        $this->assertSame('', $store->take(self::ORDER_ID), 'read once');
    }

    public function testQuotePaymentLosesCardDataAfterOrderIsPlaced(): void
    {
        $quotePayment = $this->payment(['card_data' => self::CRYPTOGRAM, 'accept_tos' => true], QuotePayment::class);
        $quote = $this->createMock(Quote::class);
        $quote->method('getPayment')->willReturn($quotePayment);

        $store = $this->store($this->createMock(TpayService::class));
        (new CardDataQuoteSubmit($store, new PaymentMethod()))->execute($this->event('sales_model_service_quote_submit_success', ['quote' => $quote, 'order' => $this->createMock(Order::class)]));

        $this->assertSame(['accept_tos' => true], $quotePayment->getAdditionalInformation());
    }

    /** @dataProvider openApiResults */
    public function testCardOpenRemovesCardDataBeforeCallingTpay($result): void
    {
        $payment = $this->payment(['accept_tos' => true, 'card_data' => self::CRYPTOGRAM]);
        $service = $this->tpayService($payment);

        $sent = [];
        $transactions = $this->createMock(TransactionsApi::class);
        $transactions->method('createTransaction')->willReturn(['transactionId' => 'ta_1']);
        $transactions->method('createPaymentByTransactionId')->willReturnCallback(function ($request) use (&$sent, $result, $payment) {
            $sent[] = $request['cardPaymentData']['card'];
            $this->assertArrayNotHasKey(TpayInterface::CARDDATA, $this->savedPayments[0] ?? ['card_data' => 'not purged'], 'purged before the API call');
            $this->assertArrayNotHasKey(TpayInterface::CARDDATA, $payment->getAdditionalInformation());

            if ($result instanceof RuntimeException) {
                throw $result;
            }

            return $result;
        });

        $cardOpen = $this->cardOpen($service, $transactions);
        $cardOpen->makeFullCardTransactionProcess(self::ORDER_ID);
        $this->assertSame('magento2basic/tpay/error', $cardOpen->makeFullCardTransactionProcess(self::ORDER_ID));

        $this->assertSame([self::CRYPTOGRAM], $sent, 'sent to Tpay exactly once');
        $this->assertNotEmpty($this->savedPayments);
        foreach ($this->savedPayments as $saved) {
            $this->assertArrayNotHasKey(TpayInterface::CARDDATA, $saved);
        }
        $this->assertArrayNotHasKey(TpayInterface::CARDDATA, $payment->getAdditionalInformation());
    }

    /** @return array<string, array{0: mixed}> */
    public function openApiResults(): array
    {
        return [
            '3DS pending' => [['transactionPaymentUrl' => 'https://secure.tpay.com/3ds', 'payments' => ['status' => 'pending']]],
            'declined' => [['result' => 'failed', 'payments' => ['status' => 'declined']]],
            'API exception' => [new RuntimeException('API down')],
        ];
    }

    public function testCardOpenUsesCardDataKeptInSession(): void
    {
        $payment = $this->payment(['accept_tos' => true, CardDataStore::CARD_FLOW_FLAG => true]);
        $service = $this->tpayService($payment);
        $this->store($service)->put(self::ORDER_ID, self::CRYPTOGRAM);

        $sent = [];
        $transactions = $this->createMock(TransactionsApi::class);
        $transactions->method('createTransaction')->willReturn(['transactionId' => 'ta_1']);
        $transactions->method('createPaymentByTransactionId')->willReturnCallback(function ($request) use (&$sent) {
            $sent[] = $request['cardPaymentData']['card'];

            return ['transactionPaymentUrl' => 'https://secure.tpay.com/3ds', 'payments' => ['status' => 'pending']];
        });

        $this->assertSame('https://secure.tpay.com/3ds', $this->cardOpen($service, $transactions)->makeFullCardTransactionProcess(self::ORDER_ID));
        $this->assertSame([self::CRYPTOGRAM], $sent);
        $this->assertFalse($this->store($service)->has(self::ORDER_ID));
        foreach ($this->savedPayments as $saved) {
            $this->assertArrayNotHasKey(TpayInterface::CARDDATA, $saved);
        }
    }

    /** @dataProvider openApiResults */
    public function testCardOpenStoresTransactionIdNeededForRefunds($result): void
    {
        $payment = $this->payment(['accept_tos' => true, 'card_data' => self::CRYPTOGRAM]);
        $service = $this->tpayService($payment);

        $transactions = $this->createMock(TransactionsApi::class);
        $transactions->method('createTransaction')->willReturn(['transactionId' => 'ta_1']);
        $transactions->method('createPaymentByTransactionId')->willReturnCallback(function () use ($result, $payment) {
            $this->assertSame('ta_1', $payment->getAdditionalInformation('transaction_id'), 'stored before paying');

            if ($result instanceof RuntimeException) {
                throw $result;
            }

            return $result;
        });

        $this->cardOpen($service, $transactions)->makeFullCardTransactionProcess(self::ORDER_ID);

        $this->assertSame('ta_1', $payment->getAdditionalInformation('transaction_id'));
        $this->assertContains('ta_1', array_column($this->savedPayments, 'transaction_id'));
    }

    public function testSavedCardPaymentIsConfirmedWithTransactionTitle(): void
    {
        $payment = $this->payment(['accept_tos' => true, 'card_id' => 5]);
        $service = $this->tpayService($payment);
        $service->expects($this->once())
            ->method('confirmPayment')
            ->with($this->anything(), 60, 'TR-4UDF-N07L7X', $this->callback(fn (array $params) => 'correct' === $params['status']));

        $transactions = $this->createMock(TransactionsApi::class);
        $transactions->expects($this->once())
            ->method('createPaymentByTransactionId')
            ->with(['groupId' => 103, 'cardPaymentData' => ['token' => 'saved-token'], 'method' => 'sale'], '01MACF9VQPFWSKVK3B10XGPCPA')
            ->willReturn([
                'result' => 'success',
                'transactionId' => '01MACF9VQPFWSKVK3B10XGPCPA',
                'title' => 'TR-4UDF-N07L7X',
                'amount' => 60,
                'payments' => ['status' => 'correct', 'method' => 'sale', 'amountPaid' => 60],
            ]);

        $result = $this->cardOpen($service, $transactions, true)
            ->payTransaction(self::ORDER_ID, $payment->getAdditionalInformation(), '01MACF9VQPFWSKVK3B10XGPCPA', ['cli_auth' => 'saved-token']);

        $this->assertSame('magento2basic/tpay/success', $result);
        $this->assertSame('01MACF9VQPFWSKVK3B10XGPCPA', $payment->getAdditionalInformation('transaction_id'));
    }

    public function testNewCardPaymentWithout3dsIsConfirmed(): void
    {
        $payment = $this->payment(['accept_tos' => true, 'card_data' => self::CRYPTOGRAM]);
        $service = $this->tpayService($payment);
        $service->expects($this->once())
            ->method('confirmPayment')
            ->with($this->anything(), 60.0, 'TR-4UDF-N07L7X', $this->callback(fn (array $params) => 'correct' === $params['status']));

        $transactions = $this->createMock(TransactionsApi::class);
        $transactions->method('createPaymentByTransactionId')->willReturn([
            'result' => 'success',
            'transactionId' => '01MACF9VQPFWSKVK3B10XGPCPA',
            'title' => 'TR-4UDF-N07L7X',
            'amount' => 60,
            'payments' => ['status' => 'correct', 'method' => 'pay_by_link', 'amountPaid' => 60],
        ]);

        $result = $this->cardOpen($service, $transactions)
            ->payTransaction(self::ORDER_ID, $payment->getAdditionalInformation(), '01MACF9VQPFWSKVK3B10XGPCPA');

        $this->assertSame('magento2basic/tpay/success', $result);
    }

    public function testNewCardPaymentWithout3dsThatCannotBeConfirmedWaitsForNotification(): void
    {
        $payment = $this->payment(['accept_tos' => true, 'card_data' => self::CRYPTOGRAM]);
        $service = $this->tpayService($payment);
        $service->method('confirmPayment')->willThrowException(new RuntimeException('Order 42 is being processed'));

        $transactions = $this->createMock(TransactionsApi::class);
        $transactions->method('createPaymentByTransactionId')->willReturn([
            'result' => 'success',
            'transactionId' => '01MACF9VQPFWSKVK3B10XGPCPA',
            'title' => 'TR-4UDF-N07L7X',
            'amount' => 60,
            'payments' => ['status' => 'correct'],
        ]);

        $result = $this->cardOpen($service, $transactions)
            ->payTransaction(self::ORDER_ID, $payment->getAdditionalInformation(), '01MACF9VQPFWSKVK3B10XGPCPA');

        $this->assertSame('magento2basic/tpay/success', $result);
    }

    public function testCardOpenPayTransactionWithCallerCardDataRemovesStoredCopy(): void
    {
        $payment = $this->payment(['accept_tos' => true, 'card_data' => self::CRYPTOGRAM]);
        $service = $this->tpayService($payment);

        $transactions = $this->createMock(TransactionsApi::class);
        $transactions->expects($this->once())->method('createPaymentByTransactionId')->willReturnCallback(function ($request) {
            $this->assertSame(self::CRYPTOGRAM, $request['cardPaymentData']['card']);

            return ['result' => 'failed', 'payments' => ['status' => 'declined']];
        });

        $this->cardOpen($service, $transactions)->payTransaction(self::ORDER_ID, $payment->getAdditionalInformation(), 'ta_1');

        $this->assertArrayNotHasKey(TpayInterface::CARDDATA, $payment->getAdditionalInformation());
        $this->assertNotEmpty($this->savedPayments);
    }

    /** @dataProvider originResults */
    public function testCardOriginRemovesCardDataBeforeCallingTpay($result): void
    {
        $payment = $this->payment(['accept_tos' => true, 'card_data' => self::CRYPTOGRAM, 'card_vendor' => 'visa']);
        $service = $this->tpayService($payment);

        $sent = [];
        $cardOrigin = $this->cardOrigin($service);
        $cardOrigin->method('registerSale')->willReturnCallback(function ($name, $email, $desc, $cardData = null) use (&$sent, $result, $payment) {
            if (null === $cardData) {
                return ['result' => 0];
            }
            $sent[] = $cardData;
            $this->assertArrayNotHasKey(TpayInterface::CARDDATA, $payment->getAdditionalInformation(), 'purged before the API call');

            if ($result instanceof RuntimeException) {
                throw $result;
            }

            return $result;
        });

        $cardOrigin->makeFullCardTransactionProcess(self::ORDER_ID);
        $cardOrigin->makeFullCardTransactionProcess(self::ORDER_ID);

        $this->assertSame([self::CRYPTOGRAM], $sent, 'sent to Tpay exactly once');
        $this->assertNotEmpty($this->savedPayments);
        foreach ($this->savedPayments as $saved) {
            $this->assertArrayNotHasKey(TpayInterface::CARDDATA, $saved);
        }
    }

    /** @return array<string, array{0: mixed}> */
    public function originResults(): array
    {
        return [
            '3DS' => [['result' => 1, '3ds_url' => 'https://secure.tpay.com/cards/3ds']],
            'declined' => [['result' => 0, 'status' => 'declined']],
            'API exception' => [new RuntimeException('API down')],
        ];
    }

    public function testDataPatchRemovesCardDataFromExistingRows(): void
    {
        $rows = [
            'sales_order_payment' => [
                ['entity_id' => '1', 'additional_information' => json_encode(['accept_tos' => true, 'card_data' => 'X', 'transaction_id' => 'ta_1'])],
                ['entity_id' => '2', 'additional_information' => json_encode(['card_data_note' => 'card_data'])],
            ],
            'quote_payment' => [
                ['payment_id' => '7', 'additional_information' => json_encode(['card_data' => 'Y'])],
            ],
        ];
        $updates = [];

        $select = $this->createMock(Select::class);
        $table = null;
        $select->method('from')->willReturnCallback(function ($t) use ($select, &$table) {
            $table = $t;

            return $select;
        });
        foreach (['where', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturnCallback(function () use (&$rows, &$table) {
            $result = $rows[$table] ?? [];
            $rows[$table] = [];

            return $result;
        });
        $connection->method('update')->willReturnCallback(function ($t, $bind, $where) use (&$updates) {
            $updates[] = [$t, json_decode($bind['additional_information'], true), $where];

            return 1;
        });

        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->willReturnArgument(0);

        (new RemoveStoredCardData($setup))->apply();

        $this->assertSame([
            ['sales_order_payment', ['accept_tos' => true, 'transaction_id' => 'ta_1'], ['entity_id = ?' => 1]],
            ['quote_payment', [], ['payment_id = ?' => 7]],
        ], $updates);
    }

    private function cardOpen(TpayService $service, TransactionsApi $transactions, bool $cardSaveEnabled = false): CardOpen
    {
        $config = $this->createMock(TpayConfigInterface::class);
        $config->method('getCardSaveEnabled')->willReturn($cardSaveEnabled);

        $api = $this->createMock(TpayApi::class);
        $api->method('transactions')->willReturn($transactions);
        $factory = $this->createMock(TpayApiFactory::class);
        $factory->method('create')->willReturn($api);

        return new CardOpen($this->tpay(), $config, $this->createMock(TpayTokensService::class), $service, $factory, $this->store($service), new NullLogger());
    }

    /** @return CardOrigin&MockObject */
    private function cardOrigin(TpayService $service): CardOrigin
    {
        $config = $this->createMock(TpayConfigInterface::class);
        $config->method('getCardApiKey')->willReturn('cardapikey');
        $config->method('getCardApiPassword')->willReturn('cardapipass');
        $config->method('getVerificationCode')->willReturn('verification');
        $config->method('getRSAKey')->willReturn('UlNBS0VZ');
        $config->method('getHashType')->willReturn('sha1');

        return $this->getMockBuilder(CardOrigin::class)
            ->setConstructorArgs([$this->tpay(), $config, $this->createMock(TpayTokensService::class), $service, $this->store($service)])
            ->onlyMethods(['registerSale'])
            ->getMock();
    }

    private function tpay(): TpayInterface
    {
        $tpay = $this->getMockBuilder(TpayInterface::class)->addMethods(['getTpayFormData'])->getMockForAbstractClass();
        $tpay->method('getTpayFormData')->willReturn([
            'amount' => '100.00', 'description' => 'Zamówienie '.self::ORDER_ID, 'crc' => base64_encode(self::ORDER_ID),
            'email' => 'a@example.com', 'name' => 'Jan', 'phone' => '', 'address' => '', 'zip' => '', 'city' => '', 'country' => 'PL',
            'ip' => '127.0.0.1', 'userAgent' => 'ua', 'result_url' => 'https://shop/n', 'return_url' => 'https://shop/s',
            'return_error_url' => 'https://shop/e', 'currency' => '985', 'language' => 'pl', 'module' => 'Magento',
        ]);

        return $tpay;
    }

    /** @return MockObject&TpayService */
    private function tpayService(Payment $payment): TpayService
    {
        $service = $this->createMock(TpayService::class);
        $service->method('getPayment')->willReturn($payment);
        $service->method('saveOrderPayment')->willReturnCallback(function ($saved) {
            $this->savedPayments[] = $saved->getAdditionalInformation();

            return $saved;
        });

        return $service;
    }

    private function store(TpayService $service): CardDataStore
    {
        $session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->addMethods(['getTpayCardData', 'setTpayCardData'])
            ->getMock();
        $session->method('getTpayCardData')->willReturnCallback(function () {
            return $this->sessionData['tpay_card_data'] ?? null;
        });
        $session->method('setTpayCardData')->willReturnCallback(function ($value) use ($session) {
            $this->sessionData['tpay_card_data'] = $value;

            return $session;
        });

        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('encrypt')->willReturnCallback(function ($value) {
            return '0:3:'.base64_encode(strrev($value));
        });
        $encryptor->method('decrypt')->willReturnCallback(function ($value) {
            return strrev(base64_decode(substr($value, 4)));
        });

        return new CardDataStore($session, $encryptor, $service);
    }

    /** @return MockObject&Payment */
    private function payment(array $additional, string $class = Payment::class)
    {
        $data = ['additional_information' => $additional];
        $payment = $this->createMock($class);
        $payment->method('getMethod')->willReturn('Tpay_Magento2');
        $payment->method('getData')->willReturnCallback(function ($key = '') use (&$data) {
            return '' === $key || null === $key ? $data : ($data[$key] ?? null);
        });
        $payment->method('setData')->willReturnCallback(function ($key, $value = null) use (&$data, $payment) {
            if (is_array($key)) {
                $data = $key;
            } else {
                $data[$key] = $value;
            }

            return $payment;
        });
        $payment->method('getAdditionalInformation')->willReturnCallback(function ($key = null) use (&$data) {
            return null === $key || '' === $key ? $data['additional_information'] : ($data['additional_information'][$key] ?? null);
        });
        $payment->method('setAdditionalInformation')->willReturnCallback(function ($key, $value = null) use (&$data, $payment) {
            $data['additional_information'][$key] = $value;

            return $payment;
        });
        $payment->method('unsAdditionalInformation')->willReturnCallback(function ($key = null) use (&$data, $payment) {
            unset($data['additional_information'][$key]);

            return $payment;
        });

        return $payment;
    }

    private function event(string $name, array $data): Observer
    {
        $event = new Event($data);
        $event->setName($name);

        return new Observer(['event' => $event]);
    }
}
