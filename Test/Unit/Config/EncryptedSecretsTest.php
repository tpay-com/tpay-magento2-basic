<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Config;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Data\ProcessorFactory;
use Magento\Framework\App\Config\Initial;
use Magento\Framework\App\Config\Initial\Converter;
use Magento\Framework\App\Config\MetadataProcessor;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Encryption\KeyValidator;
use Magento\Framework\Math\Random;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Setup\Patch\Data\EncryptApiKeys;
use Tpay\Magento2\Setup\Patch\Data\EncryptApiSecrets;

class EncryptedSecretsTest extends TestCase
{
    private const MODULE_DIR = __DIR__.'/../../..';
    private const ENCRYPTED_BACKEND = 'Magento\Config\Model\Config\Backend\Encrypted';

    /** @var Encryptor */
    private $encryptor;

    protected function setUp(): void
    {
        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->method('get')->willReturnCallback(function ($key) {
            return Encryptor::PARAM_CRYPT_KEY === $key ? 'b6f5e8d1c2a34f7e9b0a1c2d3e4f5a6b' : null;
        });

        $this->encryptor = new Encryptor($this->createMock(Random::class), $deploymentConfig, new KeyValidator());
    }

    public function testAllSecretFieldsAreObscuredAndEncryptedInAdmin(): void
    {
        $xpath = $this->xpath('/etc/adminhtml/system.xml');

        foreach (array_merge(EncryptApiSecrets::SECRET_PATHS, EncryptApiKeys::SECRET_PATHS) as $path) {
            $field = $this->systemField($xpath, $path);
            $this->assertSame('obscure', $field->getAttribute('type'), $path);
            $this->assertSame(self::ENCRYPTED_BACKEND, trim((string) $xpath->evaluate('string(backend_model)', $field)), $path);
        }
    }

    public function testConfigReaderDecryptsAllSecretPaths(): void
    {
        $metadata = $this->configMetadata();

        foreach (array_merge(EncryptApiSecrets::SECRET_PATHS, EncryptApiKeys::SECRET_PATHS) as $path) {
            $this->assertSame(['backendModel' => self::ENCRYPTED_BACKEND], $metadata[$path] ?? null, $path);
        }
    }

    public function testSecretSavedInAdminIsStoredEncryptedAndReadBackDecrypted(): void
    {
        $backend = $this->encryptedBackend();
        $backend->setValue('open-api-client-secret');
        $backend->beforeSave();
        $stored = (string) $backend->getValue();

        $this->assertNotSame('open-api-client-secret', $stored);
        $this->assertStringNotContainsString('open-api-client-secret', $stored);
        $this->assertMatchesRegularExpression('/^\d+:\d+:/', $stored);

        $initial = $this->createMock(Initial::class);
        $initial->method('getMetadata')->willReturn($this->configMetadata());
        $factory = $this->createMock(ProcessorFactory::class);
        $factory->method('get')->with(self::ENCRYPTED_BACKEND)->willReturn($backend);

        $data = (new MetadataProcessor($factory, $initial))->process([
            'payment' => ['tpaycom_magento2basic' => [
                'openapi_settings' => ['open_api_password' => $stored, 'open_api_client_id' => 'client-id'],
            ]],
        ]);

        $this->assertSame('open-api-client-secret', $data['payment']['tpaycom_magento2basic']['openapi_settings']['open_api_password']);
        $this->assertSame('client-id', $data['payment']['tpaycom_magento2basic']['openapi_settings']['open_api_client_id']);
    }

    public function testObscuredPlaceholderDoesNotOverwriteStoredSecret(): void
    {
        $backend = $this->encryptedBackend();
        $backend->setValue('******');
        $backend->beforeSave();

        $this->assertFalse($backend->isSaveAllowed());
    }

    public function testUpgradeEncryptsPlainTextSecretsOnly(): void
    {
        $alreadyEncrypted = $this->encryptor->encrypt('already-encrypted');
        $rows = [
            ['config_id' => '1', 'value' => 'plain-security-code'],
            ['config_id' => '2', 'value' => $alreadyEncrypted],
            ['config_id' => '3', 'value' => ''],
            ['config_id' => '4', 'value' => null],
            ['config_id' => '5', 'value' => 'plain:with:colons'],
        ];

        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->expects($this->once())->method('where')->with('path IN (?)', EncryptApiSecrets::SECRET_PATHS)->willReturnSelf();

        $updates = [];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn($rows);
        $connection->method('update')->willReturnCallback(function ($table, $bind, $where) use (&$updates) {
            $this->assertSame('core_config_data', $table);
            $updates[$where['config_id = ?']] = $bind['value'];

            return 1;
        });

        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->willReturnArgument(0);

        (new EncryptApiSecrets($setup, $this->encryptor))->apply();

        $this->assertSame([1, 5], array_keys($updates));
        $this->assertSame('plain-security-code', $this->encryptor->decrypt($updates[1]));
        $this->assertSame('plain:with:colons', $this->encryptor->decrypt($updates[5]));
        $this->assertStringNotContainsString('plain', $updates[1]);
    }

    public function testApiKeysAreEncryptedByTheirOwnPatchAfterTheSecretsPatch(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->expects($this->once())->method('where')->with('path IN (?)', EncryptApiKeys::SECRET_PATHS)->willReturnSelf();

        $updates = [];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([['config_id' => '7', 'value' => 'plain-api-key']]);
        $connection->method('update')->willReturnCallback(function ($table, $bind, $where) use (&$updates) {
            $updates[$where['config_id = ?']] = $bind['value'];

            return 1;
        });

        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->willReturnArgument(0);

        (new EncryptApiKeys($setup, $this->encryptor))->apply();

        $this->assertSame([EncryptApiSecrets::class], EncryptApiKeys::getDependencies());
        $this->assertSame('plain-api-key', $this->encryptor->decrypt($updates[7]));
    }

    private function encryptedBackend(): Encrypted
    {
        return new Encrypted(
            $this->createMock(Context::class),
            $this->createMock(Registry::class),
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(TypeListInterface::class),
            $this->encryptor
        );
    }

    private function configMetadata(): array
    {
        $document = new DOMDocument();
        $document->load(self::MODULE_DIR.'/etc/config.xml');

        return (new Converter(['default' => '/config/default']))->convert($document)['metadata'];
    }

    private function xpath(string $file): DOMXPath
    {
        $document = new DOMDocument();
        $document->load(self::MODULE_DIR.$file);

        return new DOMXPath($document);
    }

    private function systemField(DOMXPath $xpath, string $path): DOMElement
    {
        $parts = explode('/', $path);
        $query = sprintf("/config/system/section[@id='%s']", array_shift($parts));
        $field = array_pop($parts);
        foreach ($parts as $group) {
            $query .= sprintf("/group[@id='%s']", $group);
        }
        $query .= sprintf("/field[@id='%s']", $field);

        $nodes = $xpath->query($query);
        $this->assertNotFalse($nodes);
        $this->assertSame(1, $nodes->length, $query);
        $node = $nodes->item(0);
        $this->assertInstanceOf(DOMElement::class, $node);

        return $node;
    }
}
