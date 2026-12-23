<?php
declare(strict_types=1);
namespace LiquidStack\Tests\Forms;

use App\Core\Forms\FormsText;
use PHPUnit\Framework\TestCase;

final class FormUiTextTest extends TestCase
{
    public function testConditionalRadioResetHasNativeLocalizedUiWithoutAConfigurationOption(): void
    {
        foreach (['es' => 'Sin selección', 'eu' => 'Hautaketarik gabe', 'en' => 'No selection'] as $locale => $expected) {
            self::assertSame($expected, FormsText::get('clear_selection', $locale));
            self::assertSame($expected, FormsText::all($locale)['clear_selection']);
        }
    }
}
