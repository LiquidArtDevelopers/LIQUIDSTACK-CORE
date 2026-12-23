<?php
declare(strict_types=1);

use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Configuration\WebAdminConfigException;
use App\Core\WebAdmin\Media\MediaUploadRateLimits;
use PHPUnit\Framework\TestCase;

final class MediaUploadRateLimitsTest extends TestCase
{
    public function testDefaultsRemainTwentyAndForty(): void
    {
        $limits = new MediaUploadRateLimits();
        self::assertSame(20, $limits->userPerHour());
        self::assertSame(40, $limits->ipPerHour());
    }

    public function testProjectConfigurationAcceptsBoundedOperatorPolicy(): void
    {
        $config = $this->load(['media' => ['upload_limits' => ['user_per_hour' => 120, 'ip_per_hour' => 240]]]);
        self::assertSame(120, $config->mediaUploadRateLimits()->userPerHour());
        self::assertSame(240, $config->mediaUploadRateLimits()->ipPerHour());
        self::assertSame(['user_per_hour' => 120, 'ip_per_hour' => 240], $config->toSafeArray()['media']['upload_limits']);
        self::assertSame(20, $this->load([])->mediaUploadRateLimits()->userPerHour());
        self::assertSame(40, $this->load([])->mediaUploadRateLimits()->ipPerHour());
        $maximum = $this->load(['media' => ['upload_limits' => ['user_per_hour' => 500, 'ip_per_hour' => 1000]]]);
        self::assertSame(500, $maximum->mediaUploadRateLimits()->userPerHour());
        self::assertSame(1000, $maximum->mediaUploadRateLimits()->ipPerHour());
    }

    public function testDisabledUnboundedAmbiguousOrUnknownPoliciesFailClosed(): void
    {
        foreach ([
            ['user_per_hour' => 0], ['ip_per_hour' => 0], ['user_per_hour' => -1],
            ['user_per_hour' => 501, 'ip_per_hour' => 1000], ['ip_per_hour' => 1001],
            ['user_per_hour' => 120, 'ip_per_hour' => 40], ['user_per_hour' => '120'],
            ['user_per_hour' => null], ['user_per_hour' => false], ['ip_per_hour' => 40.0],
            ['unlimited' => true],
        ] as $raw) {
            try { $this->load(['media' => ['upload_limits' => $raw]]); self::fail('Unsafe policy accepted.'); }
            catch (WebAdminConfigException) { self::assertTrue(true); }
        }
        foreach ([null, true, ['typo' => []], ['upload_limits' => null], ['upload_limits' => [20, 40]]] as $raw) {
            try { $this->load(['media' => $raw]); self::fail('Invalid policy shape accepted.'); }
            catch (WebAdminConfigException) { self::assertTrue(true); }
        }
    }

    private function load(array $raw): \App\Core\WebAdmin\Configuration\WebAdminConfig
    {
        $root = sys_get_temp_dir() . '/media-rate-policy-' . bin2hex(random_bytes(8));
        mkdir($root . '/App/config/modules', 0700, true);
        $file = $root . '/App/config/modules/webadmin.php';
        file_put_contents($file, '<?php return ' . var_export($raw, true) . ';');
        try { return (new WebAdminConfigLoader())->load($root); }
        finally { unlink($file); rmdir(dirname($file)); rmdir($root . '/App/config'); rmdir($root . '/App'); rmdir($root); }
    }
}
