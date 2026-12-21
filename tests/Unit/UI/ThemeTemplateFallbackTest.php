<?php

namespace Admidio\Tests\Unit\UI;

use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\UI\Theme\ThemeSmarty;
use Admidio\UI\Theme\ThemeTemplateGuard;
use PHPUnit\Framework\TestCase;
use Smarty\CompilerException;

/**
 * The fallback for broken templates of a custom theme: a template of the theme that does not compile
 * is recorded, while a page is rendered or by the check ahead of time, and replaced by the template
 * of the fallback theme until its file is changed.
 */
final class ThemeTemplateFallbackTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/constants.php';

        $this->root = sys_get_temp_dir() . '/adm_theme_fallback_' . uniqid();
        $this->write(array(
            'themes/simple/templates/index.tpl' => '<main>{include file="part.tpl"}</main>',
            'themes/simple/templates/part.tpl' => 'standard part',
            'themes/simple/templates/fine.tpl' => 'standard fine',
            'themes/club/templates/part.tpl' => '{load_removed_plugin name="x"}',
            'themes/club/templates/fine.tpl' => 'club fine',
            'themes/club/templates/own.tpl' => '{another_removed_tag}',
            'themes/simple/templates/fragment.tpl' => 'standard {$name} of {$page}',
            'themes/club/templates/fragment.tpl' => '{load_removed_plugin name=$name}'
        ));
        ThemeTemplateGuard::setPaths($this->root . '/theme-templates-failed.json', $this->root . '/themes');
    }

    protected function tearDown(): void
    {
        if (is_dir($this->root . '/locked')) {
            chmod($this->root . '/locked', 0777);
        }
        ThemeTemplateGuard::setPaths(null, null);
        FileSystemUtils::deleteDirectoryIfExists($this->root, true);
    }

    /**
     * Write files below the temporary root.
     * @param array<string,string> $files The content of each file by its path relative to the root.
     */
    private function write(array $files): void
    {
        foreach ($files as $path => $content) {
            $file = $this->root . '/' . $path;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0777, true);
            }
            file_put_contents($file, $content);
        }
    }

    /**
     * A Smarty object for the custom theme "club" with "simple" as fallback theme, as
     * PagePresenter::createSmartyObject() creates it for a page.
     */
    private function smarty(): ThemeSmarty
    {
        $club = $this->root . '/themes/club/templates/';
        $simple = $this->root . '/themes/simple/templates/';
        $smarty = new ThemeSmarty();
        $smarty->setTemplateDir(array($club, $simple));
        $smarty->setCompileDir($this->root . '/compile/');
        $smarty->enableThemeFallback('club', $club, $simple);

        return $smarty;
    }

    /**
     * @testdox A template of the theme that fails while a page is rendered is recorded, and the page is rendered with the standard template
     */
    public function testFailureWhileRenderingIsReplaced(): void
    {
        $this->assertSame('<main>standard part</main>', $this->smarty()->fetch('index.tpl'));

        $broken = ThemeTemplateGuard::getBrokenTemplates('club', 'simple');
        $this->assertSame(array('part.tpl'), array_keys($broken));
        $this->assertTrue($broken['part.tpl']['replaced']);
        $this->assertStringContainsString('load_removed_plugin', $broken['part.tpl']['error']);

        $this->assertSame('<main>standard part</main>', $this->smarty()->fetch('index.tpl'), 'a later request replaces it from the start');
        $this->assertSame('club fine', $this->smarty()->fetch('fine.tpl'), 'the other templates of the theme are still used');
        $this->assertSame(array(), glob($this->root . '/compile/theme-fallback-*') ?: array(), 'the compiled files of the retry are removed');
    }

    /**
     * @testdox A repaired template of the theme is used again on the next request
     */
    public function testRepairedTemplateIsUsedAgain(): void
    {
        $this->smarty()->fetch('index.tpl');

        $this->write(array('themes/club/templates/part.tpl' => 'club part'));
        touch($this->root . '/themes/club/templates/part.tpl', time() + 10);
        clearstatcache();

        $this->assertSame('<main>club part</main>', $this->smarty()->fetch('index.tpl'));
        $this->assertSame(array(), ThemeTemplateGuard::getBrokenTemplates('club', 'simple'));
    }

    /**
     * @testdox A broken template that the fallback theme does not have is recorded, but the page still fails
     */
    public function testTemplateWithoutReplacementStillFails(): void
    {
        try {
            $this->smarty()->fetch('own.tpl');
            $this->fail('the page must fail');
        } catch (CompilerException $exception) {
            $this->assertStringContainsString('another_removed_tag', $exception->getMessage());
        }

        $broken = ThemeTemplateGuard::getBrokenTemplates('club', 'simple');
        $this->assertFalse($broken['own.tpl']['replaced']);
    }

    /**
     * @testdox The check ahead of time records the broken templates of the theme and replaces what was recorded before
     */
    public function testCheckAheadOfTime(): void
    {
        $this->assertSame('', ThemeTemplateGuard::getCheckTime('club'));

        $result = ThemeTemplateGuard::check('club', 'simple');
        $this->assertSame(array('fragment.tpl', 'own.tpl', 'part.tpl'), array_keys($result));
        $this->assertFalse($result['own.tpl']['replaced']);
        $this->assertTrue($result['part.tpl']['replaced']);
        $this->assertNotSame('', ThemeTemplateGuard::getCheckTime('club'));
        $this->assertSame('<main>standard part</main>', $this->smarty()->fetch('index.tpl'), 'replaced without a failed attempt');

        $this->write(array('themes/club/templates/own.tpl' => 'own', 'themes/club/templates/part.tpl' => 'club part', 'themes/club/templates/fragment.tpl' => 'club fragment'));
        $this->assertSame(array(), ThemeTemplateGuard::check('club', 'simple'));
        $this->assertSame(array(), ThemeTemplateGuard::getBrokenTemplates('club', 'simple'));
    }

    /**
     * @testdox A theme that is its own fallback theme is not checked
     */
    public function testStandardThemeIsNotChecked(): void
    {
        $this->assertSame(array(), ThemeTemplateGuard::check('simple', 'simple'));
        $this->assertSame(array(), ThemeTemplateGuard::check('../club', 'simple'), 'only folder names are themes');
        $this->assertSame('', ThemeTemplateGuard::getCheckTime('simple'));
    }

    /**
     * @testdox A template object of createTemplate() that is rendered through the Smarty object is replaced and keeps its own variables
     */
    public function testTemplateObjectIsReplaced(): void
    {
        $smarty = $this->smarty();
        $smarty->assign('page', 'events');
        $fragment = $smarty->createTemplate('fragment.tpl');
        $fragment->assign('name', 'actions');

        $this->assertSame('standard actions of events', $smarty->fetch($fragment));
        $this->assertTrue(ThemeTemplateGuard::getBrokenTemplates('club', 'simple')['fragment.tpl']['replaced']);
        $this->assertSame(array(), glob($this->root . '/compile/theme-fallback-*') ?: array(), 'the compiled files of the retry are removed');
    }

    /**
     * @testdox A broken template that cannot be recorded is not replaced, and the page fails as before
     */
    public function testUnsavedFailureIsNotReplaced(): void
    {
        $this->skipIfFoldersCannotBeLocked();
        $this->lockRecordFolder();

        $this->expectException(CompilerException::class);
        $this->smarty()->fetch('index.tpl');
    }

    /**
     * @testdox A check whose result cannot be saved fails and keeps the previous result
     */
    public function testUnsavedCheckKeepsThePreviousRecord(): void
    {
        $this->skipIfFoldersCannotBeLocked();
        $this->setTranslationGlobals();
        mkdir($this->root . '/locked');
        ThemeTemplateGuard::setPaths($this->root . '/locked/theme-templates-failed.json', $this->root . '/themes');
        ThemeTemplateGuard::check('club', 'simple');

        $this->write(array('themes/club/templates/part.tpl' => 'club part'));
        touch($this->root . '/themes/club/templates/part.tpl', time() + 10);
        clearstatcache();
        $this->lockRecordFolder();
        try {
            ThemeTemplateGuard::check('club', 'simple');
            $this->fail('the check must fail');
        } catch (Exception $exception) {
            $this->assertSame('SYS_THEME_CHECK_FAILED', $exception->getTranslationId());
        }
        chmod($this->root . '/locked', 0777);

        ThemeTemplateGuard::setPaths($this->root . '/locked/theme-templates-failed.json', $this->root . '/themes');
        $this->assertSame(array('fragment.tpl', 'own.tpl'), array_keys(ThemeTemplateGuard::getBrokenTemplates('club', 'simple')),
            'the record of the first check is unchanged, part.tpl is not broken because it was changed');
        $this->assertSame(array(), glob($this->root . '/locked/*.tmp') ?: array(), 'no temporary file is left behind');
    }

    /**
     * Put the record into a folder that cannot be written, so that it cannot be saved. A lock file
     * that already exists there stays usable.
     */
    private function lockRecordFolder(): void
    {
        if (!is_dir($this->root . '/locked')) {
            mkdir($this->root . '/locked');
            ThemeTemplateGuard::setPaths($this->root . '/locked/theme-templates-failed.json', $this->root . '/themes');
        }
        chmod($this->root . '/locked', 0555);
    }

    /**
     * Skip a test that makes a folder read-only, if the user of the test can write to it anyway.
     */
    private function skipIfFoldersCannotBeLocked(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('A read-only folder cannot be simulated for this user.');
        }
    }

    /**
     * Set the globals an Admidio exception needs to translate its message.
     */
    private function setTranslationGlobals(): void
    {
        $GLOBALS['gLogger'] ??= new \Psr\Log\NullLogger();
        $GLOBALS['gL10n'] ??= new class {
            /**
             * Return the translation id with its parameters instead of a translation.
             * @param string $id The translation id.
             * @param array<int,string> $params The parameters of the translation.
             */
            public function get(string $id, array $params = array()): string
            {
                return $id . ': ' . implode(', ', $params);
            }
        };
    }
}
