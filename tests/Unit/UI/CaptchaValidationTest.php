<?php

namespace Admidio\Tests\Unit\UI;

use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Language;
use Admidio\Tests\Support\AdmidioTestCase;
use Admidio\UI\Presenter\FormPresenter;
use Monolog\Logger;

/** Verifies that form validation requires a valid CAPTCHA response. */
class CaptchaValidationTest extends AdmidioTestCase
{
    /** @var array Saved application globals for restoring after each test. */
    private array $previousGlobals = array();

    /** Load the form's language and logging dependencies. */
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 2) . '/constants.php';

        $this->previousGlobals = array_intersect_key($GLOBALS, array_flip(array('gL10n', 'gLogger')));
        $GLOBALS['gLogger'] = new Logger('captcha-test');
        $GLOBALS['gL10n'] = new Language('en');
    }

    /** Restore the application globals. */
    protected function tearDown(): void
    {
        unset($GLOBALS['gL10n'], $GLOBALS['gLogger']);
        foreach ($this->previousGlobals as $name => $value) {
            $GLOBALS[$name] = $value;
        }
        parent::tearDown();
    }

    /**
     * Verify that missing or malformed responses are rejected before checking the challenge.
     * @param array $values Submitted CAPTCHA field, if present.
     * @param string $errorId Translation identifier for the expected validation error.
     * @param bool $showRequiredFields Whether the form highlights required fields.
     * @dataProvider invalidCaptchaValues
     */
    public function testRejectsInvalidCaptchaInput(array $values, string $errorId, bool $showRequiredFields = true): void
    {
        $form = $this->createCaptchaForm($showRequiredFields);
        $form->expects($this->never())->method('validateCaptcha');

        try {
            $form->validate(array('adm_csrf_token' => $form->getCsrfToken()) + $values);
            $this->fail('Invalid CAPTCHA input was accepted.');
        } catch (Exception $exception) {
            $this->assertSame($errorId, $exception->getTranslationId());
        }
    }

    /** Supply missing, empty and incorrectly typed CAPTCHA responses. */
    public static function invalidCaptchaValues(): array
    {
        return array(
            'missing' => array(array(), 'SYS_FIELD_EMPTY'),
            'empty' => array(array('adm_captcha_code' => ''), 'SYS_FIELD_EMPTY'),
            'array' => array(array('adm_captcha_code' => array('response')), 'SYS_CAPTCHA_CODE_INVALID'),
            'missing without required-field styling' => array(array(), 'SYS_FIELD_EMPTY', false)
        );
    }

    /** Verify that a wrong response is rejected by the challenge checker. */
    public function testRejectsWrongCaptchaResponse(): void
    {
        $form = $this->createCaptchaForm();
        $error = new Exception('SYS_CAPTCHA_CODE_INVALID');
        $form->expects($this->once())->method('validateCaptcha')->with('wrong')->willThrowException($error);

        $this->expectExceptionObject($error);
        $form->validate(array('adm_csrf_token' => $form->getCsrfToken(), 'adm_captcha_code' => 'wrong'));
    }

    /** Verify that a valid response is checked once and the sanitized field value is returned. */
    public function testAcceptsValidCaptchaResponse(): void
    {
        $form = $this->createCaptchaForm();
        $form->expects($this->once())->method('validateCaptcha')->with(' response ')->willReturn(true);

        $values = $form->validate(array('adm_csrf_token' => $form->getCsrfToken(), 'adm_captcha_code' => ' response '));

        $this->assertSame(array('adm_captcha_code' => 'response'), $values);
    }

    /**
     * Build a real form with a controlled CAPTCHA challenge checker.
     * @param bool $showRequiredFields Whether the form highlights required fields.
     * @return FormPresenter&\PHPUnit\Framework\MockObject\MockObject
     */
    private function createCaptchaForm(bool $showRequiredFields = true): FormPresenter
    {
        $form = $this->getMockBuilder(FormPresenter::class)
            ->setConstructorArgs(array('captcha_test', 'form.tpl', '', null, array('showRequiredFields' => $showRequiredFields)))
            ->onlyMethods(array('validateCaptcha'))
            ->getMock();
        $form->addCaptcha('adm_captcha_code');

        return $form;
    }
}
