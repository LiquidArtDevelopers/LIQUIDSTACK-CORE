<?php

declare(strict_types=1);

use App\Core\Commerce\CommerceInput;
use App\Core\Commerce\Http\CommerceAdminHttpController;
use App\Core\Commerce\Http\CommerceAdminHttpRuntimeInterface;

final class CommerceInquiryStatementCounter extends PDOStatement
{
    protected function __construct(private readonly ArrayObject $metrics)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->metrics['queries'] = $this->metrics['queries'] + 1;
        return parent::execute($params);
    }
}

/** Search, authorization and delivery projections against the controller's in-memory database. */
trait CommerceInquiryListingScenarios
{
    private const INQUIRY_LIST = '/admin/commerce/inquiries';

    private function listingInquiry(string $name, ?string $status = null): string
    {
        $id = CommerceInput::newUuid();
        $this->pdo->prepare(
            'INSERT INTO ls_commerce_inquiries (public_id, operation_id, payload_sha256, locale, '
            . 'contact_name, email, message, privacy_version, created_at) '
            . "VALUES (?, ?, ?, 'eu', ?, 'customer@example.test', 'Private text', 'v1', '2030-01-01 09:00:00')"
        )->execute([$id, CommerceInput::newUuid(), str_repeat('a', 64), $name]);
        if ($status !== null) {
            $this->listingReply($id, $status);
        }
        return $id;
    }

    private function listingReply(string $id, string $status): void
    {
        $this->pdo->prepare(
            'INSERT INTO ls_commerce_inquiry_reply_outbox (operation_id, inquiry_id, actor_public_id, '
            . 'recipient_email, payload_json, status, available_at, created_at, updated_at) '
            . "SELECT ?, id, ?, email, '{}', ?, created_at, created_at, created_at FROM ls_commerce_inquiries "
            . 'WHERE public_id = ?'
        )->execute([CommerceInput::newUuid(), CommerceInput::newUuid(), $status, $id]);
    }

    public function testInquiryListSearchesContactsAndProductSnapshotsWithoutMultiplyingOrUndercountingLines(): void
    {
        $id = $this->listingInquiry('Ane 100%_');
        $this->pdo->exec("UPDATE ls_commerce_inquiries SET phone = '+34 (612) 123-456', email = 'ane@example.test'");
        $this->listingInquiry('Other');
        $line = $this->pdo->prepare(
            'INSERT INTO ls_commerce_inquiry_lines (inquiry_id, product_public_id, sku, requested_locale, '
            . 'resolved_locale, title, public_path, quantity, availability_status) '
            . "SELECT id, ?, ?, 'es', 'es', ?, '/test', 1, 'available' FROM ls_commerce_inquiries WHERE public_id = ?"
        );
        $line->execute([CommerceInput::newUuid(), 'SKU-01', 'Modelo Norte', $id]);
        $line->execute([CommerceInput::newUuid(), 'SKU-02', 'Modelo Sur', $id]);
        $repo = $this->runtime->reads();
        foreach (['ANE', 'ANE@EXAMPLE', '612123456', '+34 612 123', 'norte', 'sku-02', 'Modelo', '%', '_'] as $term) {
            $rows = $repo->inquiries(1, $term);
            self::assertSame([$id], array_column($rows, 'public_id'), $term);
            self::assertSame(2, (int) $rows[0]['line_count']);
            self::assertArrayNotHasKey('message', $rows[0]);
            self::assertArrayNotHasKey('reply_status', $rows[0]);
        }
        self::assertSame([], $repo->inquiries(1, "' OR 1=1 --"));
        self::assertSame([], $repo->inquiries(1, 'Private text'));
    }

    public function testInquiryListFiltersOnlyTheLatestIndividualReplyAndKeepsProcessingInPending(): void
    {
        $unanswered = $this->listingInquiry('Unanswered');
        $sent = $this->listingInquiry('Sent', 'failed');
        $this->listingReply($sent, 'sent');
        $pending = $this->listingInquiry('Queued', 'pending');
        $processing = $this->listingInquiry('Processing', 'processing');
        $failed = $this->listingInquiry('Failed', 'sent');
        $this->listingReply($failed, 'failed');
        $repo = $this->runtime->reads();
        foreach ([
            'unanswered' => [$unanswered => null],
            'pending' => [$processing => 'processing', $pending => 'pending'],
            'sent' => [$sent => 'sent'],
            'failed' => [$failed => 'failed'],
        ] as $status => $expected) {
            $rows = $repo->inquiries(1, '', $status, true);
            self::assertSame($expected, array_column($rows, 'reply_status', 'public_id'));
            foreach ($rows as $row) {
                self::assertSame($repo->inquiry($row['public_id'], true)['reply_status'], $row['reply_status']);
                self::assertArrayNotHasKey('payload_json', $row);
                self::assertArrayNotHasKey('actor_public_id', $row);
                self::assertArrayNotHasKey('recipient_email', $row);
            }
        }
        self::assertSame([], $repo->inquiries(1, 'Unanswered', 'pending', true));
    }

