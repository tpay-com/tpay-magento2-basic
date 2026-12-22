<?php

declare(strict_types=1);

namespace Tpay\Magento2\Service;

use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Csp\Helper\CspNonceProvider;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Escaper;
use Magento\Framework\UrlInterface;

class RedirectHandler
{
    /** @var RedirectFactory */
    protected $redirectFactory;

    /** @var UrlInterface */
    protected $builderInterface;

    /** @var RawFactory */
    private $rawFactory;

    /** @var FormKey */
    private $formKey;

    /** @var Escaper */
    private $escaper;

    /** @var CspNonceProvider */
    private $cspNonceProvider;

    public function __construct(
        RedirectFactory $redirectFactory,
        UrlInterface $builderInterface,
        RawFactory $rawFactory,
        FormKey $formKey,
        Escaper $escaper,
        CspNonceProvider $cspNonceProvider
    ) {
        $this->redirectFactory = $redirectFactory;
        $this->builderInterface = $builderInterface;
        $this->rawFactory = $rawFactory;
        $this->formKey = $formKey;
        $this->escaper = $escaper;
        $this->cspNonceProvider = $cspNonceProvider;
    }

    public function redirectCreate(): ResultInterface
    {
        return $this->redirect('magento2basic/tpay/Create');
    }

    /**
     * @deprecated CardPayment accepts only POST with a form key - use postToCardPayment()
     * @see postToCardPayment()
     */
    public function redirectCardPayment(): ResultInterface
    {
        return $this->redirect('magento2basic/tpay/CardPayment');
    }

    public function postToCardPayment(bool $autoSubmit): ResultInterface
    {
        $escaper = $this->escaper;
        $formKey = $this->formKey;
        $rawFactory = $this->rawFactory;

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1"><title>Tpay</title></head><body>'
            .'<form id="tpay-card-payment" method="post" action="'.$escaper->escapeHtmlAttr($this->builderInterface->getUrl('magento2basic/tpay/CardPayment')).'">'
            .'<input type="hidden" name="form_key" value="'.$escaper->escapeHtmlAttr($formKey->getFormKey()).'">'
            .'<button type="submit">'.$escaper->escapeHtml((string) __('Continue to payment')).'</button>'
            .'</form>';

        if ($autoSubmit) {
            $nonceProvider = $this->cspNonceProvider;
            $html .= '<script nonce="'.$escaper->escapeHtmlAttr($nonceProvider->generateNonce()).'">'
                ."document.getElementById('tpay-card-payment').submit();</script>";
        }

        $html .= '</body></html>';

        $result = $rawFactory->create();
        $result->setHeader('Content-Type', 'text/html; charset=UTF-8', true);
        $result->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate', true);
        $result->setHeader('X-Content-Type-Options', 'nosniff', true);
        $result->setContents($html);

        return $result;
    }

    public function redirectCheckoutCart(): ResultInterface
    {
        return $this->redirect('checkout/cart');
    }

    public function redirectFailure(): ResultInterface
    {
        return $this->redirect('checkout/onepage/failure');
    }

    public function redirectError(): ResultInterface
    {
        return $this->redirect('magento2basic/tpay/error');
    }

    public function redirectCheckoutSuccess(): ResultInterface
    {
        return $this->redirect('checkout/onepage/success');
    }

    public function redirectSuccess(): ResultInterface
    {
        return $this->redirect('magento2basic/tpay/success');
    }

    public function redirectTransaction(string $transactionUrl): ResultInterface
    {
        return $this->redirect($transactionUrl);
    }

    private function redirect(string $path): ResultInterface
    {
        return $this->redirectFactory->create()->setPath($this->builderInterface->getUrl($path));
    }
}
