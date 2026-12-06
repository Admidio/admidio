<?php

namespace Admidio\Tests\Unit\Infrastructure;

use Admidio\Infrastructure\Language;
use Admidio\Tests\Support\AdmidioTestCase;
use Psr\Log\NullLogger;

/**
 * A stored name that is a translation ID comes back as plain text. The translations are HTML
 * ("Association&rsquo;s board"), and the callers escape the name, export it or compare it with
 * user input, which showed or compared the entity literally.
 */
class TranslateIfTranslationStrIdTest extends AdmidioTestCase
{
    private mixed $previousLanguage;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__, 2) . '/constants.php';
        require_once ADMIDIO_PATH . '/system/bootstrap/function.php';
        $GLOBALS['gLogger'] = $GLOBALS['gLogger'] ?? new NullLogger();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousLanguage = $GLOBALS['gL10n'] ?? null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['gL10n'] = $this->previousLanguage;
        parent::tearDown();
    }

    public function testATranslatedNameIsPlainText(): void
    {
        $GLOBALS['gL10n'] = new Language('en');

        $this->assertSame("Association\u{2019}s board", Language::translateIfTranslationStrId('INS_BOARD'));
    }

    /**
     * Ukrainian has the apostrophe in the default profile field "First name".
     */
    public function testAnApostropheInAnotherLanguageIsPlainTextToo(): void
    {
        $GLOBALS['gL10n'] = new Language('uk');

        $this->assertStringNotContainsString('&', Language::translateIfTranslationStrId('SYS_FIRSTNAME'));
        $this->assertStringContainsString("\u{2019}", Language::translateIfTranslationStrId('SYS_FIRSTNAME'));
    }

    public function testANameThatIsNoTranslationIdIsReturnedUnchanged(): void
    {
        $GLOBALS['gL10n'] = new Language('en');

        $this->assertSame('Rock &amp; Roll', Language::translateIfTranslationStrId('Rock &amp; Roll'));
    }

    /**
     * An imported name is compared with the translation, which has to be the text the user sees.
     */
    public function testATypedNameFindsItsTranslationId(): void
    {
        $GLOBALS['gL10n'] = new Language('en');

        $this->assertContains('INS_BOARD', Language::getTranslationCandidates("Association\u{2019}s board", array('INS_BOARD', 'SYS_MEMBER')));
    }
}
