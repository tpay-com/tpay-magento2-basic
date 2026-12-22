<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Card;

use Exception;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Model\ApiFacade\CardTransaction\CardOrigin;
use Tpay\Magento2\Service\CardDataStore;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Service\TpayTokensService;
use Tpay\OriginApi\Curl\Curl;
use Tpay\OriginApi\Utilities\TException;
use Tpay\OriginApi\Utilities\Util;

class CardOriginSaleResultTest extends TestCase
{
    private const ORDER_ID = '000000042';
    private const SALE_AUTH = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';
    private const CLI_AUTH = 'c1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

    /** @var string[] "method" of each request sent to the Card API */
    private $requests = [];

    /** @var array<string, callable> response (or exception) per request method */
    private $responses = [];

    /** @var int cURL error number of the last request */
    private $curlErrorNumber = 0;

    /** @var string[] */
    private $comments = [];

    /** @var array[] */
    private $confirmed = [];

    /** @var array[] */
    private $savedTokens = [];

    /** @var bool */
    private $sandbox = false;

    /** @var null|Exception */
    private $confirmException;

    /** @var bool */
    private $cardSave = true;

    protected function setUp(): void
    {
        $this->requests = [];
        $this->responses = [];
        $this->curlErrorNumber = 0;
        $this->comments = [];
        $this->confirmed = [];
        $this->savedTokens = [];
        $this->sandbox = false;
        $this->confirmException = null;
        $this->cardSave = true;
        Util::$loggingEnabled = false;
    }

    public function testNewCardResponseThatFailsVerificationDoesNotStartAnotherSale(): void
    {
        $this->responses['securesale'] = function (): array {
            return $this->correctResult(['sign' => str_repeat('0', 40)]);
        };

        $redirect = $this->cardOrigin()->makeFullCardTransactionProcess(self::ORDER_ID);

        $this->assertSame(['securesale'], $this->requests, 'no register_sale after the card data was sent');
        $this->assertSame('magento2basic/tpay/success', $redirect);
        $this->assertSame([], $this->confirmed);
        $this->assertStringContainsString('Do not ask the customer to pay again', implode("\n", $this->comments));
    }

    public function testNewCardTimeoutAfterSendingDoesNotStartAnotherSale(): void
    {
        $this->responses['securesale'] = function (): array {
            $this->curlErrorNumber = 28;

            throw new TException('Unexpected response from tpay server 0');
        };

        $redirect = $this->cardOrigin()->makeFullCardTransactionProcess(self::ORDER_ID);

        $this->assertSame(['securesale'], $this->requests);
        $this->assertSame('magento2basic/tpay/success', $redirect);
    }

    public function testNewCardRequestThatNeverReachedTpayFallsBackToTpayPanel(): void
    {
        $this->responses['securesale'] = function (): array {
            $this->curlErrorNumber = 7;

            throw new TException('Unexpected response from tpay server 0');
        };
        $this->responses['register_sale'] = function (): array {
            $this->curlErrorNumber = 0;

            return ['result' => '0'];
        };

        $this->cardOrigin()->makeFullCardTransactionProcess(self::ORDER_ID);

        $this->assertSame(['securesale', 'register_sale'], $this->requests);
    }

    public function testSavedCardSaleThatFailsVerificationDoesNotStartAnotherSale(): void
    {
        $this->responses['sale'] = function (): array {
            return $this->correctResult(['sign' => str_repeat('0', 40)]);
        };

        $redirect = $this->savedCardOrigin(['sale_auth' => self::SALE_AUTH])->makeFullCardTransactionProcess(self::ORDER_ID);

        $this->assertSame(['sale'], $this->requests);
        $this->assertSame('magento2basic/tpay/success', $redirect);
        $this->assertSame([], $this->confirmed);
        $this->assertStringContainsString('Do not ask the customer to pay again', implode("\n", $this->comments));
    }

    public function testSavedCardPresaleFailureFallsBackToTpayPanel(): void
    {
        $this->responses['register_sale'] = function (): array {
            return ['result' => '0'];
        };

        $this->savedCardOrigin(new TException('presale failed'))->makeFullCardTransactionProcess(self::ORDER_ID);

        $this->assertSame(['register_sale'], $this->requests);
    }

    public function testCorrectResultConfirmsPaymentOnce(): void
    {
        $cardOrigin = $this->cardOriginWithResult($this->correctResult());

        $this->assertSame('magento2basic/tpay/success', $cardOrigin->makeFullCardTransactionProcess(self::ORDER_ID));
        $this->assertSame([[100.0, self::SALE_AUTH]], $this->confirmed);
        $this->assertSame([], $this->requests, 'no second sale');
        $this->assertCount(1, $this->savedTokens);
    }

