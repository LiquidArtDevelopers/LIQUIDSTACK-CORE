<?php
declare(strict_types=1);

use LiquidStack\SeoContent\HeadingAudit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/.codex/skills/seo-content/scripts/HeadingAudit.php';

final class HeadingAuditTest extends TestCase
{
    private const PLAN = [
        '/' => ['lang' => 'es', 'links' => ['/apps' => 3]],
        '/servicios' => ['lang' => 'es', 'links' => ['/apps' => 2]],
        '/apps' => ['lang' => 'es', 'h1' => 'Aplicaciones móviles'],
    ];

    private const PAGES = [
        '/' => '<header><h1>Empresa</h1></header><main><section><h2>Servicios</h2>'
            . '<article><h3><a href="/apps">Apps</a></h3></article></section></main>',
        '/servicios' => '<header><h1>Servicios</h1></header><main><section><a href="https://example.test/apps">'
            . '<h2>Apps para empresas</h2></a></section></main>',
        '/apps' => '<header><h1>Aplicaciones móviles</h1></header><main><section><article><h2>Plataformas</h2>'
            . '<p>iOS y Android</p></article></section></main>',
    ];

    private function inspect(array $changes = []): array
    {
        $pages = $changes + self::PAGES;
        return HeadingAudit::check(self::PLAN, static fn(string $p) => '<html lang="es"><body>'
            . $pages[$p] . '</body></html>', 'https://example.test');
    }

    public function testTheCanonicalTargetAllowsDifferentLabelsOnEachPage(): void
    {
        self::assertSame([], $this->inspect());
    }

    public static function regressions(): iterable
    {
        $index = self::PAGES['/servicios'];
        yield 'nivel' => ['/servicios', str_replace('h2', 'h3', $index), 'Se esperaba H2'];
        yield 'solo menú' => ['/servicios', '<nav><a href="/apps">Apps</a></nav><header><h1>Servicios</h1></header>'
            . '<main><section><h2>Índice</h2><a href="/apps">Apps</a></section></main>', 'Se esperaba H2'];
        yield 'otro origen' => ['/servicios', str_replace('example.test', 'otro.test', $index), 'Se esperaba H2'];
        yield 'sin artículo titulado' => ['/', str_replace('h3', 'div', self::PAGES['/']), 'abrir con h3'];
        yield 'sin H2 propio' => ['/', str_replace('<h2>Servicios</h2>', '', self::PAGES['/']), 'abrir con h2'];
        yield 'salto' => ['/', str_replace('h3', 'h4', self::PAGES['/']), 'Salto de H2 a H4'];
        yield 'oculto' => ['/', str_replace('<article>', '<article hidden>', self::PAGES['/']), 'Se esperaba H3'];
        yield 'ficha errónea' => ['/apps', str_replace('móviles', 'web', self::PAGES['/apps']), 'H1 distinto'];
        yield 'h1 repetido' => ['/apps', self::PAGES['/apps'] . '<h1>Más</h1>', 'único H1'];
        yield 'h1 fuera de cabecera' => ['/apps', '<main><h1>Aplicaciones móviles</h1></main>', 'único H1'];
        yield 'enlace sin artículo' => ['/', str_replace(['<article>', '</article>'], ['', ''], self::PAGES['/']), 'no abre su unidad'];
        yield 'sección ausente' => ['/servicios', str_replace(['<section>', '</section>'], ['', ''], $index), 'no abre su unidad'];
        yield 'solo texto oculto' => ['/', str_replace('>Apps<', '><span hidden>Apps</span><', self::PAGES['/']), 'Se esperaba H3'];
        yield 'sin h1' => ['/apps', '<main></main>', 'único H1'];
    }

    #[DataProvider('regressions')]
    public function testReportsThePageAndTheBrokenRule(string $page, string $html, string $rule): void
    {
        $issues = implode("\n", $this->inspect([$page => $html]));
        self::assertStringContainsString($page . ' · ', $issues);
        self::assertStringContainsString($rule, $issues);
    }

    public function testLanguageMismatchInPlanFailsBeforeRequests(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $plan = self::PLAN;
        $plan['/apps']['lang'] = 'fr';
        HeadingAudit::check($plan, static fn() => self::fail('No debe leer páginas.'));
    }

