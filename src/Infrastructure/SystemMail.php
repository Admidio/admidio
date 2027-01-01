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
        // getMailText() and getNeutralMailText() resolve recipient placeholders from the
        // original template themselves, so deliver() must not expand the rendered body again.
        $this->setRecipientPlaceholderReplacementEnabled(false);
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

        return $this->renderMailText($systemMailId, $this->smOrganization, $user, false);
    }

    /**
     * Build a recipient-neutral system mail for an organization.
     *
     * This is used for bundled mails shared by multiple recipients. User-specific and recipient
     * placeholders are replaced with neutral text and never with data of one member or visitor.
     *
     * @param string $systemMailId Unique name of the system mail, corresponds to adm_texts.txt_name.
     * @param int $organizationId Organization whose template should be rendered.
     * @return string Rendered mail body; the rendered subject is stored internally.
     * @throws Exception
     */
    public function getNeutralMailText(string $systemMailId, int $organizationId): string
    {
        $this->smMailText = '';
        $this->smMailHeader = '';

        $organization = new Organization($this->db, $organizationId);
        $this->smOrganization = $organization;

        return $this->renderMailText($systemMailId, $organization, null, true);
    }

    /**
     * Render a system mail for a user or in recipient-neutral mode.
     *
     * @param string $systemMailId Unique name of the system mail.
     * @param Organization $organization Organization whose template and fields are used.
     * @param User|null $user Recipient user, or null for recipient-neutral rendering.
     * @param bool $neutral Whether user-specific placeholders must be replaced neutrally.
     * @return string Rendered body.
     * @throws Exception
     */
    private function renderMailText(string $systemMailId, Organization $organization, ?User $user, bool $neutral): string
    {
        $organizationId = (int) $organization->getValue('org_id');

        // read email text from text table in database
        if ($this->smTextObject->getValue('txt_name') !== $systemMailId
            || (int) $this->smTextObject->getValue('txt_org_id') !== $organizationId) {
            $this->smTextObject->readDataByColumns(array(
                'txt_name'   => $systemMailId,
                'txt_org_id' => $organizationId
            ));
        }

        $mailSrcText = (string) $this->smTextObject->getValue('txt_text', 'text');

        if ($mailSrcText !== '') {
            // use unix line feeds in mail
            $mailSrcText = str_replace("\r\n", "\n", $mailSrcText);

            // Split subject and content before replacing placeholders. A value that contains
            // #subject# or #content# must not change the structure of the template.
            $subjectText = 'Systemmail von ' . $organization->getValue('org_homepage', 'database');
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
            $this->smMailHeader = trim($this->replacePlaceholders($subjectText, $user, $organization, false, $neutral));
            if ($htmlMail) {
                // The source text and all placeholder values are plain text in this system. Escape
                // them before inserting trusted HTML values such as the prepared event link.
                $contentText = htmlspecialchars($contentText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            $this->smMailText = trim($this->replacePlaceholders($contentText, $user, $organization, $htmlMail, $neutral));
        }

        return $this->smMailText;
    }

    /**
     * Replace the common and caller-provided placeholders in one part of a system mail.
     *
     * @param string $text Subject or content text.
     * @param User|null $user User whose fields are inserted, or null for neutral rendering.
     * @param Organization $organization Organization whose fields are inserted.
     * @param bool $html Escape values for an HTML body and keep explicitly trusted HTML.
     * @param bool $neutral Whether user-specific placeholders are replaced neutrally.
     * @return string
     */
    private function replacePlaceholders(string $text, ?User $user, Organization $organization, bool $html, bool $neutral): string
    {
        global $gL10n;

        if ($neutral || $user === null) {
            $firstName = $gL10n->get('SYS_EVENT_REMINDER_BULK_RECIPIENT');
            $lastName = '';
            $loginName = '';
            $email = '';
            $recipientName = $firstName;
        } else {
            $firstName = (string) $user->getValue('FIRST_NAME', 'database');
            $lastName = (string) $user->getValue('LAST_NAME', 'database');
            $loginName = (string) $user->getValue('usr_login_name', 'database');
            $email = (string) $user->getValue('EMAIL', 'database');
            $recipientName = trim($firstName . ' ' . $lastName);
        }

        $commonValues = array(
            '#user_first_name#' => $firstName,
            '#user_last_name#' => $lastName,
            '#user_login_name#' => $loginName,
            '#user_email#' => $email,
            '#recipient_firstname#' => $firstName,
            '#recipient_lastname#' => $lastName,
            '#recipient_email#' => $email,
            '#recipient_name#' => $recipientName,
            '#administrator_email#' => (string) $organization->getValue('org_email_administrator', 'database'),
            '#organization_short_name#' => (string) $organization->getValue('org_shortname', 'database'),
            '#organization_long_name#' => (string) $organization->getValue('org_longname', 'database'),
            '#organization_homepage#' => (string) $organization->getValue('org_homepage', 'database')
        );

        $replacements = array();

        foreach ($commonValues as $placeholder => $value) {
            $replacements[$placeholder] = $this->preparePlaceholderValue($value, $html);
        }

        foreach ($this->smVariables as $number => $value) {
            $replacements['#variable' . $number . '#'] = $this->preparePlaceholderValue($value, $html);
        }

        foreach ($this->smCustomVariables as $name => $variable) {
            $replacements['#' . $name . '#'] = $this->preparePlaceholderValue(
                $variable['value'],
                $html,
                $variable['allowHtml']
            );
        }

        // Replace all placeholders in one pass. Sequential str_replace() calls would re-scan
        // inserted values, so a value containing a later placeholder token could be expanded.
        return strtr($text, $replacements);
    }

    /**
     * Prepare a placeholder value for the subject or body.
     *
     * Values can already contain HTML entities when they come from an entity, a translation or a
     * legacy caller. Decode them once before the output-specific escaping, so the text is not
     * encoded twice. Trusted HTML is left untouched in an HTML body.
     *
     * @param string $value The raw placeholder value.
     * @param bool $html Whether the value is inserted into an HTML body.
     * @param bool $allowHtml Whether the value is trusted HTML for an HTML body.
     * @return string
     */
    private function preparePlaceholderValue(string $value, bool $html, bool $allowHtml = false): string
    {
        if ($html && $allowHtml) {
            return $value;
        }

        $value = html_entity_decode($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        if ($html) {
            return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        return strip_tags($value);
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
                return $this->sendPreparedSystemMail((string) $user->getValue('EMAIL', 'database'));
            }
        }

        return false;
    }

    /**
     * Send a recipient-neutral system mail for an organization.
     *
     * @param string $systemMailId Unique name of the system mail, corresponds to adm_texts.txt_name.
     * @param int $organizationId Organization whose template and mail settings are used.
     * @return bool true if sent, false if notifications are disabled or the template is empty.
     * @throws Exception|\PHPMailer\PHPMailer\Exception
     */
    public function sendNeutralSystemMail(string $systemMailId, int $organizationId): bool
    {
        global $gSettingsManager;

        if ($gSettingsManager->getBool('system_notifications_enabled')) {
            if ($this->getNeutralMailText($systemMailId, $organizationId) !== '') {
                return $this->sendPreparedSystemMail('');
            }
        }

        return false;
    }

    /**
     * Apply sender, subject and body of the rendered system mail and hand it to the transport.
     *
     * @param string $errorEmail Recipient address used in the error message.
     * @return bool true if the mail was sent.
     * @throws Exception|\PHPMailer\PHPMailer\Exception
     */
    private function sendPreparedSystemMail(string $errorEmail): bool
    {
        global $gSettingsManager;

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
        }

        // if something went wrong then throw an exception with the error message
        throw new Exception('SYS_EMAIL_NOT_SEND', array($errorEmail, false));
    }
}
