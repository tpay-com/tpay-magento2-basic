<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Model;

use Laminas\Http\Header\UserAgent;
use Laminas\Http\PhpEnvironment\Request;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Payment\Helper\Data;
use Magento\Payment\Model\MethodInterface;
use Magento\Payment\Model\MethodList;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Model\ApiFacade\Transaction\Dto\Channel;
use Tpay\Magento2\Model\ApiFacade\Transaction\TransactionApiFacade;
use Tpay\Magento2\Model\Config\Source\OnsiteChannels;
use Tpay\Magento2\Model\ConstraintValidator;
use Tpay\Magento2\Model\MethodListPlugin;
use Tpay\Magento2\Model\TpayPayment;

class MethodListPluginTest extends TestCase
{
    public function testRequestWithoutUserAgentDoesNotBreakTheMethodList(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('getHeader')->with('User-Agent')->willReturn(false);

        $codes = $this->codes($this->plugin($request, true));

        $this->assertSame(['checkmo', 'Tpay_Magento2', 'generic-71'], $codes);
    }

    public function testBrowserConstraintIsCheckedWithTheUserAgent(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('getHeader')->with('User-Agent')->willReturn(new UserAgent('Mozilla/5.0 Chrome/120'));

        $this->assertSame(['checkmo', 'Tpay_Magento2', 'generic-71'], $this->codes($this->plugin($request, true)));
    }

    public function testTransferMethodIsNotOfferedWithoutOpenApi(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('getHeader')->willReturn(new UserAgent('Mozilla/5.0'));

        $this->assertSame(['checkmo'], $this->codes($this->plugin($request, false, true)));
    }

    /** @dataProvider provideCountriesNotAllowed */
    public function testCountryNotAllowedRemovesOnlyTpayMethods(string $country, array $specificCountries): void
    {
        $methods = $this->plugin($this->userAgent(), true, false, [
            'country' => $country,
            'allowSpecific' => true,
            'specificCountries' => $specificCountries,
            'cardEnabled' => true,
            'methods' => ['checkmo', 'paypal_express', 'Tpay_Magento2', 'Tpay_Magento2_Cards', 'generic-12'],
        ]);

        $this->assertSame(['checkmo', 'paypal_express'], $this->codes($methods));
    }

    public static function provideCountriesNotAllowed(): iterable
    {
        yield 'country outside the list' => ['DE', ['PL', 'CZ']];
        yield 'no country selected in the configuration' => ['PL', []];
    }

    /** @dataProvider provideCountriesAllowed */
    public function testAllowedCountryGetsTpayMethods(?string $country, bool $allowSpecific): void
    {
        $methods = $this->plugin($this->userAgent(), true, false, [
            'country' => $country,
            'allowSpecific' => $allowSpecific,
            'specificCountries' => ['PL', 'CZ'],
            'methods' => ['checkmo', 'paypal_express', 'Tpay_Magento2'],
        ]);

        $this->assertSame(['checkmo', 'paypal_express', 'Tpay_Magento2', 'generic-71'], $this->codes($methods));
    }

    public static function provideCountriesAllowed(): iterable
    {
        yield 'country on the list' => ['PL', true];
        yield 'all countries allowed' => ['DE', false];
        yield 'billing address without a country yet' => [null, true];
    }

    public function testStoreNotInPlnKeepsOtherPaymentMethods(): void
    {
        $methods = $this->plugin($this->userAgent(), true, false, [
            'pln' => false,
            'cardEnabled' => true,
            'methods' => ['checkmo', 'paypal_express', 'Tpay_Magento2'],
        ]);

        $this->assertSame(['checkmo', 'paypal_express', 'Tpay_Magento2_Cards'], $this->codes($methods));
    }

    public function testDeprecatedCountryCheckKeepsItsMeaning(): void
    {
        $validator = new ConstraintValidator($this->createMock(Session::class));

        $this->assertTrue($validator->isClientCountryValid(true, 'DE', ['PL']), 'true: country NOT allowed');
        $this->assertFalse($validator->isClientCountryValid(true, 'PL', ['PL']));
        $this->assertFalse($validator->isClientCountryValid(false, 'DE', ['PL']));
    }

