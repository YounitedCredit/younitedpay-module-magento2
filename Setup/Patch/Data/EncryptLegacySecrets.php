<?php
/**
 * Copyright since 2022 Younited Credit
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to tech@202-ecommerce.com so we can send you a copy immediately.
 *
 * @author     202 ecommerce <tech@202-ecommerce.com>
 * @copyright 2022 Younited Credit
 * @license   https://opensource.org/licenses/AFL-3.0  Academic Free License (AFL 3.0)
 */

namespace YounitedCredit\YounitedPay\Setup\Patch\Data;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use YounitedCredit\YounitedPay\Helper\Config;

/**
 * Encrypt API secrets saved in clear text by module versions prior to 1.2.0.
 *
 * Values already encrypted by Magento ("<key version>:<cipher version>:<payload>") are left untouched,
 * so the patch is idempotent. Secret values are never logged.
 */
class EncryptLegacySecrets implements DataPatchInterface
{
    /**
     * Config paths holding secrets (all scopes)
     */
    public const SECRET_PATHS = [
        Config::XML_PATH_API_CLIENT_SECRET,
        Config::XML_PATH_API_CLIENT_SECRET_PRODUCTION,
        Config::XML_PATH_API_SECRET_WEBHOOK,
        Config::XML_PATH_API_SECRET_WEBHOOK_PRODUCTION,
    ];

    /**
     * Format of a value encrypted by Magento\Framework\Encryption\Encryptor
     */
    private const ENCRYPTED_VALUE_PATTERN = '/^\d+:\d+:\S+$/';

    /**
     * @var ModuleDataSetupInterface
     */
    private $moduleDataSetup;

    /**
     * @var EncryptorInterface
     */
    private $encryptor;

    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     * @param EncryptorInterface $encryptor
     */
    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        EncryptorInterface $encryptor
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->encryptor = $encryptor;
    }

    /**
     * @inheritdoc
     */
    public function apply()
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('core_config_data');

        $connection->startSetup();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($table, ['config_id', 'value'])
                ->where('path IN (?)', self::SECRET_PATHS)
        );

        foreach ($rows as $row) {
            $value = (string) $row['value'];
            if ($value === '' || $this->isEncrypted($value)) {
                continue;
            }
            $connection->update(
                $table,
                ['value' => $this->encryptor->encrypt($value)],
                ['config_id = ?' => (int) $row['config_id']]
            );
        }
        $connection->endSetup();

        return $this;
    }

    /**
     * Whether the value is already in Magento's encrypted format
     *
     * @param string $value
     *
     * @return bool
     */
    private function isEncrypted(string $value): bool
    {
        return preg_match(self::ENCRYPTED_VALUE_PATTERN, $value) === 1;
    }

    /**
     * @inheritdoc
     */
    public static function getDependencies()
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    public function getAliases()
    {
        return [];
    }
}
