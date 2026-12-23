<?php
declare(strict_types=1);
namespace Tests\Accounts;
use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\Accounts\Http\AccountsProviderContext;
use PHPUnit\Framework\TestCase;

final class AccountsProviderContextTest extends TestCase
{
    private function context(): AccountsProviderContext
    {
        return new AccountsProviderContext('/project', ['PRIVATE_TEST_KEY' => 'env-sentinel-DoNotExport-381', 'OTHER_KEY' => 'other-sentinel-DoNotExport-822'], new AccountsConfig());
    }
    public function testFactoryCanReadAnIsolatedEnvironmentCopy(): void
    {
        $context = $this->context();
        self::assertSame('/project', $context->projectRoot());
        self::assertSame('env-sentinel-DoNotExport-381', $context->environment()['PRIVATE_TEST_KEY']);
        $copy = $context->environment(); $copy['PRIVATE_TEST_KEY'] = 'changed';
        self::assertSame('env-sentinel-DoNotExport-381', $context->environment()['PRIVATE_TEST_KEY']);
        self::assertInstanceOf(AccountsConfig::class, $context->config());
    }
    public function testDebugJsonCastsAndExportsCannotExposeEnvironment(): void
    {
        $context = $this->context();
        ob_start(); var_dump($context); $dump = ob_get_clean();
        $representations = [$dump, print_r($context, true), var_export($context, true), var_export((array)$context, true), json_encode($context, JSON_THROW_ON_ERROR), json_encode((array)$context, JSON_THROW_ON_ERROR), var_export(get_object_vars($context), true)];
        foreach ($representations as $representation) {
            self::assertStringNotContainsString('env-sentinel-DoNotExport-381', $representation);
            self::assertStringNotContainsString('other-sentinel-DoNotExport-822', $representation);
            self::assertStringNotContainsString('PRIVATE_TEST_KEY', $representation);
        }
    }
    public function testSerializationIsExplicitlyRejected(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('cannot be serialized'); serialize($this->context());
    }
    public function testUnserializationCannotCreateAMisleadingContextWithoutItsSecretEnvelope(): void
    {
        $class = AccountsProviderContext::class;
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('cannot be unserialized');
        unserialize('O:' . strlen($class) . ':"' . $class . '":0:{}');
    }
    public function testCloningCannotEscapeTheWeakMapEnvelope(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('cannot be cloned'); $copy = clone $this->context();
    }
}