    private function userAgent(): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('getHeader')->willReturn(new UserAgent('Mozilla/5.0'));

        return $request;
    }

    private function codes(array $methods): array
    {
        return array_values(array_map(function (MethodInterface $m) {
            return $m->getCode();
        }, $methods));
    }

    /** @param array{country?: ?string, allowSpecific?: bool, specificCountries?: list<string>, pln?: bool, cardEnabled?: bool, methods?: list<string>} $options */
    private function plugin(Request $request, bool $openApi, bool $originApi = false, array $options = []): array
    {
        $address = $this->createMock(Address::class);
        $address->method('getCountryId')->willReturn($options['country'] ?? null);
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getBillingAddress'])->addMethods(['getBaseGrandTotal'])->getMock();
        $quote->method('getBillingAddress')->willReturn($address);
        $quote->method('getBaseGrandTotal')->willReturn(105.0);
        $session = $this->createMock(Session::class);
        $session->method('getQuote')->willReturn($quote);

        $config = $this->createMock(TpayConfigInterface::class);
        $config->method('isOpenApiEnabled')->willReturn($openApi);
        $config->method('isOriginApiEnabled')->willReturn($originApi);
        $config->method('isPlnPayment')->willReturn($options['pln'] ?? true);
        $config->method('isCardEnabled')->willReturn($options['cardEnabled'] ?? false);
        $config->method('getCardTitle')->willReturn('Karta');
        $config->method('isAllowSpecific')->willReturn($options['allowSpecific'] ?? false);
        $config->method('getSpecificCountry')->willReturn($options['specificCountries'] ?? []);

        $tpay = $this->createMock(TpayPayment::class);
        $tpay->method('isCartValid')->willReturn(true);
        $paymentMethod = $this->createMock(TpayPayment::class);
        $paymentMethod->method('isAvailable')->willReturn(true);

        $transactions = $this->createMock(TransactionApiFacade::class);
        $transactions->method('isOpenApiUse')->willReturn($openApi);
        $transactions->method('channels')->willReturn([
            71 => new Channel(71, 'Twisto', 'Twisto', 'https://x/71.png', true, true, false, [], [
                ['field' => 'amount', 'type' => 'min', 'value' => '1.00'],
                ['field' => 'ApplePaySession', 'type' => 'other', 'value' => 'true'],
            ]),
        ]);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturn('71');

        $onsite = $this->createMock(OnsiteChannels::class);
        $onsite->method('getLabelFromValue')->willReturn('Twisto');

        $data = $this->createMock(Data::class);
        $data->method('getMethodInstance')->willReturnCallback(function () {
            return $this->method('Tpay_Magento2');
        });

        $plugin = new MethodListPlugin(
            $data,
            $scopeConfig,
            $onsite,
            $tpay,
            $config,
            $session,
            $transactions,
            new ConstraintValidator($session),
            $paymentMethod,
            $request
        );

        $methods = array_map(function (string $code) {
            return $this->method($code);
        }, $options['methods'] ?? ['checkmo', 'Tpay_Magento2']);

        return $plugin->afterGetAvailableMethods($this->createMock(MethodList::class), $methods);
    }

    private function method(string $code): MethodInterface
    {
        return new class ($code) extends TpayPayment {
            private $e2eCode;

            public function __construct(string $code)
            {
                $this->e2eCode = $code;
            }

            public function getCode(): string
            {
                return $this->e2eCode;
            }

            public function setCode(string $code)
            {
                $this->e2eCode = $code;
            }

            // phpcs:ignore Squiz.Functions.MultiLineFunctionDeclaration.BraceOnSameLine,Squiz.WhiteSpace.ScopeClosingBrace.ContentBefore
            public function setTitle(string $title): void {}
        };
    }
}
