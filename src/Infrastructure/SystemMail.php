<?php
namespace Admidio\Infrastructure;

use Admidio\Organizations\Entity\Organization;
use Admidio\Infrastructure\Entity\Text;
use Admidio\Users\Entity\User;

/**
 * @brief This class is used to send system mails
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class SystemMail extends Email
{
    /**
     * @var Text
     */
    private Text $smTextObject;
    /**
     * @var Organization
     */
    private Organization $smOrganization;
    /**
     * @var Database An object of the class Database for communication with the database
     */
    private Database $db;
    /**
     * @var string
     */
    private string $smMailText;
    /**
     * @var string
     */
    private string $smMailHeader;
    /**
     * @var array<int,string> stores additional variables for the mail text
     */
    private array $smVariables = array();
    /**
     * @var array<string,array{value:string,allowHtml:bool}> stores named placeholders such as #event_name#
     */
    private array $smCustomVariables = array();

    /**
     * Constructor that will create an object of a SystemMail to handle all system notifications.
     * @param Database $database Object of the class Database. This should be the default global object **$gDb**.
     * @throws Exception|\PHPMailer\PHPMailer\Exception
     */
    public function __construct(Database $database)
    {
        $this->db =& $database;
        $this->smTextObject = new Text($this->db);
        parent::__construct();
    }

    /**
     * This method reads the mail text from the database. If there is a valid mail text than the method will
     * replace occurring placeholders with the desired content.
     * @param string $systemMailId Unique name of the corresponding system mail, corresponds to adm_texts.txt_name
     * @param User $user User object for which the data is then read and placed in the appropriate placeholders.
     * @return string Returns the text for the email with the replaced placeholders.
     * @throws Exception
     */
    public function getMailText(string $systemMailId, User $user): string
    {
        $this->smMailText = '';
        $this->smMailHeader = '';

        // create organization object of the organization the current user is assigned (at registration this can be every organization)
        if (!isset($this->smOrganization) || (int) $this->smOrganization->getValue('org_id') !== $user->getOrganization()) {
            $this->smOrganization = new Organization($this->db, $user->getOrganization());
        }

        // read email text from text table in database
        if ($this->smTextObject->getValue('txt_name') !== $systemMailId) {
            $this->smTextObject->readDataByColumns(array(
                'txt_name'   => $systemMailId,
                'txt_org_id' => (int) $this->smOrganization->getValue('org_id')
            ));
        }

        $mailSrcText = (string) $this->smTextObject->getValue('txt_text', 'text');

        if ($mailSrcText !== '') {
            // use unix line feeds in mail
            $mailSrcText = str_replace("\r\n", "\n", $mailSrcText);

            // Split subject and content before replacing placeholders. A value that contains
            // #subject# or #content# must not change the structure of the template.
            $subjectText = 'Systemmail von ' . $this->smOrganization->getValue('org_homepage');
            $contentText = $mailSrcText;

            $contentPosition = strpos($mailSrcText, '#content#');
            if ($contentPosition !== false) {
                $contentText = substr($mailSrcText, $contentPosition + 9);
                $beforeContent = substr($mailSrcText, 0, $contentPosition);
                $subjectPosition = strpos($beforeContent, '#subject#');
                if ($subjectPosition !== false) {
                    $subjectText = substr($beforeContent, $subjectPosition + 9);
                }
            } else {
                $subjectPosition = strpos($mailSrcText, '#subject#');
                if ($subjectPosition !== false) {
                    $subjectText = substr($mailSrcText, $subjectPosition + 9);
                    $contentText = '';
                }
            }

            $htmlMail = $this->isHtmlMail();
            $this->smMailHeader = trim($this->replacePlaceholders($subjectText, $user, false));
            if ($htmlMail) {
                // The source text and all placeholder values are plain text in this system. Escape
                // them before inserting trusted HTML values such as the prepared event link.
                $contentText = htmlspecialchars($contentText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            $this->smMailText = trim($this->replacePlaceholders($contentText, $user, $htmlMail));
        }

        return $this->smMailText;
    }

    /**
     * Replace the common and caller-provided placeholders in one part of a system mail.
     *
     * @param string $text Subject or content text.
     * @param User $user User whose fields are inserted.
     * @param bool $html Escape values for an HTML body and keep explicitly trusted HTML.
     * @return string
     */
    private function replacePlaceholders(string $text, User $user, bool $html): string
    {
        $commonValues = array(
            '#user_first_name#' => (string) $user->getValue('FIRST_NAME', 'database'),
            '#user_last_name#' => (string) $user->getValue('LAST_NAME', 'database'),
            '#user_login_name#' => (string) $user->getValue('usr_login_name'),
            '#user_email#' => (string) $user->getValue('EMAIL'),
            '#administrator_email#' => (string) $this->smOrganization->getValue('org_email_administrator'),
            '#organization_short_name#' => (string) $this->smOrganization->getValue('org_shortname'),
            '#organization_long_name#' => (string) $this->smOrganization->getValue('org_longname'),
            '#organization_homepage#' => (string) $this->smOrganization->getValue('org_homepage')
        );

        foreach ($commonValues as $placeholder => $value) {
            if ($html) {
                $value = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            } else {
                $value = strip_tags($value);
            }
            $text = str_replace($placeholder, $value, $text);
        }

        foreach ($this->smVariables as $number => $value) {
            if ($html) {
                $value = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            } else {
                $value = strip_tags($value);
            }
            $text = str_replace('#variable' . $number . '#', $value, $text);
        }

        foreach ($this->smCustomVariables as $name => $variable) {
            $value = $variable['value'];
            if ($html && !$variable['allowHtml']) {
                $value = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            } elseif (!$html) {
                // A caller's trusted HTML is not useful in a subject or plain-text body.
                $value = strip_tags($value);
            }
            $text = str_replace('#' . $name . '#', $value, $text);
        }

        return $text;
    }

    /**
     * This method sets the content for special variables.
     * @param int $number Number of the placeholder without the leading variable prefix.
     * @param string $value Value inserted for #variableN#.
     */
    public function setVariable(int $number, string $value): void
    {
        $this->smVariables[$number] = $value;
    }

    /**
     * Set a named placeholder for the mail text, e.g. #event_name#.
     *
     * @param string $name Name without the surrounding hash characters.
     * @param string $value Value inserted for the placeholder.
     * @param bool $allowHtml Whether the value is trusted HTML for the HTML body.
     */
    public function setCustomVariable(string $name, string $value, bool $allowHtml = false): void
    {
        $this->smCustomVariables[$name] = array(
            'value' => $value,
            'allowHtml' => $allowHtml
        );
    }

    /**
     * This method sends a system mail after reading the mail text and replacing placeholders.
     * The system mail will only be sent if the preference for notifications is enabled and a valid
     * system mail text is set within the database.
     * @param string $systemMailId Unique name of the corresponding system mail, corresponds to adm_texts.txt_name
     * @param User $user User object for which the data is then read and placed in the appropriate placeholders.
     * @return bool Return **true** if the mail was sent and false if it should not be sent because of preferences.
     * @throws Exception|\PHPMailer\PHPMailer\Exception
     */
    public function sendSystemMail(string $systemMailId, User $user): bool
    {
        global $gSettingsManager;

        if ($gSettingsManager->getBool('system_notifications_enabled')) {
            // only send system mail if there is a mail text available
            if ($this->getMailText($systemMailId, $user) !== '') {
                $this->setSender($gSettingsManager->getString('mail_sender_email'), $gSettingsManager->getString('mail_sender_name'));
                $this->setSubject($this->smMailHeader);
                if ($this->isHtmlMail()) {
                    // The content is escaped plain text with trusted HTML values. HTML mails need
                    // explicit line breaks after all placeholders have been inserted.
                    $this->smMailText = nl2br($this->smMailText);
                }
                $this->setText($this->smMailText);

                $returnMessage = $this->sendEmail();

                if ($returnMessage) {
                    return true;
                } else {
                    // if something went wrong then throw an exception with the error message
                    throw new Exception('SYS_EMAIL_NOT_SEND', array($user->getValue('EMAIL'), false));
                }
            }
        }

        return false;
    }
}
