<?php

declare(strict_types=1);

use App\Core\Support\Paths;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\TestCase;

#[BackupGlobals(true)]
final class CommerceInquiryPrivacyTest extends TestCase
{
    private string $previousRoot;

    protected function setUp(): void
    {
        $this->previousRoot = Paths::projectRoot();
        Paths::setProjectRoot(dirname(__DIR__, 2) . '/modules/commerce/resources/project');
    }

    protected function tearDown(): void
    {
        Paths::setProjectRoot($this->previousRoot);
    }

    private function renderInquiry(int $index = 0, array $params = []): string
    {
        return controller('sectionCommerceInquiry01', $index, $params + [
            'header_level' => 2,
            'header_text' => 'Inquiry',
            'intro_text' => 'Request information',
            'action' => '/submit',
            'return_to' => '/en/inquiry',
            'locale' => 'en',
            'labels' => ['privacy' => 'I accept', 'privacy_help' => 'Privacy & consent.'],
        ]);
    }

    public function testThePrivacyLinkIsOptionalAndDoesNotInterpretHtmlOrExternalUrls(): void
    {
        $config = ['privacy_link_key' => 'inquiry_policy'];
        $GLOBALS['inquiry_policy'] = (object) ['href' => '/en/privacy', 'text' => 'Read'];
        self::assertStringNotContainsString('<a ', $this->renderInquiry());
        foreach (['javascript:void(0)', '//example.org/x', 'https://other.example/x', '/\example.org', '/x" onclick="x', ''] as $url) {
            $GLOBALS['inquiry_policy']->href = $url;
            $html = $this->renderInquiry(0, $config);
            self::assertStringNotContainsString('<a ', $html);
            self::assertStringContainsString('Privacy &amp; consent.</p>', $html);
        }
        unset($GLOBALS['inquiry_policy']);
        self::assertStringNotContainsString('<a ', $this->renderInquiry(0, $config));
    }

    public function testTwoFormsHaveSeparateHelpIdsAndEditableLinksOutsideTheConsentLabel(): void
    {
        $html = '';
        foreach ([0, 1] as $index) {
            $key = 'inquiry_policy_' . $index;
            $GLOBALS[$key] = (object) [
                'text' => 'Policy <b> & rights',
                'href' => "/en/privacy-$index?view=short&lang=en",
                'title' => 'Read "policy"',
            ];
            $html .= $this->renderInquiry($index, ['privacy_link_key' => $key]);
        }
        $dom = new DOMDocument();
        self::assertTrue($dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NONET));
        $xpath = new DOMXPath($dom);
        self::assertCount(0, $xpath->query('//label//a | //p/b'));
        $ids = [];
        foreach ($xpath->query('//input[@name="privacy_accepted" and @required]') as $index => $input) {
            $id = $ids[] = $input->getAttribute('aria-describedby');
            $links = $xpath->query("//p[@id='$id']/a[@data-lang='inquiry_policy_$index']");
            self::assertCount(1, $links);
            $link = $links->item(0);
            self::assertSame("Policy <b> & rights", $link->textContent);
            self::assertSame("/en/privacy-$index?view=short&lang=en", $link->getAttribute('href'));
            self::assertSame('Read "policy"', $link->getAttribute('title'));
        }
        self::assertCount(2, array_unique($ids));
    }

    public function testTheShowroomIncludesAnEditableLocalExampleInEachLanguage(): void
    {
        foreach (['es', 'eu', 'en'] as $lang) {
            $json = file_get_contents(dirname(__DIR__, 2) . "/stubs/App/config/languages/templates/$lang.json");
            $catalog = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
            $key = 'sectionCommerceInquiry01_00_policy';
            $GLOBALS[$key] = $catalog->$key;
            self::assertNotEmpty($catalog->sectionCommerceInquiry01_00_policy_note->text);
            $html = $this->renderInquiry(0, ['privacy_link_key' => $key]);
            self::assertStringContainsString('href="#showroom-commerce-privacy"', $html);
            self::assertStringContainsString('>' . $catalog->$key->text . '</a>', $html);
        }
    }
}
