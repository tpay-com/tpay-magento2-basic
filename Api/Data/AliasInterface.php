<?php

namespace Tpay\Magento2\Api\Data;

interface AliasInterface
{
    public function setCustomerId(int $id): self;

    public function setStoreId(int $storeId): self;

    public function getStoreId(): int;

    public function setAlias(string $alias): self;

    public function getAlias(): ?string;

    public function created(): self;
}
