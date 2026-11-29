<?php

// PrestaShop's coding standard for modules (prestashop/php-dev-tools).
$config = new PrestaShop\CodingStandards\CsFixer\Config();
$config->setUsingCache(false)->getFinder()->in(__DIR__ . '/deployseal');

return $config;
