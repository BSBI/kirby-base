<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\snippets;

use BSBI\WebBase\models\BaseWebPage;
use Kirby\Cms\App;
use Kirby\Toolkit\Tpl;
use PHPUnit\Framework\TestCase;

/**
 * The base/scripts snippet: each page script is linked with a "?v=<mtime>" query,
 * so a script served with a year-long cache is fetched again when it changes.
 */
final class ScriptsSnippetTest extends TestCase
{
    private const string SNIPPET = __DIR__ . '/../../../snippets/scripts.php';
    private const int MODIFIED = 1_700_000_000;

    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/kirby-base-scripts-snippet';
        @mkdir(self::$dir . '/assets/js', 0777, true);
        $script = self::$dir . '/assets/js/app.js';
        file_put_contents($script, '');
        touch($script, self::MODIFIED);

        App::instance(new App(['roots' => ['index' => self::$dir, 'content' => self::$dir . '/content']]));
    }

    /**
     * Render the snippet for a page with the given scripts.
     *
     * @param string ...$scripts Script names, as BaseWebPage::addScript() takes them.
     * @return string The rendered HTML.
     */
    private function render(string ...$scripts): string
    {
        $page = new BaseWebPage('Test Page', '/test', 'default');
        foreach ($scripts as $script) {
            $page->addScript($script);
        }

        return Tpl::load(self::SNIPPET, ['currentPage' => $page]);
    }

    public function testVersionsAScriptByItsModifiedTime(): void
    {
        self::assertStringContainsString(
            '<script src="/assets/js/app.js?v=' . self::MODIFIED . '"></script>',
            $this->render('app')
        );
    }

    public function testLeavesAScriptThatIsNotOnDiskUnversioned(): void
    {
        self::assertStringContainsString('<script src="/assets/js/missing.js"></script>', $this->render('missing'));
    }
}
