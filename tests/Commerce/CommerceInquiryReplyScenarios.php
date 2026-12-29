<?php

declare(strict_types=1);

use App\Core\Commerce\Http\CommerceAdminHttpController;
use App\Core\Commerce\Http\CommerceAdminHttpRuntimeInterface;

/** Reuse the controller's authenticated SQLite fixture. No worker or mail transport. */
trait CommerceInquiryReplyScenarios
{
    private const REPLY_PATH = '/admin/commerce/inquiries/reply';

    /** @return array<string,string> */
    private function seedReplyForm(): array
    {
        $inquiry = '30000000-0000-4000-8000-000000000003';
        $insert = $this->pdo->prepare(
            'INSERT INTO ls_commerce_inquiries (public_id, operation_id, payload_sha256, locale, '
            . 'contact_name, email, privacy_version) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        self::assertTrue($insert->execute([
            $inquiry, '50000000-0000-4000-8000-000000000005', str_repeat('c', 64),
            'eu', 'Ane', 'ane@example.test', 'test',
        ]));
        return [
            'csrf' => $this->csrf,
            'inquiry' => $inquiry,
            'operation' => '40000000-0000-4000-8000-000000000004',
            'subject' => 'Información sobre su consulta',
            'message' => "Buenos días.\r\nLe enviamos la información.",
        ];
    }

    public function testInquiryReplyQueuesOneJobAndRedirectsTheSameOperationWithoutSendingAgain(): void
    {
        $fields = $this->seedReplyForm();
        $json = $this->controller->replyToInquiry($this->post(self::REPLY_PATH, $fields, true));
        self::assertSame(202, $json->status());
        self::assertSame('application/json; charset=utf-8', $json->headers()['Content-Type']);
        self::assertStringContainsString('no-store', $json->headers()['Cache-Control']);
        self::assertSame(['queued' => true], json_decode($json->body(), true, 512, JSON_THROW_ON_ERROR));

        $redirect = $this->controller->replyToInquiry($this->post(self::REPLY_PATH, $fields));
        self::assertSame(303, $redirect->status());
        self::assertSame('/admin/commerce/inquiries/detail?inquiry=' . $fields['inquiry'] . '#reply-queued',
            $redirect->headers()['Location']);

        $fields['message'] = 'Otra respuesta para la misma operación.';
        $changed = $this->controller->replyToInquiry($this->post(self::REPLY_PATH, $fields, true));
        self::assertSame(409, $changed->status());
        self::assertSame('conflict', $changed->headers()['X-Commerce-Error']);
        $jobs = $this->pdo->query('SELECT * FROM ls_commerce_inquiry_reply_outbox')->fetchAll();
        self::assertCount(1, $jobs);
        self::assertSame('pending', $jobs[0]['status']);
        self::assertSame('ane@example.test', $jobs[0]['recipient_email']);
        self::assertSame('10000000-0000-4000-8000-000000000001', $jobs[0]['actor_public_id']);
        self::assertSame([
            'locale' => 'eu', 'subject' => $fields['subject'], 'message' => "Buenos días.\nLe enviamos la información.",
        ], json_decode($jobs[0]['payload_json'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function testOpeningARequestShowsTheLatestReplyStateWithoutThePrivateMessageBody(): void
    {
        $fields = $this->seedReplyForm();
        $detail = $this->get('/admin/commerce/inquiries/detail', 'GET', ['inquiry' => $fields['inquiry']]);
        self::assertStringNotContainsString('Última respuesta', $this->controller->inquiryDetail($detail)->body());
        $this->controller->replyToInquiry($this->post(self::REPLY_PATH, $fields, true));
        foreach ([
            'pending' => 'Última respuesta en cola.',
            'processing' => 'Enviando la última respuesta.',
            'sent' => 'Última respuesta enviada.',
            'failed' => 'Falló el envío de la última respuesta.',
        ] as $status => $caption) {
            $this->pdo->prepare('UPDATE ls_commerce_inquiry_reply_outbox SET status = ?')->execute([$status]);
            $response = $this->controller->inquiryDetail($detail);
            self::assertSame(200, $response->status());
            self::assertStringContainsString($caption, $response->body());
            self::assertStringNotContainsString('Le enviamos la información.', $response->body());
        }
    }

    public function testReplayingFailedDeliveryDoesNotReportQueuedOrDuplicateTheJob(): void
    {
        $request = $this->post(self::REPLY_PATH, $this->seedReplyForm(), true);
        self::assertSame(202, $this->controller->replyToInquiry($request)->status());
        $this->pdo->exec("UPDATE ls_commerce_inquiry_reply_outbox SET status='failed'");
        $error = $this->controller->replyToInquiry($request);
        self::assertSame(409, $error->status());
        self::assertSame('reply_failed', $error->headers()['X-Commerce-Error']);
        self::assertSame(['queued' => false, 'error' => 'reply_failed'],
            json_decode($error->body(), true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(['failed'], $this->pdo->query('SELECT status FROM ls_commerce_inquiry_reply_outbox')
            ->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testInquiryReplyRejectsUnsupportedFieldsMissingTargetsAndUnsafeTextWithoutEchoingTheInput(): void
    {
        $fields = $this->seedReplyForm();
        foreach ([
            [['recipient' => 'other@example.test'], 400, 'invalid'],
            [['csrf' => str_repeat('X', 43)], 403, 'forbidden'],
            [['inquiry' => '60000000-0000-4000-8000-000000000006'], 404, 'missing'],
            [['subject' => "Tema\r\nBcc: other@example.test"], 422, 'invalid'],
            [['subject' => str_repeat('a', 181)], 422, 'invalid'],
            [['subject' => str_repeat('á', 128)], 422, 'invalid'],
            [['message' => " \n "], 422, 'invalid'],
            [['message' => str_repeat('a', 10001)], 422, 'invalid'],
        ] as [$changes, $status, $code]) {
            $error = $this->controller->replyToInquiry($this->post(self::REPLY_PATH, $changes + $fields, true));
            self::assertSame($status, $error->status());
            self::assertSame($code, $error->headers()['X-Commerce-Error']);
            self::assertSame(['queued' => false, 'error' => $code],
                json_decode($error->body(), true, 512, JSON_THROW_ON_ERROR));
        }
        $plain = $this->controller->replyToInquiry($this->post(self::REPLY_PATH, ['message' => ''] + $fields));
        self::assertSame(422, $plain->status());
        self::assertStringContainsString('Vuelve atrás', $plain->body());
        self::assertStringNotContainsString($fields['subject'], $plain->body());
        self::assertSame(0, $this->pdo->query('SELECT COUNT(*) FROM ls_commerce_inquiry_reply_outbox')->fetchColumn());
    }

    public function testInquiryReplyNeedsViewAndManageAndHonorsBothProtectedRoles(): void
    {
        $fields = $this->seedReplyForm();
        $request = $this->post(self::REPLY_PATH, $fields, true);
        $this->pdo->exec("DELETE FROM ls_webadmin_user_capabilities WHERE capability_id IN "
            . "(SELECT id FROM ls_webadmin_capabilities WHERE code = 'commerce.inquiries.manage')");
        self::assertSame(403, $this->controller->replyToInquiry($request)->status());
        $this->pdo->exec("UPDATE ls_webadmin_user_capabilities SET capability_id = "
            . "(SELECT id FROM ls_webadmin_capabilities WHERE code = 'commerce.inquiries.manage') "
            . "WHERE capability_id = (SELECT id FROM ls_webadmin_capabilities WHERE code = 'commerce.inquiries.view')");
        self::assertSame(403, $this->controller->replyToInquiry($request)->status());
        self::assertSame(0, $this->pdo->query('SELECT COUNT(*) FROM ls_commerce_inquiry_reply_outbox')->fetchColumn());

        $this->pdo->exec('DELETE FROM ls_webadmin_user_capabilities');
        foreach (['site_admin', 'system_superadmin'] as $role) {
            $this->pdo->exec('DELETE FROM ls_webadmin_user_roles');
            $grant = $this->pdo->prepare('INSERT INTO ls_webadmin_user_roles (user_id, role_id) '
                . 'SELECT u.id, r.id FROM ls_webadmin_users u CROSS JOIN ls_webadmin_roles r WHERE r.code = ?');
            self::assertTrue($grant->execute([$role]));
            self::assertSame(202, $this->controller->replyToInquiry($request)->status(), $role);
        }
    }

    public function testInquiryReplyFailsClosedForReadOnlyRuntime(): void
    {
        $legacy = $this->createMock(CommerceAdminHttpRuntimeInterface::class);
        foreach (['webAdminConfig', 'authentication', 'authorization', 'navigation'] as $method) {
            $legacy->method($method)->willReturn($this->runtime->$method());
        }
        $response = (new CommerceAdminHttpController($legacy))->replyToInquiry(
            $this->post(self::REPLY_PATH, $this->seedReplyForm(), true)
        );
        self::assertSame(503, $response->status());
        self::assertSame('unavailable', $response->headers()['X-Commerce-Error']);
    }
}
