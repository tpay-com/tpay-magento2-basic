<?php

declare(strict_types=1);

namespace Tpay\Magento2\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Tpay\Magento2\Validator\RsaKey as RsaKeyValidator;

class RsaKey extends Value
{
    /** @var RsaKeyValidator */
    private $rsaKeyValidator;

    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        RsaKeyValidator $rsaKeyValidator,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->rsaKeyValidator = $rsaKeyValidator;
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * @throws LocalizedException
     *
     * @return $this
     */
    public function beforeSave()
    {
        $key = $this->rsaKeyValidator->normalize($this->getValue());

        if (null === $key) {
            throw new LocalizedException(__('The RSA key must be the Base64-encoded public key from the Merchant panel (Credit cards payment -> API).'));
        }

        $this->setValue($key);

        return parent::beforeSave();
    }
}
