<?php

declare(strict_types=1);

namespace Tests\Communications;

use App\Core\Communications\CampaignDraft;
use App\Core\Communications\CommunicationsView;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\WebAdmin\Http\WebAdminUi;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CommunicationsViewTest extends TestCase
{
    private const PATH = '/gestion/communications';
    private const WHEN = '2026-12-29T11:03:00+00:00';
    private const PERSON = [
        'id' => 'e688d270-0f65-4159-b9c3-095349ad9136',
        'email' => 'person@example.test', 'label' => '<Persona>', 'categories' => ['a', 'b'],
    ];
    private const DRAFT = [
        'subject' => 'Una & otra "cita"', 'body' => "Primer párrafo.\n\n<script>oops()</script>\nhttps://example.test/?x=1&y=2",
        'scope' => 'selection', 'people' => [self::PERSON['id']], 'categories' => ['a', 'b'],
    ];
    private const ROW = [
        'id' => 7, 'subject' => 'Aviso <externo>', 'createdAt' => self::WHEN, 'status' => 'partial',
        'sent' => 1, 'total' => 3, 'failed' => 0, 'pending' => 0, 'skipped' => 1, 'uncertain' => 1,
    ];

    private static function render(array $data): string
    {
        return CommunicationsView::render(self::PATH, 'csrf&test', $data + ['canCompose' => true]);
    }

    public function testBasquePanelTranslatesControlsAndStatusesWithoutChangingTheDraft(): void
    {
        $project = sys_get_temp_dir() . '/communications-ui-' . bin2hex(random_bytes(6));
        $fs = new Filesystem();
        try {
            $fs->dumpFile($project . '/App/config/webadmin-brand.php', "<?php return ['panel_languages'=>['eu','es']];");
            $ui = WebAdminUi::forProject($project, '/gestion', []);
        } finally {
            $fs->remove($project);
        }
        self::assertNotNull($ui);
        $request = Request::fromInput(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => self::PATH]);
        $review = [
            'view' => 'review', 'draft' => self::DRAFT,
            'review' => ['id' => 'signed-review', 'recipients' => [self::PERSON]],
        ];
        $response = $ui($request, static function () use ($review): Response {
            $history = self::render(['history' => [self::ROW]]);
            self::assertStringContainsString('Jakinarazpenak', $history);
            self::assertStringContainsString('3 mezutik 1 onartuta', $history);
            self::assertStringContainsString('1 egiaztatzeko', $history);
            self::assertStringContainsString('Aviso &lt;externo&gt;', $history);
            self::assertStringContainsString('Partziala', $history);
            return new Response(200, self::render($review));
        });
        self::assertStringContainsString('Berretsi bidalketa', $response->body());
        self::assertStringContainsString('1 hartzaile', $response->body());
        self::assertStringContainsString('Primer párrafo.', $response->body());
        self::assertStringContainsString('Una &amp; otra &quot;cita&quot;', $response->body());
        self::assertStringContainsString('person@example.test', $response->body());
        self::assertStringContainsString('&lt;Persona&gt;', $response->body());
        self::assertStringContainsString('Confirmar envío', self::render($review));
        self::assertSame('es', WebAdminUi::language());
    }

    public function testHistoryAllowsOnlyCampaignDetailsAndDoesNotRenderPrivateTransactionFields(): void
    {
        $item = [
            'id' => 98, 'subject' => 'token-private', 'body' => 'token-private', 'token' => 'token-private',
            'createdAt' => self::WHEN, 'email' => self::PERSON['email'], 'status' => 'sent',
        ];
        $html = self::render(['history' => [
            self::ROW, ['kind' => 'invitation'] + $item, ['kind' => 'recovery'] + $item, ['kind' => 'incident'] + $item,
        ]]);
        self::assertStringContainsString(self::PATH . '?view=compose', $html);
        self::assertStringContainsString(self::PATH . '?view=detail&amp;id=7', $html);
        self::assertSame(1, substr_count($html, '?view=detail'));
        self::assertStringContainsString('Aviso &lt;externo&gt;', $html);
        self::assertStringContainsString('1 de 3 aceptados', $html);
        self::assertStringContainsString('data-issues="skipped uncertain"', $html);
        self::assertStringContainsString('1 por comprobar', $html);
        self::assertStringContainsString('data-wc-filter="status"', $html);
        self::assertStringContainsString('data-kind="recovery"', $html);
        self::assertStringContainsString('data-kind="invitation"', $html);
        self::assertStringContainsString('data-kind="incident"', $html);
        self::assertStringNotContainsString('token-private', $html);
        self::assertStringNotContainsString('<form', $html);
        self::assertStringNotContainsString('/admin/', $html);
    }

    public function testComposeIsAPlainPostAndRestoresSelectionAfterErrors(): void
    {
        $html = self::render([
            'view' => 'compose', 'draft' => self::DRAFT, 'error' => 'Corrige <asunto>',
            'directory' => [
                'categories' => [['id' => 'a', 'label' => '<grupo>'], ['id' => 'b', 'label' => 'Grupo B']],
                'people' => [self::PERSON],
            ],
        ]);
        self::assertStringContainsString('method="post" action="' . self::PATH . '"', $html);
        self::assertStringContainsString('name="action" value="review"', $html);
        self::assertStringNotContainsString('value="confirm"', $html);
        self::assertStringContainsString('name="scope" value="selection" checked', $html);
        self::assertStringContainsString('name="people[]" value="' . self::PERSON['id'] . '" checked', $html);
        self::assertStringContainsString('name="categories[]" value="a" checked', $html);
        self::assertStringContainsString('name="categories[]" value="b" checked', $html);
        self::assertStringContainsString('Corrige &lt;asunto&gt;', $html);
        self::assertStringContainsString('&lt;Persona&gt;', $html);
        self::assertStringContainsString('&lt;grupo&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    public function testPreviewRoundTripsTheSignedDraftWithoutEmbeddingRecipientDetailsInThePost(): void
    {
        $html = self::render([
            'view' => 'review', 'draft' => self::DRAFT,
            'review' => ['id' => 'signed-review', 'recipients' => [self::PERSON + ['eligibility' => 'private-check']]],
        ]);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('private-check', $html);
        self::assertStringContainsString('name="confirm" value="1" required', $html);
        self::assertStringContainsString('name="action" value="confirm"', $html);
        self::assertStringContainsString('name="action" value="edit" formnovalidate', $html);
        $form = substr($html, strpos($html, '<form'));
        self::assertStringNotContainsString(self::PERSON['email'], $form);
        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)">/', $form, $matches, PREG_SET_ORDER);
        $fields = [];
        foreach ($matches as [, $key, $encoded]) {
            $value = htmlspecialchars_decode($encoded, ENT_QUOTES);
            if (str_ends_with($key, '[]')) {
                $fields[substr($key, 0, -2)][] = $value;
            } else {
                $fields[$key] = $value;
            }
        }
        self::assertSame('csrf&test', $fields['csrf']);
        self::assertSame('signed-review', $fields['id']);
        self::assertSame(CampaignDraft::from(self::DRAFT), CampaignDraft::from($fields));
    }

    public function testEmptyListsAndReadOnlyViewsAreSafe(): void
    {
        self::assertStringContainsString('Aún no hay envíos', self::render([]));
        self::assertStringNotContainsString('<form', self::render(['view' => 'compose', 'directory' => []]));
        self::assertStringNotContainsString('value="confirm"', self::render(['view' => 'review', 'draft' => self::DRAFT]));
        foreach (['history', 'compose', 'review'] as $view) {
            $html = self::render(['view' => $view, 'canCompose' => false, 'draft' => self::DRAFT]);
            self::assertStringNotContainsString('view=compose', $html);
            self::assertStringNotContainsString('<form', $html);
        }
    }

    public function testDetailExplainsUncertainAndSkippedRowsWithoutLeakingTechnicalReasons(): void
    {
        $person = self::PERSON + ['attempts' => 1, 'updatedAt' => self::WHEN];
        $detail = self::ROW + ['campaign' => self::DRAFT, 'recipients' => [
            $person + ['status' => 'uncertain', 'reason' => 'transport_unknown'],
            $person + ['status' => 'skipped', 'reason' => 'address_changed'],
            $person + ['status' => 'sent', 'reason' => 'internal exception'],
        ]];
        $html = self::render(['view' => 'detail', 'detail' => $detail]);
        self::assertStringContainsString('No se reintentarán automáticamente', $html);
        self::assertStringContainsString('El correo cambió después de la revisión.', $html);
        self::assertStringNotContainsString('internal exception', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString(self::PATH . '?view=compose&amp;reuse=7', $html);
        $readOnly = self::render(['view' => 'detail', 'detail' => $detail, 'canCompose' => false]);
        self::assertStringNotContainsString('reuse=', $readOnly);
    }
}