    public function testWrongRenderedLanguageAndReadFailureAreReported(): void
    {
        $errors = HeadingAudit::check(self::PLAN, static function (string $path): string {
            if ($path === '/apps') {
                throw new RuntimeException('HTTP 404');
            }
            return '<html lang="fr">' . self::PAGES[$path] . '</html>';
        });
        self::assertStringContainsString('idioma', implode("\n", $errors));
        self::assertContains('/apps · HTTP 404', $errors);
    }

    public function testTheCorrectLinkInTheWrongSectionFails(): void
    {
        $plan = self::PLAN;
        $plan['/']['links']['/servicios'] = 2;
        $plan['/']['within']['/apps'] = '/servicios';
        $html = str_replace('<h2>Servicios</h2>', '<h2><a href="/servicios">Servicios</a></h2>', self::PAGES['/']);
        $read = static fn(string $p) => '<html lang="es">' . ($p === '/' ? $html : self::PAGES[$p]) . '</html>';
        self::assertSame([], HeadingAudit::check($plan, $read, 'https://example.test'));
        $broken = str_replace('<article>', '</section><section><h2>Otros</h2><article>', $html);
        $errors = HeadingAudit::check($plan, static fn(string $p) => $p === '/' ? '<html lang="es">' . $broken . '</html>' : $read($p), 'https://example.test');
        self::assertSame(['/ · El H3 de /apps debe pertenecer a la sección /servicios.'], $errors);
    }

    public function testSectionIdAndVisibleTitlesOnAPaginatedPage(): void
    {
        $plan = self::PLAN;
        $plan['/?page=2'] = $plan['/'] + ['within' => ['/apps' => '#red'], 'h2' => ['Servicios']];
        $html = str_replace('<section>', '<section id="red">', self::PAGES['/']);
        $read = static fn(string $p) => '<html lang="es"><nav><h2>Menú</h2></nav>'
            . ($p === '/?page=2' ? $html : self::PAGES[$p]) . '<dialog><h2>Contacto</h2></dialog></html>';
        self::assertSame([], HeadingAudit::check($plan, $read, 'https://example.test'));
        $plan['/?page=2']['within']['/apps'] = '#otros';
        $plan['/?page=2']['h2'] = ['Contacto'];
        $errors = implode("\n", HeadingAudit::check($plan, $read, 'https://example.test'));
        self::assertStringContainsString('Falta la sección con H2 «Contacto»', $errors);
        self::assertStringContainsString('sección #otros', $errors);
    }

    public function testFrenchNonBreakingSpacesDoNotChangeTheIntent(): void
    {
        $plan = ['/fr' => ['lang' => 'fr', 'h1' => 'Les services', 'h2' => ["Quel projet\u{202F}?"]]];
        $html = '<html lang="fr"><header><h1>Les&nbsp;services</h1></header>'
            . '<main><section><h2>Quel projet ?</h2></section></main></html>';
        self::assertSame([], HeadingAudit::check($plan, static fn() => $html));
    }

    public static function invalidPlans(): iterable
    {
        yield 'página no positiva' => ['/?page=0', []];
        yield 'filtro libre' => ['/?q=hola', []];
        yield 'fragmento' => ['/index#prueba', []];
        yield 'referencia externa' => ['//example.org/', []];
        yield 'sin nivel de origen' => ['/index', ['within' => ['/apps' => '#red']]];
        yield 'sin H2 enlazado' => ['/index', ['links' => ['/apps' => 3], 'within' => ['/apps' => '/servicios']]];
        yield 'sin título de sección' => ['/index', ['h2' => ['']]];
        yield 'enlaces mal definidos' => ['/index', ['links' => null]];
    }

    #[DataProvider('invalidPlans')]
    public function testInvalidExpectationsAreRejectedBeforeRequests(string $path, array $rules): void
    {
        $this->expectException(InvalidArgumentException::class);
        $plan = self::PLAN;
        $plan[$path] = ['lang' => 'es'] + $rules;
        HeadingAudit::check($plan, static fn() => self::fail('No debe leer páginas.'));
    }
}
