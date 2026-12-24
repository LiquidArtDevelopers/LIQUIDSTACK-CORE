<?php

declare(strict_types=1);

use App\Core\Support\Paths;
use PHPUnit\Framework\TestCase;

final class CommerceInquiryHeadingsTest extends TestCase
{
    public function testItemHeadingsAreChildrenOfTheListHeading(): void
    {
        $previousRoot = Paths::projectRoot();
        Paths::setProjectRoot(dirname(__DIR__, 2) . '/modules/commerce/resources/project');
        try {
            $products = [
                ['id' => 'a', 'path' => '/en/a', 'title' => 'First', 'reference' => 'A'],
                ['id' => 'b', 'path' => '/en/b', 'title' => 'Second', 'reference' => 'B'],
            ];
            foreach ([[2, 3, 4], [3, 4, 5], [5, 6, 6]] as [$base, $panel, $item]) {
                foreach ([0, 1, 2] as $count) {
                    $html = controller('sectionCommerceInquiry01', 0, [
                        'header_level' => $base,
                        'header_text' => 'Inquiry',
                        'intro_text' => 'Request information',
                        'items_data' => $products,
                        'items' => $count,
                        'action' => '/submit',
                        'return_to' => '/en/inquiry',
                        'locale' => 'en',
                        'labels' => ['list_heading' => 'List', 'form_heading' => 'Form'],
                    ]);
                    $dom = new DOMDocument();
                    self::assertTrue($dom->loadHTML($html, LIBXML_NOERROR));
                    $xpath = new DOMXPath($dom);
                    self::assertSame('Inquiry', $xpath->evaluate("string(//header/h{$base})"));
                    self::assertSame('List', $xpath->evaluate("string(//div[ul]/h{$panel})"));
                    self::assertSame('Form', $xpath->evaluate("string(//div[form]/h{$panel})"));
                    self::assertCount($count, $xpath->query("//li[@data-commerce-interest-row]//h{$item}/a"));
                    self::assertCount($count + 3, $xpath->query('//h1|//h2|//h3|//h4|//h5|//h6'));
                }
            }
        } finally {
            Paths::setProjectRoot($previousRoot);
        }
    }
}