    public function testCardIsNotSavedWithoutCustomerConsent(): void
    {
        $this->cardSave = false;
        $cardOrigin = $this->cardOriginWithResult($this->correctResult());

        $this->assertSame('magento2basic/tpay/success', $cardOrigin->makeFullCardTransactionProcess(self::ORDER_ID));
        $this->assertSame([[100.0, self::SALE_AUTH]], $this->confirmed);
        $this->assertSame([], $this->savedTokens);
    }

    public function testTestModeResultDoesNotPayProductionOrder(): void
    {
        $cardOrigin = $this->cardOriginWithResult($this->correctResult(['test_mode' => '1']));

        $this->assertSame('magento2basic/tpay/error', $cardOrigin->makeFullCardTransactionProcess(self::ORDER_ID));
        $this->assertSame([], $this->confirmed);
        $this->assertSame([], $this->savedTokens);
        $this->assertSame([], $this->requests, 'no second sale');
        $this->assertStringContainsString('test mode', implode("\n", $this->comments));
    }

    public function testTestModeResultInSandboxIsConfirmed(): void
    {
        $this->sandbox = true;
        $cardOrigin = $this->cardOriginWithResult($this->correctResult(['test_mode' => '1']));

        $this->assertSame('magento2basic/tpay/success', $cardOrigin->makeFullCardTransactionProcess(self::ORDER_ID));
        $this->assertCount(1, $this->confirmed);
    }

    public function testSavedCardTestModeResultDoesNotPayProductionOrder(): void
    {
        $cardOrigin = $this->savedCardOrigin(['sale_auth' => self::SALE_AUTH], $this->correctResult(['test_mode' => '1']));

        $this->assertSame('magento2basic/tpay/error', $cardOrigin->makeFullCardTransactionProcess(self::ORDER_ID));
        $this->assertSame([], $this->confirmed);
        $this->assertSame([], $this->requests);
    }

    public function testFailureWhileRegisteringCorrectResultDoesNotStartAnotherSale(): void
    {
        $this->confirmException = new RuntimeException('Order 42 is being processed, please try again later.');
        $cardOrigin = $this->cardOriginWithResult($this->correctResult());

        $this->assertSame('magento2basic/tpay/success', $cardOrigin->makeFullCardTransactionProcess(self::ORDER_ID));
        $this->assertSame([], $this->requests);
        $this->assertStringContainsString('pending payment until the Tpay card notification', implode("\n", $this->comments));
    }

    public function testDeclinedNewCardFallsBackToTpayPanel(): void
    {
        $cardOrigin = $this->cardOriginWithResult(['result' => '1', 'status' => 'declined', 'reason' => '05']);

        $this->assertSame('magento2basic/tpay/error', $cardOrigin->makeFullCardTransactionProcess(self::ORDER_ID));
        $this->assertSame(['register_sale'], $this->requests);
        $this->assertSame([], $this->confirmed);
    }

    private function correctResult(array $override = []): array
    {
        return $override + [
            'result' => '1',
            'status' => 'correct',
            'sale_auth' => self::SALE_AUTH,
            'cli_auth' => self::CLI_AUTH,
            'card' => '****1111',
            'amount' => '100.00',
            'currency' => '985',
            'date' => '2026-12-19 10:00:00',
            'sign' => str_repeat('0', 40),
        ];
    }

    private function cardOrigin(bool $savedCard = false, array $mockedMethods = []): CardOrigin
    {
        /** @var CardOrigin&MockObject $cardOrigin */
        $cardOrigin = $this->getMockBuilder(CardOrigin::class)
            ->setConstructorArgs([$this->tpay(), $this->config(), $this->tokens(), $this->tpayService($savedCard), $this->cardDataStore()])
            ->onlyMethods(array_merge(['createCurl'], $mockedMethods))
            ->getMock();
        $cardOrigin->method('createCurl')->willReturnCallback(function () {
            return $this->curl();
        });

        return $cardOrigin;
    }

    private function cardOriginWithResult(array $result): CardOrigin
    {
        $this->responses['register_sale'] = function (): array {
            return ['result' => '0'];
        };
        $cardOrigin = $this->cardOrigin(false, ['registerSale']);
        $cardOrigin->method('registerSale')->willReturnCallback(function ($name, $email, $desc, $cardData = null) use ($result) {
            if (null === $cardData) {
                $this->requests[] = 'register_sale';

                return ['result' => '0'];
            }

            return $result;
        });

        return $cardOrigin;
    }

