<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use App\Core\Commerce\Scheduled\Realtime\Hub;


final class ScheduledRealtimeHubTest extends TestCase
{
    private function env(): array
    {
        return [
            'SCHEDULED_WS_URL' => 'wss://api.example.test/scheduled/ws',
            'SCHEDULED_WS_SECRET' => bin2hex(random_bytes(32)),
            'SCHEDULED_WS_PUBLISH' => 'http://127.0.0.1:41234',
        ];
    }

    public function testMalformedOrMissingSettingsNeverMintTickets(): void
    {
        self::assertFalse(Hub::fromEnvironment([])->healthy());
        foreach ([
            ['SCHEDULED_SIMULATION' => 'sandbox'],
            ['SCHEDULED_SIMULATION' => true],
            ['SCHEDULED_WS_SECRET' => ''],
            ['SCHEDULED_WS_SECRET' => str_repeat('x', 31)],
            ['SCHEDULED_WS_URL' => 'ws://api.example.test/scheduled/ws'],
            ['SCHEDULED_WS_URL' => 'wss://api.example.test/scheduled/ws?token='],
            ['SCHEDULED_WS_URL' => 'wss://api.example.test:65536/scheduled/ws'],
            ['SCHEDULED_WS_PUBLISH' => 'http://api.example.test'],
            ['SCHEDULED_WS_PUBLISH' => 'https://another.example.test'],
            ['SCHEDULED_WS_PUBLISH' => 'https://api.example.test@another.example.test'],
            ['SCHEDULED_WS_PUBLISH' => 'http://127.0.0.1:65536'],
            ['SCHEDULED_WS_PUBLISH' => 'unix:///tmp/../publisher.sock'],
        ] as $override) {
            $hub = Hub::fromEnvironment($override + $this->env());
            self::assertFalse($hub->enabled());
            self::assertSame([], $hub->client(1, true));
            self::assertFalse($hub->publish(4));
            self::assertFalse($hub->notify(6));
            self::assertFalse($hub->restore([4 => [time() + 30]]));
        }
    }

    public function testSimulationRejectsLegacySigningContextAndLeavesLiveUnchanged(): void
    {
        if (!extension_loaded('curl')) self::markTestSkipped('Real-time publication requires ext-curl.');
        $env=$this->env();
        foreach (['0','1'] as $mode) {
            $hub=Hub::fromEnvironment(['SCHEDULED_SIMULATION'=>$mode]+$env);
            $grant=$hub->client(14,true);
            [$ticket,$signature]=explode('.',$grant['token']);
            $claims=json_decode(base64_decode(strtr($ticket,'-_','+/')),true,16,JSON_THROW_ON_ERROR);
            $legacy=hash_hmac('sha256','scheduled-v1:client:'.$ticket,$env['SCHEDULED_WS_SECRET']);
            if ($mode==='1') {
                self::assertSame('simulation',$claims['scope']);
                self::assertNotSame($legacy,$signature);
                self::assertSame(hash_hmac('sha256','scheduled-v1:simulation:client:'.$ticket,$env['SCHEDULED_WS_SECRET']),$signature);
            } else {
                self::assertArrayNotHasKey('scope',$claims);
                self::assertSame($legacy,$signature);
            }
        }
    }

    public function testLocalConsumerAndPinnedRemoteCanIssueSinglePurposeTickets(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('Real-time publication requires ext-curl.');
        }
        foreach ([
            ['SCHEDULED_WS_URL' => 'ws://localhost:14999/scheduled/ws'],
            ['SCHEDULED_WS_PUBLISH' => 'https://api.example.test'],
        ] as $override) {
            $env = $override + $this->env();
            $hub = Hub::fromEnvironment($env);
            self::assertTrue($hub->enabled());
            self::assertSame([], $hub->client(0));
            self::assertFalse($hub->publish(0));
            self::assertFalse($hub->publish(1, [1700000000000]));
            self::assertFalse($hub->notify(-1));
            self::assertFalse($hub->restore([1 => ['invalid']]));
            self::assertSame(['enabled' => true], $hub->__debugInfo());
            foreach ([[null, false], [11, false], [null, true]] as [$user, $admin]) {
                $grant = $hub->client($user, $admin);
                self::assertSame(['url', 'token'], array_keys($grant));
                self::assertSame($env['SCHEDULED_WS_URL'], $grant['url']);
                self::assertNotSame($grant, $hub->client($user, $admin));
                [$ticket, $signature] = explode('.', $grant['token']);
                $expected = hash_hmac('sha256', 'scheduled-v1:client:' . $ticket, $env['SCHEDULED_WS_SECRET']);
                self::assertTrue(hash_equals($expected, $signature));
                $claims = json_decode(base64_decode(strtr($ticket, '-_', '+/')), true, 16, JSON_THROW_ON_ERROR);
                self::assertSame($user, $claims['userId']);
                self::assertSame($admin, $claims['admin']);
                self::assertLessThanOrEqual(2, abs(time() - $claims['issuedAt']));
                self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $claims['nonce']);
            }
        }
    }
}