    public function testInquiryListGetsThePageLineCountsAndLatestRepliesInOneQuery(): void
    {
        $id = $this->listingInquiry('Ane', 'pending');
        $this->listingReply($id, 'sent');
        $this->listingInquiry('Ane', 'sent');
        $this->listingInquiry('Ane', 'processing');
        $metrics = new ArrayObject(['queries' => 0]);
        $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [CommerceInquiryStatementCounter::class, [$metrics]]);
        $rows = $this->runtime->reads()->inquiries(1, 'ane', 'sent', true);
        self::assertSame(1, $metrics['queries']);
        self::assertSame([0, 0], array_column($rows, 'line_count'));
        self::assertSame(['sent', 'sent'], array_column($rows, 'reply_status'));
    }

    public function testInquiryListCombinesBothFiltersBeforePagingAndKeepsThemInNavigation(): void
    {
        $term = 'Ane + Aita & Ama';
        for ($i = 1; $i <= 26; ++$i) {
            $this->listingInquiry(sprintf('Persona%02d %s', $i, $term), $i === 1 ? 'processing' : 'pending');
        }
        $this->listingInquiry('WrongStatus ' . $term, 'sent');
        $this->listingInquiry('WrongContact', 'pending');
        $filters = ['q' => $term, 'status' => 'pending'];
        foreach (['1' => '2', '2' => '1'] as $page => $target) {
            $request = $this->get(self::INQUIRY_LIST, 'GET', ['page' => (string) $page] + $filters);
            $response = $this->controller->inquiries($request);
            self::assertSame(200, $response->status());
            self::assertSame('no-referrer', $response->headers()['Referrer-Policy']);
            self::assertStringContainsString('no-store', $response->headers()['Cache-Control']);
            $body = $response->body();
            self::assertStringContainsString($page === 1 ? 'Persona26' : 'Persona01', $body);
            self::assertStringNotContainsString($page === 1 ? 'Persona01' : 'Persona26', $body);
            self::assertStringNotContainsString('WrongStatus', $body);
            self::assertStringNotContainsString('WrongContact', $body);
            self::assertStringNotContainsString('Private text', $body);
            preg_match_all('~href="(/admin/commerce/inquiries\?[^"]+)"~', $body, $matches);
            self::assertNotEmpty($matches[1]);
            $url = html_entity_decode($matches[1][0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame($target, $query['page'] ?? '1');
            self::assertSame($term, $query['q'] ?? null);
            self::assertSame('pending', $query['status'] ?? null);
        }
        $head = $this->controller->inquiries($this->get(self::INQUIRY_LIST, 'HEAD', $filters));
        self::assertSame(200, $head->status());
        self::assertSame('', $head->body());
    }

    public function testInquiryListAndDetailUseTheSessionTimeZoneAndFallBackToUtcWhenUnavailable(): void
    {
        $id = $this->listingInquiry('Ane');
        $list = $this->get(self::INQUIRY_LIST);
        $detail = $this->get(self::INQUIRY_LIST . '/detail', 'GET', ['inquiry' => $id]);
        $assertDates = function (string $expected) use ($list, $detail): void {
            foreach ([$this->controller->inquiries($list), $this->controller->inquiryDetail($detail)] as $response) {
                self::assertSame(200, $response->status());
                self::assertStringContainsString($expected, strip_tags($response->body()));
            }
        };
        $assertDates('01/01/2030 09:00:00');
        $this->pdo->exec("INSERT INTO ls_webadmin_user_profiles (user_id, time_zone, updated_by_user_id) "
            . "SELECT id, 'Europe/Madrid', id FROM ls_webadmin_users");
        self::assertNull($this->runtime->profileForSession(str_repeat('X', 43)));
        self::assertSame('Europe/Madrid', $this->runtime->profileForSession($this->session)?->timeZone()->value());
        $assertDates('01/01/2030 10:00:00');
        $this->pdo->exec("UPDATE ls_commerce_inquiries SET created_at = '2030-07-01 23:05:01.000000'");
        $assertDates('02/07/2030 01:05:01');
        $this->pdo->exec('DROP TABLE ls_webadmin_user_profiles');
        $assertDates('01/07/2030 23:05:01');
    }

    public function testInquiryListChecksViewAndManageIndependentlyAndRemainsUsableWithoutReplyStorage(): void
    {
        $this->listingInquiry('Ane');
        $filtered = $this->get(self::INQUIRY_LIST, 'GET', ['status' => 'unanswered']);
        $read = $this->get(self::INQUIRY_LIST, 'GET', ['q' => 'ane']);
        self::assertSame(200, $this->controller->inquiries($filtered)->status());
        $this->pdo->exec('DROP TABLE ls_commerce_inquiry_reply_outbox');
        // A missing table after the runtime was initialized must fail without exposing the search or a SQL error.
        $outage = $this->controller->inquiries($read);
        self::assertSame(503, $outage->status());
        self::assertSame('Service unavailable', $outage->body());

        $legacy = $this->createMock(CommerceAdminHttpRuntimeInterface::class);
        foreach (['webAdminConfig', 'authentication', 'authorization', 'navigation', 'reads'] as $method) {
            $legacy->method($method)->willReturn($this->runtime->$method());
        }
        $controller = new CommerceAdminHttpController($legacy);
        self::assertSame(403, $controller->inquiries($filtered)->status());
        self::assertStringContainsString('Ane', $controller->inquiries($read)->body());

        $revoke = $this->pdo->prepare('DELETE FROM ls_webadmin_user_capabilities WHERE capability_id IN '
            . '(SELECT id FROM ls_webadmin_capabilities WHERE code = ?)');
        $revoke->execute(['commerce.inquiries.manage']);
        self::assertSame(403, $this->controller->inquiries($filtered)->status());
        self::assertStringContainsString('Ane', $this->controller->inquiries($read)->body());
        $revoke->execute(['commerce.inquiries.view']);
        self::assertSame(403, $this->controller->inquiries($read)->status());
    }
}
