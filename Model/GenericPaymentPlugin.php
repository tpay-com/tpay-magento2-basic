<?php

namespace Tpay\Magento2\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote\Payment;
use Tpay\Magento2\Api\TpayInterface;

class GenericPaymentPlugin
{
    public function beforeImportData(Payment $compiled, array $data): array
    {
        $method = isset($data['method']) && is_string($data['method']) ? $data['method'] : '';

        if ('generic' === $method) {
            throw new LocalizedException(__('The requested Payment Method is not available.'));
        }

        if (1 === preg_match('/^generic-([0-9]+)$/', $method, $matches)) {
            if (!isset($data['additional_data']) || !is_array($data['additional_data'])) {
                $data['additional_data'] = [];
            }
            $data['channel'] = $matches[1];
            $data['additional_data'][TpayInterface::CHANNEL] = (int) $matches[1];
            $data['additional_data'][TpayInterface::GROUP] = '';
            $data['additional_data'][TpayInterface::BLIK_CODE] = '';
            $data['additional_data'][TpayInterface::BLIK_ALIAS] = false;
            $data['additional_data'][TpayInterface::CARDDATA] = '';
            $data['additional_data'][TpayInterface::CARD_ID] = false;
            $data['additional_data'][TpayInterface::CARD_SAVE] = false;
            $data['additional_data'][TpayInterface::CARD_VENDOR] = 'undefined';
            $data['additional_data'][TpayInterface::SHORT_CODE] = false;
            $data['method'] = TpayInterface::CODE;

            return [$data];
        }

        if ('Tpay_Magento2_Cards' === $method) {
            if (!isset($data['additional_data']) || !is_array($data['additional_data'])) {
                $data['additional_data'] = [];
            }
            $data['additional_data'][TpayInterface::GROUP] = '';
            $data['additional_data'][TpayInterface::CHANNEL] = null;
            $data['additional_data'][TpayInterface::BLIK_CODE] = '';
            $data['additional_data'][TpayInterface::BLIK_ALIAS] = false;
            $data['method'] = TpayInterface::CODE;

            return [$data];
        }

        if (TpayInterface::CODE === $method && isset($data['additional_data']) && is_array($data['additional_data'])) {
            $incoming = $data['additional_data'];
            $hasNonCardSelection = array_key_exists(TpayInterface::GROUP, $incoming)
                || array_key_exists(TpayInterface::BLIK_CODE, $incoming)
                || array_key_exists(TpayInterface::BLIK_ALIAS, $incoming);
            $hasCardSelection = !empty($incoming[TpayInterface::CARDDATA]) || !empty($incoming[TpayInterface::CARD_ID]);

            if ($hasNonCardSelection && !$hasCardSelection) {
                $data['additional_data'][TpayInterface::CARDDATA] = '';
                $data['additional_data'][TpayInterface::CARD_ID] = false;
                $data['additional_data'][TpayInterface::CARD_SAVE] = false;
                $data['additional_data'][TpayInterface::CARD_VENDOR] = 'undefined';
                $data['additional_data'][TpayInterface::SHORT_CODE] = false;
            }
        }

        return [$data];
    }
}