    /**
     * @param array|Exception $presaleResult
     * @param null|array      $saleResult    result of sale() as verified by the SDK; null: sale goes to the HTTP layer
     */
    private function savedCardOrigin($presaleResult, ?array $saleResult = null): CardOrigin
    {
        $cardOrigin = $this->cardOrigin(true, null === $saleResult ? ['presale'] : ['presale', 'sale']);
        if ($presaleResult instanceof Exception) {
            $cardOrigin->method('presale')->willThrowException($presaleResult);
        } else {
            $cardOrigin->method('presale')->willReturn($presaleResult);
        }
        if (null !== $saleResult) {
            $cardOrigin->method('sale')->willReturn($saleResult);
        }

        return $cardOrigin;
    }

    private function curl(): Curl
    {
        $params = [];
        $curl = $this->getMockBuilder(Curl::class)->disableOriginalConstructor()->getMock();
        foreach (['setRequestUrl', 'enableJSONResponse', 'doRequest'] as $method) {
            $curl->method($method)->willReturnSelf();
        }
        $curl->method('setPostData')->willReturnCallback(function ($data) use (&$params, $curl) {
            $params = $data;

            return $curl;
        });
        $curl->method('getResult')->willReturnCallback(function () use (&$params) {
            $method = (string) ($params['method'] ?? '');
            $this->requests[] = $method;
            if (!isset($this->responses[$method])) {
                $this->fail('Unexpected Card API request: '.$method);
            }

            return ($this->responses[$method])();
        });
        $curl->method('getCurlLastErrorNo')->willReturnCallback(function () {
            return $this->curlErrorNumber;
        });

        return $curl;
    }

    private function tpay(): TpayInterface
    {
        $tpay = $this->getMockBuilder(TpayInterface::class)->addMethods(['getTpayFormData'])->getMockForAbstractClass();
        $tpay->method('getTpayFormData')->willReturn([
            'amount' => '100.00', 'description' => 'Zamowienie '.self::ORDER_ID, 'crc' => base64_encode(self::ORDER_ID),
            'email' => 'a@example.com', 'name' => 'Jan', 'return_url' => 'https://shop.example/s',
            'return_error_url' => 'https://shop.example/e', 'currency' => '985', 'language' => 'pl', 'module' => 'Magento',
        ]);
        $tpay->method('isCustomerGuest')->willReturn(false);
        $tpay->method('getCustomerId')->willReturn(7);

        return $tpay;
    }

    private function config(): TpayConfigInterface
    {
        $config = $this->createMock(TpayConfigInterface::class);
        $config->method('getCardApiKey')->willReturn('cardapikey');
        $config->method('getCardApiPassword')->willReturn('cardapipass');
        $config->method('getVerificationCode')->willReturn('verification');
        $config->method('getRSAKey')->willReturn('UlNBS0VZ');
        $config->method('getHashType')->willReturn('sha1');
        $config->method('getCardSaveEnabled')->willReturn(true);
        $config->method('useSandboxMode')->willReturnCallback(function () {
            return $this->sandbox;
        });

        return $config;
    }

    private function tokens(): TpayTokensService
    {
        $tokens = $this->createMock(TpayTokensService::class);
        $tokens->method('getTokenById')->willReturn(['cli_auth' => self::CLI_AUTH]);
        $tokens->method('setCustomerToken')->willReturnCallback(function (...$args) {
            $this->savedTokens[] = $args;
        });

        return $tokens;
    }

    private function tpayService(bool $savedCard): TpayService
    {
        $additional = $savedCard
            ? ['accept_tos' => true, 'card_id' => '5']
            : ['accept_tos' => true, TpayInterface::CARDDATA => 'encrypted-card', 'card_vendor' => 'visa', 'card_save' => $this->cardSave];
        $payment = $this->createMock(Payment::class);
        $payment->method('getData')->willReturn(['additional_information' => $additional]);

        $service = $this->createMock(TpayService::class);
        $service->method('getPayment')->willReturn($payment);
        $service->method('getOrderById')->willReturn($this->createMock(OrderInterface::class));
        $service->method('addCommentToHistory')->willReturnCallback(function ($orderId, $comment) {
            $this->comments[] = (string) $comment;
        });
        $service->method('confirmPayment')->willReturnCallback(function ($order, $amount, $transactionId) {
            if (null !== $this->confirmException) {
                throw $this->confirmException;
            }
            $this->confirmed[] = [$amount, $transactionId];
        });
        $service->method('savePaymentAdditionalInformation')->willReturn(true);

        return $service;
    }

    private function cardDataStore(): CardDataStore
    {
        $store = $this->createMock(CardDataStore::class);
        $store->method('consume')->willReturnCallback(function ($orderId, array $additional) {
            return (string) ($additional[TpayInterface::CARDDATA] ?? '');
        });

        return $store;
    }
}
